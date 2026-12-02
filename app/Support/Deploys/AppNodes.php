<?php

namespace App\Support\Deploys;

use App\Models\AppRemote;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectMachine;
use App\Models\ProjectNode;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Projects\ProjectNetwork;
use Illuminate\Support\Collection;
use RuntimeException;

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
 *   their ports on the network, then add them to the entry's proxy;
 * - fewer: take them out of the entry's proxy, then scale down there (to
 *   0 stops them all);
 * - a new version (after the entry deploys or rolls back): start it there
 *   beside the old one (`keep_previous`), offer its ports, swap the entry's
 *   proxy over to them, then retire the old one there.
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

    public function __construct(private readonly DaemonJobQueue $queue, private readonly ProjectNetwork $network) {}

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

    /** @return Collection<int, AppRemote> */
    public static function rows(Machine $entry, string $app): Collection
    {
        return AppRemote::query()->where('machine_id', $entry->id)->where('service', $app)->with('node')->orderBy('id')->get();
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

    /** The node's address on the app's project network. */
    public static function address(Machine $entry, string $app, int $nodeId): ?string
    {
        $member = self::project($entry, $app)?->members()->where('machine_id', $nodeId)->with('project')->first();

        return $member?->address();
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
        $row = AppRemote::query()->firstOrNew(['machine_id' => $entry->id, 'service' => $app, 'node_machine_id' => $node->id]);
        $have = $row->exists && ! in_array($row->state, ['failed', 'lost'], true) ? (int) $row->replicas : 0;
        if ($row->exists && $row->busy()) {
            throw new RuntimeException("{$app}’s copies on {$node->name} are still changing.");
        }
        if ($target === $have) {
            return null;
        }
        if ($target > $have) {
            $live = self::liveRelease($entry, $app) ?? throw new RuntimeException("{$app} has no deploy to copy.");
            if ($have > 0 && $row->release_id === $live['id']) {
                $job = $this->send($node, $user, 'scale', ['type' => 'scale', 'service' => $app, 'replicas' => $target, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true], $app);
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
     * @param  list<int>  $waiting
     */
    public function pushUpstreams(Machine $entry, string $app, User $user, array $waiting = []): DaemonJob
    {
        $remote = [];
        foreach (self::rows($entry, $app) as $row) {
            $address = self::address($entry, $app, $row->node_machine_id);
            foreach ($address === null ? [] : $row->serving() as $port) {
                $remote[] = "{$address}:{$port}";
            }
        }
        $job = $this->send($entry, $user, 'upstreams', ['type' => 'upstreams', 'service' => $app, 'remote' => $remote], $app);
        if ($waiting !== []) {
            AppRemote::query()->whereIn('id', $waiting)->update(['job_id' => $job->id]);
        }

        return $job;
    }

    /**
     * After the entry deploys or rolls back (a new version, or new
     * settings): the copies elsewhere follow, each machine without a gap.
     * Copies busy with a step follow once it's done.
     */
    public function roll(Machine $entry, string $app, User $user): void
    {
        foreach (self::rows($entry, $app) as $row) {
            $this->follow($row, $user);
        }
    }

    /** Starts moving a machine's copies to the entry's live release, when they're on another. */
    private function follow(AppRemote $row, User $user): void
    {
        if ($row->state !== 'serving' || $row->replicas < 1) {
            return;
        }
        $live = self::liveRelease($row->machine, $row->service);
        if ($live === null || $row->release_id === $live['id']) {
            return;
        }
        try {
            $job = $this->deploy($live, $row->service, $row->node, (int) $row->replicas, true, $user);
            $row->forceFill(['state' => 'rolling', 'job_id' => $job->id, 'target' => $row->replicas, 'release_id' => $live['id'], 'error' => null])->save();
        } catch (RuntimeException $e) {
            $this->fail($row, $e->getMessage(), $user);
        }
    }

    /** A daemon job of a step finished: the row waiting on it moves on. */
    public function jobFinished(DaemonJob $job): void
    {
        $user = $job->user ?? $job->machine->workspace?->owner;
        if ($user === null) {
            return;
        }

        if (in_array($job->kind, ['deploy', 'rollback'], true) && $job->state === 'succeeded' && is_string($job->service)
            && ! ($job->command['job']['elsewhere'] ?? false) && self::rows($job->machine, $job->service)->isNotEmpty()) {
            $this->roll($job->machine, $job->service, $user);
        }

        foreach (AppRemote::query()->where('job_id', $job->id)->with(['machine', 'node'])->get() as $row) {
            if ($job->state !== 'succeeded') {
                if ($row->state === 'evicting') {
                    // The proxy may still send to them: they keep running.
                    $row->forceFill(['state' => 'failed', 'job_id' => null])->save();

                    continue;
                }
                $this->fail($row, (string) ($job->error['message'] ?? 'The machine couldn’t make the change.'), $user);

                continue;
            }
            try {
                $this->advance($row, $job, $user);
            } catch (RuntimeException $e) {
                $this->fail($row, $e->getMessage(), $user);
            }
        }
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
                    throw new RuntimeException("{$row->node->name}’s private network couldn’t be brought up to offer them.");
                }
                $row->forceFill(['job_id' => $offered->id])->save();
                break;

            case 'swapping':
                // The entry sends to the new version now: the old one goes.
                $retire = $this->send($row->node, $user, 'retire', ['type' => 'retire', 'service' => $row->service], $row->service);
                $row->forceFill(['state' => 'retiring', 'job_id' => $retire->id])->save();
                break;

            case 'retiring':
                $row->forceFill(['state' => 'serving', 'old_ports' => null, 'job_id' => null])->save();
                $this->offer($project, $row->node, $user);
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
                $this->follow($row, $user);
                break;

            case 'evicting':
                // Out of the proxy now: safe to stop.
                $row->forceFill(['state' => 'failed', 'job_id' => null])->save();
                $this->stopThere($row, $user);
                $this->offer($project, $row->node, $user);
                break;

            case 'stopping':
                $node = $row->node;
                $row->delete();
                $this->offer($project, $node, $user);
                break;
        }
    }

    /**
     * A network job finished on a machine: copies it was offering are sent
     * requests now, or, if it failed, stop waiting for it.
     */
    public function networkFinished(DaemonJob $network, User $user): void
    {
        $entries = [];
        foreach (AppRemote::query()->where('job_id', $network->id)->whereIn('state', ['exposing', 'roll_exposing'])->with(['machine', 'node'])->get() as $row) {
            if ($network->state !== 'succeeded') {
                $this->fail($row, (string) ($network->error['message'] ?? 'The machine couldn’t bring its private network up.'), $user);

                continue;
            }
            $pending = array_map('intval', $row->pending_ports ?? []);
            $key = $row->machine_id.'|'.$row->service;
            $entries[$key] ??= [$row->machine, $row->service, [], []];
            if ($row->state === 'exposing') {
                $row->forceFill(['state' => 'serving', 'ports' => $pending, 'pending_ports' => null, 'job_id' => null])->save();
                $entries[$key][3][] = $row->id;
            } else {
                $row->forceFill(['state' => 'swapping', 'old_ports' => $row->serving(), 'ports' => $pending, 'pending_ports' => null])->save();
                $entries[$key][2][] = $row->id;
            }
        }
        foreach ($entries as [$entry, $app, $waiting, $serving]) {
            try {
                $this->pushUpstreams($entry, $app, $user, $waiting);
            } catch (RuntimeException $e) {
                foreach (AppRemote::query()->whereIn('id', [...$waiting, ...$serving])->with(['machine', 'node'])->get() as $row) {
                    $this->fail($row, $e->getMessage(), $user);
                }

                continue;
            }
            foreach (AppRemote::query()->whereIn('id', $serving)->with(['machine', 'node'])->get() as $row) {
                $this->follow($row, $user);
            }
        }
    }

    /**
     * Copies on machines that stopped reporting stop being sent requests,
     * and a step that never heard back from its job stops waiting. They
     * come back through the autoscaler, or a change by hand.
     */
    public function checkNodes(): int
    {
        $changed = 0;
        foreach (AppRemote::query()->whereNotIn('state', ['failed', 'lost'])->with(['machine.workspace', 'node'])->get() as $row) {
            $node = $row->node;
            $user = $row->machine->workspace?->owner;
            $quiet = $node->last_seen_at === null || $node->last_seen_at->lt(now()->subSeconds(self::LOST_AFTER));
            if ($quiet) {
                $why = "{$node->name} stopped reporting, so its copies were taken out of the proxy.";
                if (in_array($row->state, ['removing', 'stopping'], true)) {
                    // On its way out anyway.
                    $row->delete();
                } else {
                    $row->forceFill(['state' => 'lost', 'ports' => [], 'pending_ports' => null, 'old_ports' => null, 'job_id' => null, 'error' => $why])->save();
                    AppScaling::record($row->machine, $row->service, 'hold', AppScaling::total($row->machine, $row->service), AppScaling::total($row->machine, $row->service), $why);
                }
                if ($user !== null) {
                    try {
                        $this->pushUpstreams($row->machine, $row->service, $user);
                    } catch (RuntimeException $e) {
                        report($e);
                    }
                }
                $changed++;

                continue;
            }
            // A step whose job is over without a word, or went quiet.
            if ($row->busy() && $user !== null) {
                $job = $row->job_id === null ? null : DaemonJob::query()->find($row->job_id);
                $stuck = $job === null
                    ? $row->updated_at === null || $row->updated_at->lt(now()->subMinutes(10))
                    : (! $job->isActive() && $job->updated_at?->lt(now()->subMinutes(2))) || $job->isStale();
                if ($stuck && $row->state === 'evicting') {
                    // The proxy may still send to them: they keep running.
                    $row->forceFill(['state' => 'failed', 'job_id' => null])->save();
                    $changed++;
                } elseif ($stuck) {
                    $this->fail($row, 'The machine never said how the change went.', $user);
                    $changed++;
                }
            }
        }

        return $changed;
    }

    /**
     * The app is gone or stopped on its own machine: its copies elsewhere
     * stop too, and the machines stop offering them.
     */
    public function forget(Machine $entry, string $app, User $user): void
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
            $this->offer($project, $node, $user);
        }
        // Started again, it sends to its own copies only.
        try {
            $this->pushUpstreams($entry, $app, $user);
        } catch (RuntimeException $e) {
            report($e);
        }
    }

    /**
     * A step failed: its copies stop being sent requests, then stop, and
     * the log says why. Copies the proxy may still send to are stopped
     * only once it has stopped (`evicting`); if it can't be told, they keep
     * running.
     */
    private function fail(AppRemote $row, string $why, User $user): void
    {
        $sentTo = $row->serving() !== [] || ($row->old_ports ?? []) !== [];
        $row->forceFill(['state' => 'failed', 'replicas' => 0, 'ports' => [], 'pending_ports' => null, 'old_ports' => null, 'job_id' => null, 'error' => mb_substr($why, 0, 500)])->save();
        AppScaling::record($row->machine, $row->service, 'refused', AppScaling::total($row->machine, $row->service), AppScaling::total($row->machine, $row->service),
            "Copies on {$row->node->name}: {$why}");
        if ($sentTo) {
            try {
                $push = $this->pushUpstreams($row->machine, $row->service, $user);
                $row->forceFill(['state' => 'evicting', 'job_id' => $push->id])->save();
            } catch (RuntimeException $e) {
                report($e);
            }

            return;
        }
        $this->stopThere($row, $user);
        $this->offer(self::project($row->machine, $row->service), $row->node, $user);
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
     * The release that's live on the app's own machine: the deploy (or the
     * deploy a rollback went back to) its copies elsewhere are made from,
     * keyed by that job, so new settings at the same commit count too.
     *
     * @return array{id: string, commit: string, spec: array<string, mixed>}|null
     */
    public static function liveRelease(Machine $entry, string $app): ?array
    {
        $last = DaemonJob::query()->where('machine_id', $entry->id)->where('service', $app)->whereIn('kind', ['deploy', 'rollback'])
            ->where('state', 'succeeded')->orderByDesc('finished_at')->orderByDesc('created_at')->limit(20)->get()
            ->first(fn (DaemonJob $job) => $job->kind === 'rollback' || AppDeploys::isApp($job->command['job'] ?? null));
        if ($last === null) {
            return null;
        }
        $deploy = $last;
        if ($last->kind === 'rollback') {
            $commit = strtolower((string) ($last->result['commit'] ?? ''));
            $deploy = $commit === '' ? null : DaemonJob::query()->where('machine_id', $entry->id)->where('service', $app)->where('kind', 'deploy')
                ->where('state', 'succeeded')->latest()->limit(50)->get()
                ->first(fn (DaemonJob $job) => AppDeploys::isApp($job->command['job'] ?? null) && str_starts_with(strtolower((string) ($job->command['job']['commit'] ?? '')), substr($commit, 0, 12)));
            if ($deploy === null) {
                return null;
            }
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
     * Whether the machine runs an app of its own by this name, which copies
     * under the same name would replace.
     */
    public static function clashes(Machine $node, string $app): bool
    {
        // Its latest release there decides: copies' deploys go as TRIGGER.
        $last = DaemonJob::query()->where('machine_id', $node->id)->where('service', $app)->whereIn('kind', ['deploy', 'release'])
            ->where('state', 'succeeded')->latest()->value('trigger');
        $own = DaemonJob::query()->where('machine_id', $node->id)->where('service', $app)->whereIn('kind', ['deploy', 'release'])
            ->where('state', 'succeeded')->exists() && $last !== self::TRIGGER;

        return $own || ProjectNode::query()->where('machine_id', $node->id)->where('name', $app)->exists();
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
        if (($reason = $this->queue->unavailable($machine, $kind)) !== null) {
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
