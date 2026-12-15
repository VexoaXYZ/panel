<?php

namespace App\Support\Deploys;

use App\Models\AppRemote;
use App\Models\AppScalingEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ServiceSample;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Projects\ProjectNetwork;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Running an app as several copies on its machine, behind the machine's
 * reverse proxy. Off by default. Set on the app's page, kept with its other
 * switches (machines.app_settings[<app>]['scaling']):
 *
 * - manual: a number of copies, started or stopped straight away;
 * - auto: a minimum and maximum, and the CPU each copy should use, which
 *   the autoscaler (Autoscaler) keeps the app at.
 *
 * The daemon does the work in a `scale` job: copies are health checked
 * before the proxy sends them anything, and taken out of the proxy and
 * drained before they stop. Every decision, and every time the autoscaler
 * held steady and why, is kept in app_scaling_events for the page's log.
 */
final class AppScaling
{
    public const int MAX = 20;

    public const int DEFAULT_TARGET = 70;

    public const int MIN_TARGET = 20;

    public const int MAX_TARGET = 95;

    public const array MODES = ['off', 'manual', 'auto'];

    public const string TRIGGER = 'autoscale';

    /** How long a copy taken out of the proxy has to finish its requests. */
    public const int DRAIN_SECS = 10;

    /** Memory a copy is counted as needing at the least, in MB. */
    public const int MIN_COPY_MB = 64;

    private const array DATABASES = ['postgres', 'postgresql', 'mysql', 'mariadb', 'mongo', 'mongodb', 'redis', 'valkey', 'keydb', 'dragonfly',
        'clickhouse', 'elasticsearch', 'opensearch', 'cassandra', 'couchdb', 'influxdb', 'rabbitmq', 'minio', 'etcd', 'memcached', 'neo4j', 'cockroach', 'timescaledb'];

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /** @return array{mode: string, replicas: int, min: int, max: int, cpuTarget: int, userId: int|null, nodes: list<int>} */
    public static function setting(Machine $machine, string $app): array
    {
        $s = $machine->app_settings[$app]['scaling'] ?? [];
        $s = is_array($s) ? $s : [];
        $int = fn (string $key, int $default) => is_numeric($s[$key] ?? null) ? (int) $s[$key] : $default;
        $min = max(1, min(self::MAX, $int('min', 1)));

        return [
            'mode' => in_array($s['mode'] ?? null, self::MODES, true) ? $s['mode'] : 'off',
            'replicas' => max(1, min(self::MAX, $int('replicas', 1))),
            'min' => $min,
            'max' => max($min, min(self::MAX, $int('max', 4))),
            'cpuTarget' => max(self::MIN_TARGET, min(self::MAX_TARGET, $int('cpu_target', self::DEFAULT_TARGET))),
            'userId' => is_int($s['user_id'] ?? null) ? $s['user_id'] : null,
            // Other machines of its project copies may run on.
            'nodes' => array_values(array_unique(array_filter(is_array($s['nodes'] ?? null) ? $s['nodes'] : [], 'is_int'))),
        ];
    }

    /** Copies running everywhere: on its own machine and on others. */
    public static function total(Machine $machine, string $app): int
    {
        return self::running($machine, $app) + AppNodes::replicas($machine, $app);
    }

    /** A change being made, here or on another machine. */
    public static function changing(Machine $machine, string $app): bool
    {
        return self::pending($machine, $app) !== null || AppNodes::busy($machine, $app);
    }

    /** Memory free for copies on a machine after the reserve, in MB. Null when it hasn't said. */
    public static function spareMb(Machine $machine): ?int
    {
        $totalMb = intdiv((int) ($machine->facts['memory_bytes'] ?? 0), 1048576);
        if ($totalMb <= 0 || $machine->memory_used_mb === null) {
            return null;
        }

        return $totalMb - $machine->memory_used_mb - max(256, intdiv($totalMb, 10));
    }

    /**
     * Why copies of this app wouldn't be safe, or null when they would be.
     *
     * @param  array<string, mixed>|null  $spec
     */
    public static function unsafe(Machine $machine, string $app, ?array $spec): ?string
    {
        if ($spec === null || ! AppDeploys::isApp($spec)) {
            return 'Only apps ServerOS builds or runs from an image can run as several copies.';
        }
        if (filled($spec['compose_file'] ?? null)) {
            return 'This app runs from a Compose file. Set replicas there instead.';
        }
        if (self::isDatabase($machine, $app, $spec)) {
            return 'This app is a database. Copies of it would each keep their own data, so it runs as one.';
        }
        if (! empty($spec['volumes'])) {
            return 'This app keeps data in volumes, and copies would share it. Keep the data in a database or object storage instead.';
        }
        if (AppSchedules::of($machine, $app) !== []) {
            return 'This app runs scheduled commands, which have to run once. Move them to an app of their own first.';
        }
        if (! is_array($spec['health'] ?? null) || blank($spec['health']['path'] ?? null)) {
            return 'This app has no health check, so a new copy can’t be told to be up before it gets requests. Add one in its deploy settings.';
        }
        $domains = array_filter((array) ($spec['domains'] ?? []), 'is_string');
        if ($domains === [] || $machine->proxy === 'none') {
            return 'Copies share requests through ServerOS’s reverse proxy, so the app needs a domain it serves.';
        }

        return null;
    }

    /**
     * Why the app can't be scaled at all here, or null when it can.
     *
     * @param  array<string, mixed>|null  $spec
     */
    public static function unavailable(Machine $machine, string $app, ?array $spec): ?string
    {
        if (! DaemonJobQueue::canScale($machine)) {
            return $machine->name.'’s daemon is too old to run an app as several copies. It updates itself, or run “sudo serverosd update” on the server.';
        }

        return self::unsafe($machine, $app, $spec);
    }

    /** @param  array<string, mixed>  $spec */
    private static function isDatabase(Machine $machine, string $app, array $spec): bool
    {
        $image = ImageDeploy::of($spec)['reference'] ?? null;
        $name = $image !== null ? $image->repository : (is_string($spec['build']['image'] ?? null) ? $spec['build']['image'] : null);
        if ($name !== null) {
            $last = strtolower(preg_replace('/[:@].*$/', '', substr((string) strrchr('/'.$name, '/'), 1)) ?? '');
            if (in_array($last, self::DATABASES, true)) {
                return true;
            }
        }
        $found = AppReleases::find($machine, $app);

        return ($found['kind'] ?? null) === 'database';
    }

    /** How many copies the app runs now, as the machine last said. */
    public static function running(Machine $machine, string $app): int
    {
        $job = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('service', $app)
            ->whereIn('kind', ['deploy', 'rollback', 'scale'])
            ->where('state', 'succeeded')
            ->orderByDesc('finished_at')
            ->orderByDesc('created_at')
            ->first();
        $replicas = $job?->result['replicas'] ?? null;

        return is_int($replicas) && $replicas > 0 ? $replicas : 1;
    }

    /** A scale of the app the machine is still working on. */
    public static function pending(Machine $machine, string $app): ?DaemonJob
    {
        return DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('service', $app)
            ->where('kind', 'scale')
            ->whereIn('state', ['queued', 'running'])
            ->where('created_at', '>=', now()->subMinutes(30))
            ->latest()
            ->get()
            ->first(fn (DaemonJob $job) => ! $job->isStale());
    }

    /**
     * What one more copy is counted as needing, in MB: its memory limit,
     * or what its copies use now with a quarter on top.
     *
     * @param  list<string>  $keys  the app's containers
     */
    public static function perCopyMb(Machine $machine, string $app, array $keys): int
    {
        $limit = AppLimits::setting($machine, $app)['memoryMb'] ?? 0;
        $stats = $machine->service_stats ?? [];
        $used = collect($keys)->map(fn (string $key) => $stats[$key]['memUsed'] ?? null)->filter(fn ($v) => is_numeric($v));
        $usedMb = $used->isEmpty() ? 0 : (int) ceil(((float) $used->avg()) / 1048576 * 1.25);

        return max((int) $limit, $usedMb, self::MIN_COPY_MB);
    }

    /**
     * How many more copies fit in the machine's free memory, keeping a
     * tenth of it (256 MB at least) for everything else. Null when the
     * machine hasn't said how much it has.
     *
     * @param  list<string>  $keys
     */
    public static function fits(Machine $machine, string $app, array $keys): ?int
    {
        $spare = self::spareMb($machine);

        return $spare === null ? null : max(0, intdiv($spare, self::perCopyMb($machine, $app, $keys)));
    }

    /**
     * Where `$to` copies go: the app's own machine and each other machine
     * it may use. Machines no longer chosen go to 0. More copies go where
     * there's the most memory left (its own machine first on a tie); fewer
     * come off other machines first, the one running most, then its own
     * (never below 1). A machine that hasn't the memory gets none.
     *
     * @return array{here: int, nodes: array<int, int>, total: int}
     */
    public static function plan(Machine $machine, string $app, int $to): array
    {
        $setting = self::setting($machine, $app);
        $keys = self::containers($machine, $app);
        $per = self::perCopyMb($machine, $app, $keys);
        $here = self::running($machine, $app);
        $nodes = [];
        // Memory not reported counts as none.
        $room = ['here' => self::fits($machine, $app, $keys) ?? 0];
        $usable = AppNodes::candidates($machine, $app)->keyBy('id');
        foreach (AppNodes::rows($machine, $app) as $row) {
            $nodes[$row->node_machine_id] = in_array($row->state, ['failed', 'lost'], true) ? 0 : (int) $row->replicas;
        }
        foreach ($setting['nodes'] as $id) {
            $node = $usable->get($id);
            if ($node === null || ! $node->isReporting() || ! DaemonJobQueue::canRunElsewhere($node) || AppNodes::clashes($node, $app)) {
                continue;
            }
            $nodes[$id] ??= 0;
            $spare = self::spareMb($node);
            $room[$id] = $spare === null ? 0 : max(0, intdiv($spare, $per));
        }
        // Machines no longer chosen (or gone) give their copies up.
        foreach (array_keys($nodes) as $id) {
            if (! array_key_exists($id, $room)) {
                $nodes[$id] = 0;
            }
        }
        while ($here + array_sum($nodes) > $to) {
            $busiest = collect($nodes)->filter(fn (int $n) => $n > 0)->sortDesc()->keys()->first();
            if ($busiest !== null) {
                $nodes[$busiest]--;
            } elseif ($here > 1) {
                $here--;
            } else {
                break;
            }
        }
        while ($here + array_sum($nodes) < $to) {
            $best = collect($room)->filter(fn (int $r) => $r > 0)->sortDesc()->keys()->first();
            if ($best === null) {
                break;
            }
            $room[$best]--;
            if ($best === 'here') {
                $here++;
            } else {
                $nodes[(int) $best]++;
            }
        }

        return ['here' => $here, 'nodes' => $nodes, 'total' => $here + array_sum($nodes)];
    }

    /**
     * The app's containers on the machine now: its live release's own
     * and its copies, by service key.
     *
     * @return list<string>
     */
    public static function containers(Machine $machine, string $app): array
    {
        $live = AppReleases::live($machine)[$app] ?? null;
        $keys = [];
        foreach ($machine->inventory['services'] ?? [] as $service) {
            $release = is_array($service) ? AppReleases::parse($service['name'] ?? null) : null;
            if ($release === null || $release['app'] !== $app || ($live !== null && $release['commit'] !== $live)) {
                continue;
            }
            if (($service['status'] ?? null) === 'running' && is_string($service['key'] ?? null)) {
                $keys[] = $service['key'];
            }
        }

        return $keys;
    }

    /**
     * The job with the app's copies on it: as many as it should run, when
     * it's scaled and its daemon can. Without scaling the daemon keeps as
     * many as run already, which is one.
     *
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    public static function forJob(Machine $machine, array $job): array
    {
        // Copies for another machine's proxy say how many they are.
        if ($job['elsewhere'] ?? false) {
            return $job;
        }
        unset($job['replicas']);
        $app = (string) ($job['service'] ?? '');
        $setting = self::setting($machine, $app);
        if (! DaemonJobQueue::canScale($machine)) {
            return $job;
        }
        // Off, or no longer safe to copy: copies that still run go.
        if ($setting['mode'] === 'off' || self::unsafe($machine, $app, $job) !== null) {
            return self::running($machine, $app) > 1 ? [...$job, 'replicas' => 1] : $job;
        }

        // Auto, or copies spread over machines: the daemon keeps as many as
        // run here when the deploy starts.
        $spread = $setting['nodes'] !== [] || AppNodes::rows($machine, $app)->isNotEmpty();

        return $setting['mode'] === 'manual' && ! $spread ? [...$job, 'replicas' => $setting['replicas']] : $job;
    }

    /**
     * Records a decision. A hold or refusal for the same reason as the
     * one before it counts up that row instead of adding one.
     *
     * @param  array<string, mixed>|null  $metrics
     */
    public static function record(Machine $machine, string $app, string $action, int $from, int $to, string $reason, ?array $metrics = null, ?DaemonJob $job = null, ?User $user = null): AppScalingEvent
    {
        $last = AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)->latest('id')->first();
        // Holds that differ only in their numbers (CPU now) are the same hold.
        $shape = fn (string $text) => preg_replace('/\d+(\.\d+)?/', '#', $text);
        if ($last !== null && in_array($action, ['hold', 'refused'], true) && $last->action === $action
            && $shape($last->reason) === $shape($reason) && $last->from_replicas === $from) {
            $last->forceFill(['repeats' => $last->repeats + 1, 'reason' => mb_substr($reason, 0, 500), 'metrics' => $metrics, 'updated_at' => now()])->save();

            return $last;
        }

        $event = AppScalingEvent::query()->create([
            'machine_id' => $machine->id,
            'service' => $app,
            'action' => $action,
            'from_replicas' => $from,
            'to_replicas' => $to,
            'reason' => mb_substr($reason, 0, 500),
            'metrics' => $metrics,
            'daemon_job_id' => $job?->id,
            'user_id' => $user?->id,
        ]);

        $old = AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)
            ->orderByDesc('id')->skip(AppScalingEvent::KEEP)->value('id');
        if ($old !== null) {
            AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)->where('id', '<=', $old)->delete();
        }

        return $event;
    }

    /**
     * Asks the machine to run the app as `$to` copies, and logs why.
     *
     * @param  array<string, mixed>|null  $metrics
     *
     * @throws RuntimeException when the job can't be sent
     */
    public function scale(Machine $machine, string $app, int $from, int $to, User $user, string $action, string $reason, ?array $metrics = null, bool $auto = false): ?DaemonJob
    {
        $spread = self::setting($machine, $app)['nodes'] !== [] || AppNodes::rows($machine, $app)->isNotEmpty();
        if (! $spread) {
            $job = $this->queue->queue($machine, $user, 'scale', [
                'type' => 'scale',
                'service' => $app,
                'replicas' => $to,
                'drain_secs' => self::DRAIN_SECS,
            ], $app, 600, trigger: $auto ? self::TRIGGER : null, audit: false);
            self::record($machine, $app, $action, $from, $to, $reason, $metrics, $job, $auto ? null : $user);

            return $job;
        }

        // Over machines: each one that changes gets its own steps.
        $plan = self::plan($machine, $app, $to);
        $first = null;
        $where = [];
        if ($plan['here'] !== self::running($machine, $app)) {
            $first = $this->queue->queue($machine, $user, 'scale', [
                'type' => 'scale',
                'service' => $app,
                'replicas' => $plan['here'],
                'drain_secs' => self::DRAIN_SECS,
            ], $app, 600, trigger: $auto ? self::TRIGGER : null, audit: false);
            $where[] = "{$plan['here']} on {$machine->name}";
        }
        $nodes = Machine::query()->whereIn('id', array_keys($plan['nodes']))->get()->keyBy('id');
        foreach ($plan['nodes'] as $id => $count) {
            $node = $nodes->get($id);
            if ($node === null) {
                continue;
            }
            $job = app(AppNodes::class)->setTarget($machine, $app, $node, $count, $user);
            if ($job !== null) {
                $first ??= $job;
                $where[] = "{$count} on {$node->name}";
            }
        }
        if ($where !== []) {
            $reason .= ' '.ucfirst(implode(', ', $where)).'.';
        }
        if ($plan['total'] !== $to) {
            $reason .= " Only {$plan['total']} fit in the machines’ memory.";
        }
        self::record($machine, $app, $action, $from, $plan['total'], $reason, $metrics, $first, $auto ? null : $user);

        return $first;
    }

    /**
     * Saves the app's scaling, and starts or stops copies when that's
     * needed now: a manual number that differs from what runs, auto limits
     * that what runs is outside of, or scaling turned off with copies
     * running.
     *
     * @param  array<string, mixed>  $input
     * @return array{setting: array{mode: string, replicas: int, min: int, max: int, cpuTarget: int, userId: int|null, nodes: list<int>}, job: DaemonJob|null}
     *
     * @throws ValidationException
     */
    public function change(Machine $machine, string $app, array $input, User $user): array
    {
        $fail = fn (string $message, string $field = 'scaling') => throw ValidationException::withMessages([$field => $message]);
        $data = Validator::make($input, [
            'mode' => ['required', 'in:'.implode(',', self::MODES)],
            'replicas' => ['required_if:mode,manual', 'nullable', 'integer', 'between:1,'.self::MAX],
            'min' => ['required_if:mode,auto', 'nullable', 'integer', 'between:1,'.self::MAX],
            'max' => ['required_if:mode,auto', 'nullable', 'integer', 'between:1,'.self::MAX, 'gte:min'],
            'cpu_target' => ['required_if:mode,auto', 'nullable', 'integer', 'between:'.self::MIN_TARGET.','.self::MAX_TARGET],
            'nodes' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX],
            'nodes.*' => ['integer'],
        ], [
            'max.gte' => 'The most copies can’t be fewer than the least.',
            'replicas.between' => 'Run between 1 and '.self::MAX.' copies.',
            'cpu_target.between' => 'Aim for between '.self::MIN_TARGET.'% and '.self::MAX_TARGET.'% CPU.',
        ])->validate();

        $spec = AppDeploys::spec($machine, $app);
        if ($spec === null) {
            $fail("{$app} has no deploy to scale yet.");
        }
        if ($data['mode'] !== 'off' && ($reason = self::unavailable($machine, $app, $spec)) !== null) {
            $fail($reason);
        }

        $nodes = $data['mode'] === 'off' ? [] : array_values(array_unique(array_map('intval', (array) ($data['nodes'] ?? self::setting($machine, $app)['nodes']))));
        if ($nodes !== []) {
            $usable = AppNodes::candidates($machine, $app)->keyBy('id');
            if (AppNodes::project($machine, $app) === null) {
                $fail("Copies on other machines share a project’s private network. Add {$app} to a project first.", 'nodes');
            }
            if (! DaemonJobQueue::canRunElsewhere($machine)) {
                $fail("{$machine->name}’s daemon is too old to share {$app}’s requests with other machines. It updates itself, or run “sudo serverosd update” on the server.", 'nodes');
            }
            foreach ($nodes as $id) {
                $node = $usable->get($id);
                if ($node === null) {
                    $fail('Pick machines of the app’s project whose private network is up.', 'nodes');
                }
                if (AppNodes::clashes($node, $app)) {
                    $fail("{$node->name} runs an app of its own called {$app}, which copies would replace.", 'nodes');
                }
                if (! DaemonJobQueue::canRunElsewhere($node)) {
                    $fail("{$node->name}’s daemon is too old to run copies for another machine. It updates itself, or run “sudo serverosd update” on the server.", 'nodes');
                }
            }
        }

        $running = self::total($machine, $app);
        $want = match ($data['mode']) {
            'off' => 1,
            'manual' => (int) $data['replicas'],
            default => max((int) $data['min'], min((int) $data['max'], $running)),
        };
        // While a change is being made, even one that matches what runs now
        // could be undone by it: wait for it.
        if (self::changing($machine, $app)) {
            $fail("{$app} is already being scaled. Try again once that’s finished.");
        }
        $sorted = fn (array $ids) => collect($ids)->sort()->values()->all();
        $moved = $sorted($nodes) !== $sorted(self::setting($machine, $app)['nodes']);
        if ($want !== $running || $moved) {
            if (($busy = AppDeploys::busy($machine, $app)) !== null) {
                $fail("{$app} is ".($busy->kind === 'rollback' ? 'rolling back' : 'deploying').'. Change its copies once that’s finished.');
            }
            if (($reason = $this->queue->unavailable($machine, 'scale')) !== null) {
                $fail($reason);
            }
            if ($want > $running) {
                // One app's copies at a time on a machine, so two never size
                // into the same free memory.
                $other = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'scale')->where('service', '!=', $app)
                    ->whereIn('state', ['queued', 'running'])->where('created_at', '>=', now()->subMinutes(30))->get()
                    ->first(fn (DaemonJob $job) => ! $job->isStale());
                if ($other !== null) {
                    $fail("{$other->service} is being scaled on {$machine->name}. Add copies once that’s finished.");
                }
                $fits = $nodes === [] && AppNodes::rows($machine, $app)->isEmpty() ? self::fits($machine, $app, self::containers($machine, $app)) : null;
                if ($fits !== null && $want - $running > $fits) {
                    $per = self::perCopyMb($machine, $app, self::containers($machine, $app));
                    $fail($machine->name.' has memory for '.($fits === 0 ? 'no more copies' : ($fits === 1 ? '1 more copy' : "{$fits} more copies")).", at about {$per} MB each.", $data['mode'] === 'manual' ? 'replicas' : 'min');
                }
            }
        }

        $old = $machine->app_settings;
        $before = self::setting($machine, $app);
        $settings = $machine->app_settings ?? [];
        $settings[$app] = $settings[$app] ?? [];
        $settings[$app]['scaling'] = array_filter([
            'mode' => $data['mode'],
            'replicas' => $data['mode'] === 'manual' ? (int) $data['replicas'] : null,
            'min' => $data['mode'] === 'auto' ? (int) $data['min'] : ($before['mode'] === 'auto' ? $before['min'] : null),
            'max' => $data['mode'] === 'auto' ? (int) $data['max'] : ($before['mode'] === 'auto' ? $before['max'] : null),
            'cpu_target' => $data['mode'] === 'auto' ? (int) $data['cpu_target'] : ($before['mode'] === 'auto' ? $before['cpuTarget'] : null),
            // The autoscaler sends its jobs as whoever turned it on.
            'user_id' => $data['mode'] === 'auto' ? $user->id : null,
            'nodes' => $nodes === [] ? null : $nodes,
        ], fn ($v) => $v !== null);
        if ($data['mode'] === 'off') {
            unset($settings[$app]['scaling']);
        }
        $machine->forceFill(['app_settings' => $settings])->save();
        // New machines join the project's network.
        if ($moved && ($project = AppNodes::project($machine, $app)) !== null) {
            app(ProjectNetwork::class)->sync($project, $user);
        }

        $job = null;
        if ($want !== $running || $moved) {
            $reason = match ($data['mode']) {
                'off' => 'Scaling was turned off, so the app runs as one copy again.',
                'manual' => "Set to {$want} ".($want === 1 ? 'copy' : 'copies').'.',
                default => $want === $running
                    ? 'The machines it runs on changed.'
                    : ($want < $running
                    ? "Auto-scaling was set to {$data['min']} to {$data['max']} copies, fewer than run now."
                    : "Auto-scaling was set to {$data['min']} to {$data['max']} copies, more than run now."),
            };
            try {
                $job = $this->scale($machine, $app, $running, $want, $user, 'manual', $reason);
            } catch (RuntimeException $e) {
                $machine->forceFill(['app_settings' => $old])->save();
                $fail($e->getMessage());
            }
        } elseif ($before['mode'] !== $data['mode'] || $data['mode'] === 'auto') {
            self::record($machine, $app, 'manual', $running, $running, match ($data['mode']) {
                'off' => 'Scaling was turned off.',
                'manual' => "Set to {$want} ".($want === 1 ? 'copy' : 'copies').'.',
                default => "Auto-scaling is on: {$data['min']} to {$data['max']} copies, aiming for {$data['cpu_target']}% CPU a copy.",
            }, user: $user);
        }

        return ['setting' => self::setting($machine, $app), 'job' => $job];
    }

    /**
     * What the app's Scaling tab shows.
     *
     * @return array<string, mixed>
     */
    public static function props(Machine $machine, string $app): array
    {
        $spec = AppDeploys::spec($machine, $app);
        $keys = self::containers($machine, $app);
        $pending = self::pending($machine, $app);
        $setting = self::setting($machine, $app);
        $rows = AppNodes::rows($machine, $app)->keyBy('node_machine_id');
        $candidates = AppNodes::candidates($machine, $app);

        return [
            'setting' => [...$setting, 'userId' => null],
            'running' => self::total($machine, $app),
            'here' => self::running($machine, $app),
            'inProject' => AppNodes::project($machine, $app) !== null,
            // Machines copies can run on, and what runs on each.
            'nodes' => $candidates->map(function (Machine $node) use ($rows, $app) {
                /** @var AppRemote|null $row */
                $row = $rows->get($node->id);

                return [
                    'id' => $node->id,
                    'name' => $node->name,
                    'usable' => DaemonJobQueue::canRunElsewhere($node) && ! AppNodes::clashes($node, $app),
                    'copies' => $row === null || in_array($row->state, ['failed', 'lost'], true) ? 0 : (int) $row->replicas,
                    'state' => $row?->state,
                    'error' => $row?->error,
                ];
            })->concat($rows->reject(fn ($row) => $candidates->contains('id', $row->node_machine_id))->map(fn ($row) => [
                'id' => $row->node_machine_id,
                'name' => $row->node->name,
                'usable' => false,
                'copies' => in_array($row->state, ['failed', 'lost'], true) ? 0 : (int) $row->replicas,
                'state' => $row->state,
                'error' => $row->error,
            ]))->values()->all(),
            'changing' => AppNodes::busy($machine, $app),
            'seen' => count($keys),
            'unavailable' => self::unavailable($machine, $app, $spec),
            'pending' => $pending === null ? null : ['id' => $pending->id, 'replicas' => $pending->command['job']['replicas'] ?? null, 'state' => $pending->state],
            'fits' => self::fits($machine, $app, $keys),
            'perCopyMb' => self::perCopyMb($machine, $app, $keys),
            'cpu' => Autoscaler::utilization($machine, $app, Autoscaler::groups($machine, $app), now()->getTimestamp() - 120),
            'max' => self::MAX,
            'events' => AppScalingEvent::query()->with(['job:id,state,error', 'user:id,name'])
                ->where('machine_id', $machine->id)->where('service', $app)
                ->latest('id')->limit(50)->get()
                ->map(fn (AppScalingEvent $e) => [
                    'id' => $e->id,
                    'action' => $e->action,
                    'from' => $e->from_replicas,
                    'to' => $e->to_replicas,
                    'reason' => $e->reason,
                    'cpu' => is_numeric($e->metrics['cpu'] ?? null) ? (float) $e->metrics['cpu'] : null,
                    'repeats' => $e->repeats,
                    'jobId' => $e->daemon_job_id,
                    'jobState' => $e->job?->state,
                    'jobError' => is_string($e->job?->error['message'] ?? null) ? $e->job->error['message'] : null,
                    'by' => $e->user?->name,
                    'at' => $e->created_at?->toIso8601String(),
                    'lastAt' => $e->updated_at?->toIso8601String(),
                ])->all(),
            'samplesEvery' => ServiceSample::EVERY_SECONDS,
        ];
    }
}
