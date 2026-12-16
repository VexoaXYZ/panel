<?php

namespace App\Support\Integrations\LoadBalancers;

/**
 * A load balancer created or updated at a cloud provider (Hetzner,
 * DigitalOcean, Vultr, AWS).
 */
final readonly class ProvisionedLoadBalancer
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $id,
        public string $region,
        public ?string $address,
        public ?string $poolId = null,
        public ?string $monitorId = null,
        public array $meta = [],
    ) {}
}
