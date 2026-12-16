<?php

namespace App\Scim\Models;

use App\Enums\WorkspacePermission;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property string $token_hash
 * @property string $token_prefix
 * @property CarbonImmutable|null $last_used_at
 * @property string|null $last_used_ip
 * @property int|null $created_by
 * @property list<string>|null $ceiling
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read User|null $creator
 */
class WorkspaceScimToken extends Model
{
    public const string PREFIX = 'scim_';

    public const int MAX = 10;

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'ceiling' => 'array',
        ];
    }

    /** @return HasMany<WorkspaceScimToken, Workspace> */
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
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** @return array{0: self, 1: string} */
    public static function issue(Workspace $workspace, ?User $by, string $name): array
    {
        $secret = self::PREFIX.Str::random(48);
        $token = self::query()->create([
            'workspace_id' => $workspace->id,
            'name' => $name,
            'token_hash' => self::hash($secret),
            'token_prefix' => substr($secret, 0, 12),
            'created_by' => $by?->id,
            'ceiling' => $by === null ? null : array_map(fn (WorkspacePermission $p) => $p->value, $workspace->permissionsOf($by)),
        ]);

        return [$token, $secret];
    }

    public static function findActive(string $secret): ?self
    {
        return self::query()->active()->where('token_hash', self::hash($secret))->with('workspace')->first();
    }

    public function revoke(): void
    {
        if ($this->revoked_at === null) {
            $this->forceFill(['revoked_at' => now()])->save();
        }
    }
}
