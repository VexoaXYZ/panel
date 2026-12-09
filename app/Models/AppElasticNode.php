<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cloud server provisioned automatically for an app's elastic scaling pool.
 *
 * @property int $id
 * @property int|null $machine_id null once the app's machine is gone and only its cleanup is left
 * @property string $service
 * @property int $integration_id
 * @property int|null $integration_operation_id
 * @property int|null $node_machine_id
 * @property string $server_id
 * @property string $name
 * @property string $location
 * @property string $server_type
 * @property float|null $hourly_cost
 * @property string|null $currency
 * @property string $state
 * @property string|null $error
 * @property CarbonImmutable|null $failed_at when it failed, kept after its server is deleted
 * @property CarbonImmutable|null $idle_since
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $terminated_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine|null $machine
 * @property-read Machine|null $node
 * @property-read Integration $integration
 * @property-read IntegrationOperation|null $operation
 */
#[Fillable([
    'machine_id',
    'service',
    'integration_id',
    'integration_operation_id',
    'node_machine_id',
    'server_id',
    'name',
    'location',
    'server_type',
    'hourly_cost',
    'currency',
    'state',
    'error',
    'failed_at',
    'idle_since',
    'ready_at',
    'terminated_at',
])]
class AppElasticNode extends Model
{
    public const string PROVISIONING = 'provisioning';

    public const string JOINING_NETWORK = 'joining_network';

    public const string READY = 'ready';

    public const string DRAINING = 'draining';

    public const string CLEANUP_PENDING = 'cleanup_pending';

    public const string TERMINATING = 'terminating';

    public const string TERMINATED = 'terminated';

    public const string FAILED = 'failed';

    /** States that count against an app's max_nodes ceiling and hourly cap. */
    public const array ACTIVE = [
        self::PROVISIONING,
        self::JOINING_NETWORK,
        self::READY,
        self::DRAINING,
        self::CLEANUP_PENDING,
        self::TERMINATING,
    ];

    /** States representing a worker still being booted or wired up. */
    public const array IN_FLIGHT = [
        self::PROVISIONING,
        self::JOINING_NETWORK,
    ];

    protected function casts(): array
    {
        return [
            'hourly_cost' => 'float',
            'idle_since' => 'immutable_datetime',
            'ready_at' => 'immutable_datetime',
            'terminated_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'node_machine_id');
    }

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** @return BelongsTo<IntegrationOperation, $this> */
    public function operation(): BelongsTo
    {
        return $this->belongsTo(IntegrationOperation::class, 'integration_operation_id');
    }

    public function active(): bool
    {
        return in_array($this->state, self::ACTIVE, true);
    }
}
