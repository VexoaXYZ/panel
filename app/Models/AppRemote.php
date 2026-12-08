<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An app's copies on another machine of its project (AppNodes).
 *
 * @property int $id
 * @property int $machine_id the app's own machine, whose proxy serves it
 * @property string $service
 * @property int $node_machine_id
 * @property string|null $commit
 * @property string|null $release_id the entry's deploy or rollback job the copies are of
 * @property int $replicas copies running there, as it last said
 * @property int $target copies the step under way is for
 * @property list<int>|null $ports what the app's proxy sends to
 * @property list<int>|null $pending_ports started, not yet sent to
 * @property list<int>|null $old_ports the version before, until it's retired
 * @property string $state
 * @property string|null $job_id the job the step waits on
 * @property bool $proxy_owed the app's proxy hasn't yet said it stopped sending to ports taken off this row
 * @property string|null $error
 * @property CarbonImmutable|null $failed_at when its copies last failed or were lost
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine $machine
 * @property-read Machine $node
 */
class AppRemote extends Model
{
    /** Steps that wait on a job or the network, and their order. */
    public const array BUSY = ['starting', 'exposing', 'adding', 'draining', 'shrinking', 'removing', 'stopping', 'rolling', 'roll_exposing', 'roll_staged', 'swapping', 'unrouting', 'retiring', 'evicting', 'replacing'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ports' => 'array', 'pending_ports' => 'array', 'old_ports' => 'array', 'proxy_owed' => 'boolean', 'failed_at' => 'datetime'];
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

    public function busy(): bool
    {
        return in_array($this->state, self::BUSY, true);
    }

    /** @return list<int> */
    public function serving(): array
    {
        return array_map('intval', $this->ports ?? []);
    }
}
