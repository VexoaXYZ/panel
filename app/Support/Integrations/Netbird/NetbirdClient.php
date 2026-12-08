<?php

namespace App\Support\Integrations\Netbird;

use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use App\Support\Integrations\ProviderClient;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * NetBird's API (api.netbird.io/api, Authorization: Token), on NetBird Cloud
 * or a self-hosted management server. Every request is pinned to the
 * management address it was given (PinnedAddress).
 */
final class NetbirdClient extends ProviderClient
{
    public const string URL = 'https://api.netbird.io';

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $url = self::URL,
    ) {}

    /** The management address as it's kept, from what was typed (an /api on the end is dropped). */
    public static function normalise(?string $url): ?string
    {
        return PinnedAddress::normalise($url, '#/api$#');
    }

    protected function baseUrl(): string
    {
        return $this->url.'/api';
    }

    protected function providerName(): string
    {
        return 'NetBird';
    }

    protected function headers(): array
    {
        return ['Authorization' => 'Token '.$this->token];
    }

    protected function providerMessage(Response $response): ?string
    {
        $message = $response->json('message');

        return is_string($message) ? $message : null;
    }

    protected function request(): PendingRequest
    {
        return parent::request()->withOptions(PinnedAddress::options($this->url));
    }

    /**
     * A redirect means the typed address isn't the one it runs at, and a body
     * that isn't a JSON list is a login page or a proxy, not an answer: read
     * as an empty list it would say the token works and prune what's kept.
     */
    protected function decode(Response $response): array
    {
        if ($response->redirect()) {
            throw new IntegrationFailed($this->t('NetBird sent a redirect. Use the address it runs at, not one that forwards.'), IntegrationFailed::INVALID, null, 'url');
        }

        // Decoded without arrays, so a JSON object stays an object: {} and
        // {"0": …} must not pass for a list the way they do once decoded as
        // arrays.
        if (! is_array(json_decode($response->body(), false, 512))) {
            throw new IntegrationFailed($this->t('NetBird didn’t answer with a peer list. Check the management address is its API.'), IntegrationFailed::INVALID, null, 'url');
        }

        /** @var array<mixed> $decoded */
        $decoded = json_decode($response->body(), true, 512);

        return $decoded;
    }

    /**
     * Every peer on the account, with all fields. An empty account answers
     * with an empty list; an entry without an id is refused whole, so the
     * peers kept from the last good answer stay.
     *
     * @return list<array<string, mixed>>
     *
     * @throws IntegrationFailed
     */
    public function peers(): array
    {
        $peers = $this->get('peers');
        foreach ($peers as $peer) {
            if (! is_array($peer) || NetbirdDevices::peerId($peer['id'] ?? null) === null) {
                throw new IntegrationFailed($this->t('NetBird answered with a peer that has no usable id. Nothing was changed.'), IntegrationFailed::INVALID);
            }
        }

        /** @var list<array<string, mixed>> $peers */
        $peers = array_values($peers);

        return $peers;
    }
}
