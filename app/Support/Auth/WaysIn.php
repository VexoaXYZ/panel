<?php

namespace App\Support\Auth;

use App\Models\AccountEvent;
use App\Models\McpOAuthCode;
use App\Models\McpToken;
use App\Models\User;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\TrackedSsoSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Whoever set an account up on an address it never confirmed may not own that address.
 * When its real owner turns up (a password reset link, their company's single sign-on
 * or directory), everything that lets anyone else in goes: passkeys, two-factor,
 * connected accounts, SSO links, keys and app connections, and every session.
 */
final class WaysIn
{
    public static function clear(User $user, string $why, bool $password = false): void
    {
        DB::transaction(function () use ($user, $password): void {
            $user->passkeys()->delete();
            $user->socialAccounts()->delete();
            SsoIdentity::query()->where('user_id', $user->id)->delete();
            TrackedSsoSession::query()->where('user_id', $user->id)->delete();
            McpToken::query()->active()->where('user_id', $user->id)->get()->each->revoke();
            McpOAuthCode::query()->where('user_id', $user->id)->delete();

            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                ...($password ? ['password' => Str::password(64), 'password_set_at' => null] : []),
            ])->save();
        });

        $user->signOutEverywhere();
        AccountEvent::record($user, 'sign_in_methods.cleared', ['reason' => $why]);
    }
}
