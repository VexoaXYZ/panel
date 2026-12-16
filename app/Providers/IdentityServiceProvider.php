<?php

namespace App\Providers;

use App\Models\Workspace;
use App\Scim\Http\WorkspaceScimController;
use App\Scim\Models\ScimUser;
use App\Scim\Scim;
use App\Sso\Console\RefreshSsoMetadata;
use App\Sso\Http\EndSsoSessionsEndedElsewhere;
use App\Sso\Http\RequireWorkspaceSso;
use App\Sso\Http\WorkspaceSsoController;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\SsoRequirement;
use App\Sso\SsoSignInHooks;
use App\Sso\SteerToSso;
use App\Support\Edition;
use App\Support\Extensions\Extensions;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/** Single sign-on (SAML, OIDC) and SCIM provisioning. */
class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $extensions = $this->app->make(Extensions::class);

        $extensions->routes(Extensions::SIGN_IN, function () {
            require base_path('routes/sso.php');
        });
        $extensions->routes(Extensions::WORKSPACE, function () {
            require base_path('routes/sso-workspace.php');
        });
        $this->loadRoutesFrom(base_path('routes/scim.php'));

        $this->scim($extensions);
        $this->sso($extensions);
    }

    private function scim(Extensions $extensions): void
    {
        $extensions->addPageProps('workspace/settings/Members', fn (Request $request, ?Workspace $workspace) => [
            'scim' => $workspace !== null && $request->user()?->can('manageMembers', $workspace) === true ? WorkspaceScimController::props($workspace) : null,
        ]);

        $extensions->addMemberProps(function (Workspace $workspace, array $userIds): array {
            $provisioned = array_flip(ScimUser::forWorkspace($workspace)->where('active', true)->pluck('user_id')->all());

            return array_combine($userIds, array_map(fn (int $id) => ['scim' => isset($provisioned[$id])], $userIds));
        });

        $extensions->addExceptionRenderer(fn ($e, $request) => Scim::renderException($e, $request));
    }

    private function sso(Extensions $extensions): void
    {
        $extensions->addMiddleware(Extensions::WORKSPACE_SIGN_IN, RequireWorkspaceSso::class);
        $extensions->addMiddleware(Extensions::WEB, EndSsoSessionsEndedElsewhere::class);
        $extensions->addMiddleware(Extensions::PASSWORD_SIGN_IN, SteerToSso::class);
        $extensions->addSignInHooks(new SsoSignInHooks);

        $extensions->addPageProps('workspace/settings/Security', fn (Request $request, ?Workspace $workspace) => [
            'sso' => $workspace !== null && $request->user()?->can('manageSettings', $workspace) === true ? WorkspaceSsoController::props($request, $workspace) : null,
        ]);
        // A self-hosted install only offers SSO at sign-in once a workspace has set it up.
        $extensions->addPageProps('auth/Login', fn (Request $request) => [
            'ssoSteer' => $request->session()->get(SsoRequirement::FLASH),
            'ssoSignIn' => ! Edition::selfHosted() || WorkspaceSsoConnection::query()->where('enabled', true)->exists(),
        ]);

        RateLimiter::for('sso-discover', fn (Request $request) => [
            Limit::perMinute(10)->by('sso-discover|'.$request->ip()),
            Limit::perDay(200)->by('sso-discover-day|'.$request->ip()),
        ]);
        RateLimiter::for('sso', fn (Request $request) => Limit::perMinute(60)->by('sso|'.$request->ip()));

        if ($this->app->runningInConsole()) {
            $this->commands([RefreshSsoMetadata::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('sso:refresh-metadata')->dailyAt('04:23')->withoutOverlapping();
        });
    }
}
