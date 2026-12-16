<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Support\Extensions\Extensions;

/**
 * Registry of every load balancer driver available to scaled apps: built-in
 * drivers plus any registered by packages through Extensions.
 */
final class LoadBalancerProviders
{
    /** @var array<string, LoadBalancerDriver> */
    private array $drivers = [];

    public function __construct(private readonly Extensions $extensions)
    {
        $this->register(app(EntryProxyDriver::class));
        $this->register(app(CloudflareLoadBalancerDriver::class));
        $this->register(app(EdgeProxyDriver::class));
        $this->register(app(CloudLoadBalancerDriver::class));
        $this->register(app(ExternalLoadBalancerDriver::class));
    }

    public function register(LoadBalancerDriver $driver): void
    {
        $this->drivers[$driver->key()] = $driver;
    }

    public function get(string $key): ?LoadBalancerDriver
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string, LoadBalancerDriver> */
    public function all(): array
    {
        $all = $this->drivers;
        foreach ($this->extensions->loadBalancerDrivers() as $driver) {
            $all[$driver->key()] = $driver;
        }

        return $all;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->all());
    }
}
