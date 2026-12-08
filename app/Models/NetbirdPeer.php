<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A peer on a connected NetBird account as last seen, and the machine it is.
 *
 * @property int $id
 * @property int $integration_id
 * @property int|null $machine_id
 * @property string $peer_id
 * @property string $name
 * @property string $hostname
 * @property string|null $ip
 * @property string|null $ipv6
 * @property string|null $dns_label
 * @property string|null $os
 * @property string|null $version
 * @property list<string>|null $groups
 * @property string|null $connection_ip
 * @property bool|null $connected whether NetBird says it's connected
 * @property string|null $linked_by address, connection or hostname
 * @property CarbonImmutable|null $created_at_peer
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $synced_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Integration $integration
 * @property-read Machine|null $machine
 */
class NetbirdPeer extends Model
{
    public const string ADDRESS = 'address';

    public const string CONNECTION = 'connection';

    public const string HOSTNAME = 'hostname';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'groups' => 'array',
            'connected' => 'boolean',
            'created_at_peer' => 'datetime',
            'last_seen_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /** The peer's NetBird IPv4 address, or its IPv6 one. */
    public function address(): ?string
    {
        return $this->ip ?: $this->ipv6;
    }

    public function online(): bool
    {
        return $this->connected ?? ($this->last_seen_at !== null && $this->last_seen_at->gt(now()->subMinutes(5)));
    }

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
