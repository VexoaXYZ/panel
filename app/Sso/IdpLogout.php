<?php

namespace App\Sso;

use App\Sso\Models\TrackedSsoSession;
use Illuminate\Support\Str;
use Throwable;

final class IdpLogout
{
    public function __construct(
        private readonly SamlLogout $saml,
        private readonly OidcClient $oidc,
    ) {}

    public function urlFor(TrackedSsoSession $tracked): ?string
    {
        $connection = $tracked->connection;
        if (! $connection->isConfigured()) {
            return null;
        }

        try {
            if ($connection->isSaml()) {
                return $this->saml->requestUrl($connection, $tracked, Str::random(32))['url'] ?? null;
            }

            return $this->oidc->endSessionUrl($connection, $tracked->id_token, Str::random(32));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
