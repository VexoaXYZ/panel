<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Integration;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\OpenBao\OpenBaoClient;
use App\Support\Integrations\OpenBao\OpenBaoProvider;
use App\Support\Integrations\PinnedAddress;
use App\Support\Integrations\WorkspaceIntegrations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Moves an OpenBao account saved at an http:// address to https in place,
 * keeping its allowed paths. The secret is typed again, never taken from
 * the saved one: the new address can be another host.
 */
class OpenBaoAddressController extends Controller
{
    #[Audited]
    public function update(Request $request, Workspace $workspace, Integration $integration): RedirectResponse
    {
        abort_unless($integration->workspace_id === $workspace->id && $integration->provider === 'openbao', 404);
        Gate::authorize(WorkspaceIntegrations::SETTINGS, $workspace);
        abort_unless(OpenBaoProvider::plainHttp($integration), 404);
        $fields = collect($integration->provider()->fields())->keyBy('key');
        $data = $request->validate(
            ['url' => $fields['url']->rules, 'secret' => $fields['secret']->rules],
            [],
            ['url' => mb_strtolower($fields['url']->label), 'secret' => mb_strtolower($fields['secret']->label)],
        );

        // Machines fetch secrets at the address itself (SecretReferences::forDeploy()): one with a path would only fail deploys. Said before anything is sent.
        $address = OpenBaoClient::normalise($data['url']) ?? '';
        if (preg_match('#^https://[A-Za-z0-9.\-\[\]:]+\z#', $address) !== 1) {
            throw ValidationException::withMessages(['url' => str_starts_with($address, 'http://') ? __(OpenBaoClient::HTTPS_ONLY) : __('Use OpenBao’s own https address, with no path after the host, like https://bao.example.com:8200.')]);
        }
        // The mount, namespace and sign-in are the saved ones: only the address and the secret change.
        $credentials = [...($integration->credentials ?? []), 'url' => $address, 'secret' => trim($data['secret'])];
        try {
            $account = $integration->provider()->verify($credentials);
        } catch (IntegrationFailed $e) {
            // Never the message itself: it can carry OpenBao's own words, and an error body could echo the secret just sent.
            throw ValidationException::withMessages(match (true) {
                $e->refusedCredentials() || $e->field === 'secret' => ['secret' => __('OpenBao at that address didn’t take this secret ID or token for the account. Check it’s copied in full, hasn’t expired and isn’t a root token.')],
                default => ['url' => __('That address didn’t answer as the same OpenBao, unsealed, with a certificate from a public authority and this account’s mount, namespace and AppRole path. Check it, then try again.')],
            });
        }
        $meta = $integration->meta ?? [];
        // References and allowed paths are read the way the mount's version reads them, so it can't change under them.
        if ((int) ($meta['kv'] ?? 2) !== $account->meta['kv']) {
            throw ValidationException::withMessages(['url' => __(':mount there is key-value version :version, and this account’s settings are written for the other version. Connect it as a new account instead.', ['mount' => (string) $meta['mount'], 'version' => $account->meta['kv']])]);
        }
        $credentials = [...$credentials, ...$account->credentials];
        $fingerprint = Integration::fingerprintOf('openbao', $credentials);
        $from = (string) ($meta['address'] ?? $integration->credential('url'));

        DB::transaction(function () use ($request, $workspace, $integration, $credentials, $fingerprint, $account, $from, $meta) {
            // Checked again with the row locked: another move may have saved while this one was asking OpenBao.
            $fresh = Integration::query()->lockForUpdate()->find($integration->id);
            if ($fresh === null || $fresh->fingerprint !== $integration->fingerprint || ! OpenBaoProvider::plainHttp($fresh)) {
                throw ValidationException::withMessages(['url' => __('That isn’t there any more. Reload the page and try again.')]);
            }
            if ($workspace->integrations()->where('provider', 'openbao')->where('fingerprint', $fingerprint)->whereKeyNot($fresh->id)->exists()) {
                throw ValidationException::withMessages(['url' => __('That OpenBao is connected already as another account. Disconnect one of them.')]);
            }
            // The secret versions apps last deployed with are dropped: nothing proves the new address has the same history. The next deploy records them again.
            $settings = Arr::except($fresh->settings ?? [], 'apps');
            // Named after its old host when it was given no other name: then it takes the new one.
            $renamed = $fresh->label === PinnedAddress::host($from) && ! $workspace->integrations()->where('provider', 'openbao')->where('label', $account->label)->exists();
            $fresh->forceFill([
                'label' => $renamed ? $account->label : $fresh->label,
                'credentials' => $credentials,
                'fingerprint' => $fingerprint,
                'meta' => [...$meta, ...$account->meta],
                'settings' => $settings === [] ? null : $settings,
                'status' => Integration::CONNECTED,
                'last_checked_at' => now(),
                'last_error' => null,
            ])->save();
            Activity::record($workspace, 'integration.openbao_address', $fresh->label, null, $request->user(), ['from' => $from, 'to' => $account->meta['address']]);
        });

        return back();
    }
}
