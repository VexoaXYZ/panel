<?php

namespace App\Support\Health;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// The self-hosted panel's own HTTPS certificate, and its Cloudflare Tunnel
// when it runs behind one. Settings › General shows both to install admins.
final class PanelHealth
{
    public const CERTIFICATE = 'panel-health:certificate';

    public const TUNNEL = 'panel-health:tunnel';

    public const WARN_DAYS = 14;

    /**
     * @return array{status: 'ok'|'expiring'|'expired'|'local'|'cloudflare'|'plain'|'unreachable', host: string, expiresAt: string|null, daysLeft: int|null, issuer: string|null, checkedAt: string}
     */
    public static function certificate(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CERTIFICATE);
        }

        /** @var array{status: 'ok'|'expiring'|'expired'|'local'|'cloudflare'|'plain'|'unreachable', host: string, expiresAt: string|null, daysLeft: int|null, issuer: string|null, checkedAt: string} */
        return Cache::remember(self::CERTIFICATE, now()->addHour(), self::checkCertificate(...));
    }

    /** @return array{status: 'connected'|'down'|'unknown', connections: int|null, checkedAt: string}|null */
    public static function tunnel(bool $fresh = false): ?array
    {
        if (! self::behindTunnel()) {
            return null;
        }
        if ($fresh) {
            Cache::forget(self::TUNNEL);
        }

        /** @var array{status: 'connected'|'down'|'unknown', connections: int|null, checkedAt: string} */
        return Cache::remember(self::TUNNEL, now()->addMinute(), self::checkTunnel(...));
    }

    /** @return array<string, mixed> */
    public static function props(): array
    {
        return ['certificate' => self::certificate(), 'tunnel' => self::tunnel()];
    }

    public static function behindTunnel(): bool
    {
        return config('serveros.tunnel') === 'cloudflare';
    }

    /** @return array{status: 'ok'|'expiring'|'expired'|'local'|'cloudflare'|'plain'|'unreachable', host: string, expiresAt: string|null, daysLeft: int|null, issuer: string|null, checkedAt: string} */
    private static function checkCertificate(): array
    {
        $url = (string) config('app.url');
        $host = (string) parse_url($url, PHP_URL_HOST);
        $result = ['host' => $host, 'expiresAt' => null, 'daysLeft' => null, 'issuer' => null, 'checkedAt' => now()->toIso8601String()];

        // Behind a tunnel Cloudflare serves HTTPS and renews it; the panel
        // only has its own local certificate for the tunnel's side.
        if (self::behindTunnel()) {
            return ['status' => 'cloudflare', ...$result];
        }
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || $host === '') {
            return ['status' => 'plain', ...$result];
        }

        $cert = app(TlsCertificates::class)->fetch($host, (int) (parse_url($url, PHP_URL_PORT) ?? 443));
        if ($cert === null) {
            return ['status' => 'unreachable', ...$result];
        }

        $seconds = $cert['expiresAt'] - now()->getTimestamp();
        $status = match (true) {
            // Caddy's own authority (local installs) issues certificates for
            // hours at a time and renews them itself.
            str_contains((string) $cert['issuer'], 'Caddy Local Authority') => 'local',
            $seconds <= 0 => 'expired',
            $seconds < self::WARN_DAYS * 86400 => 'expiring',
            default => 'ok',
        };

        return [
            ...$result,
            'status' => $status,
            'expiresAt' => now()->setTimestamp($cert['expiresAt'])->toIso8601String(),
            'daysLeft' => max(0, intdiv($seconds, 86400)),
            'issuer' => $cert['issuer'],
        ];
    }

    /** @return array{status: 'connected'|'down'|'unknown', connections: int|null, checkedAt: string} */
    private static function checkTunnel(): array
    {
        $checkedAt = now()->toIso8601String();
        try {
            // cloudflared's metrics server: 200 once it has a connection to
            // Cloudflare, 503 while it has none.
            $response = Http::timeout(3)->connectTimeout(2)->acceptJson()->get((string) config('serveros.tunnel_ready_url'));
        } catch (ConnectionException) {
            return ['status' => 'unknown', 'connections' => null, 'checkedAt' => $checkedAt];
        }
        $connections = $response->json('readyConnections');
        if (! is_int($connections) || ! in_array($response->status(), [200, 503], true)) {
            return ['status' => 'unknown', 'connections' => null, 'checkedAt' => $checkedAt];
        }

        return ['status' => $response->ok() && $connections > 0 ? 'connected' : 'down', 'connections' => $connections, 'checkedAt' => $checkedAt];
    }
}
