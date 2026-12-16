<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Signing an account out everywhere deletes its session rows, which only works where
 * sessions are rows. So every session also notes when it signed in, and one that
 * signed in before the account was last signed out everywhere is turned away.
 */
final class SessionCutoff
{
    public const string SIGNED_IN_AT = 'auth.signed_in_at';

    public static function now(): int
    {
        return (int) floor(microtime(true) * 1_000_000);
    }

    public static function stamp(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SIGNED_IN_AT, self::now());
        }
    }

    public static function ended(Request $request, User $user): bool
    {
        if ($user->sessions_ended_at === null || ! $request->hasSession()) {
            return false;
        }
        $at = $request->session()->get(self::SIGNED_IN_AT);

        return ! is_int($at) || $at <= $user->sessions_ended_at;
    }
}
