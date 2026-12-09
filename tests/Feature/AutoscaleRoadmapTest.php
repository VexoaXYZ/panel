<?php

use App\Enums\Plan;
use App\Models\AppLoadBalancer;
use App\Models\AppRemote;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectMachine;
use App\Models\ProjectNode;
use App\Models\ServiceSample;
use App\Models\TrafficRollup;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\Autoscaler;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @return array{workspace: Workspace, web: Machine, b: Machine, c: Machine, live: DaemonJob, url: string} */
function roadmapSetup(array $deployOverrides = []): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.scaling_since', '0.1.1-pre.54');
    config()->set('daemon.multi_server_since', '0.1.1-pre.55');
    config()->set('daemon.multi_entry_since', '0.1.1-pre.56');
    config()->set('daemon.compose_scaling_since', '0.1.1-pre.56');
    config()->set('daemon.read_only_volumes_since', '0.1.1-pre.56');
    config()->set('daemon.shared_storage_since', '0.1.1-pre.56');
    config()->set('daemon.coordinated_rollout_since', '0.1.1-pre.56');
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $mk = function (string $name, string $ip) use ($workspace): Machine {
        $m = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => $ip]);
        $m->forceFill([
            'uid' => (string) Str::uuid(),
            'last_seen_at' => now(),
            'daemon_version' => '0.1.1-pre.56',
            'proxy' => 'caddy',
            'facts' => ['cpu_cores' => 2, 'memory_bytes' => 4 * 1024 ** 3],
            'memory_used_mb' => 1000,
            'inventory' => [
                'complete' => true,
                'services' => [
                    ['key' => 'docker:shop-1', 'name' => 'serveros-shop-aaaaaaaaaaaa', 'status' => 'running'],
                    ['key' => 'docker:shop-2', 'name' => 'serveros-shop-aaaaaaaaaaaa-c2', 'status' => 'running'],
                ],
            ],
            'inventory_scanned_at' => now(),
        ])->save();

        return $m;
    };
    $web = $mk('web-1', '203.0.113.10');
    $b = $mk('worker-b', '203.0.113.11');
    $c = $mk('worker-c', '203.0.113.12');

    $jobSpec = array_merge([
        'type' => 'deploy',
        'service' => 'shop',
        'repo' => 'https://github.com/acme/shop',
        'commit' => str_repeat('a', 40),
        'port' => 3000,
        'domains' => ['shop.example.com'],
        'health' => ['path' => '/up', 'expected_status' => 200],
        'limits' => ['cpu_millis' => 1000, 'memory_mb' => 512],
    ], $deployOverrides);

    $live = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $web->id,
        'user_id' => $workspace->owner_id,
        'kind' => 'deploy',
        'service' => 'shop',
        'state' => 'succeeded',
        'log' => [],
        'result' => ['replicas' => 2, 'port' => 21000, 'commit' => str_repeat('a', 40)],
        'finished_at' => now()->subHour(),
        'command' => ['job' => $jobSpec],
    ]);
    $live->forceFill(['created_at' => now()->subHour()])->save();

    $web->forceFill(['app_settings' => [
        'shop' => ['limits' => ['cpus' => 1.0, 'memory_mb' => 512]],
    ]])->save();

    $project = new Project(['name' => 'Shop']);
    $project->forceFill(['workspace_id' => $workspace->id])->save();
    (new ProjectNode(['machine_id' => $web->id, 'name' => 'shop', 'kind' => 'app']))
        ->forceFill(['project_id' => $project->id])->save();
    foreach ([[$web, 2], [$b, 3], [$c, 4]] as [$m, $host]) {
        (new ProjectMachine)->forceFill([
            'project_id' => $project->id,
            'machine_id' => $m->id,
            'host' => $host,
            'listen_port' => ProjectMachine::FIRST_PORT + $host,
            'public_key' => base64_encode(str_pad((string) $host, 32, 'm')),
            'state' => 'up',
        ])->save();
    }

    return [
        'workspace' => $workspace,
        'web' => $web,
        'b' => $b,
        'c' => $c,
        'live' => $live,
        'url' => $workspace->url("/machines/{$web->id}/apps/shop/scaling"),
    ];
}

function seedSamples(Machine $machine, array $keys, int $now, float $cpu, int $memMb, int $minutes = 11): void
{
    $rows = [];
    for ($ago = $minutes * 60; $ago >= 0; $ago -= 30) {
        foreach ($keys as $key) {
            $rows[] = [
                'machine_id' => $machine->id,
                'service' => $key,
                'ts' => $now - $ago,
                'cpu' => $cpu,
                'mem_used' => $memMb * 1048576,
            ];
        }
    }
    ServiceSample::query()->insert($rows);
}

test('coordinated multi-node rollout stages all nodes before switching traffic together, and aborts safely on failure', function () {
    $env = roadmapSetup();
    $web = $env['web'];
    $b = $env['b'];
    $c = $env['c'];

    $web->forceFill(['app_settings' => [
        'shop' => [
            'limits' => ['cpus' => 1.0, 'memory_mb' => 512],
            'scaling' => ['mode' => 'manual', 'replicas' => 4, 'nodes' => [$b->id, $c->id], 'coordinated_rollout' => true],
        ],
    ]])->save();

    $rowB = AppRemote::query()->create([
        'machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id,
        'release_id' => $env['live']->id, 'replicas' => 1, 'target' => 1, 'ports' => [21001], 'state' => 'serving',
    ]);
    $rowC = AppRemote::query()->create([
        'machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $c->id,
        'release_id' => $env['live']->id, 'replicas' => 1, 'target' => 1, 'ports' => [21002], 'state' => 'serving',
    ]);

    // New release deploys on entry machine -> triggers roll() across b and c.
    $next = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $env['workspace']->owner_id,
        'kind' => 'deploy', 'service' => 'shop', 'state' => 'succeeded', 'log' => [],
        'result' => ['replicas' => 2, 'port' => 21010, 'commit' => str_repeat('b', 40)],
        'finished_at' => now(),
        'command' => ['job' => [...$env['live']->command['job'], 'commit' => str_repeat('b', 40)]],
    ]);

    app(AppNodes::class)->jobFinished($next);
    $rowB->refresh();
    $rowC->refresh();
    expect($rowB->state)->toBe('rolling')->and($rowC->state)->toBe('rolling');

    // Node B finishes deploy + expose while Node C is still rolling -> Node B waits in roll_staged (no upstreams pushed yet!).
    $jobB = DaemonJob::query()->findOrFail($rowB->job_id);
    $jobB->forceFill(['state' => 'succeeded', 'result' => ['port' => 22001, 'copies' => [], 'commit' => str_repeat('b', 40)]])->save();
    app(AppNodes::class)->jobFinished($jobB);
    $rowB->refresh();
    expect($rowB->state)->toBe('roll_exposing');

    $netB = DaemonJob::query()->findOrFail($rowB->job_id);
    $netB->forceFill(['state' => 'succeeded'])->save();
    app(AppNodes::class)->networkFinished($netB, $env['workspace']->owner);
    $rowB->refresh();
    expect($rowB->state)->toBe('roll_staged')
        ->and($rowB->ports)->toBe([21001])
        ->and($rowB->pending_ports)->toBe([22001])
        ->and(DaemonJob::query()->where('machine_id', $web->id)->where('kind', 'upstreams')->count())->toBe(0);

    // Node C finishes deploy + expose -> BOTH switch together in one atomic upstreams job!
    $jobC = DaemonJob::query()->findOrFail($rowC->job_id);
    $jobC->forceFill(['state' => 'succeeded', 'result' => ['port' => 22002, 'copies' => [], 'commit' => str_repeat('b', 40)]])->save();
    app(AppNodes::class)->jobFinished($jobC);
    $rowC->refresh();
    $netC = DaemonJob::query()->findOrFail($rowC->job_id);
    $netC->forceFill(['state' => 'succeeded'])->save();
    app(AppNodes::class)->networkFinished($netC, $env['workspace']->owner);

    $rowB->refresh();
    $rowC->refresh();
    expect($rowB->state)->toBe('swapping')
        ->and($rowC->state)->toBe('swapping')
        ->and($rowB->ports)->toBe([22001])
        ->and($rowC->ports)->toBe([22002])
        ->and($rowB->job_id)->toBe($rowC->job_id)
        ->and(DaemonJob::query()->where('machine_id', $web->id)->where('kind', 'upstreams')->count())->toBe(1);
});

test('coordinated rollout aborts cleanly and keeps staged siblings on live release when one node fails', function () {
    $env = roadmapSetup();
    $web = $env['web'];
    $b = $env['b'];
    $c = $env['c'];

    $web->forceFill(['app_settings' => [
        'shop' => [
            'limits' => ['cpus' => 1.0, 'memory_mb' => 512],
            'scaling' => ['mode' => 'manual', 'replicas' => 4, 'nodes' => [$b->id, $c->id], 'coordinated_rollout' => true],
        ],
    ]])->save();

    $releaseId = (string) Str::uuid();
    $rowB = AppRemote::query()->create([
        'machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id,
        'release_id' => $releaseId, 'replicas' => 1, 'target' => 1, 'ports' => [21001], 'pending_ports' => [22001], 'state' => 'roll_staged',
    ]);
    $jobC = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $c->id, 'user_id' => $env['workspace']->owner_id,
        'kind' => 'deploy', 'service' => 'shop', 'state' => 'failed', 'error' => ['message' => 'Health check timed out'], 'log' => [],
    ]);
    $rowC = AppRemote::query()->create([
        'machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $c->id,
        'release_id' => $releaseId, 'replicas' => 1, 'target' => 1, 'ports' => [21002], 'job_id' => $jobC->id, 'state' => 'rolling',
    ]);

    app(AppNodes::class)->jobFinished($jobC);
    $rowB->refresh();
    $rowC->refresh();

    $retireJob = DaemonJob::query()->where('machine_id', $b->id)->where('kind', 'retire')->first();
    expect($rowC->state)->toBe('evicting')
        ->and($rowB->state)->toBe('serving')
        ->and($rowB->release_id)->toBeNull()
        ->and($rowB->ports)->toBe([21001])
        ->and($rowB->pending_ports)->toBeNull()
        ->and($retireJob)->not->toBeNull()
        ->and($retireJob->command['job']['rollback'] ?? false)->toBeTrue();
});

test('autoscaler scales up on memory %, RPS/copy, or p95 latency and only scales down when all enabled triggers are cool', function () {
    $env = roadmapSetup();
    $web = $env['web'];
    $now = now()->getTimestamp();

    // 1. Memory trigger fires even when CPU is low (10% CPU, 90% memory vs 75% target).
    $web->forceFill(['app_settings' => [
        'shop' => [
            'limits' => ['cpus' => 1.0, 'memory_mb' => 512],
            'scaling' => ['mode' => 'auto', 'min' => 1, 'max' => 6, 'cpu_target' => 70, 'memory_target' => 75, 'max_step' => 2],
        ],
    ]])->save();
    seedSamples($web, ['docker:shop-1', 'docker:shop-2'], $now, cpu: 5.0, memMb: 460);

    $decision = app(Autoscaler::class)->decide($web, 'shop', $now);
    expect($decision['action'])->toBe('up')
        ->and($decision['to'])->toBe(3)
        ->and($decision['reason']->english())->toContain('Memory averaged');

    // 2. RPS trigger fires when traffic exceeds rps_target (1200 req/min / 60 / 2 copies = 10 RPS/copy vs 6 target).
    ServiceSample::query()->delete();
    seedSamples($web, ['docker:shop-1', 'docker:shop-2'], $now, cpu: 5.0, memMb: 120);
    $web->forceFill(['app_settings' => [
        'shop' => [
            'limits' => ['cpus' => 1.0, 'memory_mb' => 512],
            'scaling' => ['mode' => 'auto', 'min' => 1, 'max' => 6, 'cpu_target' => 70, 'rps_target' => 6],
        ],
    ]])->save();
    TrafficRollup::query()->create([
        'machine_id' => $web->id, 'site' => TrafficRollup::siteOf('shop'),
        'bucket' => intdiv($now - 60, 60) * 60, 'seconds' => 60, 'requests' => 1200, 'p95_ms' => 45.0,
    ]);

    $decision = app(Autoscaler::class)->decide($web, 'shop', $now);
    expect($decision['action'])->toBe('up')
        ->and($decision['reason']->english())->toContain('Traffic averaged');

    // 3. p95 latency trigger fires when p95 > target.
    TrafficRollup::query()->delete();
    $web->forceFill(['app_settings' => [
        'shop' => [
            'limits' => ['cpus' => 1.0, 'memory_mb' => 512],
            'scaling' => ['mode' => 'auto', 'min' => 1, 'max' => 6, 'cpu_target' => 70, 'p95_target_ms' => 200],
        ],
    ]])->save();
    TrafficRollup::query()->create([
        'machine_id' => $web->id, 'site' => TrafficRollup::siteOf('shop'),
        'bucket' => intdiv($now - 60, 60) * 60, 'seconds' => 60, 'requests' => 120, 'p95_ms' => 350.0,
    ]);

    $decision = app(Autoscaler::class)->decide($web, 'shop', $now);
    expect($decision['action'])->toBe('up')
        ->and($decision['reason']->english())->toContain('p95 response time');

    // 4. Scale-down holds when CPU is cool (5%) but memory is still warm (70% * 2/1 = 140% > 75% * 0.9).
    ServiceSample::query()->delete();
    TrafficRollup::query()->delete();
    seedSamples($web, ['docker:shop-1', 'docker:shop-2'], $now, cpu: 5.0, memMb: 358);
    $web->forceFill(['app_settings' => [
        'shop' => [
            'limits' => ['cpus' => 1.0, 'memory_mb' => 512],
            'scaling' => ['mode' => 'auto', 'min' => 1, 'max' => 6, 'cpu_target' => 70, 'memory_target' => 75],
        ],
    ]])->save();

    $decision = app(Autoscaler::class)->decide($web, 'shop', $now);
    expect($decision['action'])->toBe('hold');
});

test('read-only volumes allow scaling automatically, while read-write volumes require explicit shared storage confirmation', function () {
    // Read-only volume -> allowed out of the box.
    $ro = roadmapSetup(['volumes' => [['name' => 'config', 'path' => '/etc/app', 'read_only' => true]]]);
    $this->actingAs($ro['workspace']->owner)->putJson($ro['url'], [
        'mode' => 'manual',
        'replicas' => 3,
    ])->assertOk()->assertJsonPath('setting.replicas', 3);

    // Read-write volume -> refused until shared_storage is explicitly confirmed.
    $rw = roadmapSetup(['volumes' => [['name' => 'uploads', 'path' => '/data']]]);
    $this->actingAs($rw['workspace']->owner)->putJson($rw['url'], [
        'mode' => 'manual',
        'replicas' => 3,
    ])->assertUnprocessable();

    $this->actingAs($rw['workspace']->owner)->putJson($rw['url'], [
        'mode' => 'manual',
        'replicas' => 3,
        'shared_storage' => true,
    ])->assertOk()->assertJsonPath('setting.sharedStorage', true);

    $scaleJob = DaemonJob::query()->where('machine_id', $rw['web']->id)->where('kind', 'scale')->latest()->first();
    expect($scaleJob->command['job']['shared_storage'] ?? null)->toBeTrue();
});

test('Compose apps allow scaling a chosen stateless service while refusing database services', function () {
    $env = roadmapSetup(['compose_file' => 'compose.yaml']);

    // Without compose_service -> refused with guidance.
    $this->actingAs($env['workspace']->owner)->putJson($env['url'], [
        'mode' => 'manual',
        'replicas' => 3,
    ])->assertUnprocessable();

    // Database service name -> refused.
    $this->actingAs($env['workspace']->owner)->putJson($env['url'], [
        'mode' => 'manual',
        'replicas' => 3,
        'compose_service' => 'postgres',
    ])->assertUnprocessable();

    // Stateless web/API service -> allowed and passed through to the scale job.
    $this->actingAs($env['workspace']->owner)->putJson($env['url'], [
        'mode' => 'manual',
        'replicas' => 3,
        'compose_service' => 'web',
    ])->assertOk()->assertJsonPath('setting.composeService', 'web');

    $scaleJob = DaemonJob::query()->where('machine_id', $env['web']->id)->where('kind', 'scale')->latest()->first();
    expect($scaleJob->command['job']['compose_service'] ?? null)->toBe('web');
});

test('autoscaler at 1 copy with memory and RPS targets never throws DivisionByZeroError', function () {
    $env = roadmapSetup();
    $web = $env['web'];
    $now = now()->getTimestamp();

    // Only 1 copy running on entry machine, min=1, with memory + RPS + p95 targets enabled.
    $env['live']->forceFill(['result' => ['replicas' => 1, 'port' => 21000, 'commit' => str_repeat('a', 40)]])->save();
    $web->forceFill([
        'inventory' => [
            'complete' => true,
            'services' => [[
                'key' => 'docker:shop-1',
                'name' => 'serveros-shop-'.str_repeat('a', 12),
                'kind' => 'container',
                'status' => 'running',
            ]],
        ],
        'app_settings' => [
            'shop' => [
                'limits' => ['cpus' => 1.0, 'memory_mb' => 512],
                'scaling' => [
                    'mode' => 'auto',
                    'min' => 1,
                    'max' => 4,
                    'cpu_target' => 70,
                    'memory_target' => 75,
                    'rps_target' => 50,
                    'p95_target_ms' => 200,
                ],
            ],
        ],
    ])->save();

    seedSamples($web, ['docker:shop-1'], $now, cpu: 10.0, memMb: 120);
    TrafficRollup::query()->create([
        'machine_id' => $web->id, 'site' => TrafficRollup::siteOf('shop'),
        'bucket' => intdiv($now - 60, 60) * 60, 'seconds' => 60, 'requests' => 300, 'p95_ms' => 40.0,
    ]);

    $decision = app(Autoscaler::class)->decide($web, 'shop', $now);
    expect($decision)->not->toBeNull()
        ->and($decision['action'])->toBe('hold')
        ->and($decision['from'])->toBe(1);
});

test('a Compose app’s copies are its scaled service’s containers, named by Compose', function () {
    $env = roadmapSetup(['compose_file' => 'compose.yaml']);
    $web = $env['web'];
    $web->forceFill([
        'inventory' => ['complete' => true, 'services' => [
            ['key' => 'docker:web-1', 'name' => 'serveros-shop-web-1', 'status' => 'running'],
            ['key' => 'docker:web-2', 'name' => 'serveros-shop-web-2', 'status' => 'running'],
            ['key' => 'docker:web-3', 'name' => '/x1', 'compose_service' => 'web', 'compose_project' => 'shop', 'status' => 'running'],
            ['key' => 'docker:db-1', 'name' => 'serveros-shop-postgres-1', 'status' => 'running'],
            ['key' => 'docker:other', 'name' => 'serveros-blog-web-1', 'status' => 'running'],
            ['key' => 'docker:web-4', 'name' => 'serveros-shop-web-4', 'status' => 'exited'],
        ]],
        'app_settings' => ['shop' => ['scaling' => ['mode' => 'auto', 'min' => 1, 'max' => 4, 'cpu_target' => 70, 'compose_service' => 'web']]],
    ])->save();

    expect(AppScaling::containers($web, 'shop'))->toBe(['docker:web-1', 'docker:web-2', 'docker:web-3']);
});

test('traffic counts requests the machines with copies serve directly behind Cloudflare, cloud or external load balancers', function () {
    $env = roadmapSetup();
    $web = $env['web'];
    $now = now()->getTimestamp();
    AppRemote::query()->create(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $env['b']->id, 'replicas' => 2, 'target' => 2, 'ports' => [21001, 21002], 'state' => 'serving']);
    foreach ([$web, $env['b']] as $m) {
        TrafficRollup::query()->create(['machine_id' => $m->id, 'site' => TrafficRollup::siteOf('shop'), 'bucket' => intdiv($now - 60, 60) * 60, 'seconds' => 60, 'requests' => 1200, 'p95_ms' => 40.0]);
    }

    // Behind the entry's own proxy only its requests count: the worker's proxy serves none.
    expect(Autoscaler::traffic($web, 'shop', 4, $now)['rps'])->toBe(5.0);

    $web->forceFill(['app_settings' => ['shop' => ['scaling' => ['mode' => 'auto', 'min' => 1, 'max' => 6, 'cpu_target' => 70, 'lb' => ['driver' => 'external']]]]])->save();
    expect(Autoscaler::traffic($web, 'shop', 4, $now)['rps'])->toBe(10.0);
});

test('a scaling save keeps load balancer settings saved after it read the machine', function () {
    $env = roadmapSetup();
    $stale = $env['web']->fresh();

    // A load balancer save commits in between.
    AppScaling::changeSettings($env['web']->fresh(), 'shop', function (array $settings) {
        $settings['scaling'] = [...($settings['scaling'] ?? []), 'lb' => ['driver' => 'external']];

        return $settings;
    });

    $save = new ReflectionMethod(AppScaling::class, 'save');
    $save->invoke(app(AppScaling::class), $stale, 'shop', ['mode' => 'manual', 'replicas' => AppScaling::total($stale, 'shop')], $env['workspace']->owner);

    $settings = $env['web']->fresh()->app_settings['shop'];
    expect($settings['scaling']['lb']['driver'] ?? null)->toBe('external')
        ->and($settings['scaling']['mode'])->toBe('manual')
        ->and($settings['limits'])->toBe(['cpus' => 1, 'memory_mb' => 512]);
});

test('turning scaling off keeps the load balancer and cloud worker settings when the scale job is refused', function () {
    $env = roadmapSetup();
    $lb = ['driver' => 'external', 'config' => ['address' => 'lb.example.com']];
    $elastic = ['enabled' => true, 'integration_id' => 7, 'max' => 3];
    AppScaling::changeSettings($env['web']->fresh(), 'shop', function (array $settings) use ($lb, $elastic) {
        $settings['scaling'] = ['mode' => 'manual', 'replicas' => 2, 'user_id' => 1, 'lb' => $lb, 'elastic' => $elastic];

        return $settings;
    });
    $row = AppLoadBalancer::query()->create([
        'machine_id' => $env['web']->id, 'workspace_id' => $env['workspace']->id, 'service' => 'shop',
        'driver' => 'external', 'state' => 'active',
    ]);
    $this->partialMock(DaemonJobQueue::class, fn ($mock) => $mock->shouldReceive('queue')->andThrow(new RuntimeException('The machine is offline.')));

    $save = new ReflectionMethod(AppScaling::class, 'save');
    expect(fn () => $save->invoke(app(AppScaling::class), $env['web']->fresh(), 'shop', ['mode' => 'off'], $env['workspace']->owner))
        ->toThrow(ValidationException::class);

    $scaling = $env['web']->fresh()->app_settings['shop']['scaling'] ?? [];
    expect($scaling['mode'] ?? null)->toBe('manual')
        ->and($scaling['lb'] ?? null)->toBe($lb)
        ->and($scaling['elastic'] ?? null)->toBe($elastic)
        ->and(AppLoadBalancer::query()->find($row->id))->not->toBeNull();
});

test('review 203-4: read-only volumes, shared storage and coordinated rollouts wait for a daemon release that has them', function () {
    $gatesOff = function () {
        config()->set('daemon.read_only_volumes_since', null);
        config()->set('daemon.shared_storage_since', null);
        config()->set('daemon.coordinated_rollout_since', null);
    };

    // A read-only volume counts as read-write: an older daemon mounts it so.
    $ro = roadmapSetup(['volumes' => [['name' => 'config', 'path' => '/etc/app', 'read_only' => true]]]);
    $gatesOff();
    $this->actingAs($ro['workspace']->owner)->putJson($ro['url'], ['mode' => 'manual', 'replicas' => 3])
        ->assertUnprocessable();

    // Shared storage and coordinated rollouts can't be turned on.
    $rw = roadmapSetup(['volumes' => [['name' => 'uploads', 'path' => '/data']]]);
    $gatesOff();
    $this->actingAs($rw['workspace']->owner)->putJson($rw['url'], ['mode' => 'manual', 'replicas' => 3, 'shared_storage' => true])
        ->assertUnprocessable()->assertJsonPath('errors.shared_storage.0', 'Copies on shared storage aren’t available yet: no ServerOS daemon release has them.');
    $plain = roadmapSetup();
    $gatesOff();
    $this->actingAs($plain['workspace']->owner)->putJson($plain['url'], ['mode' => 'manual', 'replicas' => 2, 'coordinated_rollout' => true])
        ->assertUnprocessable()->assertJsonPath('errors.coordinated_rollout.0', 'Staging a release on every machine first isn’t available yet: no ServerOS daemon release has it.');
    // A release has it, but not this machine's: then updating helps.
    config()->set('daemon.coordinated_rollout_since', '0.1.1-pre.99');
    $this->actingAs($plain['workspace']->owner)->putJson($plain['url'], ['mode' => 'manual', 'replicas' => 2, 'coordinated_rollout' => true])
        ->assertUnprocessable()->assertJsonPath('errors.coordinated_rollout.0', fn (string $m) => str_contains($m, 'serverosd update'));
    config()->set('daemon.coordinated_rollout_since', null);

    // No job carries one of them to a daemon without it.
    $web = $plain['web']->fresh();
    $owner = $plain['workspace']->owner;
    $queue = app(DaemonJobQueue::class);
    $refused = [
        'deploy' => [...$plain['live']->command['job'], 'volumes' => [['name' => 'config', 'path' => '/etc/app', 'read_only' => true]]],
        'scale' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 2, 'shared_storage' => true],
        'retire' => ['type' => 'retire', 'service' => 'shop', 'rollback' => true],
    ];
    foreach ($refused as $kind => $job) {
        expect(fn () => $queue->queue($web, $owner, $kind, $job, 'shop'))->toThrow(RuntimeException::class, 'available yet');
    }
    expect(DaemonJob::query()->where('machine_id', $web->id)->whereIn('kind', ['scale', 'retire'])->exists())->toBeFalse();

    // Once a release has them, the same jobs go.
    config()->set('daemon.shared_storage_since', '0.1.1-pre.56');
    config()->set('daemon.coordinated_rollout_since', '0.1.1-pre.56');
    expect($queue->queue($web, $owner, 'retire', $refused['retire'], 'shop')->kind)->toBe('retire');
});

test('a coordinated rollout moves one machine at a time while a machine\'s daemon can\'t take a staged release back', function () {
    $env = roadmapSetup();
    config()->set('daemon.coordinated_rollout_since', '0.1.1-pre.99');
    $web = $env['web'];
    $web->forceFill(['app_settings' => [
        'shop' => [
            'limits' => ['cpus' => 1.0, 'memory_mb' => 512],
            'scaling' => ['mode' => 'manual', 'replicas' => 4, 'nodes' => [$env['b']->id, $env['c']->id], 'coordinated_rollout' => true],
        ],
    ]])->save();
    foreach ([$env['b'], $env['c']] as $i => $node) {
        AppRemote::query()->create([
            'machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $node->id,
            'release_id' => $env['live']->id, 'replicas' => 1, 'target' => 1, 'ports' => [21001 + $i], 'state' => 'serving',
        ]);
    }
    $next = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $env['workspace']->owner_id,
        'kind' => 'deploy', 'service' => 'shop', 'state' => 'succeeded', 'log' => [],
        'result' => ['replicas' => 2, 'port' => 21010, 'commit' => str_repeat('b', 40)],
        'finished_at' => now(),
        'command' => ['job' => [...$env['live']->command['job'], 'commit' => str_repeat('b', 40)]],
    ]);
    app(AppNodes::class)->jobFinished($next);
    $rowB = AppRemote::query()->where('node_machine_id', $env['b']->id)->firstOrFail();
    $jobB = DaemonJob::query()->findOrFail($rowB->job_id);
    $jobB->forceFill(['state' => 'succeeded', 'result' => ['port' => 22001, 'copies' => [], 'commit' => str_repeat('b', 40)]])->save();
    app(AppNodes::class)->jobFinished($jobB);
    $netB = DaemonJob::query()->findOrFail($rowB->fresh()->job_id);
    $netB->forceFill(['state' => 'succeeded'])->save();
    app(AppNodes::class)->networkFinished($netB, $env['workspace']->owner);

    // Not staged to wait for c: b moves over on its own.
    expect($rowB->fresh()->state)->toBe('swapping');
});
