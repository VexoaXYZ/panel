<?php

namespace App\Scim;

use App\Enums\WorkspaceRole;
use App\Models\Activity;
use App\Models\McpToken;
use App\Models\Workspace;
use App\Models\WorkspaceJoinRequest;
use App\Scim\Models\ScimUser;
use App\Support\Workspaces\RoleChoice;
use LogicException;

final class ScimMembership
{
    public static function guardOwner(ScimUser $scim, string $doing): void
    {
        $workspace = $scim->workspace;
        if ($workspace->owner_id !== $scim->user_id) {
            return;
        }

        Activity::system($workspace, 'scim.owner_kept', $scim->user->name, meta: ['attempt' => $doing]);

        throw new ScimException(403, "{$scim->user->email} owns {$workspace->name}, so provisioning can't remove them. Unassign them in your identity provider without deprovisioning, or move ownership to someone else first.", 'mutability');
    }

    public static function activate(ScimUser $scim): void
    {
        $workspace = $scim->workspace;
        $user = $scim->user;
        if ($workspace->hasMember($user)) {
            self::recompute($scim);

            return;
        }

        $choice = self::groupRole($scim) ?? self::defaultRole($workspace);
        ScimCeiling::require($choice->permissions(), "add people as {$choice->label()}");
        $workspace->members()->attach($user->id, ['role' => $choice->role->value, 'custom_role_id' => $choice->custom?->id]);
        $workspace->invitations()->whereRaw('lower(email) = ?', [mb_strtolower($user->email)])->delete();
        $workspace->joinRequests()->where('user_id', $user->id)->pending()->get()->each->decide(WorkspaceJoinRequest::APPROVED, null);

        Activity::system($workspace, 'member.join', $user->name, meta: ['role' => $choice->label(), 'email' => $user->email]);
    }

    public static function deactivate(ScimUser $scim, string $why): void
    {
        $workspace = $scim->workspace;
        $user = $scim->user;
        $wasMember = $workspace->hasMember($user);

        if ($wasMember) {
            ScimCeiling::require($workspace->permissionsOf($user), "remove {$user->email}");
            $workspace->members()->detach($user->id);
            McpToken::revokeFor($workspace, $user);
        }
        WorkspaceJoinRequest::blockReturn($workspace, $user, null);
        $workspace->invitations()->whereRaw('lower(email) = ?', [mb_strtolower($user->email)])->delete();

        $signedOut = false;
        if ($scim->created_user && ! $user->workspaces()->exists()) {
            $user->signOutEverywhere();
            $signedOut = true;
        }

        if ($wasMember) {
            Activity::system($workspace, 'member.remove', $user->name, meta: array_filter([
                'email' => $user->email,
                'reason' => $why,
                'signed_out' => $signedOut ?: null,
            ]));
        }
    }

    public static function recompute(ScimUser $scim): void
    {
        $workspace = $scim->workspace;
        $user = $scim->user;
        if (! $scim->active || $workspace->owner_id === $user->id) {
            return;
        }
        $membership = $workspace->members()->whereKey($user->id)->first()?->pivot;
        if ($membership === null || $membership->role === WorkspaceRole::Owner->value) {
            return;
        }

        $choice = self::groupRole($scim);
        $customRoleId = $membership->custom_role_id === null ? null : (int) $membership->custom_role_id;
        if ($choice === null || ($membership->role === $choice->role->value && $customRoleId === $choice->custom?->id)) {
            return;
        }

        ScimCeiling::require($workspace->permissionsOf($user), "change the role of {$user->email}");
        ScimCeiling::require($choice->permissions(), "make people {$choice->label()}");
        $workspace->members()->updateExistingPivot($user->id, ['role' => $choice->role->value, 'custom_role_id' => $choice->custom?->id]);
        Activity::system($workspace, 'member.role', $user->name, meta: ['role' => $choice->label(), 'groups' => self::groupNames($scim)]);
    }

    public static function groupRole(ScimUser $scim): ?RoleChoice
    {
        return ScimRoles::for($scim->workspace, self::groupNames($scim));
    }

    /** @return list<string> */
    public static function groupNames(ScimUser $scim): array
    {
        return array_values($scim->groups()->orderBy('display_name')->pluck('display_name')->all());
    }

    public static function defaultRole(Workspace $workspace): RoleChoice
    {
        foreach ([RoleChoice::value($workspace->scim_default_role, $workspace->scim_default_custom_role_id), 'member', 'admin'] as $value) {
            $choice = RoleChoice::parse($workspace, $value);
            if ($choice instanceof RoleChoice) {
                return $choice;
            }
        }

        throw new LogicException('Admin is always a role a workspace can give.');
    }
}
