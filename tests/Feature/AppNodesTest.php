<?php

use App\Actions\Machines\MoveMachines;
use App\Enums\Plan;
use App\Jobs\FinishAppCopiesStep;
use App\Mcp\Tools\ServiceTools;
use App\Models\Activity;
use App\Models\AppRemote;
use App\Models\AppScalingEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectMachine;
use App\Models\ProjectNode;
use App\Models\ServiceSample;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\Autoscaler;
use App\Support\Deploys\DeployOnPush;
use App\Support\Projects\ProjectLinks;
use App\Support\Projects\ProjectNetwork;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

const NODES_COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const NODES_NEXT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

/** @return array{workspace: Workspace, web: Machine, b: Machine, c: Machine, project: Project, live: DaemonJob, url: string} */
function nodesSetup(string $version = '0.1.1-pre.55'): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.scaling_since', '0.1.1-pre.54');
    config()->set('daemon.multi_server_since', '0.1.1-pre.55');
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

    // Offered: web's proxy sends to them, and they serve once it says so.
    finishNodeJob($b, 'network', ['public_key' => base64_encode(str_repeat(chr(3), 32))]);
    $prefix = $project->prefix();
    expect(remoteRow($b)->state)->toBe('adding')
        ->and(AppScaling::changing($web->fresh(), 'shop'))->toBeTrue()
        ->and(nodeCommands('upstreams'))->toHaveCount(1)
        ->and(nodeCommands('upstreams')[0])->toBe(['machine' => $web->uid, 'job' => ['type' => 'upstreams', 'service' => 'shop', 'remote' => ["{$prefix}.3:23001", "{$prefix}.3:23002"]]]);
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($b)->state)->toBe('serving')
        ->and(AppScaling::total($web->fresh(), 'shop'))->toBe(3);
});

test('copies the proxy never took are not counted as serving: they’re taken out again, then stopped', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b] = nodesSetup();

    app(AppNodes::class)->setTarget($web, 'shop', $b, 1, $workspace->owner);
    finishNodeJob($b, 'deploy', ['commit' => NODES_COMMIT, 'port' => 23001, 'copies' => [], 'replicas' => 1]);
    finishNodeJob($b, 'network', ['public_key' => base64_encode(str_repeat(chr(3), 32))]);
    finishNodeJob($web, 'upstreams', state: 'failed', error: ['message' => 'caddy reload failed']);

    // It may have half applied: a list without them goes, and they stop once it's taken.
    expect(remoteRow($b)->only(['state', 'replicas', 'error']))->toBe(['state' => 'evicting', 'replicas' => 0, 'error' => 'caddy reload failed'])
        ->and(collect(nodeCommands('upstreams'))->last()['job']['remote'])->toBe([])
        ->and(collect(nodeCommands('scale'))->filter(fn ($c) => $c['job']['replicas'] === 0))->toBeEmpty();
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($b)->state)->toBe('failed')
        ->and(collect(nodeCommands('scale'))->last())->toMatchArray(['machine' => $b->uid])
        ->and(AppScaling::total($web->fresh(), 'shop'))->toBe(1);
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
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id, $c->id]]);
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

    DB::enableQueryLog();
    $decision = app(Autoscaler::class)->decide($web->fresh(), 'shop');
    // The copies elsewhere are read once, not for every question about them.
    $remotes = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'from "app_remotes" where "machine_id" = ?'))->count();
    DB::disableQueryLog();
    expect($remotes)->toBe(1)
        ->and($decision['reason']->english())->toStartWith('CPU averaged');
    expect($decision)->toMatchArray(['action' => 'up', 'from' => 2, 'to' => 4])
        ->and($decision['metrics']['cpu'])->toEqual(120);

    // web has no room: b, with the most, gets both new copies.
    app(Autoscaler::class)->run();
    expect(collect(nodeCommands('scale'))->last())->toBe(['machine' => $b->uid, 'job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 3, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true]])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toEndWith('3 on worker-b.');

    // While b changes, everything holds.
    expect(app(Autoscaler::class)->decide($web->fresh(), 'shop')['reason']->english())->toBe('Holding steady: the last change is still being made.');
});

test('copies started elsewhere that fail after their job succeeded count as a failed scale up', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    scaleShop($web, ['mode' => 'auto', 'min' => 1, 'max' => 8, 'cpu_target' => 60, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    liveContainer($web);
    $web->forceFill(['service_stats' => ['docker:web000000001' => ['cpu' => 30.0, 'memUsed' => 200 * 1024 * 1024]]])->save();
    $samples = [];
    for ($ago = 0; $ago <= 600; $ago += 15) {
        $samples[] = ['machine_id' => $web->id, 'service' => 'docker:web000000001', 'ts' => now()->getTimestamp() - $ago, 'cpu' => 30.0];
    }
    ServiceSample::query()->insert($samples);

    app(Autoscaler::class)->run();
    expect(collect(nodeCommands('deploy'))->last()['machine'])->toBe($b->uid);
    // b starts them, but can't offer them on the network.
    finishNodeJob($b, 'deploy', ['commit' => NODES_COMMIT, 'port' => 23001, 'copies' => [], 'replicas' => 1]);
    finishNodeJob($b, 'network', state: 'failed', error: ['message' => 'wg not found']);
    expect(remoteRow($b)->state)->toBe('failed');

    $this->travel(61)->seconds();
    $web->forceFill(['last_seen_at' => now()])->save();
    ServiceSample::query()->insert(['machine_id' => $web->id, 'service' => 'docker:web000000001', 'ts' => now()->getTimestamp(), 'cpu' => 30.0]);
    expect(app(Autoscaler::class)->decide($web->fresh(), 'shop')['reason']->english())
        ->toEndWith('Holding steady: the last scale-up failed, so it waits 2 minutes before trying again.');
});

test('a copy that stopped on the app’s own machine is started again there, counting the copies elsewhere', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    scaleShop($web, ['mode' => 'auto', 'min' => 1, 'max' => 8, 'cpu_target' => 60, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002]);
    // web ran two copies; it lists one now.
    $scaled = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $web->id, 'kind' => 'scale', 'service' => 'shop', 'state' => 'succeeded', 'log' => [],
        'result' => ['replicas' => 2], 'finished_at' => now()->subMinutes(10), 'command' => ['job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 2]]]);
    $scaled->forceFill(['created_at' => now()->subMinutes(10)])->save();
    liveContainer($web);
    $web->forceFill(['inventory_scanned_at' => now()])->save();

    expect(app(Autoscaler::class)->decide($web->fresh(), 'shop'))->toMatchArray(['action' => 'up', 'from' => 3, 'to' => 4, 'metrics' => ['restart' => true]]);
    app(Autoscaler::class)->run();
    expect(collect(nodeCommands('scale'))->map(fn ($c) => [$c['machine'], $c['job']['replicas']])->all())->toBe([[$web->uid, 2]]);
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
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id, $c->id]]);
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

function servingRow(Machine $web, Machine $node, DaemonJob $live, array $ports = [23001]): AppRemote
{
    return AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $node->id, 'commit' => NODES_COMMIT, 'release_id' => $live->id,
        'replicas' => count($ports), 'target' => count($ports), 'ports' => $ports, 'state' => 'serving']);
}

/** The app's live release on its machine, as the machine lists it. */
function liveContainer(Machine $web): void
{
    $web->forceFill(['inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
        ['key' => 'docker:web000000001', 'name' => 'serveros-shop-'.substr(NODES_COMMIT, 0, 12), 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'origin' => 'created', 'details' => ['managed' => 'true']],
    ]]])->save();
}

/** @param  array<string, mixed>  $scaling */
function scaleShop(Machine $web, array $scaling): void
{
    $settings = $web->app_settings;
    $settings['shop']['scaling'] = $scaling;
    $web->forceFill(['app_settings' => $settings])->save();
}

/** The app's machine deploys the next version, with `$spec` changed. */
function deployNext(Machine $web, array $spec = []): DaemonJob
{
    $deploy = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $web->workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'succeeded', 'log' => [], 'result' => ['replicas' => 1, 'port' => 21100, 'commit' => NODES_NEXT], 'finished_at' => now(),
        'command' => ['job' => [...DaemonJob::query()->where('machine_id', $web->id)->where('service', 'shop')->oldest()->first()->command['job'], 'commit' => NODES_NEXT, ...$spec]],
    ]);
    app(AppNodes::class)->jobFinished($deploy);

    return $deploy;
}

function stoppedOn(Machine $node): bool
{
    return collect(nodeCommands('scale'))->contains(fn ($c) => $c['machine'] === $node->uid && $c['job']['replicas'] === 0 && ($c['job']['elsewhere'] ?? false) === true);
}

/** @return list<string> */
function lastUpstreams(): array
{
    return collect(nodeCommands('upstreams'))->last()['job']['remote'] ?? [];
}

test('a machine moved to another workspace takes no copies with it, and leaves none of its own behind', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'live' => $live] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id, $c->id]]);
    servingRow($web, $b, $live);
    servingRow($web, $c, $live, [24001]);
    $other = Workspace::factory()->onPlan(Plan::Pro)->create();

    // A machine with copies moves: the app's proxy stops sending to them, then they stop.
    app(MoveMachines::class)->move(collect([$b->fresh()]), $other, $workspace->owner);
    expect(remoteRow($b)->state)->toBe('removing')
        ->and(remoteRow($c)->state)->toBe('serving')
        ->and(stoppedOn($b))->toBeFalse()
        ->and(lastUpstreams())->toBe(["{$project->prefix()}.4:24001"])
        ->and($web->fresh()->app_settings['shop']['scaling']['nodes'])->toBe([$c->id]);
    finishNodeJob($web, 'upstreams');
    expect(stoppedOn($b))->toBeTrue();
    finishNodeJob($b, 'scale', ['replicas' => 0]);
    expect(remoteRow($b))->toBeNull();

    // The app's machine moves, and keeps serving: its copies on machines it leaves stop once its proxy stops sending to them, and what it picked is cleared.
    app(MoveMachines::class)->move(collect([$web->fresh()]), $other, $workspace->owner);
    expect(remoteRow($c)->state)->toBe('removing')
        ->and(stoppedOn($c))->toBeFalse()
        ->and(lastUpstreams())->toBe([])
        ->and($web->fresh()->app_settings['shop']['scaling'])->not->toHaveKey('nodes');
    finishNodeJob($web, 'upstreams');
    expect(stoppedOn($c))->toBeTrue();
    finishNodeJob($c, 'scale', ['replicas' => 0]);
    expect(AppRemote::query()->count())->toBe(0);
});

test('copies on a machine that’s in another workspace now are never sent the next version', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    $b->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    deployNext($web);
    expect(collect(nodeCommands('deploy'))->where('machine', $b->uid))->toBeEmpty()
        ->and(remoteRow($b))->toBeNull()
        ->and(lastUpstreams())->toBe([])
        ->and(fn () => app(AppNodes::class)->setTarget($web, 'shop', $b->fresh(), 1, $workspace->owner))->toThrow(RuntimeException::class, 'worker-b is in another workspace.');
});

test('an app that stops being safe to copy has its copies taken away at its next deploy, not updated', function (array $spec, ?array $schedules) {
    ['web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    if ($schedules !== null) {
        $settings = $web->app_settings;
        $settings['shop']['schedules'] = $schedules;
        $web->forceFill(['app_settings' => $settings])->save();
    }

    deployNext($web, $spec);
    expect(collect(nodeCommands('deploy'))->where('machine', $b->uid))->toBeEmpty()
        ->and(remoteRow($b)->state)->toBe('removing')
        ->and(lastUpstreams())->toBe([])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toStartWith('Copies on worker-b are stopped rather than updated. ');
    finishNodeJob($web, 'upstreams');
    expect(stoppedOn($b))->toBeTrue();
    finishNodeJob($b, 'scale', ['replicas' => 0]);
    expect(remoteRow($b))->toBeNull();
})->with([
    'a volume' => [['volumes' => [['name' => 'data', 'path' => '/data']]], null],
    'no domain' => [['domains' => []], null],
    'a schedule' => [[], [['id' => 'nightly', 'command' => 'php artisan report', 'cron' => '0 3 * * *']]],
]);

test('every way of stopping or removing the app stops its copies elsewhere and clears its proxy', function (string $how) {
    config()->set('mcp.groups', [ServiceTools::class]);
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'project' => $project, 'live' => $live] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 2, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live);
    $owner = $workspace->owner;
    $base = $workspace->url();
    $node = ProjectNode::query()->sole();
    $name = 'serveros-shop-'.substr(NODES_COMMIT, 0, 12);
    if ($how === 'removing its environment') {
        $project->production();
        $staging = $project->environments()->create(['name' => 'Staging', 'position' => 1]);
        $node->forceFill(['environment_id' => $staging->id])->save();
    }

    match ($how) {
        'stopping it' => $this->actingAs($owner)->postJson("{$base}/machines/{$web->id}/services/app:shop/actions", ['action' => 'stop'])->assertStatus(202),
        'removing it' => $this->actingAs($owner)->postJson("{$base}/machines/{$web->id}/services/app:shop/actions", ['action' => 'remove', 'confirm' => $name])->assertStatus(202),
        'stop_service' => expect(mcpCall($workspace, mcpKey($workspace), 'stop_service', ['machine' => 'web-1', 'service' => 'docker:web000000001', 'confirm' => $name])['error'])->toBeFalse(),
        'remove_service' => expect(mcpCall($workspace, mcpKey($workspace), 'remove_service', ['machine' => 'web-1', 'service' => 'docker:web000000001', 'confirm' => $name])['error'])->toBeFalse(),
        'removing its environment' => $this->actingAs($owner)->delete("{$base}/projects/{$project->uid}/environments/{$staging->id}", ['remove_services' => false])->assertSessionHasNoErrors(),
        'removing it from the project' => $this->actingAs($owner)->delete("{$base}/projects/{$project->uid}/nodes/{$node->id}")->assertSessionHasNoErrors(),
        'removing the project' => $this->actingAs($owner)->delete("{$base}/projects/{$project->uid}")->assertSessionHasNoErrors(),
        'deleting its machine' => $this->actingAs($owner)->delete("{$base}/machines/{$web->id}")->assertRedirect(),
    };

    if ($how !== 'deleting its machine') {
        expect(collect(nodeCommands('upstreams'))->last())->toBe(['machine' => $web->uid, 'job' => ['type' => 'upstreams', 'service' => 'shop', 'remote' => []]]);
    }
    // An app that leaves its project keeps serving: its copies stop once its proxy stops sending to them,
    // and it can't use the project's machines any more.
    if (in_array($how, ['removing its environment', 'removing it from the project', 'removing the project'], true)) {
        expect(remoteRow($b)->state)->toBe('removing')
            ->and(stoppedOn($b))->toBeFalse()
            ->and($web->fresh()->app_settings['shop']['scaling'])->not->toHaveKey('nodes');
        finishNodeJob($web, 'upstreams');
        expect(stoppedOn($b))->toBeTrue();
        finishNodeJob($b, 'scale', ['replicas' => 0]);
    }
    expect(AppRemote::query()->count())->toBe(0)
        ->and(stoppedOn($b))->toBeTrue();
})->with(['stopping it', 'removing it', 'stop_service', 'remove_service', 'removing its environment', 'removing it from the project', 'removing the project', 'deleting its machine']);

test('removing the app however it was removed stops its copies elsewhere, with its scaling and log', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 2, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live);
    AppScaling::record($web, 'shop', 'up', 1, 2, 'earlier');

    // A removal the panel only hears of when it's done.
    $job = app(DaemonJobQueue::class)->queue($web->fresh(), $workspace->owner, 'service_remove', ['type' => 'service_remove', 'service' => 'docker:web000000001', 'delete_data' => false, 'delete_adopted_volumes' => false], 'docker:web000000001');
    expect(stoppedOn($b))->toBeFalse();
    $this->postJson('/api/gateway/machines/'.$web->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded', 'log' => ['ok'], 'result' => []]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    expect(AppRemote::query()->count())->toBe(0)
        ->and(stoppedOn($b))->toBeTrue()
        ->and($web->fresh()->app_settings['shop'] ?? [])->not->toHaveKey('scaling')
        ->and(AppScalingEvent::query()->count())->toBe(0);
});

test('stopping the app leaves its copies elsewhere alone when the stop can’t be sent', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 2, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live);
    $this->mock(DaemonJobQueue::class, fn ($mock) => $mock->shouldReceive('unavailable')->andReturn(null)
        ->shouldReceive('queue')->andThrow(new RuntimeException('The gateway is down.')));

    $this->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$web->id}/services/app:shop/actions", ['action' => 'stop'])
        ->assertStatus(503)->assertJson(['error' => 'The gateway is down.']);
    expect(remoteRow($b)->state)->toBe('serving')
        ->and(AppScaling::stoppedByHand($web->fresh(), 'shop'))->toBeFalse();
});

test('deleting a machine with copies takes them out of the app’s proxy, and no machine picks it any more', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'live' => $live] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id, $c->id]]);
    servingRow($web, $b, $live);
    servingRow($web, $c, $live, [24001]);

    $this->actingAs($workspace->owner)->delete($workspace->url()."/machines/{$b->id}")->assertRedirect();
    expect(remoteRow($c))->not->toBeNull()
        ->and(AppRemote::query()->count())->toBe(1)
        ->and(collect(nodeCommands('upstreams'))->last())->toBe(['machine' => $web->uid, 'job' => ['type' => 'upstreams', 'service' => 'shop', 'remote' => ["{$project->prefix()}.4:24001"]]])
        // Nothing is sent to a machine being deleted.
        ->and(collect(nodeCommands())->where('machine', $b->uid))->toBeEmpty()
        ->and($web->fresh()->app_settings['shop']['scaling']['nodes'])->toBe([$c->id]);
});

test('an app stopped by hand stays stopped: the autoscaler starts no copies until it’s started or deployed again', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'auto', 'min' => 3, 'max' => 6, 'cpu_target' => 60, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002]);
    $actions = $workspace->url()."/machines/{$web->id}/services/app:shop/actions";

    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'stop'])->assertStatus(202);
    $held = 'Holding steady: the app was stopped. Start it again to scale it.';
    expect(AppScaling::total($web->fresh(), 'shop'))->toBe(1)
        ->and(app(Autoscaler::class)->decide($web->fresh(), 'shop'))->toMatchArray(['action' => 'hold'])
        ->and(app(Autoscaler::class)->decide($web->fresh(), 'shop')['reason']->english())->toBe($held);
    app(Autoscaler::class)->run();
    expect(nodeCommands('deploy'))->toBe([]);

    // Started again, it's scaled again: below its minimum, it gets copies.
    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'start'])->assertStatus(202);
    expect(app(Autoscaler::class)->decide($web->fresh(), 'shop'))->toMatchArray(['action' => 'up', 'to' => 3]);

    // So is a new version, deployed after a stop.
    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'stop'])->assertStatus(202);
    expect(AppScaling::stoppedByHand($web->fresh(), 'shop'))->toBeTrue();
    deployNext($web);
    expect(AppScaling::stoppedByHand($web->fresh(), 'shop'))->toBeFalse();
});

test('copies are stopped without a plan, but none are started', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    $workspace->forceFill(['plan' => null, 'billing_interval' => null, 'trial_ends_at' => now()->subDay()])->save();

    app(AppNodes::class)->forget($web->fresh(), 'shop', $workspace->owner);
    expect(stoppedOn($b))->toBeTrue()
        ->and(DaemonJobQueue::needsPlan($c->fresh(), 'scale', ['type' => 'scale', 'service' => 'shop', 'replicas' => 2, 'elsewhere' => true]))->toContain('Deploys need a plan')
        ->and(DaemonJobQueue::needsPlan($c->fresh(), 'scale', ['type' => 'scale', 'service' => 'shop', 'replicas' => 0]))->toContain('Deploys need a plan')
        ->and(fn () => app(AppNodes::class)->setTarget($web->fresh(), 'shop', $c->fresh(), 1, $workspace->owner))->toThrow(RuntimeException::class, 'Deploys need a plan');
});

test('copies elsewhere are drained to fewer without a plan, but not added to', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live, [23001, 23002]);
    $workspace->forceFill(['plan' => null, 'billing_interval' => null, 'trial_ends_at' => now()->subDay()])->save();
    $nodes = app(AppNodes::class);

    $nodes->setTarget($web->fresh(), 'shop', $b->fresh(), 1, $workspace->owner);
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($b)->state)->toBe('shrinking')
        ->and(collect(nodeCommands('scale'))->last())->toMatchArray(['machine' => $b->uid])
        ->and(collect(nodeCommands('scale'))->last()['job']['replicas'])->toBe(1);
    finishNodeJob($b, 'scale', ['port' => 23001, 'copies' => [], 'replicas' => 1]);
    expect(remoteRow($b)->only(['state', 'replicas']))->toBe(['state' => 'serving', 'replicas' => 1])
        ->and(DaemonJobQueue::needsPlan($b->fresh(), 'scale', ['type' => 'scale', 'service' => 'shop', 'replicas' => 2, 'elsewhere' => true]))->toContain('Deploys need a plan')
        ->and(DaemonJobQueue::needsPlan($b->fresh(), 'scale', ['type' => 'scale', 'service' => 'other', 'replicas' => 0, 'elsewhere' => true]))->toBeNull();
});

test('a lost machine leaves the proxy once the app’s machine can be told, and stays tracked until it says so', function () {
    ['web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    $b->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    $web->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    $nodes = app(AppNodes::class);

    // The app's machine is offline too: nothing can be sent, and it's owed.
    $nodes->checkNodes();
    expect(remoteRow($b)->only(['state', 'proxy_owed']))->toBe(['state' => 'lost', 'proxy_owed' => true])
        ->and(nodeCommands('upstreams'))->toBe([]);

    $web->forceFill(['last_seen_at' => now()])->save();
    $nodes->checkNodes();
    expect(nodeCommands('upstreams'))->toHaveCount(1)
        ->and(lastUpstreams())->toBe([])
        ->and(remoteRow($b)->job_id)->not->toBeNull();

    // The daemon fails it: owed again, and sent again.
    finishNodeJob($web, 'upstreams', state: 'failed', error: ['message' => 'caddy reload failed']);
    expect(remoteRow($b)->only(['state', 'proxy_owed', 'job_id']))->toBe(['state' => 'lost', 'proxy_owed' => true, 'job_id' => null]);
    $nodes->checkNodes();
    expect(nodeCommands('upstreams'))->toHaveCount(2);
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($b)->only(['state', 'proxy_owed', 'job_id']))->toBe(['state' => 'lost', 'proxy_owed' => false, 'job_id' => null]);
    $nodes->checkNodes();
    expect(nodeCommands('upstreams'))->toHaveCount(2);
});

test('copies the proxy may still send to keep running until it says it stopped, however often that takes', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    servingRow($web, $c, $live, [24001]);
    $nodes = app(AppNodes::class);

    // Removing the last copies on b: the list without them fails, so they keep running.
    $nodes->setTarget($web, 'shop', $b, 0, $workspace->owner);
    finishNodeJob($web, 'upstreams', state: 'failed', error: ['message' => 'caddy reload failed']);
    expect(remoteRow($b)->state)->toBe('evicting')
        ->and(stoppedOn($b))->toBeFalse();
    finishNodeJob($web, 'upstreams', state: 'failed', error: ['message' => 'caddy reload failed']);
    expect(remoteRow($b)->only(['state', 'proxy_owed']))->toBe(['state' => 'failed', 'proxy_owed' => true])
        ->and(stoppedOn($b))->toBeFalse();

    // Next minute it goes again, and once it's taken they stop.
    $nodes->checkNodes();
    expect(remoteRow($b)->state)->toBe('evicting');
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($b)->only(['state', 'proxy_owed']))->toBe(['state' => 'failed', 'proxy_owed' => false])
        ->and(stoppedOn($b))->toBeTrue();
});

test('one list goes to the proxy at a time, and a change made meanwhile goes once it’s done', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live, [23001, 23002]);
    servingRow($web, $c, $live, [24001]);
    $nodes = app(AppNodes::class);
    $prefix = $project->prefix();

    $nodes->setTarget($web, 'shop', $b, 1, $workspace->owner);
    $nodes->setTarget($web, 'shop', $c, 0, $workspace->owner);
    expect(nodeCommands('upstreams'))->toHaveCount(1)
        ->and(remoteRow($c)->only(['state', 'proxy_owed', 'job_id']))->toBe(['state' => 'removing', 'proxy_owed' => true, 'job_id' => null]);

    finishNodeJob($web, 'upstreams');
    expect(nodeCommands('upstreams'))->toHaveCount(2)
        ->and(lastUpstreams())->toBe(["{$prefix}.3:23001"])
        ->and(remoteRow($b)->state)->toBe('shrinking')
        ->and(remoteRow($c)->only(['state', 'proxy_owed']))->toBe(['state' => 'removing', 'proxy_owed' => false])
        ->and(stoppedOn($c))->toBeFalse();
    finishNodeJob($web, 'upstreams');
    expect(stoppedOn($c))->toBeTrue();
});

test('copies taken away while a list is on its way to the proxy go with the next one', function (string $how) {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live, [23001, 23002]);
    servingRow($web, $c, $live, [24001]);
    $nodes = app(AppNodes::class);
    $prefix = $project->prefix();

    // A list is on its way: b down to one copy.
    $nodes->setTarget($web, 'shop', $b, 1, $workspace->owner);
    expect(lastUpstreams())->toBe(["{$prefix}.3:23001", "{$prefix}.4:24001"]);

    // c's copies go meanwhile, without a row left to say so.
    match ($how) {
        'its machine is deleted' => $c->delete(),
        'its machine moves away' => $c->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save() && deployNext($web),
    };
    expect(remoteRow($c))->toBeNull()
        ->and(nodeCommands('upstreams'))->toHaveCount(1);

    // The list on its way still sends to c: once it's applied, one without c goes.
    finishNodeJob($web, 'upstreams');
    expect(nodeCommands('upstreams'))->toHaveCount(2)
        ->and(lastUpstreams())->toBe(["{$prefix}.3:23001"]);
})->with(['its machine is deleted', 'its machine moves away']);

test('a list that never finishes is sent again with what changed while it was on its way', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    servingRow($web, $c, $live, [24001]);
    $nodes = app(AppNodes::class);

    $nodes->pushUpstreams($web, 'shop', $workspace->owner);
    $c->delete();
    expect(nodeCommands('upstreams'))->toHaveCount(1);

    // The panel never hears back, and the list goes quiet.
    DaemonJob::query()->where('kind', 'upstreams')->update(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    $nodes->checkNodes();
    expect(nodeCommands('upstreams'))->toHaveCount(2)
        ->and(lastUpstreams())->toBe(["{$project->prefix()}.3:23001"]);

    // Up to date now: nothing more goes.
    finishNodeJob($web, 'upstreams');
    $nodes->checkNodes();
    expect(nodeCommands('upstreams'))->toHaveCount(2);
});

test('moving copies to another machine starts the new ones before the old ones go', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'live' => $live, 'url' => $url] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002]);
    $prefix = $project->prefix();

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3, 'nodes' => [$c->id]])->assertOk();
    expect(collect(nodeCommands('deploy'))->last()['machine'])->toBe($c->uid)
        ->and(remoteRow($b)->only(['state', 'target']))->toBe(['state' => 'replacing', 'target' => 0])
        ->and(nodeCommands('upstreams'))->toBe([])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toContain('0 on worker-b once the new copies serve');

    finishNodeJob($c, 'deploy', ['commit' => NODES_COMMIT, 'port' => 24001, 'copies' => [['port' => 24002]], 'replicas' => 2]);
    finishNodeJob($c, 'network', ['public_key' => base64_encode(str_repeat(chr(4), 32))]);
    // Both serve for a moment, then b is taken out.
    expect(lastUpstreams())->toBe(["{$prefix}.3:23001", "{$prefix}.3:23002", "{$prefix}.4:24001", "{$prefix}.4:24002"]);
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($c)->state)->toBe('serving')
        ->and(remoteRow($b)->state)->toBe('removing')
        ->and(lastUpstreams())->toBe(["{$prefix}.4:24001", "{$prefix}.4:24002"]);
});

test('copies waiting for their replacements are kept when those don’t start', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live, 'url' => $url] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002]);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3, 'nodes' => [$c->id]])->assertOk();
    finishNodeJob($c, 'deploy', state: 'failed', error: ['message' => 'build failed']);
    expect(remoteRow($b)->only(['state', 'target', 'replicas']))->toBe(['state' => 'serving', 'target' => 2, 'replicas' => 2])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('Copies on worker-b were kept: the copies meant to replace them didn’t start.')
        ->and(nodeCommands('upstreams'))->toBe([]);
});

test('copies waiting for their replacements are kept when those take longer than the wait allows', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live, 'url' => $url] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002]);
    $nodes = app(AppNodes::class);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3, 'nodes' => [$c->id]])->assertOk();
    $this->travel(AppNodes::REPLACE_WITHIN - 60)->seconds();
    DaemonJob::query()->where('machine_id', $c->id)->where('kind', 'deploy')->update(['updated_at' => now()]);
    $nodes->resume($web->fresh(), 'shop', $workspace->owner);
    expect(remoteRow($b)->state)->toBe('replacing');

    // c's deploy is still building half an hour on.
    $this->travel(120)->seconds();
    DaemonJob::query()->where('machine_id', $c->id)->where('kind', 'deploy')->update(['updated_at' => now()]);
    $nodes->resume($web->fresh(), 'shop', $workspace->owner);
    expect(remoteRow($b)->only(['state', 'target', 'replicas']))->toBe(['state' => 'serving', 'target' => 2, 'replicas' => 2])
        ->and(remoteRow($c)->state)->toBe('starting')
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('Copies on worker-b were kept: the copies meant to replace them took longer than 30 minutes.')
        ->and(nodeCommands('upstreams'))->toBe([]);
});

test('a machine lost before copies began waiting for their replacements doesn’t keep them', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live, 'url' => $url, 'project' => $project] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002]);
    // d was lost an hour ago, and the list that took it out went quiet.
    $d = Machine::factory()->for($workspace)->create(['name' => 'worker-d']);
    $quiet = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $web->id, 'kind' => 'upstreams', 'service' => 'shop', 'state' => 'running', 'log' => [],
        'command' => ['job' => ['type' => 'upstreams', 'service' => 'shop', 'remote' => ["{$project->prefix()}.3:23001", "{$project->prefix()}.3:23002"]]]]);
    $quiet->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();
    AppRemote::query()->forceCreate(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $d->id, 'replicas' => 1, 'target' => 1, 'ports' => [],
        'state' => 'lost', 'job_id' => $quiet->id, 'failed_at' => now()->subHour()]);
    $nodes = app(AppNodes::class);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3, 'nodes' => [$c->id]])->assertOk();
    // d's list is sent again meanwhile.
    $nodes->checkNodes();
    expect(AppRemote::query()->where('node_machine_id', $d->id)->value('job_id'))->not->toBe($quiet->id);

    finishNodeJob($c, 'deploy', ['commit' => NODES_COMMIT, 'port' => 24001, 'copies' => [['port' => 24002]], 'replicas' => 2]);
    finishNodeJob($c, 'network', ['public_key' => base64_encode(str_repeat(chr(4), 32))]);
    finishNodeJob($web, 'upstreams');
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($c)->state)->toBe('serving')
        ->and(remoteRow($b)->state)->toBe('removing');
});

test('copies kept after their replacements didn’t start follow a deploy made while they waited', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live, 'url' => $url] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002]);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3, 'nodes' => [$c->id]])->assertOk();
    // A new version while b waits: b isn't serving, so it isn't moved over yet.
    deployNext($web);
    expect(collect(nodeCommands('deploy'))->where('machine', $b->uid))->toBeEmpty();

    finishNodeJob($c, 'deploy', state: 'failed', error: ['message' => 'build failed']);
    expect(remoteRow($b)->state)->toBe('rolling')
        ->and(collect(nodeCommands('deploy'))->where('machine', $b->uid)->last()['job'])->toMatchArray(['commit' => NODES_NEXT, 'keep_previous' => true, 'replicas' => 2]);
});

test('copies that failed or were lost are no longer started where the proxy may still list them', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    $nodes = app(AppNodes::class);
    $b->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    $web->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    $nodes->checkNodes();
    expect(remoteRow($b)->only(['state', 'proxy_owed']))->toBe(['state' => 'lost', 'proxy_owed' => true]);

    // b is back before web's proxy could be told it's gone.
    $b->forceFill(['last_seen_at' => now()])->save();
    expect(fn () => $nodes->setTarget($web, 'shop', $b->fresh(), 1, $workspace->owner))
        ->toThrow(RuntimeException::class, 'shop’s copies on worker-b are still being taken out of its proxy. Try again in a moment.');
    $web->forceFill(['last_seen_at' => now()])->save();
    $nodes->checkNodes();
    expect(remoteRow($b)->job_id)->not->toBeNull()
        ->and(fn () => $nodes->setTarget($web->fresh(), 'shop', $b->fresh(), 1, $workspace->owner))->toThrow(RuntimeException::class, 'still being taken out of its proxy');

    // Once it's out: new copies start.
    finishNodeJob($web, 'upstreams');
    expect($nodes->setTarget($web->fresh(), 'shop', $b->fresh(), 1, $workspace->owner)?->kind)->toBe('deploy')
        ->and(remoteRow($b)->state)->toBe('starting');
});

test('copies that failed or were lost on a machine no longer picked are forgotten once the proxy is told', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$c->id]]);
    servingRow($web, $b, $live)->forceFill(['state' => 'failed', 'replicas' => 0, 'ports' => []])->save();
    servingRow($web, $c, $live, [24001])->forceFill(['state' => 'failed', 'replicas' => 0, 'ports' => []])->save();
    $nodes = app(AppNodes::class);

    // b isn't picked any more: it goes. c is, so it's tried again by the next change.
    $nodes->checkNodes();
    expect(remoteRow($b))->toBeNull()
        ->and(remoteRow($c)->state)->toBe('failed')
        ->and(ProjectNetwork::copyMachines(AppNodes::project($web, 'shop'))->all())->toBe([$c->id]);

    // A lost one that isn't picked waits for its machine to report again, then is stopped and forgotten.
    $lost = servingRow($web, $b, $live);
    $lost->forceFill(['state' => 'lost', 'replicas' => 1, 'ports' => []])->save();
    $b->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    $nodes->checkNodes();
    expect(remoteRow($b)->state)->toBe('lost')
        ->and(stoppedOn($b))->toBeFalse();
    $b->forceFill(['last_seen_at' => now()])->save();
    $nodes->checkNodes();
    expect(remoteRow($b))->toBeNull()
        ->and(stoppedOn($b))->toBeTrue();
});

test('two apps of the same name from different machines never share a machine for copies', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'url' => $url] = nodesSetup();
    // c runs an app called shop of its own, with copies on b.
    AppRemote::query()->forceCreate(['machine_id' => $c->id, 'service' => 'shop', 'node_machine_id' => $b->id, 'replicas' => 1, 'target' => 1, 'ports' => [25001], 'state' => 'serving']);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2, 'nodes' => [$b->id]])->assertUnprocessable()
        ->assertJsonValidationErrors(['nodes' => 'worker-b runs copies of another machine’s app called shop, which these would replace.']);
    expect(collect($this->actingAs($workspace->owner)->getJson($url)->json('nodes'))->firstWhere('name', 'worker-b'))
        ->toMatchArray(['usable' => false, 'reason' => 'runs another machine’s shop']);

    // Picked before the other came: it gets no copies there.
    scaleShop($web, ['mode' => 'manual', 'replicas' => 1, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    expect(AppScaling::plan($web->fresh(), 'shop', 3)['nodes'])->not->toHaveKey($b->id);
});

test('the Scaling tab says why a machine can’t be picked, and lists one picked before that can’t be any more', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'project' => $project, 'url' => $url] = nodesSetup();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 1, 'user_id' => $workspace->owner_id, 'nodes' => [$c->id]]);
    $b->forceFill(['daemon_version' => '0.1.1-pre.54'])->save();
    ProjectMachine::query()->where('machine_id', $c->id)->update(['state' => 'failed']);

    $nodes = collect($this->actingAs($workspace->owner)->getJson($url)->assertOk()->json('nodes'))->keyBy('name');
    expect($nodes['worker-b'])->toMatchArray(['usable' => false, 'reason' => 'daemon too old'])
        ->and($nodes['worker-c'])->toMatchArray(['usable' => false, 'reason' => 'private network not up', 'copies' => 0]);

    // So it can be unpicked.
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 1, 'nodes' => []])->assertOk();
    expect(AppScaling::setting($web->fresh(), 'shop')['nodes'])->toBe([]);
});

test('a copy missing from some of the CPU readings counts at its last one, not as missing', function () {
    ['web' => $web, 'b' => $b, 'c' => $c, 'live' => $live] = nodesSetup();
    liveContainer($web);
    $name = 'serveros-shop-'.substr(NODES_COMMIT, 0, 12);
    $b->forceFill(['inventory' => ['services' => collect(['docker:b1' => $name, 'docker:b2' => "{$name}-c2", 'docker:b3' => "{$name}-c3"])
        ->map(fn (string $container, string $key) => ['key' => $key, 'name' => $container, 'kind' => 'app', 'status' => 'running', 'details' => []])->values()->all()]])->save();
    servingRow($web, $b, $live, [23001, 23002, 23003]);
    // c's copies failed: they're not counted.
    $c->forceFill(['inventory' => ['services' => [['key' => 'docker:c1', 'name' => $name, 'kind' => 'app', 'status' => 'running', 'details' => []]]]])->save();
    servingRow($web, $c, $live, [24001])->forceFill(['state' => 'failed'])->save();
    $now = now()->getTimestamp() - now()->getTimestamp() % 60;
    $rows = [];
    for ($ago = 0; $ago < 120; $ago += 15) {
        // web's copy at its whole CPU every 15 seconds; b's three idle copies every 30; c's busy one.
        $rows[] = ['machine_id' => $web->id, 'service' => 'docker:web000000001', 'ts' => $now - $ago, 'cpu' => 25.0];
        $rows[] = ['machine_id' => $c->id, 'service' => 'docker:c1', 'ts' => $now - $ago, 'cpu' => 25.0];
        if ($ago % 30 === 0) {
            foreach (['docker:b1', 'docker:b2', 'docker:b3'] as $key) {
                $rows[] = ['machine_id' => $b->id, 'service' => $key, 'ts' => $now - $ago, 'cpu' => 0.0];
            }
        }
    }
    ServiceSample::query()->insert($rows);

    $groups = Autoscaler::groups($web->fresh(), 'shop');
    expect(collect($groups)->map(fn (array $group) => [$group[0]->name, $group[1]])->all())->toBe([
        ['web-1', ['docker:web000000001']],
        ['worker-b', ['docker:b1', 'docker:b2', 'docker:b3']],
    ])
        ->and(Autoscaler::utilization($web, 'shop', $groups, $now - 200))->toEqual(25.0);
});

test('a project’s network takes only machines its own apps run copies on', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'project' => $project, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    // web runs an app of another project too.
    $blog = new Project(['name' => 'Blog']);
    $blog->forceFill(['workspace_id' => $workspace->id])->save();
    (new ProjectNode(['machine_id' => $web->id, 'name' => 'blog', 'kind' => 'app']))->forceFill(['project_id' => $blog->id])->save();

    expect(ProjectNetwork::copyMachines($project)->all())->toBe([$b->id])
        ->and(ProjectNetwork::copyMachines($blog)->all())->toBe([]);
});

test('changing only the machines it may use is logged, with their names', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'url' => $url] = nodesSetup();

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 1, 'nodes' => [$b->id]])->assertOk();
    expect(Activity::query()->where('action', 'app.scaling')->latest('id')->first()->meta)->toMatchArray(['mode' => 'manual', 'replicas' => 1, 'nodes' => ['worker-b']]);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 1, 'nodes' => []])->assertOk();
    expect(Activity::query()->where('action', 'app.scaling')->count())->toBe(2)
        ->and(Activity::query()->where('action', 'app.scaling')->latest('id')->first()->meta)->not->toHaveKey('nodes');
});

/** The copies on `node` as it lists them, made by an elsewhere deploy `$ago` minutes ago: `$running` of `$copies` running. */
function copiesOn(Machine $node, int $copies = 2, ?int $running = null, int $ago = 10): DaemonJob
{
    $deploy = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $node->id, 'user_id' => $node->workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'succeeded', 'log' => [], 'trigger' => AppNodes::TRIGGER, 'finished_at' => now()->subMinutes($ago),
        'result' => ['commit' => NODES_COMMIT, 'port' => 23001, 'replicas' => $copies],
        'command' => ['job' => [...DaemonJob::query()->where('service', 'shop')->oldest()->first()->command['job'], 'elsewhere' => true, 'replicas' => $copies]],
    ]);
    $deploy->forceFill(['created_at' => now()->subMinutes($ago)])->save();
    $services = [];
    foreach (range(1, $running ?? $copies) as $n) {
        $services[] = ['key' => 'docker:node0000000'.$n, 'name' => 'serveros-shop-'.substr(NODES_COMMIT, 0, 12).($n > 1 ? "-c{$n}" : ''),
            'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'origin' => 'created', 'details' => ['managed' => 'true']];
    }
    $node->forceFill(['inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => $services], 'inventory_scanned_at' => now()])->save();

    return $deploy;
}

test('a copy can’t be stopped, removed or deployed from its own machine’s side: that names the app’s machine', function (string $how) {
    config()->set('mcp.groups', [ServiceTools::class]);
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live, [23001, 23002]);
    $copy = copiesOn($b);
    $owner = $workspace->owner;
    $actions = $workspace->url()."/machines/{$b->id}/services/docker:node00000001/actions";
    $name = 'serveros-shop-'.substr(NODES_COMMIT, 0, 12);
    $said = 'shop on worker-b is a copy of shop on web-1, which keeps it in step. Change it on web-1, or take it off worker-b on that app’s Scaling tab.';

    match ($how) {
        'stopping it on the page' => $this->actingAs($owner)->postJson($actions, ['action' => 'stop'])->assertStatus(409)->assertJsonPath('error', $said),
        'removing it on the page' => $this->actingAs($owner)->postJson($actions, ['action' => 'remove', 'confirm' => $name])->assertStatus(409)->assertJsonPath('error', $said),
        'stop_service' => expect(mcpCall($workspace, mcpKey($workspace), 'stop_service', ['machine' => 'worker-b', 'service' => 'docker:node00000001', 'confirm' => $name]))
            ->toMatchArray(['error' => true])->text->toContain($said),
        'remove_service' => expect(mcpCall($workspace, mcpKey($workspace), 'remove_service', ['machine' => 'worker-b', 'service' => 'docker:node00000001', 'confirm' => $name]))
            ->toMatchArray(['error' => true])->text->toContain($said),
        'deploying it there' => expect(fn () => app(DaemonJobQueue::class)->deploy($b, $owner, [...$live->command['job']]))->toThrow(RuntimeException::class, $said),
        'trying its deploy again' => expect(fn () => app(DaemonJobQueue::class)->retry($copy, $owner))->toThrow(RuntimeException::class, $said),
    };

    // Nothing went to the machine, and the copies still serve.
    expect(collect(nodeCommands())->where('machine', $b->uid))->toBeEmpty()
        ->and(remoteRow($b)->only(['state', 'ports']))->toBe(['state' => 'serving', 'ports' => [23001, 23002]]);
    // The app's own machine still changes them.
    app(AppNodes::class)->setTarget($web, 'shop', $b->fresh(), 0, $owner);
    finishNodeJob($web, 'upstreams');
    expect(stoppedOn($b))->toBeTrue();
})->with(['stopping it on the page', 'removing it on the page', 'stop_service', 'remove_service', 'deploying it there', 'trying its deploy again']);

test('a machine marked lost that reports again gets its copies back, by hand or on auto', function (array $scaling) {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    $web->forceFill(['inventory_scanned_at' => now()])->save();
    scaleShop($web, [...$scaling, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    $row = servingRow($web, $b, $live, [23001, 23002]);
    // It went quiet, and its proxy was told.
    $row->forceFill(['state' => 'lost', 'ports' => [], 'proxy_owed' => false, 'job_id' => null, 'failed_at' => now()->subMinutes(5)])->save();
    $b->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();

    // Still quiet: nothing.
    app(Autoscaler::class)->run();
    expect(nodeCommands('deploy'))->toBe([]);

    $b->forceFill(['last_seen_at' => now()])->save();
    // On auto, web's one copy at 150% of its CPU: three would do.
    $samples = [];
    for ($ago = 0; $ago <= 120; $ago += 15) {
        $samples[] = ['machine_id' => $web->id, 'service' => 'docker:web000000001', 'ts' => now()->getTimestamp() - $ago, 'cpu' => 37.5];
    }
    ServiceSample::query()->insert($samples);
    app(Autoscaler::class)->run();
    $deploy = collect(nodeCommands('deploy'))->last();
    expect($deploy['machine'])->toBe($b->uid)
        ->and($deploy['job'])->toMatchArray(['elsewhere' => true, 'replicas' => 2, 'keep_previous' => false])
        ->and(remoteRow($b)->state)->toBe('starting')
        ->and(AppScalingEvent::query()->latest('id')->first()->only(['action', 'from_replicas', 'to_replicas', 'reason']))
        ->toBe(['action' => 'up', 'from_replicas' => 1, 'to_replicas' => 3, 'reason' => 'worker-b is reporting again: starting its copies there again.']);

    // Through the usual steps: offered, then listed.
    finishNodeJob($b, 'deploy', ['commit' => NODES_COMMIT, 'port' => 23011, 'copies' => [['container' => 'serveros-shop-aaaaaaaaaaaa-c2', 'port' => 23012]], 'replicas' => 2]);
    finishNodeJob($b, 'network', ['public_key' => base64_encode(str_repeat(chr(3), 32))]);
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($b)->only(['state', 'ports']))->toBe(['state' => 'serving', 'ports' => [23011, 23012]])
        ->and(AppScaling::total($web->fresh(), 'shop'))->toBe(3);
})->with([
    'by hand' => [['mode' => 'manual', 'replicas' => 3]],
    'on auto' => [['mode' => 'auto', 'min' => 1, 'max' => 3, 'cpu_target' => 60]],
]);

test('copies that stop on a machine that keeps reporting are started again there, three times in half an hour', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    $row = servingRow($web, $b, $live, [23001, 23002]);
    $row->forceFill(['updated_at' => now()->subMinutes(10)])->saveQuietly();
    // b lists one of its two copies, but only just after they started: too early to tell.
    copiesOn($b, copies: 2, running: 1, ago: 1);
    app(Autoscaler::class)->run();
    expect(nodeCommands('scale'))->toBe([]);

    // Well after.
    DaemonJob::query()->where('machine_id', $b->id)->update(['finished_at' => now()->subMinutes(10)]);
    app(Autoscaler::class)->run();
    expect(nodeCommands('scale'))->toBe([['machine' => $b->uid, 'job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 2, 'drain_secs' => AppScaling::DRAIN_SECS, 'elsewhere' => true]]])
        ->and(remoteRow($b)->state)->toBe('starting')
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('1 of the app’s copies on worker-b stopped: starting it again.');
    // Its proxy goes on sending to it until the restarted copies are listed again.
    finishNodeJob($b, 'scale', ['port' => 23001, 'copies' => [['container' => 'serveros-shop-aaaaaaaaaaaa-c2', 'port' => 23002]], 'replicas' => 2]);
    finishNodeJob($b, 'network', ['public_key' => base64_encode(str_repeat(chr(3), 32))]);
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($b)->only(['state', 'ports']))->toBe(['state' => 'serving', 'ports' => [23001, 23002]]);

    // They keep stopping: after three starts in half an hour it holds.
    foreach (range(1, 2) as $n) {
        AppScaling::record($web, 'shop', 'up', 2, 3, 'restart', ['restart' => true, 'node' => $b->id, 'copies' => 2]);
    }
    remoteRow($b)->forceFill(['updated_at' => now()->subMinutes(10)])->saveQuietly();
    DaemonJob::query()->where('machine_id', $b->id)->update(['finished_at' => now()->subMinutes(10)]);
    $b->forceFill(['inventory_scanned_at' => now()])->save();
    $decision = app(Autoscaler::class)->decide($web->fresh(), 'shop');
    expect($decision['action'])->toBe('hold')
        ->and($decision['reason']->english())->toBe('Holding steady: copies on worker-b stopped again after being started 3 times in 30 minutes. Check the app’s logs there.');
});

test('when the panel hears from no machine it’s the one that’s late: nothing is marked lost until every machine had time to report again', function () {
    ['web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    Machine::query()->update(['last_seen_at' => now()->subMinutes(5)]);

    expect(app(AppNodes::class)->checkNodes())->toBe(0)
        ->and(remoteRow($b)->only(['state', 'ports']))->toBe(['state' => 'serving', 'ports' => [23001]])
        ->and(nodeCommands('upstreams'))->toBe([])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)
        ->toBe('Holding steady: the panel went a while without hearing from any machine, which points at the panel, not them. Their copies stay in the proxy until it hears from them again.');

    // Reports get through again: b still gets LOST_AFTER to be heard.
    $web->forceFill(['last_seen_at' => now()])->save();
    expect(app(AppNodes::class)->checkNodes())->toBe(0)
        ->and(remoteRow($b)->state)->toBe('serving');
    $this->travel(AppNodes::LOST_AFTER + 1)->seconds();
    $web->forceFill(['last_seen_at' => now()])->save();
    expect(app(AppNodes::class)->checkNodes())->toBe(1)
        ->and(remoteRow($b)->state)->toBe('lost');
});

test('a small install that really loses most of its machines isn’t held: other workspaces’ machines don’t count either', function () {
    ['web' => $web, 'b' => $b, 'c' => $c, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    servingRow($web, $c, $live, [24001]);
    // Two of three went quiet, and so did every machine of another workspace.
    $b->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    $c->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    foreach (range(1, 6) as $n) {
        Machine::factory()->create()->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()->subMinutes(5)])->save();
    }

    expect(app(AppNodes::class)->checkNodes())->toBe(2)
        ->and(remoteRow($b)->state)->toBe('lost')
        ->and(remoteRow($c)->state)->toBe('lost');
});

/** A deploy on the app's machine that made `container`. */
function entryDeploy(Machine $web, string $commit, string $container, array $env, int $minutesAgo, ?string $commandCommit = null): DaemonJob
{
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $web->workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'succeeded', 'log' => [], 'finished_at' => now()->subMinutes($minutesAgo),
        'result' => ['replicas' => 1, 'port' => 21000, 'commit' => $commit, 'container' => $container],
        'command' => ['job' => [...DaemonJob::query()->where('machine_id', $web->id)->where('service', 'shop')->oldest()->first()->command['job'], 'commit' => $commandCommit ?? $commit, 'env' => $env]],
    ]);
    $job->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

    return $job;
}

function rollbackTo(Machine $web, string $commit, ?string $container): DaemonJob
{
    $rollback = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $web->workspace->owner_id, 'kind' => 'rollback', 'service' => 'shop',
        'state' => 'succeeded', 'log' => [], 'finished_at' => now(),
        'result' => array_filter(['commit' => $commit, 'container' => $container]),
        'command' => ['job' => ['type' => 'rollback', 'service' => 'shop', 'release' => substr($commit, 0, 12), 'restore' => []]],
    ]);
    app(AppNodes::class)->jobFinished($rollback);

    return $rollback;
}

test('a rollback gives the copies the very release it started again, not the newest deploy of its commit', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    $name = 'serveros-shop-'.substr(NODES_COMMIT, 0, 12);
    $good = entryDeploy($web, NODES_COMMIT, $name, ['APP_ENV' => 'good'], 50);
    // The same commit again, with a bad setting, in the other slot.
    entryDeploy($web, NODES_COMMIT, $name.'-b', ['APP_ENV' => 'bad'], 40);
    $next = entryDeploy($web, NODES_NEXT, 'serveros-shop-'.substr(NODES_NEXT, 0, 12), ['APP_ENV' => 'good'], 30);
    servingRow($web, $b, $next)->forceFill(['commit' => NODES_NEXT])->save();

    $rollback = rollbackTo($web, NODES_COMMIT, $name);
    expect(AppNodes::restoredBy($rollback)?->id)->toBe($good->id)
        ->and(AppNodes::liveRelease($web, 'shop'))->toMatchArray(['id' => $rollback->id, 'commit' => NODES_COMMIT])
        ->and(collect(nodeCommands('deploy'))->last()['job'])->toMatchArray(['commit' => NODES_COMMIT, 'env' => ['APP_ENV' => 'good'], 'keep_previous' => true])
        ->and(remoteRow($b)->only(['state', 'release_id']))->toBe(['state' => 'rolling', 'release_id' => $rollback->id]);

    // A daemon that doesn't name the container: the last deploy of its commit, whatever the deploy wrote as the commit.
    $short = entryDeploy($web, NODES_NEXT, 'x', ['APP_ENV' => 'short'], 20, commandCommit: substr(NODES_NEXT, 0, 7));
    $older = DaemonJob::query()->create([...$rollback->only(['machine_id', 'user_id', 'kind', 'service', 'state', 'log', 'command']),
        'id' => (string) Str::uuid(), 'result' => ['commit' => NODES_NEXT], 'finished_at' => now()]);
    expect(AppNodes::restoredBy($older)?->id)->toBe($short->id);
});

test('a rollback to a release no deploy matches takes the copies away and says why', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'project' => $project, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);

    rollbackTo($web, str_repeat('c', 40), 'serveros-shop-cccccccccccc');
    expect(AppNodes::liveRelease($web, 'shop'))->toBeNull()
        ->and(remoteRow($b)->state)->toBe('removing')
        ->and(lastUpstreams())->toBe([])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)
        ->toBe('Copies on worker-b are stopped: the release shop rolled back to can’t be found, so they can’t follow it.');
    finishNodeJob($web, 'upstreams');
    expect(stoppedOn($b))->toBeTrue();
});

test('with copies elsewhere off, the minute’s checks read nothing and the Scaling tab lists no other machines', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live, 'url' => $url] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 2, 'user_id' => $workspace->owner_id]);
    servingRow($web, $b, $live);
    $b->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    config()->set('daemon.multi_server_since', null);

    $read = [];
    DB::listen(function ($query) use (&$read) {
        $read[] = $query->sql;
    });
    expect(app(AppNodes::class)->checkNodes())->toBe(0)
        ->and(collect($read)->filter(fn (string $sql) => str_contains($sql, 'app_remotes') || str_contains($sql, 'daemon_jobs')))->toBeEmpty()
        ->and(remoteRow($b)->state)->toBe('serving');

    $response = $this->actingAs($workspace->owner)->getJson($url)->assertOk();
    expect($response->json())->not->toHaveKeys(['nodes', 'inProject']);

    // Both off: the autoscaler sends nothing.
    config()->set('daemon.scaling_since', null);
    app(Autoscaler::class)->run();
    expect(nodeCommands())->toBe([]);
});

test('the minute’s checks read lists by machine, and nothing at all without copies elsewhere', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    $read = [];
    DB::listen(function ($query) use (&$read) {
        $read[] = $query->sql;
    });
    app(AppNodes::class)->checkNodes();
    expect(collect($read)->filter(fn (string $sql) => str_contains($sql, 'daemon_jobs')))->toBeEmpty();

    servingRow($web, $b, $live);
    $read = [];
    app(AppNodes::class)->checkNodes();
    $lists = collect($read)->filter(fn (string $sql) => str_contains($sql, 'daemon_jobs') && str_contains($sql, '"kind" = ?'));
    expect($lists)->not->toBeEmpty()
        ->and($lists->every(fn (string $sql) => str_contains($sql, '"machine_id" in')))->toBeTrue();
});

test('a step waits for another one of the same app, and the autoscaler holding the app’s scaling lock still changes copies', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    $nodes = app(AppNodes::class);
    AppNodes::$lockWait = 0;
    $nodes->setTarget($web, 'shop', $b, 1, $workspace->owner);
    expect(remoteRow($b)->state)->toBe('starting');

    // Another step holds the app's copies: the job waits for checkNodes().
    $held = Cache::lock('app-nodes:'.$web->id.':shop', 60);
    expect($held->get())->toBeTrue();
    $job = finishNodeJob($b, 'deploy', ['commit' => NODES_COMMIT, 'port' => 23001, 'copies' => [], 'replicas' => 1]);
    expect(remoteRow($b)->state)->toBe('starting');
    $held->release();
    $nodes->jobFinished($job);
    expect(remoteRow($b)->state)->toBe('exposing');

    // The autoscaler holds the scaling lock while it changes copies: no deadlock.
    AppNodes::$lockWait = 30;
    $scaling = AppScaling::lock($web, 'shop');
    expect($scaling->get())->toBeTrue();
    remoteRow($b)->forceFill(['state' => 'serving', 'ports' => [23001], 'job_id' => null])->save();
    expect($nodes->setTarget($web, 'shop', $b, 0, $workspace->owner))->not->toBeNull();
    $scaling->release();
});

test('a machine that moves sends its copies’ jobs only once the move is committed', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'c' => $c, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    servingRow($web, $c, $live, [24001]);
    $other = Workspace::factory()->onPlan(Plan::Pro)->create();

    // Rolled back: nothing goes.
    try {
        DB::transaction(function () use ($b, $other, $workspace) {
            app(MoveMachines::class)->move(collect([$b->fresh()]), $other, $workspace->owner);
            throw new RuntimeException('changed my mind');
        });
    } catch (RuntimeException) {
    }
    expect(nodeCommands())->toBe([])
        ->and(remoteRow($b)->state)->toBe('serving');

    DB::transaction(function () use ($b, $other, $workspace) {
        app(MoveMachines::class)->move(collect([$b->fresh()]), $other, $workspace->owner);
        expect(nodeCommands('upstreams'))->toBe([]);
    });
    expect(nodeCommands('upstreams'))->toHaveCount(1)
        ->and(remoteRow($b)->state)->toBe('removing');
});

test('stopping or starting the app keeps a settings save made meanwhile, and notes nothing while it isn’t scaled', function () {
    ['workspace' => $workspace, 'web' => $web, 'live' => $live] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 2, 'user_id' => $workspace->owner_id]);
    $service = $web->fresh()->inventory['services'][0];
    $nodes = app(AppNodes::class);

    // The machine as the request read it, then a save of other settings lands.
    $stale = $web->fresh();
    $saved = Machine::query()->find($web->id);
    $settings = $saved->app_settings;
    $settings['shop']['limits']['memory_mb'] = 1024;
    $settings['blog'] = ['limits' => ['cpus' => 2.0]];
    $saved->forceFill(['app_settings' => $settings])->save();

    $nodes->serviceAction($stale, $service, 'stop', $workspace->owner);
    $after = $web->fresh()->app_settings;
    expect($after['shop']['stopped'])->toBe($live->id)
        ->and($after['shop']['limits']['memory_mb'])->toBe(1024)
        ->and($after['blog'])->toEqual(['limits' => ['cpus' => 2.0]])
        ->and($stale->isDirty('app_settings'))->toBeFalse();

    // Started again from the same stale machine: only the note goes.
    $stale = Machine::query()->find($web->id);
    $saved = Machine::query()->find($web->id);
    $settings = $saved->app_settings;
    $settings['shop']['limits']['memory_mb'] = 2048;
    $saved->forceFill(['app_settings' => $settings])->save();
    $nodes->serviceAction($stale, $service, 'start', $workspace->owner);
    expect($web->fresh()->app_settings['shop'])->not->toHaveKey('stopped')
        ->and($web->fresh()->app_settings['shop']['limits']['memory_mb'])->toBe(2048);

    // Not scaled, or scaling not released yet: stopping writes nothing.
    scaleShop($web, ['mode' => 'off']);
    $before = $web->fresh()->app_settings;
    $nodes->serviceAction($web->fresh(), $service, 'stop', $workspace->owner);
    expect($web->fresh()->app_settings)->toBe($before);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 2, 'user_id' => $workspace->owner_id]);
    config()->set('daemon.scaling_since', null);
    $before = $web->fresh()->app_settings;
    DB::enableQueryLog();
    $nodes->serviceAction($web->fresh(), $service, 'stop', $workspace->owner);
    $writes = collect(DB::getQueryLog())->filter(fn (array $q) => str_starts_with($q['query'], 'update "machines"'));
    DB::disableQueryLog();
    expect($web->fresh()->app_settings)->toBe($before)
        ->and($writes)->toBeEmpty();
});

test('removing the app clears the note that it was stopped by hand', function () {
    ['workspace' => $workspace, 'web' => $web, 'live' => $live] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 2, 'user_id' => $workspace->owner_id]);
    app(AppNodes::class)->serviceAction($web->fresh(), $web->fresh()->inventory['services'][0], 'stop', $workspace->owner);
    expect($web->fresh()->app_settings['shop']['stopped'])->toBe($live->id);

    $job = app(DaemonJobQueue::class)->queue($web->fresh(), $workspace->owner, 'service_remove', ['type' => 'service_remove', 'service' => 'docker:web000000001', 'delete_data' => false, 'delete_adopted_volumes' => false], 'docker:web000000001');
    $this->postJson('/api/gateway/machines/'.$web->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded', 'log' => ['ok'], 'result' => []]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    expect($web->fresh()->app_settings['shop'])->not->toHaveKeys(['stopped', 'scaling'])
        ->and($web->fresh()->app_settings['shop']['limits'])->toEqual(['cpus' => 1.0, 'memory_mb' => 512]);
});

test('a copies step that throws never stops what follows a finished deploy', function () {
    ['workspace' => $workspace, 'web' => $web] = nodesSetup();
    $calls = (object) ['copies' => 0, 'release' => 0];
    app()->instance(AppNodes::class, new class($calls)
    {
        public function __construct(private object $calls) {}

        public function jobFinished(): void
        {
            $this->calls->copies++;
            throw new RuntimeException('copies broke');
        }
    });
    app()->instance(DeployOnPush::class, new class($calls)
    {
        public function __construct(private object $calls) {}

        public function release(): null
        {
            $this->calls->release++;

            return null;
        }
    });
    $this->mock(ProjectLinks::class, fn ($mock) => $mock->shouldReceive('deployFinished')->once());
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'running', 'log' => [],
        'command' => ['job' => DaemonJob::query()->where('machine_id', $web->id)->oldest()->first()->command['job']],
    ]);

    $this->withoutDefer()->postJson('/api/gateway/machines/'.$web->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded', 'log' => ['ok'], 'result' => ['commit' => NODES_NEXT]]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    expect($job->fresh()->state)->toBe('succeeded')
        ->and($calls->copies)->toBe(1)
        ->and($calls->release)->toBe(1);
});

test('a finished job never waits long on an app’s lock: the step goes to the queue', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b] = nodesSetup();
    $nodes = app(AppNodes::class);
    $nodes->setTarget($web, 'shop', $b, 1, $workspace->owner);
    Queue::fake();
    $held = Cache::lock('app-nodes:'.$web->id.':shop', 60);
    expect($held->get())->toBeTrue();

    $started = microtime(true);
    $job = finishNodeJob($b, 'deploy', ['commit' => NODES_COMMIT, 'port' => 23001, 'copies' => [], 'replicas' => 1]);
    expect(microtime(true) - $started)->toBeLessThan(AppNodes::INGEST_WAIT + 1.5)
        ->and(remoteRow($b)->state)->toBe('starting');
    $queued = null;
    Queue::assertPushed(FinishAppCopiesStep::class, function (FinishAppCopiesStep $step) use ($job, $web, &$queued) {
        $queued = $step;

        return $step->jobId === $job->id && $step->entryId === $web->id && $step->app === 'shop';
    });

    // The queue takes it once the lock is free.
    $held->release();
    $queued->handle($nodes);
    expect(remoteRow($b)->state)->toBe('exposing');
});

test('copies that failed on a machine still picked are started again, waiting longer each time, then it holds', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    scaleShop($web, ['mode' => 'manual', 'replicas' => 3, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002])->forceFill(['state' => 'failed', 'replicas' => 0, 'ports' => [], 'failed_at' => now(), 'error' => 'wg not found'])->save();
    $reporting = function () use ($web, $b) {
        Machine::query()->whereKey([$web->id, $b->id])->update(['last_seen_at' => now()]);
    };

    // Just failed: it waits a minute.
    app(Autoscaler::class)->run();
    expect(nodeCommands('deploy'))->toBe([]);
    $this->travel(61)->seconds();
    $reporting();
    app(Autoscaler::class)->run();
    $deploy = collect(nodeCommands('deploy'))->last();
    expect($deploy['machine'])->toBe($b->uid)
        ->and($deploy['job'])->toMatchArray(['elsewhere' => true, 'replicas' => 2])
        ->and(remoteRow($b)->state)->toBe('starting')
        ->and(AppScalingEvent::query()->latest('id')->first()->only(['action', 'from_replicas', 'to_replicas', 'reason']))
        ->toBe(['action' => 'up', 'from_replicas' => 1, 'to_replicas' => 3, 'reason' => 'Copies on worker-b failed: starting them there again.']);

    // It fails again: two minutes this time.
    finishNodeJob($b, 'deploy', state: 'failed', error: ['message' => 'image pull failed']);
    expect(remoteRow($b)->state)->toBe('failed');
    $this->travel(61)->seconds();
    $reporting();
    app(Autoscaler::class)->run();
    expect(nodeCommands('deploy'))->toHaveCount(1);
    $this->travel(60)->seconds();
    $reporting();
    app(Autoscaler::class)->run();
    expect(nodeCommands('deploy'))->toHaveCount(2);

    // After three starts in half an hour it holds, and says so.
    finishNodeJob($b, 'deploy', state: 'failed', error: ['message' => 'image pull failed']);
    $this->travel(5)->minutes();
    $reporting();
    app(Autoscaler::class)->run();
    expect(nodeCommands('deploy'))->toHaveCount(3);
    finishNodeJob($b, 'deploy', state: 'failed', error: ['message' => 'image pull failed']);
    $this->travel(10)->minutes();
    $reporting();
    app(Autoscaler::class)->run();
    expect(nodeCommands('deploy'))->toHaveCount(3)
        ->and(AppScalingEvent::query()->latest('id')->first()->only(['action', 'reason']))
        ->toBe(['action' => 'hold', 'reason' => 'Holding steady: copies on worker-b failed again after being started 3 times in 30 minutes. Check the failed jobs and the app’s logs there.']);
});

test('a lost machine that reports again when the app isn’t short has its copies there stopped, and its memory counts as free meanwhile', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    $web->forceFill(['inventory_scanned_at' => now()])->save();
    scaleShop($web, ['mode' => 'manual', 'replicas' => 1, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002])->forceFill(['state' => 'lost', 'ports' => [], 'proxy_owed' => false, 'job_id' => null, 'failed_at' => now()->subMinutes(5)])->save();

    // b's two lost copies hold most of what it has: they count as free.
    $web->forceFill(['memory_used_mb' => 3700])->save();
    $b->forceFill(['memory_used_mb' => 14600])->save();
    expect(AppScaling::plan($web->fresh(), 'shop', 3)['nodes'][$b->id])->toBe(2);
    AppRemote::query()->update(['state' => 'failed']);
    expect(AppScaling::plan($web->fresh(), 'shop', 3)['nodes'][$b->id])->toBe(0);
    AppRemote::query()->update(['state' => 'lost']);

    // The app runs the one copy it should: b's are stopped, not started again.
    app(Autoscaler::class)->run();
    expect(nodeCommands('deploy'))->toBe([])
        ->and(remoteRow($b)->state)->toBe('removing')
        ->and(lastUpstreams())->toBe([])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('worker-b is reporting again, but shop has the copies it needs: its copies there are stopped.');
    finishNodeJob($web, 'upstreams');
    expect(remoteRow($b)->state)->toBe('stopping')
        ->and(stoppedOn($b))->toBeTrue();
    finishNodeJob($b, 'scale', ['replicas' => 0]);
    expect(remoteRow($b))->toBeNull();
});

test('on auto, a machine back from being lost gets only the copies CPU needs', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    $web->forceFill(['inventory_scanned_at' => now()])->save();
    scaleShop($web, ['mode' => 'auto', 'min' => 1, 'max' => 6, 'cpu_target' => 60, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002, 23003])->forceFill(['state' => 'lost', 'ports' => [], 'proxy_owed' => false, 'job_id' => null, 'failed_at' => now()->subMinutes(5)])->save();
    // web's one copy at 90% of its CPU: two copies would do, not six.
    $samples = [];
    for ($ago = 0; $ago <= 120; $ago += 15) {
        $samples[] = ['machine_id' => $web->id, 'service' => 'docker:web000000001', 'ts' => now()->getTimestamp() - $ago, 'cpu' => 22.5];
    }
    ServiceSample::query()->insert($samples);

    expect(app(Autoscaler::class)->decide($web->fresh(), 'shop'))->toMatchArray(['action' => 'up', 'from' => 1, 'to' => 2, 'metrics' => ['restart' => true, 'node' => $b->id, 'copies' => 1]]);
    app(Autoscaler::class)->run();
    expect(collect(nodeCommands('deploy'))->last())->toMatchArray(['machine' => $b->uid])
        ->and(collect(nodeCommands('deploy'))->last()['job']['replicas'])->toBe(1);
});

test('a copy’s own page has no Scaling tab: it names the app and machine it’s a copy of', function () {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    servingRow($web, $b, $live, [23001, 23002]);
    copiesOn($b);

    $this->actingAs($workspace->owner)->get($workspace->url()."/machines/{$b->id}/services/app:shop")->assertOk()
        ->assertInertia(fn ($page) => $page->where('deploy.copyOf', ['app' => 'shop', 'machineId' => $web->id, 'machine' => 'web-1']));
    $this->actingAs($workspace->owner)->get($workspace->url()."/machines/{$web->id}/services/app:shop")->assertOk()
        ->assertInertia(fn ($page) => $page->where('deploy.copyOf', null));
});

test('finished jobs find the copies waiting on them through an index', function () {
    expect(collect(Schema::getIndexes('app_remotes'))->contains(fn (array $index) => $index['columns'] === ['job_id']))->toBeTrue();
});

test('on auto, a scale up starts no copies on a machine whose copies failed until its wait is over, and counts it as a start there', function (array $scaling, float $cpu) {
    ['workspace' => $workspace, 'web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    liveContainer($web);
    // web has no room: only b could take copies.
    $web->forceFill(['inventory_scanned_at' => now(), 'memory_used_mb' => 3600])->save();
    scaleShop($web, [...$scaling, 'user_id' => $workspace->owner_id, 'nodes' => [$b->id]]);
    servingRow($web, $b, $live, [23001, 23002])->forceFill(['state' => 'failed', 'replicas' => 0, 'ports' => [], 'failed_at' => now(), 'error' => 'wg not found'])->save();
    $reporting = function () use ($web, $b, $cpu) {
        Machine::query()->whereKey([$web->id, $b->id])->update(['last_seen_at' => now()]);
        $samples = [];
        for ($ago = 0; $ago <= 120; $ago += 15) {
            $samples[] = ['machine_id' => $web->id, 'service' => 'docker:web000000001', 'ts' => now()->getTimestamp() - $ago, 'cpu' => $cpu];
        }
        ServiceSample::query()->insert($samples);
    };
    $onB = fn () => collect(nodeCommands('deploy'))->where('machine', $b->uid)->count();
    $reporting();

    // Just failed: nothing starts there for a minute.
    app(Autoscaler::class)->run();
    expect($onB())->toBe(0)
        ->and(AppScalingEvent::query()->latest('id')->first()->only(['action', 'reason']))
        ->toMatchArray(['action' => 'hold'])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toEndWith('Holding steady: copies on worker-b failed, so it waits before starting more there.');

    $this->travel(61)->seconds();
    $reporting();
    app(Autoscaler::class)->run();
    expect($onB())->toBe(1)
        ->and(remoteRow($b)->state)->toBe('starting');

    // That start counts: after failing again it waits two minutes, not one.
    finishNodeJob($b, 'deploy', state: 'failed', error: ['message' => 'image pull failed']);
    $this->travel(61)->seconds();
    $reporting();
    app(Autoscaler::class)->run();
    expect($onB())->toBe(1);
    $this->travel(60)->seconds();
    $reporting();
    app(Autoscaler::class)->run();
    expect($onB())->toBe(2);
})->with([
    'below its minimum' => [['mode' => 'auto', 'min' => 3, 'max' => 6, 'cpu_target' => 60], 15.0],
    'over its CPU target' => [['mode' => 'auto', 'min' => 1, 'max' => 6, 'cpu_target' => 60], 37.5],
]);

/** A report from the machine, through the gateway. */
function reportIn(Machine $machine): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'heartbeat', 'payload' => ['daemon_version' => $machine->daemon_version]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

test('after the panel heard from no machine, every machine gets LOST_AFTER from when reports came back, not from the last check', function () {
    ['web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    reportIn($web);
    reportIn($b);
    app(AppNodes::class)->checkNodes();
    // Nothing gets through for five minutes, while the checks run every minute.
    foreach (range(1, 5) as $minute) {
        $this->travel(60)->seconds();
        expect(app(AppNodes::class)->checkNodes())->toBe(0);
    }
    // Reports come back just before a check; b is still reconnecting.
    $this->travel(59)->seconds();
    reportIn($web);
    $this->travel(1)->seconds();
    $reporting = function (int $seconds) use ($web) {
        for ($s = 0; $s < $seconds; $s += 30) {
            $this->travel(min(30, $seconds - $s))->seconds();
            reportIn($web);
        }
    };

    expect(app(AppNodes::class)->checkNodes())->toBe(0)
        ->and(remoteRow($b)->state)->toBe('serving');
    $reporting(61);
    expect(app(AppNodes::class)->checkNodes())->toBe(0)
        ->and(remoteRow($b)->state)->toBe('serving');
    $reporting(60);
    expect(app(AppNodes::class)->checkNodes())->toBe(1)
        ->and(remoteRow($b)->state)->toBe('lost');
});

test('when the panel and its checks were down together, every machine gets LOST_AFTER once it’s back', function (bool $gateway) {
    ['web' => $web, 'b' => $b, 'live' => $live] = nodesSetup();
    servingRow($web, $b, $live);
    reportIn($web);
    reportIn($b);
    app(AppNodes::class)->checkNodes();
    $report = function () use ($web, $gateway) {
        if ($gateway) {
            reportIn($web);
        } else {
            // A report the gap went unnoticed by: only the checks' own gap shows it.
            $web->forceFill(['last_seen_at' => now()])->save();
        }
    };
    $reporting = function (int $seconds) use ($report) {
        for ($s = 0; $s < $seconds; $s += 30) {
            $this->travel(min(30, $seconds - $s))->seconds();
            $report();
        }
    };

    // Five minutes with no reports and no checks; web is back first.
    $this->travel(5)->minutes();
    $report();
    $this->travel(5)->seconds();
    expect(app(AppNodes::class)->checkNodes())->toBe(0)
        ->and(remoteRow($b)->state)->toBe('serving');
    $reporting(60);
    expect(app(AppNodes::class)->checkNodes())->toBe(0)
        ->and(remoteRow($b)->state)->toBe('serving');
    $reporting(60);
    expect(app(AppNodes::class)->checkNodes())->toBe(1)
        ->and(remoteRow($b)->state)->toBe('lost');
})->with([
    'the first report after the gap' => [true],
    'the gap in the checks alone' => [false],
]);
