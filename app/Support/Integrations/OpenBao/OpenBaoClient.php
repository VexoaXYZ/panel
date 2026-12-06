<?php

namespace App\Support\Integrations\OpenBao;

use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use App\Support\Integrations\ProviderClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * OpenBao's HTTP API (openbao.org/docs/api), signed in with a token in
 * X-Vault-Token, in a namespace when one is given. The address is pinned for
 * every request (PinnedAddress).
 */
final class OpenBaoClient extends ProviderClient
{
    /** Why the last connection failed, when it failed before any response (a certificate it doesn't trust). */
    private ?string $transportError = null;

    /** OpenBao's own words for the last failed response, null when its body had none. */
    private ?string $said = null;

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
     * token, and answers 200 when it's a standby (a performance standby too),
     * sealed or new.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return (new self($this->address))->get('sys/health', ['standbyok' => 'true', 'perfstandbyok' => 'true', 'sealedcode' => 200, 'uninitcode' => 200]);
    }

    /**
     * Swaps an AppRole's role ID and secret ID for a short-lived token, at
     * the AppRole mounted at auth/{$path}.
     *
     * OpenBao answers a login it has no route for (no AppRole at that path,
     * or another kind of sign-in there) with 403 "permission denied", and a
     * role ID or secret ID it doesn't accept with 400 "invalid role or secret
     * ID", so a 403 here is about the path, never the IDs. Another 400 is
     * shown in OpenBao's words when it gave some; one with no words is about
     * the IDs, the only thing the login sends.
     *
     * @return array{token: string, policies: list<string>}
     *
     * @throws IntegrationFailed
     */
    public function login(string $roleId, #[\SensitiveParameter] string $secretId, string $path = 'approle'): array
    {
        $bare = new self($this->address, '', $this->namespace);
        try {
            $auth = $bare->post('auth/'.$path.'/login', ['role_id' => $roleId, 'secret_id' => $secretId])['auth'] ?? null;
        } catch (IntegrationFailed $e) {
            $said = strtolower((string) $bare->said);
            throw match (true) {
                $e->field !== null => $e,
                in_array($e->status, [403, 404], true) || str_contains($said, 'missing client token') => new IntegrationFailed($this->t('OpenBao has no AppRole sign-in at auth/:path. Turn AppRole on there, or check the AppRole path and the namespace.', ['path' => $path]), IntegrationFailed::NOT_FOUND, $e->status, 'auth_mount'),
                $e->status === 400 && $said !== '' && preg_match('/invalid (?:role|secret)/', $said) !== 1 => new IntegrationFailed($this->t('OpenBao turned the sign-in down: :reason', ['reason' => $e->getMessage()]), IntegrationFailed::CREDENTIALS, 400),
                $e->status === 400 => new IntegrationFailed($this->t('OpenBao turned the role ID and secret ID down. Check both are copied in full and the secret ID hasn’t expired or run out of uses.'), IntegrationFailed::CREDENTIALS, 400),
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

    /**
     * A namespace OpenBao doesn't have, which it answers on any route with 404
     * "namespace not found" before it looks at the token or the path.
     */
    protected function failure(Response $response): ?IntegrationFailed
    {
        $this->said = $this->providerMessage($response);
        if ($response->status() === 404 && $this->namespace !== null && str_contains(strtolower((string) $this->providerMessage($response)), 'namespace not found')) {
            return new IntegrationFailed($this->t('OpenBao has no namespace :namespace. Check its path, or leave it empty for the root namespace.', ['namespace' => $this->namespace]), IntegrationFailed::NOT_FOUND, 404, 'namespace');
        }

        return null;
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

    // A certificate problem is kept to be said in words, and not tried again: it won't fix itself in a second.
    protected function retryable(Throwable $e, ?string $method): bool
    {
        if ($e instanceof ConnectionException) {
            $this->transportError = $e->getMessage();
            if (self::untrusted($e->getMessage())) {
                return false;
            }
        }

        return parent::retryable($e, $method);
    }

    protected function send(string $method, string $path, array $options): array
    {
        try {
            return parent::send($method, $path, $options);
        } catch (IntegrationFailed $e) {
            throw $e->reason === IntegrationFailed::UNAVAILABLE && $e->status === null && $this->transportError !== null && self::untrusted($this->transportError)
                ? new IntegrationFailed($this->t('ServerOS doesn’t trust the certificate at :host. Use an address whose certificate is from a public authority, like Let’s Encrypt, and names that host.', ['host' => PinnedAddress::host($this->address)]), IntegrationFailed::INVALID, null, 'url')
                : $e;
        } finally {
            $this->transportError = null;
        }
    }

    /** Whether a connection failed in the TLS handshake because of the certificate (the same signs ProxmoxClient reads). */
    private static function untrusted(string $error): bool
    {
        return preg_match('/SSL certificate problem|self[- ]signed certificate|unable to get local issuer|certificate verify failed|no alternative certificate subject name|SSL: certificate subject name|cURL error (?:51|60)\b/i', $error) === 1;
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], fn (mixed $value) => is_string($value) && $value !== ''));
    }
}
