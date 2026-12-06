<?php

namespace App\Sso;

use App\Enums\WorkspaceRole;
use App\Models\Workspace;
use App\Sso\Models\WorkspaceSsoRoleMapping;
use App\Support\Workspaces\RoleChoice;

final class GroupRoles
{
    /** @param  array<int|string, mixed>  $groups */
    public static function resolve(Workspace $workspace, array $groups): ?RoleChoice
    {
        $wanted = [];
        foreach ($groups as $group) {
            if (is_string($group) || is_int($group)) {
                $key = self::key((string) $group);
                if ($key !== '') {
                    $wanted[$key] = true;
                }
            }
        }
        if ($wanted === []) {
            return null;
        }

        $customRoles = $workspace->hasCustomRoles();
        $staffRoles = $workspace->hasStaffRoles();

        /** @var array{0: int, 1: RoleChoice}|null $best */
        $best = null;
        $mappings = WorkspaceSsoRoleMapping::forWorkspace($workspace)->with('customRole')->get();
        foreach ($mappings as $mapping) {
            /** @var WorkspaceSsoRoleMapping $mapping */
            if (! isset($wanted[self::key($mapping->group)])) {
                continue;
            }
            $choice = self::choice($mapping, $customRoles, $staffRoles);
            if ($choice === null) {
                continue;
            }
            $rank = self::rank($choice);
            if ($best === null || $rank > $best[0]) {
                $best = [$rank, $choice];
            }
        }

        return $best[1] ?? null;
    }

    public static function key(string $group): string
    {
        return mb_strtolower(trim($group));
    }

    public static function rank(RoleChoice $choice): int
    {
        if ($choice->custom !== null) {
            return 15;
        }

        return match ($choice->role) {
            WorkspaceRole::Owner => 40,
            WorkspaceRole::Admin => 30,
            WorkspaceRole::Member => 20,
            WorkspaceRole::Viewer => 10,
        };
    }

    private static function choice(WorkspaceSsoRoleMapping $mapping, bool $customRoles, bool $staffRoles): ?RoleChoice
    {
        if ($mapping->custom_role_id !== null) {
            return $customRoles && $mapping->customRole !== null
                ? RoleChoice::of(WorkspaceRole::Viewer, $mapping->customRole)
                : null;
        }

        $role = WorkspaceRole::tryFrom($mapping->role);
        if ($role === null || ! in_array($role, WorkspaceRole::assignable(), true) || ($role->isStaffRole() && ! $staffRoles)) {
            return null;
        }

        return RoleChoice::of($role, null);
    }
}
