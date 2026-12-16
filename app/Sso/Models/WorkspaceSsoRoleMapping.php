<?php

namespace App\Sso\Models;

use App\Models\Workspace;
use App\Models\WorkspaceCustomRole;
use App\Support\Workspaces\RoleChoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $workspace_id
 * @property string $group
 * @property string $role
 * @property int|null $custom_role_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read WorkspaceCustomRole|null $customRole
 */
#[Fillable(['group', 'role', 'custom_role_id'])]
class WorkspaceSsoRoleMapping extends Model
{
    /** @return HasMany<WorkspaceSsoRoleMapping, Workspace> */
    public static function forWorkspace(Workspace $workspace): HasMany
    {
        return $workspace->hasMany(self::class)->orderBy('group');
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<WorkspaceCustomRole, $this> */
    public function customRole(): BelongsTo
    {
        return $this->belongsTo(WorkspaceCustomRole::class);
    }

    /** @return array{id: int, group: string, role: string, label: string} */
    public function toPageProps(): array
    {
        return [
            'id' => $this->id,
            'group' => $this->group,
            'role' => RoleChoice::value($this->role, $this->custom_role_id),
            'label' => $this->customRole->name ?? ucfirst($this->role),
        ];
    }
}
