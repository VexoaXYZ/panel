<?php

namespace App\Support\Imports\Dokploy;

use App\Support\Imports\ImportFailed;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads a Dokploy install through its API, with an API key made in Dokploy
 * (Settings, Profile, API keys): every project, then each service in full,
 * since project.all lists them only by name. Read only; it calls nothing
 * that changes Dokploy.
 *
 * @phpstan-import-type Snapshot from DokploySnapshot
 */
final class DokployApi
{
    private const TIMEOUT = 20;

    /** The largest answer ServerOS reads from Dokploy: one service's settings are a few kilobytes. */
    public const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;

    public function __construct(private readonly string $url, private readonly string $key) {}

    /** The address as kept: its scheme, host, port and path, without /api or a trailing slash. */
    public static function normalise(string $url): ?string
    {
        return PinnedAddress::normalise($url, '#/api(/.*)?$#');
    }

    /**
     * @return Snapshot
     *
     * @throws ImportFailed
     */
    public function read(): array
    {
        $projects = $this->get('project.all');
        if (! is_array($projects) || ! array_is_list($projects)) {
            throw new ImportFailed(self::t('That address answered, but not like Dokploy does. Check it’s the address you open Dokploy at.'), 'url');
        }

        $trees = [];
        $count = 0;
        $skipped = 0;
        foreach ($projects as $project) {
            if (! is_array($project) || ! is_string($project['projectId'] ?? null)) {
                continue;
            }
            $environments = array_values(array_filter((array) ($project['environments'] ?? []), fn ($e) => is_array($e) && is_string($e['environmentId'] ?? null)));
            $services = [];
            // project.all leaves out each environment's env; every service's own row carries it.
            $shared = [];
            foreach ($environments as $environment) {
                foreach (DokploySnapshot::KINDS as $kind) {
                    $list = $environment[$kind === 'application' ? 'applications' : $kind] ?? [];
                    foreach (is_array($list) ? $list : [] as $listed) {
                        $id = is_array($listed) ? ($listed[$kind.'Id'] ?? null) : null;
                        if (! is_string($id)) {
                            continue;
                        }
                        if ($count >= DokploySnapshot::MAX_SERVICES) {
                            $skipped++;

                            continue;
                        }
                        $row = $this->get("{$kind}.one", [$kind.'Id' => $id]);
                        if (! is_array($row)) {
                            continue;
                        }
                        $services[] = [...$row, 'kind' => $kind, 'environmentId' => $environment['environmentId']];
                        if (is_string($row['environment']['env'] ?? null) && $row['environment']['env'] !== '') {
                            $shared[$environment['environmentId']] ??= $row['environment']['env'];
                        }
                        $count++;
                    }
                }
            }
            $trees[] = [
                'project' => $project,
                'tags' => array_values(array_filter(array_map(
                    fn ($link) => is_array($link) && is_array($link['tag'] ?? null) ? $link['tag'] : null,
                    (array) ($project['projectTags'] ?? []),
                ))),
                'environments' => array_map(fn (array $e) => [
                    ...array_diff_key($e, array_flip(['applications', ...DokploySnapshot::KINDS])),
                    'env' => is_string($e['env'] ?? null) && $e['env'] !== '' ? $e['env'] : ($shared[$e['environmentId']] ?? ''),
                ], $environments),
                'services' => $services,
            ];
        }

        $servers = $this->optional('server.all');
        $version = $this->optional('settings.getDokployVersion');

        return DokploySnapshot::make(
            $trees,
            is_array($servers) ? array_values(array_filter($servers, 'is_array')) : [],
            is_string($version) ? $version : (is_array($version) && is_string($version['version'] ?? null) ? $version['version'] : null),
            DokploySnapshot::capped($skipped),
        );
    }

    /**
     * A call that older Dokploy versions, or keys without the right role,
     * may not have.
     */
    private function optional(string $procedure): mixed
    {
        try {
            return $this->get($procedure);
        } catch (ImportFailed) {
            return null;
        }
    }

    /**
     * What Dokploy answered, decoded.
     *
     * @param  array<string, string>  $query
     *
     * @throws ImportFailed
     */
    private function get(string $procedure, array $query = []): mixed
    {
        $address = "{$this->url}/api/{$procedure}";
        try {
            $options = PinnedAddress::options($address);
        } catch (IntegrationFailed $e) {
            throw new ImportFailed($e->getMessage(), 'url');
        }

        for ($attempt = 1; ; $attempt++) {
            // Stopped once it's more than any answer of Dokploy's needs, so a server answering forever can't fill the panel's memory.
            $tooLarge = false;
            $limit = ['progress' => function ($total, $received) use (&$tooLarge) {
                if ($received > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    throw new \RuntimeException('Too large.');
                }
            }];
            try {
                $response = Http::withOptions([...$options, ...$limit])
                    ->withHeaders(['x-api-key' => $this->key, 'Accept' => 'application/json'])
                    ->timeout(self::TIMEOUT)
                    ->get($address, $query);
            } catch (\Throwable $e) {
                if ($tooLarge) {
                    throw new ImportFailed(self::t('Dokploy’s answer for :procedure was larger than ServerOS reads. Export the project from Dokploy and import the file instead.', ['procedure' => $procedure]));
                }
                if ($e instanceof ConnectionException || $e instanceof TransferException) {
                    throw new ImportFailed(self::t('ServerOS couldn’t reach Dokploy at that address. Check it’s right and that this panel can reach it.'), 'url');
                }

                throw $e;
            }
            // Dokploy limits how fast a key can call it; wait out a short limit.
            $wait = (int) ($response->header('Retry-After') ?: 2);
            if ($response->status() === 429 && $attempt < 4 && $wait <= 10) {
                sleep(max(1, $wait));

                continue;
            }
            break;
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new ImportFailed(self::t('Dokploy turned down that API key. Make a new one in Dokploy under Settings, Profile, API keys, as an owner or admin.'), 'api_key');
        }
        if ($response->status() === 404 && $query === []) {
            throw new ImportFailed(self::t('That address answered, but not like Dokploy does. Check it’s the address you open Dokploy at.'), 'url');
        }
        // Counted as it arrives too, but a server that sends it all at once is only seen here.
        if (strlen($response->body()) > self::MAX_RESPONSE_BYTES) {
            throw new ImportFailed(self::t('Dokploy’s answer for :procedure was larger than ServerOS reads. Export the project from Dokploy and import the file instead.', ['procedure' => $procedure]));
        }
        if (! $response->successful()) {
            throw new ImportFailed(self::t('Dokploy answered :procedure with an error (:status).', ['procedure' => $procedure, 'status' => (string) $response->status()]));
        }
        $body = $response->json();
        if ($body === null) {
            throw new ImportFailed(self::t('That address answered, but not like Dokploy does. Check it’s the address you open Dokploy at.'), 'url');
        }

        return $body;
    }

    /** @param  array<string, string>  $replace */
    private static function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }
}
