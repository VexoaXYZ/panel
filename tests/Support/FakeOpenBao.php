<?php

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A small stand-in for OpenBao's HTTP API (/v1): health, AppRole login,
 * token lookup and revoke, and the mounts a token can see, so tests never
 * call a real OpenBao. It records every call with the token and namespace
 * it came with.
 */
final class FakeOpenBao
{
    public const string TOKEN = 's.fake-openbao-token-for-tests';

    public const string ROLE_ID = 'fake-role-id-0000-4000-8000';

    public const string SECRET_ID = 'fake-secret-id-for-tests-0000';

    public const string LOGIN_TOKEN = 's.fake-openbao-login-token';

    public bool $sealed = false;

    public bool $initialized = true;

    /** @var list<string> */
    public array $policies = ['default', 'serveros-read'];

    public ?string $expires = '2027-01-15T10:00:00Z';

    /** @var array<string, array{type: string, options: array<string, string>|null}> the mounts the token's policy reaches */
    public array $mounts = ['secret' => ['type' => 'kv', 'options' => ['version' => '2']]];

    /** @var list<array{method: string, host: string, path: string, token: string|null, namespace: string|null, body: array<string, mixed>}> */
    public array $calls = [];

    /** @param  list<string>  $hosts */
    public static function install(array $hosts = ['bao.example.com:8200', '10.0.0.7:8200']): self
    {
        $fake = new self;
        Http::preventStrayRequests();
        $routes = [];
        foreach ($hosts as $host) {
            $routes["{$host}/v1/*"] = fn (Request $request) => $fake->api($request);
        }
        Http::fake($routes);

        return $fake;
    }

    /** @return list<string> */
    public function called(): array
    {
        return array_map(fn (array $call) => $call['method'].' '.$call['path'], $this->calls);
    }

    public function api(Request $request): PromiseInterface
    {
        $url = parse_url($request->url());
        $path = substr((string) ($url['path'] ?? ''), strlen('/v1/'));
        $method = strtoupper($request->method());
        $body = $request->data();
        $token = $request->header('X-Vault-Token')[0] ?? null;
        $this->calls[] = [
            'method' => $method,
            'host' => (string) ($url['host'] ?? ''),
            'path' => $path,
            'token' => $token,
            'namespace' => $request->header('X-Vault-Namespace')[0] ?? null,
            'body' => is_array($body) ? $body : [],
        ];
        $known = in_array($token, [self::TOKEN, self::LOGIN_TOKEN], true);

        return match (true) {
            $method === 'GET' && $path === 'sys/health' => $this->health((string) ($url['query'] ?? '')),
            $method === 'POST' && $path === 'auth/approle/login' => ($body['role_id'] ?? null) === self::ROLE_ID && ($body['secret_id'] ?? null) === self::SECRET_ID
                ? Http::response(['auth' => ['client_token' => self::LOGIN_TOKEN, 'token_policies' => $this->policies, 'policies' => $this->policies, 'lease_duration' => 3600]])
                : Http::response(['errors' => ['invalid role or secret ID']], 400),
            ! $known => Http::response(['errors' => ['permission denied']], 403),
            $method === 'GET' && $path === 'auth/token/lookup-self' => Http::response(['data' => ['policies' => $this->policies, 'expire_time' => $this->expires]]),
            $method === 'POST' && $path === 'auth/token/revoke-self' => Http::response(null, 204),
            $method === 'GET' && str_starts_with($path, 'sys/internal/ui/mounts/') => $this->mount(substr($path, strlen('sys/internal/ui/mounts/'))),
            default => Http::response(['errors' => ['unsupported path']], 404),
        };
    }

    /** Like OpenBao, 503 when sealed and 501 when new, unless the query asks for another code. */
    private function health(string $query): PromiseInterface
    {
        parse_str($query, $asked);
        $status = match (true) {
            ! $this->initialized => (int) ($asked['uninitcode'] ?? 501),
            $this->sealed => (int) ($asked['sealedcode'] ?? 503),
            default => 200,
        };

        return Http::response([
            'initialized' => $this->initialized, 'sealed' => $this->sealed, 'standby' => false, 'version' => '2.4.1', 'cluster_name' => 'bao-prod',
        ], $status);
    }

    /** Like OpenBao, it answers for any path inside a mount, with the mount's own path. */
    private function mount(string $path): PromiseInterface
    {
        foreach ($this->mounts as $mount => $details) {
            if ($path === $mount || str_starts_with($path, $mount.'/')) {
                return Http::response(['data' => [...$details, 'path' => $mount.'/']]);
            }
        }

        return Http::response(['errors' => ['preflight capability check returned 403, please ensure client’s policies grant access to path "'.$path.'/"']], 403);
    }
}
