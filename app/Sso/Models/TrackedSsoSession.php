<?php

namespace App\Sso\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $connection_id
 * @property int $user_id
 * @property string $session_id
 * @property string|null $saml_name_id
 * @property string|null $saml_name_id_format
 * @property string|null $saml_session_index
 * @property string|null $oidc_sid
 * @property string|null $oidc_sub
 * @property string|null $id_token
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read WorkspaceSsoConnection $connection
 * @property-read User $user
 */
class TrackedSsoSession extends Model
{
    protected $table = 'sso_sessions';

    protected $guarded = ['id'];

    protected $hidden = ['id_token'];

    protected function casts(): array
    {
        return ['id_token' => 'encrypted'];
    }

    /** @return BelongsTo<WorkspaceSsoConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(WorkspaceSsoConnection::class, 'connection_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
