<?php

namespace App\Support\Projects;

use App\Models\DaemonJob;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use Closure;
use RuntimeException;

final class Connections
{
    /** @var array<string, array{kind: string, bridge: bool}> */
    public const array TEMPLATES = [
        'postgres' => ['kind' => 'database', 'bridge' => true],
        'mysql' => ['kind' => 'database', 'bridge' => true],
        'mariadb' => ['kind' => 'database', 'bridge' => true],
        'mongodb' => ['kind' => 'database', 'bridge' => true],
        'redis' => ['kind' => 'cache', 'bridge' => true],
        'valkey' => ['kind' => 'cache', 'bridge' => true],
        'minio' => ['kind' => 'storage', 'bridge' => false],
        'soketi' => ['kind' => 'websockets', 'bridge' => true],
    ];

    public const array DEFAULTS = [
        'database' => 'postgres',
        'cache' => 'valkey',
        'storage' => 'minio',
        'websockets' => 'soketi',
    ];

    public function __construct(private readonly ServiceTemplateCatalog $catalog) {}

    public function templateOf(DaemonJob $deploy): ?string
    {
        $commit = (string) ($deploy->command['job']['commit'] ?? '');
        foreach (array_keys(self::TEMPLATES) as $slug) {
            $template = $this->catalog->find($slug);
            if ($template !== null && hash_equals(sha1($slug."\n".json_encode($template->files)), $commit)) {
                return $slug;
            }
        }

        return null;
    }

    /**
     * The settings that are a whole connection URL (DATABASE_URL, MONGODB_URI,
     * REDIS_URL) of any template: the link never sets one as a reference to a
     * secret, so one the app holds as a reference is its own.
     *
     * @return list<string>
     */
    public function urlSettings(): array
    {
        $names = [];
        foreach (array_keys(self::TEMPLATES) as $template) {
            $settings = $this->settings($template, fn (string $key, string $default = '') => $default, fn () => "\0url", '', '');
            array_push($names, ...array_keys(array_filter($settings, fn (?string $value) => $value === "\0url")));
        }

        return array_values(array_unique($names));
    }

    /**
     * The settings an app needs to connect to it. One of its settings that
     * points at a secret in OpenBao (with $openBao, the workspace has one
     * connected) is passed on as that reference, which the app's machine
     * fetches when it deploys. A URL built from one is left out: the panel
     * never has the value to put in it. When nothing left holds the
     * reference, as for MongoDB, whose only setting is its URI, it's
     * refused instead of giving the app nothing to connect with, unless
     * the app ($app, its settings now) already holds each URL left out as
     * a reference of its own.
     *
     * @param  array<string, mixed>  $spec
     * @param  array<array-key, mixed>  $app
     * @return array<string, string>
     *
     * @throws RuntimeException in words for the person connecting
     */
    public function env(string $template, array $spec, string $host, bool $openBao = false, array $app = []): array
    {
        $env = array_map('strval', (array) ($spec['env'] ?? []));
        $port = (string) ($spec['port'] ?? $env['PORT'] ?? '');
        $get = fn (string $key, string $default = '') => $env[$key] ?? $default;
        $references = [];
        $url = function (string $scheme, string $user, string $password, string $path = '') use ($openBao, $host, $port, &$references): ?string {
            $held = $openBao ? array_filter([$user, $password, ltrim($path, '/')], SecretReferences::isReference(...)) : [];
            if ($held !== []) {
                array_push($references, ...array_values($held));

                return null;
            }

            return $scheme.'://'.rawurlencode($user).':'.rawurlencode($password)."@{$host}:{$port}{$path}";
        };

        $settings = $this->settings($template, $get, $url, $host, $port);
        $given = array_filter($settings, fn (?string $value) => $value !== null);
        $leftOut = array_keys(array_diff_key($settings, $given));
        $uncovered = array_filter($leftOut, fn (string $name) => ! SecretReferences::isReference($app[$name] ?? null));
        if ($uncovered !== [] && array_filter($given, SecretReferences::isReference(...)) === []) {
            // In English, like the link's other errors: it's stored on the link.
            $names = implode(', ', array_keys(array_filter($env, fn (string $value) => in_array($value, $references, true))));
            $urls = implode(', ', $uncovered);
            throw new RuntimeException("The database’s login ({$names}) is kept in OpenBao, which ServerOS never reads, so it can’t build {$urls} for the app. Store the whole {$urls} in OpenBao and give the app a reference to it, or give the database a plain login.");
        }

        return $given;
    }

    /**
     * @param  Closure(string, string=): string  $get
     * @param  Closure(string, string, string, string=): ?string  $url
     * @return array<string, string|null>
     */
    private function settings(string $template, Closure $get, Closure $url, string $host, string $port): array
    {
        return match ($template) {
            'postgres' => [
                'DATABASE_URL' => $url('postgres', $get('POSTGRES_USER', 'postgres'), $get('POSTGRES_PASSWORD'), '/'.$get('POSTGRES_DB', 'postgres')),
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => $host,
                'DB_PORT' => $port,
                'DB_DATABASE' => $get('POSTGRES_DB', 'postgres'),
                'DB_USERNAME' => $get('POSTGRES_USER', 'postgres'),
                'DB_PASSWORD' => $get('POSTGRES_PASSWORD'),
            ],
            'mysql', 'mariadb' => (function () use ($template, $get, $url, $host, $port) {
                $prefix = $template === 'mysql' ? 'MYSQL' : 'MARIADB';

                return [
                    'DATABASE_URL' => $url('mysql', $get("{$prefix}_USER"), $get("{$prefix}_PASSWORD"), '/'.$get("{$prefix}_DATABASE")),
                    'DB_CONNECTION' => $template,
                    'DB_HOST' => $host,
                    'DB_PORT' => $port,
                    'DB_DATABASE' => $get("{$prefix}_DATABASE"),
                    'DB_USERNAME' => $get("{$prefix}_USER"),
                    'DB_PASSWORD' => $get("{$prefix}_PASSWORD"),
                ];
            })(),
            'mongodb' => [
                'MONGODB_URI' => $url('mongodb', $get('MONGO_USER'), $get('MONGO_PASSWORD')),
            ],
            'redis', 'valkey' => (function () use ($template, $get, $url, $host, $port) {
                $password = $get($template === 'redis' ? 'REDIS_PASSWORD' : 'VALKEY_PASSWORD');

                return [
                    'REDIS_URL' => $url('redis', '', $password),
                    'REDIS_HOST' => $host,
                    'REDIS_PORT' => $port,
                    'REDIS_PASSWORD' => $password,
                ];
            })(),
            'minio' => [
                'AWS_ENDPOINT' => "http://{$host}:{$port}",
                'AWS_ACCESS_KEY_ID' => $get('MINIO_ROOT_USER'),
                'AWS_SECRET_ACCESS_KEY' => $get('MINIO_ROOT_PASSWORD'),
                'AWS_DEFAULT_REGION' => 'us-east-1',
                'AWS_USE_PATH_STYLE_ENDPOINT' => 'true',
            ],
            'soketi' => [
                'PUSHER_APP_ID' => $get('APP_ID'),
                'PUSHER_APP_KEY' => $get('APP_KEY'),
                'PUSHER_APP_SECRET' => $get('APP_SECRET'),
                'PUSHER_HOST' => $host,
                'PUSHER_PORT' => $port,
                'PUSHER_SCHEME' => 'http',
            ],
            default => [],
        };
    }
}
