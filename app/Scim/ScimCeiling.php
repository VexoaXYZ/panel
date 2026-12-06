<?php

namespace App\Scim;

use App\Enums\WorkspacePermission;
use App\Enums\WorkspaceRole;
use App\Scim\Models\WorkspaceScimToken;
use Closure;

/**
 * A SCIM token works for whoever made it, so it gives and takes away no more access than they could in the
 * dashboard. Outside a SCIM request there is no ceiling.
 */
final class ScimCeiling
{
    /** @var list<WorkspacePermission>|null */
    private static ?array $held = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    public static function within(WorkspaceScimToken $token, Closure $do): mixed
    {
        $before = self::$held;
        self::$held = self::of($token);
        try {
            return $do();
        } finally {
            self::$held = $before;
        }
    }

    /**
     * What the token's maker had when they made it, less anything they have lost since. Once they have left the
     * workspace, only a token made with an Admin's access keeps working.
     *
     * @return list<WorkspacePermission>
     */
    public static function of(WorkspaceScimToken $token): array
    {
        $workspace = $token->workspace;
        $maker = $token->creator;
        $now = $maker !== null && $workspace->hasMember($maker) ? $workspace->permissionsOf($maker) : null;

        if ($token->ceiling === null) {
            return $now ?? [];
        }

        $then = array_values(array_filter(array_map(fn (string $p) => WorkspacePermission::tryFrom($p), $token->ceiling)));
        if ($now === null) {
            return array_diff(self::values(WorkspaceRole::Admin->permissions()), self::values($then)) === [] ? $then : [];
        }

        return array_values(array_filter($then, fn (WorkspacePermission $p) => in_array($p, $now, true)));
    }

    /** @param  list<WorkspacePermission>  $permissions */
    public static function covers(array $permissions): bool
    {
        if (self::$held === null) {
            return true;
        }
        foreach ($permissions as $permission) {
            if (in_array($permission, WorkspacePermission::offered(), true) && ! in_array($permission, self::$held, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param  list<WorkspacePermission>  $permissions */
    public static function require(array $permissions, string $doing): void
    {
        if (! self::covers($permissions)) {
            throw new ScimException(403, "This SCIM token can’t {$doing}: whoever made it has less access than that. Ask someone with that access to make a new token.", 'mutability');
        }
    }

    /**
     * @param  list<WorkspacePermission>  $permissions
     * @return list<string>
     */
    private static function values(array $permissions): array
    {
        return array_map(fn (WorkspacePermission $p) => $p->value, $permissions);
    }
}
