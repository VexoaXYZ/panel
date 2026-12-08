<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Models\AppLoadBalancer;
use App\Models\Integration;
use App\Models\IntegrationServer;
use App\Models\Machine;
use App\Models\User;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\DeployRequest;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\IntegrationProviders;
use App\Support\Integrations\LoadBalancers\LoadBalancerSpec;
use App\Support\Integrations\LoadBalancers\LoadBalancerTarget;
use App\Support\Integrations\LoadBalancers\ManagesLoadBalancers;

/**
 * Cloud provider native load balancer (Hetzner, DigitalOcean, Vultr, AWS):
 * uses any connected integration that implements ManagesLoadBalancers to
 * create, reconcile targets on, and clean up a provider-managed LB.
 */
final class CloudLoadBalancerDriver extends LoadBalancerDriver
{
    public const string KEY = 'cloud_lb';

    public function __construct(private readonly IntegrationProviders $providers) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return self::t('Cloud provider load balancer');
    }

    public function description(): string
    {
        return self::t('Creates and keeps a native load balancer on your connected Hetzner, DigitalOcean, Vultr or AWS account.');
    }

    public function needsMultiEntry(): bool
    {
        return true;
    }

    public function available(Machine $entry, string $app): array
    {
        $accounts = $this->accounts($entry->workspace_id);
        if ($accounts === []) {
            return [
                'usable' => false,
                'reason' => self::t('Connect a Hetzner, DigitalOcean, Vultr or AWS account in Integrations to use a cloud load balancer.'),
                'details' => ['accounts' => []],
            ];
        }

        return [
            'usable' => true,
            'reason' => null,
            'details' => ['accounts' => $accounts],
        ];
    }

    public function sync(AppLoadBalancer $lb, Machine $entry, string $app, array $origins, ?User $user = null): LoadBalancerSyncResult
    {
        $config = $lb->config ?? [];
        $integrationId = is_int($config['integration_id'] ?? null) ? $config['integration_id'] : $lb->integration_id;
        $integration = $integrationId === null
            ? null
            : Integration::query()->where('workspace_id', $entry->workspace_id)->where('status', Integration::CONNECTED)->find($integrationId);

        if ($integration === null) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: self::KEY,
                error: self::t('Pick a connected cloud provider account for the load balancer.'),
                config: $config,
            );
        }

        $provider = $this->providers->get($integration->provider);
        if (! $provider instanceof ManagesLoadBalancers) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: $integration->provider,
                integrationId: $integration->id,
                error: self::t(':provider doesn’t support managed load balancers.', ['provider' => $integration->provider]),
                config: $config,
            );
        }

        $targets = $this->targets($integration, $origins);
        if ($targets === []) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: $integration->provider,
                integrationId: $integration->id,
                error: self::t('None of the machines serving :app have a public address for the load balancer.', ['app' => $app]),
                config: $config,
            );
        }

        $region = $this->resolveRegion($integration, $provider, $entry, $config);
        if ($region === null) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: $integration->provider,
                integrationId: $integration->id,
                error: self::t('Choose a region for the :provider load balancer.', ['provider' => $provider->name()]),
                config: $config,
            );
        }

        $spec = $this->buildSpec($entry, $app, $region, $targets, $config);

        try {
            $providerMeta = is_array($config['provider_meta'] ?? null) ? $config['provider_meta'] : [];
            $provisioned = is_string($lb->external_id) && $lb->external_id !== '' && $lb->integration_id === $integration->id
                ? $provider->syncLoadBalancer($integration, $lb->external_id, $spec, $lb->pool_id, $lb->monitor_id, $providerMeta)
                : $provider->createLoadBalancer($integration, $spec);
        } catch (IntegrationFailed $e) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: $integration->provider,
                integrationId: $integration->id,
                externalId: $lb->external_id,
                poolId: $lb->pool_id,
                monitorId: $lb->monitor_id,
                region: $region,
                error: $e->getMessage(),
                config: $config,
            );
        }

        return new LoadBalancerSyncResult(
            state: AppLoadBalancer::ACTIVE,
            mode: $integration->provider,
            integrationId: $integration->id,
            externalId: $provisioned->id,
            poolId: $provisioned->poolId,
            monitorId: $provisioned->monitorId,
            region: $provisioned->region,
            hostname: $spec->hostname,
            address: $provisioned->address,
            config: [
                ...$config,
                'integration_id' => $integration->id,
                'provider' => $integration->provider,
                'region' => $provisioned->region,
                'provider_meta' => $provisioned->meta,
            ],
        );
    }

    public function remove(AppLoadBalancer $lb, Machine $entry, string $app, ?User $user = null): void
    {
        if (! is_string($lb->external_id) || $lb->external_id === '' || $lb->integration === null) {
            return;
        }
        $provider = $this->providers->get($lb->integration->provider);
        if (! $provider instanceof ManagesLoadBalancers) {
            return;
        }
        $config = $lb->config ?? [];
        $region = (string) ($lb->region ?? $config['region'] ?? '');
        $providerMeta = is_array($config['provider_meta'] ?? null) ? $config['provider_meta'] : [];

        try {
            $provider->deleteLoadBalancer($lb->integration, $lb->external_id, $region, $lb->pool_id, $lb->monitor_id, $providerMeta);
        } catch (IntegrationFailed $e) {
            if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                report($e);
            }
        }
    }

    public function props(AppLoadBalancer $lb, Machine $entry, string $app, array $origins): array
    {
        $config = $lb->config ?? [];

        return [
            'integrationId' => $lb->integration_id,
            'provider' => $lb->mode ?? ($config['provider'] ?? null),
            'region' => $lb->region ?? ($config['region'] ?? null),
            'externalId' => $lb->external_id,
            'address' => $lb->address,
            'protocol' => $config['protocol'] ?? 'http',
        ];
    }

    /** @return list<array{id: int, provider: string, providerName: string, label: string, regions: list<array{id: string, name: string}>}> */
    public function accounts(int $workspaceId): array
    {
        $supported = [];
        foreach ($this->providers->all() as $key => $provider) {
            if ($provider instanceof ManagesLoadBalancers) {
                $supported[$key] = $provider;
            }
        }
        if ($supported === []) {
            return [];
        }

        $out = [];
        $rows = Integration::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('provider', array_keys($supported))
            ->where('status', Integration::CONNECTED)
            ->orderBy('label')
            ->get();

        foreach ($rows as $integration) {
            $provider = $supported[$integration->provider];
            $regions = [];
            try {
                $regions = $provider->loadBalancerRegions($integration);
            } catch (IntegrationFailed) {
                // Keep account selectable even if region listing transiently fails.
            }
            $out[] = [
                'id' => $integration->id,
                'provider' => $integration->provider,
                'providerName' => $provider->name(),
                'label' => $integration->label,
                'regions' => $regions,
            ];
        }

        return $out;
    }

    /**
     * @param  list<LoadBalancerOrigin>  $origins
     * @return list<LoadBalancerTarget>
     */
    private function targets(Integration $integration, array $origins): array
    {
        $machineIds = array_map(fn (LoadBalancerOrigin $o) => $o->machineId, $origins);
        $linked = IntegrationServer::query()
            ->where('integration_id', $integration->id)
            ->whereIn('machine_id', $machineIds)
            ->pluck('server_id', 'machine_id');

        $targets = [];
        foreach ($origins as $origin) {
            if (! $origin->healthy || $origin->replicas < 1 || $origin->address === null || $origin->address === '') {
                continue;
            }
            $externalServerId = $linked->get($origin->machineId);
            $targets[] = new LoadBalancerTarget(
                machineId: $origin->machineId,
                name: $origin->machineName,
                address: $origin->address,
                port: 80,
                providerServerId: is_string($externalServerId) ? $externalServerId : null,
                weight: max(1, $origin->replicas),
            );
        }

        return $targets;
    }

    /** @param  array<string, mixed>  $config */
    private function resolveRegion(Integration $integration, ManagesLoadBalancers $provider, Machine $entry, array $config): ?string
    {
        if (is_string($config['region'] ?? null) && trim($config['region']) !== '') {
            return trim($config['region']);
        }
        // Infer region from the entry machine's linked cloud server if it belongs to this integration.
        $linked = IntegrationServer::query()
            ->where('integration_id', $integration->id)
            ->where('machine_id', $entry->id)
            ->first();
        $loc = is_array($linked?->details) ? ($linked->details['location'] ?? null) : null;
        if (is_string($loc) && $loc !== '') {
            return $loc;
        }
        try {
            $regions = $provider->loadBalancerRegions($integration);

            return $regions[0]['id'] ?? null;
        } catch (IntegrationFailed) {
            return null;
        }
    }

    /**
     * @param  list<LoadBalancerTarget>  $targets
     * @param  array<string, mixed>  $config
     */
    private function buildSpec(Machine $entry, string $app, string $region, array $targets, array $config): LoadBalancerSpec
    {
        $deploy = AppDeploys::spec($entry, $app) ?? [];
        $domains = DeployRequest::plainDomains(array_values(array_filter((array) ($deploy['domains'] ?? []), 'is_string')));
        $healthPath = is_string($deploy['health']['path'] ?? null) && $deploy['health']['path'] !== '' ? $deploy['health']['path'] : '/';
        $protocol = in_array($config['protocol'] ?? null, ['http', 'tcp'], true) ? (string) $config['protocol'] : 'http';
        $safe = preg_replace('/[^a-z0-9-]/', '-', strtolower($app)) ?: 'app';
        $name = substr("serveros-{$entry->id}-{$safe}", 0, 32);

        return new LoadBalancerSpec(
            name: $name,
            region: $region,
            targets: $targets,
            healthPath: $healthPath,
            healthPort: 80,
            protocol: $protocol,
            listenPort: $protocol === 'tcp' ? 443 : 80,
            targetPort: $protocol === 'tcp' ? 443 : 80,
            hostname: $domains[0] ?? null,
            type: is_string($config['lb_type'] ?? null) && $config['lb_type'] !== '' ? $config['lb_type'] : null,
        );
    }
}
