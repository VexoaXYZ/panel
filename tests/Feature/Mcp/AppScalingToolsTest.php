<?php

use App\Enums\Plan;
use App\Jobs\AdvanceIntegrationOperation;
use App\Mcp\Scopes;
use App\Models\AppElasticNode;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\ProjectMachine;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeCloudflare;
use Tests\Support\FakeHetzner;

function scalingApiSetup(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('daemon.scaling_since', '0.1.0');
    config()->set('daemon.multi_server_since', '0.1.0');
    config()->set('daemon.multi_entry_since', '0.1.0');
    config()->set('daemon.install_ready', true);

    $hetzner = FakeHetzner::install();
    $cf = FakeCloudflare::install();
    $cf->zone('example.com');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    Queue::fake([AdvanceIntegrationOperation::class]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create([
        'name' => 'web-1',
        'ip_address' => '203.0.113.10',
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => '0.9.0',
        'proxy' => 'caddy',
        'memory_used_mb' => 500,
        'facts' => ['cpu_cores' => 4, 'memory_bytes' => 8 * 1024 ** 3],
        'inventory' => [
            'complete' => true,
            'services' => [[
                'key' => 'docker:shop1',
                'name' => 'serveros-shop-'.str_repeat('a', 12),
                'kind' => 'container',
                'status' => 'running',
            ]],
        ],
        'inventory_scanned_at' => now(),
    ]);

    DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $workspace->owner_id,
        'kind' => 'deploy',
        'service' => 'shop',
        'state' => 'succeeded',
        'command' => ['job' => [
            'type' => 'deploy',
            'service' => 'shop',
            'repo' => 'https://github.com/acme/shop',
            'commit' => str_repeat('a', 40),
            'port' => 3000,
            'domains' => ['shop.example.com'],
            'health' => ['path' => '/up', 'expected_status' => 200],
        ]],
        'result' => ['replicas' => 1, 'port' => 21000, 'commit' => str_repeat('a', 40), 'copies' => []],
        'finished_at' => now()->subHour(),
    ]);

    $project = $workspace->projects()->create(['name' => 'Shop']);
    $project->nodes()->create(['machine_id' => $machine->id, 'name' => 'shop', 'kind' => 'app']);
    ProjectMachine::query()->forceCreate([
        'project_id' => $project->id,
        'machine_id' => $machine->id,
        'host' => 2,
        'listen_port' => 51820,
        'public_key' => 'web-pk',
        'state' => 'up',
    ]);

    $hz = Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'hetzner',
        'label' => 'Hetzner Prod',
        'fingerprint' => 'hz-'.Str::random(8),
        'status' => Integration::CONNECTED,
        'credentials' => ['token' => FakeHetzner::TOKEN],
    ]);

    $cfInt = Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'cloudflare',
        'label' => 'Cloudflare Prod',
        'fingerprint' => 'cf-'.Str::random(8),
        'status' => Integration::CONNECTED,
        'credentials' => ['token' => FakeCloudflare::TOKEN],
        'meta' => ['zones' => 1],
    ]);

    [, $key] = McpToken::issueKey($workspace, $workspace->owner, 'API', Scopes::ALL, McpToken::API);

    return [$workspace, $machine, $hz, $cfInt, $key, $hetzner, $cf];
}

test('API v1 and MCP tools inspect and update scaling, load balancing, and elastic cloud workers', function () {
    [$workspace, $machine, $hz, , $key] = scalingApiSetup();
    $call = fn (string $method, string $path, array $body = []) => test()
        ->withHeader('Authorization', "Bearer {$key}")
        ->json($method, "/api/v1/{$path}", $body);

    // 1. Get scaling state.
    $call('GET', "machines/{$machine->id}/apps/shop/scaling")
        ->assertOk()
        ->assertJsonPath('data.app', 'shop')
        ->assertJsonPath('data.scaling.setting.mode', 'off');

    // 2. Enable automatic scaling with memory/RPS/p95 triggers.
    $call('PUT', "machines/{$machine->id}/apps/shop/scaling", [
        'mode' => 'auto',
        'min' => 1,
        'max' => 6,
        'cpu_target' => 70,
        'memory_target' => 80,
        'rps_target' => 150,
        'p95_target_ms' => 250,
    ])->assertOk()
        ->assertJsonPath('data.scaling.setting.mode', 'auto')
        ->assertJsonPath('data.scaling.setting.memoryTarget', 80)
        ->assertJsonPath('data.scaling.setting.rpsTarget', 150)
        ->assertJsonPath('data.scaling.setting.p95TargetMs', 250);

    // 3. Configure & sync Cloudflare load balancer.
    $call('PUT', "machines/{$machine->id}/apps/shop/load-balancer", [
        'driver' => 'cloudflare',
        'steering' => 'dynamic_latency',
        'tls_mode' => 'dns01',
    ])->assertOk()
        ->assertJsonPath('data.loadBalancer.setting.driver', 'cloudflare')
        ->assertJsonPath('data.loadBalancer.state', 'active');

    $call('POST', "machines/{$machine->id}/apps/shop/load-balancer/sync")
        ->assertOk()
        ->assertJsonPath('data.loadBalancer.state', 'active');

    // 4. Configure elastic cloud workers, provision one, and remove it.
    $call('PUT', "machines/{$machine->id}/apps/shop/elastic", [
        'enabled' => true,
        'integration_id' => $hz->id,
        'location' => 'fsn1',
        'server_type' => 'cx22',
        'min_nodes' => 0,
        'max_nodes' => 3,
        'idle_minutes' => 15,
        'hourly_cap' => 1.5,
    ])->assertOk()
        ->assertJsonPath('data.elastic.setting.enabled', true)
        ->assertJsonPath('data.elastic.setting.location', 'fsn1');

    $provisioned = $call('POST', "machines/{$machine->id}/apps/shop/elastic/workers")
        ->assertOk();
    $workerId = $provisioned->json('data.worker.id');
    expect($workerId)->toBeInt()
        ->and(AppElasticNode::query()->find($workerId)?->state)->toBe(AppElasticNode::PROVISIONING);

    $call('DELETE', "machines/{$machine->id}/apps/shop/elastic/workers/{$workerId}")
        ->assertOk()
        ->assertJsonPath('data.deletedNow', true);
    expect(AppElasticNode::query()->find($workerId)?->state)->toBe(AppElasticNode::TERMINATED);

    // 5. OpenAPI document includes the new routes.
    $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->json();
    expect($spec['paths'])->toHaveKeys([
        '/machines/{machine}/apps/{app}/scaling',
        '/machines/{machine}/apps/{app}/load-balancer',
        '/machines/{machine}/apps/{app}/load-balancer/sync',
        '/machines/{machine}/apps/{app}/elastic',
        '/machines/{machine}/apps/{app}/elastic/workers',
        '/machines/{machine}/apps/{app}/elastic/workers/{worker}',
    ]);
});
