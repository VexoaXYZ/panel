<?php

namespace App\Support\Deploys;

use App\Models\AppScalingEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ServiceSample;
use App\Models\User;
use App\Support\DaemonJobQueue;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * Keeps apps with auto-scaling on at as many copies as their CPU needs,
 * within their minimum and maximum. Run every minute (apps:autoscale).
 *
 * CPU is measured per copy, as a share of the CPU each copy may use (its
 * limit, or one CPU when it has none), from the usage the daemon reports
 * every 15 seconds. It's careful:
 *
 * - up fast: when the last two minutes average more than a tenth over the
 *   target, to as many copies as would bring it back to the target (at most
 *   double, or four more), a minute after the last change at the earliest;
 * - down slowly: one copy at a time, only when every minute of the last ten
 *   was more than a tenth under the target with one copy fewer, and ten
 *   minutes after the last change at the earliest, so those ten minutes
 *   are all at the copies it runs now;
 * - it holds steady when any copy's usage is missing, while the app is
 *   deploying, rolling back or being scaled, when the machine isn't
 *   reporting, and when the machine hasn't the memory for another copy.
 *
 * Every decision, holds included, goes in the app's scaling log.
 */
final class Autoscaler
{
    public const int UP_WINDOW = 120;

    public const int DOWN_WINDOW = 600;

    public const int UP_COOLDOWN = 60;

    /** A scale down waits this long after any change: the whole window. */
    public const int DOWN_COOLDOWN = self::DOWN_WINDOW;

    /** Usage older than this counts as missing. */
    public const int FRESH = 90;

    public const float TOLERANCE = 0.1;

    public function __construct(private readonly AppScaling $scaling, private readonly DaemonJobQueue $queue) {}

    /**
     * Each copy's CPU, as a percentage of what it may use, by sample time
     * (rounded to the minute when `$perMinute`), averaged over the copies.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups  each machine's copies
     * @return array<int, float>
     */
    private static function series(Machine $entry, string $app, array $groups, int $since, bool $perMinute): array
    {
        $limit = AppLimits::setting($entry, $app)['cpus'] ?? null;
        $buckets = [];
        foreach ($groups as [$machine, $keys]) {
            if ($keys === []) {
                continue;
            }
            $cores = max(1, (int) ($machine->facts['cpu_cores'] ?? 1));
            $allowed = $limit !== null && $limit > 0 ? min($limit, $cores) : 1.0;
            $rows = ServiceSample::query()
                ->where('machine_id', $machine->id)
                ->whereIn('service', $keys)
                ->where('ts', '>=', $since)
                ->whereNotNull('cpu')
                ->get(['service', 'ts', 'cpu']);
            foreach ($rows as $row) {
                $at = $perMinute ? intdiv($row->ts, 60) * 60 : intdiv($row->ts, ServiceSample::EVERY_SECONDS) * ServiceSample::EVERY_SECONDS;
                $buckets[$at][$machine->id.'|'.$row->service][] = ((float) $row->cpu) * $cores / 100 / $allowed * 100;
            }
        }
        ksort($buckets);

        return array_map(
            fn (array $byCopy) => array_sum(array_map(fn (array $v) => array_sum($v) / count($v), $byCopy)) / count($byCopy),
            $buckets,
        );
    }

    /**
     * The app's copies on each machine: its own, and others' it runs on.
     *
     * @return list<array{0: Machine, 1: list<string>}>
     */
    public static function groups(Machine $entry, string $app): array
    {
        $groups = [[$entry, AppScaling::containers($entry, $app)]];
        foreach (AppNodes::rows($entry, $app) as $row) {
            if ($row->replicas > 0 && ! in_array($row->state, ['failed', 'lost'], true)) {
                $groups[] = [$row->node, AppScaling::containers($row->node, $app)];
            }
        }

        return $groups;
    }

    /**
     * Average CPU a copy used since `$since`, as a percentage of what it
     * may use. Null without any usage.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups
     */
    public static function utilization(Machine $entry, string $app, array $groups, int $since): ?float
    {
        $series = self::series($entry, $app, $groups, $since, false);

        return $series === [] ? null : round(array_sum($series) / count($series), 1);
    }

    /**
     * The busiest minute since `$since`.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups
     */
    public static function peak(Machine $entry, string $app, array $groups, int $since): ?float
    {
        $series = self::series($entry, $app, $groups, $since, true);

        return $series === [] ? null : round(max($series), 1);
    }

    /**
     * What to do with one app now.
     *
     * @return array{action: string, from: int, to: int, reason: string, metrics: array<string, mixed>|null}|null null when auto-scaling is off
     */
    public function decide(Machine $machine, string $app, ?int $now = null): ?array
    {
        $now ??= now()->getTimestamp();
        $setting = AppScaling::setting($machine, $app);
        if ($setting['mode'] !== 'auto') {
            return null;
        }
        $from = AppScaling::total($machine, $app);
        $hold = fn (string $reason, ?array $metrics = null) => ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason, 'metrics' => $metrics];

        if (($reason = AppScaling::unavailable($machine, $app, AppDeploys::spec($machine, $app))) !== null) {
            return ['action' => 'refused', 'from' => $from, 'to' => $from, 'reason' => $reason, 'metrics' => null];
        }
        if (! $machine->isReporting()) {
            return $hold("Holding steady: {$machine->name} isn’t reporting.");
        }
        if (($reason = $this->queue->unavailable($machine, 'scale')) !== null) {
            return $hold('Holding steady: '.rtrim($reason, '.').'.');
        }
        if (($busy = AppDeploys::busy($machine, $app)) !== null) {
            return $hold('Holding steady: the app is '.($busy->kind === 'rollback' ? 'rolling back' : 'deploying').'.');
        }
        if (AppScaling::changing($machine, $app)) {
            return $hold('Holding steady: the last change is still being made.');
        }

        // Cooldowns and usage count from when the last change was done (a
        // scale, or a deploy or rollback, which starts new copies), so usage
        // from before it never decides anything.
        $last = AppScalingEvent::query()->with('job')->where('machine_id', $machine->id)->where('service', $app)
            ->whereIn('action', AppScalingEvent::CHANGES)->whereColumn('from_replicas', '!=', 'to_replicas')->latest('id')->first();
        $changedAt = $last === null ? null : ($last->job !== null && $last->job->finished_at !== null ? $last->job->finished_at : $last->created_at)?->getTimestamp();
        // Copies elsewhere move to a new version after it: those count too.
        $machines = [$machine->id, ...AppNodes::rows($machine, $app)->pluck('node_machine_id')->all()];
        $deployedAt = DaemonJob::query()->whereIn('machine_id', $machines)->where('service', $app)->whereIn('kind', DaemonJob::LONG_KINDS)
            ->where('state', 'succeeded')->max('finished_at');
        if ($deployedAt !== null) {
            $changedAt = max($changedAt ?? 0, CarbonImmutable::parse($deployedAt)->getTimestamp());
        }
        $since = $changedAt === null ? PHP_INT_MAX : $now - $changedAt;
        // Over its maximum goes down whatever memory said: fewer copies need none.
        if ($from > $setting['max']) {
            return ['action' => 'down', 'from' => $from, 'to' => $setting['max'], 'reason' => "Above the maximum of {$setting['max']}.", 'metrics' => null];
        }
        if ($last?->job !== null && $last->job->state !== 'succeeded' && ($last->job->error['phase'] ?? null) === 'memory'
            && $now - ($last->job->finished_at ?? $last->created_at)->getTimestamp() < 600) {
            return $hold("Holding steady: {$machine->name} said it hasn’t the memory for another copy.");
        }

        $keys = AppScaling::containers($machine, $app);
        $groups = self::groups($machine, $app);
        if ($from < $setting['min']) {
            return $this->up($machine, $app, $from, $setting['min'], $keys, "Below the minimum of {$setting['min']}.", null);
        }

        $seen = array_sum(array_map(fn (array $group) => count($group[1]), $groups));
        if ($seen < $from) {
            return $hold('Holding steady: usage is missing for '.($from - $seen).' of '.$from.' '.($from === 1 ? 'copy' : 'copies').'.');
        }
        $fresh = 0;
        foreach ($groups as [$host, $hostKeys]) {
            $fresh += $hostKeys === [] ? 0 : ServiceSample::query()->where('machine_id', $host->id)->whereIn('service', $hostKeys)
                ->where('ts', '>=', $now - self::FRESH)->distinct()->count('service');
        }
        if ($fresh < $seen) {
            $missing = $seen - $fresh;

            return $hold('Holding steady: no recent usage from '.$missing.' of '.$seen.' '.($seen === 1 ? 'copy' : 'copies').'.');
        }

        $target = $setting['cpuTarget'];
        $cpu = self::utilization($machine, $app, $groups, max($now - self::UP_WINDOW, $changedAt ?? 0));
        $peak = self::peak($machine, $app, $groups, max($now - self::DOWN_WINDOW, $changedAt ?? 0));
        if ($cpu === null || $peak === null) {
            return $hold('Holding steady: no usage reported yet.');
        }
        $metrics = ['cpu' => $cpu, 'peak' => $peak, 'target' => $target, 'copies' => $from];

        if ($cpu > $target * (1 + self::TOLERANCE) && $from < $setting['max']) {
            if ($since < self::UP_COOLDOWN) {
                return $hold("CPU is {$cpu}% a copy, over the {$target}% target, but the last change was under a minute ago.", $metrics);
            }
            $wanted = (int) ceil($from * $cpu / $target);
            $to = min($setting['max'], max($from + 1, min($wanted, $from * 2, $from + 4)));

            return $this->up($machine, $app, $from, $to, $keys, "CPU averaged {$cpu}% a copy over 2 minutes, over the {$target}% target.", $metrics);
        }

        if ($from > $setting['min'] && $peak * $from / ($from - 1) < $target * (1 - self::TOLERANCE)) {
            if ($since < self::DOWN_COOLDOWN) {
                return $hold("CPU peaked at {$peak}% a copy, so one fewer would do, but the last change was under ".intdiv(self::DOWN_COOLDOWN, 60).' minutes ago.', $metrics);
            }
            // Every copy has to have reported in nearly every one of the ten
            // minutes: a gap would hide a busy minute.
            $minutes = collect();
            foreach ($groups as [$host, $hostKeys]) {
                $minutes = $minutes->concat($hostKeys === [] ? [] : ServiceSample::query()->where('machine_id', $host->id)->whereIn('service', $hostKeys)
                    ->where('ts', '>', $now - self::DOWN_WINDOW)->whereNotNull('cpu')->get(['service', 'ts'])
                    ->groupBy('service')->map(fn ($rows) => $rows->map(fn (ServiceSample $s) => intdiv($now - $s->ts, 60))->unique()->count())->values());
            }
            $wanted = intdiv(self::DOWN_WINDOW, 60) - 1;
            if ($minutes->count() < $seen || $minutes->min() < $wanted) {
                return $hold('Holding steady: usage doesn’t cover the last 10 minutes yet, so it can’t tell one fewer copy would do.', $metrics);
            }

            return ['action' => 'down', 'from' => $from, 'to' => $from - 1, 'reason' => "CPU peaked at {$peak}% a copy over 10 minutes: one fewer stays under the {$target}% target.", 'metrics' => $metrics];
        }

        return $hold(match (true) {
            $cpu > $target * (1 + self::TOLERANCE) => "CPU is {$cpu}% a copy, over the {$target}% target, but it’s at its maximum of {$setting['max']}.",
            $from <= $setting['min'] && $peak < $target => "CPU is {$cpu}% a copy, and it’s at its minimum of {$setting['min']}.",
            default => "CPU is {$cpu}% a copy, near the {$target}% target.",
        }, $metrics);
    }

    /**
     * A scale up to `$to`, as far as the machine's memory goes.
     *
     * @param  list<string>  $keys
     * @param  array<string, mixed>|null  $metrics
     * @return array{action: string, from: int, to: int, reason: string, metrics: array<string, mixed>|null}
     */
    private function up(Machine $machine, string $app, int $from, int $to, array $keys, string $reason, ?array $metrics): array
    {
        // Free memory is counted once copies start: one app's copies at a
        // time on a machine, so two never size into the same memory.
        $other = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'scale')->where('service', '!=', $app)
            ->whereIn('state', ['queued', 'running'])->where('created_at', '>=', now()->subMinutes(30))->get()
            ->first(fn (DaemonJob $job) => ! $job->isStale());
        if ($other !== null) {
            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason." Holding steady: {$other->service} is being scaled on {$machine->name}.", 'metrics' => $metrics];
        }
        // Over several machines, as far as their memory goes together.
        $spread = AppScaling::setting($machine, $app)['nodes'] !== [] || AppNodes::rows($machine, $app)->isNotEmpty();
        $fits = $spread ? max(0, AppScaling::plan($machine, $app, $to)['total'] - $from) : AppScaling::fits($machine, $app, $keys);
        if ($spread && $fits === 0) {
            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason.' Holding steady: none of its machines has the memory for another copy.', 'metrics' => $metrics];
        }
        if ($fits !== null && $to - $from > $fits) {
            if ($fits === 0) {
                return ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason.' Holding steady: '.$machine->name.' hasn’t the memory for another copy (about '.AppScaling::perCopyMb($machine, $app, $keys).' MB).', 'metrics' => $metrics];
            }
            $reason .= " Only {$fits} more fit in {$machine->name}’s memory.";
            $to = $from + $fits;
        }

        return ['action' => 'up', 'from' => $from, 'to' => $to, 'reason' => $reason, 'metrics' => $metrics];
    }

    /**
     * Decides for every app with auto-scaling on, and acts.
     *
     * @return array{up: int, down: int, held: int}
     */
    public function run(): array
    {
        $counts = ['up' => 0, 'down' => 0, 'held' => 0];
        // Copies on machines that stopped reporting stop being sent requests.
        try {
            app(AppNodes::class)->checkNodes();
        } catch (Throwable $e) {
            report($e);
        }
        Machine::query()->whereNotNull('app_settings')->with('workspace')->each(function (Machine $machine) use (&$counts) {
            foreach (array_keys($machine->app_settings ?? []) as $app) {
                try {
                    $this->runOne($machine, (string) $app, $counts);
                } catch (Throwable $e) {
                    // One app's trouble never stops the others.
                    report($e);
                }
            }
        });

        return $counts;
    }

    /** @param  array{up: int, down: int, held: int}  $counts */
    private function runOne(Machine $machine, string $app, array &$counts): void
    {
        $decision = $this->decide($machine, $app);
        if ($decision === null) {
            return;
        }
        if (! in_array($decision['action'], ['up', 'down'], true)) {
            AppScaling::record($machine, $app, $decision['action'], $decision['from'], $decision['to'], $decision['reason'], $decision['metrics']);
            $counts['held']++;

            return;
        }
        $setting = AppScaling::setting($machine, $app);
        $user = $setting['userId'] === null ? null : User::query()->find($setting['userId']);
        $workspace = $machine->workspace;
        if ($user === null || ! $workspace->members()->whereKey($user->id)->exists() || ! $user->can('manageMachines', $workspace)) {
            AppScaling::record($machine, $app, 'refused', $decision['from'], $decision['from'],
                'Whoever turned on auto-scaling can no longer manage machines. Turn it on again as someone who can.', $decision['metrics']);
            $counts['held']++;

            return;
        }
        try {
            $this->scaling->scale($machine, $app, $decision['from'], $decision['to'], $user, $decision['action'], $decision['reason'], $decision['metrics'], auto: true);
            $counts[$decision['action']]++;
        } catch (RuntimeException $e) {
            AppScaling::record($machine, $app, 'refused', $decision['from'], $decision['from'], $e->getMessage(), $decision['metrics']);
            $counts['held']++;
        }
    }
}
