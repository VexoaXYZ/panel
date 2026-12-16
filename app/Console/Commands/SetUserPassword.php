<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\TakesPassword;
use App\Models\AccountEvent;
use App\Models\User;
use App\Support\Console\PasswordInput;
use Illuminate\Console\Command;

class SetUserPassword extends Command
{
    use TakesPassword;

    protected $signature = 'user:password {email : The account to set the password of}';

    protected $description = 'Set someone’s password, read from standard input, and sign them out everywhere';

    public function handle(PasswordInput $input): int
    {
        $email = $this->argument('email');
        $email = strtolower(trim(is_string($email) ? $email : ''));
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->orderBy('id')->first();
        if ($user === null) {
            $this->error("No account uses {$email}.");

            return self::FAILURE;
        }

        $password = $this->password($input);
        if ($password === null) {
            return self::PASSWORD_REFUSED;
        }

        $user->forceFill(['password' => $password, 'password_set_at' => now()])->save();
        AccountEvent::record($user, 'password.command');
        // Whoever was signed in with the old one is asked for the new one.
        $user->signOutEverywhere();

        $this->info("{$user->email} has a new password, and is signed out everywhere.");

        return self::SUCCESS;
    }
}
