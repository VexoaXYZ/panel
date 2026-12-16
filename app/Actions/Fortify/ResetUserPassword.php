<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Support\Auth\WaysIn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /** @param  array<string, string>  $input */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        // Whoever put the account on an address it never confirmed may not own it,
        // so the reset link (which does reach the owner) also drops every way in
        // set up before: passkeys, two-factor, connected accounts, SSO links and keys.
        $unconfirmed = ! $user->hasVerifiedEmail();

        DB::transaction(function () use ($user, $input, $unconfirmed) {
            if ($unconfirmed) {
                WaysIn::clear($user, 'password_reset');
            }

            $user->forceFill([
                'password' => $input['password'],
                'password_set_at' => now(),
            ])->save();
        });

        $user->signOutEverywhere();
    }
}
