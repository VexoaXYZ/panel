<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Load balancing state for one app across its serving machines.
 *
 * @property int $id
 * @property int|null $machine_id null once its machine is gone and only its cleanup is left
 * @property int|null $workspace_id
 * @property string $service
 * @property string $driver
 * @property string|null $mode
 * @property int|null $integration_id
 * @property string|null $external_id
 * @property string|null $pool_id
 * @property string|null $monitor_id
 * @property string|null $region
 * @property string|null $hostname
 * @property string|null $address
 * @property list<array<string, mixed>>|null $origins
 * @property array<string, mixed>|null $config
 * @property array<string, string>|null $secrets
 * @property string $state
 * @property string|null $error
 * @property CarbonImmutable|null $synced_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine|null $machine
 * @property-read Workspace|null $workspace
 * @property-read Integration|null $integration
 */
#[Hidden(['secrets'])]
class AppLoadBalancer extends Model
{
    public const string IDLE = 'idle';

    public const string SYNCING = 'syncing';

    public const string ACTIVE = 'active';

    public const string DEGRADED = 'degraded';

    public const string FAILED = 'failed';

    public const string REMOVING = 'removing';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'origins' => 'array',
            'config' => 'array',
            'secrets' => 'encrypted:array',
            'synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function hasOriginCa(): bool
    {
        $secrets = $this->secrets ?? [];

        return is_string($secrets['origin_ca_cert'] ?? null) && trim($secrets['origin_ca_cert']) !== ''
            && is_string($secrets['origin_ca_key'] ?? null) && trim($secrets['origin_ca_key']) !== '';
    }
}
