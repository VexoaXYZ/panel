<?php

namespace App\Scim\Models;

use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $workspace_id
 * @property int $user_id
 * @property string|null $external_id
 * @property string $user_name
 * @property string $user_name_key
 * @property bool $active
 * @property bool $created_user
 * @property array<string, mixed>|null $resource
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read User $user
 */
class ScimUser extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'created_user' => 'boolean',
            'resource' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ScimUser $user): void {
            $user->uuid = $user->uuid ?: (string) Str::uuid();
        });
        static::saving(function (ScimUser $user): void {
            $user->user_name_key = self::key($user->user_name);
        });
    }

    public static function key(string $userName): string
    {
        return mb_strtolower(trim($userName));
    }

    /** @return HasMany<ScimUser, Workspace> */
    public static function forWorkspace(Workspace $workspace): HasMany
    {
        return $workspace->hasMany(self::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<ScimGroup, $this> */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(ScimGroup::class, 'scim_group_members');
    }
}
