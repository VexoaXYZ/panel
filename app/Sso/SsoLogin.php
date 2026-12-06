<?php

namespace App\Sso;

use App\Models\User;
use App\Sso\Models\WorkspaceSsoConnection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

final class SsoLogin
{
    public function __construct(private readonly SsoSessionTracker $tracker) {}

    /** @param  array<string, string|null>  $ids */
    public function complete(Request $request, WorkspaceSsoConnection $connection, User $user, array $ids): RedirectResponse
    {
        $current = $request->user();
        if ($current instanceof User && ! $current->is($user)) {
            $intended = $request->session()->get('url.intended');
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if (is_string($intended)) {
                $request->session()->put('url.intended', $intended);
            }
        }

        $request->session()->put(SsoSession::PENDING, $connection->id);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $this->tracker->start($request, $connection, $user, $ids);

        Cookie::queue(Cookie::forget(Auth::guard('web')->getRecallerName()));

        return redirect()->intended($connection->workspace->url());
    }
}
