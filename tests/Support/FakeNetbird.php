<?php

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A small stand-in for NetBird's API (/api, Authorization: Token), so tests
 * never call a real management server. It keeps peers, records every call
 * and can fail the next call to a path.
 */
final class FakeNetbird
{
    public const string TOKEN = 'fake-netbird-token-for-tests';

    /** @var array<string, array<string, mixed>> by id */
    public array $peers = [];

    /** @var list<array{method: string, host: string, path: string, body: array<string, mixed>, query: array<string, string>, auth: string}> */
    public array $calls = [];

    /** @var array<string, list<array{status: int, body: array<string, mixed>|string, headers: array<string, string>}>> */
    private array $failures = [];

    private int $next = 1;

    /** @param  list<string>  $hosts */
    public static function install(array $hosts = ['api.netbird.io', 'netbird.example.com', '10.0.0.5'], bool $strict = true): self
    {
        $fake = new self;
        if ($strict) {
            Http::preventStrayRequests();
        }
        $routes = [];
        foreach ($hosts as $host) {
            $routes["{$host}/api/*"] = fn (Request $request) => $fake->handle($request);
        }
        Http::fake($routes);

        return $fake;
    }

    /**
     * A peer already on the account.
     *
     * @param  array<string, mixed>  $extra
     */
    public function device(string $hostname, string $ip, array $extra = []): string
    {
        $id = 'p'.str_pad((string) $this->next++, 6, '0', STR_PAD_LEFT);
        $this->peers[$id] = [
            'id' => $id,
            'name' => $hostname,
            'hostname' => $hostname,
            'ip' => $ip,
            'ipv6' => 'fd00:4e42:ab12::'.$this->next,
            'dns_label' => $hostname.'.netbird.cloud',
            'os' => 'Linux',
            'version' => '0.50.0',
            'groups' => [],
            'connection_ip' => '203.0.113.9',
            'connected' => true,
            'last_seen' => now()->toIso8601ZuluString(),
            'created_at' => now()->subDays(3)->toIso8601ZuluString(),
            ...$extra,
        ];

        return $id;
    }

    /** @param  array<string, mixed>|string  $body  a string answers with that raw body (an HTML login page, say) */
    public function failNext(string $method, string $path, int $status, array|string $body = [], array $headers = []): self
    {
        $this->failures[strtoupper($method).' '.$path][] = ['status' => $status, 'body' => $body, 'headers' => $headers];

        return $this;
    }

    /** @return list<string> */
    public function called(?string $method = null): array
    {
        return array_values(array_map(
            fn (array $call) => $call['method'].' '.$call['path'],
            array_filter($this->calls, fn (array $call) => $method === null || $call['method'] === $method),
        ));
    }

    public function handle(Request $request): PromiseInterface
    {
        $url = parse_url($request->url());
        $path = trim(substr((string) ($url['path'] ?? ''), strlen('/api')), '/');
        $query = [];
        foreach (array_filter(explode('&', (string) ($url['query'] ?? ''))) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $query[urldecode($key)] = urldecode($value);
        }
        $method = strtoupper($request->method());
        $body = $request->data();
        $auth = (string) ($request->header('Authorization')[0] ?? '');
        $this->calls[] = ['method' => $method, 'host' => (string) ($url['host'] ?? ''), 'path' => $path, 'body' => is_array($body) ? $body : [], 'query' => $query, 'auth' => $auth];

        $key = $method.' '.$path;
        if (($this->failures[$key] ?? []) !== [] && ($failure = array_shift($this->failures[$key])) !== null) {
            return Http::response($failure['body'] === [] ? ['message' => 'internal error'] : $failure['body'], $failure['status'], $failure['headers']);
        }

        if ($auth !== 'Token '.self::TOKEN) {
            return Http::response(['message' => 'invalid token'], 401);
        }

        return $this->route($method, explode('/', $path), is_array($body) ? $body : []);
    }

    /**
     * @param  list<string>  $parts
     * @param  array<string, mixed>  $body
     */
    private function route(string $method, array $parts, array $body): PromiseInterface
    {
        return match (true) {
            $method === 'GET' && $parts[0] === 'peers' && count($parts) === 1 => Http::response(array_values($this->peers)),
            default => Http::response(['message' => 'not found'], 404),
        };
    }
}
