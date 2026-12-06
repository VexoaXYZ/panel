<?php

namespace App\Support\Deploys;

use App\Support\Audit\AuditContext;
use RuntimeException;

/**
 * Some deploys control the machine they run on: a repository's own Compose
 * file can ask for anything (privileged, the Docker socket, the host's
 * disk), and a stack that mounts the Docker socket is root access. Sending
 * one, again or changed, takes the same "Run commands" access as the
 * console does.
 *
 * Whoever acts through a connection (an API key, MCP, Ask AI) or a workflow
 * says here whether it may; the job queue asks before any deploy goes to a
 * machine, so every path to one is checked in the same place. Someone
 * signed in to the dashboard, and the panel's own work, are never refused.
 */
final class HostControl
{
    public const string COMPOSE = 'compose';

    public const string DOCKER = 'docker';

    /** @var list<bool> */
    private static array $allowed = [];

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function within(bool $allowed, callable $work): mixed
    {
        self::$allowed[] = $allowed;
        try {
            return $work();
        } finally {
            array_pop(self::$allowed);
        }
    }

    /** Nothing that's acting now is kept from host control: an inner "yes" never widens an outer "no". */
    public static function allowed(): bool
    {
        return ! in_array(false, self::$allowed, true);
    }

    /**
     * Why a deploy job controls its machine, or null when it doesn't.
     *
     * @param  array<array-key, mixed>  $job
     */
    public static function of(array $job): ?string
    {
        if (self::composeFromRepo($job)) {
            return self::COMPOSE;
        }
        $files = $job['files'] ?? [];
        $files = is_object($files) ? (array) $files : $files;

        return self::inFiles([...(is_array($files) ? array_values($files) : []), $job['dockerfile'] ?? null]) ? self::DOCKER : null;
    }

    /**
     * An app that runs the Compose file in its own repository.
     *
     * @param  array<array-key, mixed>  $job
     */
    public static function composeFromRepo(array $job): bool
    {
        return filled($job['compose_file'] ?? null) && filled($job['repo'] ?? null);
    }

    /**
     * Whether a Compose file or Dockerfile the panel wrote asks for a
     * container runtime's socket or a privileged container.
     *
     * @param  iterable<mixed>  $contents
     */
    public static function inFiles(iterable $contents): bool
    {
        foreach ($contents as $content) {
            if (! is_string($content)) {
                continue;
            }
            if (preg_match('/(docker|containerd|podman|crio)[\w.-]*\.sock/i', $content) === 1
                || preg_match('/^\s*privileged:\s*["\']?(true|yes|on)\b/mi', $content) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a mount gives a container the machine's Docker, or the disk
     * its socket lives on.
     */
    public static function inMount(string $source): bool
    {
        $source = $source === '/' ? '/' : rtrim($source, '/');

        return preg_match('#(docker|containerd|podman|crio)[^/]*\.sock$#', $source) === 1
            || in_array($source, ['/', '/var', '/var/run', '/run', '/var/run/docker', '/run/docker', '/run/containerd'], true);
    }

    /**
     * Why this deploy can't go to its machine as whoever is acting now, or
     * null when it can.
     *
     * @param  array<array-key, mixed>  $job
     */
    public static function refusal(array $job, ?string $service = null): ?string
    {
        if (self::allowed() || ($why = self::of($job)) === null) {
            return null;
        }
        $app = filled($service) ? (string) $service : (filled($job['service'] ?? null) ? (string) $job['service'] : 'This app');
        $what = $why === self::COMPOSE
            ? "{$app} runs its repository’s own Compose file, which can control Docker on the machine (root access)"
            : "{$app} can reach Docker on the machine, which is root access";

        return match (AuditContext::via()['via'] ?? null) {
            'assistant' => "{$what}, and Ask AI never changes that. Tell the person to do it from the dashboard.",
            'workflow' => "{$what}, so a workflow deploys it only when it was last saved, and this run started, from the dashboard or a connection allowed to run commands. Save the workflow again from the dashboard, then run it from there.",
            default => "{$what}, so changing it needs a connection allowed to run commands. Reconnect and allow “Run commands” (it needs two-factor authentication), or do it from the dashboard.",
        };
    }

    /**
     * @param  array<array-key, mixed>  $job
     *
     * @throws RuntimeException
     */
    public static function guard(array $job, ?string $service = null): void
    {
        if (($reason = self::refusal($job, $service)) !== null) {
            throw new RuntimeException($reason);
        }
    }

    /** The same repository, however its address is written. */
    public static function sameRepo(mixed $a, mixed $b): bool
    {
        $bare = fn (mixed $repo): string => strtolower((string) preg_replace('#(\.git)?/*$#', '', trim(is_string($repo) ? $repo : '')));

        return $bare($a) !== '' && $bare($a) === $bare($b);
    }
}
