<?php

use App\Enums\Plan;
use App\Models\AppRemote;
use App\Models\AppScalingEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectMachine;
use App\Models\ProjectNode;
use App\Models\ServiceSample;
use App\Models\Workspace;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\Autoscaler;
use App\Support\Projects\ProjectNetwork;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const NODES_COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const NODES_NEXT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

/** @return array{workspace: Workspace, web: Machine, b: Machine, c: Machine, project: Project, live: DaemonJob, url: string} */
function nodesSetup(string $version = '0.1.1-pre.55'): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = function (string $name, int $memoryGb, int $usedMb) use ($workspace, $version) {
        $m = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => '203.0.113.'.random_int(2, 250)]);
        $m->forceFill([
            'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => $version, 'proxy' => 'caddy',
            'facts' => ['cpu_cores' => 4, 'memory_bytes' => $memoryGb * 1024 ** 3], 'memory_used_mb' => $usedMb,
        ])->save();

        return $m;
    };
    // web has little room left; b has the most, c some.
    $web = $machine('web-1', 4, 3000);
    $b = $machine('worker-b', 16, 1000);
    $c = $machine('worker-c', 8, 1000);

    $live = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'succeeded', 'log' => [], 'result' => ['replicas' => 1, 'port' => 21000, 'commit' => NODES_COMMIT], 'finished_at' => now()->subHour(),
        'command' => ['job' => [
            'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => NODES_COMMIT, 'port' => 3000,
            'env' => ['APP_KEY' => 'base64:secret'], 'domains' => ['shop.example.com'], 'health' => ['path' => '/up', 'expected_status' => 200],
            'release_command' => 'php artisan migrate --force', 'post_deploy_command' => 'php artisan queue:restart',
            'limits' => ['cpu_millis' => 1000, 'memory_mb' => 512],
        ]],
    ]);
    $live->forceFill(['created_at' => now()->subHour()])->save();
    $settings = $web->app_settings ?? [];
    $settings['shop'] = ['limits' => ['cpus' => 1.0, 'memory_mb' => 512]];
    $web->forceFill(['app_settings' => $settings])->save();

    $project = new Project(['name' => 'Shop']);
    $project->forceFill(['workspace_id' => $workspace->id])->save();
    $node = new ProjectNode(['machine_id' => $web->id, 'name' => 'shop', 'kind' => 'app']);
    $node->forceFill(['project_id' => $project->id])->save();
    foreach ([[$web, 2], [$b, 3], [$c, 4]] as [$m, $host]) {
        (new ProjectMachine)->forceFill([
            'project_id' => $project->id, 'machine_id' => $m->id, 'host' => $host, 'listen_port' => 51820,
            'state' => 'up', 'public_key' => base64_encode(str_repeat(chr($host), 32)),
        ])->save();
    }

    return ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'live' => $live,
        'url' => $workspace->url().'/machines/'.$web->id.'/apps/shop/scaling'];
}

/** @return list<array{machine: string, job: array<string, mixed>}> */
function nodeCommands(?string $type = null): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $r) => str_ends_with($r->url(), '/commands'))
        ->map(fn (GatewayRequest $r) => ['machine' => explode('/', $r->url())[4] ?? '', 'job' => json_decode($r->body(), true)['command']['job']])
        ->filter(fn (array $c) => $type === null || $c['job']['type'] === $type)
        ->values()
        ->all();
}

/** Finishes the newest job of `kind` on a machine, as its daemon would answer, and runs the panel's follow-ups. */
function finishNodeJob(Machine $machine, string $kind, array $result = [], string $state = 'succeeded', ?array $error = null): DaemonJob
{
    $job = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', $kind)->whereIn('state', ['queued', 'running'])->latest()->first();
    expect($job)->not->toBeNull("no {$kind} job on {$machine->name}");
    $job->forceFill(['state' => $state, 'result' => $result, 'error' => $error, 'finished_at' => now()])->save();
    $job = $job->fresh();
    if ($kind === 'network') {
        app(ProjectNetwork::class)->jobFinished($job);
    } else {
        app(AppNodes::class)->jobFinished($job);
    }

    return $job;
}

function remoteRow(Machine $node): ?AppRemote
{
    return AppRemote::query()->where('node_machine_id', $node->id)->first();
}

test('copies go to the machine with the most room, and are added to the proxy only once that machine offers them', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'project' => $project, 'url' => $url, 'live' => $live] = nodesSetup();

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3, 'nodes' => [$b->id]])->assertOk();

    // web has no room (4 GB, 3 GB used): both new copies go to b.
    $deploy = nodeCommands('deploy');
    expect($deploy)->toHaveCount(1)
        ->and($deploy[0]['machine'])->toBe($b->uid);
    $spec = $deploy[0]['job'];
    expect($spec)->toMatchArray(['service' => 'shop', 'commit' => NODES_COMMIT, 'elsewhere' => true, 'keep_previous' => false, 'replicas' => 2, 'snapshot_before' => false])
        ->and($spec)->not->toHaveKeys(['domains', 'release_command', 'post_deploy_command', 'https'])
        ->and($spec['env'])->toBe(['APP_KEY' => 'base64:secret'])
        ->and($spec['limits'])->toBe(['cpu_millis' => 1000, 'memory_mb' => 512]);
    expect(remoteRow($b)->state)->toBe('starting')
        ->and(nodeCommands('upstreams'))->toBe([]);
    $event = AppScalingEvent::query()->latest('id')->first();
    expect($event->reason)->toBe('Set to 3 copies. 2 on worker-b.');

    // b answers with its ports: it offers them on the project network.
    finishNodeJob($b, 'deploy', ['commit' => NODES_COMMIT, 'port' => 23001, 'copies' => [['container' => 'serveros-shop-aaaaaaaaaaaa-c2', 'port' => 23002]], 'replicas' => 2]);
    expect(remoteRow($b)->only(['state', 'pending_ports', 'replicas']))->toBe(['state' => 'exposing', 'pending_ports' => [23001, 23002], 'replicas' => 2]);
    $network = collect(nodeCommands('network'))->last(fn ($c) => $c['machine'] === $b->uid)['job'];
    expect($network['expose'])->toBe([['port' => 23001, 'target' => '127.0.0.1:23001'], ['port' => 23002, 'target' => '127.0.0.1:23002']])
        ->and(nodeCommands('upstreams'))->toBe([]);

    // Offered: web's proxy sends to them.
    finishNodeJob($b, 'network', ['public_key' => base64_encode(str_repeat(chr(3), 32))]);
    $prefix = $project->prefix();
    expect(remoteRow($b)->state)->toBe('serving')
        ->and(nodeCommands('upstreams'))->toHaveCount(1)
        ->and(nodeCommands('upstreams')[0])->toBe(['machine' => $web->uid, 'job' => ['type' => 'upstreams', 'service' => 'shop', 'remote' => ["{$prefix}.3:23001", "{$prefix}.3:23002"]]])
        ->and(AppScaling::total($web->fresh(), 'shop'))->toBe(3);
});

test('fewer copies on a machine are taken out of the proxy before they stop, and 0 removes the machine', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'project' => $project, 'live' => $live] = nodesSetup();
    $prefix = $project->prefix();
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id, 'commit' => NODES_COMMIT, 'release_id' => $live->id,
        'replicas' => 2, 'target' => 2, 'ports' => [23001, 23002], 'state' => 'serving']);
    $nodes = app(AppNodes::class);

    $nodes->setTarget($web, 'shop', $b, 1, $workspace->owner);
    expect(remoteRow($b)->state)->toBe('draining')
        ->and(nodeCommands('upstreams')[0]['job']['remote'])->toBe(["{$prefix}.3:23001"])
        ->and(nodeCommands('scale'))->toBe([]);
    finishNodeJob($web, 'upstreams');
    expect(nodeCommands('scale')[0])->toBe(['machine' => $b->uid, 'job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 1, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true]]);
    finishNodeJob($b, 'scale', ['port' => 23001, 'copies' => [], 'replicas' => 1]);
    expect(remoteRow($b)->only(['state', 'ports', 'replicas']))->toBe(['state' => 'serving', 'ports' => [23001], 'replicas' => 1]);

    $nodes->setTarget($web, 'shop', $b, 0, $workspace->owner);
    expect(remoteRow($b)->state)->toBe('removing')
        ->and(collect(nodeCommands('upstreams'))->last()['job']['remote'])->toBe([]);
    finishNodeJob($web, 'upstreams');
    expect(collect(nodeCommands('scale'))->last()['job']['replicas'])->toBe(0);
    finishNodeJob($b, 'scale', ['replicas' => 0]);
    expect(remoteRow($b))->toBeNull()
        ->and(collect(nodeCommands('network'))->last(fn ($c) => $c['machine'] === $b->uid)['job']['expose'])->toBe([]);
});

test('a new version on the app’s machine is followed on the others without a gap: start beside, offer, swap, retire', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'project' => $project, 'live' => $live] = nodesSetup();
    $prefix = $project->prefix();
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id, 'commit' => NODES_COMMIT, 'release_id' => $live->id,
        'replicas' => 1, 'target' => 1, 'ports' => [23001], 'state' => 'serving']);

    // web deploys the next version.
    $deploy = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'succeeded', 'log' => [], 'result' => ['replicas' => 1, 'port' => 21100, 'commit' => NODES_NEXT], 'finished_at' => now(),
        'command' => ['job' => [...DaemonJob::query()->where('service', 'shop')->oldest()->first()->command['job'], 'commit' => NODES_NEXT]],
    ]);
    app(AppNodes::class)->jobFinished($deploy);

    $roll = collect(nodeCommands('deploy'))->last()['job'];
    expect($roll)->toMatchArray(['commit' => NODES_NEXT, 'keep_previous' => true, 'replicas' => 1, 'elsewhere' => true])
        ->and(remoteRow($b)->state)->toBe('rolling');

    finishNodeJob($b, 'deploy', ['commit' => NODES_NEXT, 'port' => 23500, 'copies' => [], 'replicas' => 1]);
    expect(remoteRow($b)->state)->toBe('roll_exposing')
        // Both versions offered until the swap.
        ->and(collect(nodeCommands('network'))->last(fn ($c) => $c['machine'] === $b->uid)['job']['expose'])->toBe([
            ['port' => 23001, 'target' => '127.0.0.1:23001'], ['port' => 23500, 'target' => '127.0.0.1:23500'],
        ]);
    finishNodeJob($b, 'network', ['public_key' => base64_encode(str_repeat(chr(3), 32))]);
    expect(remoteRow($b)->only(['state', 'ports', 'old_ports']))->toBe(['state' => 'swapping', 'ports' => [23500], 'old_ports' => [23001]])
        ->and(collect(nodeCommands('upstreams'))->last()['job']['remote'])->toBe(["{$prefix}.3:23500"]);

    finishNodeJob($web, 'upstreams');
    expect(collect(nodeCommands('retire'))->last())->toBe(['machine' => $b->uid, 'job' => ['type' => 'retire', 'service' => 'shop']]);
    finishNodeJob($b, 'retire', ['stopped' => ['serveros-shop-aaaaaaaaaaaa'], 'removed' => []]);
    expect(remoteRow($b)->only(['state', 'commit', 'old_ports']))->toBe(['state' => 'serving', 'commit' => NODES_NEXT, 'old_ports' => null])
        ->and(collect(nodeCommands('network'))->last(fn ($c) => $c['machine'] === $b->uid)['job']['expose'])->toBe([['port' => 23500, 'target' => '127.0.0.1:23500']]);
});

test('a machine that fails a step, or stops reporting, is taken out of the proxy and the log says why', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'live' => $live] = nodesSetup();
    $prefix = $project->prefix();
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id, 'commit' => NODES_COMMIT, 'release_id' => $live->id,
        'replicas' => 1, 'target' => 1, 'ports' => [23001], 'state' => 'serving']);
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $c->id, 'commit' => NODES_COMMIT, 'release_id' => $live->id,
        'replicas' => 1, 'target' => 1, 'ports' => [24001], 'state' => 'serving']);

    // A scale up on c fails: its copy there stops being sent requests.
    app(AppNodes::class)->setTarget($web, 'shop', $c, 2, $workspace->owner);
    finishNodeJob($c, 'scale', state: 'failed', error: ['phase' => 'memory', 'message' => 'none fit']);
    // Out of the proxy first; stopped only once that's done.
    expect(remoteRow($c)->only(['state', 'ports', 'error']))->toBe(['state' => 'evicting', 'ports' => [], 'error' => 'none fit'])
        ->and(collect(nodeCommands('upstreams'))->last()['job']['remote'])->toBe(["{$prefix}.3:23001"])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('Copies on worker-c: none fit')
        ->and(collect(nodeCommands('scale'))->filter(fn ($c) => $c['job']['replicas'] === 0))->toBeEmpty();
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($c)->state)->toBe('failed')
        ->and(collect(nodeCommands('scale'))->last())->toBe(['machine' => $c->uid, 'job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 0, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true]]);

    // b goes quiet.
    $b->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    expect(app(AppNodes::class)->checkNodes())->toBe(1)
        ->and(remoteRow($b)->state)->toBe('lost')
        ->and(collect(nodeCommands('upstreams'))->last()['job']['remote'])->toBe([])
        ->and(AppScaling::total($web->fresh(), 'shop'))->toBe(1);
});

test('machines outside the app’s project, or with an old daemon, are refused, as is an app in no project', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'url' => $url, 'live' => $live] = nodesSetup();
    $other = Machine::factory()->for($workspace)->create(['name' => 'elsewhere']);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2, 'nodes' => [$other->id]])->assertUnprocessable()
        ->assertJsonValidationErrors(['nodes' => 'Pick machines of the app’s project whose private network is up.']);
    $b->forceFill(['daemon_version' => '0.1.1-pre.54'])->save();
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2, 'nodes' => [$b->id]])->assertUnprocessable()
        ->assertJsonValidationErrors(['nodes' => 'worker-b’s daemon is too old to run copies for another machine. It updates itself, or run “sudo serverosd update” on the server.']);

    ProjectNode::query()->delete();
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2, 'nodes' => [$b->id]])->assertUnprocessable()
        ->assertJsonValidationErrors(['nodes' => 'Copies on other machines share a project’s private network. Add shop to a project first.']);
    expect(nodeCommands('deploy'))->toBe([]);
});

test('the autoscaler counts every machine’s copies, their CPU together, and spills over to the machine with room', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live] = nodesSetup();
    $settings = $web->app_settings;
    $settings['shop']['scaling'] = ['mode' => 'auto', 'min' => 1, 'max' => 8, 'cpu_target' => 60, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id, $c->id]];
    $web->forceFill(['app_settings' => $settings])->save();
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id, 'commit' => NODES_COMMIT, 'release_id' => $live->id,
        'replicas' => 1, 'target' => 1, 'ports' => [23001], 'state' => 'serving']);

    // One copy on each of web and b, each at 120% of its CPU.
    $seed = function (Machine $machine, string $key, string $name, float $cpu) {
        $machine->forceFill(['inventory' => ['services' => [['key' => $key, 'name' => $name, 'kind' => 'app', 'status' => 'running', 'details' => []]]],
            'service_stats' => [$key => ['cpu' => $cpu, 'memUsed' => 200 * 1024 * 1024]]])->save();
        $rows = [];
        for ($ago = 0; $ago <= 600; $ago += 15) {
            $rows[] = ['machine_id' => $machine->id, 'service' => $key, 'ts' => now()->getTimestamp() - $ago, 'cpu' => $cpu];
        }
        ServiceSample::query()->insert($rows);
    };
    $seed($web, 'docker:web000000001', 'serveros-shop-aaaaaaaaaaaa', 30.0);
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $b->id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'succeeded', 'log' => [],
        'trigger' => AppNodes::TRIGGER, 'result' => ['replicas' => 1], 'finished_at' => now()->subHour(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => NODES_COMMIT, 'elsewhere' => true]],
    ])->forceFill(['created_at' => now()->subHour()])->save();
    $seed($b, 'docker:b00000000001', 'serveros-shop-aaaaaaaaaaaa', 30.0);

    $decision = app(Autoscaler::class)->decide($web->fresh(), 'shop');
    expect($decision['reason'])->toStartWith('CPU averaged');
    expect($decision)->toMatchArray(['action' => 'up', 'from' => 2, 'to' => 4])
        ->and($decision['metrics']['cpu'])->toEqual(120);

    // web has no room: b, with the most, gets both new copies.
    app(Autoscaler::class)->run();
    expect(collect(nodeCommands('scale'))->last())->toBe(['machine' => $b->uid, 'job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 3, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true]])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toEndWith('3 on worker-b.');

    // While b changes, everything holds.
    expect(app(Autoscaler::class)->decide($web->fresh(), 'shop')['reason'])->toBe('Holding steady: the last change is still being made.');
});

test('the Scaling tab lists the project’s other machines and what runs on each', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'url' => $url, 'live' => $live] = nodesSetup();
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id, 'commit' => NODES_COMMIT, 'release_id' => $live->id,
        'replicas' => 2, 'target' => 2, 'ports' => [23001, 23002], 'state' => 'serving']);

    $response = $this->actingAs($workspace->owner)->getJson($url)->assertOk();
    expect($response->json('inProject'))->toBeTrue()
        ->and($response->json('running'))->toBe(3)
        ->and($response->json('here'))->toBe(1)
        ->and(collect($response->json('nodes'))->keyBy('name')->map(fn ($n) => [$n['copies'], $n['state'], $n['usable']])->all())->toBe([
            'worker-b' => [2, 'serving', true],
            'worker-c' => [0, null, true],
        ]);
});

test('a step that can’t go on stops waiting: a failed network job, or a job that never answers', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live] = nodesSetup();
    $nodes = app(AppNodes::class);

    $nodes->setTarget($web, 'shop', $b, 1, $workspace->owner);
    finishNodeJob($b, 'deploy', ['commit' => NODES_COMMIT, 'port' => 23001, 'copies' => [], 'replicas' => 1]);
    expect(remoteRow($b)->state)->toBe('exposing');
    finishNodeJob($b, 'network', state: 'failed', error: ['message' => 'wg not found']);
    expect(remoteRow($b)->only(['state', 'error']))->toBe(['state' => 'failed', 'error' => 'wg not found'])
        // Whatever started there is stopped again.
        ->and(collect(nodeCommands('scale'))->last())->toMatchArray(['machine' => $b->uid])
        ->and(collect(nodeCommands('scale'))->last()['job']['replicas'])->toBe(0)
        ->and(AppScaling::changing($web, 'shop'))->toBeFalse();

    // c's deploy finishes without the panel hearing of it.
    $nodes->setTarget($web, 'shop', $c, 1, $workspace->owner);
    DaemonJob::query()->where('machine_id', $c->id)->where('kind', 'deploy')->update(['state' => 'succeeded', 'updated_at' => now()->subMinutes(5)]);
    expect(AppScaling::changing($web, 'shop'))->toBeTrue();
    $nodes->checkNodes();
    expect(remoteRow($c)->state)->toBe('failed')
        ->and(AppScaling::changing($web, 'shop'))->toBeFalse();
});

test('more copies on a machine that runs an older version start beside it and swap, never stopping what’s sent requests', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b] = nodesSetup();
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id, 'commit' => 'cccccccccccccccccccccccccccccccccccccccc',
        'release_id' => (string) Str::uuid(), 'replicas' => 1, 'target' => 1, 'ports' => [23001], 'state' => 'serving']);

    app(AppNodes::class)->setTarget($web, 'shop', $b, 3, $workspace->owner);
    expect(nodeCommands('scale'))->toBe([])
        ->and(collect(nodeCommands('deploy'))->last()['job'])->toMatchArray(['keep_previous' => true, 'replicas' => 3, 'commit' => NODES_COMMIT])
        ->and(remoteRow($b)->state)->toBe('rolling');
});

test('a machine running its own app of the same name, or an app machine with an old daemon, is refused', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'url' => $url] = nodesSetup();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $b->id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'succeeded', 'log' => [],
        'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/other', 'commit' => NODES_NEXT]],
    ]);
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2, 'nodes' => [$b->id]])->assertUnprocessable()
        ->assertJsonValidationErrors(['nodes' => 'worker-b runs an app of its own called shop, which copies would replace.']);

    $web->forceFill(['daemon_version' => '0.1.1-pre.54'])->save();
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2, 'nodes' => [$b->id]])->assertUnprocessable()
        ->assertJsonValidationErrors(['nodes' => 'web-1’s daemon is too old to share shop’s requests with other machines. It updates itself, or run “sudo serverosd update” on the server.']);
    expect(nodeCommands('deploy'))->toBe([]);
});

test('stopping or removing the app stops its copies on other machines', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $b->id, 'commit' => NODES_COMMIT, 'release_id' => $live->id,
        'replicas' => 2, 'target' => 2, 'ports' => [23001, 23002], 'state' => 'serving']);

    app(AppNodes::class)->forget($web, 'shop', $workspace->owner);
    expect(AppRemote::query()->count())->toBe(0)
        // Started again, the app sends to its own copies only.
        ->and(collect(nodeCommands('upstreams'))->last())->toBe(['machine' => $web->uid, 'job' => ['type' => 'upstreams', 'service' => 'shop', 'remote' => []]])
        ->and(nodeCommands('scale')[0])->toBe(['machine' => $b->uid, 'job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 0, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true]])
        ->and(collect(nodeCommands('network'))->last(fn ($c) => $c['machine'] === $b->uid)['job']['expose'])->toBe([]);
});
