<?php

namespace App\Sso\Http;

use App\Models\Workspace;
use App\Sso\SsoSession;
use App\Sso\WorkspaceSso;
use App\Support\Admin\Impersonation;
use App\Support\Auth\GoogleTeamAccess;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class RequireWorkspaceSso
{
    public const string SWITCH_ROUTE = 'workspace.sso-sign-in';

    public function handle(Request $request, Closure $next): Response
    {
        $workspace = $request->route('workspace');
        $user = $request->user();

        if (! $workspace instanceof Workspace
            || $user === null
            || ! $workspace->require_sso
            || $request->routeIs(self::SWITCH_ROUTE)
            || Impersonation::active($request)) {
            return $next($request);
        }

        $via = $request->hasSession() ? $request->session()->get(GoogleTeamAccess::VIA) : null;
        if (WorkspaceSso::satisfies($workspace, $user, is_string($via) ? $via : null, SsoSession::connectionId($request))) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "{$workspace->name} asks you to sign in with SSO.",
                'code' => 'sso_required',
            ], 403);
        }

        return Inertia::render('auth/SsoRequired', [
            'workspace' => $workspace->name,
            'provider' => (WorkspaceSso::connectionForEmail($workspace, $user->email) ?? WorkspaceSso::usableConnections($workspace)->first())?->name,
            'email' => $user->email,
            'switchUrl' => route(self::SWITCH_ROUTE, ['workspace' => $workspace->slug]),
        ])->toResponse($request);
    }
}
