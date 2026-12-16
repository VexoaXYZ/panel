<?php

namespace App\Support\Integrations\LoadBalancers;

/**
 * Desired specification for a cloud provider load balancer.
 */
final readonly class LoadBalancerSpec
{
    /**
     * @param  list<LoadBalancerTarget>  $targets
     */
    public function __construct(
        public string $name,
        public string $region,
        public array $targets,
        public string $healthPath = '/',
        public int $healthPort = 80,
        public string $protocol = 'http',
        public int $listenPort = 80,
        public int $targetPort = 80,
        public ?string $hostname = null,
        public ?string $type = null,
    ) {}
}
