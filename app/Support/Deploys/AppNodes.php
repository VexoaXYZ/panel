<?php

namespace App\Support\Deploys;

use App\Jobs\FinishAppCopiesStep;
use App\Models\AppRemote;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectMachine;
use App\Models\ProjectNode;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use App\Support\Projects\ProjectNetwork;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * An app's copies on other machines of its project. The app's own machine
 * (the "entry") keeps its domains and its proxy; copies elsewhere run as a
 * release without domains (`elsewhere`), on 127.0.0.1 ports their machine
 * offers on the project's WireGuard network (`expose`), and the entry's
 * proxy is told those addresses (`upstreams`).
 *
 * Every change is a few daemon jobs in order, so nothing is ever sent
 * requests before it answers, or stopped while it's still sent any:
 *
 * - more copies on a machine: start them there (deploy, or scale), offer
 *   their ports on the network, then add them to the entry's proxy, and
 *   count them once it says so;
 * - fewer: take them out of the entry's proxy, then scale down there (to
 *   0 stops them all);
 * - a new version (after the entry deploys or rolls back): start it there
 *   beside the old one (`keep_previous`), offer its ports, swap the entry's
 *   proxy over to them, then retire the old one there;
 * - copies moving to other machines: the new ones serve before the old
 *   ones are taken away (`replacing`).
 *
 * One list goes to the entry's proxy at a time, so an older one never lands
 * after a newer one; a change made meanwhile waits for it (`proxy_owed`).
 *
 * Each row's `state` is the step it's on and `job_id` the job it waits for;
 * jobFinished() and networkFinished() move it on. A machine that stops reporting
 * is taken out of the proxy (checkNodes()).
 */
final class AppNodes
{
    public const string TRIGGER = 'scale-node';

    /** How long a machine may go quiet before its copies stop being sent requests. */
    public const int LOST_AFTER = 120;

    /** How long copies wait for the ones replacing them before they're kept after all. */
    public const int REPLACE_WITHIN = 1800;

    /**
     * When the panel itself is late hearing from machines: no machine's
     * report got through in this long (panelLate()).
     */
    public const int INGEST_QUIET = 60;

    /**
     * How long the minute's checks may go without running before the gap
     * counts as one in reports too: two runs missed, at least.
     */
    public const int CHECKS_QUIET = 150;

    /** Job kinds that change what runs of an app on a machine. */
    private const array GUARDED = ['deploy', 'release', 'rollback', 'scale', 'retire', 'upstreams', 'service_action', 'service_remove', 'service_repair', 'image_update', 'adopt'];

    /** Seconds a step waits for another one of the same app to let go. */
    public static int $lockWait = 30;

    /** Seconds the gateway waits for it before the step goes to the queue. */
    public const int INGEST_WAIT = 2;

    /** @var array<string, true> app locks this process holds */
    private static array $holding = [];

    public function __construct(private readonly DaemonJobQueue $queue, private readonly ProjectNetwork $network) {}

    /**
     * Runs `$work` holding the lock on the app's copies elsewhere, so two
     * steps never move the same rows at once. It's held again freely by
     * what runs inside it. The autoscaler and a save take
     * AppScaling::lock() first, then this one, never the other way round.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws LockTimeoutException
     */
    public static function locked(Machine $entry, string $app, callable $work, ?int $wait = null): mixed
    {
        $key = 'app-nodes:'.$entry->id.':'.$app;
        if (isset(self::$holding[$key])) {
            return $work();
        }
        $lock = Cache::lock($key, 120);
        $lock->block($wait ?? self::$lockWait);
        self::$holding[$key] = true;
        try {
            return $work();
        } finally {
            unset(self::$holding[$key]);
            $lock->release();
        }
    }

    /**
     * Why a job sent to `$machine` by anything but this class can't go:
     * it would change copies of another machine's app, which only that app
     * keeps in step. Null when it can.
     *
     * @param  array<string, mixed>  $job
     */
    public static function copyRefusal(Machine $machine, string $kind, array $job, ?string $service): ?string
    {
        if (! in_array($kind, self::GUARDED, true) || ! filled(config('daemon.multi_server_since'))) {
            return null;
        }
        $name = $service ?? (is_string($job['service'] ?? null) ? $job['service'] : null);
        if ($name === null || $name === '') {
            return null;
        }
        // A service key (a container) names its app through the container's name.
        $app = $name;
        foreach ((array) ($machine->inventory['services'] ?? []) as $listed) {
            if (is_array($listed) && ($listed['key'] ?? null) === $name) {
                $app = AppReleases::parse(is_string($listed['name'] ?? null) ? $listed['name'] : null)['app'] ?? null;
                break;
            }
        }
        $row = $app === null ? null : AppRemote::query()->where('node_machine_id', $machine->id)->where('service', $app)->with('machine')->first();
        if ($row === null) {
            return null;
        }
        $line = __(':app on :machine is a copy of :app on :entry, which keeps it in step. Change it on :entry, or take it off :machine on that app’s Scaling tab.', [
            'app' => $app, 'machine' => $machine->name, 'entry' => $row->machine->name,
        ]);

        return is_string($line) ? $line : $app;
    }

    /**
     * The app whose copies `$app` on `$machine` are, for its page: which
     * machine runs it. Null when it's an app of its own there.
     *
     * @return array{app: string, machineId: int, machine: string}|null
     */
    public static function copyOf(Machine $machine, string $app): ?array
    {
        if (! filled(config('daemon.multi_server_since'))) {
            return null;
        }
        $entry = AppRemote::query()->where('node_machine_id', $machine->id)->where('service', $app)->with('machine')->first()?->machine;

        return $entry === null ? null : ['app' => $app, 'machineId' => $entry->id, 'machine' => $entry->name];
    }

    /** The project the app belongs to on its machine, which its copies elsewhere share a network with. */
    public static function project(Machine $entry, string $app): ?Project
    {
        return ProjectNode::query()->where('machine_id', $entry->id)->where('name', $app)->with('project')->first()?->project;
    }

    /**
     * Machines the app's copies can run on besides its own: the project's
     * other machines whose network is up, in its workspace.
     *
     * @return Collection<int, Machine>
     */
    public static function candidates(Machine $entry, string $app): Collection
    {
        $project = self::project($entry, $app);
        if ($project === null) {
            return collect();
        }

        return $project->members()->where('state', 'up')->where('machine_id', '!=', $entry->id)->with('machine')->get()
            ->map(fn (ProjectMachine $member) => $member->machine)
            ->filter(fn (?Machine $machine) => $machine !== null && $machine->workspace_id === $entry->workspace_id)
            ->values();
    }

    /** @var array<string, Collection<int, AppRemote>>|null rows read while remembering() */
    private static ?array $remembered = null;

    /** @return Collection<int, AppRemote> */
    public static function rows(Machine $entry, string $app): Collection
    {
        $read = fn () => AppRemote::query()->where('machine_id', $entry->id)->where('service', $app)->with('node')->orderBy('id')->get();
        if (self::$remembered === null) {
            return $read();
        }

        return self::$remembered[$entry->id.'|'.$app] ??= $read();
    }

    /**
     * Runs `$read` with each app's rows read once, for work that only reads
     * them (the autoscaler deciding).
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public static function remembering(callable $read): mixed
    {
        $outer = self::$remembered;
        self::$remembered ??= [];
        try {
            return $read();
        } finally {
            self::$remembered = $outer;
        }
    }

    /** Copies running on other machines. */
    public static function replicas(Machine $entry, string $app): int
    {
        return (int) self::rows($entry, $app)->filter(fn (AppRemote $row) => ! in_array($row->state, ['failed', 'lost'], true))->sum('replicas');
    }

    /** A step under way for the app on another machine. */
    public static function busy(Machine $entry, string $app): bool
    {
        return self::rows($entry, $app)->contains(fn (AppRemote $row) => $row->busy());
    }

    /**
     * What the entry's proxy should send to now: every copy elsewhere that
     * serves, at its machine's address on the app's project network.
     *
     * @return list<string>
     */
    public static function remoteList(Machine $entry, string $app): array
    {
        $rows = self::rows($entry, $app);
        $project = $rows->isEmpty() ? null : self::project($entry, $app);
        $addresses = $project === null ? collect() : $project->members()->get()
            ->mapWithKeys(fn (ProjectMachine $member) => [$member->machine_id => $member->setRelation('project', $project)->address()]);
        $remote = [];
        foreach ($rows as $row) {
            $address = $addresses->get($row->node_machine_id);
            foreach ($address === null ? [] : $row->serving() as $port) {
                $remote[] = "{$address}:{$port}";
            }
        }

        return $remote;
    }

    /** Whether the list a job sent is what the entry's proxy should send to now. */
    private static function sentNow(DaemonJob $job, Machine $entry, string $app): bool
    {
        $sent = array_values(array_filter((array) ($job->command['job']['remote'] ?? []), 'is_string'));
        $now = self::remoteList($entry, $app);
        sort($sent);
        sort($now);

        return $sent === $now;
    }

    /**
     * Ports the project network offers on a machine for app copies there:
     * what the entry sends to, what's starting, and the version a roll
     * hasn't retired yet.
     *
     * @return list<int>
     */
    public static function exposedOn(int $projectId, int $nodeId): array
    {
        $apps = ProjectNode::query()->where('project_id', $projectId)->get(['machine_id', 'name']);
        $ports = [];
        foreach (AppRemote::query()->where('node_machine_id', $nodeId)->get() as $row) {
            if (! $apps->contains(fn (ProjectNode $node) => $node->machine_id === $row->machine_id && $node->name === $row->service)) {
                continue;
            }
            $ports = [...$ports, ...($row->ports ?? []), ...($row->pending_ports ?? []), ...($row->old_ports ?? [])];
        }

        return array_values(array_unique(array_map('intval', $ports)));
    }

    /**
     * Moves the app's copies on `node` to `target`, starting from what runs
     * there now.
     *
     * @throws RuntimeException when the first job can't be sent
     */
    public function setTarget(Machine $entry, string $app, Machine $node, int $target, User $user): ?DaemonJob
    {
        try {
            return self::locked($entry, $app, fn () => $this->setTargetNow($entry, $app, $node, $target, $user), 10);
        } catch (LockTimeoutException) {
            throw new RuntimeException(ScalingReason::of(':app’s copies on :machine are still changing.', ['app' => $app, 'machine' => $node->name])->translated());
        }
    }

    private function setTargetNow(Machine $entry, string $app, Machine $node, int $target, User $user): ?DaemonJob
    {
        if ($node->workspace_id !== $entry->workspace_id) {
            throw new RuntimeException(ScalingReason::of(':machine is in another workspace.', ['machine' => $node->name])->translated());
        }
        $row = AppRemote::query()->firstOrNew(['machine_id' => $entry->id, 'service' => $app, 'node_machine_id' => $node->id]);
        $have = $row->exists && ! in_array($row->state, ['failed', 'lost'], true) ? (int) $row->replicas : 0;
        if ($row->exists && $row->busy()) {
            throw new RuntimeException(ScalingReason::of(':app’s copies on :machine are still changing.', ['app' => $app, 'machine' => $node->name])->translated());
        }
        // Copies that failed or were lost may still be in the proxy's list:
        // new ones there would be sent requests before they answer.
        if ($row->exists && in_array($row->state, ['failed', 'lost'], true) && ($row->proxy_owed || $row->job_id !== null)) {
            throw new RuntimeException(ScalingReason::of(':app’s copies on :machine are still being taken out of its proxy. Try again in a moment.', ['app' => $app, 'machine' => $node->name])->translated());
        }
        if ($target === $have) {
            return null;
        }
        if ($target > $have) {
            $live = self::liveRelease($entry, $app) ?? throw new RuntimeException(ScalingReason::of(':app has no deploy to copy.', ['app' => $app])->translated());
            if ($have > 0 && $row->release_id === $live['id']) {
                $sharedStorage = AppScaling::setting($entry, $app)['sharedStorage'];
                $cmd = ['type' => 'scale', 'service' => $app, 'replicas' => $target, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true];
                if ($sharedStorage) {
                    $cmd['shared_storage'] = true;
                }
                $job = $this->send($node, $user, 'scale', $cmd, $app);
                $state = 'starting';
            } else {
                // A different version there: the new one starts beside it,
                // and the old one goes once the entry has moved over.
                $job = $this->deploy($live, $app, $node, $target, $have > 0, $user);
                $state = $have > 0 ? 'rolling' : 'starting';
            }
            $row->forceFill(['state' => $state, 'target' => $target, 'job_id' => $job->id, 'release_id' => $live['id'], 'error' => null])->save();

            return $job;
        }

        // Fewer: the entry stops sending to them first.
        $before = ['state' => $row->state, 'target' => $row->target, 'ports' => $row->ports];
        $row->forceFill([
            'state' => $target === 0 ? 'removing' : 'draining',
            'target' => $target,
            'ports' => array_slice($row->serving(), 0, $target),
            'error' => null,
        ])->save();
        try {
            return $this->pushUpstreams($entry, $app, $user, waiting: [$row->id]);
        } catch (RuntimeException $e) {
            $row->forceFill($before)->save();
            throw $e;
        }
    }

    /**
     * Tells the entry's proxy where every copy elsewhere is. Rows listed in
     * `waiting` take their next step once it's done.
     *
     * One list is on its way at a time: the daemon may apply two at once in
     * any order, and an older one landing last would send requests to
     * copies already gone. While one is on its way the rows wait for it to
     * finish (`proxy_owed`), then go with the next; it's returned. Copies
     * taken away meanwhile (their rows are gone) go with the next too: when
     * it finishes, a list that's out of date by then goes again.
     *
     * @param  list<int>  $waiting
     *
     * @throws RuntimeException when the list can't be sent
     */
    public function pushUpstreams(Machine $entry, string $app, User $user, array $waiting = []): DaemonJob
    {
        try {
            return Cache::lock('app-upstreams:'.$entry->id.':'.$app, 30)->block(10, function () use ($entry, $app, $user, $waiting) {
                if (($active = self::pushing($entry, $app)) !== null) {
                    AppRemote::query()->whereIn('id', $waiting)->update(['job_id' => null, 'proxy_owed' => true]);

                    return $active;
                }
                $job = $this->send($entry, $user, 'upstreams', ['type' => 'upstreams', 'service' => $app, 'remote' => self::remoteList($entry, $app)], $app);
                self::listed($entry);
                // Rows that were waiting for a list go with this one. A failed
                // machine's copies stop once it's applied.
                $owed = AppRemote::query()->where('machine_id', $entry->id)->where('service', $app)
                    ->where(fn ($query) => $query->whereIn('id', $waiting)->orWhere(fn ($query) => $query->where('proxy_owed', true)->whereNull('job_id')));
                (clone $owed)->where('state', 'failed')->update(['state' => 'evicting']);
                $owed->update(['job_id' => $job->id, 'proxy_owed' => false]);

                return $job;
            });
        } catch (LockTimeoutException) {
            throw new RuntimeException(ScalingReason::of(':app’s proxy on :machine is being changed. Try again in a moment.', ['app' => $app, 'machine' => $entry->name])->translated());
        }
    }

    /** Notes that the entry was sent a list, so retryOwed() checks it for a day, rows or not. */
    private static function listed(Machine $entry): void
    {
        $since = now()->subDay()->getTimestamp();
        $ids = array_filter([...self::listedAt(), $entry->id => now()->getTimestamp()], fn (int $at) => $at >= $since);
        Cache::put('app-nodes:listed', $ids, now()->addDay());
    }

    /** @return array<int, int> when each entry was last sent a list */
    private static function listedAt(): array
    {
        $ids = Cache::get('app-nodes:listed');

        return is_array($ids) ? array_filter($ids, 'is_int') : [];
    }

    /** @return list<int> entries sent a list in the last day */
    private static function listedEntries(): array
    {
        $since = now()->subDay()->getTimestamp();

        return array_keys(array_filter(self::listedAt(), fn (int $at) => $at >= $since));
    }

    /** The list of copies on its way to the entry's proxy, if one is. */
    public static function pushing(Machine $entry, string $app): ?DaemonJob
    {
        return DaemonJob::query()->where('machine_id', $entry->id)->where('service', $app)->where('kind', 'upstreams')
            ->whereIn('state', ['queued', 'running'])->where('created_at', '>=', now()->subMinutes(30))->latest()->get()
            ->first(fn (DaemonJob $job) => ! $job->isStale());
    }

    /**
     * After the entry deploys or rolls back (a new version, or new
     * settings): the copies elsewhere follow, each machine without a gap.
     * Copies busy with a step follow once it's done.
     */
    public function roll(Machine $entry, string $app, User $user): void
    {
        self::locked($entry, $app, function () use ($entry, $app, $user) {
            foreach (self::rows($entry, $app) as $row) {
                $this->follow($row, $user);
            }
        });
    }

    /**
     * Starts moving a machine's copies to the entry's live release, when
     * they're on another. Copies of an app that's no longer safe to copy
     * (it keeps data in a volume, runs schedules, or has no domain) are
     * taken away instead, as its own machine runs it as one; so are copies on a
     * machine that's in another workspace now, which is never sent the app.
     */
    private function follow(AppRemote $row, User $user): void
    {
        $entry = $row->machine;
        $node = $row->node;
        if ($node->workspace_id !== $entry->workspace_id) {
            $this->drop($row, $user);

            return;
        }
        if ($row->state !== 'serving' || $row->replicas < 1) {
            return;
        }
        $live = self::liveRelease($entry, $row->service);
        if ($live === null) {
            $this->unfollowable($row, $user);

            return;
        }
        if ($row->release_id === $live['id']) {
            return;
        }
        if (($unsafe = AppScaling::unsafeReason($entry, $row->service, $live['spec'])) !== null) {
            $total = AppScaling::total($entry, $row->service);
            try {
                $this->setTarget($entry, $row->service, $node, 0, $user);
                AppScaling::record($entry, $row->service, 'down', $total, $total - (int) $row->replicas, ScalingReason::of('Copies on :machine are stopped rather than updated.', ['machine' => $node->name])->then($unsafe));
            } catch (RuntimeException $e) {
                $this->fail($row, $e->getMessage(), $user);
            }

            return;
        }
        try {
            $job = $this->deploy($live, $row->service, $node, (int) $row->replicas, true, $user);
            $row->forceFill(['state' => 'rolling', 'job_id' => $job->id, 'target' => $row->replicas, 'release_id' => $live['id'], 'error' => null])->save();
        } catch (RuntimeException $e) {
            $this->fail($row, $e->getMessage(), $user);
        }
    }

    /**
     * The app rolled back to a release that can't be found among its
     * deploys: its copies can't follow, and mustn't go on serving the
     * version it left, so they're taken away, and the log says so.
     */
    private function unfollowable(AppRemote $row, User $user): void
    {
        $entry = $row->machine;
        $rollback = self::liveJob($entry, $row->service);
        if ($rollback === null || $rollback->kind !== 'rollback' || $rollback->id === $row->release_id) {
            return;
        }
        $total = AppScaling::total($entry, $row->service);
        try {
            $this->setTarget($entry, $row->service, $row->node, 0, $user);
            AppScaling::record($entry, $row->service, 'down', $total, $total - (int) $row->replicas,
                ScalingReason::of('Copies on :machine are stopped: the release :app rolled back to can’t be found, so they can’t follow it.', ['machine' => $row->node->name, 'app' => $row->service]));
        } catch (RuntimeException $e) {
            $this->fail($row, $e->getMessage(), $user);
        }
    }

    /** Forgets a machine's copies without sending it anything: the entry's proxy stops sending to them. */
    private function drop(AppRemote $row, User $user): void
    {
        $entry = $row->machine;
        $app = $row->service;
        $row->delete();
        try {
            $this->pushUpstreams($entry, $app, $user);
        } catch (RuntimeException $e) {
            report($e);
        }
    }

    /**
     * A daemon job of a step finished: the rows waiting on it move on,
     * each app's under its lock. The gateway calls this as it takes the
     * job's answer, so it waits only INGEST_WAIT for the lock; an app whose
     * lock is held then goes to the queue (FinishAppCopiesStep).
     */
    public function jobFinished(DaemonJob $job): void
    {
        /** @var array<string, array{0: Machine, 1: string}> $apps */
        $apps = [];
        // Edge/multi-entry upstreams jobs are owned by load balancing, never
        // entry-proxy replay: they only let an old version waiting on them go.
        if ($job->kind === 'upstreams' && ($job->command['job']['edge'] ?? false) === true) {
            $this->proxiesFinished($job);

            return;
        }
        // The app's own machine runs other ports now: edge proxies and load
        // balancers that send to its copies directly follow, rows or not.
        if (in_array($job->kind, ['deploy', 'rollback', 'scale'], true) && $job->state === 'succeeded' && is_string($job->service)
            && ! ($job->command['job']['elsewhere'] ?? false) && ($owner = $this->userFor($job)) !== null) {
            app(AppLoadBalancing::class)->syncIfActive($job->machine, $job->service, $owner);
        }
        // The app's own machine deployed, rolled back, or took a list.
        if (in_array($job->kind, ['deploy', 'rollback', 'upstreams'], true) && is_string($job->service) && ! ($job->command['job']['elsewhere'] ?? false)
            && ($job->kind === 'upstreams' || AppRemote::query()->where('machine_id', $job->machine_id)->where('service', $job->service)->exists())) {
            $apps[$job->machine_id.'|'.$job->service] = [$job->machine, $job->service];
        }
        foreach (AppRemote::query()->where('job_id', $job->id)->with('machine')->get() as $row) {
            $apps[$row->machine_id.'|'.$row->service] ??= [$row->machine, $row->service];
        }
        if ($apps === [] || $this->userFor($job) === null) {
            return;
        }
        foreach ($apps as [$entry, $app]) {
            try {
                self::locked($entry, $app, fn () => $this->jobFinishedNow($job, $entry, $app), min(self::INGEST_WAIT, self::$lockWait));
            } catch (LockTimeoutException) {
                FinishAppCopiesStep::dispatch($job->id, $entry->id, $app);
            }
        }
    }

    /**
     * jobFinished() for one app, waiting for its lock as long as any step
     * does. One that can't be had in time is left to checkNodes(), which
     * finds the step stuck.
     */
    public function jobFinishedFor(DaemonJob $job, Machine $entry, string $app): void
    {
        try {
            self::locked($entry, $app, fn () => $this->jobFinishedNow($job, $entry, $app));
        } catch (LockTimeoutException $e) {
            report($e);
        }
    }

    private function userFor(DaemonJob $job): ?User
    {
        return $job->user ?? $job->machine->workspace?->owner;
    }

    private function jobFinishedNow(DaemonJob $job, Machine $entry, string $app): void
    {
        $user = $this->userFor($job);
        if ($user === null) {
            return;
        }
        $own = $job->machine_id === $entry->id && $job->service === $app;
        if ($own && in_array($job->kind, ['deploy', 'rollback'], true) && $job->state === 'succeeded' && self::rows($entry, $app)->isNotEmpty()) {
            $this->roll($entry, $app, $user);
        }

        foreach (AppRemote::query()->where('job_id', $job->id)->where('machine_id', $entry->id)->where('service', $app)->with(['machine', 'node'])->get() as $row) {
            if ($job->state !== 'succeeded') {
                if ($job->kind === 'upstreams' && in_array($row->state, ['evicting', 'lost'], true)) {
                    // The proxy may still send to them: they keep running, and
                    // the list goes again (checkNodes).
                    $row->forceFill(['state' => $row->state === 'lost' ? 'lost' : 'failed', 'job_id' => null, 'proxy_owed' => true])->save();

                    continue;
                }
                $this->fail($row, is_string($job->error['message'] ?? null) ? $job->error['message'] : ScalingReason::of('The machine couldn’t make the change.'), $user, routed: $job->kind === 'upstreams');

                continue;
            }
            try {
                $this->advance($row, $job, $user);
            } catch (RuntimeException $e) {
                $this->fail($row, $e->getMessage(), $user);
            }
        }

        if ($own && $job->kind === 'upstreams') {
            // Changes made while this list was on its way go now: rows
            // waiting for a list, and copies taken away meanwhile, which
            // only a list out of date shows.
            $waiting = $job->state === 'succeeded' && AppRemote::query()->where('machine_id', $entry->id)->where('service', $app)
                ->where('proxy_owed', true)->whereNull('job_id')->exists();
            if ($waiting || ! self::sentNow($job, $entry, $app)) {
                try {
                    $this->pushUpstreams($entry, $app, $user);
                } catch (RuntimeException $e) {
                    report($e);
                }
            }
        }
        $this->resume($entry, $app, $user);
    }

    private function advance(AppRemote $row, DaemonJob $job, User $user): void
    {
        $result = is_array($job->result) ? $job->result : [];
        $ports = self::portsOf($result);
        $project = self::project($row->machine, $row->service);

        switch ($row->state) {
            case 'starting':
            case 'rolling':
                $row->forceFill([
                    'state' => $row->state === 'starting' ? 'exposing' : 'roll_exposing',
                    'pending_ports' => $ports,
                    'replicas' => count($ports),
                    'commit' => is_string($result['commit'] ?? null) ? $result['commit'] : $row->commit,
                    'job_id' => null,
                ])->save();
                // Sent requests only once the network job offering exactly these is done.
                $offered = $this->offer($project, $row->node, $user);
                if ($offered === null) {
                    throw new RuntimeException(ScalingReason::of(':machine’s private network couldn’t be brought up to offer them.', ['machine' => $row->node->name])->translated());
                }
                $row->forceFill(['job_id' => $offered->id])->save();
                break;

            case 'adding':
                // The entry sends to them now: they count.
                $row->forceFill(['state' => 'serving', 'job_id' => null])->save();
                app(AppLoadBalancing::class)->syncIfActive($row->machine, $row->service, $user);
                $this->follow($row, $user);
                break;

            case 'lost':
                // Its proxy stopped sending to them.
                $row->forceFill(['job_id' => null])->save();
                break;

            case 'swapping':
                // The entry sends to the new version now. Edge proxies and
                // machines serving the domains themselves may still send to
                // the old one: they move over first, and it goes once each
                // has said so (proxiesFinished()).
                $told = app(AppLoadBalancing::class)->routeRoll($row->machine, $row->service, $user);
                if ($told !== []) {
                    $row->forceFill(['state' => 'unrouting', 'job_id' => $told[array_key_last($told)]])->save();
                    break;
                }
                $this->retire($row, $user);
                break;

            case 'retiring':
                $row->forceFill(['state' => 'serving', 'old_ports' => null, 'job_id' => null])->save();
                $this->offer($project, $row->node, $user);
                app(AppLoadBalancing::class)->syncIfActive($row->machine, $row->service, $user);
                $this->follow($row, $user);
                break;

            case 'draining':
            case 'removing':
                $scale = $this->send($row->node, $user, 'scale', [
                    'type' => 'scale', 'service' => $row->service, 'replicas' => $row->target,
                    'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true,
                ], $row->service);
                $row->forceFill(['state' => $row->state === 'draining' ? 'shrinking' : 'stopping', 'job_id' => $scale->id])->save();
                break;

            case 'shrinking':
                $row->forceFill(['state' => 'serving', 'ports' => $ports, 'replicas' => count($ports), 'job_id' => null])->save();
                $this->offer($project, $row->node, $user);
                app(AppLoadBalancing::class)->syncIfActive($row->machine, $row->service, $user);
                $this->follow($row, $user);
                break;

            case 'evicting':
                // Out of the proxy now: safe to stop.
                $row->forceFill(['state' => 'failed', 'job_id' => null])->save();
                $this->stopThere($row, $user);
                $this->offer($project, $row->node, $user);
                app(AppLoadBalancing::class)->syncIfActive($row->machine, $row->service, $user);
                break;

            case 'stopping':
                $entry = $row->machine;
                $service = $row->service;
                $node = $row->node;
                $row->delete();
                $this->offer($project, $node, $user);
                app(AppLoadBalancing::class)->syncIfActive($entry, $service, $user);
                break;
        }
    }

    /** The old version of a machine's copies goes: nothing sends to it any more. */
    private function retire(AppRemote $row, User $user): void
    {
        $retire = $this->send($row->node, $user, 'retire', ['type' => 'retire', 'service' => $row->service], $row->service);
        $row->forceFill(['state' => 'retiring', 'job_id' => $retire->id])->save();
    }

    /**
     * An edge proxy, or a machine serving the app's domains itself, took a
     * new list of copies. Copies whose old version waits for every such
     * proxy to move over (`unrouting`) are retired once none is still on
     * its way. A proxy that failed to take it is left to the next sync: the
     * old version can't be kept forever.
     */
    private function proxiesFinished(DaemonJob $job): void
    {
        if (! is_string($job->service)) {
            return;
        }
        $rows = AppRemote::query()->where('service', $job->service)->where('state', 'unrouting')->with(['machine', 'node'])->get();
        foreach ($rows->unique(fn (AppRemote $row) => $row->machine_id) as $first) {
            $entry = $first->machine;
            $user = $this->userFor($job);
            if ($user === null) {
                continue;
            }
            try {
                self::locked($entry, $job->service, function () use ($entry, $job, $user) {
                    if (AppLoadBalancing::routing($entry, (string) $job->service)) {
                        return;
                    }
                    foreach (AppRemote::query()->where('machine_id', $entry->id)->where('service', $job->service)->where('state', 'unrouting')->with(['machine', 'node'])->get() as $row) {
                        try {
                            $this->retire($row, $user);
                        } catch (RuntimeException $e) {
                            $this->fail($row, $e->getMessage(), $user);
                        }
                    }
                }, min(self::INGEST_WAIT, self::$lockWait));
            } catch (LockTimeoutException $e) {
                // checkNodes() finds it waiting and retires it.
                report($e);
            }
        }
    }

    /**
     * A network job finished on a machine: copies it was offering are sent
     * requests now, or, if it failed, stop waiting for it.
     */
    public function networkFinished(DaemonJob $network, User $user): void
    {
        $apps = AppRemote::query()->where('job_id', $network->id)->whereIn('state', ['exposing', 'roll_exposing'])->with('machine')->get()
            ->unique(fn (AppRemote $row) => $row->machine_id.'|'.$row->service);
        foreach ($apps as $first) {
            try {
                self::locked($first->machine, $first->service, fn () => $this->networkFinishedFor($network, $first->machine, $first->service, $user));
            } catch (LockTimeoutException $e) {
                report($e);
            }
        }
    }

    private function networkFinishedFor(DaemonJob $network, Machine $entry, string $app, User $user): void
    {
        $waiting = [];
        // Staged first only where every machine's daemon can take a staged
        // release back (`retire` with `rollback`) if another fails.
        $coordinated = AppScaling::setting($entry, $app)['coordinatedRollout']
            && self::rows($entry, $app)->every(fn (AppRemote $r) => DaemonJobQueue::canCoordinateRollout($r->node));
        $rollReleaseIds = [];

        foreach (AppRemote::query()->where('job_id', $network->id)->where('machine_id', $entry->id)->where('service', $app)
            ->whereIn('state', ['exposing', 'roll_exposing'])->with(['machine', 'node'])->get() as $row) {
            if ($network->state !== 'succeeded') {
                $this->fail($row, is_string($network->error['message'] ?? null) ? $network->error['message'] : ScalingReason::of('The machine couldn’t bring its private network up.'), $user);

                continue;
            }
            $pending = array_map('intval', $row->pending_ports ?? []);
            if ($row->state === 'roll_exposing' && $coordinated) {
                // Stage this node's new release; traffic switches once every rolling node is ready.
                $row->forceFill(['state' => 'roll_staged', 'pending_ports' => $pending, 'job_id' => null])->save();
                if (is_string($row->release_id) && $row->release_id !== '') {
                    $rollReleaseIds[$row->release_id] = true;
                }

                continue;
            }
            // Both count once the entry's proxy says it sends to them.
            $row->forceFill($row->state === 'exposing'
                ? ['state' => 'adding', 'ports' => $pending, 'pending_ports' => null]
                : ['state' => 'swapping', 'old_ports' => $row->serving(), 'ports' => $pending, 'pending_ports' => null])->save();
            $waiting[] = $row->id;
        }

        // If all rolling nodes for a release are now staged (and none failed/aborted), switch traffic together.
        foreach (array_keys($rollReleaseIds) as $releaseId) {
            $aborted = AppRemote::query()
                ->where('machine_id', $entry->id)
                ->where('service', $app)
                ->where('release_id', $releaseId)
                ->whereIn('state', ['failed', 'evicting', 'lost'])
                ->exists();
            if ($aborted) {
                $this->abortStagedRollout($entry, $app, $releaseId, $user, 'another machine failed');

                continue;
            }
            $stillRolling = AppRemote::query()
                ->where('machine_id', $entry->id)
                ->where('service', $app)
                ->where('release_id', $releaseId)
                ->whereIn('state', ['rolling', 'roll_exposing'])
                ->exists();
            if ($stillRolling) {
                continue;
            }
            $staged = AppRemote::query()
                ->where('machine_id', $entry->id)
                ->where('service', $app)
                ->where('release_id', $releaseId)
                ->where('state', 'roll_staged')
                ->get();
            foreach ($staged as $stagedRow) {
                $pending = array_map('intval', $stagedRow->pending_ports ?? []);
                $stagedRow->forceFill([
                    'state' => 'swapping',
                    'old_ports' => $stagedRow->serving(),
                    'ports' => $pending,
                    'pending_ports' => null,
                ])->save();
                $waiting[] = $stagedRow->id;
            }
        }

        if ($waiting === []) {
            return;
        }
        try {
            $this->pushUpstreams($entry, $app, $user, $waiting);
        } catch (RuntimeException $e) {
            foreach (AppRemote::query()->whereIn('id', $waiting)->with(['machine', 'node'])->get() as $row) {
                $this->fail($row, $e->getMessage(), $user);
            }
        }
    }

    /**
     * Copies on machines that stopped reporting stop being sent requests,
     * and a step that never heard back from its job stops waiting. They
     * come back through the autoscaler (Autoscaler::nodeRepair()). Lists
     * the entry's proxy never took go again once it can be asked, and
     * copies waiting to be replaced go once the new ones serve.
     *
     * Nothing is read until copies can run elsewhere, and while the panel
     * itself is late hearing from machines (panelLate()) nothing is marked
     * lost or stuck: it holds, and says so.
     */
    public function checkNodes(): int
    {
        if (! filled(config('daemon.multi_server_since')) || (! AppRemote::query()->exists() && self::listedEntries() === [])) {
            return 0;
        }
        $rows = AppRemote::query()->whereNotIn('state', ['failed', 'lost'])->with(['machine.workspace.owner', 'node'])->get();
        if (self::panelLate()) {
            $why = ScalingReason::of('Holding steady: the panel went a while without hearing from any machine, which points at the panel, not them. Their copies stay in the proxy until it hears from them again.');
            foreach ($rows->filter(fn (AppRemote $row) => ! $row->node->isReporting())->unique(fn (AppRemote $row) => $row->machine_id.'|'.$row->service) as $row) {
                $total = AppScaling::total($row->machine, $row->service);
                AppScaling::record($row->machine, $row->service, 'hold', $total, $total, $why);
            }

            return 0;
        }

        $changed = 0;
        foreach ($rows->groupBy(fn (AppRemote $row) => $row->machine_id.'|'.$row->service) as $group) {
            $first = $group->first();
            try {
                $changed += self::locked($first->machine, $first->service, fn () => $this->checkRows(array_values(array_map('intval', $group->modelKeys()))), 5);
            } catch (LockTimeoutException) {
                // A step of the app is under way: next minute.
            }
        }

        $changed += $this->retryOwed();
        $changed += $this->settle();

        foreach (AppRemote::query()->where('state', 'replacing')->with('machine.workspace.owner')->get()->unique(fn (AppRemote $row) => $row->machine_id.'|'.$row->service) as $row) {
            $user = $row->machine->workspace?->owner;
            if ($user !== null) {
                try {
                    $this->resume($row->machine, $row->service, $user);
                } catch (LockTimeoutException) {
                    // Next minute.
                }
            }
        }

        return $changed;
    }

    /**
     * Whether the panel is the one that's late: it took no machine's report
     * in INGEST_QUIET, or didn't within LOST_AFTER of reports coming back.
     * Machines report every few seconds, so while any one gets through the
     * panel's intake works, and a machine that's quiet then really is,
     * however many others are. After a gap every machine gets LOST_AFTER
     * from when reports came back (reported()) to be heard again before
     * any is marked lost. A gap in these checks themselves (CHECKS_QUIET)
     * counts as one too: the panel may have been down with them, and its
     * first report back can hide that.
     */
    public static function panelLate(): bool
    {
        $now = now()->getTimestamp();
        $checked = Cache::get('app-nodes:checked-at');
        Cache::forever('app-nodes:checked-at', $now);
        if (is_int($checked) && $now - $checked > self::CHECKS_QUIET) {
            self::holdFromNow();
        }
        $newest = Machine::query()->whereNotNull('uid')->max('last_seen_at');
        if ($newest === null || CarbonImmutable::parse($newest)->lt(now()->subSeconds(self::INGEST_QUIET))) {
            self::holdFromNow();

            return true;
        }

        return Cache::has('app-nodes:panel-late');
    }

    /**
     * A machine's report got through: when it's the first in over
     * INGEST_QUIET from any machine, every machine gets LOST_AFTER from
     * now to be heard again (panelLate()).
     */
    public static function reported(): void
    {
        if (! filled(config('daemon.multi_server_since'))) {
            return;
        }
        $now = now()->getTimestamp();
        $last = Cache::get('app-nodes:reported-at');
        if (is_int($last) && $now - $last > self::INGEST_QUIET) {
            self::holdFromNow();
        }
        // Machines report every few seconds: noting it every few is enough.
        if (! is_int($last) || $now - $last >= 5) {
            Cache::forever('app-nodes:reported-at', $now);
        }
    }

    /** Nothing is marked lost or stuck for LOST_AFTER from now. */
    private static function holdFromNow(): void
    {
        Cache::put('app-nodes:panel-late', now()->getTimestamp(), now()->addSeconds(self::LOST_AFTER));
    }

    /**
     * One app's rows, read again under its lock.
     *
     * @param  list<int>  $ids
     */
    private function checkRows(array $ids): int
    {
        $changed = 0;
        $rows = AppRemote::query()->whereKey($ids)->whereNotIn('state', ['failed', 'lost'])->with(['machine.workspace.owner', 'node'])->get();
        $jobs = self::jobs($rows);
        foreach ($rows as $row) {
            $node = $row->node;
            $user = $row->machine->workspace?->owner;
            $quiet = $node->last_seen_at === null || $node->last_seen_at->lt(now()->subSeconds(self::LOST_AFTER));
            if ($quiet) {
                $why = ScalingReason::of(':machine stopped reporting, so its copies were taken out of the proxy.', ['machine' => $node->name]);
                if ($row->state === 'stopping') {
                    // Out of the proxy already, and on its way out.
                    $row->delete();
                } else {
                    // The proxy may send to them until it says otherwise.
                    $row->forceFill(['state' => 'lost', 'ports' => [], 'pending_ports' => null, 'old_ports' => null, 'job_id' => null, 'proxy_owed' => true, 'failed_at' => now(), 'error' => $why->english()])->save();
                    $total = AppScaling::total($row->machine, $row->service);
                    AppScaling::record($row->machine, $row->service, 'hold', $total, $total, $why);
                    if ($user !== null) {
                        app(AppLoadBalancing::class)->syncIfActive($row->machine, $row->service, $user);
                        try {
                            $this->pushUpstreams($row->machine, $row->service, $user, [$row->id]);
                        } catch (RuntimeException $e) {
                            report($e);
                        }
                    }
                }
                $changed++;

                continue;
            }
            if ($row->state === 'replacing') {
                continue;
            }
            if ($row->state === 'roll_staged') {
                // Never leave staged rows stuck forever if a sibling went lost or timed out.
                $stillRolling = is_string($row->release_id) && $row->release_id !== '' && AppRemote::query()
                    ->where('machine_id', $row->machine_id)
                    ->where('service', $row->service)
                    ->where('release_id', $row->release_id)
                    ->whereIn('state', ['rolling', 'roll_exposing'])
                    ->exists();
                $staleStaged = $row->updated_at === null || $row->updated_at->lt(now()->subMinutes(15));
                if ($user !== null && is_string($row->release_id) && $row->release_id !== '' && (! $stillRolling || $staleStaged)) {
                    $this->abortStagedRollout($row->machine, $row->service, $row->release_id, $user, 'staged rollout timed out');
                    $changed++;
                }

                continue;
            }
            // A step whose job is over without a word, or went quiet.
            if ($row->busy() && $user !== null) {
                $job = $row->job_id === null ? null : $jobs->get($row->job_id);
                $stuck = $job === null
                    ? $row->updated_at === null || $row->updated_at->lt(now()->subMinutes(10))
                    : (! $job->isActive() && $job->updated_at?->lt(now()->subMinutes(2))) || $job->isStale();
                if ($stuck && $row->state === 'unrouting') {
                    // A proxy never said it moved over: the old version can't wait forever.
                    try {
                        $this->retire($row, $user);
                    } catch (RuntimeException $e) {
                        $this->fail($row, $e->getMessage(), $user);
                    }
                    $changed++;
                } elseif ($stuck && $row->state === 'evicting') {
                    // The proxy may still send to them: they keep running
                    // until it says it doesn't.
                    $row->forceFill(['state' => 'failed', 'job_id' => null, 'proxy_owed' => true])->save();
                    $changed++;
                } elseif ($stuck) {
                    $this->fail($row, ScalingReason::of('The machine never said how the change went.'), $user);
                    $changed++;
                }
            }
        }

        return $changed;
    }

    /**
     * The jobs rows wait on, read at once.
     *
     * @param  Collection<int, AppRemote>  $rows
     * @return Collection<string, DaemonJob>
     */
    private static function jobs(Collection $rows): Collection
    {
        $ids = $rows->pluck('job_id')->filter()->unique()->values()->all();

        return $ids === [] ? collect() : DaemonJob::query()->whereKey($ids)->get()->keyBy('id');
    }

    /**
     * Starts the app's copies on `node` again: on a machine marked lost
     * that reports again, `count` of them, through the same steps as more
     * copies; on one where some stopped, as many as it had, by a scale
     * there, then offered and listed again like new ones.
     *
     * @throws RuntimeException when it can't be sent
     */
    public function restartThere(Machine $entry, string $app, Machine $node, int $count, User $user): ?DaemonJob
    {
        try {
            return self::locked($entry, $app, function () use ($entry, $app, $node, $count, $user) {
                $row = AppRemote::query()->where('machine_id', $entry->id)->where('service', $app)->where('node_machine_id', $node->id)->first();
                if ($row === null || $row->busy()) {
                    throw new RuntimeException(ScalingReason::of(':app’s copies on :machine are still changing.', ['app' => $app, 'machine' => $node->name])->translated());
                }
                if (in_array($row->state, ['lost', 'failed'], true)) {
                    return $this->setTargetNow($entry, $app, $node, $count, $user);
                }
                $job = $this->send($node, $user, 'scale', ['type' => 'scale', 'service' => $app, 'replicas' => (int) $row->replicas, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true], $app);
                $row->forceFill(['state' => 'starting', 'target' => $row->replicas, 'job_id' => $job->id, 'error' => null])->save();

                return $job;
            }, 10);
        } catch (LockTimeoutException) {
            throw new RuntimeException(ScalingReason::of(':app’s copies on :machine are still changing.', ['app' => $app, 'machine' => $node->name])->translated());
        }
    }

    /**
     * A machine marked lost reports again, but the app has the copies it
     * needs: the ones still running there stop. Its proxy stopped sending
     * to them already; they go the way of any copies taken away
     * (`removing`, then a scale to 0 there), and the row with them.
     *
     * @throws RuntimeException when it can't be done now
     */
    public function retireLost(Machine $entry, string $app, Machine $node, User $user): void
    {
        try {
            self::locked($entry, $app, function () use ($entry, $app, $node, $user) {
                $row = AppRemote::query()->where('machine_id', $entry->id)->where('service', $app)->where('node_machine_id', $node->id)->with(['machine', 'node'])->first();
                if ($row === null || $row->state !== 'lost' || $row->proxy_owed || $row->job_id !== null) {
                    throw new RuntimeException(ScalingReason::of(':app’s copies on :machine are still changing.', ['app' => $app, 'machine' => $node->name])->translated());
                }
                $this->remove(collect([$row]), $entry, $app, $user);
            }, 10);
        } catch (LockTimeoutException) {
            throw new RuntimeException(ScalingReason::of(':app’s copies on :machine are still changing.', ['app' => $app, 'machine' => $node->name])->translated());
        }
    }

    /**
     * Sends the entry's proxy its list again where the last one failed,
     * couldn't be sent, or never answered, once the entry can be asked.
     */
    private function retryOwed(): int
    {
        // A list that went quiet is owed again.
        $listed = AppRemote::query()->whereIn('state', ['failed', 'lost'])->whereNotNull('job_id')->get();
        $jobs = self::jobs($listed);
        foreach ($listed as $row) {
            $job = $jobs->get((string) $row->job_id);
            if ($job === null || $job->isStale() || (! $job->isActive() && $job->updated_at?->lt(now()->subMinutes(2)))) {
                $row->forceFill(['job_id' => null, 'proxy_owed' => true])->save();
            }
        }

        $sent = 0;
        $owed = AppRemote::query()->where('proxy_owed', true)->whereNull('job_id')->with('machine.workspace.owner')->get()
            ->map(fn (AppRemote $row) => [$row->machine, $row->service]);
        // A list out of date once the last one sent is over: copies taken
        // away while it was on its way, and it never finished, or the one
        // after it couldn't be sent.
        // Only the machines with copies elsewhere, or that sent a list
        // lately: by machine, so it's read through its index.
        $entries = AppRemote::query()->distinct()->pluck('machine_id')->merge(self::listedEntries())->unique()->values()->all();
        $lists = $entries === [] ? collect() : DaemonJob::query()->whereIn('machine_id', $entries)->where('created_at', '>=', now()->subDay())
            ->where('kind', 'upstreams')->whereNotNull('service')
            ->with('machine.workspace.owner')->orderByDesc('created_at')->get()
            ->unique(fn (DaemonJob $job) => $job->machine_id.'|'.$job->service)
            ->filter(fn (DaemonJob $job) => ! $job->isActive() || $job->isStale() || $job->created_at?->lt(now()->subMinutes(30)))
            ->reject(fn (DaemonJob $job) => self::sentNow($job, $job->machine, (string) $job->service))
            ->map(fn (DaemonJob $job) => [$job->machine, (string) $job->service]);
        foreach ($owed->concat($lists)->unique(fn (array $pair) => $pair[0]->id.'|'.$pair[1]) as [$entry, $app]) {
            $user = $entry->workspace?->owner;
            if ($user === null || $this->queue->unavailable($entry, 'upstreams') !== null || self::pushing($entry, $app) !== null) {
                continue;
            }
            try {
                $this->pushUpstreams($entry, $app, $user);
                $sent++;
            } catch (RuntimeException $e) {
                report($e);
            }
        }

        return $sent;
    }

    /**
     * Forgets copies that failed or were lost on machines the app no longer
     * picks, once its proxy has stopped sending to them: otherwise they'd
     * keep the machine on the project's network, and in the way of copies
     * of another app of that name, for good. Failed copies were stopped
     * already; lost ones run until their machine reports again, so they're
     * forgotten then, and stopped.
     */
    private function settle(): int
    {
        $forgotten = 0;
        $rows = AppRemote::query()->whereIn('state', ['failed', 'lost'])->where('proxy_owed', false)->whereNull('job_id')
            ->with(['machine.workspace.owner', 'node'])->get();
        foreach ($rows as $row) {
            $entry = $row->machine;
            $node = $row->node;
            $user = $entry->workspace?->owner;
            if (in_array($node->id, AppScaling::setting($entry, $row->service)['nodes'], true)) {
                continue;
            }
            if ($row->state === 'lost') {
                if ($user === null || ! $node->isReporting()) {
                    continue;
                }
                $this->stopThere($row, $user);
            }
            $project = self::project($entry, $row->service);
            $row->delete();
            $forgotten++;
            if ($user !== null && $node->workspace_id === $entry->workspace_id) {
                $this->offer($project, $node, $user);
            }
        }

        return $forgotten;
    }

    /**
     * Copies on a machine wait to be taken away until the copies replacing
     * them serve: moving copies to other machines never leaves fewer
     * serving in between.
     */
    public function replaceLater(AppRemote $row, int $target): void
    {
        $row->forceFill(['state' => 'replacing', 'target' => $target, 'error' => null])->save();
    }

    /**
     * Takes away copies that were waiting for their replacements, once
     * nothing else of the app is changing. If a replacement failed they're
     * kept, so the app never runs fewer than it did; also when it takes
     * longer than REPLACE_WITHIN.
     */
    public function resume(Machine $entry, string $app, User $user): void
    {
        self::locked($entry, $app, fn () => $this->resumeNow($entry, $app, $user));
    }

    private function resumeNow(Machine $entry, string $app, User $user): void
    {
        $rows = self::rows($entry, $app);
        $waiting = $rows->where('state', 'replacing');
        if ($waiting->isEmpty()) {
            return;
        }
        $since = $waiting->min(fn (AppRemote $row) => $row->updated_at?->getTimestamp() ?? 0);
        $busy = $rows->contains(fn (AppRemote $row) => $row->state !== 'replacing' && $row->busy()) || AppScaling::pending($entry, $app) !== null;
        if ($busy && $since >= now()->subSeconds(self::REPLACE_WITHIN)->getTimestamp()) {
            return;
        }
        // Copies that failed or were lost since they began waiting.
        $failed = $busy
            || $rows->contains(fn (AppRemote $row) => in_array($row->state, ['failed', 'lost'], true) && ($row->failed_at?->getTimestamp() ?? 0) >= $since)
            || DaemonJob::query()->where('machine_id', $entry->id)->where('service', $app)->where('kind', 'scale')
                ->whereIn('state', ['failed', 'refused'])->where('created_at', '>=', date('Y-m-d H:i:s', $since))->exists();
        foreach ($waiting as $row) {
            $row->forceFill(['state' => 'serving'])->save();
            if ($failed) {
                $row->forceFill(['target' => $row->replicas])->save();
                $total = AppScaling::total($entry, $app);
                AppScaling::record($entry, $app, 'refused', $total, $total, $busy
                    ? ScalingReason::of('Copies on :machine were kept: the copies meant to replace them took longer than :minutes minutes.', ['machine' => $row->node->name, 'minutes' => intdiv(self::REPLACE_WITHIN, 60)])
                    : ScalingReason::of('Copies on :machine were kept: the copies meant to replace them didn’t start.', ['machine' => $row->node->name]));
                // A deploy made while they waited reaches them now.
                $this->follow($row, $user);

                continue;
            }
            try {
                if ($this->setTarget($entry, $app, $row->node, (int) $row->target, $user) === null) {
                    $this->follow($row, $user);
                }
            } catch (RuntimeException $e) {
                $total = AppScaling::total($entry, $app);
                AppScaling::record($entry, $app, 'refused', $total, $total, ScalingReason::of('Copies on :machine were kept: :error', ['machine' => $row->node->name, 'error' => $e->getMessage()]));
                $this->follow($row, $user);
            }
        }
    }

    /**
     * The app is gone or stopped on its own machine, so nothing sends its
     * copies elsewhere requests: they stop straight away, and the machines
     * stop offering them.
     */
    public function forget(Machine $entry, string $app, User $user, bool $tellEntry = true): void
    {
        $project = self::project($entry, $app);
        $rows = self::rows($entry, $app);
        if ($rows->isEmpty()) {
            return;
        }
        foreach ($rows as $row) {
            $this->stopThere($row, $user);
            $node = $row->node;
            $row->delete();
            if ($node->workspace_id === $entry->workspace_id) {
                $this->offer($project, $node, $user);
            }
        }
        if (! $tellEntry) {
            return;
        }
        // Started again, it sends to its own copies only.
        try {
            $this->pushUpstreams($entry, $app, $user);
        } catch (RuntimeException $e) {
            report($e);
        }
    }

    /**
     * The app keeps serving on its own machine, but its copies elsewhere go:
     * its proxy stops sending to them first, then they stop (`removing`).
     * `$unpick` also clears the machines it may use, for an app that leaves
     * its project.
     */
    public function takeAway(Machine $entry, string $app, User $user, bool $unpick = false): void
    {
        if ($unpick && isset($entry->app_settings[$app]['scaling']['nodes'])) {
            AppScaling::changeSettings($entry, $app, function (array $settings) {
                unset($settings['scaling']['nodes']);

                return $settings;
            });
        }
        $this->remove(self::rows($entry, $app), $entry, $app, $user);
    }

    /**
     * Takes rows of one app out of its proxy, and stops their copies once
     * it says so. Until they stop, their machines keep offering them.
     *
     * @param  Collection<int, AppRemote>  $rows
     */
    private function remove(Collection $rows, Machine $entry, string $app, User $user): void
    {
        $ids = [];
        foreach ($rows as $row) {
            // Out of the proxy already, and on its way out.
            if ($row->state === 'stopping') {
                continue;
            }
            $row->forceFill([
                'state' => 'removing', 'target' => 0, 'ports' => [], 'job_id' => null, 'error' => null,
                'old_ports' => array_values(array_unique([...$row->serving(), ...array_map('intval', $row->old_ports ?? [])])),
            ])->save();
            $ids[] = $row->id;
        }
        if ($ids === []) {
            return;
        }
        try {
            $this->pushUpstreams($entry, $app, $user, waiting: $ids);
        } catch (RuntimeException $e) {
            // Sent once the entry can be asked (retryOwed()).
            AppRemote::query()->whereIn('id', $ids)->update(['proxy_owed' => true]);
            report($e);
        }
    }

    /**
     * A service on the machine was started, stopped or removed by hand.
     * When it's an app's live release, stopping or removing it stops the
     * app's copies elsewhere too, and nothing starts copies of it again
     * (AppScaling::stoppedByHand) until it's started or deployed again.
     *
     * @param  array<string, mixed>  $service  the service as the inventory has it
     */
    public function serviceAction(Machine $machine, array $service, string $action, User $user): void
    {
        $app = AppReleases::parse(is_string($service['name'] ?? null) ? $service['name'] : null)['app'] ?? null;
        if ($app === null || (AppReleases::find($machine, $app)['key'] ?? null) !== ($service['key'] ?? null)) {
            return;
        }
        if (in_array($action, ['start', 'restart'], true)) {
            AppScaling::markStopped($machine, $app, false);
        } elseif (in_array($action, ['stop', 'remove'], true)) {
            AppScaling::markStopped($machine, $app, true);
            $this->forget($machine, $app, $user);
        }
    }

    /**
     * An app leaves its project (removed from it, with its environment, or
     * with the project): copies elsewhere need the project's network, so
     * they stop, and the machines it may use are cleared.
     */
    public function leftProject(ProjectNode $node, User $user): void
    {
        if ($node->isApp() && ! $node->machineMoved()) {
            $this->takeAway($node->machine, $node->name, $user, unpick: true);
        }
    }

    /**
     * A machine leaves its workspace, or is deleted. Its apps' copies on
     * other machines stop, and copies it runs for other machines' apps are
     * taken out of their proxies, then stopped. A machine that moves keeps
     * serving its apps, so both are stopped only once the proxy that sends
     * to them says it stopped; a deleted one's are stopped straight away,
     * and it's sent nothing. No machine of the workspace picks it for copies
     * any more.
     */
    public function machineLeaving(Machine $machine, ?User $user, bool $deleting = false): void
    {
        $workspace = $machine->workspace;
        $user ??= (Auth::user() instanceof User ? Auth::user() : null) ?? $workspace?->owner;
        try {
            foreach (AppRemote::query()->where('machine_id', $machine->id)->distinct()->pluck('service') as $app) {
                if ($user === null) {
                    AppRemote::query()->where('machine_id', $machine->id)->where('service', $app)->delete();

                    continue;
                }
                if ($deleting) {
                    $this->forget($machine, (string) $app, $user, tellEntry: false);
                } else {
                    $this->takeAway($machine, (string) $app, $user);
                }
            }
            $here = AppRemote::query()->where('node_machine_id', $machine->id)->with(['machine', 'node'])->get()
                ->groupBy(fn (AppRemote $row) => $row->machine_id.'|'.$row->service);
            foreach ($here as $rows) {
                $entry = $rows->first()->machine;
                $app = $rows->first()->service;
                if ($user !== null && ! $deleting) {
                    $this->remove($rows, $entry, $app, $user);

                    continue;
                }
                AppRemote::query()->whereKey($rows->modelKeys())->delete();
                if ($user === null) {
                    continue;
                }
                try {
                    $this->pushUpstreams($entry, $app, $user);
                } catch (RuntimeException $e) {
                    report($e);
                }
            }
        } catch (Throwable $e) {
            // Leaving is never stopped by it.
            report($e);
        }

        // Each app's list is changed under the machine row's lock, so other
        // settings saved meanwhile (load balancing, cloud workers) stay.
        $unpick = function (Machine $owner, ?int $id) {
            foreach ($owner->app_settings ?? [] as $app => $setting) {
                if (! is_array($setting['scaling']['nodes'] ?? null)) {
                    continue;
                }
                AppScaling::changeSettings($owner, (string) $app, function (array $settings) use ($id) {
                    $nodes = $settings['scaling']['nodes'] ?? null;
                    if (! is_array($nodes)) {
                        return $settings;
                    }
                    $left = $id === null ? [] : array_values(array_diff($nodes, [$id]));
                    if ($left === []) {
                        unset($settings['scaling']['nodes']);
                    } else {
                        $settings['scaling']['nodes'] = $left;
                    }

                    return $settings;
                });
            }
        };
        // The machines it picked are in the workspace it leaves.
        if (! $deleting) {
            $unpick($machine, null);
        }
        Machine::query()->where('workspace_id', $machine->workspace_id)->whereKeyNot($machine->id)->whereNotNull('app_settings')->get()
            ->each(fn (Machine $other) => $unpick($other, $machine->id));
    }

    /**
     * A step failed: its copies stop being sent requests, then stop, and
     * the log says why. Copies the proxy may still send to (`routed`: the
     * list that failed was to take them out) are stopped only once it has
     * stopped (`evicting`); until it can be told, they keep running, and
     * checkNodes() tells it again.
     */
    private function fail(AppRemote $row, ScalingReason|string $why, User $user, bool $routed = false): void
    {
        $wasRolling = in_array($row->state, ['rolling', 'roll_exposing', 'roll_staged'], true);
        $failedReleaseId = $row->release_id;
        $sentTo = $routed || $row->proxy_owed || $row->serving() !== [] || ($row->old_ports ?? []) !== []
            || in_array($row->state, ['draining', 'removing', 'evicting'], true);
        // The machine's own words, or ours, which the log shows in its reader's language.
        $reason = is_string($why)
            ? ScalingReason::of('Copies on :machine: :error', ['machine' => $row->node->name, 'error' => mb_substr($why, 0, 400)])
            : ScalingReason::of('Copies on :machine:', ['machine' => $row->node->name])->then($why);
        $row->forceFill(['state' => 'failed', 'replicas' => 0, 'ports' => [], 'pending_ports' => null, 'old_ports' => null, 'job_id' => null, 'proxy_owed' => $sentTo, 'failed_at' => now(),
            'error' => mb_substr(is_string($why) ? $why : $why->english(), 0, 500)])->save();
        $total = AppScaling::total($row->machine, $row->service);
        AppScaling::record($row->machine, $row->service, 'refused', $total, $total, $reason);

        // If a coordinated rollout failed on one node, unstage siblings and keep their live release serving.
        if ($wasRolling && is_string($failedReleaseId) && $failedReleaseId !== '') {
            $this->abortStagedRollout($row->machine, $row->service, $failedReleaseId, $user, $row->node->name);
        }
        if ($sentTo) {
            try {
                // Taken on with the list as `evicting`, stopped once it's applied.
                $this->pushUpstreams($row->machine, $row->service, $user, [$row->id]);
            } catch (RuntimeException $e) {
                report($e);
            }

            return;
        }
        $this->stopThere($row, $user);
        $this->offer(self::project($row->machine, $row->service), $row->node, $user);
    }

    /**
     * Unstages every sibling staged for a failed/timed-out coordinated rollout,
     * sending `retire` with `rollback: true` so the daemon stops the newly staged
     * containers and keeps the prior live release serving without interruption.
     */
    private function abortStagedRollout(Machine $entry, string $app, string $failedReleaseId, User $user, string $failedNode): void
    {
        $staged = AppRemote::query()
            ->where('machine_id', $entry->id)
            ->where('service', $app)
            ->where('release_id', $failedReleaseId)
            ->where('state', 'roll_staged')
            ->with('node')
            ->get();
        if ($staged->isEmpty()) {
            return;
        }
        $total = AppScaling::total($entry, $app);
        foreach ($staged as $sibling) {
            $sibling->forceFill([
                'state' => 'serving',
                'release_id' => null,
                'pending_ports' => null,
                'job_id' => null,
            ])->save();
            try {
                $this->send($sibling->node, $user, 'retire', [
                    'type' => 'retire',
                    'service' => $sibling->service,
                    'rollback' => true,
                ], $sibling->service);
            } catch (RuntimeException) {
                // Best-effort cleanup of staged release.
            }
            AppScaling::record(
                $entry,
                $app,
                'hold',
                $total,
                $total,
                ScalingReason::of('Coordinated rollout paused on :machine because :failed didn’t stage the new release.', ['machine' => $sibling->node->name, 'failed' => $failedNode]),
            );
        }
    }

    /** Stops whatever of the app runs on the row's machine, if it can be asked. */
    private function stopThere(AppRemote $row, User $user): void
    {
        try {
            $this->send($row->node, $user, 'scale', ['type' => 'scale', 'service' => $row->service, 'replicas' => 0, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true], $row->service);
        } catch (RuntimeException) {
            // Offline: nothing sends it requests, and the next change there replaces it.
        }
    }

    /** Brings the project network on `node` up again, with the ports it offers now. */
    private function offer(?Project $project, Machine $node, User $user): ?DaemonJob
    {
        return $project === null ? null : $this->network->refresh($project, $node, $user);
    }

    /**
     * The app's last deploy or rollback on its own machine: what's live
     * there now.
     */
    public static function liveJob(Machine $entry, string $app): ?DaemonJob
    {
        return DaemonJob::query()->where('machine_id', $entry->id)->where('service', $app)->whereIn('kind', ['deploy', 'rollback'])
            ->where('state', 'succeeded')->orderByDesc('finished_at')->orderByDesc('created_at')->limit(20)->get()
            ->first(fn (DaemonJob $job) => $job->kind === 'rollback' || AppDeploys::isApp($job->command['job'] ?? null));
    }

    /**
     * The release that's live on the app's own machine: the deploy (or the
     * deploy a rollback went back to) its copies elsewhere are made from,
     * keyed by that job, so new settings at the same commit count too.
     * Null when there's none, or a rollback's release can't be found.
     *
     * @return array{id: string, commit: string, spec: array<string, mixed>}|null
     */
    public static function liveRelease(Machine $entry, string $app): ?array
    {
        $last = self::liveJob($entry, $app);
        $deploy = $last?->kind === 'rollback' ? self::restoredBy($last) : $last;
        if ($last === null || $deploy === null) {
            return null;
        }
        $spec = (array) $deploy->command['job'];
        unset($spec['snapshot_before'], $spec['snapshot_also'], $spec['repo_token'], $spec['registries']);
        foreach (['env', 'files'] as $map) {
            if (is_object($spec[$map] ?? null)) {
                $spec[$map] = (array) $spec[$map];
            }
        }

        return ['id' => $last->id, 'commit' => (string) ($spec['commit'] ?? ''), 'spec' => $spec];
    }

    /**
     * The deploy whose release a rollback started again. The machine keeps
     * one release per commit, from the last deploy of it, so it's the last
     * deploy before the rollback that made the container the rollback
     * names; for a daemon that doesn't name it, the last one of its commit.
     */
    public static function restoredBy(DaemonJob $rollback): ?DaemonJob
    {
        $result = is_array($rollback->result) ? $rollback->result : [];
        $commit = strtolower(is_string($result['commit'] ?? null) ? $result['commit'] : (string) ($rollback->command['job']['release'] ?? ''));
        $container = is_string($result['container'] ?? null) && $result['container'] !== '' ? ltrim($result['container'], '/') : null;
        if (strlen($commit) < 7) {
            return null;
        }
        $same = function (string $a) use ($commit): bool {
            $a = strtolower($a);

            return strlen($a) >= 7 && (str_starts_with($a, $commit) || str_starts_with($commit, $a));
        };

        return DaemonJob::query()->where('machine_id', $rollback->machine_id)->where('service', $rollback->service)->where('kind', 'deploy')
            ->where('state', 'succeeded')->where('created_at', '<=', $rollback->created_at ?? now())
            ->orderByDesc('created_at')->limit(50)->get()
            ->first(function (DaemonJob $job) use ($same, $container) {
                if (! AppDeploys::isApp($job->command['job'] ?? null) || ($job->command['job']['elsewhere'] ?? false)) {
                    return false;
                }
                $made = is_string($job->result['container'] ?? null) ? ltrim($job->result['container'], '/') : null;
                if ($container !== null && $made !== null) {
                    return $made === $container && $same((string) ($job->result['commit'] ?? $job->command['job']['commit'] ?? ''));
                }

                return $same((string) ($job->result['commit'] ?? '')) || $same((string) ($job->command['job']['commit'] ?? ''));
            });
    }

    /**
     * Whether copies of the app on `node` would replace something there:
     * an app of its own by this name (`own`), or copies of another
     * machine's app by this name (`other`), which run under the same name.
     */
    public static function clash(Machine $node, string $app, ?Machine $entry = null): ?string
    {
        return self::clashing(collect([$node]), $app, $entry)[$node->id] ?? null;
    }

    /**
     * clash() for several machines at once, by machine id.
     *
     * @param  Collection<int, Machine>  $nodes
     * @return array<int, string|null>
     */
    public static function clashing(Collection $nodes, string $app, ?Machine $entry = null): array
    {
        $ids = $nodes->pluck('id')->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        // Its latest release there decides: copies' deploys go as TRIGGER.
        $last = DaemonJob::query()->whereIn('machine_id', $ids)->where('service', $app)->whereIn('kind', ['deploy', 'release'])
            ->where('state', 'succeeded')->orderByDesc('created_at')->get(['machine_id', 'trigger', 'created_at'])
            ->unique('machine_id')->mapWithKeys(fn (DaemonJob $job) => [$job->machine_id => $job->trigger]);
        $named = ProjectNode::query()->whereIn('machine_id', $ids)->where('name', $app)->pluck('machine_id')->all();
        $others = $entry === null ? [] : AppRemote::query()->whereIn('node_machine_id', $ids)->where('service', $app)
            ->where('machine_id', '!=', $entry->id)->pluck('node_machine_id')->all();
        $clashes = [];
        foreach ($ids as $id) {
            $own = ($last->has($id) && $last->get($id) !== self::TRIGGER) || in_array($id, $named, true);
            $clashes[$id] = $own ? 'own' : (in_array($id, $others, true) ? 'other' : null);
        }

        return $clashes;
    }

    /**
     * Why the app's copies can't go on `node` now, in a few words for the
     * Scaling tab, or null when they can.
     */
    public static function unusable(Machine $entry, string $app, Machine $node, bool $candidate): ?string
    {
        $words = fn (string $text, array $values = []): string => is_string($line = __($text, $values)) ? $line : $text;

        return match (true) {
            ! $candidate => $words('private network not up'),
            ! DaemonJobQueue::canRunElsewhere($node) => $words('daemon too old'),
            default => match (self::clash($node, $app, $entry)) {
                'own' => $words('runs its own :app', ['app' => $app]),
                'other' => $words('runs another machine’s :app', ['app' => $app]),
                default => null,
            },
        };
    }

    /**
     * The live release, as a release of copies for another machine's
     * proxy: no domains, no release or post-deploy command (they ran on
     * the app's own machine), its own machine's limits.
     *
     * @param  array{id: string, commit: string, spec: array<string, mixed>}  $live
     */
    private function deploy(array $live, string $app, Machine $node, int $replicas, bool $keepPrevious, User $user): DaemonJob
    {
        // The entry's deploy carries its limits already.
        $spec = $live['spec'];
        unset($spec['domains'], $spec['https'], $spec['proxy'], $spec['release_command'], $spec['post_deploy_command'], $spec['snapshot_also']);
        $spec['elsewhere'] = true;
        $spec['keep_previous'] = $keepPrevious;
        $spec['replicas'] = $replicas;

        return $this->queue->deploy($node, $user, $spec, trigger: self::TRIGGER, snapshot: false);
    }

    /** @param  array<string, mixed>  $job */
    private function send(Machine $machine, User $user, string $kind, array $job, string $app): DaemonJob
    {
        if (($reason = $this->queue->unavailable($machine, $kind, $job)) !== null) {
            throw new RuntimeException($reason);
        }

        return $this->queue->queue($machine, $user, $kind, $job, $app, 600, trigger: self::TRIGGER, audit: false);
    }

    /**
     * The local ports a deploy or scale answered with: the release's own
     * container's first, then its copies'.
     *
     * @param  array<string, mixed>  $result
     * @return list<int>
     */
    public static function portsOf(array $result): array
    {
        if (($result['replicas'] ?? null) === 0) {
            return [];
        }
        $ports = is_int($result['port'] ?? null) ? [$result['port']] : [];
        foreach ((array) ($result['copies'] ?? []) as $copy) {
            if (is_array($copy) && is_int($copy['port'] ?? null)) {
                $ports[] = $copy['port'];
            }
        }

        return $ports;
    }
}
