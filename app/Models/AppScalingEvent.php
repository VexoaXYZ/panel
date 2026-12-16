<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One scaling decision for an app: what was done (or not) and why.
 *
 * @property int $id
 * @property int $machine_id
 * @property string $service
 * @property string $action up, down, manual, hold or refused
 * @property int $from_replicas
 * @property int $to_replicas
 * @property string $reason
 * @property list<array{0: string, 1: array<string, string|int|float>}>|null $reason_parts
 * @property array<string, mixed>|null $metrics
 * @property string|null $daemon_job_id
 * @property int|null $user_id
 * @property int $repeats
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read DaemonJob|null $job
 * @property-read User|null $user
 */
class AppScalingEvent extends Model
{
    public const array ACTIONS = ['up', 'down', 'manual', 'hold', 'refused'];

    /** Decisions that changed how many copies run. */
    public const array CHANGES = ['up', 'down', 'manual'];

    /** Rows kept per app. */
    public const int KEEP = 500;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['metrics' => 'array', 'reason_parts' => 'array'];
    }

    /** @return BelongsTo<DaemonJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(DaemonJob::class, 'daemon_job_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
