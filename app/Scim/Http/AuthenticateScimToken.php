<?php

namespace App\Scim\Http;

use App\Scim\Models\WorkspaceScimToken;
use App\Scim\Scim;
use App\Scim\ScimCeiling;
use App\Support\Audit\AuditContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateScimToken
{
    public const int FAILURES_PER_MINUTE = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $failures = 'scim-fail:'.$request->ip();
        if (RateLimiter::tooManyAttempts($failures, self::FAILURES_PER_MINUTE)) {
            return Scim::error(429, 'Too many requests with a wrong token. Try again in a minute.', null, ['Retry-After' => (string) RateLimiter::availableIn($failures)]);
        }

        $secret = $request->bearerToken();
        $token = $secret === null || $secret === '' ? null : WorkspaceScimToken::findActive($secret);
        if ($token === null || (string) $token->workspace_id !== (string) $request->route('tenant')) {
            RateLimiter::hit($failures, 60);

            return Scim::error(401, $secret === null
                ? 'Send the workspace’s SCIM token as a bearer token: Authorization: Bearer scim_…'
                : 'That SCIM token is invalid, has been revoked, or is for another workspace.', null, ['WWW-Authenticate' => 'Bearer realm="ServerOS SCIM"']);
        }

        $workspace = $token->workspace;
        if (! $workspace->hasScim()) {
            return Scim::error(403, "Provisioning with SCIM needs a plan, and {$workspace->name} doesn’t have one now. Nothing was changed.");
        }

        $key = 'scim:'.$token->id;
        if (RateLimiter::tooManyAttempts($key, Scim::RATE_LIMIT)) {
            $retry = RateLimiter::availableIn($key);

            return Scim::error(429, 'This token may make '.Scim::RATE_LIMIT." requests a minute. Try again in {$retry} seconds.", null, ['Retry-After' => (string) $retry]);
        }
        RateLimiter::hit($key, 60);

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        $request->attributes->set('scim.workspace', $workspace);
        $request->attributes->set('scim.token', $token);

        return ScimCeiling::within($token, fn () => AuditContext::within(['via' => 'scim', 'client' => $token->name], fn () => $next($request)));
    }
}
