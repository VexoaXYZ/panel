<?php

namespace App\Support\Projects;

use App\Enums\WorkspacePermission;
use App\Mcp\Tools\Deploy\Deploys;
use App\Models\Activity;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\ProjectNode;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\BuildSettings;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Workflows\ReleaseSpec;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

class Previews
{
    public const int MAX = 10;

    public const int DEFAULT_LIMIT = 3;

    public function __construct(
        private readonly Environments $environments,
        private readonly DaemonJobQueue $queue,
    ) {}

    /** @return array{enabled: bool, repo: string, machine_id: int|null, copy_data: bool, domain: string|null, limit: int, user_id: int|null} */
    public static function settings(Project $project): array
    {
        $previews = (array) ($project->previews ?? []);

        return [
            'enabled' => (bool) ($previews['enabled'] ?? false),
            'repo' => (string) ($previews['repo'] ?? ''),
            'machine_id' => isset($previews['machine_id']) ? (int) $previews['machine_id'] : null,
            'copy_data' => (bool) ($previews['copy_data'] ?? false),
            'domain' => filled($previews['domain'] ?? null) ? (string) $previews['domain'] : null,
            'limit' => max(1, min(self::MAX, (int) ($previews['limit'] ?? self::DEFAULT_LIMIT))),
            'user_id' => isset($previews['user_id']) ? (int) $previews['user_id'] : null,
        ];
    }

    /** @param  array<string, mixed>  $spec */
    public static function repoOf(array $spec): ?string
    {
        $parsed = ReleaseSpec::github((string) ($spec['repo'] ?? ''));

        return $parsed === null ? null : strtolower($parsed[0].'/'.$parsed[1]);
    }

    /** @return list<string> */
    public static function repos(Project $project): array
    {
        $repos = [];
        foreach ($project->production()->nodes()->where('kind', 'app')->with('machine')->get() as $app) {
            $spec = (array) (Deploys::lastDeploy($app->machine, $app->name)?->command['job'] ?? []);
            if (($repo = self::repoOf($spec)) !== null) {
                $repos[$repo] = $repo;
            }
        }

        return array_values($repos);
    }

    /**
     * A repository's own Compose file can ask for anything (privileged, the
     * Docker socket, the host's disk). A preview would run the pull request's
     * copy of it, so anyone who can push a branch would control the machine.
     *
     * @param  array<string, mixed>  $spec
     */
    public static function runsOwnCompose(array $spec): bool
    {
        return filled($spec['compose_file'] ?? null) && filled($spec['repo'] ?? null);
    }

    /** The production app that runs the previewed repository's own Compose file, if one does: such a project gets no previews. */
    public static function composeApp(Project $project): ?string
    {
        $repo = strtolower(self::settings($project)['repo']);
        foreach ($project->production()->nodes()->where('kind', 'app')->with('machine')->get() as $app) {
            $spec = (array) (Deploys::lastDeploy($app->machine, $app->name)?->command['job'] ?? []);
            if (self::repoOf($spec) === $repo && self::runsOwnCompose($spec)) {
                return $app->name;
            }
        }

        return null;
    }

    public static function composeReason(string $app): string
    {
        return "{$app} runs its repository’s own Compose file, which can control Docker on the machine, so pull requests don’t get previews.";
    }

    public function opened(Project $project, int $number, string $head): ?ProjectEnvironment
    {
        $settings = self::settings($project);
        $user = $this->actor($project);
        if (! $settings['enabled'] || $user === null) {
            return null;
        }
        if (($app = self::composeApp($project)) !== null) {
            Activity::system($project->workspace, 'project.preview_skipped', "#{$number} in {$project->name}", meta: ['reason' => self::composeReason($app)]);

            return null;
        }
        if (($existing = $this->find($project, $number)) !== null) {
            $this->updated($project, $number, $head);

            return $existing;
        }

        $open = $project->environments()->whereNotNull('pull_request')->count();
        $machine = $project->workspace->machines()->find($settings['machine_id']);
        if ($open >= $settings['limit'] || $machine === null) {
            Activity::system($project->workspace, 'project.preview_skipped', "#{$number} in {$project->name}", meta: [
                'reason' => $machine === null ? 'The machine for previews is gone.' : "{$open} previews are already open, the most this project allows.",
            ]);

            return null;
        }

        $source = $project->production();
        $name = $project->environments()->where('name', "PR #{$number}")->exists() ? "PR #{$number} preview" : "PR #{$number}";
        $machines = [];
        foreach ($source->nodes()->pluck('machine_id')->unique() as $machineId) {
            $machines[(int) $machineId] = $machine;
        }

        $addresses = [];
        try {
            [$environment] = $this->environments->create(
                $project,
                $source,
                $name,
                $machines,
                $settings['copy_data'],
                $user,
                function (array $spec, ProjectNode $original) use ($settings, $number, $head, &$addresses) {
                    return $this->adjust($spec, $original, $settings, $number, $head, $addresses);
                },
                ['pull_request' => $number, 'head' => $head],
            );
        } catch (UniqueConstraintViolationException) {
            return $this->find($project, $number);
        }
        Activity::record($project->workspace, 'project.preview', "#{$number} in {$project->name}", $machine, $user, ['commit' => substr($head, 0, 7)]);

        return $environment;
    }

    public function updated(Project $project, int $number, string $head): void
    {
        $environment = $this->find($project, $number);
        $user = $this->actor($project);
        $repo = strtolower(self::settings($project)['repo']);
        if ($environment === null || $user === null || $environment->head === $head) {
            return;
        }

        $apps = [];
        foreach ($environment->nodes()->where('kind', 'app')->with('machine')->get() as $app) {
            if ($app->machine->workspace_id !== $project->workspace_id) {
                continue;
            }
            $last = Placement::latestDeploy($app->machine, $app->name);
            $spec = (array) ($last?->command['job'] ?? []);
            if ($last === null || self::repoOf($spec) !== $repo) {
                continue;
            }
            // A preview opened before previews stopped running a pull request's own Compose file.
            if (self::runsOwnCompose($spec)) {
                Activity::system($project->workspace, 'project.preview_skipped', "#{$number} in {$project->name}", meta: ['reason' => self::composeReason($app->name)]);

                return;
            }
            $apps[] = [$app, $spec];
        }

        $all = true;
        foreach ($apps as [$app, $spec]) {
            if ($this->queue->unavailable($app->machine, 'deploy') !== null) {
                $all = false;

                continue;
            }
            // A preview opened before its build stopped getting Production's secrets still holds them.
            $spec = self::withoutSecrets($spec);
            $spec['commit'] = $head;
            try {
                $this->queue->deploy($app->machine, $user, $spec);
            } catch (RuntimeException $e) {
                report($e);
                $all = false;
            }
        }
        if (! $all) {
            return;
        }
        $environment->forceFill(['head' => $head])->save();
        Activity::record($project->workspace, 'project.preview_update', "#{$number} in {$project->name}", user: $user, meta: ['commit' => substr($head, 0, 7)]);
    }

    public function closed(Project $project, int $number): void
    {
        $environment = $this->find($project, $number);
        $user = $this->actor($project) ?? $project->workspace->owner;
        if ($environment === null || $user === null) {
            return;
        }
        Activity::record($project->workspace, 'project.preview_closed', "#{$number} in {$project->name}", user: $user);
        $this->environments->remove($environment, true, $user);
    }

    public function closeAll(Project $project, User $user): int
    {
        $open = $project->environments()->whereNotNull('pull_request')->get();
        foreach ($open as $environment) {
            Activity::record($project->workspace, 'project.preview_closed', "#{$environment->pull_request} in {$project->name}", user: $user);
            $this->environments->remove($environment, true, $user);
        }

        return $open->count();
    }

    public function find(Project $project, int $number): ?ProjectEnvironment
    {
        return $project->environments()->where('pull_request', $number)->first();
    }

    private function actor(Project $project): ?User
    {
        $user = User::query()->find(self::settings($project)['user_id']);

        return $user !== null && $project->workspace->allows($user, WorkspacePermission::ManageMachines) ? $user : null;
    }

    // None of Production's secrets: anyone who can push a branch can read a preview's settings.
    /**
     * @param  array<string, mixed>  $spec
     * @param  array{repo: string, domain: string|null}  $settings
     * @param  list<string>  $addresses
     * @return array<string, mixed>
     */
    private function adjust(array $spec, ProjectNode $original, array $settings, int $number, string $head, array &$addresses): array
    {
        if (self::repoOf($spec) === strtolower($settings['repo'])) {
            // opened() already refuses these; this covers a deploy that lands while the preview is made.
            if (self::runsOwnCompose($spec)) {
                throw new RuntimeException('it runs its repository’s own Compose file, which can control Docker on the machine.');
            }
            $spec['commit'] = $head;
        }
        if ($settings['domain'] !== null) {
            $address = self::address($original->name, $number, $settings['domain']);
            for ($i = 2; in_array($address, $addresses, true); $i++) {
                $address = self::address("{$original->name}-{$i}", $number, $settings['domain']);
            }
            $addresses[] = $address;
            $spec['domains'] = [$address];
        }

        $hadKey = array_key_exists('APP_KEY', (array) ($spec['env'] ?? []));
        $spec = self::withoutSecrets($spec);
        if ($hadKey) {
            $spec['env'] = (object) [...(array) $spec['env'], 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32))];
        }

        return $spec;
    }

    /**
     * A deploy spec with no secret left anywhere a pull request's code can
     * read it: the running app's settings, what its build is given (build
     * arguments and the build's env file, which the pull request's own
     * Dockerfile reads), and commands with a secret typed into them.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    public static function withoutSecrets(array $spec): array
    {
        $keep = fn (mixed $values): array => array_filter(
            array_map('strval', is_object($values) ? (array) $values : (is_array($values) ? $values : [])),
            fn (string $value, int|string $name) => ! self::secret((string) $name) && ! self::secretValue($value),
            ARRAY_FILTER_USE_BOTH,
        );
        $spec['env'] = (object) $keep($spec['env'] ?? []);

        if (is_array($spec['build'] ?? null)) {
            $args = $keep($spec['build']['args'] ?? []);
            if ($args === []) {
                unset($spec['build']['args']);
            } else {
                $spec['build']['args'] = $args;
            }
            foreach (['install_command', 'build_command', 'start_command'] as $command) {
                if (is_string($spec['build'][$command] ?? null) && self::secretValue($spec['build'][$command])) {
                    unset($spec['build'][$command]);
                }
            }
        }
        foreach (['release_command', 'post_deploy_command'] as $command) {
            if (is_string($spec[$command] ?? null) && self::secretValue($spec[$command])) {
                unset($spec[$command]);
            }
        }

        // The build's env file repeats the settings a framework bakes into its pages.
        $files = is_object($spec['files'] ?? null) ? (array) $spec['files'] : (is_array($spec['files'] ?? null) ? $spec['files'] : []);
        $file = BuildSettings::BUILD_ENV_FILE;
        if (is_string($files[$file] ?? null)) {
            $lines = array_filter(explode("\n", $files[$file]), function (string $line): bool {
                [$name, $value] = [...explode('=', $line, 2), ''];

                return trim($line) !== '' && ! self::secret($name) && ! self::secretValue(trim($value, '"'));
            });
            if ($lines === []) {
                unset($files[$file]);
            } else {
                $files[$file] = implode("\n", $lines)."\n";
            }
            $spec['files'] = (object) $files;
        }

        return $spec;
    }

    public static function secret(string $name): bool
    {
        return preg_match('/(KEY|SECRET|TOKEN|PASSWORD|PASS|PWD|CREDENTIAL|PRIVATE|DSN|AUTH|SALT|SIGNING|WEBHOOK)/i', $name) === 1;
    }

    public static function secretValue(string $value): bool
    {
        // A setting that points at a secret in OpenBao: the machine would be handed a token for it.
        return str_starts_with($value, SecretReferences::SCHEME)
            || preg_match('#[a-z][a-z0-9+.\-]*://[^/\s@]+@#i', $value) === 1
            || preg_match('#hooks\.slack\.com/|discord(app)?\.com/api/webhooks/|-----BEGIN [A-Z ]*PRIVATE KEY#i', $value) === 1
            || preg_match('/(?<![A-Za-z0-9])(gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|glpat-[A-Za-z0-9_\-]{20,}|xox[abprs]-[A-Za-z0-9-]{10,}|(sk|rk)_(live|test)_[A-Za-z0-9]{16,}|sk-[A-Za-z0-9_\-]{20,}|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_\-]{35}|SG\.[A-Za-z0-9_\-]{16,}\.[A-Za-z0-9_\-]{16,}|npm_[A-Za-z0-9]{36}|eyJ[A-Za-z0-9_\-]{10,}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]+)/', $value) === 1;
    }

    public static function address(string $app, int $number, string $domain): string
    {
        $suffix = "-pr-{$number}";

        return trim(substr($app, 0, 63 - strlen($suffix)), '-').$suffix.'.'.$domain;
    }
}
