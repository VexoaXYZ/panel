<?php

namespace App\Support\Deploys;

use App\Enums\Feature;
use App\Models\Activity;
use App\Models\AppElasticNode;
use App\Models\AppRemote;
use App\Models\DaemonEnrolment;
use App\Models\Integration;
use App\Models\IntegrationServer;
use App\Models\Machine;
use App\Models\ProjectMachine;
use App\Models\ProjectNode;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use App\Support\Integrations\Capability;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Servers\ManagesServers;
use App\Support\Integrations\Servers\NewServer;
use App\Support\Integrations\Servers\ServerImage;
use App\Support\Integrations\Servers\ServerLocation;
use App\Support\Integrations\Servers\ServerOperations;
use App\Support\Integrations\Servers\ServerType;
use App\Support\Projects\ProjectNetwork;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Elastic cloud-server auto-provisioning for an app's scaling pool.
 *
 * When existing machines run out of memory for more copies (or when a warm
 * standby pool is configured via min_nodes), this spins up cloud servers on
 * the workspace's connected Hetzner, DigitalOcean, Vultr, or AWS account using
 * ServerOperations, enrols them into the app's project WireGuard network once
 * their daemon connects, and safely drains and deletes them once idle.
 */
final class ElasticNodes
{
    public const int MAX_NODES = 20;

    public const int DEFAULT_MAX_NODES = 3;

    public const int DEFAULT_IDLE_MINUTES = 15;

    public const int MIN_IDLE_MINUTES = 5;

    public const int MAX_IDLE_MINUTES = 1440;

    public const int PROVISION_TIMEOUT_MINUTES = 45;

    public function __construct(
        private readonly ServerOperations $operations,
        private readonly ProjectNetwork $network,
        private readonly AppNodes $nodes,
        private readonly AppLoadBalancing $loadBalancing,
    ) {}

    /** Whether the reconcile() pass under way gave up on a worker. */
    private bool $cleanedUp = false;

    /**
     * Normalized elastic cloud-worker settings for an app.
     *
     * @return array{enabled: bool, integrationId: int|null, location: string|null, serverType: string|null, image: string|null, minNodes: int, maxNodes: int, idleMinutes: int, hourlyCap: float|null}
     */
    public static function setting(Machine $entry, string $app): array
    {
        $raw = $entry->app_settings[$app]['scaling']['elastic'] ?? [];
        $raw = is_array($raw) ? $raw : [];

        $max = is_int($raw['max_nodes'] ?? null) ? max(1, min(self::MAX_NODES, $raw['max_nodes'])) : self::DEFAULT_MAX_NODES;
        $min = is_int($raw['min_nodes'] ?? null) ? max(0, min($max, $raw['min_nodes'])) : 0;
        $idle = is_int($raw['idle_minutes'] ?? null) ? max(self::MIN_IDLE_MINUTES, min(self::MAX_IDLE_MINUTES, $raw['idle_minutes'])) : self::DEFAULT_IDLE_MINUTES;

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'integrationId' => is_int($raw['integration_id'] ?? null) ? $raw['integration_id'] : null,
            'location' => is_string($raw['location'] ?? null) && trim($raw['location']) !== '' ? trim($raw['location']) : null,
            'serverType' => is_string($raw['server_type'] ?? null) && trim($raw['server_type']) !== '' ? trim($raw['server_type']) : null,
            'image' => is_string($raw['image'] ?? null) && trim($raw['image']) !== '' ? trim($raw['image']) : null,
            'minNodes' => $min,
            'maxNodes' => $max,
            'idleMinutes' => $idle,
            'hourlyCap' => is_numeric($raw['hourly_cap'] ?? null) && (float) $raw['hourly_cap'] > 0 ? round((float) $raw['hourly_cap'], 4) : null,
        ];
    }

    /** Why a worker is made when a person asked for it. */
    private const array BY_HAND = ['manual', 'mcp'];

    /** How many workers in a row may fail to come up before automatic ones stop. */
    public const int FAILURES_BEFORE_PAUSE = 3;

    /**
     * Whether making workers automatically has stopped: the last
     * FAILURES_BEFORE_PAUSE workers that came to anything all failed, none
     * of them ready, since someone last made one by hand or saved the
     * settings. Counted by worker, not by time: one that never joins only
     * fails 45 minutes after it was made, so failures never bunch up.
     */
    public static function paused(Machine $entry, string $app): bool
    {
        $after = $entry->app_settings[$app]['scaling']['elastic']['resumed_after'] ?? null;
        $settled = AppElasticNode::query()
            ->where('machine_id', $entry->id)
            ->where('service', $app)
            ->when(is_int($after), fn ($q) => $q->where('id', '>', $after))
            ->where(fn ($q) => $q->whereNotNull('failed_at')->orWhereNotNull('ready_at'))
            ->orderByDesc('id')
            ->limit(self::FAILURES_BEFORE_PAUSE)
            ->get(['id', 'failed_at', 'ready_at']);

        return $settled->count() >= self::FAILURES_BEFORE_PAUSE
            && $settled->every(fn (AppElasticNode $row) => $row->ready_at === null);
    }

    /**
     * Starts counting failures again (paused()): only workers after
     * `$after`, by id, count, so no clock is involved.
     */
    private static function resume(Machine $entry, string $app, int $after): void
    {
        AppScaling::changeSettings($entry, $app, function (array $settings) use ($after) {
            if (is_array($settings['scaling']['elastic'] ?? null)) {
                $settings['scaling']['elastic']['resumed_after'] = $after;
            }

            return $settings;
        });
    }

    /** The newest worker of the app's, by id, or 0. */
    private static function lastWorkerId(Machine $entry, string $app): int
    {
        return (int) AppElasticNode::query()->where('machine_id', $entry->id)->where('service', $app)->max('id');
    }

    public static function enabled(Machine $entry, string $app): bool
    {
        $setting = self::setting($entry, $app);

        return $setting['enabled']
            && $setting['integrationId'] !== null
            && $setting['location'] !== null
            && $setting['serverType'] !== null
            && $entry->workspace->hasFeature(Feature::ElasticScaling);
    }

    /**
     * Connected cloud accounts in the workspace that can create and delete servers.
     *
     * @return list<array{id: int, provider: string, providerName: string, label: string}>
     */
    public static function accounts(Machine $entry): array
    {
        $out = [];
        $integrations = Integration::query()
            ->where('workspace_id', $entry->workspace_id)
            ->where('status', Integration::CONNECTED)
            ->orderBy('label')
            ->get();

        foreach ($integrations as $integration) {
            $provider = $integration->provider();
            $caps = $provider->capabilities();
            if ($provider instanceof ManagesServers
                && in_array(Capability::CreateServers, $caps, true)
                && in_array(Capability::DeleteServers, $caps, true)) {
                $out[] = [
                    'id' => $integration->id,
                    'provider' => $provider->key(),
                    'providerName' => $provider->name(),
                    'label' => $integration->label,
                ];
            }
        }

        return $out;
    }

    /**
     * Provider server options (locations, types with pricing, and OS images)
     * for the elastic worker configuration form.
     *
     * @return array{locations: list<array{name: string, city: string, country: string}>, types: list<array{name: string, label: string, cores: int, memoryGb: float, diskGb: int, architecture: string, locations: list<string>, prices: array<string, array{monthly: float, hourly: float}>}>, images: list<array{id: string, name: string, architecture: string}>, currency: string}
     *
     * @throws IntegrationFailed
     */
    public function options(Integration $integration): array
    {
        $manager = CloudServers::manager($integration) ?? throw new IntegrationFailed(__('This account can’t make servers.'));
        $plans = $manager->plans($integration);

        return [
            'locations' => array_map(fn (ServerLocation $l) => [
                'name' => $l->name,
                'city' => $l->city,
                'country' => $l->country,
            ], $plans->locations),
            'types' => array_map(fn (ServerType $t) => [
                'name' => $t->name,
                'label' => $t->label,
                'cores' => $t->cores,
                'memoryGb' => $t->memoryGb,
                'diskGb' => $t->diskGb,
                'architecture' => $t->architecture,
                'locations' => $t->locations,
                'prices' => $t->prices,
            ], $plans->types),
            'images' => array_map(fn (ServerImage $i) => [
                'id' => $i->id,
                'name' => $i->label,
                'architecture' => $i->architecture,
            ], $plans->images),
            'currency' => $plans->currency,
        ];
    }

    /**
     * Validates and saves elastic cloud-worker settings for an app.
     *
     * @param  array<string, mixed>  $input
     * @return array{enabled: bool, integrationId: int|null, location: string|null, serverType: string|null, image: string|null, minNodes: int, maxNodes: int, idleMinutes: int, hourlyCap: float|null}
     *
     * @throws ValidationException
     */
    public function save(Machine $entry, string $app, array $input, User $user): array
    {
        if (! $entry->workspace->hasFeature(Feature::ElasticScaling)) {
            throw ValidationException::withMessages(['elastic' => __('Elastic cloud scaling isn’t enabled on this workspace.')]);
        }

        $data = Validator::make($input, [
            'enabled' => ['required', 'boolean'],
            'integration_id' => ['nullable', 'integer'],
            'location' => ['nullable', 'string', 'max:80'],
            'server_type' => ['nullable', 'string', 'max:80'],
            'image' => ['nullable', 'string', 'max:120'],
            'min_nodes' => ['sometimes', 'nullable', 'integer', 'between:0,'.self::MAX_NODES],
            'max_nodes' => ['sometimes', 'nullable', 'integer', 'between:1,'.self::MAX_NODES],
            'idle_minutes' => ['sometimes', 'nullable', 'integer', 'between:'.self::MIN_IDLE_MINUTES.','.self::MAX_IDLE_MINUTES],
            'hourly_cap' => ['sometimes', 'nullable', 'numeric', 'min:0.001', 'max:10000'],
        ])->validate();

        $enabled = (bool) $data['enabled'];
        $maxNodes = isset($data['max_nodes']) ? (int) $data['max_nodes'] : self::DEFAULT_MAX_NODES;
        $minNodes = isset($data['min_nodes']) ? (int) $data['min_nodes'] : 0;
        if ($minNodes > $maxNodes) {
            throw ValidationException::withMessages(['min_nodes' => __('Minimum cloud workers can’t exceed the maximum.')]);
        }
        $idleMinutes = isset($data['idle_minutes']) ? (int) $data['idle_minutes'] : self::DEFAULT_IDLE_MINUTES;
        $hourlyCap = isset($data['hourly_cap']) && $data['hourly_cap'] !== '' ? round((float) $data['hourly_cap'], 4) : null;
        $integrationId = isset($data['integration_id']) ? (int) $data['integration_id'] : null;
        $location = is_string($data['location'] ?? null) && trim($data['location']) !== '' ? trim($data['location']) : null;
        $serverType = is_string($data['server_type'] ?? null) && trim($data['server_type']) !== '' ? trim($data['server_type']) : null;
        $image = is_string($data['image'] ?? null) && trim($data['image']) !== '' ? trim($data['image']) : null;

        if ($enabled) {
            if (AppScaling::setting($entry, $app)['mode'] === 'off') {
                throw ValidationException::withMessages(['elastic' => __('Turn scaling on for :app first: cloud workers run its copies.', ['app' => $app])]);
            }
            if (! DaemonJobQueue::canScale($entry)) {
                throw ValidationException::withMessages(['elastic' => __(':machine’s daemon can’t run copies on cloud workers yet. It updates itself, or run “sudo serverosd update” on the server.', ['machine' => $entry->name])]);
            }
            if (AppNodes::project($entry, $app) === null) {
                throw ValidationException::withMessages(['elastic' => __('Cloud workers join the app’s project network. Add :app to a project first.', ['app' => $app])]);
            }
            if (! DaemonJobQueue::canRunElsewhere($entry)) {
                throw ValidationException::withMessages(['elastic' => __(':machine’s daemon is too old to share :app’s requests with cloud workers.', ['machine' => $entry->name, 'app' => $app])]);
            }
            if ($integrationId === null) {
                throw ValidationException::withMessages(['integration_id' => __('Pick a connected cloud account.')]);
            }
            $integration = Integration::query()
                ->where('workspace_id', $entry->workspace_id)
                ->where('status', Integration::CONNECTED)
                ->find($integrationId);
            if ($integration === null) {
                throw ValidationException::withMessages(['integration_id' => __('Pick a connected cloud account in this workspace.')]);
            }
            $provider = $integration->provider();
            $caps = $provider->capabilities();
            if (! $provider instanceof ManagesServers || ! in_array(Capability::CreateServers, $caps, true) || ! in_array(Capability::DeleteServers, $caps, true)) {
                throw ValidationException::withMessages(['integration_id' => __('This cloud account doesn’t support creating and deleting servers.')]);
            }
            if ($location === null) {
                throw ValidationException::withMessages(['location' => __('Pick a region for new cloud workers.')]);
            }
            if ($serverType === null) {
                throw ValidationException::withMessages(['server_type' => __('Pick a server size for new cloud workers.')]);
            }
            // As CloudServerController::store checks a server made by hand:
            // a worker made later would otherwise fail at the provider.
            $manager = CloudServers::manager($integration);
            try {
                $plans = $manager?->plans($integration);
            } catch (IntegrationFailed $e) {
                throw ValidationException::withMessages(['integration_id' => $e->getMessage()]);
            }
            if ($plans !== null) {
                $type = $plans->type($serverType);
                $chosenImage = $image === null ? null : $plans->image($image, $type?->architecture);
                $errors = array_filter([
                    'location' => $plans->location($location) === null ? __('Pick a location from the list.') : null,
                    'server_type' => $type === null || ! in_array($location, $type->locations, true) ? __('That server type can’t be made in this location. Pick another.') : null,
                    'image' => $image !== null && ($chosenImage === null || ($type !== null && $chosenImage->architecture !== $type->architecture)) ? __('That system doesn’t run on this server type. Pick another.') : null,
                ]);
                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }
            }
        }

        $lock = AppScaling::lock($entry, $app);
        try {
            $lock->block(AppScaling::$lockWait);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['elastic' => __(':app is being updated. Try again in a moment.', ['app' => $app])]);
        }

        try {
            // Merged under the machine row's lock: load balancer saves write
            // the same settings under a lock of their own.
            $elastic = array_filter([
                'enabled' => $enabled,
                'integration_id' => $integrationId,
                'location' => $location,
                'server_type' => $serverType,
                'image' => $image,
                'min_nodes' => $minNodes,
                'max_nodes' => $maxNodes,
                'idle_minutes' => $idleMinutes,
                'hourly_cap' => $hourlyCap,
                // Saving starts the failure count again (paused()).
                'resumed_after' => self::lastWorkerId($entry, $app),
            ], fn ($v) => $v !== null);
            AppScaling::changeSettings($entry, $app, function (array $settings) use ($elastic) {
                $settings['scaling'] = is_array($settings['scaling'] ?? null) ? $settings['scaling'] : ['mode' => 'off'];
                $settings['scaling']['elastic'] = $elastic;

                return $settings;
            });
        } finally {
            $lock->release();
        }

        Activity::record($entry->workspace, 'app.elastic_scaling', $app, $entry, $user, [
            'enabled' => $enabled,
            'min_nodes' => $minNodes,
            'max_nodes' => $maxNodes,
            'location' => $location,
            'server_type' => $serverType,
        ]);

        if ($enabled && $minNodes > 0) {
            $this->reconcile($entry->fresh() ?? $entry, $app, $user);
        }

        return self::setting($entry->fresh() ?? $entry, $app);
    }

    /**
     * Called by the autoscaler when existing machines cannot fit more copies.
     * Returns either the newly provisioned worker, an already in-flight worker,
     * or a refusal reason if capped/blocked.
     *
     * @return array{node: AppElasticNode|null, created: bool, reason: string|null}
     */
    public function ensureCapacity(Machine $entry, string $app, User $actor, string $why): array
    {
        if (! self::enabled($entry, $app)) {
            return ['node' => null, 'created' => false, 'reason' => null];
        }

        $inFlight = AppElasticNode::query()
            ->where('machine_id', $entry->id)
            ->where('service', $app)
            ->whereIn('state', AppElasticNode::IN_FLIGHT)
            ->latest('id')
            ->first();

        if ($inFlight !== null) {
            return ['node' => $inFlight, 'created' => false, 'reason' => null];
        }

        return $this->provision($entry, $app, $actor, $why);
    }

    /**
     * Provisions one new elastic cloud worker for an app, enforcing max_nodes
     * and optional hourly_cap limits.
     *
     * @return array{node: AppElasticNode|null, created: bool, reason: string|null}
     */
    public function provision(Machine $entry, string $app, User $actor, string $why = 'manual'): array
    {
        $lock = Cache::lock("app-elastic:{$entry->id}:{$app}", 60);
        if (! $lock->get()) {
            return ['node' => null, 'created' => false, 'reason' => __('Another cloud worker change is already running.')];
        }

        try {
            $fresh = $entry->fresh() ?? $entry;
            $setting = self::setting($fresh, $app);
            if (! $fresh->workspace->hasFeature(Feature::ElasticScaling)) {
                return ['node' => null, 'created' => false, 'reason' => __('Elastic cloud scaling isn’t enabled on this workspace.')];
            }
            if ($setting['integrationId'] === null || $setting['location'] === null || $setting['serverType'] === null) {
                return ['node' => null, 'created' => false, 'reason' => __('Choose a cloud account, region, and server size first.')];
            }
            // A worker is only made for copies that can run on it: with cloud
            // workers and scaling on, and a daemon here that runs copies on
            // other machines. Anything else would bill for a server nothing
            // uses.
            if (! $setting['enabled']) {
                return ['node' => null, 'created' => false, 'reason' => __('Turn cloud workers on for :app first.', ['app' => $app])];
            }
            if (AppScaling::setting($fresh, $app)['mode'] === 'off') {
                return ['node' => null, 'created' => false, 'reason' => __('Turn scaling on for :app first: cloud workers run its copies.', ['app' => $app])];
            }
            if (! DaemonJobQueue::canScale($fresh) || ! DaemonJobQueue::canRunElsewhere($fresh)) {
                return ['node' => null, 'created' => false, 'reason' => __(':machine’s daemon can’t run copies on cloud workers yet. It updates itself, or run “sudo serverosd update” on the server.', ['machine' => $fresh->name])];
            }
            if (AppNodes::project($fresh, $app) === null) {
                return ['node' => null, 'created' => false, 'reason' => __('Add :app to a project so cloud workers can join its private network.', ['app' => $app])];
            }

            $active = AppElasticNode::query()
                ->where('machine_id', $fresh->id)
                ->where('service', $app)
                ->whereIn('state', AppElasticNode::ACTIVE)
                ->get();

            if ($active->count() >= $setting['maxNodes']) {
                return ['node' => null, 'created' => false, 'reason' => __('Already at the maximum of :max cloud workers.', ['max' => $setting['maxNodes']])];
            }

            $integration = Integration::query()
                ->where('workspace_id', $fresh->workspace_id)
                ->where('status', Integration::CONNECTED)
                ->find($setting['integrationId']);
            $manager = $integration === null ? null : CloudServers::manager($integration);
            if ($integration === null || $manager === null) {
                return ['node' => null, 'created' => false, 'reason' => __('The configured cloud account is no longer connected.')];
            }

            // A person asking for one (the button, the tool or the API) is
            // the way out of a pause, once the worker is made (below); the
            // autoscaler and min_nodes wait.
            $byHand = in_array($why, self::BY_HAND, true);
            $before = $byHand ? self::lastWorkerId($fresh, $app) : 0;
            if (! $byHand && self::paused($fresh, $app)) {
                return ['node' => null, 'created' => false, 'reason' => __('New cloud workers are paused: the last :count failed to come up. Add one by hand or save the settings to try again.', ['count' => self::FAILURES_BEFORE_PAUSE])];
            }

            [$image, $hourlyCost, $currency] = $this->resolvePlanDetails($integration, $manager, $setting);

            if ($setting['hourlyCap'] !== null) {
                // Fail closed: never bypass the spend cap when pricing is missing or currencies mix.
                if ($hourlyCost === null) {
                    return [
                        'node' => null,
                        'created' => false,
                        'reason' => __('Couldn’t verify the server price against your hourly spend cap right now.'),
                    ];
                }
                foreach ($active as $existing) {
                    if ($existing->hourly_cost === null || ($currency !== null && $existing->currency !== null && $existing->currency !== $currency)) {
                        return [
                            'node' => null,
                            'created' => false,
                            'reason' => __('Can’t enforce the hourly spend cap while an active worker has unknown pricing or a different currency.'),
                        ];
                    }
                }
                $currentHourly = (float) $active->sum(fn (AppElasticNode $n) => (float) ($n->hourly_cost ?? 0.0));
                if ($currentHourly + $hourlyCost > $setting['hourlyCap'] + 0.00001) {
                    return [
                        'node' => null,
                        'created' => false,
                        'reason' => __('Adding another cloud worker would exceed the :cap/hr spend cap.', ['cap' => number_format($setting['hourlyCap'], 2).' '.($currency ?? '')]),
                    ];
                }
            }

            $slug = Str::slug($app) ?: 'app';
            $name = substr("sos-{$slug}", 0, 28).'-'.strtolower(Str::random(6));

            try {
                $operation = $this->operations->create($integration, $actor, new NewServer(
                    name: $name,
                    location: $setting['location'],
                    type: $setting['serverType'],
                    image: $image,
                ));
            } catch (IntegrationFailed $e) {
                return ['node' => null, 'created' => false, 'reason' => $e->getMessage()];
            }

            $node = AppElasticNode::query()->create([
                'machine_id' => $fresh->id,
                'service' => $app,
                'integration_id' => $integration->id,
                'integration_operation_id' => $operation->id,
                'server_id' => (string) $operation->server_id,
                'name' => $name,
                'location' => $setting['location'],
                'server_type' => $setting['serverType'],
                'hourly_cost' => $hourlyCost,
                'currency' => $currency,
                'state' => AppElasticNode::PROVISIONING,
            ]);
            // Only a click that made a worker lifts a pause: one the
            // provider turned down leaves it on.
            if ($byHand) {
                self::resume($fresh, $app, $before);
            }

            Activity::record($fresh->workspace, 'app.elastic_node_provisioned', $app, $fresh, $actor, [
                'name' => $name,
                'provider' => $integration->provider()->name(),
                'location' => $setting['location'],
                'server_type' => $setting['serverType'],
                'why' => $why,
            ]);

            return ['node' => $node, 'created' => true, 'reason' => null];
        } finally {
            $lock->release();
        }
    }

    /**
     * Hooked from CloudServers::claim() as soon as a newly booted cloud server's
     * daemon enrols: attaches it to the app's scaling node pool and syncs WireGuard.
     */
    public function onMachineClaimed(IntegrationServer $server, Machine $machine): void
    {
        $row = AppElasticNode::query()
            ->where('integration_id', $server->integration_id)
            ->where('server_id', $server->server_id)
            ->where('state', AppElasticNode::PROVISIONING)
            ->first();

        if ($row === null) {
            return;
        }

        $entry = $row->machine;
        $actor = $this->actorFor($entry, $row->service);
        if ($actor === null) {
            return;
        }

        $this->attachMachine($row, $entry, $machine, $actor);
    }

    /**
     * Reconciles all apps that have active elastic nodes or elastic scaling enabled.
     *
     * @return array{provisioned: int, ready: int, terminated: int}
     */
    public function reconcileAll(): array
    {
        $totals = ['provisioned' => 0, 'ready' => 0, 'terminated' => 0];
        /** @var array<string, array{0: int, 1: string}> $targets */
        $targets = [];

        foreach (AppElasticNode::query()->whereNotNull('machine_id')->whereIn('state', AppElasticNode::ACTIVE)->get(['machine_id', 'service']) as $row) {
            $targets[$row->machine_id.'|'.$row->service] = [$row->machine_id, $row->service];
        }

        Machine::query()->whereNotNull('app_settings')->select(['id', 'app_settings'])
            ->lazyById(200)->each(function (Machine $machine) use (&$targets) {
                $settings = $machine->app_settings ?? [];
                foreach ($settings as $app => $cfg) {
                    if (($cfg['scaling']['elastic']['enabled'] ?? false) === true) {
                        $targets[$machine->id.'|'.$app] = [$machine->id, $app];
                    }
                }
            });

        // Workers whose app's machine went while their server couldn't be
        // deleted: the provider is asked again until it's gone.
        foreach (AppElasticNode::query()->whereNull('machine_id')->whereIn('state', AppElasticNode::ACTIVE)->with(['integration', 'node'])->get() as $orphan) {
            try {
                if ($this->deleteOrphan($orphan)) {
                    $totals['terminated']++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        foreach ($targets as [$machineId, $app]) {
            $entry = Machine::query()->with('workspace.owner')->find($machineId);
            if ($entry === null) {
                continue;
            }
            try {
                $done = $this->reconcile($entry, $app);
                $totals['provisioned'] += $done['provisioned'];
                $totals['ready'] += $done['ready'];
                $totals['terminated'] += $done['terminated'];
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $totals;
    }

    /**
     * Advances provisioning, network readiness, warm standby min_nodes,
     * idle teardown, and draining terminations for one app.
     *
     * @return array{provisioned: int, ready: int, terminated: int}
     */
    public function reconcile(Machine $entry, string $app, ?User $actor = null): array
    {
        $done = ['provisioned' => 0, 'ready' => 0, 'terminated' => 0];
        $this->cleanedUp = false;
        $actor ??= $this->actorFor($entry, $app);
        if ($actor === null) {
            return $done;
        }

        $setting = self::setting($entry, $app);
        $project = AppNodes::project($entry, $app);
        $rows = AppElasticNode::query()
            ->where('machine_id', $entry->id)
            ->where('service', $app)
            ->whereIn('state', AppElasticNode::ACTIVE)
            ->with(['operation', 'node', 'integration'])
            ->orderBy('id')
            ->get();

        // 1. Advance provisioning rows; clean up failed or timed-out servers instead of abandoning them.
        foreach ($rows->where('state', AppElasticNode::PROVISIONING) as $row) {
            $op = $row->operation;
            if ($op !== null && $op->state === 'failed') {
                $this->scheduleCleanup($row, $entry, $app, $actor, $op->error ?? __('Cloud server provisioning failed.'));

                continue;
            }
            $machineId = is_int($op?->result['machine_id'] ?? null)
                ? $op->result['machine_id']
                : IntegrationServer::query()
                    ->where('integration_id', $row->integration_id)
                    ->where('server_id', $row->server_id)
                    ->value('machine_id');

            if (is_int($machineId)) {
                $node = Machine::query()->find($machineId);
                if ($node !== null && $node->workspace_id === $entry->workspace_id) {
                    $this->attachMachine($row, $entry, $node, $actor);

                    continue;
                }
            }

            if ($row->created_at !== null && $row->created_at->lt(now()->subMinutes(self::PROVISION_TIMEOUT_MINUTES))) {
                $this->scheduleCleanup($row, $entry, $app, $actor, __('Timed out waiting for the cloud server to join ServerOS.'));
            }
        }

        // 2. Advance joining_network rows once WireGuard is up and daemon reports.
        $rows = AppElasticNode::query()
            ->where('machine_id', $entry->id)
            ->where('service', $app)
            ->whereIn('state', AppElasticNode::ACTIVE)
            ->with(['node', 'integration'])
            ->orderBy('id')
            ->get();

        foreach ($rows->where('state', AppElasticNode::JOINING_NETWORK) as $row) {
            $node = $row->node;
            if ($node === null || $node->workspace_id !== $entry->workspace_id) {
                $this->scheduleCleanup($row, $entry, $app, $actor, __('The worker machine was removed.'));

                continue;
            }
            // Re-ensure worker is in scaling.nodes in case an earlier lock timed out.
            $this->addToScalingNodes($entry, $app, $node->id);

            $member = $project === null ? null : ProjectMachine::query()
                ->where('project_id', $project->id)
                ->where('machine_id', $node->id)
                ->first();

            if ($member !== null && $member->state === 'up' && $node->isReporting() && DaemonJobQueue::canRunElsewhere($node)) {
                $row->forceFill([
                    'state' => AppElasticNode::READY,
                    'ready_at' => now(),
                    'error' => null,
                ])->save();
                $done['ready']++;
                $this->loadBalancing->syncIfActive($entry, $app, $actor);
            } elseif ($row->updated_at !== null && $row->updated_at->lt(now()->subMinutes(20))) {
                $this->scheduleCleanup($row, $entry, $app, $actor, __('Timed out waiting for the cloud worker to join the project network.'));
            } elseif ($project !== null && $member === null) {
                $this->network->sync($project, $actor);
            }
        }

        // 2b. Retry provider deletion for any cleanup_pending or interrupted terminating rows.
        foreach ($rows->whereIn('state', [AppElasticNode::CLEANUP_PENDING, AppElasticNode::TERMINATING]) as $row) {
            if ($this->deleteCloudServer($row, $entry, $app, $actor, $row->error ?? 'cleanup')) {
                $done['terminated']++;
            }
        }

        // 3. Advance draining rows once all copies are gone (and retry stuck drains).
        foreach ($rows->where('state', AppElasticNode::DRAINING) as $row) {
            if ($this->finishTerminationIfDrained($row, $entry, $app, $actor)) {
                $done['terminated']++;
            }
        }

        // 4. Maintain warm standby min_nodes if elastic scaling is enabled,
        // but not in the pass that just gave up on a worker: the next one
        // waits a minute, and the backoff counts the failure first.
        $scalingMode = AppScaling::setting($entry, $app)['mode'];
        if (self::enabled($entry, $app) && $scalingMode !== 'off' && $setting['minNodes'] > 0 && ! $this->cleanedUp) {
            $usableCount = AppElasticNode::query()
                ->where('machine_id', $entry->id)
                ->where('service', $app)
                ->whereIn('state', [AppElasticNode::PROVISIONING, AppElasticNode::JOINING_NETWORK, AppElasticNode::READY])
                ->count();

            if ($usableCount < $setting['minNodes']) {
                $created = $this->provision($entry, $app, $actor, 'min_nodes');
                if ($created['created']) {
                    $done['provisioned']++;
                }
            }
        }

        // 5. Track idle time on ready workers and select workers idle past idle_minutes under the app lock.
        $toTerminate = [];
        $scalingLock = AppScaling::lock($entry, $app);
        if (! $scalingLock->get()) {
            return $done;
        }
        try {
            $readyRows = AppElasticNode::query()
                ->where('machine_id', $entry->id)
                ->where('service', $app)
                ->where('state', AppElasticNode::READY)
                ->with(['node', 'integration'])
                ->orderByDesc('id')
                ->get();

            $keepReady = ($setting['enabled'] && $scalingMode !== 'off') ? $setting['minNodes'] : 0;
            $remaining = $readyRows->count();

            foreach ($readyRows as $row) {
                $node = $row->node;
                if ($node === null || $node->workspace_id !== $entry->workspace_id) {
                    $toTerminate[] = [$row, 'Worker machine no longer exists.'];
                    $remaining--;

                    continue;
                }

                // Re-ensure ready worker stays listed in scaling.nodes while active.
                $this->ensureListedInScalingNodes($entry, $app, $node->id);

                if ($this->isBusyOrShared($entry, $app, $node)) {
                    if ($row->idle_since !== null) {
                        $row->forceFill(['idle_since' => null])->save();
                    }

                    continue;
                }

                if ($remaining <= $keepReady) {
                    // Kept warm for min_nodes: do not count down towards deletion.
                    if ($row->idle_since !== null) {
                        $row->forceFill(['idle_since' => null])->save();
                    }

                    continue;
                }

                if ($row->idle_since === null) {
                    $row->forceFill(['idle_since' => now()])->save();

                    continue;
                }

                if ($row->idle_since->lte(now()->subMinutes($setting['idleMinutes']))) {
                    // Remove from scaling.nodes while holding the app lock so autoscaler cannot place copies mid-teardown.
                    $this->unlistedFromScalingNodes($entry, $app, $node->id);
                    $toTerminate[] = [$row, "Idle for {$setting['idleMinutes']} minutes."];
                    $remaining--;
                }
            }
        } finally {
            $scalingLock->release();
        }

        foreach ($toTerminate as [$row, $reason]) {
            if ($this->terminate($row, $actor, $reason)) {
                $done['terminated']++;
            }
        }

        return $done;
    }

    /**
     * Safely drains copies from an elastic worker and deletes the cloud server.
     * Returns true if the cloud server was deleted immediately, false if draining.
     */
    public function terminate(AppElasticNode $row, User $actor, string $reason = 'manual'): bool
    {
        if ($row->state === AppElasticNode::TERMINATED) {
            return true;
        }
        $entry = $row->machine;
        $app = $row->service;

        // First remove from the app's scaling.nodes so no new copies are placed here.
        if ($row->node_machine_id !== null) {
            $this->removeFromScalingNodes($entry, $app, $row->node_machine_id);
        }

        $node = $row->node;
        if ($node !== null && $node->workspace_id !== $entry->workspace_id) {
            // Machine was transferred to another workspace: detach tracking without touching the remote workspace's server.
            $row->forceFill([
                'state' => AppElasticNode::TERMINATED,
                'node_machine_id' => null,
                'error' => __('Worker moved to another workspace.'),
                'terminated_at' => now(),
            ])->save();

            return true;
        }

        if ($node !== null) {
            // Never delete a server that hosts other apps or project workloads.
            if ($this->hasOtherWorkloads($entry, $app, $node)) {
                $row->forceFill([
                    'state' => AppElasticNode::TERMINATED,
                    'node_machine_id' => null,
                    'error' => __('Detached from elastic pool; server kept because it hosts other workloads.'),
                    'terminated_at' => now(),
                ])->save();

                return true;
            }

            $remote = AppRemote::query()
                ->where('machine_id', $entry->id)
                ->where('service', $app)
                ->where('node_machine_id', $node->id)
                ->first();

            if ($remote !== null && ($remote->replicas > 0 || $remote->busy())) {
                $row->forceFill(['state' => AppElasticNode::DRAINING, 'error' => null])->save();
                if (! $remote->busy()) {
                    try {
                        $this->nodes->setTarget($entry, $app, $node, 0, $actor);
                    } catch (Throwable $e) {
                        $row->forceFill(['error' => mb_substr($e->getMessage(), 0, 500)])->save();
                    }
                }
                Activity::record($entry->workspace, 'app.elastic_node_draining', $app, $entry, $actor, [
                    'name' => $row->name,
                    'provider' => $row->integration->provider()->name(),
                    'reason' => $reason,
                ]);

                return false;
            }
        }

        return $this->deleteCloudServer($row, $entry, $app, $actor, $reason);
    }

    /**
     * Deletes the cloud server of a worker whose app's machine is gone. A
     * worker that moved workspace or now runs something else (another app
     * deployed there while cleanup was pending) keeps its server, as
     * deleteCloudServer() does: only the tracking row ends.
     */
    private function deleteOrphan(AppElasticNode $row): bool
    {
        $integration = $row->integration;
        $node = $row->node;
        if ($node !== null && ($node->workspace_id !== $integration->workspace_id || $this->hasOtherWorkloads(null, null, $node))) {
            $row->forceFill([
                'state' => AppElasticNode::TERMINATED,
                'node_machine_id' => null,
                'error' => __('Server retained because it moved or hosts other workloads.'),
                'terminated_at' => now(),
            ])->save();

            return true;
        }
        $manager = CloudServers::manager($integration);
        if ($manager === null) {
            return false;
        }
        try {
            $manager->delete($integration, $row->server_id);
        } catch (IntegrationFailed $e) {
            if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                $row->forceFill(['state' => AppElasticNode::CLEANUP_PENDING, 'error' => mb_substr($e->getMessage(), 0, 500)])->save();

                return false;
            }
        }
        IntegrationServer::query()->where('integration_id', $integration->id)->where('server_id', $row->server_id)->delete();
        $node?->delete();
        $row->forceFill(['state' => AppElasticNode::TERMINATED, 'node_machine_id' => null, 'error' => null, 'terminated_at' => now()])->save();

        return true;
    }

    /**
     * Called when a Machine is being deleted so its elastic cloud servers are
     * terminated instead of orphaned. A server the provider won't delete now
     * keeps its row as cleanup_pending: the row outlives the machine (its
     * machine_id goes null) and reconcileAll() asks again.
     */
    public function machineDeleting(Machine $machine): void
    {
        $actor = $machine->workspace?->owner;
        if ($actor === null) {
            return;
        }
        $rows = AppElasticNode::query()
            ->where('machine_id', $machine->id)
            ->whereIn('state', AppElasticNode::ACTIVE)
            ->with(['machine', 'node', 'integration'])
            ->get();
        foreach ($rows as $row) {
            try {
                $this->deleteCloudServer($row, $machine, $row->service, $actor, 'entry machine deleted');
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Props for the Scaling tab's Cloud Workers tray.
     *
     * @return array<string, mixed>
     */
    public function props(Machine $entry, string $app): array
    {
        $setting = self::setting($entry, $app);
        $rows = AppElasticNode::query()
            ->where('machine_id', $entry->id)
            ->where('service', $app)
            ->whereIn('state', [...AppElasticNode::ACTIVE, AppElasticNode::FAILED])
            ->with(['node:id,name,ip_address,last_seen_at,disconnected_at', 'integration'])
            ->latest('id')
            ->limit(30)
            ->get();

        $remotes = AppNodes::rows($entry, $app)->keyBy('node_machine_id');
        $activeHourly = 0.0;
        $currency = null;
        foreach ($rows as $row) {
            if ($row->active() && $row->hourly_cost !== null) {
                $activeHourly += (float) $row->hourly_cost;
                $currency ??= $row->currency;
            }
        }

        return [
            'enabled' => $entry->workspace->hasFeature(Feature::ElasticScaling),
            'inProject' => AppNodes::project($entry, $app) !== null,
            'setting' => $setting,
            'paused' => self::paused($entry, $app),
            'failuresBeforePause' => self::FAILURES_BEFORE_PAUSE,
            'accounts' => self::accounts($entry),
            'activeHourly' => $activeHourly > 0 ? round($activeHourly, 4) : null,
            'currency' => $currency,
            'nodes' => $rows->map(function (AppElasticNode $row) use ($remotes) {
                /** @var AppRemote|null $remote */
                $remote = $row->node_machine_id !== null ? $remotes->get($row->node_machine_id) : null;

                return [
                    'id' => $row->id,
                    'name' => $row->node !== null ? $row->node->name : $row->name,
                    'serverId' => $row->server_id,
                    'machineId' => $row->node_machine_id,
                    'provider' => $row->integration->provider()->name(),
                    'location' => $row->location,
                    'serverType' => $row->server_type,
                    'hourlyCost' => $row->hourly_cost,
                    'currency' => $row->currency,
                    'state' => $row->state,
                    'error' => $row->error,
                    'copies' => $remote === null || in_array($remote->state, ['failed', 'lost'], true) ? 0 : (int) $remote->replicas,
                    'address' => $row->node?->ip_address,
                    'idleSince' => $row->idle_since?->toIso8601String(),
                    'readyAt' => $row->ready_at?->toIso8601String(),
                    'createdAt' => $row->created_at?->toIso8601String(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Attaches a newly enrolled Machine to the elastic node row, adds it to
     * `scaling.nodes`, and brings up the project's WireGuard network.
     */
    private function attachMachine(AppElasticNode $row, Machine $entry, Machine $node, User $actor): void
    {
        $row->forceFill([
            'node_machine_id' => $node->id,
            'state' => AppElasticNode::JOINING_NETWORK,
            'error' => null,
        ])->save();

        $this->addToScalingNodes($entry, $row->service, $node->id);

        $project = AppNodes::project($entry, $row->service);
        if ($project !== null) {
            $this->network->sync($project, $actor);
        }
    }

    private function scheduleCleanup(AppElasticNode $row, Machine $entry, string $app, User $actor, string $error): void
    {
        $row->forceFill([
            'state' => AppElasticNode::CLEANUP_PENDING,
            'error' => mb_substr($error, 0, 500),
            'failed_at' => now(),
        ])->save();
        $this->cleanedUp = true;

        // Expire any pending enrolment so a late-booting server cannot claim and become untracked.
        $enrolmentId = IntegrationServer::query()
            ->where('integration_id', $row->integration_id)
            ->where('server_id', $row->server_id)
            ->value('daemon_enrolment_id');
        if (is_int($enrolmentId)) {
            DaemonEnrolment::query()
                ->whereKey($enrolmentId)
                ->whereNull('used_at')
                ->update(['expires_at' => now()->subSecond()]);
        }

        $this->deleteCloudServer($row, $entry, $app, $actor, $error);
    }

    private function finishTerminationIfDrained(AppElasticNode $row, Machine $entry, string $app, User $actor): bool
    {
        if ($row->node_machine_id !== null) {
            $remote = AppRemote::query()
                ->where('machine_id', $entry->id)
                ->where('service', $app)
                ->where('node_machine_id', $row->node_machine_id)
                ->first();
            if ($remote !== null) {
                $lostOrFailed = in_array($remote->state, ['lost', 'failed'], true);
                if ($lostOrFailed && ($remote->updated_at === null || $remote->updated_at->lt(now()->subMinutes(10)))) {
                    // Unreachable worker stuck in lost/failed past grace period: proceed with teardown.
                } elseif ($remote->replicas > 0 || $remote->busy()) {
                    // Retry draining if the remote was busy earlier and is now idle with remaining copies.
                    if (! $remote->busy() && ! $lostOrFailed && $row->node !== null) {
                        try {
                            $this->nodes->setTarget($entry, $app, $row->node, 0, $actor);
                        } catch (Throwable $e) {
                            $row->forceFill(['error' => mb_substr($e->getMessage(), 0, 500)])->save();
                        }
                    }

                    return false;
                }
            }
        }

        return $this->deleteCloudServer($row, $entry, $app, $actor, 'drained');
    }

    private function deleteCloudServer(AppElasticNode $row, Machine $entry, string $app, User $actor, string $reason): bool
    {
        $integration = $row->integration;
        // Strict workspace boundary check before any provider deletion call.
        if ($integration->workspace_id !== $entry->workspace_id) {
            $row->forceFill([
                'state' => AppElasticNode::TERMINATED,
                'node_machine_id' => null,
                'error' => __('Cloud account no longer belongs to this workspace.'),
                'terminated_at' => now(),
            ])->save();

            return true;
        }

        $node = $row->node;
        if ($node !== null && ($node->workspace_id !== $entry->workspace_id || $this->hasOtherWorkloads($entry, $app, $node))) {
            $row->forceFill([
                'state' => AppElasticNode::TERMINATED,
                'node_machine_id' => null,
                'error' => __('Server retained because it moved or hosts other workloads.'),
                'terminated_at' => now(),
            ])->save();

            return true;
        }

        $row->forceFill(['state' => AppElasticNode::TERMINATING])->save();

        $manager = CloudServers::manager($integration);
        if ($manager !== null) {
            try {
                $manager->delete($integration, $row->server_id);
            } catch (IntegrationFailed $e) {
                // If already gone at the provider, still clean up locally; otherwise retry in reconcile().
                if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                    $row->forceFill([
                        'state' => AppElasticNode::CLEANUP_PENDING,
                        'error' => mb_substr($e->getMessage(), 0, 500),
                    ])->save();

                    return false;
                }
            }
        }

        IntegrationServer::query()
            ->where('integration_id', $integration->id)
            ->where('server_id', $row->server_id)
            ->delete();

        if ($node !== null && $node->id !== $entry->id) {
            $this->removeFromScalingNodes($entry, $app, $node->id);
            $project = AppNodes::project($entry, $app);
            if ($project !== null) {
                ProjectMachine::query()->where('project_id', $project->id)->where('machine_id', $node->id)->delete();
                $this->network->sync($project, $actor);
            }
            // Let Machine::deleting trigger AppNodes::machineLeaving cleanly rather than raw-deleting AppRemote rows.
            $node->delete();
        }

        // A worker that failed keeps why, for the backoff and the list.
        $row->forceFill([
            'state' => AppElasticNode::TERMINATED,
            'node_machine_id' => null,
            'error' => $row->failed_at !== null ? $row->error : null,
            'terminated_at' => now(),
        ])->save();

        $this->loadBalancing->syncIfActive($entry, $app, $actor);

        Activity::record($entry->workspace, 'app.elastic_node_terminated', $app, $entry, $actor, [
            'name' => $row->name,
            'provider' => $integration->provider()->name(),
            'reason' => $reason,
        ]);

        return true;
    }

    /**
     * Whether a worker hosts any app or project workload other than
     * `$entry/$app`. With no entry (its machine is gone), any workload counts.
     */
    private function hasOtherWorkloads(?Machine $entry, ?string $app, Machine $node): bool
    {
        $otherRemotes = AppRemote::query()
            ->where('node_machine_id', $node->id)
            ->when($entry !== null, fn ($q) => $q->where(fn ($q) => $q->where('machine_id', '!=', $entry?->id)->orWhere('service', '!=', $app)))
            // Copies never cross workspaces: rows of an app whose machine
            // left the worker's workspace are only waiting to be stopped.
            ->whereHas('machine', fn ($q) => $q->where('workspace_id', $node->workspace_id))
            ->where(fn ($q) => $q->where('replicas', '>', 0)->orWhereIn('state', AppRemote::BUSY))
            ->exists();
        if ($otherRemotes) {
            return true;
        }
        if (ProjectNode::query()->where('machine_id', $node->id)->exists()) {
            return true;
        }
        $ownApps = array_keys(is_array($node->app_settings) ? $node->app_settings : []);

        return $ownApps !== [];
    }

    /** Whether a worker currently runs copies of `$app` or hosts any other workload. */
    private function isBusyOrShared(Machine $entry, string $app, Machine $node): bool
    {
        $hasCopies = AppRemote::query()
            ->where('node_machine_id', $node->id)
            ->where(fn ($q) => $q->where('replicas', '>', 0)->orWhereIn('state', AppRemote::BUSY))
            ->exists();

        if ($hasCopies) {
            return true;
        }

        return $this->hasOtherWorkloads($entry, $app, $node);
    }

    /** Caller already holds `AppScaling::lock($entry, $app)`. */
    private function ensureListedInScalingNodes(Machine $entry, string $app, int $nodeId): void
    {
        self::listNode($entry, $app, $nodeId, true);
    }

    /** Caller already holds `AppScaling::lock($entry, $app)`. */
    private function unlistedFromScalingNodes(Machine $entry, string $app, int $nodeId): void
    {
        self::listNode($entry, $app, $nodeId, false);
    }

    private function addToScalingNodes(Machine $entry, string $app, int $nodeId): void
    {
        $lock = AppScaling::lock($entry, $app);
        try {
            $lock->block(AppScaling::$lockWait);
        } catch (LockTimeoutException) {
            return;
        }
        try {
            self::listNode($entry, $app, $nodeId, true);
        } finally {
            $lock->release();
        }
    }

    private function removeFromScalingNodes(Machine $entry, string $app, int $nodeId): void
    {
        $lock = AppScaling::lock($entry, $app);
        try {
            $lock->block(AppScaling::$lockWait);
        } catch (LockTimeoutException) {
            return;
        }
        try {
            self::listNode($entry, $app, $nodeId, false);
        } finally {
            $lock->release();
        }
    }

    /**
     * Adds a worker to, or takes it off, the app's `scaling.nodes`, merged
     * under the machine row's lock so no other setting is written back stale.
     */
    private static function listNode(Machine $entry, string $app, int $nodeId, bool $listed): void
    {
        AppScaling::changeSettings($entry, $app, function (array $settings) use ($nodeId, $listed) {
            $nodes = is_array($settings['scaling']['nodes'] ?? null) ? array_map('intval', $settings['scaling']['nodes']) : [];
            if ($listed) {
                if (in_array($nodeId, $nodes, true)) {
                    return $settings;
                }
                $settings['scaling']['nodes'] = array_values(array_unique([...$nodes, $nodeId]));

                return $settings;
            }
            if (! is_array($settings['scaling']['nodes'] ?? null)) {
                return $settings;
            }
            $nodes = array_values(array_filter($nodes, fn (int $id) => $id !== $nodeId));
            if ($nodes === []) {
                unset($settings['scaling']['nodes']);
            } else {
                $settings['scaling']['nodes'] = $nodes;
            }

            return $settings;
        });
    }

    /**
     * Resolves the OS image ID and estimated hourly cost for the configured plan.
     *
     * @param  array{location: string|null, serverType: string|null, image: string|null}  $setting
     * @return array{0: string, 1: float|null, 2: string|null}
     */
    private function resolvePlanDetails(Integration $integration, ManagesServers $manager, array $setting): array
    {
        $image = $setting['image'];
        $hourly = null;
        $currency = null;

        try {
            $plans = $manager->plans($integration);
            $currency = $plans->currency;
            $type = $setting['serverType'] !== null ? $plans->type($setting['serverType']) : null;
            if ($type !== null && $setting['location'] !== null) {
                $price = $type->priceIn($setting['location']);
                $hourly = isset($price['hourly']) ? (float) $price['hourly'] : null;
            }
            if ($image === null) {
                $arch = $type?->architecture;
                $preferred = collect($plans->images)->first(fn (ServerImage $img) => ($arch === null || $img->architecture === $arch) && $img->recommended)
                    ?? collect($plans->images)->first(fn (ServerImage $img) => ($arch === null || $img->architecture === $arch) && str_contains(strtolower($img->label.' '.$img->id), 'ubuntu'))
                    ?? collect($plans->images)->first(fn (ServerImage $img) => $arch === null || $img->architecture === $arch)
                    ?? ($plans->images[0] ?? null);
                $image = $preferred !== null ? $preferred->id : 'ubuntu-24.04';
            }
        } catch (IntegrationFailed) {
            $image ??= 'ubuntu-24.04';
        }

        return [$image, $hourly, $currency];
    }

    private function actorFor(Machine $entry, string $app): ?User
    {
        $workspace = $entry->workspace;
        $userId = AppScaling::setting($entry, $app)['userId'];
        if ($userId !== null) {
            $user = User::query()->find($userId);
            if ($user !== null && $workspace->members()->whereKey($user->id)->exists() && $user->can('manageMachines', $workspace)) {
                return $user;
            }
        }

        $owner = $workspace->owner;

        return ($owner !== null && $owner->can('manageMachines', $workspace)) ? $owner : null;
    }
}
