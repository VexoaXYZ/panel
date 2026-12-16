<?php

namespace App\Sso;

use App\Models\Activity;
use App\Sso\Models\WorkspaceSsoConnection;
use Illuminate\Support\Str;

class SamlMetadataRefresher
{
    public function __construct(private readonly SamlClient $saml) {}

    /** @return 'unchanged'|'changed'|'failed' */
    public function refresh(WorkspaceSsoConnection $connection): string
    {
        $url = (string) $connection->idp_metadata_url;
        if (! $connection->isSaml() || $url === '') {
            return 'unchanged';
        }

        try {
            $parsed = $this->saml->parseMetadata($this->saml->fetchMetadata($url));
            if ($parsed['entityId'] !== $connection->idp_entity_id) {
                throw new SsoException('The metadata now describes a different identity provider ('.$parsed['entityId'].'). Check the metadata URL.');
            }
        } catch (SsoException $e) {
            $first = $connection->idp_metadata_error === null;
            $connection->forceFill(['idp_metadata_error' => Str::limit($e->getMessage().($e->detail !== null ? ' '.$e->detail : ''), 480)])->save();
            if ($first) {
                Activity::system($connection->workspace, 'sso.metadata_refresh_failed', $connection->name, meta: ['error' => $e->getMessage()]);
            }

            return 'failed';
        }

        $before = $connection->idp_certificates ?? [];
        $proved = SsoTrust::proved($connection);
        $after = $parsed['certificates'];
        $fromMetadata = blank($connection->idp_slo_url) || $connection->idp_slo_url === $connection->idp_metadata_slo_url;
        $useSlo = $fromMetadata && $parsed['sloUrl'] !== null;
        $connection->forceFill([
            'idp_certificates' => $after,
            'idp_sso_url' => $parsed['ssoUrl'],
            'idp_slo_url' => $useSlo ? $parsed['sloUrl'] : $connection->idp_slo_url,
            'idp_slo_response_url' => $useSlo ? $parsed['sloResponseUrl'] : $connection->idp_slo_response_url,
            'idp_metadata_slo_url' => $parsed['sloUrl'],
            'idp_metadata_refreshed_at' => now(),
            'idp_metadata_error' => null,
        ])->save();
        // A certificate nobody here has seen is new trust wherever it came from.
        SsoTrust::settle($connection, $proved, bySystem: true);

        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        if ($added === [] && $removed === []) {
            return 'unchanged';
        }
        $fingerprint = fn (string $cert) => WorkspaceSsoConnection::describeCertificate($cert)['fingerprint'];
        Activity::system($connection->workspace, 'sso.metadata_certificates_changed', $connection->name, meta: [
            'added' => array_map($fingerprint, $added),
            'removed' => array_map($fingerprint, $removed),
        ]);

        return 'changed';
    }
}
