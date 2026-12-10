<?php

use App\Actions\Machines\MoveMachines;
use App\Enums\Feature;
use App\Enums\Limit;
use App\Enums\Plan;
use App\Jobs\AdvanceIntegrationOperation;
use App\Models\AppElasticNode;
use App\Models\AppRemote;
use App\Models\AppScalingEvent;
use App\Models\DaemonEnrolment;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\IntegrationServer;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectMachine;
use App\Models\ServiceSample;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\Autoscaler;
use App\Support\Deploys\ElasticNodes;
use App\Support\Entitlements\Entitlements;
use App\Support\Integrations\Servers\CloudServers;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeAws;
use Tests\Support\FakeDigitalOcean;
use Tests\Support\FakeHetzner;
use Tests\Support\FakeVultr;

function elasticApp(string $service = 'api'): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('daemon.scaling_since', '0.1.0');
    config()->set('daemon.multi_server_since', '0.1.0');
    config()->set('daemon.install_ready', true);

    $hetzner = FakeHetzner::install();
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['accepted' => true], 202),
    ]);
    Queue::fake([AdvanceIntegrationOperation::class]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $entry = Machine::factory()->for($workspace)->create([
        'name' => 'entry-1',
        'ip_address' => '198.51.100.10',
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => '0.9.0',
        'proxy' => 'caddy',
        'memory_used_mb' => 800,
        'facts' => ['cpu_cores' => 2, 'memory_bytes' => 1024 * 1024 * 1024],
        'inventory' => [
            'complete' => true,
            'services' => [[
                'key' => 'docker:api1',
                'name' => "serveros-{$service}-".str_repeat('a', 12),
                'kind' => 'container',
                'status' => 'running',
            ]],
        ],
        'inventory_scanned_at' => now(),
        'service_stats' => ['docker:api1' => ['memUsed' => 200 * 1048576]],
        'app_settings' => [
            $service => [
                'scaling' => [
                    'mode' => 'auto',
                    'min' => 1,
                    'max' => 6,
                    'cpu_target' => 70,
                    'user_id' => $workspace->owner->id,
                ],
            ],
        ],
    ]);

    DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $entry->id,
        'user_id' => $workspace->owner->id,
        'kind' => 'deploy',
        'service' => $service,
        'state' => 'succeeded',
        'command' => ['job' => ['type' => 'deploy', 'service' => $service, 'repo' => 'https://github.com/acme/api', 'commit' => str_repeat('a', 40), 'domains' => ['api.example.com'], 'health' => ['path' => '/health'], 'port' => 8080]],
        'result' => ['commit' => str_repeat('a', 40), 'port' => 20100, 'replicas' => 1, 'copies' => []],
        'finished_at' => now()->subHours(2),
    ]);

    $project = $workspace->projects()->create(['name' => 'Prod']);
    $project->nodes()->create([
        'machine_id' => $entry->id,
        'name' => $service,
        'kind' => 'app',
    ]);
    ProjectMachine::query()->forceCreate([
        'project_id' => $project->id,
        'machine_id' => $entry->id,
        'host' => 2,
        'listen_port' => 51820,
        'public_key' => 'entry-pubkey',
        'state' => 'up',
    ]);

    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'hetzner',
        'label' => 'Hetzner Prod',
        'fingerprint' => 'hz-'.Str::random(8),
        'status' => Integration::CONNECTED,
        'credentials' => ['token' => FakeHetzner::TOKEN],
    ]);

    return [$workspace, $entry, $project, $integration, $hetzner];
}

test('elastic scaling settings validate, save, list provider options, and preserve across AppScaling saves', function () {
    [$workspace, $entry, , $integration] = elasticApp();

    $options = $this->actingAs($workspace->owner)
        ->getJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/options/{$integration->id}"))
        ->assertOk();
    expect(collect($options->json('locations'))->pluck('name')->all())->toContain('fsn1')
        ->and(collect($options->json('types'))->pluck('name')->all())->toContain('cx22');

    // Invalid min > max rejected.
    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
            'min_nodes' => 4,
            'max_nodes' => 2,
        ])->assertUnprocessable();

    $saved = $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
            'min_nodes' => 0,
            'max_nodes' => 3,
            'idle_minutes' => 15,
            'hourly_cap' => 0.25,
        ])->assertOk();

    expect($saved->json('elastic.setting.enabled'))->toBeTrue()
        ->and($saved->json('elastic.setting.location'))->toBe('fsn1')
        ->and($saved->json('elastic.setting.serverType'))->toBe('cx22')
        ->and($saved->json('elastic.setting.maxNodes'))->toBe(3)
        ->and($saved->json('elastic.setting.hourlyCap'))->toBe(0.25);

    // Updating AppScaling settings preserves elastic config.
    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling"), [
            'mode' => 'auto',
            'min' => 1,
            'max' => 6,
            'cpu_target' => 65,
        ])->assertOk();

    expect(ElasticNodes::setting($entry->fresh(), 'api')['enabled'])->toBeTrue()
        ->and(ElasticNodes::setting($entry->fresh(), 'api')['serverType'])->toBe('cx22');
});

test('autoscaler provisions a cloud worker when existing machines are out of memory, enrols it into WireGuard, and drains/deletes once idle', function () {
    [$workspace, $entry, $project, $integration, $hetzner] = elasticApp();

    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
            'min_nodes' => 0,
            'max_nodes' => 2,
            'idle_minutes' => 10,
        ])->assertOk();

    // Seed high CPU samples on entry-1 (which has only 260MB free vs 256MB reserve -> 0 copies fit).
    $now = now()->getTimestamp();
    for ($i = 0; $i < 10; $i++) {
        ServiceSample::query()->create([
            'machine_id' => $entry->id,
            'service' => 'docker:api1',
            'ts' => $now - ($i * 15),
            'cpu' => 95.0,
            'mem_used' => 200 * 1048576,
        ]);
    }

    app(Autoscaler::class)->run();

    $elasticRow = AppElasticNode::query()->where('machine_id', $entry->id)->where('service', 'api')->first();
    expect($elasticRow)->not->toBeNull()
        ->and($elasticRow->state)->toBe(AppElasticNode::PROVISIONING)
        ->and($elasticRow->location)->toBe('fsn1')
        ->and($elasticRow->server_type)->toBe('cx22');

    // Scaling event recorded the provisioning hold instead of refusing for memory.
    $event = AppScalingEvent::query()->where('machine_id', $entry->id)->where('service', 'api')->latest('id')->first();
    expect($event)->not->toBeNull()
        ->and($event->reason)->toContain($elasticRow->name);

    // Simulate the new cloud server's daemon enrolling and claiming its IntegrationServer.
    $serverRow = IntegrationServer::query()->where('integration_id', $integration->id)->where('server_id', $elasticRow->server_id)->firstOrFail();
    $enrolment = DaemonEnrolment::query()->findOrFail($serverRow->daemon_enrolment_id);
    $worker = Machine::factory()->for($workspace)->create([
        'name' => $elasticRow->name,
        'ip_address' => '203.0.113.55',
        'last_seen_at' => now(),
        'daemon_version' => '0.9.0',
        'facts' => ['cpu_cores' => 2, 'memory_total_mb' => 4096, 'memory_available_mb' => 3500],
    ]);

    app(CloudServers::class)->claim($enrolment, $worker);

    $elasticRow->refresh();
    expect($elasticRow->state)->toBe(AppElasticNode::JOINING_NETWORK)
        ->and($elasticRow->node_machine_id)->toBe($worker->id)
        ->and(AppScaling::setting($entry->fresh(), 'api')['nodes'])->toContain($worker->id);

    // Mark worker's project WireGuard membership up and reconcile -> READY.
    $member = ProjectMachine::query()->firstOrNew(['project_id' => $project->id, 'machine_id' => $worker->id]);
    $member->forceFill([
        'project_id' => $project->id,
        'machine_id' => $worker->id,
        'host' => $member->host ?: 3,
        'listen_port' => $member->listen_port ?: 51820,
        'public_key' => 'worker-pubkey',
        'state' => 'up',
    ])->save();

    $done = app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    expect($done['ready'])->toBe(1)
        ->and($elasticRow->fresh()->state)->toBe(AppElasticNode::READY);

    // Worker has 0 copies: first reconcile sets idle_since.
    app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    expect($elasticRow->fresh()->idle_since)->not->toBeNull();

    // Backdate idle_since past idle_minutes (10) -> worker is cleanly deleted at Hetzner & removed locally.
    $elasticRow->forceFill(['idle_since' => now()->subMinutes(15)])->save();
    $terminated = app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');

    expect($terminated['terminated'])->toBe(1)
        ->and($elasticRow->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and(Machine::query()->find($worker->id))->toBeNull()
        ->and(AppScaling::setting($entry->fresh(), 'api')['nodes'])->not->toContain($worker->id)
        ->and($hetzner->servers)->not->toHaveKey((int) $elasticRow->server_id);
});

test('elastic provisioning enforces max_nodes and hourly_cap, and never auto-deletes a worker hosting another app', function () {
    [$workspace, $entry, $project, $integration] = elasticApp();

    // Set a tight hourly cap (0.001) smaller than cx22's hourly price (~0.007).
    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
            'min_nodes' => 0,
            'max_nodes' => 3,
            'idle_minutes' => 5,
            'hourly_cap' => 0.001,
        ])->assertOk();

    $this->actingAs($workspace->owner)
        ->postJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/provision"))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['elastic']);

    // Raise hourly cap and cap max_nodes at 1: first manual provision succeeds, second is blocked.
    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
            'min_nodes' => 0,
            'max_nodes' => 1,
            'idle_minutes' => 5,
            'hourly_cap' => 5.0,
        ])->assertOk();

    $this->actingAs($workspace->owner)
        ->postJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/provision"))
        ->assertCreated();

    $this->actingAs($workspace->owner)
        ->postJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/provision"))
        ->assertUnprocessable();

    // If a ready elastic worker also has another app deployed on it, idle teardown skips it.
    $row = AppElasticNode::query()->firstOrFail();
    $worker = Machine::factory()->for($workspace)->create([
        'name' => $row->name,
        'last_seen_at' => now(),
        'daemon_version' => '0.9.0',
        'app_settings' => ['other-app' => ['scaling' => ['mode' => 'off']]],
    ]);
    $row->forceFill([
        'node_machine_id' => $worker->id,
        'state' => AppElasticNode::READY,
        'idle_since' => now()->subHour(),
    ])->save();

    $done = app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    expect($done['terminated'])->toBe(0)
        ->and($row->fresh()->state)->toBe(AppElasticNode::READY)
        ->and($row->fresh()->idle_since)->toBeNull();
});

test('terminating a busy elastic worker drains its copies before deleting the cloud server', function () {
    [$workspace, $entry, $project, $integration] = elasticApp();

    $worker = Machine::factory()->for($workspace)->create([
        'name' => 'sos-api-abc123',
        'last_seen_at' => now(),
        'daemon_version' => '0.9.0',
    ]);
    ProjectMachine::query()->forceCreate([
        'project_id' => $project->id,
        'machine_id' => $worker->id,
        'host' => 4,
        'listen_port' => 51820,
        'public_key' => 'worker-pk',
        'state' => 'up',
    ]);
    $row = AppElasticNode::query()->create([
        'machine_id' => $entry->id,
        'service' => 'api',
        'integration_id' => $integration->id,
        'node_machine_id' => $worker->id,
        'server_id' => '42',
        'name' => $worker->name,
        'location' => 'fsn1',
        'server_type' => 'cx22',
        'state' => AppElasticNode::READY,
    ]);
    $remote = AppRemote::query()->create([
        'machine_id' => $entry->id,
        'service' => 'api',
        'node_machine_id' => $worker->id,
        'replicas' => 2,
        'target' => 2,
        'ports' => [20100, 20101],
        'state' => 'serving',
    ]);

    // Manual delete starts draining instead of killing live traffic.
    $this->actingAs($workspace->owner)
        ->deleteJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/{$row->id}"))
        ->assertOk();

    expect($row->fresh()->state)->toBe(AppElasticNode::DRAINING)
        ->and(Machine::query()->find($worker->id))->not->toBeNull();

    // Once copies finish draining, reconcile deletes the cloud server.
    $remote->delete();
    $done = app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    expect($done['terminated'])->toBe(1)
        ->and($row->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and(Machine::query()->find($worker->id))->toBeNull();
});

test('elastic scaling respects the workspace ElasticScaling feature entitlement', function () {
    [$workspace, $entry, , $integration] = elasticApp();

    $inner = app(Entitlements::class);
    app()->instance(Entitlements::class, new class($inner) implements Entitlements
    {
        public function __construct(private readonly Entitlements $inner) {}

        public function active(Workspace $workspace): bool
        {
            return $this->inner->active($workspace);
        }

        public function has(Workspace $workspace, Feature $feature): bool
        {
            return $feature === Feature::ElasticScaling ? false : $this->inner->has($workspace, $feature);
        }

        public function limit(Workspace $workspace, Limit $limit): ?int
        {
            return $this->inner->limit($workspace, $limit);
        }
    });

    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
        ])->assertUnprocessable()
        ->assertJsonValidationErrors(['elastic']);
});

test('elastic warm standby min_nodes provisions automatically and supports DigitalOcean, Vultr, and AWS accounts', function () {
    [$workspace, $entry] = elasticApp();

    // Install fakes for DigitalOcean, Vultr, and AWS.
    FakeDigitalOcean::install();
    FakeVultr::install();
    FakeAws::install();

    $providers = [
        ['provider' => 'digitalocean', 'label' => 'DO Prod', 'credentials' => ['token' => FakeDigitalOcean::TOKEN], 'meta' => [], 'location' => 'fra1', 'type' => 's-2vcpu-4gb'],
        ['provider' => 'vultr', 'label' => 'Vultr Prod', 'credentials' => ['api_key' => FakeVultr::KEY], 'meta' => [], 'location' => 'ewr', 'type' => 'vc2-2c-4gb'],
        ['provider' => 'aws', 'label' => 'AWS Prod', 'credentials' => ['access_key_id' => FakeAws::KEY_ID, 'secret_access_key' => FakeAws::SECRET], 'meta' => ['regions' => ['us-east-1']], 'location' => 'us-east-1', 'type' => 't3.small'],
    ];

    foreach ($providers as $case) {
        AppElasticNode::query()->delete();
        $int = Integration::query()->create([
            'workspace_id' => $workspace->id,
            'provider' => $case['provider'],
            'label' => $case['label'],
            'fingerprint' => $case['provider'].'-'.Str::random(8),
            'status' => Integration::CONNECTED,
            'credentials' => $case['credentials'],
            'meta' => $case['meta'],
        ]);

        // Saving with min_nodes=1 triggers warm standby provisioning automatically.
        $this->actingAs($workspace->owner)
            ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
                'enabled' => true,
                'integration_id' => $int->id,
                'location' => $case['location'],
                'server_type' => $case['type'],
                'min_nodes' => 1,
                'max_nodes' => 2,
                'idle_minutes' => 15,
            ])->assertOk();

        $row = AppElasticNode::query()->where('integration_id', $int->id)->first();
        expect($row)->not->toBeNull("{$case['provider']} failed to provision warm standby worker")
            ->and($row->state)->toBe(AppElasticNode::PROVISIONING)
            ->and($row->location)->toBe($case['location'])
            ->and($row->server_type)->toBe($case['type']);

        // Clean deletion through provider API.
        expect(app(ElasticNodes::class)->terminate($row, $workspace->owner, 'test'))->toBeTrue()
            ->and($row->fresh()->state)->toBe(AppElasticNode::TERMINATED);
    }
});

test('elastic workers protect against cross-workspace transfers, shared workloads, and provisioning timeouts', function () {
    [$workspace, $entry, $project, $integration] = elasticApp();

    // 1. Provisioning timeout moves worker to cleanup_pending, expires enrolment, and deletes server.
    $row = AppElasticNode::query()->create([
        'machine_id' => $entry->id,
        'service' => 'api',
        'integration_id' => $integration->id,
        'server_id' => '99999',
        'name' => 'sos-api-timedout',
        'location' => 'fsn1',
        'server_type' => 'cx22',
        'state' => AppElasticNode::PROVISIONING,
    ]);
    $row->forceFill(['created_at' => now()->subMinutes(60), 'updated_at' => now()->subMinutes(60)])->save();
    $enrolment = DaemonEnrolment::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $workspace->owner_id,
        'token_hash' => hash('sha256', 'tok-timeout'),
        'expires_at' => now()->addHour(),
    ]);
    IntegrationServer::query()->create([
        'integration_id' => $integration->id,
        'server_id' => '99999',
        'name' => 'sos-api-timedout',
        'daemon_enrolment_id' => $enrolment->id,
        'synced_at' => now(),
    ]);

    app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    expect($row->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and($enrolment->fresh()->expires_at->isPast())->toBeTrue();

    // 2. Manual terminate never deletes a worker that hosts another workload.
    $sharedWorker = Machine::factory()->for($workspace)->create(['name' => 'sos-api-shared', 'last_seen_at' => now()]);
    $project->nodes()->create(['machine_id' => $sharedWorker->id, 'name' => 'billing', 'kind' => 'app']);
    $sharedRow = AppElasticNode::query()->create([
        'machine_id' => $entry->id,
        'service' => 'api',
        'integration_id' => $integration->id,
        'node_machine_id' => $sharedWorker->id,
        'server_id' => '88888',
        'name' => 'sos-api-shared',
        'location' => 'fsn1',
        'server_type' => 'cx22',
        'state' => AppElasticNode::READY,
    ]);

    expect(app(ElasticNodes::class)->terminate($sharedRow, $workspace->owner, 'manual'))->toBeTrue()
        ->and($sharedRow->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and(Machine::query()->find($sharedWorker->id))->not->toBeNull();

    // 3. Moving an elastic worker to another workspace revokes the old workspace's deletion authority.
    $otherWorkspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $movedWorker = Machine::factory()->for($workspace)->create(['name' => 'sos-api-moved', 'last_seen_at' => now()]);
    $movedRow = AppElasticNode::query()->create([
        'machine_id' => $entry->id,
        'service' => 'api',
        'integration_id' => $integration->id,
        'node_machine_id' => $movedWorker->id,
        'server_id' => '77777',
        'name' => 'sos-api-moved',
        'location' => 'fsn1',
        'server_type' => 'cx22',
        'state' => AppElasticNode::READY,
    ]);

    app(MoveMachines::class)->move(collect([$movedWorker]), $otherWorkspace, $workspace->owner);
    expect($movedRow->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and($movedRow->fresh()->node_machine_id)->toBeNull();
});

test('deleting the app’s machine while a worker’s server can’t be deleted keeps the worker to delete later', function () {
    [$workspace, $entry, $project, $integration, $hetzner] = elasticApp();
    $hetzner->server(42, 'sos-api-abc123', '203.0.113.42');
    $worker = Machine::factory()->for($workspace)->create(['name' => 'sos-api-abc123', 'last_seen_at' => now(), 'daemon_version' => '0.9.0']);
    $row = AppElasticNode::query()->create([
        'machine_id' => $entry->id, 'service' => 'api', 'integration_id' => $integration->id, 'node_machine_id' => $worker->id,
        'server_id' => '42', 'name' => $worker->name, 'location' => 'fsn1', 'server_type' => 'cx22', 'state' => AppElasticNode::READY,
    ]);
    $hetzner->failNext('DELETE', 'servers/42', 403);

    $entry->delete();

    $kept = AppElasticNode::query()->find($row->id);
    expect($kept)->not->toBeNull()
        ->and($kept->machine_id)->toBeNull()
        ->and($kept->state)->toBe(AppElasticNode::CLEANUP_PENDING)
        ->and($hetzner->servers)->toHaveKey(42);

    $done = app(ElasticNodes::class)->reconcileAll();
    expect($done['terminated'])->toBe(1)
        ->and($kept->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and($hetzner->servers)->not->toHaveKey(42)
        ->and(Machine::query()->find($worker->id))->toBeNull();
});

test('a pending worker cleanup keeps the server when another app was deployed there meanwhile', function () {
    [$workspace, $entry, $project, $integration, $hetzner] = elasticApp();
    $hetzner->server(42, 'sos-api-abc123', '203.0.113.42');
    $worker = Machine::factory()->for($workspace)->create(['name' => 'sos-api-abc123', 'last_seen_at' => now(), 'daemon_version' => '0.9.0']);
    $row = AppElasticNode::query()->create([
        'machine_id' => $entry->id, 'service' => 'api', 'integration_id' => $integration->id, 'node_machine_id' => $worker->id,
        'server_id' => '42', 'name' => $worker->name, 'location' => 'fsn1', 'server_type' => 'cx22', 'state' => AppElasticNode::READY,
    ]);
    $hetzner->failNext('DELETE', 'servers/42', 403);
    $entry->delete();
    expect($row->fresh()->state)->toBe(AppElasticNode::CLEANUP_PENDING);

    // Another app's copy lands on the worker before cleanup retries.
    $other = Machine::factory()->for($workspace)->create(['name' => 'entry-2', 'last_seen_at' => now(), 'daemon_version' => '0.9.0']);
    AppRemote::query()->create([
        'machine_id' => $other->id, 'service' => 'web', 'node_machine_id' => $worker->id,
        'replicas' => 1, 'target' => 1, 'ports' => [20100], 'state' => 'serving',
    ]);

    app(ElasticNodes::class)->reconcileAll();

    expect($hetzner->servers)->toHaveKey(42)
        ->and(Machine::query()->find($worker->id))->not->toBeNull()
        ->and($row->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and((string) $row->fresh()->error)->toContain('retained')
        ->and(AppRemote::query()->where('node_machine_id', $worker->id)->count())->toBe(1);
});

/** Servers the fake Hetzner was asked to create. */
function elasticServersCreated(FakeHetzner $hetzner): int
{
    return count(array_filter($hetzner->called('POST'), fn (string $c) => $c === 'POST servers'));
}

test('review 203-1: no cloud worker is made while cloud workers or the daemon gates are off, and one that never joins is still deleted', function () {
    [$workspace, $entry, , $integration, $hetzner] = elasticApp();
    $provision = fn () => $this->actingAs($workspace->owner)
        ->postJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/provision"));

    // Settings saved switched off still name the account, region and size.
    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => false,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
        ])->assertOk();
    $provision()->assertUnprocessable()->assertJsonPath('errors.elastic.0', 'Turn cloud workers on for api first.');

    // Switched on, but scaling is off.
    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
        ])->assertOk();
    AppScaling::changeSettings($entry->fresh(), 'api', function (array $settings) {
        $settings['scaling']['mode'] = 'off';

        return $settings;
    });
    $provision()->assertUnprocessable()->assertJsonPath('errors.elastic.0', 'Turn scaling on for api first: cloud workers run its copies.');

    // On, but no daemon release runs copies yet, as in production today.
    AppScaling::changeSettings($entry->fresh(), 'api', function (array $settings) {
        $settings['scaling']['mode'] = 'auto';

        return $settings;
    });
    config()->set('daemon.scaling_since', null);
    config()->set('daemon.multi_server_since', null);
    $provision()->assertUnprocessable()->assertJsonPath('errors.elastic.0', fn (string $m) => str_contains($m, 'can’t run copies on cloud workers yet'));
    expect(elasticServersCreated($hetzner))->toBe(0)
        ->and(AppElasticNode::query()->count())->toBe(0);

    // A worker made before (or by an older panel) that never joins is
    // deleted by the cleanup, which doesn't wait for scaling_since.
    $hetzner->server(77, 'sos-api-stuck', '203.0.113.77');
    $row = AppElasticNode::query()->create([
        'machine_id' => $entry->id, 'service' => 'api', 'integration_id' => $integration->id,
        'server_id' => '77', 'name' => 'sos-api-stuck', 'location' => 'fsn1', 'server_type' => 'cx22',
        'state' => AppElasticNode::PROVISIONING,
    ]);
    $row->forceFill(['created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)])->save();
    Artisan::call('apps:autoscale');
    expect($row->fresh()->state)->toBe(AppElasticNode::PROVISIONING);
    Artisan::call('apps:cloud-cleanup');

    expect($row->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and($hetzner->servers)->not->toHaveKey(77)
        ->and($row->fresh()->failed_at)->not->toBeNull();
});

test('review 203-2: a worker that never comes up is counted, so the backoff pauses the replacements', function () {
    [$workspace, $entry, , $integration, $hetzner] = elasticApp();

    $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
            'min_nodes' => 1,
            'max_nodes' => 2,
        ])->assertOk();
    expect(elasticServersCreated($hetzner))->toBe(1);

    // The pass that gives up on a worker doesn't make the next one.
    $timeOut = fn () => AppElasticNode::query()->where('state', AppElasticNode::PROVISIONING)
        ->update(['created_at' => now()->subMinutes(46)]);
    $timeOut();
    app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    expect(elasticServersCreated($hetzner))->toBe(1);

    // Each failure counts: after three in a row, no more are made.
    for ($i = 0; $i < 8; $i++) {
        $timeOut();
        app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    }

    $rows = AppElasticNode::query()->orderBy('id')->get();
    expect(elasticServersCreated($hetzner))->toBe(3)
        ->and($rows->where('state', AppElasticNode::TERMINATED))->toHaveCount(3)
        ->and($rows->whereNotNull('failed_at'))->toHaveCount(3)
        ->and($rows->every(fn (AppElasticNode $r) => str_contains((string) $r->error, 'Timed out')))->toBeTrue();
    $paused = app(ElasticNodes::class)->provision($entry->fresh(), 'api', $workspace->owner, 'min_nodes');
    expect($paused['created'])->toBeFalse()
        ->and($paused['reason'])->toContain('the last 3 failed to come up');
});

test('review 203-3b: moving the app machine keeps deleting a worker server whose deletion was still pending', function () {
    [$workspace, $entry, , $integration, $hetzner] = elasticApp();
    $hetzner->server(4242, 'sos-api-pending', '198.51.100.42');
    $row = AppElasticNode::query()->create([
        'machine_id' => $entry->id,
        'service' => 'api',
        'integration_id' => $integration->id,
        'server_id' => '4242',
        'name' => 'sos-api-pending',
        'location' => 'fsn1',
        'server_type' => 'cx22',
        'state' => AppElasticNode::CLEANUP_PENDING,
        'error' => 'Hetzner said 503',
    ]);

    $other = Workspace::factory()->onPlan(Plan::Pro)->create();
    app(MoveMachines::class)->move(collect([$entry->fresh()]), $other, $workspace->owner);
    expect($row->fresh()->state)->toBe(AppElasticNode::CLEANUP_PENDING)
        ->and($row->fresh()->machine_id)->toBeNull();

    app(ElasticNodes::class)->reconcileAll();

    expect($row->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and($hetzner->servers)->not->toHaveKey(4242);
});

test('moving the app machine deletes its workers that still ran its copies, even before the copies are stopped', function () {
    [$workspace, $entry, , $integration, $hetzner] = elasticApp();
    $hetzner->server(43, 'sos-api-busy', '203.0.113.43');
    $worker = Machine::factory()->for($workspace)->create(['name' => 'sos-api-busy', 'last_seen_at' => now(), 'daemon_version' => '0.9.0']);
    $row = AppElasticNode::query()->create([
        'machine_id' => $entry->id, 'service' => 'api', 'integration_id' => $integration->id, 'node_machine_id' => $worker->id,
        'server_id' => '43', 'name' => 'sos-api-busy', 'location' => 'fsn1', 'server_type' => 'cx22', 'state' => AppElasticNode::READY,
    ]);
    AppRemote::query()->create([
        'machine_id' => $entry->id, 'service' => 'api', 'node_machine_id' => $worker->id,
        'replicas' => 2, 'target' => 2, 'ports' => [20100, 20101], 'state' => 'serving',
    ]);

    app(MoveMachines::class)->move(collect([$entry->fresh()]), Workspace::factory()->onPlan(Plan::Pro)->create(), $workspace->owner);
    app(ElasticNodes::class)->reconcileAll();

    expect($row->fresh()->state)->toBe(AppElasticNode::TERMINATED)
        ->and($hetzner->servers)->not->toHaveKey(43);
});

test('cloud worker settings are checked against the provider, and only people who manage machines list its options', function () {
    [$workspace, $entry, , $integration] = elasticApp();
    $save = fn (array $with) => $this->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true, 'integration_id' => $integration->id, 'location' => 'fsn1', 'server_type' => 'cx22', ...$with,
        ]);
    $save(['location' => 'mars1'])->assertUnprocessable()->assertJsonValidationErrors('location');
    $save(['server_type' => 'cx9999'])->assertUnprocessable()->assertJsonValidationErrors('server_type');
    $save(['image' => 'no-such-system'])->assertUnprocessable()->assertJsonValidationErrors('image');
    $save([])->assertOk();

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)
        ->getJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/options/{$integration->id}"))
        ->assertForbidden();
});

test('a cloud account that still runs an app\'s workers or load balancers can\'t be disconnected', function () {
    [$workspace, $entry, , $integration] = elasticApp();
    AppElasticNode::query()->create([
        'machine_id' => $entry->id, 'service' => 'api', 'integration_id' => $integration->id,
        'server_id' => '9', 'name' => 'sos-api-x', 'location' => 'fsn1', 'server_type' => 'cx22', 'state' => AppElasticNode::READY,
    ]);
    $disconnect = fn () => $this->actingAs($workspace->owner)
        ->delete($workspace->url("/integrations/{$integration->id}"), ['confirm' => $integration->label]);

    $disconnect()->assertSessionHasErrors('confirm');
    expect(Integration::query()->find($integration->id))->not->toBeNull();

    AppElasticNode::query()->update(['state' => AppElasticNode::TERMINATED]);
    $disconnect()->assertSessionHasNoErrors();
    expect(Integration::query()->find($integration->id))->toBeNull();
});

/** Cloud workers for api on, with one kept warm, as the review's backoff tests set them. */
function elasticWarmOne(object $test, Workspace $workspace, Machine $entry, Integration $integration): void
{
    $test->actingAs($workspace->owner)
        ->putJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic"), [
            'enabled' => true,
            'integration_id' => $integration->id,
            'location' => 'fsn1',
            'server_type' => 'cx22',
            'min_nodes' => 1,
            'max_nodes' => 2,
        ])->assertOk();
}

test('review 203-5: with real timeouts, workers that never come up pause after 3 in a row, and stay paused', function () {
    [$workspace, $entry, , $integration, $hetzner] = elasticApp();
    elasticWarmOne($this, $workspace, $entry, $integration);

    // As the scheduler goes: each worker fails 45 minutes after it was made.
    for ($i = 0; $i < 10; $i++) {
        $this->travel(46)->minutes();
        app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
        $this->travel(1)->minutes();
        app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    }

    expect(elasticServersCreated($hetzner))->toBe(3)
        ->and(AppElasticNode::query()->whereNotNull('failed_at')->count())->toBe(3)
        ->and(ElasticNodes::paused($entry->fresh(), 'api'))->toBeTrue()
        ->and(app(ElasticNodes::class)->props($entry->fresh(), 'api')['paused'])->toBeTrue()
        ->and(app(ElasticNodes::class)->props($entry->fresh(), 'api')['failuresBeforePause'])->toBe(ElasticNodes::FAILURES_BEFORE_PAUSE);
});

test('a pause ends when someone adds a worker by hand or saves the settings again', function () {
    [$workspace, $entry, , $integration, $hetzner] = elasticApp();
    elasticWarmOne($this, $workspace, $entry, $integration);
    $failAll = function () use ($entry) {
        for ($i = 0; $i < 3; $i++) {
            $this->travel(46)->minutes();
            app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
            $this->travel(1)->minutes();
            app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
        }
    };
    $failAll();
    expect(ElasticNodes::paused($entry->fresh(), 'api'))->toBeTrue()
        ->and(elasticServersCreated($hetzner))->toBe(3);

    // By hand: the button makes one, and the count starts again.
    $this->travel(1)->minutes();
    $this->actingAs($workspace->owner)
        ->postJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/provision"))
        ->assertCreated();
    expect(elasticServersCreated($hetzner))->toBe(4)
        ->and(ElasticNodes::paused($entry->fresh(), 'api'))->toBeFalse();

    // Three more fail: paused again, until the settings are saved.
    $failAll();
    expect(ElasticNodes::paused($entry->fresh(), 'api'))->toBeTrue();
    $made = elasticServersCreated($hetzner);
    $this->travel(1)->minutes();
    elasticWarmOne($this, $workspace, $entry, $integration);
    expect(ElasticNodes::paused($entry->fresh(), 'api'))->toBeFalse()
        ->and(elasticServersCreated($hetzner))->toBe($made + 1);
});

test('a worker that comes up breaks a run of failures', function () {
    [$workspace, $entry, , $integration] = elasticApp();
    $worker = fn (?string $failed, ?string $ready) => AppElasticNode::query()->create([
        'machine_id' => $entry->id, 'service' => 'api', 'integration_id' => $integration->id,
        'server_id' => (string) random_int(1000, 999999), 'name' => 'sos-api-'.Str::random(6), 'location' => 'fsn1', 'server_type' => 'cx22',
        'state' => AppElasticNode::TERMINATED, 'failed_at' => $failed, 'ready_at' => $ready,
    ]);
    $worker(now(), null);
    $worker(now(), null);
    $worker(null, now());
    $worker(now(), null);
    $worker(now(), null);
    // Still being made: counts neither way.
    AppElasticNode::query()->create([
        'machine_id' => $entry->id, 'service' => 'api', 'integration_id' => $integration->id,
        'server_id' => '5', 'name' => 'sos-api-new', 'location' => 'fsn1', 'server_type' => 'cx22', 'state' => AppElasticNode::PROVISIONING,
    ]);
    expect(ElasticNodes::paused($entry->fresh(), 'api'))->toBeFalse();

    // One that came up and failed later still came up.
    $worker(now(), now());
    expect(ElasticNodes::paused($entry->fresh(), 'api'))->toBeFalse();

    $worker(now(), null);
    $worker(now(), null);
    $worker(now(), null);
    expect(ElasticNodes::paused($entry->fresh(), 'api'))->toBeTrue();
});

test('a click on add worker that makes no server leaves the pause on', function () {
    [$workspace, $entry, , $integration, $hetzner] = elasticApp();
    elasticWarmOne($this, $workspace, $entry, $integration);
    $round = function () use ($entry) {
        $this->travel(46)->minutes();
        app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
        $this->travel(1)->minutes();
        app(ElasticNodes::class)->reconcile($entry->fresh(), 'api');
    };
    for ($i = 0; $i < 3; $i++) {
        $round();
    }
    expect(ElasticNodes::paused($entry->fresh(), 'api'))->toBeTrue();

    // The provider refuses the click: 422 "Hetzner says this project has reached a limit".
    $hetzner->failNext('POST', 'servers', 403, ['error' => ['code' => 'resource_limit_exceeded', 'message' => 'server limit reached']]);
    $this->actingAs($workspace->owner)
        ->postJson($workspace->url("/machines/{$entry->id}/apps/api/scaling/elastic/provision"))
        ->assertUnprocessable();

    for ($i = 0; $i < 5; $i++) {
        $round();
    }

    expect(AppElasticNode::query()->count())->toBe(3)
        ->and(ElasticNodes::paused($entry->fresh(), 'api'))->toBeTrue();
});
