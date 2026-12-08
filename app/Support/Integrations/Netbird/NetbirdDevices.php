<?php

namespace App\Support\Integrations\Netbird;

use App\Models\Integration;
use App\Models\Machine;
use App\Models\NetbirdPeer;
use App\Support\Integrations\IntegrationFailed;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Throwable;

/**
 * A NetBird account's peers as last seen, and which of them are the
 * workspace's machines: every peer whose NetBird address is on a machine's
 * interface, then every peer whose connection IP is the machine's public IP,
 * then every peer with the machine's hostname. A match has to be the only one.
 */
final class NetbirdDevices
{
    /**
     * Lists the peers, keeps them, drops vanished ones and links new ones.
     *
     * @return Collection<int, NetbirdPeer>
     *
     * @throws IntegrationFailed
     */
    public function sync(Integration $integration): Collection
    {
        $provider = $integration->provider();
        if (! $provider instanceof NetbirdProvider) {
            return collect();
        }
        $peers = $provider->client($integration)->peers();
        $kept = [];

        foreach ($peers as $peer) {
            $id = self::peerId($peer['id'] ?? null);
            if ($id === null) {
                continue;
            }
            $row = NetbirdPeer::query()->firstOrNew(['integration_id' => $integration->id, 'peer_id' => $id]);
            $fields = [
                'name' => self::text($peer['name'] ?? null) ?? self::text($peer['hostname'] ?? null) ?? '',
                'hostname' => self::text($peer['hostname'] ?? null) ?? '',
                'ip' => self::ip($peer['ip'] ?? null),
                'ipv6' => self::ip($peer['ipv6'] ?? null),
                'dns_label' => self::text($peer['dns_label'] ?? null),
                'os' => self::text($peer['os'] ?? null, 40),
                'version' => self::text($peer['version'] ?? null, 80),
                'groups' => self::groups($peer['groups'] ?? null),
                'connection_ip' => self::ip($peer['connection_ip'] ?? null),
                'connected' => is_bool($peer['connected'] ?? null) ? $peer['connected'] : null,
                'created_at_peer' => self::time($peer['created_at'] ?? null),
                'last_seen_at' => self::time($peer['last_seen'] ?? null),
                'synced_at' => now(),
            ];
            try {
                $row->fill($fields)->save();
            } catch (UniqueConstraintViolationException $e) {
                // A refresh running at the same moment inserted this peer
                // between our lookup and this insert; update that row.
                $row = NetbirdPeer::query()->firstOrNew(['integration_id' => $integration->id, 'peer_id' => $id]);
                if (! $row->exists) {
                    throw $e;
                }
                $row->fill($fields)->save();
            }
            $kept[] = $row->id;
        }

        NetbirdPeer::query()->where('integration_id', $integration->id)->whereNotIn('id', $kept)->delete();
        $this->link($integration);
        $integration->forceFill(['meta' => [...($integration->meta ?? []), 'peers' => count($kept)]])->save();

        return $this->rows($integration);
    }

    /** @return Collection<int, NetbirdPeer> */
    public function rows(Integration $integration): Collection
    {
        return NetbirdPeer::query()->where('integration_id', $integration->id)
            ->with('machine:id,workspace_id,name,provider,icon_path')
            ->orderByRaw('machine_id is null')->orderBy('hostname')->get();
    }

    public function link(Integration $integration): void
    {
        $rows = NetbirdPeer::query()->where('integration_id', $integration->id)->get();
        $machines = $integration->workspace->machines()->get(['id', 'workspace_id', 'name', 'ip_address', 'facts']);

        $free = $machines->values();
        $matched = [];

        // A public IP that more than one peer connects from says nothing about
        // which of them is a machine behind it, so no peer that shares one is
        // matched by it, whether it already has a machine or not.
        $sharedConnections = array_filter(
            array_count_values($rows->map(fn (NetbirdPeer $row) => strtolower((string) $row->connection_ip))->filter()->all()),
            fn (int $peers) => $peers > 1,
        );
        $byOwnConnection = fn (NetbirdPeer $row, Machine $machine): bool => ! isset($sharedConnections[strtolower((string) $row->connection_ip)])
            && self::byConnection($row, $machine);

        // A step at a time over every peer and machine: address first, then
        // connection IP, then hostname. Within a step, pair everything before
        // assigning anything, so a peer or machine with two possible matches
        // waits for the next step instead of being claimed by row order. That
        // is what keeps two peers behind one NAT from stealing each other.
        foreach ([NetbirdPeer::ADDRESS => self::byAddress(...), NetbirdPeer::CONNECTION => $byOwnConnection, NetbirdPeer::HOSTNAME => self::byHostname(...)] as $how => $test) {
            $pairs = [];
            $claims = [];
            foreach ($rows->reject(fn (NetbirdPeer $row) => isset($matched[$row->id])) as $row) {
                foreach ($free as $machine) {
                    if ($test($row, $machine)) {
                        $pairs[$row->id][] = $machine->id;
                        $claims[$machine->id] = ($claims[$machine->id] ?? 0) + 1;
                    }
                }
            }

            foreach ($pairs as $rowId => $machineIds) {
                if (count($machineIds) !== 1 || $claims[$machineIds[0]] !== 1) {
                    continue;
                }
                $matched[$rowId] = ['machine_id' => $machineIds[0], 'linked_by' => $how];
                $free = $free->reject(fn (Machine $machine) => $machine->id === $machineIds[0])->values();
            }
        }

        // Only save the rows whose link changed, so a refresh that finds the
        // same links never clears one on its way to setting it again.
        foreach ($rows as $row) {
            $link = $matched[$row->id] ?? ['machine_id' => null, 'linked_by' => null];
            if ($row->machine_id !== $link['machine_id'] || $row->linked_by !== $link['linked_by']) {
                $row->forceFill($link)->save();
            }
        }
    }

    /** @return array<string, mixed> */
    public static function peerProps(NetbirdPeer $peer): array
    {
        return [
            'id' => $peer->id,
            'peerId' => $peer->peer_id,
            'name' => $peer->name,
            'hostname' => $peer->hostname,
            'address' => $peer->address(),
            'dnsLabel' => $peer->dns_label,
            'os' => $peer->os,
            'version' => $peer->version,
            'online' => $peer->online(),
            'lastSeen' => $peer->last_seen_at?->toIso8601String(),
            'linkedBy' => $peer->linked_by,
        ];
    }

    /**
     * The account page's peer list: every peer and which are machines.
     *
     * @return array<string, mixed>
     */
    public function accountProps(Integration $integration): array
    {
        $error = null;
        try {
            $rows = $this->sync($integration);
        } catch (IntegrationFailed $e) {
            $error = $e->getMessage();
            $rows = $this->rows($integration);
        } catch (Throwable $e) {
            report($e);
            $error = __('The peer list couldn’t be loaded. Try again in a minute.');
            $rows = $this->rows($integration);
        }

        return [
            'peers' => array_values($rows->map(fn (NetbirdPeer $row) => [
                ...self::peerProps($row),
                'machine' => $row->machine === null ? null : [
                    'id' => $row->machine->id,
                    'name' => $row->machine->name,
                    'href' => '/machines/'.$row->machine->id,
                ],
            ])->all()),
            'error' => $error,
        ];
    }

    private static function byAddress(NetbirdPeer $row, Machine $machine): bool
    {
        $own = [];
        foreach ($machine->facts['interfaces'] ?? [] as $interface) {
            foreach ((array) ($interface['addresses'] ?? []) as $address) {
                $own[] = strtolower(explode('/', (string) $address)[0]);
            }
        }

        return array_intersect(array_filter([strtolower((string) $row->ip), strtolower((string) $row->ipv6)]), $own) !== [];
    }

    private static function byConnection(NetbirdPeer $row, Machine $machine): bool
    {
        return $row->connection_ip !== null
            && $machine->ip_address !== ''
            && strcasecmp($row->connection_ip, $machine->ip_address) === 0;
    }

    private static function byHostname(NetbirdPeer $row, Machine $machine): bool
    {
        $name = strtolower($row->hostname);
        if ($name === '') {
            return false;
        }
        $hostname = strtolower((string) ($machine->facts['hostname'] ?? ''));

        return $name === $hostname || $name === strtolower($machine->name);
    }

    /** A peer's id as it's kept, or null when the reply didn't give a usable one. */
    public static function peerId(mixed $id): ?string
    {
        return is_string($id) && $id !== '' && mb_strlen($id) <= 64 ? $id : null;
    }

    private static function text(mixed $value, int $max = 255): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, $max) : null;
    }

    /** @return list<string> */
    private static function groups(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($group) => is_array($group) ? self::text($group['id'] ?? null, 64) : self::text($group, 64),
            $values,
        )));
    }

    private static function ip(mixed $value): ?string
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '' || str_starts_with($value, '0001-')) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
