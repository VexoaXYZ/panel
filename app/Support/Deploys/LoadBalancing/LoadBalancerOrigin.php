<?php

namespace App\Support\Deploys\LoadBalancing;

/**
 * One machine serving copies of an app that a load balancer distributes
 * traffic across.
 */
final readonly class LoadBalancerOrigin
{
    /**
     * @param  list<int>  $ports  local ports exposed on the project's private network
     */
    public function __construct(
        public int $machineId,
        public string $machineName,
        public ?string $address,
        public int $port,
        public int $replicas,
        public float $weight,
        public ?string $tunnelTarget = null,
        public ?string $wireguardIp = null,
        public array $ports = [],
        public bool $isEntry = false,
        public bool $healthy = true,
    ) {}

    /** Where an external or Cloudflare load balancer reaches this machine. */
    public function publicTarget(): ?string
    {
        return $this->tunnelTarget ?? $this->address;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'machineId' => $this->machineId,
            'machineName' => $this->machineName,
            'address' => $this->address,
            'port' => $this->port,
            'replicas' => $this->replicas,
            'weight' => $this->weight,
            'tunnelTarget' => $this->tunnelTarget,
            'wireguardIp' => $this->wireguardIp,
            'ports' => $this->ports,
            'isEntry' => $this->isEntry,
            'healthy' => $this->healthy,
        ];
    }
}
