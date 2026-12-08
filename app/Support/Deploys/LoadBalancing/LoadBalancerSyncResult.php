<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Models\AppLoadBalancer;

/**
 * What a LoadBalancerDriver::sync() call accomplished, persisted onto the
 * app's AppLoadBalancer row.
 */
final readonly class LoadBalancerSyncResult
{
    /**
     * @param  array<string, mixed>  $config  merged into app_load_balancers.config
     */
    public function __construct(
        public string $state = AppLoadBalancer::ACTIVE,
        public ?string $mode = null,
        public ?int $integrationId = null,
        public ?string $externalId = null,
        public ?string $poolId = null,
        public ?string $monitorId = null,
        public ?string $region = null,
        public ?string $hostname = null,
        public ?string $address = null,
        public ?string $error = null,
        public array $config = [],
    ) {}
}
