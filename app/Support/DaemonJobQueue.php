<?php

namespace App\Support;

use App\Events\DeployQueued;
use App\Models\Activity;
use App\Models\ContainerRegistry;
use App\Models\DaemonJob;
use App\Models\DaemonRelease;
use App\Models\DeploySource;
use App\Models\ImpersonationView;
use App\Models\Machine;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Deploys\AppDatabase;
use App\Support\Deploys\AppLimits;
use App\Support\Deploys\DeployOnPush;
use App\Support\GitHub\GitHubApp;
use App\Support\Imports\Dokploy\DokployHandoff;
use App\Support\Imports\Dokploy\DokploySwitch;
use App\Support\Integrations\GitLab\GitLabRepositories;
use App\Support\Integrations\Sentry\SentryReleases;
use Illuminate\Support\Str;
use RuntimeException;

class DaemonJobQueue
{
    public const DEPLOY_TIMEOUT_SECS = 1800;

    public const array NEEDS_PLAN = ['deploy', 'release', 'rollback', 'service_exec', 'service_clone', 'database_query'];

    private const array READS = ['database_query', 'service_logs', 'service_inspect', 'discover', 'file_list', 'file_read', 'package_updates', 'disk_usage', 'docker_resources', 'image_packages', 'repo_inspect'];

    /** Set only while deployHandoffStep sends one of a Dokploy handoff's steps. */
    private bool $handoffStep = false;

    public function __construct(private readonly DaemonGatewayClient $gateway) {}

    public function unavailable(Machine $machine, ?string $kind = null): ?string
    {
        if (! config('daemon.commands_enabled')) {
            return 'Sending work to machines isn’t turned on for this panel.';
        }

        if ($kind !== null && ($reason = self::needsPlan($machine, $kind)) !== null) {
            return $reason;
        }

        if ($machine->uid === null || $machine->disconnected_at !== null || $machine->last_seen_at === null || $machine->last_seen_at->lt(now()->subSeconds(60))) {
            return "{$machine->name} is offline, so it can’t take work right now. Check the machine is on and the ServerOS daemon is running.";
        }

        return null;
    }

    public static function needsPlan(Machine $machine, string $kind): ?string
    {
        // A package's own machine is paid for by the package (agent time on ServerOS's machines).
        if (! in_array($kind, self::NEEDS_PLAN, true) || $machine->hosted_by !== null || $machine->workspace->isActive()) {
            return null;
        }

        return match ($kind) {
            'service_exec' => 'The console needs a plan. Choose one in Billing to run commands again.',
            'database_query' => 'The Database tab needs a plan. Choose one in Billing to run queries again.',
            default => 'Deploys need a plan. Choose one in Billing to deploy again. Everything that’s already running keeps running.',
        };
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array<string, mixed>  $meta  more for the activity log
     *
     * @throws RuntimeException
     */
    public function deploy(Machine $machine, User $user, array $job, bool $hold = false, ?string $trigger = null, bool $noCache = false, array $meta = [], ?bool $snapshot = null): DaemonJob
    {
        self::refuseHandoffStep((string) ($job['service'] ?? ''), $this->handoffStep);
        $job = SentryReleases::withRelease($machine, AppLimits::forJob($machine, $job));
        // Building from scratch is for the one deploy that asks for it: the
        // next deploy copies this spec, so it's never left in.
        if (is_array($job['build'] ?? null)) {
            unset($job['build']['no_cache']);
        }
        if ($noCache) {
            $job['build'] = [...(is_array($job['build'] ?? null) ? $job['build'] : ['method' => 'dockerfile']), 'no_cache' => true];
        }
        // A caller whose service holds no data (a one-off step) says so; others follow the app's setting.
        $job['snapshot_before'] = $snapshot ?? $machine->snapshotsBeforeDeploy((string) $job['service']);
        $database = $job['snapshot_before'] ? AppDatabase::for($machine, (string) $job['service'], (array) ($job['env'] ?? [])) : null;
        $job['snapshot_also'] = $database === null ? [] : [$database['key']];

        $meta = array_filter([...$meta, 'trigger' => $trigger, 'no_cache' => $noCache ?: null], fn ($value) => $value !== null);
        $record = $this->queue($machine, $user, 'deploy', $job, $job['service'], self::DEPLOY_TIMEOUT_SECS, meta: $meta, hold: $hold, trigger: $trigger);
        event(new DeployQueued($machine, $record, (array) ($job['domains'] ?? [])));

        return $record;
    }

    /**
     * Deploys one of a Dokploy handoff's one-off steps: the only way one goes
     * out. The handoff checks Traefik first and follows each step; sent any
     * other way (a rollback to the stop, say), it could stop Traefik with
     * nothing taking its place. It holds no data, so nothing is snapshot.
     *
     * @param  array<string, mixed>  $job
     *
     * @throws RuntimeException
     */
    public function deployHandoffStep(Machine $machine, User $user, array $job): DaemonJob
    {
        $this->handoffStep = true;
        try {
            return $this->deploy($machine, $user, $job, snapshot: false);
        } finally {
            $this->handoffStep = false;
        }
    }

    /** @throws RuntimeException */
    private static function refuseHandoffStep(?string $service, bool $sentByHandoff): void
    {
        if (! $sentByHandoff && str_starts_with((string) $service, DokployHandoff::HELPER_PREFIX)) {
            throw new RuntimeException('This step belongs to a Dokploy import’s handoff. Use Hand over ports or Hand back on the import instead.');
        }
    }

    /**
     * Send a job that was held in the panel (a push deploy waiting for the
     * deploy before it) to its machine now.
     */
    public function release(DaemonJob $record): void
    {
        if (! $record->held || $record->state !== 'queued' || $record->command === null) {
            return;
        }
        $record->forceFill(['held' => false, 'phase' => null, 'log' => [...($record->log ?? []), 'The deploy before it finished: starting now.']])->save();

        if (($reason = self::needsPlan($record->machine, $record->kind)) !== null) {
            $record->forceFill(['state' => 'refused', 'error' => ['phase' => 'queue', 'message' => $reason], 'finished_at' => now()])->save();

            return;
        }

        try {
            $this->send($record->machine, $record, $record->command);
        } catch (RuntimeException) {
            // send() has marked it refused, with why.
        }
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array{kind: string, job: array<string, mixed>, service: string|null}|null  $then
     * @param  array<string, mixed>  $meta  what the activity log keeps instead of the job itself
     * @param  array<string, string>  $secretEnv  settings added to the job's env as it's sent, never stored (a one-off key)
     *
     * @throws RuntimeException
     */
    public function queue(Machine $machine, User $user, string $kind, array $job, ?string $service, int $timeoutSecs = 300, ?array $then = null, array $meta = [], bool $hold = false, ?string $trigger = null, bool $audit = true, array $secretEnv = []): DaemonJob
    {
        if (($reason = self::needsPlan($machine, $kind)) !== null) {
            throw new RuntimeException($reason);
        }
        // Every deploy comes through here, whichever way it was sent.
        if ($kind === 'deploy') {
            self::refuseHandoffStep($service, $this->handoffStep);
        }
        if ($hold && $secretEnv !== []) {
            throw new RuntimeException('A job with secrets is sent straight away, never held.');
        }

        $session = AuditContext::viewAsSession($user);
        $command = [
            'actor' => self::actor($user, $session),
            'confirmed' => true,
            'timeout_secs' => $timeoutSecs,
            'job' => $job,
        ];

        $record = DaemonJob::query()->create([
            'id' => (string) Str::uuid(),
            'machine_id' => $machine->id,
            'user_id' => $user->id,
            'impersonation_session_id' => $session,
            'kind' => $kind,
            'command' => $command,
            'service' => $service,
            'state' => 'queued',
            'phase' => $hold ? 'waiting' : null,
            'log' => $hold ? ['Waiting for the deploy before it to finish.'] : [],
            'mcp_call_id' => self::callId(),
            'then' => $then,
            'trigger' => $trigger,
            'held' => $hold,
        ]);

        if (! $hold) {
            $this->send($machine, $record, $command, $secretEnv);
        }
        // A scheduled command is recorded once, when it's saved, not every run.
        if ($audit) {
            $this->recordActivity($machine, $user, $kind, $job, $service, $meta);
        }

        return $record;
    }

    public function followUp(DaemonJob $job): ?DaemonJob
    {
        $then = $job->then;
        if ($then === null || $job->state !== 'succeeded') {
            return null;
        }
        $job->forceFill(['then' => null])->saveQuietly();

        $user = $job->user;
        if ($user === null) {
            return null;
        }

        $from = $job->mcp_call_id === null ? [] : ['via' => 'mcp', 'call' => $job->mcp_call_id];

        try {
            return AuditContext::within($from, fn () => $this->queue($job->machine, $user, $then['kind'], $then['job'], $then['service']));
        } catch (RuntimeException $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array<string, mixed>  $meta
     */
    private function recordActivity(Machine $machine, User $user, string $kind, array $job, ?string $service, array $meta = []): void
    {
        $action = match ($kind) {
            'deploy', 'release' => 'service.deploy',
            'rollback' => 'service.rollback',
            'service_action' => in_array($job['action'] ?? null, ['start', 'stop', 'restart', 'reload'], true) ? 'service.'.$job['action'] : null,
            'service_exec' => 'console.command',
            // A query is audited by what it asked; a listing of tables isn't.
            'database_query' => $meta === [] ? null : 'console.command',
            'adopt' => 'service.adopt',
            'service_remove' => 'service.remove',
            'service_repair' => 'service.repair',
            'service_clone' => 'service.clone',
            'image_update' => 'service.image_update',
            'file_write' => 'file.write',
            'file_delete' => 'file.delete',
            default => null,
        };
        if ($action === null) {
            if (in_array($kind, self::READS, true) && ! ($job['apply'] ?? false)) {
                AuditContext::nothingChanged();
            }
            if (in_array($kind, ['file_list', 'file_read'], true) && ($session = AuditContext::viewAsSession($user)) !== null) {
                ImpersonationView::query()->create([
                    'impersonation_session_id' => $session,
                    'route' => 'workspace.machines.files',
                    'parameters' => ['machine' => (string) $machine->id, 'path' => mb_substr((string) ($job['path'] ?? ''), 0, 500)],
                ]);
            }

            return;
        }

        if (str_starts_with($kind, 'file_')) {
            $bytes = isset($job['content_b64']) ? strlen((string) base64_decode((string) $job['content_b64'])) : null;
            Activity::record($machine->workspace_id, $action, (string) ($job['path'] ?? ''), $machine, $user, array_filter(['bytes' => $bytes], fn ($v) => $v !== null));

            return;
        }

        $name = $service;
        $found = null;
        foreach ($machine->inventory['services'] ?? [] as $candidate) {
            if (is_array($candidate) && ($candidate['key'] ?? null) === $service && is_string($candidate['name'] ?? null)) {
                $name = $candidate['name'];
                $found = $candidate;
                break;
            }
        }

        if ($kind === 'deploy' && preg_match('#/api/deploy-sources/(\w+)\.git$#', (string) ($job['repo'] ?? ''), $m) === 1
            && is_string($file = DeploySource::query()->where('token', $m[1])->value('filename'))) {
            $meta['upload'] = $file;
        }
        if ($kind === 'service_clone') {
            $meta += array_filter(['as' => $job['name'] ?? null, 'data' => (bool) ($job['copy_data'] ?? false)], fn ($v) => $v !== null);
        }
        if ($kind === 'rollback') {
            $meta['commit'] = substr((string) ($job['release'] ?? ''), 0, 7);
            $meta['data'] = ($job['restore'] ?? []) !== [];
        }
        if ($kind === 'release') {
            $meta['commit'] = substr((string) ($job['commit'] ?? ''), 0, 7);
        }
        if ($kind === 'image_update' && is_string($found['details']['image'] ?? null)) {
            $meta['image'] = $found['details']['image'];
        }
        if ($kind === 'service_exec') {
            $meta['command'] = mb_substr((string) ($job['command'] ?? ''), 0, 500);
        }
        if ($kind === 'service_remove' && ($job['delete_data'] ?? false)) {
            $meta['deleted_data'] = true;
        }
        if ($kind === 'service_remove' && $found !== null && ($found['origin'] ?? null) !== 'created') {
            $meta['adopted'] = true;
        }

        Activity::record($machine->workspace_id, $action, $name, $machine, $user, $meta);
    }

    /** @return array{kind: string, name: string, id: string} */
    /** @return array<string, string> */
    private static function actor(User $user, ?int $viewAs): array
    {
        $from = AuditContext::via();
        $workflow = ($from['via'] ?? null) === 'workflow';

        return array_filter([
            'kind' => 'user',
            'name' => $viewAs === null ? $user->email : AuditContext::SUPPORT,
            'id' => (string) $user->id,
            'via' => self::text($from['via'] ?? null),
            'client' => self::text($workflow ? ($from['workflow'] ?? null) : ($from['client'] ?? null)),
            'tool' => self::text($from['tool'] ?? null),
            'call' => self::text($workflow && isset($from['run']) ? 'run-'.$from['run'] : ($from['call'] ?? null)),
        ], fn (?string $value) => $value !== null && $value !== '');
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) ? mb_substr((string) $value, 0, 120) : null;
    }

    private static function callId(): ?string
    {
        $from = AuditContext::via();

        return in_array($from['via'] ?? null, ['mcp', 'api'], true) && is_string($from['call'] ?? null) ? $from['call'] : null;
    }

    /**
     * Stops waiting on a queued or running job: it's marked cancelled here,
     * and a job the machine has is cancelled there too (every daemon takes
     * cancel_job). If the machine finishes it anyway, that's still recorded.
     */
    public function stopWaiting(DaemonJob $job): void
    {
        $held = $job->held;
        $sent = false;
        if (! $held && $job->machine->uid !== null) {
            try {
                $this->gateway->control($job->machine, ['type' => 'cancel_job', 'job_id' => $job->id]);
                $sent = true;
            } catch (RuntimeException) {
                // Offline, or no gateway: the panel stops waiting all the same.
            }
        }
        $job->forceFill([
            'state' => 'cancelled',
            'held' => false,
            'error' => $held
                ? ['phase' => 'panel', 'message' => 'Cancelled before it was sent to the machine.']
                : ['phase' => 'panel', 'message' => $sent ? DaemonJob::STOPPED : DaemonJob::STOPPED_WAITING, 'stopped' => true],
            'finished_at' => now(),
        ])->save();
        if (! $held && in_array($job->kind, DaemonJob::LONG_KINDS, true) && is_string($job->service)) {
            app(DeployOnPush::class)->release($job->machine, $job->service);
        }
    }

    public function retry(DaemonJob $job, User $user): DaemonJob
    {
        $command = $job->command ?? throw new RuntimeException('This deploy can’t be retried.');
        // A handoff's one-off step only runs as part of the handoff, which checks Traefik first. Here, so a workflow's redeploy
        // and any other caller are refused too.
        self::refuseHandoffStep($job->service, false);
        if (($reason = self::needsPlan($job->machine, $job->kind)) !== null) {
            throw new RuntimeException($reason);
        }
        $session = AuditContext::viewAsSession($user);
        $command['actor'] = self::actor($user, $session);

        $record = DaemonJob::query()->create([
            'id' => (string) Str::uuid(),
            'machine_id' => $job->machine_id,
            'user_id' => $user->id,
            'impersonation_session_id' => $session,
            'kind' => $job->kind,
            'command' => $command,
            'service' => $job->service,
            'state' => 'queued',
            'log' => [],
            'mcp_call_id' => self::callId(),
        ]);

        $this->send($job->machine, $record, $command);
        $this->recordActivity($job->machine, $user, $job->kind, $command['job'] ?? [], $job->service, ['retry' => true]);

        return $record;
    }

    private const array MAPS = ['files', 'env'];

    /**
     * @param  array<string, mixed>  $command
     * @return array<string, mixed>
     */
    private static function withMaps(array $command): array
    {
        foreach (self::MAPS as $field) {
            if (isset($command['job'][$field]) && is_array($command['job'][$field])) {
                $command['job'][$field] = (object) $command['job'][$field];
            }
        }

        return $command;
    }

    // Added as the job is sent, never stored: the database must never hold the token.
    /**
     * @param  array<string, mixed>  $command
     * @return array<string, mixed>
     */
    private function withRepoToken(Machine $machine, array $command): array
    {
        $repo = $command['job']['repo'] ?? null;
        if (! in_array($command['job']['type'] ?? null, ['deploy', 'repo_inspect'], true) || ! is_string($repo)) {
            return $command;
        }
        if (! preg_match('#^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#', $repo, $m)) {
            // Only ever for an address on the account's own GitLab, so the token can't be sent anywhere else.
            $gitlab = app(GitLabRepositories::class)->find($machine->workspace, $repo);
            if ($gitlab !== null && self::canFetchPrivate($machine)) {
                $command['job']['repo_token'] = $gitlab[0]->credential('token');
            }

            return $command;
        }

        $token = app(GitHubApp::class)->tokenFor($machine->workspace, $m[1], $m[2]);
        if ($token === null) {
            return $command;
        }
        if (! self::canFetchPrivate($machine)) {
            throw new RuntimeException("{$machine->name}’s daemon is too old to deploy private repositories. Update it with “sudo serverosd update”, then deploy again.");
        }
        $command['job']['repo_token'] = $token;

        return $command;
    }

    // Added as the job is sent, never stored, like the repository token: the
    // workspace's registry logins, for a deploy that pulls private images.
    /**
     * @param  array<string, mixed>  $command
     * @return array<string, mixed>
     */
    private function withRegistryLogins(Machine $machine, array $command): array
    {
        if (! in_array($command['job']['type'] ?? null, ['deploy', 'image_update'], true) || ! self::canUseRegistryLogins($machine)) {
            return $command;
        }
        $logins = $machine->workspace->containerRegistries()->orderBy('host')->get()
            ->map(fn (ContainerRegistry $registry) => ['host' => $registry->host, 'username' => $registry->username, 'password' => $registry->password])
            ->values()
            ->all();
        if ($logins !== []) {
            $command['job']['registries'] = $logins;
        }

        return $command;
    }

    public static function canFetchPrivate(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.repo_token_since'));
    }

    public static function canInspect(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.inspect_since'));
    }

    public static function canSkipLogs(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.log_skip_since'));
    }

    public static function canRunTunnel(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.tunnel_since'));
    }

    // From this version a stack runs from a folder that outlives the deploy, so a repository's ./paths keep working.
    public static function canBuildFromFolder(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.base_dir_since'));
    }

    public static function canResolveRef(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.resolve_ref_since'));
    }

    public static function canLimitResources(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.resource_limits_since'));
    }

    /**
     * Whether the daemon builds with Railpack, runs prebuilt images, and
     * reads build settings, volumes, release and post-deploy commands, the
     * shared network and health start periods, installs Docker, and reads
     * a repository on any git host (repo_inspect).
     */
    public static function canDeployBuild(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.deploy_build_since'));
    }

    public static function canUseRegistryLogins(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.registry_logins_since'));
    }

    public static function canComposeFromRepo(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.compose_repo_since'));
    }

    public static function canFollowPolicy(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.policy_since'));
    }

    public static function canMaskIps(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.log_ip_masking_since'));
    }

    public static function canRemoveSystemd(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.systemd_remove_since'));
    }

    public static function canProjectData(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.project_data_since'));
    }

    public static function canExecEnv(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.exec_env_since'));
    }

    public static function canClone(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.clone_since'));
    }

    public static function canInstallVersions(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.package_versions_since'));
    }

    public static function canAddPackages(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.package_add_since'));
    }

    public static function canQueryHostDatabases(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.host_database_since'));
    }

    public function rescan(Machine $machine, User $user): ?DaemonJob
    {
        if ($this->unavailable($machine) !== null) {
            return null;
        }

        $running = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'discover')
            ->whereIn('state', ['queued', 'running'])
            ->where('created_at', '>', now()->subMinutes(2))
            ->latest()
            ->first();

        try {
            return $running ?? $this->queue($machine, $user, 'discover', ['type' => 'discover'], null, 120);
        } catch (RuntimeException) {
            return null;
        }
    }

    public static function canChooseProxy(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.proxy_choice_since'));
    }

    /** Whether a deploy can leave routing to a proxy or tunnel already on the machine. */
    public static function canUseExternalProxy(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.external_proxy_since'));
    }

    public static function canChooseHttps(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.https_choice_since'));
    }

    public static function canSetSiteOptions(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.site_options_since'));
    }

    public static function canCollectTraffic(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.traffic_since'));
    }

    /** Whether the daemon counts the sites in the machine's own web server configs too. */
    public static function canCountExistingSites(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.existing_sites_traffic_since'));
    }

    /**
     * Whether the daemon counts every site the machine serves (Caddy,
     * Traefik, servers in containers), lists the ones that write no log,
     * and starts or stops a log for one on request.
     */
    public static function canCountAnySite(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.any_site_traffic_since'));
    }

    public static function canWildcard(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.wildcard_domains_since'));
    }

    public static function canScanDisk(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.disk_usage_since'));
    }

    /** Whether the daemon lists, cleans up and updates container images, and reads their packages. */
    public static function canManageImages(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.images_since'));
    }

    public static function inspectReleased(): bool
    {
        $latest = DaemonRelease::latest('stable', 'amd64')?->version;

        return $latest !== null && DaemonRelease::compare($latest, (string) config('daemon.inspect_since')) >= 0;
    }

    private static function atLeast(Machine $machine, string $since): bool
    {
        $version = ltrim((string) $machine->daemon_version, 'v');
        if (str_ends_with($version, '-local')) {
            return true;
        }

        return preg_match('/^\d+\.\d+\.\d+/', $version) === 1
            && DaemonRelease::compare($version, $since) >= 0;
    }

    /**
     * @param  array<string, mixed>  $command
     * @param  array<string, string>  $secretEnv
     */
    private function send(Machine $machine, DaemonJob $record, array $command, array $secretEnv = []): void
    {
        if ($secretEnv !== []) {
            $command['job']['env'] = [...(array) ($command['job']['env'] ?? []), ...$secretEnv];
        }

        try {
            // Asked of every job however it's sent (queued, retried, or released after waiting), so none can take a switched app away from its domains.
            if (($refused = DokploySwitch::refusal($machine, $record->kind, is_array($command['job'] ?? null) ? $command['job'] : [])) !== null) {
                throw new RuntimeException($refused);
            }
            $this->gateway->dispatch($machine, $record->id, $this->withRegistryLogins($machine, $this->withRepoToken($machine, self::withMaps($command))));
        } catch (RuntimeException $e) {
            $record->forceFill([
                'state' => 'refused',
                'error' => ['phase' => 'queue', 'message' => $e->getMessage()],
                'finished_at' => now(),
            ])->save();

            throw $e;
        }
    }
}
