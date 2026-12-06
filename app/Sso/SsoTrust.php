<?php

namespace App\Sso;

use App\Models\Activity;
use App\Sso\Models\WorkspaceSsoConnection;

/**
 * Who a connection takes its word from: the issuer and client, or the entity ID and signing certificates. People
 * linked under one set aren't handed to another. When anything joins the set, however it got there, accounts with
 * a way in of their own are unlinked and prove themselves again at their next sign-in.
 */
final class SsoTrust
{
    /** @return list<string> */
    public static function anchors(WorkspaceSsoConnection $connection): array
    {
        if ($connection->isOidc()) {
            return array_values(array_filter([
                filled($connection->issuer) ? 'issuer:'.$connection->issuer : null,
                filled($connection->client_id) ? 'client:'.$connection->client_id : null,
            ]));
        }

        return [
            ...(filled($connection->idp_entity_id) ? ['entity:'.$connection->idp_entity_id] : []),
            ...array_map(fn (string $certificate) => 'certificate:'.hash('sha256', $certificate), $connection->idp_certificates ?? []),
        ];
    }

    /**
     * What people were last linked under. Read it before changing the connection.
     *
     * @return list<string>
     */
    public static function proved(WorkspaceSsoConnection $connection): array
    {
        return $connection->proved_trust ?? self::anchors($connection);
    }

    /**
     * Call after the change is saved, with what was proved before it. A connection that can't sign anyone in yet
     * keeps the last set, so emptying a field first and filling it in later is no way round.
     *
     * @param  list<string>  $proved
     * @return int how many accounts were unlinked
     */
    public static function settle(WorkspaceSsoConnection $connection, array $proved, bool $bySystem = false): int
    {
        $unlinked = 0;
        if ($connection->isConfigured()) {
            $now = self::anchors($connection);
            if (array_diff($now, $proved) !== []) {
                foreach ($connection->identities()->with('user')->get() as $identity) {
                    if (SsoSignIn::needsProof($identity->user, $connection)) {
                        $identity->delete();
                        $unlinked++;
                    }
                }
            }
            $proved = $now;
        }

        if ($connection->proved_trust !== $proved) {
            $connection->forceFill(['proved_trust' => $proved])->saveQuietly();
        }
        if ($unlinked > 0) {
            $bySystem
                ? Activity::system($connection->workspace, 'sso.identities_reset', $connection->name, meta: ['count' => $unlinked])
                : Activity::record($connection->workspace, 'sso.identities_reset', $connection->name, meta: ['count' => $unlinked]);
        }

        return $unlinked;
    }
}
