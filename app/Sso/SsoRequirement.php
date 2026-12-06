<?php

namespace App\Sso;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceEmailDomain;
use App\Sso\Models\WorkspaceSsoConnection;
use Illuminate\Http\Request;

final class SsoRequirement
{
    public const string FLASH = 'sso_steer';

    public static function workspaceFor(string $email): ?Workspace
    {
        return self::connectionFor($email)?->workspace;
    }

    public static function connectionFor(string $email): ?WorkspaceSsoConnection
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return null;
        }
        $workspace = WorkspaceEmailDomain::query()
            ->where('domain', strtolower(substr($email, $at + 1)))
            ->whereNotNull('verified_at')
            ->first()?->workspace;

        if ($workspace === null || ! $workspace->require_sso || ! $workspace->hasSso()) {
            return null;
        }

        return WorkspaceSso::connectionForEmail($workspace, strtolower($email));
    }

    public static function steer(?User $user, string $email): ?Workspace
    {
        $workspace = self::workspaceFor(strtolower(trim($email)));
        if ($workspace === null || ($user !== null && $workspace->owner_id === $user->id)) {
            return null;
        }

        return $workspace;
    }

    public static function message(Workspace $workspace): string
    {
        return "{$workspace->name} signs in with SSO.";
    }

    public static function flash(Request $request, Workspace $workspace, ?string $email = null): void
    {
        $connection = $email !== null ? WorkspaceSso::connectionForEmail($workspace, strtolower(trim($email))) : null;
        if ($request->hasSession()) {
            $request->session()->flash(self::FLASH, [
                'workspace' => $workspace->name,
                'url' => $connection?->connectionStartUrl() ?? WorkspaceSsoConnection::startUrl($workspace),
            ]);
        }
    }
}
