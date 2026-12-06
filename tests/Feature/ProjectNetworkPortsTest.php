<?php

use App\Mcp\Scopes;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Projects\ProjectNetwork;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/** @param  list<array<string, mixed>>  $services */
function networkPortsMachine(Workspace $workspace, string $name, string $ip, array $services = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => $ip]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => 'v0.2.0', 'inventory' => ['services' => $services],
        'facts' => ['docker_version' => '27.3.1', 'interfaces' => [['name' => 'docker0', 'addresses' => ['172.17.0.1/16']]]],
    ])->save();

    return $machine;
}

/** @return array{0: Workspace, 1: Machine, 2: Machine, 3: Project, 4: string} */
function networkPortsSetup(): array
{
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    Notification::fake();
    test()->withoutDefer();

    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1]);
    $web = networkPortsMachine($workspace, 'web-1', '203.0.113.10', [
        ['key' => 'docker:shop', 'name' => 'serveros-shop-aaaaaaaaaaaa', 'kind' => 'app', 'status' => 'running', 'details' => []],
    ]);
    $db = networkPortsMachine($workspace, 'db-1', '203.0.113.20');
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $web->id, 'user_id' => $workspace->owner_id,
        'kind' => 'deploy', 'service' => 'shop', 'state' => 'succeeded', 'result' => [],
        'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('a', 40), 'env' => ['APP_ENV' => 'production'], 'port' => 3000]],
    ]);
    $project = tap($workspace->projects()->make(['name' => 'Shop']), fn (Project $p) => $p->forceFill(['uid' => 'kq7x2m9wza'])->save());
    $project->nodes()->create(['machine_id' => $web->id, 'environment_id' => $project->production()->id, 'name' => 'shop', 'kind' => 'app', 'template' => null]);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    return [$workspace, $web, $db, $project, mcpKey($workspace, $member, [Scopes::READ, Scopes::WRITE])];
}

/** @return list<array{port: int, target: string}> what the newest network job for the machine offers */
function networkPortsOffered(Machine $machine): array
{
    return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'network')->latest()->firstOrFail()->command['job']['expose'];
}

test('a machine keeps its own ports out of a project’s network', function (int $port, bool $offered) {
    expect(ProjectNetwork::offers($port))->toBe($offered);
})->with([[22, false], [80, false], [443, false], [1023, false], [2019, false], [2375, false], [2376, false], [8090, false], [47019, false], [0, false], [70000, false],
    [5432, true], [6379, true], [3306, true], [27017, true], [1024, true]]);

test('an app can’t be deployed under the name of a project’s cache, so the cache’s port is the only one offered', function () {
    [$workspace, , $db, , $key] = networkPortsSetup();

    $added = mcpCall($workspace, $key, 'add_project_resource', ['project' => 'Shop', 'kind' => 'cache', 'machine' => 'db-1']);
    expect($added['error'])->toBeFalse($added['text']);
    $name = $added['data']['added']['name'];
    $cache = DaemonJob::query()->where('machine_id', $db->id)->where('kind', 'deploy')->where('service', $name)->sole();
    $port = (int) $cache->command['job']['port'];
    $cache->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    expect(networkPortsOffered($db))->toBe([['port' => $port, 'target' => "127.0.0.1:{$port}"]]);

    $replaced = mcpCall($workspace, $key, 'deploy_from_git', [
        'machine' => 'db-1', 'repo' => 'https://git.example.net/someone/app.git', 'ref' => str_repeat('c', 40), 'name' => $name, 'port' => 2019, 'replace' => true,
    ]);

    expect($replaced['error'])->toBeTrue()
        ->and($replaced['text'])->toContain('Choose another name')
        ->and(DaemonJob::query()->where('machine_id', $db->id)->where('kind', 'deploy')->count())->toBe(1);

    $connected = mcpCall($workspace, $key, 'connect_project_app', ['project' => 'Shop', 'app' => 'shop', 'resource' => $name]);
    expect($connected['error'])->toBeFalse($connected['text'])
        ->and(networkPortsOffered($db))->toBe([['port' => $port, 'target' => "127.0.0.1:{$port}"]]);
});

test('an app deploy already stored under a cache’s name doesn’t choose the port, and can’t be retried', function () {
    [$workspace, , $db, , $key] = networkPortsSetup();

    $added = mcpCall($workspace, $key, 'add_project_resource', ['project' => 'Shop', 'kind' => 'cache', 'machine' => 'db-1']);
    $name = $added['data']['added']['name'];
    $cache = DaemonJob::query()->where('machine_id', $db->id)->where('kind', 'deploy')->where('service', $name)->sole();
    $port = (int) $cache->command['job']['port'];
    $cache->forceFill(['state' => 'succeeded', 'finished_at' => now(), 'created_at' => now()->subHour()])->save();
    // As left by a deploy from before this was checked.
    $planted = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $db->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => $name, 'state' => 'failed', 'result' => [],
        'command' => ['job' => ['type' => 'deploy', 'service' => $name, 'repo' => 'https://git.example.net/someone/app.git', 'commit' => str_repeat('c', 40), 'dockerfile' => 'Dockerfile', 'port' => 2019, 'env' => []]],
    ]);

    $retried = mcpCall($workspace, $key, 'retry_job', ['job' => $planted->id]);
    expect($retried['error'])->toBeTrue()
        ->and($retried['text'])->toContain('Choose another name');

    $planted->forceFill(['state' => 'succeeded'])->save();
    $connected = mcpCall($workspace, $key, 'connect_project_app', ['project' => 'Shop', 'app' => 'shop', 'resource' => $name]);
    expect($connected['error'])->toBeFalse($connected['text'])
        ->and(networkPortsOffered($db))->toBe([['port' => $port, 'target' => "127.0.0.1:{$port}"]]);
});

test('a cache deployed on a port the machine keeps is not offered', function () {
    [$workspace, , $db, , $key] = networkPortsSetup();

    $added = mcpCall($workspace, $key, 'add_project_resource', ['project' => 'Shop', 'kind' => 'cache', 'machine' => 'db-1']);
    $name = $added['data']['added']['name'];
    $cache = DaemonJob::query()->where('machine_id', $db->id)->where('kind', 'deploy')->where('service', $name)->sole();
    $command = $cache->command;
    $command['job']['port'] = 2019;
    $cache->forceFill(['state' => 'succeeded', 'command' => $command])->save();

    $connected = mcpCall($workspace, $key, 'connect_project_app', ['project' => 'Shop', 'app' => 'shop', 'resource' => $name]);
    expect($connected['error'])->toBeFalse($connected['text'])
        ->and(networkPortsOffered($db))->toBe([]);
});
