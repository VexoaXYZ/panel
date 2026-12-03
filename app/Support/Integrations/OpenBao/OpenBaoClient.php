<?php

namespace App\Support\Integrations\OpenBao;

use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use App\Support\Integrations\ProviderClient;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * OpenBao's HTTP API (openbao.org/docs/api), signed in with a token in
 * X-Vault-Token, in a namespace when one is given. The address is pinned for
 * every request (PinnedAddress).
 */
final class OpenBaoClient extends ProviderClient
{
    public function __construct(
        private readonly string $address,
        #[\SensitiveParameter] private readonly string $token = '',
        private readonly ?string $namespace = null,
    ) {}

    /** The address as it's kept, from what was typed (a /v1 on the end is dropped). */
    public static function normalise(?string $url): ?string
    {
        return PinnedAddress::normalise($url, '#/v1$#');
    }

    /**
     * Whether the server is set up and unsealed, and its version. It needs no
     * token, and answers 200 when it's a standby, sealed or new.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return (new self($this->address))->get('sys/health', ['standbyok' => 'true', 'sealedcode' => 200, 'uninitcode' => 200]);
    }

    /**
     * Swaps an AppRole's role ID and secret ID for a short-lived token.
     *
     * @return array{token: string, policies: list<string>}
     *
     * @throws IntegrationFailed
     */
    public function login(string $roleId, #[\SensitiveParameter] string $secretId): array
    {
        try {
            $auth = (new self($this->address, '', $this->namespace))->post('auth/approle/login', ['role_id' => $roleId, 'secret_id' => $secretId])['auth'] ?? null;
        } catch (IntegrationFailed $e) {
            throw match (true) {
                $e->status === 404 || str_contains(strtolower($e->getMessage()), 'missing client token') => new IntegrationFailed($this->t('OpenBao has no AppRole sign-in at auth/approle. Turn it on there, or check the namespace.'), IntegrationFailed::NOT_FOUND, $e->status, 'role_id'),
                in_array($e->status, [400, 403], true) => new IntegrationFailed($this->t('OpenBao turned the role ID and secret ID down. Check both are copied in full and the secret ID hasn’t expired.'), IntegrationFailed::CREDENTIALS, $e->status),
                default => $e,
            };
        }
        $auth = is_array($auth) ? $auth : [];
        $token = $auth['client_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new IntegrationFailed($this->t('OpenBao didn’t give a token for that AppRole.'), IntegrationFailed::UNAVAILABLE);
        }

        return ['token' => $token, 'policies' => array_values(array_unique([...self::strings($auth['token_policies'] ?? []), ...self::strings($auth['policies'] ?? [])]))];
    }

    /**
     * What the token is: its policies and when it runs out.
     *
     * @return array{policies: list<string>, expires: string|null}
     *
     * @throws IntegrationFailed
     */
    public function lookup(): array
    {
        try {
            $data = $this->get('auth/token/lookup-self')['data'] ?? [];
        } catch (IntegrationFailed $e) {
            throw $e->status === 403
                ? new IntegrationFailed($this->t('OpenBao turned the token down. Check it’s copied in full, hasn’t expired and has the default policy.'), IntegrationFailed::CREDENTIALS, 403)
                : $e;
        }
        $data = is_array($data) ? $data : [];

        return [
            'policies' => self::strings($data['policies'] ?? []),
            'expires' => is_string($expires = $data['expire_time'] ?? null) && strtotime($expires) !== false ? $expires : null,
        ];
    }

    /**
     * The mount a path is in, as this token sees it: its own path, its type
     * and, for a key-value mount, its version.
     *
     * @return array{path: string, type: string, version: int}
     *
     * @throws IntegrationFailed
     */
    public function mount(string $mount): array
    {
        $data = $this->get('sys/internal/ui/mounts/'.$mount)['data'] ?? [];
        $data = is_array($data) ? $data : [];
        $options = is_array($data['options'] ?? null) ? $data['options'] : [];

        return [
            'path' => trim(is_string($data['path'] ?? null) ? $data['path'] : '', '/'),
            'type' => is_string($data['type'] ?? null) ? $data['type'] : '',
            'version' => (int) ($options['version'] ?? 1) === 2 ? 2 : 1,
        ];
    }

    /** Gives back a token login() made, so checks don't leave tokens behind. */
    public function revokeSelf(): void
    {
        try {
            $this->post('auth/token/revoke-self');
        } catch (IntegrationFailed) {
        }
    }

    public function withToken(#[\SensitiveParameter] string $token): self
    {
        return new self($this->address, $token, $this->namespace);
    }

    protected function baseUrl(): string
    {
        return $this->address.'/v1';
    }

    protected function providerName(): string
    {
        return 'OpenBao';
    }

    protected function headers(): array
    {
        return array_filter([
            'User-Agent' => 'ServerOS',
            'X-Vault-Token' => $this->token,
            'X-Vault-Namespace' => (string) $this->namespace,
        ], fn (string $value) => $value !== '');
    }

    protected function providerMessage(Response $response): ?string
    {
        $message = $response->json('errors.0');

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    protected function request(): PendingRequest
    {
        return parent::request()->withOptions(PinnedAddress::options($this->address));
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], fn (mixed $value) => is_string($value) && $value !== ''));
    }
}
