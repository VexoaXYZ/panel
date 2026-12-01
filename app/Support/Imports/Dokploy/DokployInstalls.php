<?php

namespace App\Support\Imports\Dokploy;

use App\Models\Machine;
use App\Models\Workspace;

/**
 * Where Dokploy runs in a workspace, from what the daemon found on each
 * machine: Dokploy's own container (dokploy/dokploy), which runs as a Swarm
 * service named dokploy.
 */
final class DokployInstalls
{
    public static function on(Machine $machine): bool
    {
        foreach ((array) ($machine->inventory['services'] ?? []) as $service) {
            if (! is_array($service)) {
                continue;
            }
            $image = strtolower((string) ($service['details']['image'] ?? ''));
            $name = strtolower(ltrim((string) ($service['name'] ?? ''), '/'));
            if (str_starts_with($image, 'dokploy/dokploy:') || $image === 'dokploy/dokploy' || preg_match('/^dokploy(\.\d+(\.[a-z0-9]+)?)?$/', $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The workspace's machines that run Dokploy.
     *
     * @return list<int>
     */
    public static function machines(Workspace $workspace): array
    {
        return array_values($workspace->machines()->whereNotNull('inventory')->get(['id', 'inventory'])
            ->filter(fn (Machine $machine) => self::on($machine))
            ->map(fn (Machine $machine) => $machine->id)
            ->all());
    }
}
