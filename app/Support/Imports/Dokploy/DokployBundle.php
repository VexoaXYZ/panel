<?php

namespace App\Support\Imports\Dokploy;

use App\Support\Imports\ImportFailed;
use App\Support\Imports\Scrypt;

/**
 * A project Dokploy exported (Project, Export): a JSON envelope around the
 * project's rows, gzipped and sealed with AES-256-GCM under a key scrypt
 * derives from the passphrase. Backups, schedules, servers, registries and
 * git providers stay behind in Dokploy, and the bundle's own warnings say so.
 */
final class DokployBundle
{
    public const FORMAT = 'dokploy-project-export';

    /** The most its JSON may open up to: an export holds settings, so this is already a very large one. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** The biggest file ServerOS takes. Exports are a few kilobytes: they hold settings, not data. */
    public const MAX_UPLOAD_KB = 5 * 1024;

    /**
     * Whether a file looks like an export at all, before anyone types its
     * passphrase.
     */
    public static function looksLikeOne(string $contents): bool
    {
        $envelope = json_decode($contents, true);

        return is_array($envelope) && ($envelope['format'] ?? null) === self::FORMAT;
    }

    /**
     * The export's project, opened with its passphrase.
     *
     * @return array{project: array<string, mixed>, tags: list<array<string, mixed>>, environments: list<array<string, mixed>>, services: list<array<string, mixed>>, warnings: list<string>, exportedAt: string|null}
     *
     * @throws ImportFailed
     */
    public static function open(string $contents, string $passphrase): array
    {
        $envelope = json_decode($contents, true);
        if (! is_array($envelope) || ($envelope['format'] ?? null) !== self::FORMAT) {
            throw new ImportFailed(self::t('That isn’t a Dokploy export. In Dokploy, open the project and choose Export to get a .dokploy file.'));
        }
        $version = $envelope['formatVersion'] ?? null;
        if (! is_int($version) || $version < 1) {
            throw new ImportFailed(self::t('That Dokploy export is damaged. Export the project again.'));
        }
        if ($version > 1) {
            throw new ImportFailed(self::t('That export comes from a newer Dokploy than ServerOS can read yet.'));
        }
        $salt = self::base64($envelope['kdf']['salt'] ?? null);
        $iv = self::base64($envelope['iv'] ?? null);
        $tag = self::base64($envelope['tag'] ?? null);
        $data = self::base64($envelope['data'] ?? null);
        if ($salt === null || $iv === null || $tag === null || $data === null || strlen($tag) !== 16) {
            throw new ImportFailed(self::t('That Dokploy export is damaged. Export the project again.'));
        }

        $key = Scrypt::derive($passphrase, $salt, 32768, 8, 1, 32);
        $compressed = openssl_decrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::FORMAT.':1');
        if ($compressed === false) {
            throw new ImportFailed(self::t('The passphrase is wrong, or the file was changed after it was exported.'), 'passphrase');
        }
        $json = self::inflate($compressed);
        $payload = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($payload) || ! is_array($payload['project'] ?? null) || ! is_array($payload['environments'] ?? null) || ! is_array($payload['services'] ?? null)) {
            throw new ImportFailed(self::t('That Dokploy export is damaged. Export the project again.'));
        }

        return [
            'project' => $payload['project'],
            'tags' => array_values(array_filter((array) ($payload['tags'] ?? []), 'is_array')),
            'environments' => array_values(array_filter($payload['environments'], 'is_array')),
            'services' => array_values(array_filter($payload['services'], 'is_array')),
            'warnings' => array_values(array_filter((array) ($payload['warnings'] ?? []), 'is_string')),
            'exportedAt' => is_string($envelope['exportedAt'] ?? null) ? $envelope['exportedAt'] : null,
        ];
    }

    /**
     * The export's JSON, opened a piece at a time so one that opens up to
     * more than ServerOS reads is turned down before it's all in memory.
     * Null when it isn't gzip.
     *
     * @throws ImportFailed
     */
    private static function inflate(string $compressed): ?string
    {
        $stream = @inflate_init(ZLIB_ENCODING_GZIP);
        if ($stream === false) {
            return null;
        }
        $json = '';
        foreach (str_split($compressed, 64 * 1024) as $piece) {
            $more = @inflate_add($stream, $piece, ZLIB_NO_FLUSH);
            if ($more === false) {
                return null;
            }
            $json .= $more;
            if (strlen($json) > self::MAX_BYTES) {
                throw new ImportFailed(self::t('That export opens up to more than ServerOS reads. Export one project at a time.'));
            }
        }
        $rest = @inflate_add($stream, '', ZLIB_FINISH);
        if ($rest === false) {
            return null;
        }
        $json .= $rest;
        if (strlen($json) > self::MAX_BYTES) {
            throw new ImportFailed(self::t('That export opens up to more than ServerOS reads. Export one project at a time.'));
        }

        return $json;
    }

    private static function base64(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        $decoded = base64_decode($value, true);

        return $decoded === false ? null : $decoded;
    }

    private static function t(string $text): string
    {
        return is_string($line = __($text)) ? $line : $text;
    }
}
