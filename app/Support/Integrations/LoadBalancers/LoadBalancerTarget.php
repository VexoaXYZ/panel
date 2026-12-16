<?php

namespace App\Support\Integrations\LoadBalancers;

/**
 * One backend server/IP behind a cloud provider load balancer.
 */
final readonly class LoadBalancerTarget
{
    public function __construct(
        public int $machineId,
        public string $name,
        public string $address,
        public int $port = 443,
        public ?string $providerServerId = null,
        public int $weight = 1,
    ) {}
}
