<?php

namespace App\Support\Deploys;

use App\Http\Controllers\AppVersionController;
use App\Models\DaemonJob;
use App\Models\DeploySource;
use App\Models\Machine;
use App\Support\DeploySources\DeploySourcePacker;
use Illuminate\Validation\ValidationException;

/**
 * An app's domains changed in place: its last deploy is sent again with
 * new domains and nothing else changed (image, settings, files, volumes,
 * limits), so it never has to be set up again. Shared by the service page
 * and the set_app_domain tool.
 */
final class AppDomainChange
{
    public const MAX_OTHER_DOMAINS = 20;

    public function __construct(private readonly DeploySourcePacker $packer) {}

    /**
     * Whether the app can be sent again as it is: an image or a Git
     * repository can always be fetched again, an upload only while it's kept.
     *
     * @param  array<string, mixed>  $job
     */
    public static function possible(array $job, int $workspaceId): bool
    {
        return self::needsSource($job) === false || self::source($job, $workspaceId) !== null;
    }

    /**
     * The job that serves the app at its new domains, and which settings
     * had the old domain swapped for the new one.
     *
     * @param  list<string>|null  $others  more domains it also answers on; null keeps the ones it has
     * @return array{job: array<string, mixed>, domains: list<string>, moved: list<string>}
     *
     * @throws ValidationException
     */
    public function job(Machine $machine, DaemonJob $last, string $domain, ?bool $wildcard, ?array $others, bool $moveSettings): array
    {
        $job = (array) $last->command['job'];
        $service = (string) $last->service;
        $old = array_values(array_filter((array) ($job['domains'] ?? []), 'is_string'));
        $oldPlain = DeployRequest::plainDomains($old);
        $oldMain = $oldPlain[0] ?? null;
        $domain = strtolower($domain);

        $wildcard ??= DeployRequest::isWildcard($old);
        $others = self::others($others ?? array_slice($oldPlain, 1), $domain);
        $domains = [...DeployRequest::domains($domain, $wildcard), ...$others];
        if ($old === $domains) {
            throw ValidationException::withMessages(['domain' => 'It’s already on that domain.']);
        }

        DeployRequest::assertWildcard($machine, $domain, $wildcard);
        DeployRequest::assertDomainFree($machine, $domain, $service);
        foreach ($others as $other) {
            DeployRequest::assertDomainFree($machine, $other, $service, 'others');
        }

        $source = null;
        if (self::needsSource($job)) {
            $source = self::source($job, $machine->workspace_id);
            if ($source === null) {
                throw ValidationException::withMessages(['domain' => 'The uploaded code for this app has been cleared. Upload it again as a new version, then change the domain.']);
            }
        }

        // Only the main domain moves: the others stay what they were.
        $moved = [];
        if ($moveSettings && $oldMain !== null && $oldMain !== $domain) {
            $moved = AppVersionController::mentions($last);
            $swap = fn (string $value) => str_replace($oldMain, $domain, $value);
            $job['env'] = array_map(fn ($value) => is_string($value) ? $swap($value) : $value, $job['env'] ?? []);
            $job['files'] = array_map(fn ($value) => is_string($value) ? $swap($value) : $value, $job['files'] ?? []);
        }

        $job['domains'] = $domains;
        if ($source !== null) {
            $job['commit'] = $this->packer->recommit($source, $oldMain === $domain ? 'Changed domains' : 'Moved to '.$domain);
        }

        return ['job' => $job, 'domains' => $domains, 'moved' => $moved];
    }

    /**
     * @param  array<int, mixed>  $others
     * @return list<string>
     *
     * @throws ValidationException
     */
    private static function others(array $others, string $main): array
    {
        $clean = [];
        foreach ($others as $other) {
            $other = DeployRequest::bareDomain($other);
            if (! is_string($other) || $other === '' || $other === $main) {
                continue;
            }
            if (strlen($other) > 253 || preg_match(DeployRequest::DOMAIN_PATTERN, $other) !== 1) {
                throw ValidationException::withMessages(['others' => "{$other} isn’t a domain. Enter one like www.example.com."]);
            }
            $clean[$other] = true;
        }
        if (count($clean) > self::MAX_OTHER_DOMAINS) {
            throw ValidationException::withMessages(['others' => 'An app can have up to '.self::MAX_OTHER_DOMAINS.' other domains.']);
        }

        return array_keys($clean);
    }

    /** @param  array<string, mixed>  $job */
    private static function needsSource(array $job): bool
    {
        if (AppDeploys::isImage($job)) {
            return false;
        }
        $repo = $job['repo'] ?? null;

        return blank($repo) || str_contains((string) $repo, '/api/deploy-sources/');
    }

    /** @param  array<string, mixed>  $job */
    private static function source(array $job, int $workspaceId): ?DeploySource
    {
        $source = DeploySource::fromRepoUrl($job['repo'] ?? null);

        return $source !== null && $source->workspace_id === $workspaceId && $source->usable() ? $source : null;
    }
}
