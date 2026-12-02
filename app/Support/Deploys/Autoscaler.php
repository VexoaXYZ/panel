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

    /**
     * A copy missing from the machine's list of services this long after
     * the last change was done has stopped, and is started again.
     */
    public const int SETTLE = 120;

    /** Tries at starting stopped copies again in half an hour before it holds. */
    public const int RESTARTS = 3;

    public function __construct(private readonly AppScaling $scaling, private readonly DaemonJobQueue $queue) {}

    /**
     * Each copy's CPU, as a percentage of what it may use, by sample time
     * (rounded to the minute when `$perMinute`), averaged over the copies.
     *
     * @param  list<string>  $keys
     * @return array<int, float>
     */
    private static function series(Machine $machine, string $app, array $keys, int $since, bool $perMinute): array
    {
        if ($keys === []) {
            return [];
        }
        $cores = max(1, (int) ($machine->facts['cpu_cores'] ?? 1));
        $allowed = AppLimits::setting($machine, $app)['cpus'] ?? null;
        $allowed = $allowed !== null && $allowed > 0 ? min($allowed, $cores) : 1.0;

        $rows = ServiceSample::query()
            ->where('machine_id', $machine->id)
            ->whereIn('service', $keys)
            ->where('ts', '>=', $since)
            ->whereNotNull('cpu')
            ->get(['service', 'ts', 'cpu']);

        $buckets = [];
        foreach ($rows as $row) {
            $at = $perMinute ? intdiv($row->ts, 60) * 60 : intdiv($row->ts, ServiceSample::EVERY_SECONDS) * ServiceSample::EVERY_SECONDS;
            $buckets[$at][$row->service][] = ((float) $row->cpu) * $cores / 100 / $allowed * 100;
        }
        ksort($buckets);

        return array_map(
            fn (array $byCopy) => array_sum(array_map(fn (array $v) => array_sum($v) / count($v), $byCopy)) / count($byCopy),
            $buckets,
        );
    }

    /**
     * Average CPU a copy used since `$since`, as a percentage of what it
     * may use. Null without any usage.
     *
     * @param  list<string>  $keys
     */
    public static function utilization(Machine $machine, string $app, array $keys, int $since): ?float
    {
        $series = self::series($machine, $app, $keys, $since, false);

        return $series === [] ? null : round(array_sum($series) / count($series), 1);
    }

    /**
     * The busiest minute since `$since`.
     *
     * @param  list<string>  $keys
     */
    public static function peak(Machine $machine, string $app, array $keys, int $since): ?float
    {
        $series = self::series($machine, $app, $keys, $since, true);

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
        if ($setting['mode'] === 'manual') {
            return $this->repair($machine, $app);
        }
        if ($setting['mode'] !== 'auto') {
            return null;
        }
        $from = AppScaling::running($machine, $app);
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
        if (AppScaling::pending($machine, $app) !== null) {
            return $hold('Holding steady: the last change is still being made.');
        }

        [$last, $changedAt] = self::lastChange($machine, $app);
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
        if ($from < $setting['min']) {
            return $this->up($machine, $app, $from, $setting['min'], $keys, "Below the minimum of {$setting['min']}.", null);
        }

        if (($stopped = self::stopped($machine, $from, $keys, $changedAt)) !== null) {
            return self::restart($machine, $app, $from, $stopped);
        }
        if (count($keys) < $from) {
            return $hold('Holding steady: usage is missing for '.($from - count($keys)).' of '.$from.' '.($from === 1 ? 'copy' : 'copies').'.');
        }
        $latest = ServiceSample::query()->where('machine_id', $machine->id)->whereIn('service', $keys)
            ->where('ts', '>=', $now - self::FRESH)->distinct()->pluck('service')->all();
        if (count($latest) < count($keys)) {
            $missing = count($keys) - count($latest);

            return $hold('Holding steady: no recent usage from '.$missing.' of '.count($keys).' '.(count($keys) === 1 ? 'copy' : 'copies').'.');
        }

        $target = $setting['cpuTarget'];
        $cpu = self::utilization($machine, $app, $keys, max($now - self::UP_WINDOW, $changedAt ?? 0));
        $peak = self::peak($machine, $app, $keys, max($now - self::DOWN_WINDOW, $changedAt ?? 0));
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
            $minutes = ServiceSample::query()->where('machine_id', $machine->id)->whereIn('service', $keys)
                ->where('ts', '>', $now - self::DOWN_WINDOW)->whereNotNull('cpu')->get(['service', 'ts'])
                ->groupBy('service')->map(fn ($rows) => $rows->map(fn (ServiceSample $s) => intdiv($now - $s->ts, 60))->unique()->count());
            $wanted = intdiv(self::DOWN_WINDOW, 60) - 1;
            if ($minutes->count() < count($keys) || $minutes->min() < $wanted) {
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
     * The last change to the app's copies (a scale, or a deploy or rollback,
     * which starts new copies), and when it was done. Cooldowns and usage
     * count from then, so usage from before it never decides anything.
     *
     * @return array{0: AppScalingEvent|null, 1: int|null}
     */
    private static function lastChange(Machine $machine, string $app): array
    {
        $last = AppScalingEvent::query()->with('job')->where('machine_id', $machine->id)->where('service', $app)
            ->whereIn('action', AppScalingEvent::CHANGES)->whereColumn('from_replicas', '!=', 'to_replicas')->latest('id')->first();
        $changedAt = $last === null ? null : ($last->job !== null && $last->job->finished_at !== null ? $last->job->finished_at : $last->created_at)?->getTimestamp();
        $deployedAt = DaemonJob::query()->where('machine_id', $machine->id)->where('service', $app)->whereIn('kind', DaemonJob::LONG_KINDS)
            ->where('state', 'succeeded')->max('finished_at');
        if ($deployedAt !== null) {
            $changedAt = max($changedAt ?? 0, CarbonImmutable::parse($deployedAt)->getTimestamp());
        }

        return [$last, $changedAt];
    }

    /**
     * How many of the app's copies stopped (they crashed, or Docker or the
     * machine restarted without them): missing from a list of services the
     * machine sent well after the last change was done. Null when none did,
     * or the list is too early to tell.
     *
     * @param  list<string>  $keys
     */
    private static function stopped(Machine $machine, int $from, array $keys, ?int $changedAt): ?int
    {
        $scanned = $machine->inventory_scanned_at?->getTimestamp();
        if (count($keys) >= $from || $scanned === null || $scanned - ($changedAt ?? 0) < self::SETTLE
            || ($machine->inventory['complete'] ?? false) !== true) {
            return null;
        }

        return $from - count($keys);
    }

    /**
     * Starts copies that stopped again, unless they keep stopping: after
     * RESTARTS tries in half an hour it holds, so a copy that crashes on
     * start isn't started over and over.
     *
     * @return array{action: string, from: int, to: int, reason: string, metrics: array<string, mixed>|null}
     */
    private static function restart(Machine $machine, string $app, int $from, int $stopped): array
    {
        $tries = AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)->where('action', 'up')
            ->where('created_at', '>=', now()->subMinutes(30))->get(['metrics'])
            ->filter(fn (AppScalingEvent $e) => ($e->metrics['restart'] ?? false) === true)->count();
        if ($tries >= self::RESTARTS) {
            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'metrics' => null,
                'reason' => "Holding steady: copies stopped again after being started {$tries} times in 30 minutes. Check the app’s logs."];
        }

        return ['action' => 'up', 'from' => $from - $stopped, 'to' => $from, 'metrics' => ['restart' => true],
            'reason' => ($stopped === 1 ? '1 of the app’s copies stopped' : "{$stopped} of the app’s {$from} copies stopped").': starting '.($stopped === 1 ? 'one' : 'them').' again.'];
    }

    /**
     * For an app scaled by hand: copies that stopped are started again, the
     * same way. Null when nothing needs doing; it logs no holds.
     *
     * @return array{action: string, from: int, to: int, reason: string, metrics: array<string, mixed>|null}|null
     */
    private function repair(Machine $machine, string $app): ?array
    {
        // Never back over a limit lowered since.
        $from = min(AppScaling::running($machine, $app), AppScaling::most($machine));
        if ($from < 2 || ! $machine->isReporting() || AppScaling::unavailable($machine, $app, AppDeploys::spec($machine, $app)) !== null
            || $this->queue->unavailable($machine, 'scale') !== null || AppDeploys::busy($machine, $app) !== null || AppScaling::pending($machine, $app) !== null) {
            return null;
        }
        [, $changedAt] = self::lastChange($machine, $app);
        $stopped = self::stopped($machine, $from, AppScaling::containers($machine, $app), $changedAt);

        return $stopped === null ? null : self::restart($machine, $app, $from, $stopped);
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
        $fits = AppScaling::fits($machine, $app, $keys);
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
        // Only the app settings of every machine, to find the few with a
        // scaled app; only those are loaded whole.
        $auto = [];
        Machine::query()->whereNotNull('app_settings')->select(['id', 'app_settings'])
            ->lazyById(500)->each(function (Machine $machine) use (&$auto) {
                $apps = array_keys(array_filter($machine->app_settings ?? [], fn ($s) => is_array($s) && in_array($s['scaling']['mode'] ?? null, ['auto', 'manual'], true)));
                if ($apps !== []) {
                    $auto[$machine->id] = $apps;
                }
            });
        foreach (array_chunk(array_keys($auto), 100) as $ids) {
            foreach (Machine::query()->whereKey($ids)->with('workspace')->get() as $machine) {
                foreach ($auto[$machine->id] as $app) {
                    $lock = AppScaling::lock($machine, (string) $app);
                    if (! $lock->get()) {
                        // Someone is saving its scaling now: next minute.
                        continue;
                    }
                    try {
                        // As saved now: a save may have changed it since
                        // the machine was read.
                        $machine->refresh();
                        $this->runOne($machine, (string) $app, $counts);
                    } catch (Throwable $e) {
                        // One app's trouble never stops the others.
                        report($e);
                    } finally {
                        $lock->release();
                    }
                }
            }
        }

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
                $setting['mode'] === 'auto'
                    ? 'Whoever turned on auto-scaling can no longer manage machines. Turn it on again as someone who can.'
                    : 'Whoever set this app’s copies can no longer manage machines, so stopped copies aren’t started again. Set them again as someone who can.', $decision['metrics']);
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
