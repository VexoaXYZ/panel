<?php

namespace App\Sso;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

class SteerToSso
{
    public function handle(Request $request, Closure $next): mixed
    {
        $email = strtolower(trim((string) $request->input(Fortify::username())));
        $password = $request->input('password');

        if ($email !== '' && is_string($password) && SsoRequirement::workspaceFor($email) !== null) {
            $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
            $workspace = SsoRequirement::steer($user, $email);

            if ($user !== null && $workspace !== null && Hash::check($password, $user->password)) {
                SsoRequirement::flash($request, $workspace, $email);

                throw ValidationException::withMessages([Fortify::username() => SsoRequirement::message($workspace)]);
            }
        }

        return $next($request);
    }
}
