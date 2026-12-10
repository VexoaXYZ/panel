<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Integration;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Integrations\WorkspaceIntegrations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The paths a connected OpenBao lets app settings point at. With none,
 * anyone who can deploy can use any secret its sign-in can read.
 */
class OpenBaoPathsController extends Controller
{
    #[Audited]
    public function update(Request $request, Workspace $workspace, Integration $integration): RedirectResponse
    {
        abort_unless($integration->workspace_id === $workspace->id && $integration->provider === 'openbao', 404);
        Gate::authorize(WorkspaceIntegrations::SETTINGS, $workspace);
        $data = $request->validate([
            'paths' => ['present', 'array', 'max:'.SecretReferences::MAX_PATHS],
            'paths.*' => ['nullable', 'string', 'max:200'],
        ], [], ['paths' => __('allowed paths')]);

        $paths = [];
        // Saved before the mount was changed: kept as they are (they allow nothing), so the list can still be saved.
        $stale = SecretReferences::stalePaths($integration);
        foreach ($data['paths'] as $line) {
            if ($line === null || trim($line) === '') {
                continue;
            }
            if (in_array(SecretReferences::tidy($line), $stale, true)) {
                $paths[] = SecretReferences::tidy($line);

                continue;
            }
            $paths[] = SecretReferences::allowedPath($integration, $line) ?? throw ValidationException::withMessages([
                'paths' => __(':path isn’t a path in the mount :mount. Write it like :mount/apps, with no . or .. and no wildcards.', ['path' => trim($line), 'mount' => (string) ($integration->meta['mount'] ?? '')]),
            ]);
        }
        $paths = array_values(array_unique($paths));

        if ($paths === SecretReferences::allowedPaths($integration)) {
            AuditContext::nothingChanged();

            return back();
        }
        // Only the paths: what else is kept (the versions apps run with) may have changed since the account was loaded.
        Integration::changeSettings($integration->id, fn (Integration $kept): array => [...($kept->settings ?? []), 'paths' => $paths]);
        Activity::record($workspace, 'integration.openbao_paths', $integration->label, null, $request->user(), ['paths' => implode(', ', $paths)]);

        return back();
    }
}
