<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Enums\Feature;
use App\Models\Activity;
use App\Models\AppLoadBalancer;
use App\Models\AppRemote;
use App\Models\Machine;
use App\Models\ProjectMachine;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\DeployRequest;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Machines\CloudflareTunnel;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Orchestrates load balancing for a scaled app across all built-in drivers
 * (entry proxy, Cloudflare LB / free proxied multi-origin DNS, dedicated edge
 * proxies, cloud provider LBs, external/BYO) and any extension drivers.
 */
final class AppLoadBalancing
{
    public function __construct(
        private readonly LoadBalancerProviders $providers,
    ) {}

    /**
     * Saved load balancer setting for an app (machines.app_settings[<app>].scaling.lb).
     *
     * @return array{driver: string, steering: string, sessionAffinity: string, tlsMode: string, edgeNodes: list<int>, integrationId: int|null, region: string|null, protocol: string, forceDnsFallback: bool}
     */
    public static function setting(Machine $entry, string $app): array
    {
        $lb = $entry->app_settings[$app]['scaling']['lb'] ?? [];
        $lb = is_array($lb) ? $lb : [];
        $driver = is_string($lb['driver'] ?? null) && $lb['driver'] !== '' ? $lb['driver'] : EntryProxyDriver::KEY;

        return [
            'driver' => $driver,
            'steering' => is_string($lb['steering'] ?? null) && in_array($lb['steering'], CloudflareLoadBalancerDriver::STEERING_POLICIES, true) ? $lb['steering'] : 'off',
            'sessionAffinity' => is_string($lb['session_affinity'] ?? null) && in_array($lb['session_affinity'], CloudflareLoadBalancerDriver::SESSION_AFFINITIES, true) ? $lb['session_affinity'] : 'none',
            'tlsMode' => is_string($lb['tls_mode'] ?? null) && in_array($lb['tls_mode'], CloudflareLoadBalancerDriver::TLS_MODES, true) ? $lb['tls_mode'] : 'dns01',
            'edgeNodes' => array_values(array_unique(array_filter(is_array($lb['edge_nodes'] ?? null) ? $lb['edge_nodes'] : [], 'is_int'))),
            'integrationId' => is_int($lb['integration_id'] ?? null) ? $lb['integration_id'] : null,
            'region' => is_string($lb['region'] ?? null) && trim($lb['region']) !== '' ? trim($lb['region']) : null,
            'protocol' => in_array($lb['protocol'] ?? null, ['http', 'tcp'], true) ? (string) $lb['protocol'] : 'http',
            'forceDnsFallback' => (bool) ($lb['force_dns_fallback'] ?? false),
        ];
    }

    /** Whether the app's configured load balancer requires secondary nodes to serve domains directly. */
    public static function usesMultiEntry(Machine $entry, string $app): bool
    {
        $driver = app(LoadBalancerProviders::class)->get(self::setting($entry, $app)['driver']);

        return $driver?->needsMultiEntry() ?? false;
    }

    /**
     * Builds the current live origin list for an app: its entry machine plus
     * every serving remote node, with normalized replica weights, public IPs,
     * Cloudflare Tunnel targets, and WireGuard addresses/ports.
     *
     * @return list<LoadBalancerOrigin>
     */
    public function origins(Machine $entry, string $app): array
    {
        $project = AppNodes::project($entry, $app);
        $wgByMachine = $project === null
            ? collect()
            : ProjectMachine::query()->where('project_id', $project->id)->where('state', 'up')->with('project')->get()
                ->mapWithKeys(fn (ProjectMachine $member) => [$member->machine_id => $member->address()]);

        $entryCopies = max(0, AppScaling::running($entry, $app));
        $remoteRows = AppNodes::rows($entry, $app)
            ->filter(fn (AppRemote $row) => $row->replicas > 0 && ! in_array($row->state, ['failed', 'lost', 'removing', 'stopping', 'evicting'], true));

        $totalReplicas = max(1, $entryCopies + (int) $remoteRows->sum('replicas'));
        $origins = [];

        if ($entryCopies > 0) {
            $origins[] = $this->makeOrigin(
                machine: $entry,
                replicas: $entryCopies,
                totalReplicas: $totalReplicas,
                wireguardIp: is_string($wgByMachine->get($entry->id)) ? (string) $wgByMachine->get($entry->id) : null,
                ports: [],
                isEntry: true,
                healthy: $entry->isReporting(),
            );
        }

        foreach ($remoteRows as $row) {
            $node = $row->node;
            $origins[] = $this->makeOrigin(
                machine: $node,
                replicas: (int) $row->replicas,
                totalReplicas: $totalReplicas,
                wireguardIp: is_string($wgByMachine->get($node->id)) ? (string) $wgByMachine->get($node->id) : null,
                ports: $row->serving(),
                isEntry: false,
                healthy: $node->isReporting(),
            );
        }

        return $origins;
    }

    /**
     * Validates and saves load balancer configuration (including optional
     * encrypted Origin CA cert/key), then syncs the chosen driver.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function save(Machine $entry, string $app, array $input, User $user): AppLoadBalancer
    {
        if (! $entry->workspace->hasFeature(Feature::LoadBalancing)) {
            throw ValidationException::withMessages(['lb' => __('Load balancing isn’t enabled on this workspace.')]);
        }

        $driverKeys = $this->providers->keys();
        $data = Validator::make($input, [
            'driver' => ['required', 'string', Rule::in($driverKeys)],
            'steering' => ['sometimes', 'nullable', 'string', Rule::in(CloudflareLoadBalancerDriver::STEERING_POLICIES)],
            'session_affinity' => ['sometimes', 'nullable', 'string', Rule::in(CloudflareLoadBalancerDriver::SESSION_AFFINITIES)],
            'tls_mode' => ['sometimes', 'nullable', 'string', Rule::in(CloudflareLoadBalancerDriver::TLS_MODES)],
            'edge_nodes' => ['sometimes', 'nullable', 'array', 'max:'.AppScaling::MAX],
            'edge_nodes.*' => ['integer'],
            'integration_id' => ['sometimes', 'nullable', 'integer'],
            'region' => ['sometimes', 'nullable', 'string', 'max:80'],
            'protocol' => ['sometimes', 'nullable', 'string', Rule::in(['http', 'tcp'])],
            'force_dns_fallback' => ['sometimes', 'boolean'],
            'origin_ca_cert' => ['sometimes', 'nullable', 'string', 'max:32768'],
            'origin_ca_key' => ['sometimes', 'nullable', 'string', 'max:32768'],
            'clear_origin_ca' => ['sometimes', 'boolean'],
        ])->validate();

        $driver = $this->providers->get((string) $data['driver']);
        if ($driver === null) {
            throw ValidationException::withMessages(['driver' => __('That load balancer isn’t available.')]);
        }

        $avail = $driver->available($entry, $app);
        if (! $avail['usable']) {
            throw ValidationException::withMessages(['driver' => $avail['reason'] ?? __('This load balancer can’t be used for this app right now.')]);
        }

        // Validate Origin CA PEM format when provided.
        $cert = is_string($data['origin_ca_cert'] ?? null) ? trim($data['origin_ca_cert']) : null;
        $key = is_string($data['origin_ca_key'] ?? null) ? trim($data['origin_ca_key']) : null;
        if (($cert !== null && $cert !== '') !== ($key !== null && $key !== '')) {
            throw ValidationException::withMessages(['origin_ca_cert' => __('Provide both the Origin CA certificate and its private key.')]);
        }
        if ($cert !== null && $cert !== '' && (! str_contains($cert, 'BEGIN CERTIFICATE') || ! str_contains((string) $key, 'BEGIN '))) {
            throw ValidationException::withMessages(['origin_ca_cert' => __('Paste PEM-encoded certificate and private key blocks.')]);
        }

        $existing = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();
        if ($existing !== null && $existing->driver !== $driver->key()) {
            $this->teardownRow($existing, $entry, $app, $user);
        }

        $lbSetting = array_filter([
            'driver' => $driver->key(),
            'steering' => $data['steering'] ?? null,
            'session_affinity' => $data['session_affinity'] ?? null,
            'tls_mode' => $data['tls_mode'] ?? null,
            'edge_nodes' => isset($data['edge_nodes']) ? array_values(array_unique(array_map('intval', $data['edge_nodes']))) : null,
            'integration_id' => isset($data['integration_id']) ? (int) $data['integration_id'] : null,
            'region' => isset($data['region']) && trim((string) $data['region']) !== '' ? trim((string) $data['region']) : null,
            'protocol' => $data['protocol'] ?? null,
            'force_dns_fallback' => ! empty($data['force_dns_fallback']) ? true : null,
        ], fn ($v) => $v !== null);

        AppScaling::changeSettings($entry, $app, function (array $settings) use ($lbSetting) {
            $scaling = is_array($settings['scaling'] ?? null) ? $settings['scaling'] : [];
            $scaling['lb'] = $lbSetting;
            $settings['scaling'] = $scaling;

            return $settings;
        });

        $row = AppLoadBalancer::query()->firstOrNew(['machine_id' => $entry->id, 'service' => $app]);
        $secrets = is_array($row->secrets) ? $row->secrets : [];
        if (! empty($data['clear_origin_ca'])) {
            unset($secrets['origin_ca_cert'], $secrets['origin_ca_key']);
        } elseif ($cert !== null && $cert !== '' && $key !== null && $key !== '') {
            $secrets['origin_ca_cert'] = $cert;
            $secrets['origin_ca_key'] = $key;
        }
        $row->forceFill([
            'driver' => $driver->key(),
            'config' => [...(is_array($row->config) ? $row->config : []), ...$lbSetting],
            'secrets' => $secrets === [] ? null : $secrets,
        ])->save();

        $synced = $this->sync($entry, $app, $user);

        Activity::record($entry->workspace, 'app.load_balancer', $app, $entry, $user, [
            'driver' => $driver->key(),
            'mode' => $synced->mode,
            'state' => $synced->state,
        ]);

        return $synced;
    }

    /**
     * Reconciles the app's configured load balancer with its current origins.
     * Safe to call after any scale, rollout, node eviction, or recovery.
     */
    public function sync(Machine $entry, string $app, ?User $user = null): AppLoadBalancer
    {
        $lock = Cache::lock('app-lb:'.$entry->id.':'.$app, 60);
        try {
            return $lock->block(15, fn () => $this->syncNow($entry, $app, $user));
        } catch (LockTimeoutException) {
            return AppLoadBalancer::query()->firstOrNew(['machine_id' => $entry->id, 'service' => $app, 'driver' => self::setting($entry, $app)['driver']]);
        }
    }

    /** Syncs only when the app has a non-default load balancer configured. */
    public function syncIfActive(Machine $entry, string $app, ?User $user = null): void
    {
        $setting = self::setting($entry, $app);
        if ($setting['driver'] === EntryProxyDriver::KEY && ! AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->exists()) {
            return;
        }
        try {
            $this->sync($entry, $app, $user);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Tears down external load balancer resources and removes the tracking row. */
    public function remove(Machine $entry, string $app, ?User $user = null): void
    {
        $row = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();
        if ($row === null) {
            return;
        }
        $this->teardownRow($row, $entry, $app, $user);
        $row->delete();
    }

    /**
     * Builds transient TLS material for multi-entry / edge proxy daemon jobs.
     * Secrets always go in `secretEnv` (never stored in daemon_jobs.command).
     *
     * @return array{job: array<string, mixed>, secretEnv: array<string, string>}
     */
    public static function originTlsPayload(AppLoadBalancer $lb, Machine $entry, string $app): array
    {
        $config = $lb->config ?? [];
        $tlsMode = is_string($config['tls_mode'] ?? null) ? $config['tls_mode'] : 'dns01';

        if ($tlsMode === 'origin_ca' && $lb->hasOriginCa()) {
            $secrets = $lb->secrets ?? [];

            return [
                'job' => ['tls_mode' => 'origin_ca'],
                'secretEnv' => [
                    'SERVEROS_ORIGIN_CERT' => (string) ($secrets['origin_ca_cert'] ?? ''),
                    'SERVEROS_ORIGIN_KEY' => (string) ($secrets['origin_ca_key'] ?? ''),
                ],
            ];
        }

        if ($tlsMode === 'tunnel') {
            return ['job' => ['tls_mode' => 'tunnel'], 'secretEnv' => []];
        }

        // Default: ACME DNS-01 using the workspace's connected Cloudflare Bearer token (if matched).
        $spec = AppDeploys::spec($entry, $app) ?? [];
        $domains = DeployRequest::plainDomains(array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')));
        if ($domains !== []) {
            $dns = app(CloudflareDns::class);
            $match = $dns->zoneFor($entry->workspace_id, $domains[0]);
            if ($match !== null) {
                $token = $match['integration']->credential('token');
                if ($token !== '') {
                    return [
                        'job' => ['tls_mode' => 'dns01', 'dns_provider' => 'cloudflare'],
                        'secretEnv' => ['CLOUDFLARE_API_TOKEN' => $token],
                    ];
                }
            }
        }

        return ['job' => ['tls_mode' => 'auto'], 'secretEnv' => []];
    }

    /**
     * Scaling tab props for load balancing: active state, all drivers with
     * availability, live origins, and driver-specific metadata (never secrets).
     *
     * @return array<string, mixed>
     */
    public function props(Machine $entry, string $app): array
    {
        $setting = self::setting($entry, $app);
        $origins = $this->origins($entry, $app);
        $row = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();

        $drivers = [];
        foreach ($this->providers->all() as $driver) {
            $avail = $driver->available($entry, $app);
            $drivers[] = [
                'key' => $driver->key(),
                'name' => $driver->name(),
                'description' => $driver->description(),
                'needsMultiEntry' => $driver->needsMultiEntry(),
                'usable' => $avail['usable'],
                'reason' => $avail['reason'],
                'details' => $avail['details'],
            ];
        }

        $activeDriver = $this->providers->get($setting['driver']);
        $activeRow = $row ?? new AppLoadBalancer(['driver' => $setting['driver'], 'config' => []]);
        $extra = $activeDriver !== null ? $activeDriver->props($activeRow, $entry, $app, $origins) : [];

        // Recommend Cloudflare automatically when its zone matches, otherwise entry_proxy.
        $cfAvailable = collect($drivers)->firstWhere('key', CloudflareLoadBalancerDriver::KEY)['usable'] ?? false;

        return [
            'enabled' => $entry->workspace->hasFeature(Feature::LoadBalancing),
            'recommended' => $cfAvailable ? CloudflareLoadBalancerDriver::KEY : EntryProxyDriver::KEY,
            'setting' => $setting,
            'state' => $row !== null ? $row->state : AppLoadBalancer::IDLE,
            'mode' => $row?->mode,
            'address' => $row?->address,
            'hostname' => $row?->hostname,
            'error' => $row?->error,
            'syncedAt' => $row?->synced_at?->toIso8601String(),
            'hasOriginCa' => $row?->hasOriginCa() ?? false,
            'origins' => array_map(fn (LoadBalancerOrigin $o) => $o->toArray(), $origins),
            'drivers' => $drivers,
            'details' => $extra,
        ];
    }

    private function syncNow(Machine $entry, string $app, ?User $user): AppLoadBalancer
    {
        $setting = self::setting($entry, $app);
        $driver = $this->providers->get($setting['driver']) ?? app(EntryProxyDriver::class);
        $origins = $this->origins($entry, $app);

        $row = AppLoadBalancer::query()->firstOrNew(['machine_id' => $entry->id, 'service' => $app]);
        $row->forceFill([
            'driver' => $driver->key(),
            'state' => AppLoadBalancer::SYNCING,
            'config' => [
                ...(is_array($row->config) ? $row->config : []),
                'steering' => $setting['steering'],
                'session_affinity' => $setting['sessionAffinity'],
                'tls_mode' => $setting['tlsMode'],
                'edge_nodes' => $setting['edgeNodes'],
                'integration_id' => $setting['integrationId'],
                'region' => $setting['region'],
                'protocol' => $setting['protocol'],
                'force_dns_fallback' => $setting['forceDnsFallback'],
            ],
        ])->save();

        // When a driver sends public traffic directly to secondary machines, ensure
        // their reverse proxies are configured to serve the app's domains + TLS.
        if ($driver->needsMultiEntry()) {
            $this->syncMultiEntryNodes($row, $entry, $app, $user);
        }

        $result = $driver->sync($row, $entry, $app, $origins, $user);

        $row->forceFill([
            'mode' => $result->mode,
            'integration_id' => $result->integrationId,
            'external_id' => $result->externalId,
            'pool_id' => $result->poolId,
            'monitor_id' => $result->monitorId,
            'region' => $result->region,
            'hostname' => $result->hostname,
            'address' => $result->address,
            'origins' => array_map(fn (LoadBalancerOrigin $o) => $o->toArray(), $origins),
            'config' => $result->config !== [] ? $result->config : $row->config,
            'state' => $result->state,
            'error' => $result->error !== null ? mb_substr($result->error, 0, 500) : null,
            'synced_at' => now(),
        ])->save();

        return $row;
    }

    /**
     * Configures secondary machines running copies of the app to also serve its
     * domains over HTTPS/HTTP directly (using DNS-01, Origin CA, or Tunnel TLS).
     */
    private function syncMultiEntryNodes(AppLoadBalancer $row, Machine $entry, string $app, ?User $user): void
    {
        $actor = $user ?? $entry->workspace?->owner;
        if ($actor === null) {
            return;
        }
        $spec = AppDeploys::spec($entry, $app) ?? [];
        $domains = DeployRequest::plainDomains(array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')));
        if ($domains === []) {
            return;
        }
        $tls = self::originTlsPayload($row, $entry, $app);
        $queue = app(DaemonJobQueue::class);

        foreach (AppNodes::rows($entry, $app) as $remote) {
            $node = $remote->node;
            if ($remote->state !== 'serving' || $remote->replicas < 1 || ! $node->isReporting() || ! DaemonJobQueue::canRunMultiEntry($node)) {
                continue;
            }
            if ($queue->unavailable($node, 'upstreams') !== null) {
                continue;
            }
            $localUpstreams = array_map(fn (int $port) => '127.0.0.1:'.$port, $remote->serving());
            if ($localUpstreams === []) {
                continue;
            }
            try {
                $queue->queue($node, $actor, 'upstreams', [
                    'type' => 'upstreams',
                    'service' => $app,
                    'edge' => true,
                    'domains' => $domains,
                    'remote' => $localUpstreams,
                    'health' => $spec['health'] ?? null,
                    ...$tls['job'],
                ], $app, 180, trigger: AppNodes::TRIGGER, audit: false, secretEnv: $tls['secretEnv']);
            } catch (RuntimeException $e) {
                report($e);
            }
        }
    }

    private function teardownRow(AppLoadBalancer $row, Machine $entry, string $app, ?User $user): void
    {
        $driver = $this->providers->get($row->driver);
        if ($driver === null) {
            return;
        }
        try {
            $driver->remove($row, $entry, $app, $user);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param  list<int>  $ports */
    private function makeOrigin(Machine $machine, int $replicas, int $totalReplicas, ?string $wireguardIp, array $ports, bool $isEntry, bool $healthy): LoadBalancerOrigin
    {
        $tunnel = CloudflareTunnel::active($machine) ? CloudflareTunnel::target($machine) : null;
        $target = CloudflareDns::target($machine);
        $publicIp = $target !== null && $target[0] !== 'CNAME' ? $target[1] : null;
        $weight = round($replicas / max(1, $totalReplicas), 4);

        return new LoadBalancerOrigin(
            machineId: $machine->id,
            machineName: $machine->name,
            address: $publicIp,
            port: 443,
            replicas: $replicas,
            weight: $weight,
            tunnelTarget: $tunnel,
            wireguardIp: $wireguardIp,
            ports: $ports,
            isEntry: $isEntry,
            healthy: $healthy,
        );
    }
}
