<?php

namespace App\Sso;

use App\Models\User;
use App\Models\Workspace;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoConnection;
use Illuminate\Database\Eloquent\Collection;

final class WorkspaceSso
{
    public static function connectionForEmail(Workspace $workspace, string $email): ?WorkspaceSsoConnection
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return null;
        }
        $domain = strtolower(substr($email, $at + 1));

        $connection = WorkspaceSsoConnection::forWorkspace($workspace)
            ->where('enabled', true)
            ->whereHas('domains', fn ($query) => $query->where('domain', $domain)->whereNotNull('verified_at'))
            ->first();

        return $connection?->isConfigured() ? $connection : null;
    }

    /** @return Collection<int, WorkspaceSsoConnection> */
    public static function usableConnections(Workspace $workspace): Collection
    {
        return WorkspaceSsoConnection::forWorkspace($workspace)->where('enabled', true)->get()->filter->isConfigured()->values();
    }

    public static function signedInThrough(Workspace $workspace, ?int $connectionId): bool
    {
        if ($connectionId === null || ! $workspace->hasSso()) {
            return false;
        }

        return WorkspaceSsoConnection::forWorkspace($workspace)->whereKey($connectionId)->where('enabled', true)->exists();
    }

    /**
     * Whether someone could get in at all while SSO is required: they have signed in through a connection that is
     * still on. Keys and tokens are held to this, as they have no session to ask.
     */
    public static function couldSatisfy(Workspace $workspace, User $user): bool
    {
        if (! $workspace->require_sso || $workspace->owner_id === $user->id || ! $workspace->hasSso()) {
            return true;
        }

        return SsoIdentity::query()
            ->where('user_id', $user->id)
            ->whereIn('connection_id', WorkspaceSsoConnection::forWorkspace($workspace)->where('enabled', true)->reorder()->select('id'))
            ->exists();
    }

    public static function satisfies(Workspace $workspace, User $user, ?string $via, ?int $connectionId): bool
    {
        if (! $workspace->require_sso || $workspace->owner_id === $user->id || ! $workspace->hasSso()) {
            return true;
        }

        return $via === 'sso' && self::signedInThrough($workspace, $connectionId);
    }
}
