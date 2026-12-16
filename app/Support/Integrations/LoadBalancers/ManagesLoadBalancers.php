<?php

namespace App\Support\Integrations\LoadBalancers;

use App\Models\Integration;
use App\Support\Integrations\IntegrationFailed;

/**
 * Implemented by cloud providers that can create, update targets on, and
 * delete native load balancers (Hetzner, DigitalOcean, Vultr, AWS).
 */
interface ManagesLoadBalancers
{
    /**
     * Regions where this account can create load balancers.
     *
     * @return list<array{id: string, name: string}>
     */
    public function loadBalancerRegions(Integration $integration): array;

    /**
     * Creates a new load balancer at the provider with the given targets.
     *
     * @throws IntegrationFailed
     */
    public function createLoadBalancer(Integration $integration, LoadBalancerSpec $spec): ProvisionedLoadBalancer;

    /**
     * Reconciles targets and health checks on an existing load balancer.
     *
     * @param  array<string, mixed>  $meta
     *
     * @throws IntegrationFailed
     */
    public function syncLoadBalancer(Integration $integration, string $externalId, LoadBalancerSpec $spec, ?string $poolId = null, ?string $monitorId = null, array $meta = []): ProvisionedLoadBalancer;

    /**
     * Deletes a load balancer ServerOS created. Missing resources are ignored.
     *
     * @param  array<string, mixed>  $meta
     *
     * @throws IntegrationFailed
     */
    public function deleteLoadBalancer(Integration $integration, string $externalId, string $region, ?string $poolId = null, ?string $monitorId = null, array $meta = []): void;
}
