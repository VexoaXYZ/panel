<?php

namespace App\Sso;

use App\Models\User;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Auth\GoogleTeamAccess;
use App\Support\Extensions\SignInHooks;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class SsoSignInHooks extends SignInHooks
{
    public function signInRoutes(): array
    {
        return [
            'sso.callback' => 'sso',
            'sso.callback.connection' => 'sso',
            'sso.saml.finish' => 'sso',
            'sso.link.password' => 'sso',
            'sso.link.code' => 'sso',
            'sso.link.passkey' => 'sso',
        ];
    }

    public function refuseSocialSignIn(Request $request, ?User $user, string $email): ?string
    {
        foreach (array_unique([$email, Str::lower((string) $user?->email)]) as $address) {
            if ($address !== '' && ($steer = SsoRequirement::steer($user, $address)) !== null) {
                SsoRequirement::flash($request, $steer, $address);

                return SsoRequirement::message($steer);
            }
        }

        return null;
    }

    public function signedIn(Request $request, User $user, string $method): void
    {
        $session = $request->session();
        $connection = $session->pull(SsoSession::PENDING);
        $method === SsoSession::VIA && is_int($connection)
            ? $session->put(SsoSession::CONNECTION, $connection)
            : $session->forget(SsoSession::CONNECTION);
        $session->forget(SsoSession::TRACKED);
    }

    public function challenged(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(SsoSession::PENDING);
        }
    }

    public function signingOut(Request $request): ?string
    {
        $tracker = app(SsoSessionTracker::class);
        $tracked = $tracker->current($request);
        if ($tracked === null) {
            return null;
        }

        $url = app(IdpLogout::class)->urlFor($tracked);
        $tracker->forget($tracked);

        return $url;
    }

    public function meetsTwoFactor(Workspace $workspace, User $user, Request $request): bool
    {
        $connection = SsoSession::connectionId($request);

        return $connection !== null && WorkspaceSso::signedInThrough($workspace, $connection);
    }

    public function refuseWorkspace(Workspace $workspace, User $user, ?Request $request): ?string
    {
        if ($request === null) {
            return WorkspaceSso::couldSatisfy($workspace, $user)
                ? null
                : "{$workspace->name} requires SSO, and this account hasn’t signed in with it there.";
        }
        if (Impersonation::active($request)) {
            return null;
        }
        $via = $request->hasSession() ? $request->session()->get(GoogleTeamAccess::VIA) : null;

        return WorkspaceSso::satisfies($workspace, $user, is_string($via) ? $via : null, SsoSession::connectionId($request))
            ? null
            : "{$workspace->name} asks you to sign in with SSO.";
    }

    public function handoff(Request $request): array
    {
        return [
            'sso' => $request->session()->get(SsoSession::CONNECTION),
            'sso_session' => $request->session()->get(SsoSession::TRACKED),
        ];
    }

    public function receiveHandoff(Request $request, array $carried, User $user): void
    {
        if (is_int($carried['sso'] ?? null)) {
            $request->session()->put(SsoSession::CONNECTION, $carried['sso']);
        }
        if (is_int($carried['sso_session'] ?? null)) {
            app(SsoSessionTracker::class)->carry($request, $carried['sso_session'], $user->id);
        }
    }
}
