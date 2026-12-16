<?php

namespace App\Scim\Models;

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
 * @property string|null $external_id
 * @property string $display_name
 * @property string $display_name_key
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 */
class ScimGroup extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (ScimGroup $group): void {
            $group->uuid = $group->uuid ?: (string) Str::uuid();
        });
        static::saving(function (ScimGroup $group): void {
            $group->display_name_key = self::key($group->display_name);
        });
    }

    public static function key(string $displayName): string
    {
        return mb_strtolower(trim($displayName));
    }

    /** @return HasMany<ScimGroup, Workspace> */
    public static function forWorkspace(Workspace $workspace): HasMany
    {
        return $workspace->hasMany(self::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsToMany<ScimUser, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(ScimUser::class, 'scim_group_members')->withPivot('created_at');
    }
}
