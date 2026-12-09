<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Models\AppLoadBalancer;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ProjectMachine;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\DeployRequest;
use App\Support\Deploys\SiteSwitches;
use App\Support\Projects\ProjectNetwork;
use RuntimeException;

/**
 * Dedicated or elected ServerOS edge machines: each chosen project machine
 * serves the app's domains using its own reverse proxy (Caddy, nginx, Apache
 * or Traefik) and sends requests over the project's WireGuard network to
 * every copy of the app (including copies on the entry machine itself).
 * Keeps SiteTraffic access logs working with no extra proxy software.
 */
final class EdgeProxyDriver extends LoadBalancerDriver
{
    public const string KEY = 'edge_proxy';

    public function __construct(
        private readonly DaemonJobQueue $queue,
        private readonly ProjectNetwork $network,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return self::t('Dedicated edge proxies');
    }

    public function description(): string
    {
        return self::t('Serve the app’s domains from chosen project machines’ existing reverse proxies, routing to all copies over the private network.');
    }

    public function available(Machine $entry, string $app): array
    {
        $project = AppNodes::project($entry, $app);
        if ($project === null) {
            return [
                'usable' => false,
                'reason' => self::t('Add :app to a project with a private network to pick dedicated edge proxy machines.', ['app' => $app]),
                'details' => ['candidates' => []],
            ];
        }

        $candidates = AppNodes::candidates($entry, $app);
        $list = $candidates->map(fn (Machine $node) => [
            'id' => $node->id,
            'name' => $node->name,
            'address' => $node->ip_address,
            'proxy' => $node->proxy,
            'usable' => $node->isReporting() && $node->proxy !== 'none' && DaemonJobQueue::canRunMultiEntry($node),
            'reason' => $this->unusableReason($node),
        ])->values()->all();

        $anyUsable = collect($list)->contains(fn (array $item) => $item['usable']);

        return [
            'usable' => $anyUsable,
            'reason' => $anyUsable ? null : self::t('No other project machine with a supported proxy and updated daemon is ready to act as an edge proxy.'),
            'details' => ['candidates' => $list],
        ];
    }

    public function sync(AppLoadBalancer $lb, Machine $entry, string $app, array $origins, ?User $user = null): LoadBalancerSyncResult
    {
        $config = $lb->config ?? [];
        $edgeIds = array_values(array_unique(array_filter(is_array($config['edge_nodes'] ?? null) ? $config['edge_nodes'] : [], 'is_int')));
        if ($edgeIds === []) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: self::KEY,
                error: self::t('Pick at least one project machine to act as an edge proxy.'),
                config: $config,
            );
        }

        $project = AppNodes::project($entry, $app);
        if ($project === null) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: self::KEY,
                error: self::t(':app must belong to a project to use dedicated edge proxies.', ['app' => $app]),
                config: $config,
            );
        }

        $spec = AppDeploys::spec($entry, $app) ?? [];
        $domains = DeployRequest::plainDomains(array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')));
        if ($domains === []) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: self::KEY,
                error: self::t(':app has no domain to serve on edge proxies.', ['app' => $app]),
                config: $config,
            );
        }

        $actor = $user ?? $entry->workspace?->owner;
        if ($actor === null) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: self::KEY,
                error: self::t('No workspace owner is available to send edge proxy updates.'),
                config: $config,
            );
        }

        $this->network->sync($project, $actor);

        $memberIds = ProjectMachine::query()
            ->where('project_id', $project->id)
            ->pluck('machine_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $edges = Machine::query()
            ->where('workspace_id', $entry->workspace_id)
            ->whereIn('id', $edgeIds)
            ->get()
            ->keyBy('id');

        $previousEdgeIds = array_values(array_unique(array_filter(is_array($config['synced_edge_nodes'] ?? null) ? $config['synced_edge_nodes'] : [], 'is_int')));
        $removedIds = array_values(array_diff($previousEdgeIds, $edgeIds));
        if ($removedIds !== []) {
            $this->clearEdges($removedIds, $entry, $app, $actor);
        }
        // Edges taken off the list still route the app until their jobs
        // land (a rollout's update, the clear just sent): a version switch
        // waits for them too (AppLoadBalancing::routing()). Kept only while
        // such a job is on its way.
        $leaving = array_values(array_diff(array_unique([
            ...array_filter(is_array($config['leaving_edge_nodes'] ?? null) ? $config['leaving_edge_nodes'] : [], 'is_int'),
            ...$removedIds,
        ]), $edgeIds));
        $leaving = $leaving === [] ? [] : DaemonJob::query()->where('service', $app)->where('kind', 'upstreams')->whereIn('machine_id', $leaving)
            ->whereIn('state', ['queued', 'running'])->where('created_at', '>=', now()->subMinutes(30))
            ->pluck('machine_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $synced = [];
        $jobs = [];
        $addresses = [];
        $errors = [];
        $upstreamsCount = 0;
        $tls = AppLoadBalancing::originTlsPayload($lb, $entry, $app);
        $siteOptions = SiteSwitches::job($app, SiteSwitches::stored($entry, $app))['options'];

        foreach ($edgeIds as $id) {
            if ($id === $entry->id) {
                $errors[] = self::t(':machine is already the app’s entry machine and cannot be added as an edge proxy.', ['machine' => $entry->name]);

                continue;
            }
            $edge = $edges->get($id);
            if ($edge === null) {
                $errors[] = self::t('Machine #:id is no longer in this workspace.', ['id' => $id]);

                continue;
            }
            if (! in_array($edge->id, $memberIds, true)) {
                $errors[] = $edge->name.': '.self::t('Not a member of this app’s project.');

                continue;
            }
            // The edge's route is keyed by the app's name alone: it must not
            // be anyone else's there, neither an app of its own, copies of
            // another machine's app, nor another app's edge route.
            $why = match (AppNodes::clash($edge, $app, $entry)) {
                'own' => self::t('Already hosts its own app named :app.', ['app' => $app]),
                'other' => self::t('Already runs copies of another machine’s app named :app.', ['app' => $app]),
                default => self::claimedBy($edge, $entry, $app) !== null
                    ? self::t('Already serves another machine’s app named :app as an edge proxy.', ['app' => $app])
                    : null,
            };
            if ($why !== null) {
                $errors[] = $edge->name.': '.$why;

                continue;
            }
            if (($why = $this->unusableReason($edge)) !== null) {
                $errors[] = $edge->name.': '.$why;

                continue;
            }
            if (($unavailable = $this->queue->unavailable($edge, 'upstreams')) !== null) {
                $errors[] = $edge->name.': '.$unavailable;

                continue;
            }

            $remote = $this->wireguardUpstreams($origins, $edge->id);
            if ($remote === []) {
                $errors[] = $edge->name.': '.self::t('No healthy WireGuard container upstreams are ready yet.');

                continue;
            }
            $upstreamsCount = max($upstreamsCount, count($remote));

            $job = [
                'type' => 'upstreams',
                'service' => $app,
                'edge' => true,
                'domains' => $domains,
                'remote' => $remote,
                'health' => $spec['health'] ?? null,
                'options' => $siteOptions,
                ...$tls['job'],
            ];

            try {
                $jobs[] = $this->queue->queue($edge, $actor, 'upstreams', $job, $app, 180, trigger: AppNodes::TRIGGER, audit: false, secretEnv: $tls['secretEnv'])->id;
                $synced[] = $edge->id;
                if ($edge->ip_address !== '') {
                    $addresses[] = $edge->ip_address;
                }
            } catch (RuntimeException $e) {
                $errors[] = $edge->name.': '.$e->getMessage();
            }
        }

        $state = match (true) {
            $synced === [] => AppLoadBalancer::FAILED,
            $errors !== [] => AppLoadBalancer::DEGRADED,
            default => AppLoadBalancer::ACTIVE,
        };

        return new LoadBalancerSyncResult(
            state: $state,
            mode: self::KEY,
            hostname: $domains[0],
            address: $addresses === [] ? null : implode(', ', $addresses),
            error: $errors === [] ? null : implode(' ', $errors),
            config: [
                ...$config,
                'edge_nodes' => $edgeIds,
                'synced_edge_nodes' => $synced,
                'leaving_edge_nodes' => $leaving,
                'upstreams_count' => $upstreamsCount,
            ],
            jobs: $jobs,
        );
    }

    public function remove(AppLoadBalancer $lb, Machine $entry, string $app, ?User $user = null): void
    {
        $actor = $user ?? $entry->workspace?->owner;
        if ($actor === null) {
            return;
        }
        // Only edges this app's routes were sent to: ones picked but refused
        // (the entry itself, another app's machine) hold someone else's.
        $config = $lb->config ?? [];
        $ids = array_values(array_unique(array_filter(is_array($config['synced_edge_nodes'] ?? null) ? $config['synced_edge_nodes'] : [], 'is_int')));
        if ($ids !== []) {
            $this->clearEdges($ids, $entry, $app, $actor);
        }
    }

    public function props(AppLoadBalancer $lb, Machine $entry, string $app, array $origins): array
    {
        $config = $lb->config ?? [];
        $edgeIds = array_values(array_unique(array_filter(is_array($config['edge_nodes'] ?? null) ? $config['edge_nodes'] : [], 'is_int')));
        $edges = $edgeIds === [] ? [] : Machine::query()
            ->where('workspace_id', $entry->workspace_id)
            ->whereIn('id', $edgeIds)
            ->orderBy('name')
            ->get(['id', 'name', 'ip_address', 'proxy'])
            ->map(fn (Machine $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'address' => $m->ip_address,
                'proxy' => $m->proxy,
            ])->all();

        return [
            'edgeNodes' => $edges,
            'upstreamsCount' => (int) ($config['upstreams_count'] ?? 0),
        ];
    }

    /**
     * @param  list<LoadBalancerOrigin>  $origins
     * @return list<string>
     */
    private function wireguardUpstreams(array $origins, int $edgeMachineId): array
    {
        $list = [];
        foreach ($origins as $origin) {
            if (! $origin->healthy || $origin->ports === []) {
                continue;
            }
            // If this edge machine also hosts copies, route locally over loopback (validated against its ledger).
            if ($origin->machineId === $edgeMachineId) {
                foreach ($origin->ports as $port) {
                    if ($port > 1023) {
                        $list[] = '127.0.0.1:'.$port;
                    }
                }

                continue;
            }
            if ($origin->wireguardIp === null || $origin->wireguardIp === '') {
                continue;
            }
            foreach ($origin->ports as $port) {
                if ($port > 1023) {
                    $list[] = $origin->wireguardIp.':'.$port;
                }
            }
        }

        return array_values(array_unique($list));
    }

    /** @param  list<int>  $edgeIds */
    private function clearEdges(array $edgeIds, Machine $entry, string $app, User $actor): void
    {
        $edges = Machine::query()->where('workspace_id', $entry->workspace_id)->whereIn('id', $edgeIds)->get();
        foreach ($edges as $edge) {
            if (! $edge->isReporting() || ! DaemonJobQueue::canRunMultiEntry($edge)) {
                continue;
            }
            // Checked again now: the name may be someone else's there since.
            if ($edge->id === $entry->id || AppNodes::clash($edge, $app, $entry) !== null || self::claimedBy($edge, $entry, $app) !== null) {
                continue;
            }
            try {
                $this->queue->queue($edge, $actor, 'upstreams', [
                    'type' => 'upstreams',
                    'service' => $app,
                    'edge' => true,
                    'domains' => [],
                    'remote' => [],
                ], $app, 180, trigger: AppNodes::TRIGGER, audit: false);
            } catch (RuntimeException) {
                // Offline or unavailable edge machine; cleared next sync.
            }
        }
    }

    /** Another machine's app of this name whose edge route is on `edge`, if any. */
    public static function claimedBy(Machine $edge, Machine $entry, string $app): ?AppLoadBalancer
    {
        return AppLoadBalancer::query()->where('service', $app)->where('driver', self::KEY)
            ->where(fn ($query) => $query->whereNull('machine_id')->orWhere('machine_id', '!=', $entry->id))->get()
            ->first(fn (AppLoadBalancer $other) => in_array($edge->id, array_filter((array) ($other->config['synced_edge_nodes'] ?? []), 'is_int'), true));
    }

    private function unusableReason(Machine $node): ?string
    {
        if (! $node->isReporting()) {
            return self::t(':machine isn’t reporting right now.', ['machine' => $node->name]);
        }
        if ($node->proxy === 'none') {
            return self::t(':machine has no ServerOS reverse proxy enabled.', ['machine' => $node->name]);
        }
        if (! DaemonJobQueue::canRunMultiEntry($node)) {
            return self::t(':machine’s daemon is too old to act as a multi-entry edge proxy. Update it with “sudo serverosd update”.', ['machine' => $node->name]);
        }

        return null;
    }
}
