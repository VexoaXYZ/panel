<?php

namespace App\Console\Commands\Concerns;

use App\Support\Console\PasswordInput;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * For a command that sets someone's password: read from standard input (or
 * asked for at a terminal), and held to the same rules as the panel's forms.
 */
trait TakesPassword
{
    /** The exit code when the password is refused, so a script can tell it from any other failure. */
    public const PASSWORD_REFUSED = 2;

    /** The password, or null once the reasons it was refused are printed. */
    protected function password(PasswordInput $input): ?string
    {
        $password = $input->atTerminal() ? (string) $this->secret('Password') : $input->read();

        // Long enough for any password manager; bcrypt only reads the first 72 bytes anyway.
        $validator = Validator::make(['password' => $password], [
            'password' => ['required', 'string', 'max:128', Password::default()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return null;
        }

        return $password;
    }
}
