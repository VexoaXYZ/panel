<?php

namespace App\Support\Deploys;

use App\Models\AppScalingEvent;
use App\Models\Machine;
use App\Models\ServiceSample;
use App\Models\User;
use App\Support\DaemonJobQueue;
use RuntimeException;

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
 *   was more than a tenth under the target with one copy fewer, five
 *   minutes after scaling up and three after scaling down;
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

    public const int DOWN_AFTER_UP = 300;

    public const int DOWN_AFTER_DOWN = 180;

    /** Usage older than this counts as missing. */
    public const int FRESH = 90;

    public const float TOLERANCE = 0.1;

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
        if ($setting['mode'] !== 'auto') {
            return null;
        }
        $from = AppScaling::running($machine, $app);
        $hold = fn (string $reason, ?array $metrics = null) => ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason, 'metrics' => $metrics];

        if (($reason = AppScaling::unavailable($machine, $app, AppDeploys::spec($machine, $app))) !== null) {
            return ['action' => 'refused', 'from' => $from, 'to' => $from, 'reason' => $reason, 'metrics' => null];
        }
        if (! $machine->isReporting() || $this->queue->unavailable($machine, 'scale') !== null) {
            return $hold("Holding steady: {$machine->name} isn’t reporting.");
        }
        if (($busy = AppDeploys::busy($machine, $app)) !== null) {
            return $hold('Holding steady: the app is '.($busy->kind === 'rollback' ? 'rolling back' : 'deploying').'.');
        }
        if (AppScaling::pending($machine, $app) !== null) {
            return $hold('Holding steady: the last change is still being made.');
        }

        $keys = AppScaling::containers($machine, $app);
        if ($from < $setting['min']) {
            return $this->up($machine, $app, $from, $setting['min'], $keys, "Below the minimum of {$setting['min']}.", null);
        }
        if ($from > $setting['max']) {
            return ['action' => 'down', 'from' => $from, 'to' => $setting['max'], 'reason' => "Above the maximum of {$setting['max']}.", 'metrics' => null];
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

        // Cooldowns and usage count from when the last change was done, so
        // usage from before the copies it started never asks for more.
        $last = AppScalingEvent::query()->with('job')->where('machine_id', $machine->id)->where('service', $app)
            ->whereIn('action', AppScalingEvent::CHANGES)->whereColumn('from_replicas', '!=', 'to_replicas')->latest('id')->first();
        $changedAt = $last === null ? null : ($last->job !== null && $last->job->finished_at !== null ? $last->job->finished_at : $last->created_at)?->getTimestamp();
        $since = $changedAt === null ? PHP_INT_MAX : $now - $changedAt;
        if ($last?->job !== null && $last->job->state !== 'succeeded' && ($last->job->error['phase'] ?? null) === 'memory' && $since < 600) {
            return $hold("Holding steady: {$machine->name} said it hasn’t the memory for another copy.");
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
            $wait = $last?->action === 'up' || ($last !== null && $last->to_replicas > $last->from_replicas) ? self::DOWN_AFTER_UP : self::DOWN_AFTER_DOWN;
            if ($since < $wait) {
                return $hold("CPU peaked at {$peak}% a copy, so one fewer would do, but the last change was under ".intdiv($wait, 60).' minutes ago.', $metrics);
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
        Machine::query()->whereNotNull('app_settings')->with('workspace')->each(function (Machine $machine) use (&$counts) {
            foreach (array_keys($machine->app_settings ?? []) as $app) {
                $app = (string) $app;
                $decision = $this->decide($machine, $app);
                if ($decision === null) {
                    continue;
                }
                if (! in_array($decision['action'], ['up', 'down'], true)) {
                    AppScaling::record($machine, $app, $decision['action'], $decision['from'], $decision['to'], $decision['reason'], $decision['metrics']);
                    $counts['held']++;

                    continue;
                }
                $setting = AppScaling::setting($machine, $app);
                $user = $setting['userId'] === null ? null : User::query()->find($setting['userId']);
                $workspace = $machine->workspace;
                if ($user === null || ! $workspace->members()->whereKey($user->id)->exists() || ! $user->can('manageMachines', $workspace)) {
                    AppScaling::record($machine, $app, 'refused', $decision['from'], $decision['from'],
                        'Whoever turned on auto-scaling can no longer manage machines. Turn it on again as someone who can.', $decision['metrics']);
                    $counts['held']++;

                    continue;
                }
                try {
                    $this->scaling->scale($machine, $app, $decision['from'], $decision['to'], $user, $decision['action'], $decision['reason'], $decision['metrics'], auto: true);
                    $counts[$decision['action']]++;
                } catch (RuntimeException $e) {
                    AppScaling::record($machine, $app, 'refused', $decision['from'], $decision['from'], $e->getMessage(), $decision['metrics']);
                    $counts['held']++;
                }
            }
        });

        return $counts;
    }
}
