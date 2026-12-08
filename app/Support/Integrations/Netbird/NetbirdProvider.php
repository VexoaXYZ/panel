<?php

namespace App\Support\Integrations\Netbird;

use App\Models\Integration;
use App\Support\Edition;
use App\Support\Integrations\Capability;
use App\Support\Integrations\ConnectedAccount;
use App\Support\Integrations\ConnectField;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use App\Support\Integrations\Provider;

/**
 * NetBird, on NetBird Cloud or a self-hosted management server.
 */
final class NetbirdProvider extends Provider
{
    public function key(): string
    {
        return 'netbird';
    }

    public function name(): string
    {
        return 'NetBird';
    }

    public function fields(): array
    {
        return [
            new ConnectField(
                key: 'token',
                label: self::t('Personal access token'),
                help: self::t('In NetBird, open User settings › Personal access tokens and make one. ServerOS uses it to read peers.'),
                link: 'https://app.netbird.io/',
                linkLabel: self::t('Open NetBird'),
                placeholder: self::t('Paste the token'),
                rules: ['required', 'string', 'min:20', 'max:2000', 'regex:/^\S+$/'],
            ),
            new ConnectField(
                key: 'url',
                label: self::t('Management URL'),
                secret: false,
                help: Edition::selfHosted()
                    ? self::t('NetBird Cloud uses https://api.netbird.io. A self-hosted server uses the address you open it at. A private address needs MONITORS_ALLOW_PRIVATE=true on this ServerOS.')
                    : self::t('NetBird Cloud uses https://api.netbird.io. A self-hosted server uses the address you open it at.'),
                placeholder: NetbirdClient::URL,
                rules: ['nullable', 'string', 'max:200'],
                value: NetbirdClient::URL,
            ),
        ];
    }

    public function capabilities(): array
    {
        return [Capability::Netbird];
    }

    public function verify(array $credentials): ConnectedAccount
    {
        $typed = trim((string) ($credentials['url'] ?? ''));
        $url = $typed === '' ? NetbirdClient::URL : NetbirdClient::normalise($typed);
        if ($url === null) {
            throw new IntegrationFailed(self::t('That isn’t a management URL. Use the https:// address you open NetBird at.'), field: 'url');
        }
        $peers = (new NetbirdClient((string) ($credentials['token'] ?? ''), $url))->peers();
        $cloud = $url === NetbirdClient::URL;

        return new ConnectedAccount(
            $cloud ? 'NetBird' : PinnedAddress::host($url),
            ['url' => $url, 'peers' => count($peers)],
            ['url' => $url],
        );
    }

    public function summary(Integration $integration): string
    {
        $peers = (int) ($integration->meta['peers'] ?? 0);

        return $peers === 1 ? self::t('1 peer') : self::t(':count peers', ['count' => $peers]);
    }

    public function facts(Integration $integration): array
    {
        $url = (string) ($integration->meta['url'] ?? NetbirdClient::URL);

        return [
            ['label' => self::t('Management URL'), 'value' => $url === NetbirdClient::URL ? self::t('NetBird Cloud') : PinnedAddress::host($url)],
            ['label' => self::t('Peers'), 'value' => (string) (int) ($integration->meta['peers'] ?? 0)],
        ];
    }

    public function dependents(Integration $integration): array
    {
        return [self::t('NetBird keeps the peers on the network. ServerOS just stops showing them.')];
    }

    public function client(Integration $integration): NetbirdClient
    {
        return new NetbirdClient($integration->credential('token'), $integration->credential('url') ?: NetbirdClient::URL);
    }
}
