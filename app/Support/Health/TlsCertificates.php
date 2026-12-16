<?php

namespace App\Support\Health;

// Reads the certificate a host serves, with a plain TLS handshake. It
// doesn't verify the chain: an expired or self-signed certificate is what
// we want to see, not a reason to stop.
class TlsCertificates
{
    /** @return array{expiresAt: int, issuer: string|null}|null */
    public function fetch(string $host, int $port, ?string $connectHost = null): ?array
    {
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);
        $connectHost ??= $host;
        $socket = @stream_socket_client("ssl://{$connectHost}:{$port}", $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return null;
        }
        $cert = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);
        $parsed = $cert === null ? false : openssl_x509_parse($cert);
        if ($parsed === false || ! is_int($parsed['validTo_time_t'] ?? null)) {
            return null;
        }
        $issuer = $parsed['issuer']['O'] ?? $parsed['issuer']['CN'] ?? null;

        return ['expiresAt' => $parsed['validTo_time_t'], 'issuer' => is_string($issuer) ? $issuer : null];
    }
}
