<?php

namespace App\Scim;

use App\Models\Workspace;
use App\Sso\GroupRoles;
use App\Support\Workspaces\RoleChoice;
use Closure;

final class ScimRoles
{
    /** @var (Closure(Workspace, list<string>): ?RoleChoice)|null */
    private static ?Closure $fake = null;

    /**
     * @param  list<string>  $groupNames
     */
    public static function for(Workspace $workspace, array $groupNames): ?RoleChoice
    {
        if (self::$fake !== null) {
            return (self::$fake)($workspace, $groupNames);
        }

        return GroupRoles::resolve($workspace, $groupNames);
    }

    /** @param  (Closure(Workspace, list<string>): ?RoleChoice)|null  $resolver */
    public static function fake(?Closure $resolver): void
    {
        self::$fake = $resolver;
    }
}
