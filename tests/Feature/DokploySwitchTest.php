<?php

use App\Enums\Plan;
use App\Enums\WorkspacePermission;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCustomRole;
use App\Support\Activity\ActivityLine;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\Dokploy\DokploySwitch;
use App\Support\Imports\Imports;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

/**
 * A machine running Dokploy's Traefik, and an import whose apps have moved:
 * an app with an https domain, a Compose app, and an app behind basic auth.
 *
 * @return array{0: Workspace, 1: Machine, 2: Import}
 */
function dokploySwitchImport(bool $traefikManaged = false, ?Closure $gateway = null): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => $gateway ?? Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'old-box']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53',
        'facts' => ['docker_version' => '28.5.0'],
        'inventory' => ['services' => [
            ['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => $traefikManaged ? ['managed' => 'true'] : []],
        ]],
    ])->save();

    $compose = "services:\n  web:\n    image: nginx:1.27-alpine\n  cache:\n    image: redis:7\n";
    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'prj', 'name' => 'Shop'],
        'environments' => [['environmentId' => 'env', 'name' => 'production']],
        'services' => [
            ['kind' => 'application', 'applicationId' => 'store', 'environmentId' => 'env', 'name' => 'storefront', 'appName' => 'shop-storefront-1', 'sourceType' => 'docker', 'dockerImage' => 'nginx',
                'domains' => [['host' => 'shop.example.com', 'path' => '/', 'port' => 3000, 'https' => true]]],
            ['kind' => 'compose', 'composeId' => 'edge', 'environmentId' => 'env', 'name' => 'edge', 'appName' => 'shop-edge-1', 'sourceType' => 'raw', 'composeFile' => $compose,
                'domains' => [['host' => 'edge.example.com', 'path' => '/', 'port' => 80, 'https' => false, 'serviceName' => 'web']]],
            ['kind' => 'application', 'applicationId' => 'admin', 'environmentId' => 'env', 'name' => 'admin', 'appName' => 'shop-admin-1', 'sourceType' => 'docker', 'dockerImage' => 'nginx',
                'domains' => [['host' => 'admin.example.com', 'port' => 80]], 'security' => [['username' => 'a', 'password' => 'b']]],
        ],
    ]]);
    $import = Import::query()->forceCreate([
        'workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id,
        'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot,
    ]);
    $deploys = [
        'application:store' => ['storefront', ['type' => 'deploy', 'service' => 'storefront', 'image' => 'nginx', 'port' => 3000, 'domains' => [], 'network' => 'serveros', 'commit' => str_repeat('a', 40)]],
        'compose:edge' => ['edge', ['type' => 'deploy', 'service' => 'edge', 'repo' => '', 'files' => ['compose.yaml' => $compose], 'compose_file' => 'compose.yaml', 'domains' => [], 'port' => null, 'commit' => str_repeat('b', 40)]],
        'application:admin' => ['admin', ['type' => 'deploy', 'service' => 'admin', 'image' => 'nginx', 'port' => 80, 'domains' => [], 'commit' => str_repeat('c', 40)]],
    ];
    foreach ($deploys as $key => [$service, $spec]) {
        $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => $service,
            'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => $spec]]);
        ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => $key, 'service' => $service, 'state' => ImportItem::DONE, 'daemon_job_id' => $job->id]);
    }

    return [$workspace, $machine, $import];
}

/** @return list<array<string, mixed>> */
function dokploySwitchJobsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (GatewayRequest $request) => json_decode($request->body(), true)['command']['job'] ?? null)
        ->filter()->values()->all();
}

function finishSwitchJob(string $id, string $state, array $result = [], array $log = []): void
{
    $job = DaemonJob::query()->findOrFail($id);
    $job->forceFill(['state' => $state, 'finished_at' => now(), 'result' => $result, 'log' => $log])->save();
    app(DokploySwitch::class)->jobFinished($job);
}

test('switching joins the apps to Dokploy’s network, adopts Traefik, then routes each domain to ServerOS', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $owner = $workspace->owner;

    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();

    // The app redeploys on Dokploy's network; the Compose app's web service joins it too, under its own name.
    $deploys = collect(dokploySwitchJobsSent())->keyBy('service');
    expect($deploys->keys()->all())->toBe(['storefront', 'edge'])
        ->and($deploys['storefront'])->toMatchArray(['network' => 'dokploy-network', 'image' => 'nginx', 'port' => 3000]);
    $compose = Yaml::parse($deploys['edge']['files']['compose.yaml']);
    expect($compose['services']['web']['networks'])->toBe(['default' => null, 'dokploy-network' => ['aliases' => ['serveros-edge-web']]])
        ->and($compose['services']['cache'])->not->toHaveKey('networks')
        ->and($compose['networks'])->toBe(['dokploy-network' => ['external' => true]])
        ->and($deploys['edge']['commit'])->not->toBe(str_repeat('b', 40));
    expect($import->fresh()->switch_state)->toBe('preparing');

    // Once both have joined, Traefik is adopted, which changes nothing about it.
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    $adopt = collect(dokploySwitchJobsSent())->last();
    expect($adopt)->toMatchArray(['type' => 'adopt', 'service' => 'docker:tr1'])
        ->and($import->fresh()->switch_state)->toBe('adopting');

    // Then the routes go in, from inside Traefik's container.
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
    $exec = collect(dokploySwitchJobsSent())->last();
    // Two domains, up to 15 seconds each, and room to spare.
    expect($exec)->toMatchArray(['type' => 'service_exec', 'service' => 'docker:tr1', 'timeout_secs' => 100])
        ->and($exec['env']['FILE'])->toBe("/etc/dokploy/traefik/dynamic/serveros-import-{$import->id}.yml")
        ->and($exec['env']['CHECKS'])->toBe('shop.example.com,https,/ edge.example.com,http,/');
    $routes = Yaml::parse($exec['env']['ROUTES'])['http'];
    expect($routes['services'])->toBe([
        "serveros-import-{$import->id}-1" => ['loadBalancer' => ['servers' => [['url' => 'http://storefront:3000']], 'passHostHeader' => true]],
        "serveros-import-{$import->id}-2" => ['loadBalancer' => ['servers' => [['url' => 'http://serveros-edge-web:80']], 'passHostHeader' => true]],
    ])
        ->and($routes['routers']["serveros-import-{$import->id}-1-websecure"])->toMatchArray(['rule' => 'Host(`shop.example.com`)', 'tls' => ['certResolver' => 'letsencrypt'], 'priority' => 100000])
        ->and($routes['routers']["serveros-import-{$import->id}-1-web"]['middlewares'])->toBe(['serveros-served', 'redirect-to-https@file'])
        ->and($routes['routers']["serveros-import-{$import->id}-2-web"])->toMatchArray(['rule' => 'Host(`edge.example.com`)', 'entryPoints' => ['web']])
        // The app behind basic auth stays on Dokploy.
        ->and($exec['env']['ROUTES'])->not->toContain('admin.example.com');

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['shop.example.com answers from ServerOS.', 'edge.example.com answers from ServerOS.', 'Switched 2 domains to ServerOS.']);
    expect(Imports::present($import->fresh())['switch'])->toMatchArray(['state' => 'switched'])
        ->and($import->fresh()->switched_at)->not->toBeNull()
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.switched')->sole()))->toContain('switched the domains to ServerOS for the import from https://dokploy.example.com (Switched 2 domains to ServerOS.)');
});

test('a domain that doesn’t answer from ServerOS leaves them all on Dokploy, and switching back takes the routes out', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    foreach (['storefront', 'edge'] as $service) {
        // Already on Dokploy's network: nothing to redeploy.
        $job = DaemonJob::query()->where('service', $service)->sole();
        $spec = $job->command['job'];
        $spec = $service === 'edge'
            ? [...$spec, 'files' => ['compose.yaml' => "services:\n  web:\n    image: nginx\n    networks:\n      default: ~\n      dokploy-network:\n        aliases: [serveros-edge-web]\nnetworks:\n  dokploy-network:\n    external: true\n"]]
            : [...$spec, 'network' => 'dokploy-network'];
        $job->forceFill(['command' => ['job' => $spec]])->save();
    }

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect(collect(dokploySwitchJobsSent())->pluck('type')->all())->toBe(['service_exec']);

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 4], ['shop.example.com answers from ServerOS.', 'edge.example.com didn’t answer from ServerOS.', 'Switched back: Dokploy serves every domain again.']);
    expect($import->fresh())->switch_state->toBe('failed')
        ->and($import->fresh()->switch_note)->toContain('edge.example.com didn’t answer from ServerOS.');

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    $back = collect(dokploySwitchJobsSent())->last();
    expect($back['command'])->toContain('rm -f "$FILE"')->and($import->fresh()->switch_state)->toBe('reverting');
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['Dokploy serves every domain again.']);
    expect($import->fresh()->switch_state)->toBe('reverted');

    expect(Activity::query()->whereIn('action', ['import.switch', 'import.switch_back', 'import.switch_failed'])->orderBy('id')->pluck('action')->all())
        ->toBe(['import.switch', 'import.switch_failed', 'import.switch_back']);
});

test('a switched import can’t be discarded or have its data copied over, and the page counts only what switches', function () {
    [$workspace, , $import] = dokploySwitchImport();
    // The app behind basic auth doesn't count.
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('switchable', 2));

    $import->forceFill(['switch_state' => 'switched'])->save();
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")
        ->assertSessionHasErrors(['import' => 'Its domains are switched to ServerOS. Switch them back before discarding it.']);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'The domains are on ServerOS now, so its databases take the writes. Switch the domains back before copying again.']);
    expect(Import::query()->whereKey($import->id)->exists())->toBeTrue();

    $import->forceFill(['switch_state' => 'reverted'])->save();
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")->assertRedirect();
    expect(Import::query()->whereKey($import->id)->exists())->toBeFalse();
});

test('a Compose service already on Dokploy’s network without ServerOS’s name for it joins again', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $job = DaemonJob::query()->where('service', 'edge')->sole();
    $job->forceFill(['command' => ['job' => [...$job->command['job'], 'files' => ['compose.yaml' => "services:\n  web:\n    image: nginx\n    networks:\n      - dokploy-network\n"]]]])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch");
    $edge = collect(dokploySwitchJobsSent())->firstWhere('service', 'edge');
    $compose = Yaml::parse($edge['files']['compose.yaml']);
    expect($compose['services']['web']['networks'])->toBe(['dokploy-network' => ['aliases' => ['serveros-edge-web']]])
        ->and($compose['networks'])->toBe(['dokploy-network' => ['external' => true]]);
});

test('a switch whose Traefik goes away fails with the reason and can be tried again', function () {
    [$workspace, $machine, $import] = dokploySwitchImport();
    foreach (DaemonJob::query()->where('kind', 'deploy')->get() as $job) {
        $job->forceFill(['command' => ['job' => [...$job->command['job'], 'network' => 'dokploy-network']]])->save();
    }
    ImportItem::query()->where('key', 'compose:edge')->update(['state' => ImportItem::FAILED]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect($import->fresh()->switch_state)->toBe('adopting');

    // Traefik stops in Dokploy before the routes are written.
    $machine->forceFill(['inventory' => ['services' => []]])->save();
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
    expect($import->fresh())->switch_state->toBe('failed')
        ->and($import->fresh()->switch_note)->toBe('Dokploy’s Traefik isn’t running on old-box, so there’s nothing to switch through.');

    // Back again, Switch domains runs.
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true']]]]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect($import->fresh()->switch_state)->toBe('switching');
});

test('switching needs an admin, a moved app with a domain, and isn’t started twice', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)->post($workspace->url()."/imports/{$import->id}/switch")->assertForbidden();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])
        ->assertSessionHasErrors(['import' => 'Its domains aren’t switched, so there’s nothing to switch back.']);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'It’s switching already. Wait for it to finish.']);

    ImportItem::query()->update(['state' => ImportItem::FAILED]);
    $import->forceFill(['switch_state' => null])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'No moved app has a domain to switch. Move them first, or check the notes on each.']);
});

test('switching takes what managing machines does, as well as settings', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $workspace->forceFill(['plan' => Plan::Business, 'trial_ends_at' => null])->save();
    $role = WorkspaceCustomRole::query()->forceCreate(['workspace_id' => $workspace->id, 'name' => 'Settings only', 'permissions' => [WorkspacePermission::ManageSettings->value]]);
    $sam = User::factory()->create();
    $workspace->members()->attach($sam, ['role' => 'member', 'custom_role_id' => $role->id]);
    expect($workspace->fresh()->allows($sam, WorkspacePermission::ManageSettings))->toBeTrue();

    $this->actingAs($sam)->post($workspace->url()."/imports/{$import->id}/switch")->assertForbidden();
    expect(dokploySwitchJobsSent())->toBe([]);
});

test('nothing switches on a machine moved to another workspace, or one that’s offline', function () {
    [$workspace, $machine, $import] = dokploySwitchImport();
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'old-box isn’t in this workspace any more. Choose another machine to move it to.']);

    $machine->forceFill(['workspace_id' => $workspace->id, 'last_seen_at' => now()->subHour()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasErrors('import');
    expect(dokploySwitchJobsSent())->toBe([])->and($import->fresh()->switch_state)->toBeNull();
});

test('a machine that leaves the workspace while its apps join fails the switch, with no routes written', function () {
    [$workspace, $machine, $import] = dokploySwitchImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }

    expect($import->fresh())->switch_state->toBe('failed')->switch_note->toBe('old-box isn’t in this workspace any more. Choose another machine to move it to.')
        ->and(collect(dokploySwitchJobsSent())->pluck('type')->all())->toBe(['deploy', 'deploy']);
});

test('an agent switches domains only with a key that may run commands', function () {
    [$workspace, , $import] = dokploySwitchImport();

    $writeOnly = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]), 'switch_import_domains', ['import' => $import->id]);
    expect($writeOnly['error'])->toBeTrue()
        ->and($writeOnly['text'])->toContain('can’t run commands')
        ->and(dokploySwitchJobsSent())->toBe([]);

    $commands = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]), 'switch_import_domains', ['import' => $import->id]);
    expect($commands['error'])->toBeFalse()
        ->and($commands['data']['domains'])->toBe(['shop.example.com', 'edge.example.com']);
});

test('apps that join straight away start the routes once, after the last of them', function () {
    // A machine that finishes each deploy before the panel has linked it.
    [$workspace, , $import] = dokploySwitchImport(gateway: function (GatewayRequest $request) {
        $body = json_decode($request->body(), true);
        if (($body['command']['job']['type'] ?? null) === 'deploy') {
            DaemonJob::query()->whereKey($body['id'])->update(['state' => 'succeeded', 'finished_at' => now()]);
        }

        return Http::response(['queued' => true], 202);
    });

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();

    expect(collect(dokploySwitchJobsSent())->pluck('type')->all())->toBe(['deploy', 'deploy', 'adopt'])
        ->and($import->fresh()->switch_state)->toBe('adopting')
        ->and(ImportItem::query()->whereNotNull('route_state')->pluck('route_state', 'service')->all())->toBe(['storefront' => 'ready', 'edge' => 'ready']);
});

test('a switch that can’t send its first deploy says why, and Dokploy keeps every domain', function () {
    [$workspace, , $import] = dokploySwitchImport(gateway: fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands')
        ? Http::response([], 500)
        : Http::response([], 200));

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'storefront couldn’t join Dokploy’s network: The gateway could not queue the deploy job.']);
    expect($import->fresh()->switch_state)->toBe('failed')
        ->and(ImportItem::query()->whereNotNull('route_state')->pluck('route_state', 'service')->all())->toBe(['storefront' => 'failed'])
        ->and(Activity::query()->where('action', 'import.switch')->exists())->toBeFalse();
});

test('a switch stuck partway can be started again or switched back once its job is over', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:tr1', 'state' => 'running', 'command' => ['timeout_secs' => 160, 'job' => ['type' => 'service_exec']]]);
    $import->forceFill(['switch_state' => 'switching', 'switch_job_id' => $job->id])->save();

    // Its job still runs: it's switching.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'It’s switching already. Wait for it to finish.']);

    // Stopped, it may still run on the machine until its time is up.
    $job->forceFill(['state' => 'cancelled', 'finished_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])
        ->assertSessionHasErrors(['import' => 'Its domains aren’t switched, so there’s nothing to switch back.']);

    // Over without word reaching the import: switching back takes it.
    $this->travel(4)->minutes();
    // The machine kept reporting in meanwhile.
    Machine::query()->whereKey($import->machine_id)->update(['last_seen_at' => now()]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->switch_state)->toBe('reverting')
        ->and($import->fresh()->switch_job_id)->not->toBe($job->id);
    // Word of the old job, coming late, changes nothing.
    finishSwitchJob($job->id, 'succeeded', ['exit_code' => 0]);
    expect($import->fresh()->switch_state)->toBe('reverting');

    // Claimed but never queued: after five minutes it can start again.
    $import->forceFill(['switch_state' => 'preparing', 'switch_job_id' => null])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'It’s switching already. Wait for it to finish.']);
    $this->travel(6)->minutes();
    // The machine kept reporting in meanwhile.
    Machine::query()->whereKey($import->machine_id)->update(['last_seen_at' => now()]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect($import->fresh()->switch_state)->toBe('preparing')
        ->and(ImportItem::query()->where('route_state', 'joining')->whereNotNull('route_job_id')->count())->toBe(2);
});

test('a switch whose job the machine never answers counts as stuck once the job’s time is up', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:tr1', 'state' => 'queued', 'command' => ['timeout_secs' => 100, 'job' => ['type' => 'service_exec']]]);
    $import->forceFill(['switch_state' => 'switching', 'switch_job_id' => $job->id])->save();

    // Within its time, and a little more: it may yet answer.
    $this->travel(200)->seconds();
    expect(Imports::present($import->fresh())['switch']['stale'])->toBeFalse();

    $this->travel(30)->seconds();
    // The machine kept reporting in meanwhile; only this job went quiet.
    Machine::query()->whereKey($machine->id)->update(['last_seen_at' => now()]);
    expect(Imports::present($import->fresh())['switch']['stale'])->toBeTrue();
    // So the page stops waiting on it, and it can be switched back.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->switch_state)->toBe('reverting');
});

test('a stuck switch is taken back by one request, and not while a stopped deploy may still run', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $deploy = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy',
        'service' => 'storefront', 'state' => 'cancelled', 'finished_at' => now(), 'command' => ['timeout_secs' => 900, 'job' => ['type' => 'deploy']]]);
    $this->travel(-10)->minutes();
    $import->forceFill(['switch_state' => 'preparing', 'switch_job_id' => null])->save();
    $this->travelBack();
    ImportItem::query()->where('service', 'storefront')->update(['route_state' => 'joining', 'route_job_id' => $deploy->id]);

    // Stopped in the panel a moment ago, the deploy may still be running on the machine.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'It’s switching already. Wait for it to finish.']);

    // Past its time, two requests at once find it stale; only the first takes it.
    $this->travel(17)->minutes();
    $first = Import::query()->findOrFail($import->id);
    $second = Import::query()->findOrFail($import->id);
    $claim = fn (Import $import) => (new ReflectionMethod(DokploySwitch::class, 'claim'))->invoke(app(DokploySwitch::class), $import, null, ['switched', 'failed', 'reverted'], 'preparing', true);
    expect($claim($first))->toBeTrue()
        ->and($claim($second))->toBeFalse();
});

test('a deploy from a stuck switch, finishing late, can’t start routes alongside a retry', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $old = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy',
        'service' => 'storefront', 'state' => 'running', 'command' => ['job' => ['type' => 'deploy']]]);
    $this->travel(-10)->minutes();
    $import->forceFill(['switch_state' => 'preparing', 'switch_job_id' => null])->save();
    $this->travelBack();
    ImportItem::query()->where('service', 'storefront')->update(['route_state' => 'joining', 'route_job_id' => $old->id]);
    // The machine went quiet: the panel gave up on the deploy, so the switch is stale.
    $old->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    $seen = Import::query()->findOrFail($import->id);

    // Its word arrives first: it takes the switch on, and a retry that found it stale gets nothing.
    finishSwitchJob($old->id, 'succeeded');
    expect($import->fresh()->switch_state)->toBe('adopting');
    expect(fn () => app(DokploySwitch::class)->start($seen, $workspace->owner))->toThrow(RuntimeException::class, 'It’s switching already. Wait for it to finish.');

    // The other way round: once a retry has marked the apps afresh, the old deploy's word changes nothing.
    $import->forceFill(['switch_state' => 'failed'])->save();
    ImportItem::query()->where('service', 'storefront')->update(['route_state' => 'joining', 'route_job_id' => $old->id]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    $sent = count(dokploySwitchJobsSent());
    finishSwitchJob($old->id, 'succeeded');
    expect($import->fresh()->switch_state)->toBe('preparing')
        ->and(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and(ImportItem::query()->where('route_state', 'joining')->count())->toBe(2);
});

test('an adopt or a switch from a stuck switch, finishing as it’s switched back, changes nothing', function (string $kind, string $state) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    $old = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => $kind,
        'service' => 'docker:tr1', 'state' => 'failed', 'finished_at' => now(), 'command' => ['timeout_secs' => 100, 'job' => ['type' => $kind]]]);
    $this->travel(-10)->minutes();
    $import->forceFill(['switch_state' => $state, 'switch_job_id' => $old->id, 'switched_at' => now()])->save();
    $this->travelBack();
    $old->forceFill(['state' => 'succeeded', 'result' => ['exit_code' => 0], 'log' => ['Switched 2 domains to ServerOS.']])->save();

    // The old job's word comes in, and right after it has found the import, a switch back takes the stale switch over.
    $once = true;
    DB::listen(function ($query) use (&$once, $workspace, $import) {
        if ($once && str_contains($query->sql, 'from "imports" where "switch_job_id"')) {
            $once = false;
            app(DokploySwitch::class)->back(Import::query()->findOrFail($import->id), $workspace->owner);
        }
    });
    app(DokploySwitch::class)->jobFinished($old);

    $after = $import->fresh();
    expect($once)->toBeFalse()
        ->and($after->switch_state)->toBe('reverting')
        ->and($after->switch_job_id)->not->toBe($old->id)
        ->and(collect(dokploySwitchJobsSent())->pluck('command')->filter()->values()->all())->toBe([DokploySwitch::revertCommand()])
        ->and(Activity::query()->where('action', 'import.switched')->exists())->toBeFalse();
})->with([
    'an adopt' => ['adopt', 'adopting'],
    'a switch' => ['service_exec', 'switching'],
]);

test('a switch back that doesn’t run leaves the domains switched', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $import->forceFill(['switch_state' => 'switched', 'switched_at' => now()])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    finishSwitchJob($import->fresh()->switch_job_id, 'failed', [], ['sh: can’t remove the file']);
    expect($import->fresh()->switch_state)->toBe('switched')
        ->and($import->fresh()->switch_note)->toContain('can’t remove the file');

    // Nor when Traefik is gone before it's sent.
    $machine->forceFill(['inventory' => ['services' => []]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])
        ->assertSessionHasErrors('import');
    expect($import->fresh()->switch_state)->toBe('switched');

    // Its data can't be copied over, and it can't be discarded.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'The domains are on ServerOS now, so its databases take the writes. Switch the domains back before copying again.']);
    $import->forceFill(['switch_state' => 'failed'])->save();
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")
        ->assertSessionHasErrors(['import' => 'Its domains are switched to ServerOS. Switch them back before discarding it.']);
});

test('switching waits for a data copy that’s running', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $copy = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:pg1', 'state' => 'running', 'command' => ['job' => ['type' => 'service_exec']]]);
    ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => 'postgres:db', 'service' => 'db', 'state' => ImportItem::DONE, 'data_state' => 'copying', 'data_job_id' => $copy->id]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'A database’s data is still copying. Wait for it to finish, then switch.']);
    expect($import->fresh()->switch_state)->toBeNull();

    $copy->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    ImportItem::query()->where('key', 'postgres:db')->update(['data_state' => 'copied']);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
});

test('switching again marks each app afresh, whatever an earlier switch left on it', function () {
    [$workspace, , $import] = dokploySwitchImport();
    ImportItem::query()->update(['route_state' => 'joining', 'route_job_id' => (string) Str::uuid()]);
    $import->forceFill(['switch_state' => 'failed'])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();

    $items = ImportItem::query()->get()->keyBy('service');
    expect($items['storefront']->route_state)->toBe('joining')
        ->and($items['edge']->route_state)->toBe('joining')
        ->and($items['admin']->route_state)->toBeNull()
        ->and(DaemonJob::query()->whereKey([$items['storefront']->route_job_id, $items['edge']->route_job_id])->where('kind', 'deploy')->count())->toBe(2);

    // So their deploys finishing carry the switch on.
    foreach ([$items['storefront'], $items['edge']] as $item) {
        finishSwitchJob($item->route_job_id, 'succeeded');
    }
    expect($import->fresh()->switch_state)->toBe('adopting');
});

test('only plain hosts and paths are switched', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['name'] === 'storefront') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['domains'] = [
                ['host' => 'Shop.Example.com', 'path' => '/', 'port' => 3000, 'https' => true, 'service' => null],
                ['host' => '*.example.com', 'path' => '/', 'port' => 3000, 'https' => true, 'service' => null],
                ['host' => 'x.example.com`) || Host(`evil.test', 'path' => '/', 'port' => 3000, 'https' => true, 'service' => null],
                ['host' => 'api.example.com', 'path' => '/v1 x', 'port' => 3000, 'https' => true, 'service' => null],
                ['host' => 'health.example.com', 'path' => "/health\n", 'port' => 3000, 'https' => true, 'service' => null],
                ['host' => "docs.example.com\n", 'path' => '/', 'port' => 3000, 'https' => true, 'service' => null],
            ];
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    $targets = app(DokploySwitch::class)->targets($import->fresh(), $import->machine);
    expect(collect($targets)->firstWhere('alias', 'storefront')['domains'])->toBe([['host' => 'shop.example.com', 'path' => '/', 'port' => 3000, 'https' => true]]);
});

test('discarding waits for a switch that starts at the same moment', function () {
    [$workspace, , $import] = dokploySwitchImport();

    // Right after Discard has read the import, a switch claims it.
    $once = true;
    DB::listen(function ($query) use (&$once, $workspace, $import) {
        if ($once && str_contains($query->sql, 'select * from "imports" where "id" = ?')) {
            $once = false;
            app(DokploySwitch::class)->start(Import::query()->findOrFail($import->id), $workspace->owner);
        }
    });
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")
        ->assertSessionHasErrors(['import' => 'Its domains are switched to ServerOS. Switch them back before discarding it.']);

    expect($once)->toBeFalse()
        ->and(Import::query()->find($import->id)?->switch_state)->toBe('preparing');
});

test('a stuck switch taken over counts as switched until a switch back says its routes are gone', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    // The routes went in, but word of it never came.
    $old = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:tr1', 'state' => 'failed', 'finished_at' => now(), 'command' => ['timeout_secs' => 100, 'job' => ['type' => 'service_exec']]]);
    $import->forceFill(['switch_state' => 'switching', 'switch_job_id' => $old->id])->save();
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('summary.switch.stale', true));

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->switched_at)->not->toBeNull();

    // The switch back doesn't run: the routes may still be there, so it stays switched.
    finishSwitchJob($import->fresh()->switch_job_id, 'failed', [], ['sh: can’t remove the file']);
    expect($import->fresh()->switch_state)->toBe('switched');
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'The domains are on ServerOS now, so its databases take the writes. Switch the domains back before copying again.']);

    // Once one does, it's clear.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['Dokploy serves every domain again.']);
    expect($import->fresh())->switch_state->toBe('reverted')->switched_at->toBeNull();
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('summary.switch.stale', false));
});

test('copying waits while the domains are switching', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $import->forceFill(['switch_state' => 'preparing'])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'The domains are switching. Wait for it to finish, then copy.']);
});

test('a Compose app switches its service with a plain domain, past one without', function () {
    [, , $import] = dokploySwitchImport();
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['name'] === 'edge') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['domains'] = [
                ['host' => '*.example.com', 'path' => '/', 'port' => 80, 'https' => false, 'service' => 'cache'],
                ['host' => 'edge.example.com', 'path' => '/', 'port' => 80, 'https' => false, 'service' => 'web'],
            ];
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    $edge = collect(app(DokploySwitch::class)->targets($import->fresh(), $import->machine))->firstWhere('item.service', 'edge');
    expect($edge['alias'])->toBe('serveros-edge-web')
        ->and($edge['domains'])->toBe([['host' => 'edge.example.com', 'path' => '/', 'port' => 80, 'https' => false]]);
});

test('a domain Traefik answers with a 502 of its own doesn’t count as switched', function () {
    $dir = sys_get_temp_dir().'/switch-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    // Traefik marks every answer, its own 502 too, when the app doesn't answer.
    file_put_contents("{$dir}/bin/wget", "#!/bin/sh\nprintf '  HTTP/1.1 502 Bad Gateway\\n  X-Served-By: serveros\\n' >&2\nexit 1\n");
    file_put_contents("{$dir}/bin/sleep", "#!/bin/sh\nexit 0\n");
    chmod("{$dir}/bin/wget", 0755);
    chmod("{$dir}/bin/sleep", 0755);
    file_put_contents("{$dir}/switch.sh", DokploySwitch::switchCommand());

    $env = 'PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' FILE='.escapeshellarg("{$dir}/routes.yml").' ROUTES=routes CHECKS='.escapeshellarg('shop.example.com,https,/');
    exec("{$env} sh ".escapeshellarg("{$dir}/switch.sh").' 2>&1', $out, $code);

    expect($code)->toBe(4)
        ->and(implode("\n", $out))->toContain('shop.example.com didn’t answer from ServerOS.')
        ->and(file_exists("{$dir}/routes.yml"))->toBeFalse();

    // A real answer from the app, with ServerOS's mark, keeps the routes.
    file_put_contents("{$dir}/bin/wget", "#!/bin/sh\nprintf '  HTTP/1.1 200 OK\\n  X-Served-By: serveros\\n' >&2\n");
    exec("{$env} sh ".escapeshellarg("{$dir}/switch.sh").' 2>&1', $out2, $code2);
    expect($code2)->toBe(0)->and(file_get_contents("{$dir}/routes.yml"))->toBe("routes\n");
    exec('rm -rf '.escapeshellarg($dir));
});

test('a domain whose app never answers gives up in time', function () {
    $dir = sys_get_temp_dir().'/switch-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    // The app takes the connection and says nothing: wget waits for its read timeout, here a second for each of the 5 it's given.
    file_put_contents("{$dir}/bin/wget", "#!/bin/sh\necho \"$*\" >> {$dir}/calls\ncase \" $* \" in *' -T 5 '*) sleep 1; exit 1;; esac\nsleep 600\n");
    chmod("{$dir}/bin/wget", 0755);
    file_put_contents("{$dir}/switch.sh", DokploySwitch::switchCommand());

    $env = 'PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' FILE='.escapeshellarg("{$dir}/routes.yml").' ROUTES=routes CHECKS='.escapeshellarg('slow.example.com,http,/');
    $started = microtime(true);
    exec("timeout 60 env {$env} sh ".escapeshellarg("{$dir}/switch.sh").' 2>&1', $out, $code);
    $took = microtime(true) - $started;

    // 15 seconds for the domain, and one more try that started inside them.
    expect($code)->toBe(4)
        ->and($took)->toBeLessThan(25)
        ->and(implode("\n", $out))->toContain('slow.example.com didn’t answer from ServerOS.')
        ->and(file_exists("{$dir}/routes.yml"))->toBeFalse();
    exec('rm -rf '.escapeshellarg($dir));
});

test('the switch scripts are valid shell and put everything back when a domain fails', function () {
    foreach ([DokploySwitch::switchCommand(), DokploySwitch::revertCommand()] as $script) {
        $file = tempnam(sys_get_temp_dir(), 'switch');
        file_put_contents($file, $script);
        exec('sh -n '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        expect($code)->toBe(0, implode("\n", $out));
    }
    expect(DokploySwitch::switchCommand())->toContain('rm -f "$FILE"')->toContain('exit 4')->toContain('x-served-by: serveros')
        ->toContain("trap '[ \"\$kept\" = 1 ] || rm -f")->toContain("trap 'exit 5' TERM INT HUP");
});
