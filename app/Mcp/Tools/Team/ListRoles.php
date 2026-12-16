<?php

namespace App\Mcp\Tools\Team;

use App\Enums\WorkspacePermission;
use App\Enums\WorkspaceRole;
use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Models\WorkspaceCustomRole;

final class ListRoles extends Tool
{
    public function name(): string
    {
        return 'list_roles';
    }

    public function title(): string
    {
        return 'List roles';
    }

    public function description(): string
    {
        return 'Lists the roles in the workspace and what each may do. Built-in: Owner (everything, including billing; one per workspace, can’t be given), Admin, Member and Viewer, each with its description, permissions, whether the plan offers it (`available`: Member and Viewer are on Pro and Scale, so on Essential people join as Admins) and how many people have it. '
            .'Then the workspace’s own roles (`customRoles`, a Scale feature) with their permissions and how many people have each; off Scale they’re kept but not in use, and the people given them have Viewer access. Everyone in a workspace can view it; permissions are what a role may change. Pass a role’s `value` as the role to invite_member or change_member_role.';
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $workspace = $context->workspace;
        $hasStaff = $workspace->hasStaffRoles();
        $hasCustom = $workspace->hasCustomRoles();
        $permission = fn (WorkspacePermission $p) => ['value' => $p->value, 'label' => $p->label()];

        $memberships = $workspace->members()->get(['users.id'])->map(fn ($m) => [
            'role' => $m->pivot->role,
            'custom' => $m->pivot->custom_role_id,
        ]);
        $customCounts = $memberships->whereNotNull('custom')->countBy('custom');
        $builtInCounts = $memberships
            ->filter(fn (array $m) => ! $hasCustom || $m['custom'] === null)
            ->countBy('role');

        $roles = array_map(fn (WorkspaceRole $role) => [
            'value' => $role->value,
            'label' => $role->label(),
            'description' => $role->description(),
            'permissions' => array_values(array_map($permission, array_filter($role->permissions(), fn (WorkspacePermission $p) => in_array($p, WorkspacePermission::offered(), true)))),
            'assignable' => $role !== WorkspaceRole::Owner,
            'available' => $role === WorkspaceRole::Owner || ! $role->isStaffRole() || $hasStaff,
            'members' => (int) ($builtInCounts[$role->value] ?? 0),
        ], WorkspaceRole::cases());

        $customRoles = $workspace->customRoles()->get()->map(fn (WorkspaceCustomRole $role) => [
            'value' => "custom:{$role->id}",
            'id' => $role->id,
            'name' => $role->name,
            'description' => $role->description,
            'permissions' => array_values(array_map($permission, array_filter(
                WorkspacePermission::cases(),
                fn (WorkspacePermission $p) => $role->grants($p),
            ))),
            'inUse' => $hasCustom,
            'members' => (int) ($customCounts[$role->id] ?? 0),
        ])->all();

        $notes = ['Everyone in a workspace can view everything in it; a role’s permissions are what it may change.'];
        if (! $hasStaff) {
            $notes[] = 'Member and Viewer roles need a plan. Choose one first.';
        }
        $notes[] = match (true) {
            $hasCustom => 'Custom roles replace the base role’s permissions.',
            default => 'Custom roles need a plan.'.($customRoles === [] ? '' : ' The ones listed are kept, but not in use: people given them have Viewer access.'),
        };

        $yours = $workspace->roleOf($context->user) ?? WorkspaceRole::Viewer;

        return [
            'roles' => $roles,
            'customRoles' => $customRoles,
            'hasStaffRoles' => $hasStaff,
            'hasCustomRoles' => $hasCustom,
            'permissions' => array_map($permission, WorkspacePermission::offered()),
            'you' => [
                'role' => $yours->value,
                'roleLabel' => Team::label($yours, $workspace->customRoleOf($context->user)),
                'canManageMembers' => $context->can(WorkspacePermission::ManageMembers),
            ],
            'notes' => $notes,
            'url' => $context->url(Team::PAGE),
        ];
    }
}
