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
 * jobFinished() and networkUp() move it on. A machine that stops reporting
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
        $row->target = $target;

        if ($target === $have) {
            return null;
        }
        if ($target > $have) {
            $commit = $this->liveCommit($entry, $app);
            $job = $have > 0 && $row->commit === $commit
                ? $this->send($node, $user, 'scale', ['type' => 'scale', 'service' => $app, 'replicas' => $target, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true], $app)
                : $this->deploy($entry, $app, $node, $target, $commit, false, $user);
            $row->forceFill(['state' => 'starting', 'job_id' => $job->id, 'error' => null])->save();

            return $job;
        }

        // Fewer: the entry stops sending to them first.
        $row->forceFill([
            'state' => $target === 0 ? 'removing' : 'draining',
            'ports' => array_slice($row->serving(), 0, $target),
            'error' => null,
        ])->save();

        return $this->pushUpstreams($entry, $app, $user, waiting: [$row->id]);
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
     * After the entry deploys a new version or rolls back: the copies
     * elsewhere follow, one machine at a time each, without a gap.
     */
    public function roll(Machine $entry, string $app, User $user): void
    {
        $commit = $this->liveCommit($entry, $app);
        foreach (self::rows($entry, $app) as $row) {
            if ($row->state !== 'serving' || $row->replicas < 1 || $row->commit === $commit) {
                continue;
            }
            try {
                $job = $this->deploy($entry, $app, $row->node, (int) $row->replicas, $commit, true, $user);
                $row->forceFill(['state' => 'rolling', 'job_id' => $job->id, 'target' => $row->replicas, 'error' => null])->save();
            } catch (RuntimeException $e) {
                $this->fail($row, $e->getMessage(), $user);
            }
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
                $this->fail($row, (string) ($job->error['message'] ?? 'The machine couldn’t make the change.'), $user);

                continue;
            }
            $this->advance($row, $job, $user);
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
                $this->offer($project, $row->node, $user);
                break;

            case 'swapping':
                // The entry sends to the new version now: the old one goes.
                $retire = $this->send($row->node, $user, 'retire', ['type' => 'retire', 'service' => $row->service], $row->service);
                $row->forceFill(['state' => 'retiring', 'job_id' => $retire->id])->save();
                break;

            case 'retiring':
                $row->forceFill(['state' => 'serving', 'old_ports' => null, 'job_id' => null])->save();
                $this->offer($project, $row->node, $user);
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
                break;

            case 'stopping':
                $node = $row->node;
                $row->delete();
                $this->offer($project, $node, $user);
                break;
        }
    }

    /**
     * The network on `node` was brought up with the ports offered: copies
     * waiting to be offered are sent requests now.
     */
    public function networkUp(Project $project, int $nodeId, User $user): void
    {
        $entries = [];
        foreach (AppRemote::query()->where('node_machine_id', $nodeId)->whereIn('state', ['exposing', 'roll_exposing'])->with('machine')->get() as $row) {
            if (self::project($row->machine, $row->service)?->id !== $project->id) {
                continue;
            }
            $pending = array_map('intval', $row->pending_ports ?? []);
            if ($row->state === 'exposing') {
                $row->forceFill(['state' => 'serving', 'ports' => $pending, 'pending_ports' => null])->save();
                $entries[$row->machine_id.'|'.$row->service] = [$row->machine, $row->service, []];
            } else {
                $row->forceFill(['state' => 'swapping', 'old_ports' => $row->serving(), 'ports' => $pending, 'pending_ports' => null])->save();
                $key = $row->machine_id.'|'.$row->service;
                $entries[$key] = [$row->machine, $row->service, [...($entries[$key][2] ?? []), $row->id]];
            }
        }
        foreach ($entries as [$entry, $app, $waiting]) {
            try {
                $this->pushUpstreams($entry, $app, $user, $waiting);
            } catch (RuntimeException $e) {
                foreach (AppRemote::query()->whereIn('id', $waiting)->get() as $row) {
                    $this->fail($row, $e->getMessage(), $user);
                }
            }
        }
    }

    /**
     * Machines that stopped reporting: their copies stop being sent
     * requests. They come back through the autoscaler, or a change by hand.
     */
    public function checkNodes(): int
    {
        $lost = 0;
        foreach (AppRemote::query()->whereNotIn('state', ['failed', 'lost'])->with(['machine.workspace', 'node'])->get() as $row) {
            $node = $row->node;
            $quiet = $node->last_seen_at === null || $node->last_seen_at->lt(now()->subSeconds(self::LOST_AFTER));
            if (! $quiet) {
                continue;
            }
            $user = $row->machine->workspace?->owner;
            $row->forceFill(['state' => 'lost', 'ports' => [], 'job_id' => null, 'error' => "{$node->name} stopped reporting, so its copies were taken out of the proxy."])->save();
            AppScaling::record($row->machine, $row->service, 'hold', AppScaling::total($row->machine, $row->service), AppScaling::total($row->machine, $row->service),
                "{$node->name} stopped reporting, so its copies were taken out of the proxy.");
            if ($user !== null) {
                try {
                    $this->pushUpstreams($row->machine, $row->service, $user);
                } catch (RuntimeException $e) {
                    report($e);
                }
            }
            $lost++;
        }

        return $lost;
    }

    /** A step failed: its copies stop being sent requests, and the log says why. */
    private function fail(AppRemote $row, string $why, User $user): void
    {
        $wasServed = $row->serving() !== [];
        $row->forceFill(['state' => 'failed', 'ports' => [], 'job_id' => null, 'error' => mb_substr($why, 0, 500)])->save();
        AppScaling::record($row->machine, $row->service, 'refused', AppScaling::total($row->machine, $row->service), AppScaling::total($row->machine, $row->service),
            "Copies on {$row->node->name}: {$why}");
        if ($wasServed) {
            try {
                $this->pushUpstreams($row->machine, $row->service, $user);
            } catch (RuntimeException $e) {
                report($e);
            }
        }
    }

    /** Brings the project network on `node` up again, with the ports it offers now. */
    private function offer(?Project $project, Machine $node, User $user): void
    {
        if ($project !== null) {
            $this->network->refresh($project, $node, $user);
        }
    }

    /**
     * The app's live spec, as a release of copies for another machine's
     * proxy: no domains, no release or post-deploy command (they ran on
     * the app's own machine), its own machine's limits.
     */
    private function deploy(Machine $entry, string $app, Machine $node, int $replicas, string $commit, bool $keepPrevious, User $user): DaemonJob
    {
        $spec = AppDeploys::spec($entry, $app) ?? throw new RuntimeException("{$app} has no deploy to copy.");
        $spec = AppLimits::forJob($entry, $spec);
        $spec['commit'] = $commit;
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

    private function liveCommit(Machine $entry, string $app): string
    {
        $spec = AppDeploys::spec($entry, $app) ?? [];

        return AppDeploys::liveCommit($entry, $app, $spec);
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
