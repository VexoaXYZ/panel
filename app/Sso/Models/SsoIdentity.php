<?php

namespace App\Sso\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $connection_id
 * @property int $user_id
 * @property string $subject
 * @property string $email
 * @property CarbonImmutable|null $last_login_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 * @property-read WorkspaceSsoConnection $connection
 */
#[Fillable(['connection_id', 'user_id', 'subject', 'email', 'last_login_at'])]
class SsoIdentity extends Model
{
    protected function casts(): array
    {
        return ['last_login_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<WorkspaceSsoConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(WorkspaceSsoConnection::class, 'connection_id');
    }
}
