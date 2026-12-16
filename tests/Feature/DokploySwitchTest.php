<?php

use App\Actions\Machines\MoveMachines;
use App\Enums\Plan;
use App\Enums\WorkspacePermission;
use App\Jobs\ReadImport;
use App\Mcp\Scopes;
use App\Mcp\Tools\Import\SwitchImportDomains;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCustomRole;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\Dokploy\DokploySwitch;
use App\Support\Imports\Imports;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;

/**
 * A machine running Dokploy's Traefik, and an import whose apps have moved:
 * an app with an https domain, a Compose app, and an app behind basic auth.
 * Switch domains is turned on, unless $on is false.
 *
 * @return array{0: Workspace, 1: Machine, 2: Import}
 */
function dokploySwitchImport(bool $traefikManaged = false, ?Closure $gateway = null, bool $on = true): array
{
    if ($on) {
        config()->set('imports.dokploy.switch', true);
        // Some of these copy data on purpose, to see the switch hold it off.
        config()->set('imports.dokploy.copy', true);
    }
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

/**
 * What the check says on a machine where Traefik has Dokploy's own routes
 * for each domain, each copy's name leads to its own containers only, and
 * each copy answers 200. $edit changes any of it first. The HTTP routers
 * are kept by host here and listed together, as Traefik lists them; TCP
 * routers go in 'tcp'.
 *
 * @return list<string>
 */
function dokployCheckSays(Import $import, ?Closure $edit = null): array
{
    $import = $import->fresh();
    $said = ['routers' => [], 'tcp' => [], 'dns' => [], 'direct' => [], 'before' => []];
    $n = 0;
    foreach (app(DokploySwitch::class)->targets($import, $import->machine) as $target) {
        $app = (string) $target['item']->service;
        foreach ($target['domains'] as $route) {
            $n++;
            // As Dokploy writes them: its priority is the rule's length, and an https domain's plain route sends people to https.
            $rule = 'Host(`'.$route['host'].'`)'.($route['path'] === '/' ? '' : ' && PathPrefix(`'.$route['path'].'`)');
            $said['routers'][$route['host']][] = ['name' => "dokploy-{$app}-router-{$n}@file", 'provider' => 'file', 'rule' => $rule, 'priority' => strlen($rule), 'entryPoints' => ['web'], 'status' => 'enabled', ...($route['https'] ? ['middlewares' => ['redirect-to-https@file']] : [])];
            if ($route['https']) {
                $said['routers'][$route['host']][] = ['name' => "dokploy-{$app}-router-websecure-{$n}@file", 'provider' => 'file', 'rule' => $rule, 'priority' => strlen($rule), 'entryPoints' => ['websecure'], 'status' => 'enabled', 'tls' => [...($route['tls'] ?? []), 'options' => 'default']];
            }
            $own = str_starts_with($route['alias'], 'serveros-') ? "serveros-{$app}-web-1" : "serveros-{$app}-abcdef1";
            $said['dns'][$route['alias']] = ["10.0.1.{$n} {$own}.dokploy-network"];
            $said['direct']["{$route['alias']} {$route['port']} {$route['host']} {$route['path']}"] = '200';
            $said['before']["{$route['host']} {$route['path']}"] = '200';
        }
    }
    $said = $edit === null ? $said : $edit($said);

    $lines = [];
    $lines[] = '@routers '.json_encode(array_merge(...array_values($said['routers'])));
    $lines[] = '@tcp '.json_encode($said['tcp']);
    foreach ($said['dns'] as $alias => $answers) {
        foreach ($answers as $answer) {
            $lines[] = "@dns {$alias} {$answer}";
        }
    }
    foreach ($said['direct'] as $probe => $code) {
        $lines[] = "@direct {$probe} {$code}";
    }
    foreach ($said['before'] as $probe => $code) {
        $lines[] = "@before {$probe} {$code}";
    }
    $lines[] = 'Checked Traefik’s routes and each copy.';

    return $lines;
}

/** Finishes the check the switch is waiting on, as the machine would say it. */
function finishSwitchCheck(Import $import, ?Closure $edit = null): void
{
    expect($import->fresh()->switch_state)->toBe('checking');
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], dokployCheckSays($import, $edit));
}

/** The switch's apps already on Dokploy's network, under ServerOS's names: Switch domains goes straight on. */
function dokploySwitchJoined(Import $import): void
{
    foreach (['storefront', 'edge'] as $service) {
        $job = DaemonJob::query()->where('service', $service)->sole();
        $spec = $job->command['job'];
        $spec = $service === 'edge'
            ? [...$spec, 'files' => ['compose.yaml' => "services:\n  web:\n    image: nginx\n    networks:\n      default: ~\n      dokploy-network:\n        aliases: [".DokploySwitch::composeAlias($import->id, 'edge', 'web')."]\nnetworks:\n  dokploy-network:\n    external: true\n"]]
            : [...$spec, 'network' => 'dokploy-network'];
        $job->forceFill(['command' => ['job' => $spec]])->save();
    }
}

/** Finishes the fresh scan a switch back asks for first, with the machine's inventory as it is now. */
function dokploySwitchLooked(Import $import): void
{
    $job = DaemonJob::query()->find($import->fresh()->switch_job_id);
    if ($job !== null && $job->kind === 'discover' && $job->isActive()) {
        finishSwitchJob($job->id, 'succeeded');
    }
}

/** Switches the import's domains all the way, as a machine where everything answers would. */
function dokploySwitchAll(Workspace $workspace, Import $import): void
{
    test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    expect($import->fresh()->switch_state)->toBe('switched');
}

test('switching joins the apps to Dokploy’s network, adopts Traefik, checks it and each copy, then routes each domain to ServerOS', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $owner = $workspace->owner;

    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();

    // The app redeploys on Dokploy's network; the Compose app's web service joins it too, under a name of the import's own.
    $deploys = collect(dokploySwitchJobsSent())->keyBy('service');
    expect($deploys->keys()->all())->toBe(['storefront', 'edge'])
        ->and($deploys['storefront'])->toMatchArray(['network' => 'dokploy-network', 'image' => 'nginx', 'port' => 3000]);
    $compose = Yaml::parse($deploys['edge']['files']['compose.yaml']);
    expect($compose['services']['web']['networks'])->toBe(['default' => null, 'dokploy-network' => ['aliases' => [DokploySwitch::composeAlias($import->id, 'edge', 'web')]]])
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

    // Then Traefik's routes are read and each copy asked straight from its container: nothing is written yet.
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
    $check = collect(dokploySwitchJobsSent())->last();
    // Two domains, up to 15 seconds each from the copy and 8 more through Traefik, and room to spare.
    expect($check)->toMatchArray(['type' => 'service_exec', 'service' => 'docker:tr1', 'command' => DokploySwitch::checkCommand(), 'timeout_secs' => 120])
        ->and($check['env'])->not->toHaveKey('ROUTES')
        // Each with the names of the copy's own containers, which its name on Dokploy's network must lead to only.
        ->and($check['env']['PROBES'])->toBe("shop.example.com / https storefront 3000 serveros-import-{$import->id}-check-1 - ".'^serveros-storefront-[0-9a-f]{7,12}(-b)?\.dokploy-network\.?$'
            ."\nedge.example.com / http ".DokploySwitch::composeAlias($import->id, 'edge', 'web')." 80 serveros-import-{$import->id}-check-2 - ".'^serveros-edge-[a-z0-9_.-]+-[0-9]+\.dokploy-network\.?$')
        ->and($import->fresh()->switch_adopted)->toBeTrue();

    // Then the routes go in, from inside Traefik's container.
    finishSwitchCheck($import);
    $exec = collect(dokploySwitchJobsSent())->last();
    // Two domains, up to 15 seconds each from the copy and as long through Traefik, and room to spare.
    expect($exec)->toMatchArray(['type' => 'service_exec', 'service' => 'docker:tr1', 'command' => DokploySwitch::switchCommand(), 'timeout_secs' => 160])
        ->and($exec['env'])->toMatchArray([
            'MODE' => 'switch',
            'FILE' => "/etc/dokploy/traefik/dynamic/serveros-import-{$import->id}.yml",
            'PREV' => "/etc/dokploy/traefik/dynamic/serveros-import-{$import->id}.prev",
            'PENDING' => "/etc/dokploy/traefik/dynamic/serveros-import-{$import->id}.pending",
            'LOCK' => "/tmp/serveros-import-{$import->id}.lock",
        ]);
    // Named afresh for this switch.
    $name = explode(' ', explode("\n", $exec['env']['PROBES'])[0])[5];
    expect($name)->toMatch("/^serveros-import-{$import->id}-[a-z0-9]{6}-1$/")
        // With what each domain answered through Traefik before, which its copy mustn't answer worse than.
        ->and(explode(' ', explode("\n", $exec['env']['PROBES'])[0])[6])->toBe('200')
        ->and(preg_match('~'.explode(' ', explode("\n", $exec['env']['PROBES'])[0])[7].'~', 'serveros-storefront-abcdef1-b.dokploy-network'))->toBe(1)
        ->and(preg_match('~'.explode(' ', explode("\n", $exec['env']['PROBES'])[0])[7].'~', 'serveros-storefront-api-abcdef1.dokploy-network'))->toBe(0);
    $base = substr($name, 0, -2);
    $routes = Yaml::parse($exec['env']['ROUTES'])['http'];
    expect($routes)->not->toHaveKey('middlewares')
        ->and($routes['services'])->toBe([
            "{$base}-1" => ['loadBalancer' => ['servers' => [['url' => 'http://storefront:3000']], 'passHostHeader' => true]],
            "{$base}-2" => ['loadBalancer' => ['servers' => [['url' => 'http://'.DokploySwitch::composeAlias($import->id, 'edge', 'web').':80']], 'passHostHeader' => true]],
        ])
        ->and($routes['routers']["{$base}-1-websecure"])->toBe(['rule' => 'Host(`shop.example.com`)', 'entryPoints' => ['websecure'], 'service' => "{$base}-1", 'priority' => 1000001, 'tls' => ['certResolver' => 'letsencrypt']])
        ->and($routes['routers']["{$base}-1-web"]['middlewares'])->toBe(['redirect-to-https@file'])
        ->and($routes['routers']["{$base}-2-web"])->toBe(['rule' => 'Host(`edge.example.com`)', 'entryPoints' => ['web'], 'service' => "{$base}-2", 'priority' => 1000001])
        // The app behind basic auth stays on Dokploy.
        ->and($exec['env']['ROUTES'])->not->toContain('admin.example.com');

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['shop.example.com/ answers from ServerOS (200).', 'edge.example.com/ answers from ServerOS (200).', '@live new', 'Switched 2 domains to ServerOS.']);
    expect(Imports::present($import->fresh())['switch'])->toMatchArray(['state' => 'switched', 'note' => "shop.example.com/ answers from ServerOS (200).\nedge.example.com/ answers from ServerOS (200).\nSwitched 2 domains to ServerOS."])
        ->and($import->fresh()->switched_at)->not->toBeNull()
        ->and(ImportItem::query()->where('routed', true)->pluck('service')->sort()->values()->all())->toBe(['edge', 'storefront'])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.switched')->sole()))->toContain('switched the domains to ServerOS for the import from https://dokploy.example.com (Switched 2 domains to ServerOS.)');
});

test('a domain that doesn’t answer through Traefik leaves them all on Dokploy, and switching back takes the routes out', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    // Already on Dokploy's network: nothing to redeploy.
    dokploySwitchJoined($import);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect(collect(dokploySwitchJobsSent())->pluck('type')->all())->toBe(['service_exec']);
    finishSwitchCheck($import);

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 4], ['shop.example.com/ answers from ServerOS (200).', 'edge.example.com/ answered 502 through Traefik, and 200 from ServerOS’s copy.', '@live none', 'Switched back: Dokploy serves every domain again.']);
    expect($import->fresh())->switch_state->toBe('failed')->switched_at->toBeNull()
        ->and($import->fresh()->switch_note)->toContain('edge.example.com/ answered 502 through Traefik')->not->toContain('@live')
        ->and(ImportItem::query()->where('routed', true)->exists())->toBeFalse();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    $back = collect(dokploySwitchJobsSent())->last();
    expect($back['command'])->toContain('rm -f "$FILE"')->and($import->fresh()->switch_state)->toBe('reverting');
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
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
    expect($compose['services']['web']['networks'])->toBe(['dokploy-network' => ['aliases' => [DokploySwitch::composeAlias($import->id, 'edge', 'web')]]])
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
    expect($import->fresh()->switch_state)->toBe('checking');
});

test('switching is off unless it’s turned on: no route, API endpoint, tool or buttons', function () {
    [$workspace, , $import] = dokploySwitchImport(on: false);
    $owner = $workspace->owner;
    expect(config('imports.dokploy.switch'))->toBeFalse();

    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertNotFound();
    $this->actingAs($owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('switches', false)->where('switchable', 0)->where('routes', []));

    $key = mcpKey($workspace);
    expect(collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name'))->not->toContain('switch_import_domains')
        ->and(mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'confirm' => 'old-box'])['error'])->toBeTrue();

    $workspace->forceFill(['plan' => Plan::Pro, 'trial_ends_at' => null])->save();
    [, $api] = McpToken::issueKey($workspace, $owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withHeader('Authorization', "Bearer {$api}")->postJson("/api/v1/imports/{$import->id}/switch", ['confirm' => 'old-box'])->assertNotFound();
    $this->withHeader('Authorization', "Bearer {$api}")->postJson('/api/v1/tools/switch_import_domains', ['import' => $import->id, 'confirm' => 'old-box'])->assertNotFound();
    expect(collect($this->withHeader('Authorization', "Bearer {$api}")->getJson('/api/v1/tools')->json('data'))->pluck('name'))->not->toContain('switch_import_domains')
        ->and($this->getJson('/api/v1/openapi.json')->json('paths'))->not->toHaveKey('/imports/{import}/switch')
        ->and(dokploySwitchJobsSent())->toBe([])
        ->and($import->fresh()->switch_state)->toBeNull();

    // Turned on, all of it is there.
    config()->set('imports.dokploy.switch', true);
    $this->actingAs($owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('switches', true)->where('switchable', 2));
    expect($this->getJson('/api/v1/openapi.json')->json('paths'))->toHaveKey('/imports/{import}/switch');
    $this->withHeader('Authorization', "Bearer {$api}")->postJson("/api/v1/imports/{$import->id}/switch", ['confirm' => 'old-box'])->assertOk();
    expect($import->fresh()->switch_state)->toBe('preparing');
});

test('turned off, no switch starts, but a switched import is switched back on the page, by an agent and through the API', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);
    $owner = $workspace->owner;
    config()->set('imports.dokploy.switch', false);
    $url = $workspace->url()."/imports/{$import->id}";

    // The page still says which apps serve from ServerOS, with no button to switch again.
    $this->actingAs($owner)->get($url)->assertInertia(fn ($page) => $page->where('switches', false)->where('switchable', 0)
        ->where('routes.application:store', ['held' => null, 'live' => true]));
    $this->actingAs($owner)->post("{$url}/switch")->assertNotFound();

    $key = mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]);
    expect(collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name'))->toContain('switch_import_domains');
    $start = mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'confirm' => 'old-box']);
    expect($start['error'])->toBeTrue()->and($start['text'])->toContain('Switching domains isn’t turned on on this panel. Only switching back (back: true) is.');
    $workspace->forceFill(['plan' => Plan::Pro, 'trial_ends_at' => null])->save();
    [, $api] = McpToken::issueKey($workspace, $owner, 'CI', Scopes::ALL, McpToken::API);
    expect($this->getJson('/api/v1/openapi.json')->json('paths'))->toHaveKey('/imports/{import}/switch');

    $this->actingAs($owner)->post("{$url}/switch", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->switch_state)->toBe('reverting');
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'failed', ['exit_code' => 1], ['ServerOS couldn’t remove the file.']);
    expect($import->fresh()->switch_state)->toBe('switched');

    // An agent's way back, or the API's, is there too.
    $this->withHeader('Authorization', "Bearer {$api}")->postJson("/api/v1/imports/{$import->id}/switch", ['back' => true, 'confirm' => 'old-box'])->assertOk();
    expect($import->fresh()->switch_state)->toBe('reverting');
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

test('a check that finishes after its machine moves to another workspace writes no routes there', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    $sent = count(dokploySwitchJobsSent());
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    finishSwitchCheck($import);
    expect($import->fresh())->switch_state->toBe('failed')->switch_note->toBe('old-box isn’t in this workspace any more, so nothing more is sent to it.')
        ->and(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and(ImportItem::query()->whereIn('route_state', ['sent', 'held'])->exists())->toBeFalse();
});

test('a stopped switch whose machine moved to another workspace isn’t checked there, and counts as switched', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import);
    $sent = count(dokploySwitchJobsSent());
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    finishSwitchJob($import->fresh()->switch_job_id, 'cancelled');
    expect(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and($import->fresh())->switch_state->toBe('switched')->switched_at->not->toBeNull()
        ->and($import->fresh()->switch_note)->toContain('old-box isn’t in this workspace any more, so nothing more is sent to it.');

    // Nor is it switched back from here.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasErrors('import');
    expect(count(dokploySwitchJobsSent()))->toBe($sent);
});

test('a switch back that finishes after its machine moves to another workspace takes no app off Dokploy’s network there, nor lets Traefik go', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    $import->forceFill(['switch_adopted' => true])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    $sent = count(dokploySwitchJobsSent());
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect(count(dokploySwitchJobsSent()))->toBe($sent)
        // The routes are out, as the machine said.
        ->and($import->fresh())->switch_state->toBe('reverted')->switched_at->toBeNull()
        ->and($import->fresh()->switch_note)->toBe("Dokploy serves every domain again.\nold-box isn’t in this workspace any more, so the apps stay on Dokploy’s network.")
        ->and(ImportItem::query()->whereNotNull('route_from')->count())->toBe(2)
        ->and($import->fresh()->switch_adopted)->toBeTrue();

    // Nor does imports:tidy send anything there.
    $this->travel(31)->minutes();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect(count(dokploySwitchJobsSent()))->toBe($sent);
});

test('an agent switches domains only with a key that may run commands', function () {
    [$workspace, , $import] = dokploySwitchImport();

    $writeOnly = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]), 'switch_import_domains', ['import' => $import->id, 'confirm' => 'old-box']);
    expect($writeOnly['error'])->toBeTrue()
        ->and($writeOnly['text'])->toContain('can’t run commands')
        ->and(dokploySwitchJobsSent())->toBe([]);

    $commands = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]), 'switch_import_domains', ['import' => $import->id, 'confirm' => 'old-box']);
    expect($commands['error'])->toBeFalse()
        ->and($commands['data']['domains'])->toBe(['shop.example.com', 'edge.example.com']);
});

test('switching back says that what ServerOS’s databases took while the domains were switched is lost, on the page and to agents', function () {
    $lost = 'Anything written to ServerOS’s databases while the domains were switched is lost: Dokploy’s databases never got it.';
    expect((string) file_get_contents(resource_path('js/pages/workspace/ImportShow.vue')))->toContain("Then the moved apps go back to the network they had. {$lost}")
        // And that Dokploy serves every domain straight away only once its apps answer.
        ->toContain('ServerOS checks Dokploy’s app for each domain answers, then takes its routes out of Dokploy’s Traefik, so Dokploy serves every domain again, straight away. If one doesn’t answer, nothing changes.')
        ->and(app(SwitchImportDomains::class)->description())->toContain("back on the network it had (on Dokploy’s network, Dokploy’s services answer to their names). {$lost}")
        ->and(app(SwitchImportDomains::class)->inputSchema()['properties']['back']['description'])->toContain('Anything written to ServerOS’s databases while they were switched is lost.');
});

test('an agent switches domains, and back, only once it passes the machine’s name to confirm', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $key = mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]);

    $none = mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id]);
    expect($none['error'])->toBeTrue()
        ->and($none['text'])->toContain('Check with the person first, then call again with confirm set to the machine’s name exactly: “old-box”.');
    $wrong = mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'confirm' => 'new-box']);
    expect($wrong['error'])->toBeTrue()
        ->and($wrong['text'])->toContain('confirm doesn’t match')
        ->and(dokploySwitchJobsSent())->toBe([])
        ->and($import->fresh()->switch_state)->toBeNull()
        ->and(app(SwitchImportDomains::class)->inputSchema()['required'])->toBe(['import', 'confirm']);
    // Nor through the API's endpoint for it.
    $workspace->forceFill(['plan' => Plan::Pro, 'trial_ends_at' => null])->save();
    [, $api] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withHeader('Authorization', "Bearer {$api}")->postJson("/api/v1/imports/{$import->id}/switch")->assertUnprocessable()
        ->assertJsonPath('error.message', 'The moved apps’ domains go to ServerOS’s copies on old-box, and their databases take the writes from then on. Check with the person first, then call again with confirm set to the machine’s name exactly: “old-box”.');
    expect(dokploySwitchJobsSent())->toBe([]);

    expect(mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'confirm' => ' old-box '])['error'])->toBeFalse();
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    $sent = count(dokploySwitchJobsSent());

    // Switching back says what's lost, and waits for the name too.
    $back = mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'back' => true]);
    expect($back['error'])->toBeTrue()
        ->and($back['text'])->toContain('anything written to ServerOS’s databases on old-box while they were switched is lost')
        ->and(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and($import->fresh()->switch_state)->toBe('switched');
    expect(mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'back' => true, 'confirm' => 'old-box'])['error'])->toBeFalse()
        ->and($import->fresh()->switch_state)->toBe('reverting');
    dokploySwitchLooked($import);
    expect(collect(dokploySwitchJobsSent())->last()['command'])->toBe(DokploySwitch::revertCommand());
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
    dokploySwitchLooked($import);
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
    dokploySwitchLooked($import);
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
        // The switch back's fresh scan, and nothing from the old job.
        ->and(dokploySwitchJobsSent())->toBe([['type' => 'discover']])
        ->and(Activity::query()->where('action', 'import.switched')->exists())->toBeFalse();
})->with([
    'an adopt' => ['adopt', 'adopting'],
    'a switch' => ['service_exec', 'switching'],
]);

test('a switch back that doesn’t run leaves the domains switched', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $import->forceFill(['switch_state' => 'switched', 'switched_at' => now()])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'failed', [], ['sh: can’t remove the file']);
    expect($import->fresh()->switch_state)->toBe('switched')
        ->and($import->fresh()->switch_note)->toContain('can’t remove the file');

    // Nor when Traefik is gone before it's sent, and a fresh scan doesn't find it either.
    $machine->forceFill(['inventory' => ['services' => []]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    expect(DaemonJob::query()->findOrFail($import->fresh()->switch_job_id)->kind)->toBe('discover');
    dokploySwitchScanned($machine, $import->fresh()->switch_job_id, []);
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

test('switching waits for a data copy stopped in the panel until its time is up, as it may still run on the machine', function () {
    [$workspace, $machine, $import] = dokploySwitchImport();
    $copy = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:pg1', 'state' => 'running', 'command' => ['timeout_secs' => 3600, 'job' => ['type' => 'service_exec']]]);
    ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => 'postgres:db', 'service' => 'db', 'state' => ImportItem::DONE, 'data_state' => 'copying', 'data_job_id' => $copy->id]);

    // Stopped a moment ago: the copy says it failed, but its script goes on in Dokploy's container.
    $copy->forceFill(['state' => 'cancelled', 'finished_at' => now()])->save();
    ImportItem::query()->where('key', 'postgres:db')->update(['data_state' => 'failed']);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'A database’s data is still copying. Wait for it to finish, then switch.']);
    expect($import->fresh()->switch_state)->toBeNull();

    // Once its time is up, it has stopped itself.
    $this->travel(3600 + 61)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect($import->fresh()->switch_state)->toBe('preparing');
});

/**
 * A moved database of Dokploy's in the import's snapshot, in the shop's
 * project or one of its own ($project), and its item.
 *
 * @param  array<string, mixed>  $data  the item's data_state and data_at
 */
function dokploySwitchMovedDatabase(Import $import, string $kind, string $name, string $appName, array $data = [], ?string $project = null): ImportItem
{
    $snapshot = $import->fresh()->snapshot;
    $service = [...$snapshot['projects'][0]['environments'][0]['services'][0], 'kind' => $kind, 'id' => $name, 'name' => $name, 'appName' => $appName, 'env' => '', 'domains' => []];
    if ($project === null) {
        $snapshot['projects'][0]['environments'][0]['services'][] = $service;
    } else {
        $snapshot['projects'][] = ['id' => $project, 'name' => $project, 'env' => '', 'tags' => [], 'environments' => [['id' => "{$project}-env", 'name' => 'production', 'env' => '', 'services' => [$service]]]];
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    return ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => "{$kind}:{$name}", 'service' => $name, 'state' => ImportItem::DONE, ...$data]);
}

/** The admin app in a Dokploy project of its own, where it may use none of the shop's databases. */
function dokploySwitchAdminApart(Import $import): void
{
    $snapshot = $import->fresh()->snapshot;
    $services = $snapshot['projects'][0]['environments'][0]['services'];
    $snapshot['projects'][0]['environments'][0]['services'] = array_values(array_filter($services, fn (array $s) => $s['name'] !== 'admin'));
    $snapshot['projects'][] = ['id' => 'office', 'name' => 'Office', 'env' => '', 'tags' => [], 'environments' => [['id' => 'office-env', 'name' => 'production', 'env' => '', 'services' => array_values(array_filter($services, fn (array $s) => $s['name'] === 'admin'))]]];
    $import->forceFill(['snapshot' => $snapshot])->save();
}

test('nothing switches until each moved database in the apps’ project has its data copied in the last 30 minutes, and each app’s row says which', function (array $data, bool $switches) {
    [$workspace, , $import] = dokploySwitchImport();
    // The admin, behind basic auth, stays on Dokploy: in the shop's project, it would hold the shop back with it.
    dokploySwitchAdminApart($import);
    dokploySwitchMovedDatabase($import, 'postgres', 'shop-db', 'shop-db-6rlc1x', $data);
    // A cache starts empty: it never needs copying.
    dokploySwitchMovedDatabase($import, 'redis', 'shop-cache', 'shop-cache-2b2b2b');
    $url = $workspace->url()."/imports/{$import->id}";

    if ($switches) {
        $this->actingAs($workspace->owner)->post("{$url}/switch")->assertSessionHasNoErrors();
        expect($import->fresh()->switch_state)->toBe('preparing');

        return;
    }
    $why = 'Stays on Dokploy until the data of shop-db is copied again. Dokploy’s apps take writes until the switch, so a copy counts for 30 minutes.';
    $this->actingAs($workspace->owner)->get($url)->assertInertia(fn ($page) => $page
        // Both still count, so Switch domains is there to say what to copy.
        ->where('switchable', 2)
        ->where('routes.application:store', ['held' => $why, 'live' => false])
        ->where('routes.compose:edge', ['held' => $why, 'live' => false])
        ->where('routes.application:admin', ['held' => 'Stays on Dokploy when the domains switch: it has basic auth there.', 'live' => false]));
    $this->actingAs($workspace->owner)->post("{$url}/switch")
        ->assertSessionHasErrors(['import' => 'Copy the data of shop-db first, then switch. Dokploy’s apps take writes until the switch, so a copy counts for 30 minutes.']);
    expect($import->fresh()->switch_state)->toBeNull()
        ->and(dokploySwitchJobsSent())->toBe([]);
})->with([
    'never copied' => [[], false],
    'a copy that failed, which may have left it empty or partial' => [['data_state' => 'failed', 'data_at' => now()->subMinutes(5)], false],
    'not copied as apps served from it' => [['data_state' => 'skipped'], false],
    'copied 31 minutes ago' => [['data_state' => 'copied', 'data_at' => now()->subMinutes(31)], false],
    'copied 29 minutes ago' => [['data_state' => 'copied', 'data_at' => now()->subMinutes(29)], true],
]);

test('how recent a copy has to be is a setting', function () {
    [$workspace, , $import] = dokploySwitchImport();
    dokploySwitchAdminApart($import);
    config()->set('imports.dokploy.switch_copied_within', 90);
    dokploySwitchMovedDatabase($import, 'postgres', 'shop-db', 'shop-db-6rlc1x', ['data_state' => 'copied', 'data_at' => now()->subMinutes(80)]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect($import->fresh()->switch_state)->toBe('preparing');
});

test('an app waits for a database of another project its env names in Dokploy, and only that app', function () {
    [$workspace, , $import] = dokploySwitchImport();
    dokploySwitchMovedDatabase($import, 'mysql', 'shared-db', 'shared-db-9z9z9z', project: 'shared');
    dokploySwitchService($import, 'storefront', fn (array $s) => [...$s, 'env' => "DATABASE_URL=mysql://shop:secret@shared-db-9z9z9z:3306/shop\n"]);

    $plan = app(DokploySwitch::class)->plan($import->fresh(), $import->machine);
    expect(collect($plan['targets'])->pluck('item.service')->all())->toBe(['edge'])
        ->and($plan['copy'])->toBe(['shared-db'])
        ->and($plan['waiting'])->toBe(['application:store'])
        ->and($plan['held']['application:store'])->toStartWith('Stays on Dokploy until the data of shared-db is copied again.');
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'Copy the data of shared-db first, then switch. Dokploy’s apps take writes until the switch, so a copy counts for 30 minutes.']);
});

test('apps that may share a database with an app that stays on Dokploy stay there too, and all switch together once none has to stay', function () {
    [$workspace, , $import] = dokploySwitchImport();
    // The storefront and the admin, behind basic auth, on one Postgres in the shop's project, copied a moment ago.
    dokploySwitchMovedDatabase($import, 'postgres', 'shop-db', 'shop-db-6rlc1x', ['data_state' => 'copied', 'data_at' => now()->subMinutes(5)]);
    // A cache is never copied, so sharing one holds nothing back.
    dokploySwitchMovedDatabase($import, 'redis', 'shop-cache', 'shop-cache-2b2b2b');
    $why = 'Stays on Dokploy when the domains switch: admin stays there and may use shop-db too, so the two would write to different copies of it. They switch together or not at all.';

    $plan = app(DokploySwitch::class)->plan($import->fresh(), $import->machine);
    expect($plan['targets'])->toBe([])
        ->and($plan['held'])->toEqual(['application:store' => $why, 'compose:edge' => $why, 'application:admin' => 'Stays on Dokploy when the domains switch: it has basic auth there.']);
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")->assertInertia(fn ($page) => $page
        ->where('switchable', 0)
        ->where('routes.application:store', ['held' => $why, 'live' => false]));
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasErrors('import');
    expect(dokploySwitchJobsSent())->toBe([])->and($import->fresh()->switch_state)->toBeNull();

    // Without the basic auth, the three switch together.
    dokploySwitchService($import, 'admin', fn (array $s) => [...$s, 'security' => 0]);
    expect(collect(app(DokploySwitch::class)->plan($import->fresh(), $import->machine)['targets'])->pluck('item.service')->all())->toBe(['storefront', 'edge', 'admin']);

    // Unless what Traefik shows at the check holds one: then it holds the others, and nothing switches.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
    finishSwitchCheck($import, function (array $said) {
        $said['routers']['admin.example.com'][0]['middlewares'] = ['office-auth@file'];

        return $said;
    });
    expect($import->fresh())->switch_state->toBe('failed')->switch_note->toBe('Every app stays on Dokploy. Each one’s row says why.')
        ->and(ImportItem::query()->where('key', 'application:store')->value('route_note'))->toBe($why)
        ->and(ImportItem::query()->where('key', 'application:admin')->value('route_note'))->toBe('Stays on Dokploy when the domains switch: Traefik runs middlewares for admin.example.com (office-auth@file).')
        ->and(collect(dokploySwitchJobsSent())->pluck('env.MODE')->filter()->all())->toBe([]);
});

test('a copy that runs out of time while the apps join stops the switch at the check, before any route is written', function () {
    [$workspace, , $import] = dokploySwitchImport();
    // Only the storefront uses it: the edge could switch on its own.
    $db = dokploySwitchMovedDatabase($import, 'mysql', 'shared-db', 'shared-db-9z9z9z', ['data_state' => 'copied', 'data_at' => now()->subMinutes(29)], project: 'shared');
    dokploySwitchService($import, 'storefront', fn (array $s) => [...$s, 'env' => "DATABASE_URL=mysql://shop:secret@shared-db-9z9z9z:3306/shop\n"]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();

    $this->travel(2)->minutes();
    $import->machine->forceFill(['last_seen_at' => now()])->save();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['dry_run' => false]);
    finishSwitchCheck($import);

    expect($import->fresh())->switch_state->toBe('failed')
        ->switch_note->toBe('Copy the data of shared-db first, then switch. Dokploy’s apps take writes until the switch, so a copy counts for 30 minutes.')
        ->and(collect(dokploySwitchJobsSent())->where('type', 'service_exec')->pluck('env.MODE')->filter()->all())->toBe([])
        ->and($db->fresh()->data_state)->toBe('copied');
});

test('a database the apps whose domains are on ServerOS use counts as copied, as its copy takes the writes', function () {
    [$workspace, , $import] = dokploySwitchImport();
    dokploySwitchMovedDatabase($import, 'postgres', 'shop-db', 'shop-db-6rlc1x', ['data_state' => 'copied', 'data_at' => now()->subDay()]);
    // The storefront serves from ServerOS, so the shop's database there takes its writes, and the edge can join it.
    ImportItem::query()->where('service', 'storefront')->update(['routed' => true]);
    $import->forceFill(['switch_state' => 'failed', 'switched_at' => now()->subHour()])->save();
    expect(app(DokploySwitch::class)->plan($import->fresh(), $import->machine)['copy'])->toBe([]);

    // One no switched app uses waits for a copy, which needs the domains switched back first.
    dokploySwitchMovedDatabase($import, 'mysql', 'shared-db', 'shared-db-9z9z9z', ['data_state' => 'copied', 'data_at' => now()->subDay()], project: 'shared');
    dokploySwitchService($import, 'edge', fn (array $s) => [...$s, 'env' => "DB_HOST=shared-db-9z9z9z\n"]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'Copy the data of shared-db first. Some domains are on ServerOS now, so switch them back, copy the data, then switch again.']);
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

/** Changes a service in the import's snapshot, as Dokploy would have said it. */
function dokploySwitchService(Import $import, string $name, Closure $change): void
{
    $snapshot = $import->fresh()->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['name'] === $name) {
            $snapshot['projects'][0]['environments'][0]['services'][$i] = $change($service);
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();
}

/** A database of Dokploy's in the import's snapshot, called shop-db-6rlc1x on Dokploy's network. */
function dokploySwitchDatabase(Import $import): void
{
    $snapshot = $import->fresh()->snapshot;
    $services = $snapshot['projects'][0]['environments'][0]['services'];
    $snapshot['projects'][0]['environments'][0]['services'][] = [...$services[0], 'kind' => 'postgres', 'id' => 'db', 'name' => 'shop-db', 'appName' => 'shop-db-6rlc1x', 'domains' => []];
    $import->forceFill(['snapshot' => $snapshot])->save();
}

/** Changes a moved app's latest deploy. */
function dokploySwitchSpec(string $service, Closure $change): void
{
    $job = DaemonJob::query()->where('service', $service)->where('kind', 'deploy')->sole();
    $job->forceFill(['command' => ['job' => $change($job->command['job'])]])->save();
}

test('an app whose env still names one of Dokploy’s services stays on Dokploy, and its row says why', function (string $value, ?string $name) {
    [$workspace, , $import] = dokploySwitchImport();
    dokploySwitchDatabase($import);
    dokploySwitchSpec('storefront', fn (array $spec) => [...$spec, 'env' => ['PORT' => '3000', 'DATABASE_URL' => $value]]);

    $plan = app(DokploySwitch::class)->plan($import->fresh(), $import->machine);
    if ($name === null) {
        expect(collect($plan['targets'])->pluck('item.service')->all())->toBe(['storefront', 'edge']);

        return;
    }
    $why = "Stays on Dokploy when the domains switch: DATABASE_URL in its env names {$name}, which on Dokploy’s network leads to Dokploy’s own service.";
    expect(collect($plan['targets'])->pluck('item.service')->all())->toBe(['edge'])
        ->and($plan['held']['application:store'])->toBe($why);
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('switchable', 1)->where('routes.application:store', ['held' => $why, 'live' => false]));

    // Held before it joins Dokploy's network, so it never does.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect(collect(dokploySwitchJobsSent())->pluck('service')->all())->toBe(['edge']);
})->with([
    'Dokploy’s database, by its name' => ['postgres://shop:secret@shop-db-6rlc1x:5432/shop', 'shop-db-6rlc1x'],
    'its name on Dokploy’s network' => ['shop-db-6rlc1x.dokploy-network', 'shop-db-6rlc1x'],
    'in capitals' => ['SHOP-DB-6RLC1X:5432', 'shop-db-6rlc1x'],
    'Dokploy’s own database' => ['postgres://dokploy:secret@dokploy-postgres:5432/dokploy', 'dokploy-postgres'],
    'Dokploy’s own Redis' => ['redis://dokploy-redis:6379', 'dokploy-redis'],
    'a container of a Compose app of Dokploy’s' => ['http://shop-edge-1-web-1:80', 'shop-edge-1'],
    'the moved database, on the bridge' => ['postgres://shop:secret@172.17.0.1:5433/shop', null],
    'a domain with the name in it' => ['https://shop-db-6rlc1x.example.com', null],
    'a path with the name in it' => ['/srv/shop-db-6rlc1x/data', null],
    'a longer name' => ['shop-db-6rlc1x2:5432', null],
    'the name as a user' => ['postgres://shop-db-6rlc1x:secret@172.17.0.1:5433/shop', null],
]);

test('what an app’s env names is read from its latest deploy, not from what Dokploy had', function () {
    [, $machine, $import] = dokploySwitchImport();
    dokploySwitchDatabase($import);
    // Dokploy's settings named its database; the move pointed them at ServerOS's copy.
    dokploySwitchService($import, 'storefront', fn (array $s) => [...$s, 'env' => "DATABASE_URL=postgres://shop:secret@shop-db-6rlc1x:5432/shop\n"]);
    dokploySwitchSpec('storefront', fn (array $spec) => [...$spec, 'env' => ['DATABASE_URL' => 'postgres://shop:secret@172.17.0.1:5433/shop']]);
    expect(app(DokploySwitch::class)->plan($import->fresh(), $machine)['held'])->not->toHaveKey('application:store');

    // A deploy since, from the panel, named Dokploy's database again.
    $spec = DaemonJob::query()->where('service', 'storefront')->sole()->command['job'];
    $this->travel(1)->minutes();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $import->user_id, 'kind' => 'deploy', 'service' => 'storefront',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => [...$spec, 'env' => ['DATABASE_URL' => 'postgres://shop:secret@shop-db-6rlc1x:5432/shop']]]]);
    expect(app(DokploySwitch::class)->plan($import->fresh(), $machine)['held']['application:store'])
        ->toBe('Stays on Dokploy when the domains switch: DATABASE_URL in its env names shop-db-6rlc1x, which on Dokploy’s network leads to Dokploy’s own service.');
});

test('a Compose app stays on Dokploy when a service that joins Dokploy’s network names one of Dokploy’s services', function () {
    [, , $import] = dokploySwitchImport();
    // The cache doesn't join Dokploy's network: what it names doesn't matter there.
    $compose = "services:\n  web:\n    image: nginx\n    environment:\n      - APP_ENV=production\n  cache:\n    image: redis:7\n    environment:\n      UPSTREAM: dokploy-redis\n";
    dokploySwitchSpec('edge', fn (array $spec) => [...$spec, 'files' => ['compose.yaml' => $compose]]);
    expect(collect(app(DokploySwitch::class)->targets($import->fresh(), $import->machine))->pluck('item.service')->all())->toBe(['storefront', 'edge']);

    dokploySwitchSpec('edge', fn (array $spec) => [...$spec, 'files' => ['compose.yaml' => str_replace('APP_ENV=production', 'CACHE_URL=redis://dokploy-redis:6379', $compose)]]);
    expect(app(DokploySwitch::class)->plan($import->fresh(), $import->machine)['held']['compose:edge'])
        ->toBe('Stays on Dokploy when the domains switch: CACHE_URL in its env names dokploy-redis, which on Dokploy’s network leads to Dokploy’s own service.');
});

test('an app with a domain that isn’t a plain one stays on Dokploy with all its domains', function (string $host, string $path) {
    [, , $import] = dokploySwitchImport();
    dokploySwitchService($import, 'storefront', fn (array $s) => [...$s, 'domains' => [
        ['host' => 'Shop.Example.com', 'path' => '/', 'port' => 3000, 'https' => true, 'service' => null],
        ['host' => $host, 'path' => $path, 'port' => 3000, 'https' => true, 'service' => null],
    ]]);

    $plan = app(DokploySwitch::class)->plan($import->fresh(), $import->machine);
    expect(collect($plan['targets'])->pluck('item.service')->all())->toBe(['edge'])
        ->and($plan['held']['application:store'])->toStartWith('Stays on Dokploy when the domains switch: ')->toContain('isn’t a plain domain ServerOS can route');
})->with([
    'a wildcard' => ['*.example.com', '/'],
    'a rule of its own' => ['x.example.com`) || Host(`evil.test', '/'],
    'a path with a space' => ['api.example.com', '/v1 x'],
    'a path with a line break' => ['health.example.com', "/health\n"],
    'a host with a line break' => ["docs.example.com\n", '/'],
]);

test('a plain domain is switched as Dokploy routes it, in lower case', function () {
    [, , $import] = dokploySwitchImport();
    dokploySwitchService($import, 'storefront', fn (array $s) => [...$s, 'domains' => [['host' => 'Shop.Example.com', 'path' => '/', 'port' => 3000, 'https' => true, 'service' => null]]]);

    $storefront = collect(app(DokploySwitch::class)->targets($import->fresh(), $import->machine))->firstWhere('item.service', 'storefront');
    expect($storefront['domains'])->toBe([['host' => 'shop.example.com', 'path' => '/', 'port' => 3000, 'https' => true, 'alias' => 'storefront', 'tls' => ['certResolver' => 'letsencrypt']]]);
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

    dokploySwitchLooked($import);
    expect($import->fresh()->switched_at)->not->toBeNull();

    // The switch back doesn't run: the routes may still be there, so it stays switched.
    finishSwitchJob($import->fresh()->switch_job_id, 'failed', [], ['sh: can’t remove the file']);
    expect($import->fresh()->switch_state)->toBe('switched');
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'The domains are on ServerOS now, so its databases take the writes. Switch the domains back before copying again.']);

    // Once one does, it's clear.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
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

test('a Compose app switches each of its services with a domain, each under the import’s own name for it', function () {
    [, , $import] = dokploySwitchImport();
    dokploySwitchService($import, 'edge', fn (array $s) => [...$s, 'domains' => [
        ['host' => 'cache.example.com', 'path' => '/', 'port' => 6379, 'https' => false, 'service' => 'cache'],
        ['host' => 'edge.example.com', 'path' => '/', 'port' => 80, 'https' => false, 'service' => 'web'],
    ]]);

    $edge = collect(app(DokploySwitch::class)->targets($import->fresh(), $import->machine))->firstWhere('item.service', 'edge');
    expect(collect($edge['domains'])->map(fn (array $d) => [$d['host'], $d['alias'], $d['port']])->all())->toBe([
        ['cache.example.com', DokploySwitch::composeAlias($import->id, 'edge', 'cache'), 6379],
        ['edge.example.com', DokploySwitch::composeAlias($import->id, 'edge', 'web'), 80],
    ]);
    $compose = Yaml::parse($edge['rejoin']['files']['compose.yaml']);
    expect($compose['services']['cache']['networks']['dokploy-network']['aliases'])->toBe([DokploySwitch::composeAlias($import->id, 'edge', 'cache')])
        ->and($compose['services']['web']['networks']['dokploy-network']['aliases'])->toBe([DokploySwitch::composeAlias($import->id, 'edge', 'web')]);

    // A domain on a service the file doesn't have keeps the whole app on Dokploy.
    dokploySwitchService($import, 'edge', fn (array $s) => [...$s, 'domains' => [...$s['domains'], ['host' => 'api.example.com', 'path' => '/', 'port' => 80, 'https' => false, 'service' => 'api']]]);
    expect(app(DokploySwitch::class)->plan($import->fresh(), $import->machine)['held']['compose:edge'])
        ->toBe('Stays on Dokploy when the domains switch: ServerOS can’t find the service api in its Compose file.');
});

test('a switch stopped in the panel may still have switched: Traefik is asked what it has, and nothing is copied over or discarded meanwhile', function (string $said, string $state, array $routed) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import);
    $switch = collect(dokploySwitchJobsSent())->last();

    // Stopped in the panel (or timed out, or the daemon restarted): the script may still run in Traefik's container.
    finishSwitchJob($import->fresh()->switch_job_id, 'cancelled', [], ['shop.example.com/ answers from ServerOS (200).']);
    $settle = collect(dokploySwitchJobsSent())->last();
    expect($import->fresh()->switch_state)->toBe('settling')
        ->and(DokploySwitch::live($import->fresh()))->toBeTrue()
        // The same routes and checks, to finish what the switch started once it has ended.
        ->and($settle)->toMatchArray(['type' => 'service_exec', 'command' => DokploySwitch::switchCommand(), 'timeout_secs' => 2 * 160 + 60])
        ->and($settle['env'])->toMatchArray(['MODE' => 'settle', 'ROUTES' => $switch['env']['ROUTES'], 'PROBES' => $switch['env']['PROBES'], 'FILE' => $switch['env']['FILE']]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'The domains are switching. Wait for it to finish, then copy.']);
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")
        ->assertSessionHasErrors(['import' => 'Its domains are switched to ServerOS. Switch them back before discarding it.']);

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ["@live {$said}", 'Checked what’s in Traefik.']);
    expect($import->fresh()->switch_state)->toBe($state)
        ->and(ImportItem::query()->where('routed', true)->pluck('service')->sort()->values()->all())->toBe($routed)
        ->and(DokploySwitch::live($import->fresh()))->toBe($said === 'new');
})->with([
    'its routes went in' => ['new', 'switched', ['edge', 'storefront']],
    'they didn’t' => ['none', 'failed', []],
]);

test('a stopped switch whose machine can’t be asked counts as switched until it’s switched back', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import);

    // Traefik went away as the switch stopped, so nothing can ask it what it has.
    $machine->forceFill(['inventory' => ['services' => []]])->save();
    finishSwitchJob($import->fresh()->switch_job_id, 'failed', [], []);
    expect($import->fresh())->switch_state->toBe('switched')->switched_at->not->toBeNull()
        ->and($import->fresh()->switch_note)->toStartWith('It stopped partway, so ServerOS’s routes may still be in Traefik. Switch back, or switch the domains again.')
        ->and(ImportItem::query()->where('routed', true)->count())->toBe(2);

    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true']]]]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    expect($import->fresh()->switch_state)->toBe('reverting');
});

test('routes for a longer path on a host come before shorter ones, and all of them before Dokploy’s', function () {
    [, , $import] = dokploySwitchImport();
    dokploySwitchService($import, 'edge', fn (array $s) => [...$s, 'domains' => [['host' => 'shop.example.com', 'path' => '/api', 'port' => 80, 'https' => true, 'service' => 'web']]]);

    $routers = Yaml::parse(DokploySwitch::routes($import, app(DokploySwitch::class)->targets($import->fresh(), $import->machine), 'abc123'))['http']['routers'];
    $root = $routers["serveros-import-{$import->id}-abc123-1-websecure"];
    $api = $routers["serveros-import-{$import->id}-abc123-2-websecure"];
    // Dokploy's priority is its rule's length.
    expect($root['rule'])->toBe('Host(`shop.example.com`)')
        ->and($api['rule'])->toBe('Host(`shop.example.com`) && PathPrefix(`/api`)')
        ->and($api['priority'])->toBeGreaterThan($root['priority'])
        ->and($root['priority'])->toBeGreaterThan(strlen('Host(`shop.example.com`) && PathPrefix(`/api`)') * 1000);
});

test('a host that also serves a path from something staying on Dokploy stays there whole', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    // The app behind basic auth stays on Dokploy, at a path of the storefront's host.
    dokploySwitchService($import, 'admin', fn (array $s) => [...$s, 'domains' => [['host' => 'shop.example.com', 'path' => '/admin', 'port' => 80, 'https' => true, 'service' => null]]]);

    $plan = app(DokploySwitch::class)->plan($import->fresh(), $import->machine);
    expect(collect($plan['targets'])->pluck('item.service')->all())->toBe(['edge'])
        ->and($plan['held']['application:store'])->toBe('Stays on Dokploy when the domains switch: shop.example.com also serves /admin from a service that stays there.');

    // So is one with a route in Traefik that Dokploy's snapshot doesn't have.
    dokploySwitchService($import, 'admin', fn (array $s) => [...$s, 'domains' => [['host' => 'admin.example.com', 'path' => '/', 'port' => 80, 'https' => false, 'service' => null]]]);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import, function (array $said) {
        $said['routers']['edge.example.com'][] = ['name' => 'legacy@file', 'provider' => 'file', 'rule' => 'Host(`edge.example.com`) && PathPrefix(`/legacy`)', 'priority' => 46, 'entryPoints' => ['web'], 'status' => 'enabled'];

        return $said;
    });
    $routes = collect(dokploySwitchJobsSent())->last()['env']['ROUTES'];
    expect($routes)->toContain('shop.example.com')->not->toContain('edge.example.com')
        ->and(ImportItem::query()->where('key', 'compose:edge')->sole())
        ->route_state->toBe('held')
        ->route_note->toBe('Stays on Dokploy when the domains switch: Traefik has another route for edge.example.com (legacy@file).');
});

test('an app Traefik does more for than send it requests stays on Dokploy, and its row says why', function (array $change, string $why) {
    [$workspace, , $import] = dokploySwitchImport();
    dokploySwitchService($import, 'storefront', fn (array $s) => array_replace_recursive($s, $change));

    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('switchable', 1)
            ->where('routes.application:store', ['held' => $why, 'live' => false])
            ->where('routes.application:admin', ['held' => 'Stays on Dokploy when the domains switch: it has basic auth there.', 'live' => false]));
})->with([
    'redirects' => [['redirects' => 1], 'Stays on Dokploy when the domains switch: it has redirects there.'],
    'a path it strips' => [['domains' => [['path' => '/shop', 'stripPath' => true]]], 'Stays on Dokploy when the domains switch: shop.example.com strips or adds to the path there.'],
    'a path it adds' => [['domains' => [['internalPath' => '/app']]], 'Stays on Dokploy when the domains switch: shop.example.com strips or adds to the path there.'],
    'sign-in first' => [['domains' => [['forwardAuth' => true]]], 'Stays on Dokploy when the domains switch: shop.example.com signs people in first there.'],
    'middlewares' => [['domains' => [['middlewares' => ['ratelimit@file', 'ipallow@file']]]], 'Stays on Dokploy when the domains switch: Traefik runs middlewares for shop.example.com (ratelimit@file, ipallow@file).'],
    'an entry point of its own' => [['domains' => [['entrypoint' => 'web-alt']]], 'Stays on Dokploy when the domains switch: shop.example.com comes in on its own entry point (web-alt).'],
]);

test('each domain keeps the certificate Dokploy gives it', function (?string $type, ?string $resolver, ?array $tls) {
    [, , $import] = dokploySwitchImport();
    dokploySwitchService($import, 'storefront', fn (array $s) => array_replace_recursive($s, ['domains' => [['certificate' => $type, 'certResolver' => $resolver]]]));

    $routers = Yaml::parse(DokploySwitch::routes($import, app(DokploySwitch::class)->targets($import->fresh(), $import->machine), 'abc123'))['http']['routers'];
    expect($routers["serveros-import-{$import->id}-abc123-1-websecure"]['tls'] ?? null)->toBe($tls);
})->with([
    'Let’s Encrypt' => ['letsencrypt', null, ['certResolver' => 'letsencrypt']],
    'a resolver of its own' => ['custom', 'myresolver', ['certResolver' => 'myresolver']],
    'one uploaded to Traefik' => ['custom', null, null],
    // As Dokploy's route: none set, so Traefik's entry point decides.
    'none' => ['none', null, null],
]);

test('Traefik’s own routes for an app can keep it on Dokploy, and the rest switch', function (Closure $edit, string $why) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import, $edit);

    $switch = collect(dokploySwitchJobsSent())->last();
    expect($import->fresh()->switch_state)->toBe('switching')
        ->and($switch['env']['ROUTES'])->toContain('edge.example.com')->not->toContain('shop.example.com')
        ->and(ImportItem::query()->where('key', 'application:store')->sole())->route_state->toBe('held')->route_note->toBe($why);
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('routes.application:store', ['held' => $why, 'live' => false]));
})->with([
    'a middleware added by hand' => [function (array $said) {
        $said['routers']['shop.example.com'][1]['middlewares'] = ['ipallow@file'];

        return $said;
    }, 'Stays on Dokploy when the domains switch: Traefik runs middlewares for shop.example.com (ipallow@file).'],
    'another certificate resolver' => [function (array $said) {
        $said['routers']['shop.example.com'][1]['tls'] = ['certResolver' => 'other'];

        return $said;
    }, 'Stays on Dokploy when the domains switch: Traefik’s certificate settings for shop.example.com aren’t the ones Dokploy keeps.'],
    'a route that outranks ServerOS’s' => [function (array $said) {
        $said['routers']['shop.example.com'][] = ['name' => 'pinned@file', 'provider' => 'file', 'rule' => 'Host(`shop.example.com`)', 'priority' => 2000000, 'entryPoints' => ['websecure'], 'status' => 'enabled'];

        return $said;
    }, 'Stays on Dokploy when the domains switch: Traefik has another route for shop.example.com (pinned@file).'],
    'a rule of its own' => [function (array $said) {
        $said['routers']['shop.example.com'][] = ['name' => 'beta@docker', 'provider' => 'docker', 'rule' => 'Host(`shop.example.com`) && Header(`X-Beta`, `1`)', 'priority' => 50, 'entryPoints' => ['websecure'], 'status' => 'enabled'];

        return $said;
    }, 'Stays on Dokploy when the domains switch: Traefik has another route for shop.example.com (beta@docker).'],
    'a protected path whose route has a warning, which still serves' => [function (array $said) {
        $said['routers']['shop.example.com'][] = ['name' => 'admin@file', 'provider' => 'file', 'rule' => 'Host(`shop.example.com`) && PathPrefix(`/admin`)', 'priority' => 46, 'entryPoints' => ['websecure'], 'middlewares' => ['auth@file'], 'status' => 'warning'];

        return $said;
    }, 'Stays on Dokploy when the domains switch: Traefik has another route for shop.example.com (admin@file).'],
    'a TCP route for its name' => [function (array $said) {
        $said['tcp'][] = ['name' => 'passthrough@file', 'provider' => 'file', 'rule' => 'HostSNI(`shop.example.com`)', 'entryPoints' => ['websecure'], 'status' => 'enabled', 'tls' => ['passthrough' => true]];

        return $said;
    }, 'Stays on Dokploy when the domains switch: Traefik has another route for shop.example.com (passthrough@file).'],
    'another service with its name on Dokploy’s network' => [function (array $said) {
        $said['dns']['storefront'][] = '10.0.1.19 storefront.1.x8k2.dokploy-network';

        return $said;
    }, 'Stays on Dokploy when the domains switch: another service on Dokploy’s network answers to storefront too.'],
]);

test('a route Traefik has that isn’t held to hosts keeps every domain on Dokploy, as it could protect a path of any of them', function (string $kind, array $router) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    $sent = count(dokploySwitchJobsSent());
    finishSwitchCheck($import, function (array $said) use ($kind, $router) {
        if ($kind === 'tcp') {
            $said['tcp'][] = $router;
        } else {
            $said['routers']['other'][] = $router;
        }

        return $said;
    });

    $why = fn (string $host) => "Stays on Dokploy when the domains switch: Traefik’s route {$router['name']} isn’t tied to a host, so it could take requests for {$host}.";
    expect(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and($import->fresh())->switch_state->toBe('failed')->switch_note->toBe('Every app stays on Dokploy. Each one’s row says why.')
        ->and(ImportItem::query()->where('key', 'application:store')->sole())->route_state->toBe('held')->route_note->toBe($why('shop.example.com'))
        ->and(ImportItem::query()->where('key', 'compose:edge')->sole())->route_state->toBe('held')->route_note->toBe($why('edge.example.com'));
})->with([
    'a pattern guarding a path with basic auth' => ['http', ['name' => 'admin-wild@file', 'provider' => 'file', 'rule' => 'HostRegexp(`^.+\.example\.com$`) && PathPrefix(`/admin`)', 'priority' => 60, 'entryPoints' => ['web', 'websecure'], 'middlewares' => ['admin-auth@file'], 'status' => 'enabled']],
    'a path alone behind forward auth' => ['http', ['name' => 'admin@docker', 'provider' => 'docker', 'rule' => 'PathPrefix(`/admin`)', 'priority' => 20, 'entryPoints' => ['websecure'], 'middlewares' => ['sso@docker'], 'status' => 'enabled']],
    'a path on every entry point' => ['http', ['name' => 'hooks@file', 'provider' => 'file', 'rule' => 'PathPrefix(`/hooks`)', 'priority' => 20, 'status' => 'enabled']],
    'a host or a path' => ['http', ['name' => 'either@file', 'provider' => 'file', 'rule' => 'Host(`blog.example.com`) || PathPrefix(`/admin`)', 'priority' => 50, 'entryPoints' => ['web'], 'status' => 'enabled']],
    'any host but one' => ['http', ['name' => 'not@file', 'provider' => 'file', 'rule' => '!Host(`blog.example.com`) && PathPrefix(`/admin`)', 'priority' => 50, 'entryPoints' => ['web'], 'status' => 'enabled']],
    'a rule this can’t read' => ['http', ['name' => 'odd@file', 'provider' => 'file', 'rule' => 'Host(`blog.example.com`) && (PathPrefix(`/a`)', 'priority' => 50, 'entryPoints' => ['web'], 'status' => 'enabled']],
    'a TCP route for any name on the HTTPS entry point' => ['tcp', ['name' => 'all-tls@file', 'provider' => 'file', 'rule' => 'HostSNI(`*`)', 'entryPoints' => ['websecure'], 'status' => 'enabled']],
]);

/**
 * The routers Traefik shows for the routes a switch wrote, by host, as its
 * API lists a file's routes.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function dokploySwitchOwnRouters(string $routes): array
{
    $routers = [];
    foreach (Yaml::parse($routes)['http']['routers'] as $name => $router) {
        preg_match('/Host\(`([^`]+)`\)/', $router['rule'], $m);
        $routers[$m[1]][] = [...$router, 'name' => "{$name}@file", 'provider' => 'file', 'status' => 'enabled'];
    }

    return $routers;
}

test('a second switch looks past the routes this import’s file has in Traefik, and switches again', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);
    $own = dokploySwitchOwnRouters(collect(dokploySwitchJobsSent())->last()['env']['ROUTES']);
    expect($own)->toHaveKeys(['shop.example.com', 'edge.example.com']);

    $this->travel(1)->minutes();
    Machine::query()->whereKey($import->machine_id)->update(['last_seen_at' => now()]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import, fn (array $said) => array_merge_recursive($said, ['routers' => $own]));

    expect($import->fresh()->switch_state)->toBe('switching')
        ->and(collect(dokploySwitchJobsSent())->last()['env']['ROUTES'])->toContain('shop.example.com')->toContain('edge.example.com')
        ->and(ImportItem::query()->where('route_state', 'held')->count())->toBe(0);
});

test('a route named like ServerOS’s that isn’t in this import’s file is weighed like any other', function (array $router) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    // {id} is this import's id, {other} another import's.
    $router = json_decode(strtr(json_encode($router), ['{id}' => (string) $import->id, '{other}' => (string) ($import->id + 1)]), true);
    finishSwitchCheck($import, function (array $said) use ($router) {
        $said['routers']['shop.example.com'][] = $router;

        return $said;
    });

    expect(collect(dokploySwitchJobsSent())->last()['env']['ROUTES'])->toContain('edge.example.com')->not->toContain('shop.example.com')
        ->and(ImportItem::query()->where('key', 'application:store')->sole())->route_state->toBe('held')
        ->route_note->toBe("Stays on Dokploy when the domains switch: Traefik has another route for shop.example.com ({$router['name']}).");
})->with([
    'a container’s route with a login on /admin' => [['name' => 'serveros-import-1-x@docker', 'provider' => 'docker', 'rule' => 'Host(`shop.example.com`) && PathPrefix(`/admin`)', 'priority' => 46, 'entryPoints' => ['websecure'], 'middlewares' => ['admin-auth@docker'], 'status' => 'enabled']],
    'a container’s route with this import’s own name and a login on /admin' => [['name' => 'serveros-import-{id}-abc123-1-websecure@docker', 'provider' => 'docker', 'rule' => 'Host(`shop.example.com`) && PathPrefix(`/admin`)', 'priority' => 46, 'entryPoints' => ['websecure'], 'service' => 'serveros-import-{id}-abc123-1', 'middlewares' => ['admin-auth@docker'], 'status' => 'enabled']],
    'another import’s route in its own file' => [['name' => 'serveros-import-{other}-abc123-1-websecure@file', 'provider' => 'file', 'rule' => 'Host(`shop.example.com`)', 'priority' => 1000001, 'entryPoints' => ['websecure'], 'service' => 'serveros-import-{other}-abc123-1', 'tls' => ['certResolver' => 'letsencrypt'], 'status' => 'enabled']],
]);

test('Dokploy’s usual routes for its own page and other domains, and routes held to other hosts or ports, let the domains switch', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import, function (array $said) {
        $said['routers']['other'] = [
            // Traefik's own: its API and dashboard (api.insecure), and certificate challenges.
            ['name' => 'api@internal', 'provider' => 'internal', 'rule' => 'PathPrefix(`/api`)', 'priority' => 9223372036854775806, 'entryPoints' => ['traefik'], 'status' => 'enabled'],
            ['name' => 'dashboard@internal', 'provider' => 'internal', 'rule' => 'PathPrefix(`/`)', 'priority' => 9223372036854775805, 'entryPoints' => ['traefik'], 'middlewares' => ['dashboard_redirect@internal', 'dashboard_stripprefix@internal'], 'status' => 'enabled'],
            ['name' => 'acme-http@internal', 'provider' => 'internal', 'rule' => 'PathPrefix(`/.well-known/acme-challenge/`)', 'priority' => 9223372036854775807, 'entryPoints' => ['web'], 'status' => 'enabled'],
            // Dokploy's own page, with a domain.
            ['name' => 'dokploy-router-app@file', 'provider' => 'file', 'rule' => 'Host(`dokploy.example.com`)', 'priority' => 28, 'entryPoints' => ['web'], 'middlewares' => ['redirect-to-https@file'], 'status' => 'enabled'],
            ['name' => 'dokploy-router-app-secure@file', 'provider' => 'file', 'rule' => 'Host(`dokploy.example.com`)', 'priority' => 28, 'entryPoints' => ['websecure'], 'tls' => ['certResolver' => 'letsencrypt'], 'status' => 'enabled'],
            // Other apps' domains, with their paths and middlewares, from files and from Compose labels.
            ['name' => 'blog-web-x1y2z3-router-5@file', 'provider' => 'file', 'rule' => 'Host(`blog.example.com`) && PathPrefix(`/docs`)', 'priority' => 46, 'entryPoints' => ['web'], 'middlewares' => ['auth-blog-web-x1y2z3@file'], 'status' => 'enabled'],
            ['name' => 'shop-other-1-web-router@docker', 'provider' => 'docker', 'rule' => 'Host(`other.example.com`)', 'priority' => 25, 'entryPoints' => ['web'], 'status' => 'enabled'],
            // Held to another host however it's written.
            ['name' => 'dash@file', 'provider' => 'file', 'rule' => 'Host(`traefik.example.com`) && (PathPrefix(`/api`) || PathPrefix(`/dashboard`))', 'priority' => 80, 'entryPoints' => ['websecure'], 'middlewares' => ['auth@file'], 'status' => 'enabled'],
            ['name' => 'pair@file', 'provider' => 'file', 'rule' => '(Host(`a.example.com`) || Host("b.example.com")) && !PathPrefix(`/x`)', 'priority' => 70, 'entryPoints' => ['web'], 'status' => 'enabled'],
            ['name' => 'narrowed@file', 'provider' => 'file', 'rule' => 'HostRegexp(`^.+$`) && Host(`c.example.com`)', 'priority' => 50, 'entryPoints' => ['web'], 'status' => 'enabled'],
            // On another port, and off.
            ['name' => 'metrics@file', 'provider' => 'file', 'rule' => 'PathPrefix(`/metrics`)', 'priority' => 20, 'entryPoints' => ['metrics'], 'status' => 'enabled'],
            ['name' => 'old@file', 'provider' => 'file', 'rule' => 'PathPrefix(`/admin`)', 'priority' => 20, 'entryPoints' => ['websecure'], 'status' => 'disabled'],
        ];
        $said['tcp'] = [['name' => 'postgres@file', 'provider' => 'file', 'rule' => 'HostSNI(`*`)', 'entryPoints' => ['postgres'], 'status' => 'enabled']];

        return $said;
    });

    $switch = collect(dokploySwitchJobsSent())->last();
    expect($import->fresh()->switch_state)->toBe('switching')
        ->and($switch['env']['ROUTES'])->toContain('shop.example.com')->toContain('edge.example.com')
        ->and(ImportItem::query()->where('route_state', 'held')->count())->toBe(0);
});

test('an https domain whose route in Traefik serves a certificate Traefik keeps stays on Dokploy', function (?array $tls, ?string $why) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    // An uploaded certificate: no resolver, so ServerOS's route would have no TLS of its own.
    dokploySwitchService($import, 'storefront', fn (array $s) => array_replace_recursive($s, ['domains' => [['certificate' => 'custom', 'certResolver' => null]]]));
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import, function (array $said) use ($tls) {
        if ($tls === null) {
            unset($said['routers']['shop.example.com'][1]['tls']);
        } else {
            $said['routers']['shop.example.com'][1]['tls'] = $tls;
        }

        return $said;
    });

    $routes = collect(dokploySwitchJobsSent())->last()['env']['ROUTES'];
    if ($why === null) {
        expect($routes)->toContain('shop.example.com');
    } else {
        expect($routes)->not->toContain('shop.example.com')
            ->and(ImportItem::query()->where('key', 'application:store')->sole())->route_state->toBe('held')->route_note->toBe($why);
    }
})->with([
    'tls: {}, as Traefik shows it' => [[], 'Stays on Dokploy when the domains switch: Traefik serves shop.example.com with a certificate it keeps, which ServerOS’s route wouldn’t.'],
    'tls with its default options' => [['options' => 'default'], 'Stays on Dokploy when the domains switch: Traefik serves shop.example.com with a certificate it keeps, which ServerOS’s route wouldn’t.'],
    // As ServerOS's: the entry point decides for both.
    'no tls on the route' => [null, null],
]);

test('a copy that doesn’t answer straight from Traefik fails the switch before any route is written', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import, function (array $said) use ($import) {
        $said['direct'][DokploySwitch::composeAlias($import->id, 'edge', 'web').' 80 edge.example.com /'] = 'none';
        // Any answer no worse than the domain's now counts: a 401 where it answers 401 through Traefik too.
        $said['direct']['storefront 3000 shop.example.com /'] = '401';
        $said['before']['shop.example.com /'] = '401';

        return $said;
    });

    expect($import->fresh())->switch_state->toBe('failed')
        ->switch_note->toBe('edge.example.com didn’t answer from ServerOS’s copy, so nothing switched.')
        ->and(collect(dokploySwitchJobsSent())->pluck('type')->all())->toBe(['service_exec']);
});

/** Starts a switch whose apps join Dokploy's network, and finishes their deploys and Traefik's adopt, up to the check. */
function dokploySwitchJoinedForCheck(Workspace $workspace, Import $import): void
{
    test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
}

test('a switch that fails takes the apps it joined off Dokploy’s network again, so Dokploy’s services can’t reach ServerOS’s copies by their short names', function () {
    [$workspace, , $import] = dokploySwitchImport();
    dokploySwitchJoinedForCheck($workspace, $import);
    $sent = count(dokploySwitchJobsSent());
    finishSwitchCheck($import, function (array $said) use ($import) {
        $said['direct'][DokploySwitch::composeAlias($import->id, 'edge', 'web').' 80 edge.example.com /'] = 'none';

        return $said;
    });

    expect($import->fresh()->switch_state)->toBe('failed');
    // Each goes back to the network it had, from the deploy that joined it.
    $leaving = collect(array_slice(dokploySwitchJobsSent(), $sent))->keyBy('service');
    expect($leaving->keys()->all())->toBe(['storefront', 'edge'])
        ->and($leaving['storefront'])->toMatchArray(['type' => 'deploy', 'network' => 'serveros', 'image' => 'nginx', 'port' => 3000])
        ->and(Yaml::parse($leaving['edge']['files']['compose.yaml']))->not->toHaveKey('networks')
        ->and(ImportItem::query()->whereNotNull('route_state')->pluck('route_state', 'service')->all())->toBe(['storefront' => 'leaving', 'edge' => 'leaving'])
        ->and(Imports::present($import->fresh())['switch']['leaving'])->toBeTrue();
    // A switch waits for them.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'Apps are still leaving Dokploy’s network. Wait for them, then switch.']);

    foreach (ImportItem::query()->where('route_state', 'leaving')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    expect(ImportItem::query()->whereNotNull('route_from')->exists())->toBeFalse()
        ->and($import->fresh()->switch_state)->toBe('failed')
        ->and(DokploySwitch::unfinished($import->fresh()))->toBeNull();
});

test('apps held at the check leave Dokploy’s network once the rest have switched, and their rows still say why', function () {
    [$workspace, , $import] = dokploySwitchImport();
    dokploySwitchJoinedForCheck($workspace, $import);
    $why = 'Stays on Dokploy when the domains switch: Traefik runs middlewares for edge.example.com (ipallow@file).';
    finishSwitchCheck($import, function (array $said) {
        $said['routers']['edge.example.com'][0]['middlewares'] = ['ipallow@file'];

        return $said;
    });
    $sent = count(dokploySwitchJobsSent());
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 1 domain to ServerOS.']);

    expect($import->fresh()->switch_state)->toBe('switched')
        ->and(collect(array_slice(dokploySwitchJobsSent(), $sent))->pluck('service')->all())->toBe(['edge'])
        ->and(ImportItem::query()->where('service', 'storefront')->sole())->routed->toBeTrue()->route_from->not->toBeNull();
    finishSwitchJob(ImportItem::query()->where('service', 'edge')->value('route_job_id'), 'succeeded');
    expect(ImportItem::query()->where('service', 'edge')->sole())->route_from->toBeNull()->route_state->toBe('held')->route_note->toBe($why);
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('routes.compose:edge', ['held' => $why, 'live' => false]));
});

test('an app still joining when its switch ends leaves Dokploy’s network once it has joined', function () {
    $commands = 0;
    // The storefront's deploy goes out; the edge's can't be sent, which ends the switch.
    [$workspace, , $import] = dokploySwitchImport(gateway: function (GatewayRequest $request) use (&$commands) {
        if (str_ends_with($request->url(), '/commands') && ++$commands === 2) {
            return Http::response([], 500);
        }

        return Http::response(['queued' => true], 202);
    });
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasErrors('import');
    expect($import->fresh()->switch_state)->toBe('failed')
        ->and(ImportItem::query()->where('service', 'storefront')->value('route_state'))->toBe('joining');

    finishSwitchJob(ImportItem::query()->where('service', 'storefront')->value('route_job_id'), 'succeeded');
    $leave = collect(dokploySwitchJobsSent())->last();
    expect($leave)->toMatchArray(['type' => 'deploy', 'service' => 'storefront', 'network' => 'serveros'])
        ->and(ImportItem::query()->where('service', 'storefront')->value('route_state'))->toBe('leaving');
});

test('a copy answering a server error, or an error where the domain answers without one now, fails the switch before any route is written', function (string $before, string $direct, ?string $why) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import, function (array $said) use ($before, $direct) {
        $said['before']['shop.example.com /'] = $before;
        $said['direct']['storefront 3000 shop.example.com /'] = $direct;

        return $said;
    });

    if ($why === null) {
        expect($import->fresh()->switch_state)->toBe('switching')
            ->and(explode(' ', explode("\n", collect(dokploySwitchJobsSent())->last()['env']['PROBES'])[0])[6])->toBe($before);
    } else {
        expect($import->fresh())->switch_state->toBe('failed')->switch_note->toBe($why)
            ->and(collect(dokploySwitchJobsSent())->pluck('type')->all())->toBe(['service_exec']);
    }
})->with([
    'a 500' => ['200', '500', 'shop.example.com answers 200 now, and answered 500 from ServerOS’s copy, so nothing switched.'],
    'a 500 where Dokploy’s didn’t answer' => ['none', '500', 'shop.example.com answered 500 from ServerOS’s copy, so nothing switched.'],
    'a 503 where Dokploy’s answers 502 too' => ['502', '503', 'shop.example.com answered 503 from ServerOS’s copy, so nothing switched.'],
    'a 404 where Dokploy’s answers 200' => ['200', '404', 'shop.example.com answers 200 now, and answered 404 from ServerOS’s copy, so nothing switched.'],
    'a 404 where Dokploy’s answers 404 too' => ['404', '404', null],
    'a redirect where Dokploy’s answers 200' => ['200', '302', null],
    'a 200 where Dokploy’s answers 500' => ['500', '200', null],
]);

test('a copy not on Dokploy’s network fails the switch, and so does Traefik’s API being off', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import, function (array $said) {
        $said['dns']['storefront'] = ['none'];

        return $said;
    });
    expect($import->fresh())->switch_state->toBe('failed')->switch_note->toBe('storefront isn’t on Dokploy’s network, so Traefik can’t reach it. Nothing switched.');

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@api none']);
    expect($import->fresh())->switch_state->toBe('failed')
        ->switch_note->toBe('Traefik’s API didn’t answer, so ServerOS can’t see the routes it would go ahead of. Turn its API on (api.insecure in Traefik’s settings), or leave the domains on Dokploy.')
        ->and(collect(dokploySwitchJobsSent())->pluck('command')->unique()->values()->all())->toBe([DokploySwitch::checkCommand()]);
});

test('a switch that fails again keeps the domains switched before', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);
    $at = $import->fresh()->switched_at;

    // Switched again, say through an agent: the new routes don't answer, so the ones before go back.
    $this->travel(1)->minutes();
    Machine::query()->whereKey($import->machine_id)->update(['last_seen_at' => now()]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 4], ['edge.example.com/ answered 502 through Traefik, and 200 from ServerOS’s copy.', '@live prev', 'Kept the switch from before: its domains stay on ServerOS, the rest on Dokploy.']);

    expect($import->fresh())->switch_state->toBe('switched')
        ->and($import->fresh()->switched_at->toIso8601String())->toBe($at->toIso8601String())
        ->and(ImportItem::query()->where('routed', true)->count())->toBe(2)
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.switch_failed')->sole()))->toContain('(the domains switched before stay on ServerOS)');
});

test('switching again is refused when it would send an app whose domains are on ServerOS back to Dokploy, and says why each is held', function (Closure $hold, string $why) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);
    $hold($import);
    $sent = count(dokploySwitchJobsSent());

    $this->travel(1)->minutes();
    Machine::query()->whereKey($import->machine_id)->update(['last_seen_at' => now()]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => "Nothing switched. These apps have domains on ServerOS now, and switching again would send them back to Dokploy, whose databases don’t have what was written since. Switch back first, or fix what holds them:\nstorefront: {$why}"]);

    // Nothing is sent, and both stay on ServerOS.
    expect(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and($import->fresh()->switch_state)->toBe('switched')
        ->and(ImportItem::query()->where('routed', true)->pluck('service')->sort()->values()->all())->toBe(['edge', 'storefront']);

    // Nor through an agent.
    $call = mcpCall($workspace, mcpKey($workspace), 'switch_import_domains', ['import' => $import->id, 'confirm' => 'old-box']);
    expect($call['error'])->toBeTrue()->and($call['text'])->toContain("storefront: {$why}")
        ->and(count(dokploySwitchJobsSent()))->toBe($sent);
})->with([
    'basic auth added in Dokploy' => [fn (Import $import) => dokploySwitchService($import, 'storefront', fn (array $s) => [...$s, 'security' => 1]), 'Stays on Dokploy when the domains switch: it has basic auth there.'],
    'env that names one of Dokploy’s services' => [fn (Import $import) => dokploySwitchSpec('storefront', fn (array $spec) => [...$spec, 'env' => ['REDIS_URL' => 'redis://dokploy-redis:6379']]), 'Stays on Dokploy when the domains switch: REDIS_URL in its env names dokploy-redis, which on Dokploy’s network leads to Dokploy’s own service.'],
    'its domain turned off in Dokploy' => [fn (Import $import) => dokploySwitchService($import, 'storefront', fn (array $s) => [...$s, 'domains' => array_map(fn (array $d) => [...$d, 'enabled' => false], $s['domains'])]), 'ServerOS finds no domain of it to switch now.'],
]);

test('a second switch whose check finds an app on ServerOS now has to stay on Dokploy writes nothing, and keeps it switched', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);

    $this->travel(1)->minutes();
    Machine::query()->whereKey($import->machine_id)->update(['last_seen_at' => now()]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    $sent = count(dokploySwitchJobsSent());
    // Since the switch began, Traefik has a middleware on the storefront's route.
    finishSwitchCheck($import, function (array $said) {
        $said['routers']['shop.example.com'][1]['middlewares'] = ['admin-auth@file'];

        return $said;
    });

    expect(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and($import->fresh()->switch_state)->toBe('switched')
        ->and($import->fresh()->switch_note)->toBe("Nothing switched. These apps have domains on ServerOS now, and switching again would send them back to Dokploy, whose databases don’t have what was written since. Switch back first, or fix what holds them:\nstorefront: Stays on Dokploy when the domains switch: Traefik runs middlewares for shop.example.com (admin-auth@file).")
        ->and(ImportItem::query()->where('routed', true)->pluck('service')->sort()->values()->all())->toBe(['edge', 'storefront']);
});

test('while its domains are switched, a moved app can’t roll back, leave Dokploy’s network or be removed, nor can Traefik', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $machine->forceFill(['inventory' => ['services' => [
        ...$machine->inventory['services'],
        ['key' => 'docker:sf1', 'name' => 'serveros-storefront-aaaaaaaaaaaa', 'status' => 'running', 'details' => ['managed' => 'true'], 'origin' => 'created'],
        ['key' => 'docker:sf0', 'name' => 'serveros-storefront-cccccccccccc', 'status' => 'exited', 'details' => ['managed' => 'true'], 'origin' => 'created'],
        // The Compose app's stack.
        ['key' => 'docker:ed1', 'name' => 'serveros-edge-web-1', 'status' => 'running', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-edge', 'compose_service' => 'web'], 'origin' => 'created'],
        ['key' => 'docker:ed2', 'name' => 'serveros-edge-cache-1', 'status' => 'running', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-edge', 'compose_service' => 'cache'], 'origin' => 'created'],
    ]]])->save();
    // Moved as an image, as Dokploy's docker apps are.
    $deploy = DaemonJob::query()->where('service', 'storefront')->sole();
    $deploy->forceFill(['command' => ['job' => [...$deploy->command['job'], 'build' => ['method' => 'image', 'image' => 'nginx']]]])->save();
    dokploySwitchAll($workspace, $import);
    $queue = app(DaemonJobQueue::class);
    $owner = $workspace->owner;
    $storefront = DaemonJob::query()->where('service', 'storefront')->where('kind', 'deploy')->sole()->command['job'];

    expect(fn () => $queue->queue($machine, $owner, 'rollback', ['type' => 'rollback', 'service' => 'storefront', 'release' => 'cccccccccccc', 'restore' => []], 'storefront'))
        ->toThrow(RuntimeException::class, 'storefront serves domains switched from Dokploy, and the release before isn’t on Dokploy’s network, so it can’t roll back now. Switch the domains back on the import first.')
        ->and(fn () => $queue->deploy($machine, $owner, [...$storefront, 'network' => 'serveros']))
        ->toThrow(RuntimeException::class, 'storefront serves domains switched from Dokploy, so it has to stay on Dokploy’s network. Switch the domains back on the import first.')
        ->and(fn () => $queue->deploy($machine, $owner, [...DaemonJob::query()->where('service', 'edge')->sole()->command['job'], 'files' => ['compose.yaml' => "services:\n  web:\n    image: nginx\n"]]))
        ->toThrow(RuntimeException::class, 'edge serves domains switched from Dokploy, so it has to stay on Dokploy’s network. Switch the domains back on the import first.');
    // Refused jobs say so in the machine's history.
    expect(DaemonJob::query()->where('state', 'refused')->count())->toBe(3);

    $this->actingAs($owner)->postJson($workspace->url()."/machines/{$machine->id}/services/docker:sf1/actions", ['action' => 'remove', 'confirm' => 'serveros-storefront-aaaaaaaaaaaa'])
        ->assertStatus(503)->assertJsonPath('error', 'storefront serves domains switched from Dokploy, so it can’t be removed now. Switch the domains back on the import first.');
    $this->actingAs($owner)->postJson($workspace->url()."/machines/{$machine->id}/services/docker:tr1/actions", ['action' => 'remove', 'confirm' => 'dokploy-traefik'])
        ->assertStatus(503)->assertJsonPath('error', 'Dokploy’s Traefik serves domains switched to ServerOS, so it can’t be removed now. Switch the domains back on the import first.');
    // Nor can the switched Compose app, its web service or the rest of its stack.
    $this->actingAs($owner)->postJson($workspace->url()."/machines/{$machine->id}/services/docker:ed1/actions", ['action' => 'remove', 'confirm' => 'serveros-edge-web-1'])
        ->assertStatus(503)->assertJsonPath('error', 'edge serves domains switched from Dokploy, so it can’t be removed now. Switch the domains back on the import first.');
    expect(fn () => $queue->queue($machine, $owner, 'service_remove', ['type' => 'service_remove', 'service' => 'docker:ed2', 'delete_data' => true], 'docker:ed2'))
        ->toThrow(RuntimeException::class, 'edge serves domains switched from Dokploy, so it can’t be removed now. Switch the domains back on the import first.');

    // A deploy that keeps it on the network goes ahead (a push, say), and a release it's done with can go.
    $queue->deploy($machine, $owner, [...$storefront, 'commit' => str_repeat('d', 40)]);
    $queue->queue($machine, $owner, 'service_remove', ['type' => 'service_remove', 'service' => 'docker:sf0'], 'docker:sf0');

    // Switched back, it's the app's own again.
    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    $queue->queue($machine, $owner, 'rollback', ['type' => 'rollback', 'service' => 'storefront', 'release' => 'cccccccccccc', 'restore' => []], 'storefront');
    expect(DaemonJob::query()->where('kind', 'rollback')->where('state', 'queued')->exists())->toBeTrue();
});

test('each Compose service has a name of its own on Dokploy’s network, though two look alike once they fit a DNS label', function () {
    $names = [
        DokploySwitch::composeAlias(7, 'shop', 'api_v1'),
        DokploySwitch::composeAlias(7, 'shop', 'api-v1'),
        DokploySwitch::composeAlias(7, 'shop', 'API-v1'),
        // An app's name and its service's meet at a hyphen, which either may have too.
        DokploySwitch::composeAlias(7, 'a-b', 'c'),
        DokploySwitch::composeAlias(7, 'a', 'b-c'),
    ];
    expect(array_unique($names))->toHaveCount(5)
        ->and(DokploySwitch::composeAlias(7, 'shop', 'api_v1'))->toStartWith('serveros-7-shop-api-v1-')
        ->and(DokploySwitch::composeAlias(7, 'shop', 'api_v1'))->toBe(DokploySwitch::composeAlias(7, 'shop', 'api_v1'));
    foreach ([...$names, DokploySwitch::composeAlias(7, str_repeat('long-app-', 6), 'web'), DokploySwitch::composeAlias(7, str_repeat('long-app-', 6), 'worker')] as $name) {
        expect(strlen($name))->toBeLessThanOrEqual(63)->and($name)->toMatch('/^[a-z0-9-]+$/');
    }
    expect(DokploySwitch::composeAlias(7, str_repeat('long-app-', 6), 'web'))->not->toBe(DokploySwitch::composeAlias(7, str_repeat('long-app-', 6), 'worker'));
});

test('a switched Compose app that’s gone from what was read is still held to the Compose rule: it deploys while its service stays on Dokploy’s network under ServerOS’s name', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);
    // Deleted in Dokploy, and gone from what the import has read.
    $snapshot = $import->fresh()->snapshot;
    $snapshot['projects'][0]['environments'][0]['services'] = array_values(array_filter($snapshot['projects'][0]['environments'][0]['services'], fn (array $s) => $s['name'] !== 'edge'));
    $import->forceFill(['snapshot' => $snapshot])->save();
    $queue = app(DaemonJobQueue::class);
    $edge = DaemonJob::query()->where('service', 'edge')->where('kind', 'deploy')->sole()->command['job'];

    // A push, say: the same stack on Dokploy's network, with another service added.
    $compose = Yaml::parse($edge['files']['compose.yaml']);
    $compose['services']['worker'] = ['image' => 'busybox'];
    $kept = $queue->deploy($machine, $workspace->owner, [...$edge, 'files' => ['compose.yaml' => Yaml::dump($compose, 8, 2)], 'commit' => str_repeat('e', 40)]);
    expect($kept->state)->toBe('queued');
    expect(fn () => $queue->deploy($machine, $workspace->owner, [...$edge, 'files' => ['compose.yaml' => "services:\n  web:\n    image: nginx\n"]]))
        ->toThrow(RuntimeException::class, 'edge serves domains switched from Dokploy, so it has to stay on Dokploy’s network. Switch the domains back on the import first.');
});

test('while its domains are switched, a moved app can’t be deployed with env that names one of Dokploy’s services', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchDatabase($import);
    dokploySwitchJoined($import);
    dokploySwitchSpec('storefront', fn (array $spec) => [...$spec, 'build' => ['method' => 'image', 'image' => 'nginx']]);
    dokploySwitchAll($workspace, $import);
    $storefront = DaemonJob::query()->where('service', 'storefront')->where('kind', 'deploy')->sole()->command['job'];
    $queue = app(DaemonJobQueue::class);

    expect(fn () => $queue->deploy($machine, $workspace->owner, [...$storefront, 'env' => ['DB_HOST' => 'shop-db-6rlc1x', 'DB_PORT' => '5432']]))
        ->toThrow(RuntimeException::class, 'storefront serves domains switched from Dokploy, and DB_HOST in its env names shop-db-6rlc1x, which on Dokploy’s network leads to Dokploy’s own service. Change it, or switch the domains back on the import first.');

    // Pointed at ServerOS's copy, it goes ahead.
    $queue->deploy($machine, $workspace->owner, [...$storefront, 'env' => ['DB_HOST' => '172.17.0.1', 'DB_PORT' => '5433']]);
    expect(DaemonJob::query()->where('service', 'storefront')->where('state', 'queued')->exists())->toBeTrue();
});

test('while its domains are switched, a deploy that moves an app off the port Traefik reaches it on is refused, one that only publishes other ports goes ahead, and either goes ahead once switched back', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchSpec('storefront', fn (array $spec) => [...$spec, 'build' => ['method' => 'image', 'image' => 'nginx']]);
    dokploySwitchAll($workspace, $import);
    $queue = app(DaemonJobQueue::class);
    $owner = $workspace->owner;
    $storefront = DaemonJob::query()->where('service', 'storefront')->where('kind', 'deploy')->sole()->command['job'];
    $edge = DaemonJob::query()->where('service', 'edge')->where('kind', 'deploy')->sole()->command['job'];
    // The Compose app as it's switched, with its web service changed.
    $web = fn (array $change) => [...$edge, 'files' => ['compose.yaml' => Yaml::dump(array_replace_recursive(Yaml::parse($edge['files']['compose.yaml']), ['services' => ['web' => $change]]), 8, 2)]];

    // Traefik's routes go to storefront:3000 and the web service's name on port 80, as they were when it switched.
    $moved = 'edge serves domains switched from Dokploy, which Traefik reaches on port 80, and this deploy moves it off that port.';
    expect(fn () => $queue->deploy($machine, $owner, [...$storefront, 'port' => 4000]))
        ->toThrow(RuntimeException::class, 'storefront serves domains switched from Dokploy, which Traefik reaches on port 3000, and this deploy moves it off that port. Switch the domains back on the import first, then switch them again once it’s deployed.');

    // Its env or its image's tag goes ahead. So do a Compose service's ports and expose that don't name 80, as for metrics:
    // Traefik reaches it on 80 over Dokploy's network whatever they say, and they don't say it stopped listening there.
    $queue->deploy($machine, $owner, [...$storefront, 'env' => ['LOG_LEVEL' => 'debug'], 'image' => 'nginx:1.28', 'build' => ['method' => 'image', 'image' => 'nginx:1.28']]);
    $queue->deploy($machine, $owner, $web(['image' => 'nginx:1.28', 'ports' => ['127.0.0.1:9090:9090']]));
    $queue->deploy($machine, $owner, $web(['expose' => ['8080']]));
    $queue->deploy($machine, $owner, $web(['ports' => ['8080:80']]));

    // Once the machine's port 8080 goes to 80, sending it to another port instead says the service moved off 80.
    expect(fn () => $queue->deploy($machine, $owner, $web(['ports' => ['8080:3000']])))->toThrow(RuntimeException::class, $moved)
        ->and(fn () => $queue->deploy($machine, $owner, $web(['ports' => [['target' => 3000, 'published' => 8080]]])))->toThrow(RuntimeException::class, $moved);
    // Another of the machine's ports for 80, or 80 named as well, goes ahead.
    $queue->deploy($machine, $owner, $web(['ports' => ['8081:80']]));
    $queue->deploy($machine, $owner, $web(['ports' => ['8080:3000', '8081:80']]));
    expect(DaemonJob::query()->where('state', 'refused')->count())->toBe(3)
        ->and(DaemonJob::query()->where('kind', 'deploy')->where('state', 'queued')->pluck('service')->countBy()->all())->toBe(['storefront' => 1, 'edge' => 5]);

    // Switched back, it's the app's own again.
    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect($import->fresh()->switch_state)->toBe('reverted');
    $queue->deploy($machine, $owner, [...$storefront, 'port' => 4000]);
    $queue->deploy($machine, $owner, $web(['ports' => ['8080:3000']]));
    expect(DaemonJob::query()->where('kind', 'deploy')->where('state', 'queued')->count())->toBe(8)
        ->and(DaemonJob::query()->where('state', 'refused')->count())->toBe(3);
});

test('switching back lets Dokploy’s Traefik go when a switch adopted it, once nothing on the machine is switched', function () {
    [$workspace, $machine, $import] = dokploySwitchImport();
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
    // As the machine reports it once adopted.
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true']]]]])->save();
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);

    // Another import on the machine is switched too.
    $other = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'other', 'status' => Import::READY, 'switch_state' => 'switched', 'switched_at' => now()]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect($import->fresh()->switch_state)->toBe('reverted')
        ->and(collect(dokploySwitchJobsSent())->where('type', 'unadopt')->all())->toBe([])
        ->and($import->fresh()->switch_adopted)->toBeTrue();

    // Once that one's switched back too, Traefik is Dokploy's alone again.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$other->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($other);
    finishSwitchJob($other->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect(collect(dokploySwitchJobsSent())->where('type', 'unadopt')->values()->all())->toBe([['type' => 'unadopt', 'service' => 'docker:tr1']])
        // Until the machine says it let go.
        ->and($import->fresh()->switch_adopted)->toBeTrue();
    finishSwitchJob(DaemonJob::query()->where('kind', 'unadopt')->sole()->id, 'succeeded');
    expect($import->fresh()->switch_adopted)->toBeFalse()
        ->and($other->fresh()->switch_adopted)->toBeFalse();
});

test('an unadopt of Traefik that fails on the machine is asked again by imports:tidy, and only one that worked lets go', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $import->forceFill(['switch_state' => 'reverted', 'switch_adopted' => true])->save();
    $unadopts = fn () => collect(dokploySwitchJobsSent())->where('type', 'unadopt')->count();

    $this->artisan('imports:tidy')->assertSuccessful();
    $first = DaemonJob::query()->where('kind', 'unadopt')->sole();
    expect($first->service)->toBe('docker:tr1');
    // On its way: not asked twice.
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($unadopts())->toBe(1);

    // It failed on the machine: Traefik is still adopted, and the import still has to let it go.
    finishSwitchJob($first->id, 'failed');
    expect($import->fresh()->switch_adopted)->toBeTrue();

    // Asked again, though not straight away.
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($unadopts())->toBe(1);
    $this->travel(31)->minutes();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($unadopts())->toBe(2);

    // An unadopt of another container on the machine, a database a copy adopted say, lets nothing go.
    $db = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'unadopt', 'service' => 'docker:pg1', 'state' => 'succeeded']);
    app(DokploySwitch::class)->jobFinished($db);
    expect($import->fresh()->switch_adopted)->toBeTrue();

    finishSwitchJob(DaemonJob::query()->where('kind', 'unadopt')->where('service', 'docker:tr1')->whereKeyNot($first->id)->sole()->id, 'succeeded');
    expect($import->fresh()->switch_adopted)->toBeFalse();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($unadopts())->toBe(2);
});

test('switching back puts each app the switch joined to Dokploy’s network back on the network it had', function (?string $network) {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchSpec('storefront', function (array $spec) use ($network) {
        unset($spec['network']);

        return $network === null ? $spec : [...$spec, 'network' => $network];
    });
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    expect($import->fresh()->switch_state)->toBe('switched');
    $sent = count(dokploySwitchJobsSent());

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    // Nothing leaves before the routes are out: a fresh scan, then the revert.
    expect(count(dokploySwitchJobsSent()))->toBe($sent + 2);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);

    $deploys = collect(dokploySwitchJobsSent())->slice($sent + 2)->keyBy('service');
    expect($deploys->keys()->all())->toBe(['storefront', 'edge'])
        ->and($deploys['storefront']['network'] ?? null)->toBe($network)
        ->and($deploys['storefront'])->toMatchArray(['image' => 'nginx', 'port' => 3000])
        // The Compose file as it was, without Dokploy's network or the name the routes used.
        ->and(Yaml::parse($deploys['edge']['files']['compose.yaml']))->toBe(Yaml::parse("services:\n  web:\n    image: nginx:1.27-alpine\n  cache:\n    image: redis:7\n"))
        ->and($deploys['edge']['files']['compose.yaml'])->not->toContain('dokploy-network')
        ->and(ImportItem::query()->whereNotNull('route_state')->pluck('route_state', 'service')->all())->toBe(['storefront' => 'leaving', 'edge' => 'leaving'])
        ->and(Imports::present($import->fresh())['switch']['joined'])->toBeFalse();

    foreach (ImportItem::query()->where('route_state', 'leaving')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    expect(ImportItem::query()->whereNotNull('route_from')->exists())->toBeFalse()
        ->and(ImportItem::query()->whereNotNull('route_state')->exists())->toBeFalse()
        ->and($import->fresh()->switch_state)->toBe('reverted');

    // Switched again, they join again, and the network to go back to is the one they had.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    expect(ImportItem::query()->where('service', 'storefront')->sole()->route_from)->toBe(['network' => $network]);
})->with([
    'Docker’s bridge' => [null],
    'a network of its own' => ['serveros'],
]);

test('a workspace whose plan has lapsed can still switch back: the routes come out and the apps leave Dokploy’s network', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);

    $workspace->forceFill(['plan' => null, 'billing_interval' => null, 'trial_ends_at' => now()->subDay()])->save();
    $machine = $machine->fresh();
    expect($machine->workspace->isActive())->toBeFalse()
        // Anything else run in a container, or deployed, still needs a plan.
        ->and(fn () => app(DaemonJobQueue::class)->queue($machine, $workspace->owner, 'service_exec', ['type' => 'service_exec', 'service' => 'docker:tr1', 'command' => 'true'], 'docker:tr1'))->toThrow(RuntimeException::class, 'needs a plan');

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    $revert = DaemonJob::query()->find($import->fresh()->switch_job_id);
    expect($revert)->kind->toBe('service_exec')->state->toBe('queued')->trigger->toBe(DokploySwitch::BACK);
    finishSwitchJob($revert->id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);

    expect($import->fresh()->switch_state)->toBe('reverted');
    $leaving = DaemonJob::query()->where('kind', 'deploy')->where('trigger', DokploySwitch::BACK)->orderBy('service')->get();
    expect($leaving->pluck('service')->all())->toBe(['edge', 'storefront'])
        ->and($leaving->pluck('state')->unique()->all())->toBe(['queued'])
        ->and(collect(dokploySwitchJobsSent())->where('type', 'deploy')->where('service', 'storefront')->last()['network'])->toBe('serveros');
});

test('an app that couldn’t leave Dokploy’s network says so, and switching back again takes it off', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    // Both on their way off Dokploy's network: the page keeps looking until they're done.
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('summary.switch.leaving', true)->where('summary.switch.joined', false));

    $storefront = ImportItem::query()->where('service', 'storefront')->sole();
    DaemonJob::query()->findOrFail($storefront->route_job_id)->forceFill(['error' => ['message' => 'The image couldn’t be pulled.']])->save();
    finishSwitchJob($storefront->route_job_id, 'failed');
    finishSwitchJob(ImportItem::query()->where('service', 'edge')->sole()->route_job_id, 'succeeded');

    expect($import->fresh()->switch_state)->toBe('reverted')
        ->and($import->fresh()->switch_note)->toBe("Dokploy serves every domain again.\nstorefront is still on Dokploy’s network: The image couldn’t be pulled. Switch back again to take it off.")
        ->and(ImportItem::query()->whereNotNull('route_from')->pluck('service')->all())->toBe(['storefront']);
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('summary.switch.joined', true)->where('summary.switch.leaving', false));

    // Switch back runs again, from a switch back that's over: one that can't run leaves it switched back.
    $traefik = $import->machine->inventory;
    $import->machine->forceFill(['inventory' => ['services' => []]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasErrors('import');
    expect($import->fresh()->switch_state)->toBe('reverted');

    // Once it runs, the app leaves this time.
    $import->machine->forceFill(['inventory' => $traefik])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    $again = collect(dokploySwitchJobsSent())->last();
    expect($again)->toMatchArray(['type' => 'deploy', 'service' => 'storefront', 'network' => 'serveros']);
    finishSwitchJob(ImportItem::query()->where('service', 'storefront')->sole()->route_job_id, 'succeeded');
    expect(ImportItem::query()->whereNotNull('route_from')->exists())->toBeFalse()
        ->and(Imports::present($import->fresh())['switch']['joined'])->toBeFalse();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])
        ->assertSessionHasErrors(['import' => 'Its domains aren’t switched, so there’s nothing to switch back.']);
});

test('an import switched back isn’t discarded until ServerOS lets go of Traefik and its apps have left Dokploy’s network', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    $import->forceFill(['switch_adopted' => true])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    $discard = fn () => $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}");
    $traefik = 'ServerOS hasn’t let go of Dokploy’s Traefik yet. It does once no domains on the machine are switched. Discard it after that.';
    $network = 'Some apps are still on Dokploy’s network. Switch back to take them off, or wait while they leave it, then discard it.';

    // Switched back, with the unadopt and both apps' deploys off Dokploy's network on their way.
    expect($import->fresh()->switch_state)->toBe('reverted')
        ->and(DokploySwitch::live($import->fresh()))->toBeFalse()
        ->and(ImportItem::query()->where('route_state', 'leaving')->count())->toBe(2);
    $discard()->assertSessionHasErrors(['import' => $traefik]);

    // Let go: the apps are what's left.
    finishSwitchJob(DaemonJob::query()->where('kind', 'unadopt')->sole()->id, 'succeeded');
    expect($import->fresh()->switch_adopted)->toBeFalse();
    $discard()->assertSessionHasErrors(['import' => $network]);

    // One couldn't leave: Switch back takes it off.
    finishSwitchJob(ImportItem::query()->where('service', 'storefront')->sole()->route_job_id, 'failed');
    finishSwitchJob(ImportItem::query()->where('service', 'edge')->sole()->route_job_id, 'succeeded');
    $discard()->assertSessionHasErrors(['import' => $network]);
    expect(Import::query()->whereKey($import->id)->exists())->toBeTrue();

    // Switched back again, it leaves, and the import goes.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    finishSwitchJob(ImportItem::query()->where('service', 'storefront')->sole()->route_job_id, 'succeeded');
    $discard()->assertRedirect();
    expect(Import::query()->whereKey($import->id)->exists())->toBeFalse();
});

test('an import switched back is discarded while Traefik is held when there’s nothing left for it to do there', function (Closure $nothingLeft) {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $import->forceFill(['switch_state' => 'reverted', 'switch_adopted' => true])->save();
    ImportItem::query()->where('service', 'storefront')->update(['route_from' => json_encode(['network' => 'serveros']), 'route_state' => 'failed']);
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")
        ->assertSessionHasErrors(['import' => 'ServerOS hasn’t let go of Dokploy’s Traefik yet. It does once no domains on the machine are switched. Discard it after that.']);

    $nothingLeft($workspace, $machine, $import);
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")->assertRedirect();
    expect(Import::query()->whereKey($import->id)->exists())->toBeFalse();
})->with([
    // Nothing more is sent there, so nothing it holds can be let go of from here.
    'its machine is in another workspace' => [fn (Workspace $workspace, Machine $machine) => $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save()],
    'its machine is gone' => [fn (Workspace $workspace, Machine $machine) => $machine->delete()],
]);

test('an import switched back is discarded while another import on the machine holds Traefik too, which lets it go', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $import->forceFill(['switch_state' => 'reverted', 'switch_adopted' => true])->save();
    // Switched, so Traefik stays held until it's switched back.
    $other = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'other', 'status' => Import::READY, 'switch_state' => 'switched', 'switched_at' => now(), 'switch_adopted' => true]);

    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")->assertRedirect();
    expect(Import::query()->whereKey($import->id)->exists())->toBeFalse()
        ->and($other->fresh()->switch_adopted)->toBeTrue();
});

test('apps that were on Dokploy’s network before the switch stay there when it’s switched back', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);
    $sent = count(dokploySwitchJobsSent());

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect(collect(dokploySwitchJobsSent())->slice($sent)->pluck('type')->all())->toBe(['discover', 'service_exec']);
});

test('switching back adopts Traefik first when ServerOS doesn’t manage it, as when Dokploy started a new one, and takes the routes out there', function (string $key, bool $adopted) {
    [$workspace, $machine, $import] = dokploySwitchImport();
    dokploySwitchJoined($import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    expect($import->fresh())->switch_state->toBe('switched')->switch_adopted->toBeTrue();

    // Dokploy recreated Traefik (a new container, which nothing has adopted), or ServerOS let it go since.
    $machine->forceFill(['inventory' => ['services' => [['key' => $key, 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => []]]]])->save();
    $import->forceFill(['switch_adopted' => $adopted])->save();
    $sent = count(dokploySwitchJobsSent());

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    expect(collect(dokploySwitchJobsSent())->slice($sent)->values()->all())->toBe([['type' => 'discover'], ['type' => 'adopt', 'service' => $key, 'dry_run' => false]])
        ->and($import->fresh()->switch_state)->toBe('reverting');

    // As the machine reports it once adopted: the route file is taken out from inside it.
    $machine->forceFill(['inventory' => ['services' => [['key' => $key, 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true']]]]])->save();
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
    $revert = collect(dokploySwitchJobsSent())->last();
    expect($revert)->toMatchArray(['type' => 'service_exec', 'service' => $key, 'command' => DokploySwitch::revertCommand()])
        ->and($import->fresh())->switch_state->toBe('reverting')->switch_adopted->toBeTrue();

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect($import->fresh())->switch_state->toBe('reverted')->switched_at->toBeNull()
        ->and(ImportItem::query()->where('routed', true)->exists())->toBeFalse()
        // And lets it go again, as nothing is switched.
        ->and(collect(dokploySwitchJobsSent())->where('type', 'unadopt')->values()->all())->toBe([['type' => 'unadopt', 'service' => $key]]);
})->with([
    'a new container' => ['docker:tr2', true],
    'let go since' => ['docker:tr1', false],
]);

/** A switched import whose machine's last scan has no Traefik, as one taken while Dokploy swapped its container. */
function dokploySwitchedWithoutTraefik(): array
{
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $import->forceFill(['switch_state' => 'switched', 'switched_at' => now(), 'switch_adopted' => true])->save();
    ImportItem::query()->whereIn('service', ['storefront', 'edge'])->update(['routed' => true]);
    $machine->forceFill(['inventory' => ['services' => []]])->save();

    return [$workspace, $machine, $import];
}

/** The machine's word on a scan, through the gateway as the daemon sends it: the inventory, then the job's end. */
function dokploySwitchScanned(Machine $machine, string $job, array $services): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [
        ['v' => 1, 'kind' => 'inventory', 'payload' => ['scanned_at' => now()->timestamp + 5, 'complete' => true, 'services' => $services, 'listeners' => []]],
        ['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job, 'state' => 'succeeded', 'result' => ['services' => count($services)]]],
    ]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

test('a switch back doesn’t trust a scan from before: the machine scans again, and the routes come out of the Traefik it finds', function (array $before, bool $managed, array $types) {
    [$workspace, $machine, $import] = dokploySwitchedWithoutTraefik();
    $machine->forceFill(['inventory' => ['services' => $before]])->save();
    $sent = count(dokploySwitchJobsSent());

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    $scan = DaemonJob::query()->findOrFail($import->fresh()->switch_job_id);
    expect($scan->kind)->toBe('discover')
        ->and(collect(dokploySwitchJobsSent())->slice($sent)->values()->all())->toBe([['type' => 'discover']])
        ->and($import->fresh())->switch_state->toBe('reverting')
        ->and($import->fresh()->switch_note)->toBe('Looking for Dokploy’s Traefik on old-box first.');

    // Dokploy started a new container; the daemon carries an adoption over by its name, or it's Dokploy's alone.
    dokploySwitchScanned($machine, $scan->id, [['key' => 'docker:tr2', 'name' => 'dokploy-traefik', 'kind' => 'docker', 'status' => 'running', 'details' => $managed ? ['managed' => 'true'] : []]]);
    expect(collect(dokploySwitchJobsSent())->slice($sent + 1)->pluck('type')->all())->toBe($types)
        ->and($import->fresh()->switch_state)->toBe('reverting');
    if (! $managed) {
        finishSwitchJob($import->fresh()->switch_job_id, 'succeeded');
    }
    $revert = collect(dokploySwitchJobsSent())->last();
    expect($revert)->toMatchArray(['type' => 'service_exec', 'service' => 'docker:tr2', 'command' => DokploySwitch::revertCommand()])
        ->and($import->fresh()->switch_note)->toBeNull()
        // Nothing is sent to the container the old scan named.
        ->and(collect(dokploySwitchJobsSent())->slice($sent)->where('service', 'docker:tr1')->all())->toBe([]);

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect($import->fresh())->switch_state->toBe('reverted')->switched_at->toBeNull()
        ->and(ImportItem::query()->where('routed', true)->exists())->toBeFalse();
})->with([
    'no Traefik, adopted still' => [[], true, ['service_exec']],
    'no Traefik, Dokploy’s alone' => [[], false, ['adopt']],
    'the old container, adopted still' => [[['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true']]], true, ['service_exec']],
    'the old container, Dokploy’s alone' => [[['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true']]], false, ['adopt']],
]);

test('a switch back whose fresh scan still has no Traefik says it isn’t running, and keeps the domains switched', function () {
    [$workspace, $machine, $import] = dokploySwitchedWithoutTraefik();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    $sent = count(dokploySwitchJobsSent());

    dokploySwitchScanned($machine, $import->fresh()->switch_job_id, []);
    expect(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and($import->fresh())->switch_state->toBe('switched')->switched_at->not->toBeNull()->switch_job_id->toBeNull()
        ->and($import->fresh()->switch_note)->toBe('Dokploy’s Traefik isn’t running on old-box. Start it in Dokploy, and it serves every domain without ServerOS’s routes.')
        ->and(ImportItem::query()->where('routed', true)->count())->toBe(2);
});

test('a switch back’s scan the machine never answers counts as stuck once its time is up, and Switch back looks again', function () {
    [$workspace, , $import] = dokploySwitchedWithoutTraefik();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    $scan = $import->fresh()->switch_job_id;
    DaemonJob::query()->whereKey($scan)->update(['state' => 'running']);

    $this->travel(3)->minutes();
    expect(app(DokploySwitch::class)->stuck($import->fresh()))->toBeFalse();
    $this->travel(2)->minutes();
    Machine::query()->whereKey($import->machine_id)->update(['last_seen_at' => now()]);
    expect(app(DokploySwitch::class)->stuck($import->fresh()))->toBeTrue();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->switch_job_id)->not->toBe($scan)
        ->and(DaemonJob::query()->findOrFail($import->fresh()->switch_job_id)->kind)->toBe('discover');
});

test('a switch back whose Traefik container went as it ran says plainly that Traefik changed, and the next one scans first', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    $import->forceFill(['switch_state' => 'switched', 'switched_at' => now()])->save();
    ImportItem::query()->whereIn('service', ['storefront', 'edge'])->update(['routed' => true]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    // As the machine answers when the container is gone: docker exec runs, and fails.
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 1], ['Error response from daemon: No such container: tr1']);

    expect($import->fresh())->switch_state->toBe('switched')->switched_at->not->toBeNull()
        ->and($import->fresh()->switch_note)->toBe('Dokploy’s Traefik changed on old-box as ServerOS switched back, so nothing changed. Switch back again: it looks for the new one first.')
        ->and(ImportItem::query()->where('routed', true)->count())->toBe(2);

    $sent = count(dokploySwitchJobsSent());
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    expect(collect(dokploySwitchJobsSent())->slice($sent)->values()->all())->toBe([['type' => 'discover']]);

    // Any other failure says what the machine said.
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 1], ['ServerOS couldn’t remove the file.']);
    expect($import->fresh()->switch_note)->toBe('ServerOS couldn’t remove the file.');
});

test('a switch back whose adopt of Traefik fails leaves the domains switched, and can be tried again', function () {
    [$workspace, $machine, $import] = dokploySwitchImport();
    $import->forceFill(['switch_state' => 'switched', 'switched_at' => now()])->save();
    ImportItem::query()->whereIn('service', ['storefront', 'edge'])->update(['routed' => true]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    $adopt = DaemonJob::query()->findOrFail($import->fresh()->switch_job_id);
    expect($adopt->kind)->toBe('adopt');
    finishSwitchJob($adopt->id, 'failed');

    expect($import->fresh())->switch_state->toBe('switched')->switch_adopted->toBeFalse()
        ->and($import->fresh()->switch_note)->toBe('ServerOS couldn’t take over Dokploy’s Traefik to switch the domains back.')
        ->and(collect(dokploySwitchJobsSent())->where('type', 'service_exec')->all())->toBe([])
        ->and(ImportItem::query()->where('routed', true)->count())->toBe(2);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    expect(collect(dokploySwitchJobsSent())->where('type', 'adopt')->count())->toBe(2);
});

test('a Traefik adopted before any switch stays adopted after switching back', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();

    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect($import->fresh()->switch_state)->toBe('reverted')
        ->and(collect(dokploySwitchJobsSent())->where('type', 'unadopt')->all())->toBe([]);
});

test('the machine reporting Traefik let go marks it unmanaged at once', function () {
    [$workspace, $machine] = dokploySwitchImport(traefikManaged: true);
    $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'unadopt',
        'service' => 'docker:tr1', 'state' => 'running', 'command' => ['job' => ['type' => 'unadopt', 'service' => 'docker:tr1']]]);

    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded', 'result' => ['removed' => []]]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    expect($machine->fresh()->inventory['services'][0]['details']['managed'])->toBe('false');
});

/**
 * Runs one of the switch scripts as Traefik's container would, with
 * stand-ins for what it calls: nc and ssl_client answer with the status
 * line set for each address and host (or take their whole time), wget as
 * Traefik's API, nslookup as Docker's DNS, and time passes only when the
 * script sleeps or a request takes its whole time.
 *
 * @param  array<string, string>  $env
 * @param  array<string, string>  $answers  by "address port host", or "tls host": a status line, or "hang"
 * @param  array<string, string>  $files  in Traefik's folder to begin with
 * @param  array<string, string>  $stubs  more stand-ins, or other ones, by command
 * @return array{code: int, out: string, dir: string, took: int}
 */
function runSwitchScript(string $script, array $env, array $answers = [], array $files = [], bool $api = true, bool $loads = true, array $stubs = []): array
{
    $dir = sys_get_temp_dir().'/switch-'.Str::random(8);
    foreach (['bin', 'dyn', 'answers'] as $sub) {
        mkdir("{$dir}/{$sub}", 0777, true);
    }
    file_put_contents("{$dir}/clock", '1000');
    foreach ($answers as $key => $line) {
        file_put_contents("{$dir}/answers/".str_replace(' ', '_', $key), $line);
    }
    foreach ($files as $name => $content) {
        file_put_contents("{$dir}/dyn/{$name}", $content);
    }
    if ($api) {
        touch("{$dir}/api");
    }
    if ($loads) {
        touch("{$dir}/loads");
    }
    $tools = [
        'date' => 'if [ "$1" = +%s ]; then cat "$D/clock"; else /bin/date "$@"; fi',
        'sleep' => 'echo $(( $(cat "$D/clock") + ${1%.*} )) > "$D/clock"',
        // nc ADDR PORT -e PROG: PROG gets the answer for the address and host as the connection; port 443 goes on to ssl_client.
        'nc' => <<<'SH'
            while [ "$1" = -w ]; do shift 2; done
            addr=$1; port=$2; shift 2; [ "$1" = -e ] && shift
            echo "$addr $port $PH$PP" >> "$D/calls"
            if [ "$port" = 443 ]; then "$@" < /dev/null > /dev/null; exit 0; fi
            a=$(cat "$D/answers/${addr}_${port}_${PH}" 2>/dev/null)
            if [ "$a" = hang ]; then echo $(( $(cat "$D/clock") + 8 )) > "$D/clock"; exit 124; fi
            [ -n "$a" ] || exit 1
            printf '%s\r\nContent-Type: text/html\r\n\r\n' "$a" | "$@" >> "$D/requests"
            SH,
        'ssl_client' => <<<'SH'
            while [ $# -gt 0 ]; do [ "$1" = -n ] && h=$2; shift; done
            cat >> "$D/requests"
            a=$(cat "$D/answers/tls_$h" 2>/dev/null)
            if [ "$a" = hang ]; then echo $(( $(cat "$D/clock") + 8 )) > "$D/clock"; exit 1; fi
            [ -z "$a" ] || printf '%s\r\n\r\n' "$a"
            SH,
        'wget' => <<<'SH'
            for a; do url=$a; [ "$a" = /dev/null ] && exec > /dev/null; done
            [ -f "$D/api" ] || exit 1
            case "$url" in
              */api/version) echo '{"Version":"3.7"}' ;;
              */api/http/routers/*) [ -f "$D/loads" ] || exit 1; echo '{"status":"enabled"}' ;;
              */http/routers\?per_page=10000) echo '[{"name":"api@internal","rule":"PathPrefix(`/api`)"}]' ;;
              */tcp/routers\?per_page=10000) echo '[]' ;;
              *) exit 1 ;;
            esac
            SH,
        'nslookup' => <<<'SH'
            for a; do q=$a; done
            case "$q" in
              *.) printf 'Server:\t\t127.0.0.11\nAddress:\t127.0.0.11:53\n\nName:\t%s\nAddress: 10.0.1.9\n' "${q%.}" ;;
              *) printf '9.1.0.10.in-addr.arpa\tname = serveros-storefront-abcdef1.dokploy-network\n' ;;
            esac
            SH,
    ];
    foreach ([...$tools, ...$stubs] as $name => $body) {
        file_put_contents("{$dir}/bin/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$dir}/bin/{$name}", 0755);
    }
    file_put_contents("{$dir}/script.sh", $script);
    $env = [
        'PATH' => "{$dir}/bin:/usr/bin:/bin", 'D' => $dir,
        'FILE' => "{$dir}/dyn/serveros-import-7.yml", 'PREV' => "{$dir}/dyn/serveros-import-7.prev", 'PENDING' => "{$dir}/dyn/serveros-import-7.pending", 'LOCK' => "{$dir}/lock",
        'LIMIT' => '120', 'MODE' => 'switch', 'ROUTES' => 'routes', 'PROBES' => switchProbes(),
        ...$env,
    ];
    exec('env -i '.implode(' ', array_map(fn ($k, $v) => $k.'='.escapeshellarg($v), array_keys($env), $env)).' sh '.escapeshellarg("{$dir}/script.sh").' 2>&1', $out, $code);

    return ['code' => $code, 'out' => implode("\n", $out), 'dir' => $dir, 'took' => (int) file_get_contents("{$dir}/clock") - 1000];
}

/** The two domains the scripts are run for, with what each answered through Traefik before the switch. */
function switchProbes(string $before = '-'): string
{
    $own = '^serveros-storefront-[0-9a-f]{7,12}(-b)?\.dokploy-network\.?$';

    return "shop.example.com / http storefront 3000 serveros-import-7-abc-1 {$before} {$own}\nedge.example.com /api https serveros-7-edge-web 80 serveros-import-7-abc-2 {$before} {$own}";
}

/** Both domains answering, straight from their copies and through Traefik. */
function switchAnswers(string $direct = 'HTTP/1.1 200 OK', string $routed = 'HTTP/1.1 200 OK'): array
{
    return [
        'storefront 3000 shop.example.com' => $direct, 'serveros-7-edge-web 80 edge.example.com' => $direct,
        '127.0.0.1 80 shop.example.com' => $routed, 'tls edge.example.com' => $routed,
    ];
}

test('a switch asks each copy before writing anything, and one that doesn’t answer leaves Traefik’s folder as it was', function () {
    $run = runSwitchScript(DokploySwitch::switchCommand(), [], [...switchAnswers(), 'serveros-7-edge-web 80 edge.example.com' => ''], ['serveros-import-7.yml' => "before\n"]);

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('edge.example.com/api didn’t answer from ServerOS’s copy.')->toContain('@live prev')
        // Asked as Traefik would ask it, for the domain.
        ->and(file_get_contents("{$run['dir']}/requests"))->toContain("GET / HTTP/1.1\r\nHost: shop.example.com\r\nX-Forwarded-Proto: http\r\n")
        ->and(file_get_contents("{$run['dir']}/dyn/serveros-import-7.yml"))->toBe("before\n")
        ->and(glob("{$run['dir']}/dyn/*"))->toBe(["{$run['dir']}/dyn/serveros-import-7.yml"])
        // Nothing went through Traefik.
        ->and(file_get_contents("{$run['dir']}/calls"))->not->toContain('127.0.0.1');
    exec('rm -rf '.escapeshellarg($run['dir']));
});

test('each domain must answer through Traefik as its copy does, and no worse than it did before', function (string $direct, string $routed, string $before, bool $switched) {
    $run = runSwitchScript(DokploySwitch::switchCommand(), ['PROBES' => switchProbes($before)], switchAnswers($direct, $routed));

    expect($run['code'])->toBe($switched ? 0 : 4)
        ->and($run['out'])->toContain($switched ? '@live new' : '@live none')
        ->and(file_exists("{$run['dir']}/dyn/serveros-import-7.yml"))->toBe($switched)
        ->and(glob("{$run['dir']}/dyn/*.p*"))->toBe([]);
    if ($switched) {
        expect(file_get_contents("{$run['dir']}/dyn/serveros-import-7.yml"))->toBe("routes\n")
            ->and($run['out'])->toEndWith('Switched 2 domains to ServerOS.')
            // An https domain's copy is asked as Traefik sends it on: plain, saying it came in on https.
            ->and(file_get_contents("{$run['dir']}/requests"))->toContain("GET /api HTTP/1.1\r\nHost: edge.example.com\r\nX-Forwarded-Proto: https\r\n");
    }
    exec('rm -rf '.escapeshellarg($run['dir']));
})->with([
    'both 200' => ['HTTP/1.1 200 OK', 'HTTP/1.1 200 OK', '200', true],
    'both 404, as before' => ['HTTP/1.1 404 Not Found', 'HTTP/1.1 404 Not Found', '404', true],
    'both 401, as before' => ['HTTP/1.1 401 Unauthorized', 'HTTP/1.1 401 Unauthorized', '401', true],
    'both 404, where it answered 200 before' => ['HTTP/1.1 404 Not Found', 'HTTP/1.1 404 Not Found', '200', false],
    'both 404, not known before' => ['HTTP/1.1 404 Not Found', 'HTTP/1.1 404 Not Found', '-', true],
    'both 500' => ['HTTP/1.1 500 Internal Server Error', 'HTTP/1.1 500 Internal Server Error', '200', false],
    'both 503, as before' => ['HTTP/1.1 503 Service Unavailable', 'HTTP/1.1 503 Service Unavailable', '503', false],
    'both 500, not known before' => ['HTTP/1.1 500 Internal Server Error', 'HTTP/1.1 500 Internal Server Error', '-', false],
    'both 200, where it answered 500 before' => ['HTTP/1.1 200 OK', 'HTTP/1.1 200 OK', '500', true],
    'a redirect, then the page' => ['HTTP/1.1 302 Found', 'HTTP/1.1 200 OK', '200', true],
    'Traefik’s own 502' => ['HTTP/1.1 200 OK', 'HTTP/1.1 502 Bad Gateway', '200', false],
    'Traefik’s own 404, from no route' => ['HTTP/1.1 200 OK', 'HTTP/1.1 404 Not Found', '200', false],
    'nothing through Traefik' => ['HTTP/1.1 200 OK', '', '200', false],
]);

test('a copy answering worse than its domain did is found before anything is written', function (string $direct, string $before, string $said) {
    $run = runSwitchScript(DokploySwitch::switchCommand(), ['PROBES' => switchProbes($before)], [...switchAnswers(), 'storefront 3000 shop.example.com' => $direct], ['serveros-import-7.yml' => "before\n"]);

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain($said)->toContain('@live prev')->toContain('Nothing changed: the domains are where they were.')
        ->and(file_get_contents("{$run['dir']}/dyn/serveros-import-7.yml"))->toBe("before\n")
        ->and(glob("{$run['dir']}/dyn/*"))->toBe(["{$run['dir']}/dyn/serveros-import-7.yml"])
        ->and(file_get_contents("{$run['dir']}/calls"))->not->toContain('127.0.0.1');
    exec('rm -rf '.escapeshellarg($run['dir']));
})->with([
    'a server error' => ['HTTP/1.1 500 Internal Server Error', '-', 'shop.example.com/ answered 500 from ServerOS’s copy.'],
    'an error where it answered 200' => ['HTTP/1.1 404 Not Found', '200', 'shop.example.com/ answered 404 from ServerOS’s copy, and 200 before the switch.'],
]);

test('a copy whose name leads to another service on Dokploy’s network too isn’t switched to, asked before the routes go in and once they are', function (int $after, string $said) {
    // Docker's DNS answers with the copy, and from the $after-th question on, with a service of Dokploy's of the same name too.
    $nslookup = <<<SH
        for a; do q=\$a; done
        case "\$q" in
          *.) n=\$(( \$(cat "\$D/asked" 2>/dev/null || echo 0) + 1 )); echo \$n > "\$D/asked"
              printf 'Name:\t%s\nAddress: 10.0.1.9\n' "\${q%.}"
              [ "\$n" -le {$after} ] || printf 'Address: 10.0.1.19\n' ;;
          10.0.1.19) printf '19.1.0.10.in-addr.arpa\tname = storefront.1.x8k2.dokploy-network\n' ;;
          *) printf '9.1.0.10.in-addr.arpa\tname = serveros-storefront-abcdef1.dokploy-network\n' ;;
        esac
        SH;
    $run = runSwitchScript(DokploySwitch::switchCommand(), [], switchAnswers(), stubs: ['nslookup' => $nslookup]);

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('Another service on Dokploy’s network answers to storefront too, so shop.example.com/ could reach it.')->toContain("@live none\n{$said}")
        ->and(glob("{$run['dir']}/dyn/*"))->toBe([]);
    exec('rm -rf '.escapeshellarg($run['dir']));
})->with([
    'before anything is written' => [0, 'Nothing changed: the domains are where they were.'],
    'once the routes are in' => [2, 'Switched back: Dokploy serves every domain again.'],
]);

test('a copy whose name leads nowhere on Dokploy’s network isn’t switched to, and the switch says it isn’t there', function (int $after, string $said) {
    // Docker's DNS answers with the copy, and from the $after-th question on, with nothing: the copy stopped, say.
    $nslookup = <<<SH
        for a; do q=\$a; done
        case "\$q" in
          *.) n=\$(( \$(cat "\$D/asked" 2>/dev/null || echo 0) + 1 )); echo \$n > "\$D/asked"
              [ "\$n" -gt {$after} ] || printf 'Name:\t%s\nAddress: 10.0.1.9\n' "\${q%.}" ;;
          *) printf '9.1.0.10.in-addr.arpa\tname = serveros-storefront-abcdef1.dokploy-network\n' ;;
        esac
        SH;
    $run = runSwitchScript(DokploySwitch::switchCommand(), [], switchAnswers(), stubs: ['nslookup' => $nslookup]);

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('storefront isn’t on Dokploy’s network, so Traefik can’t reach shop.example.com/.')->toContain("@live none\n{$said}")
        ->not->toContain('Another service')
        ->and(glob("{$run['dir']}/dyn/*"))->toBe([]);
    exec('rm -rf '.escapeshellarg($run['dir']));
})->with([
    'before anything is written' => [0, 'Nothing changed: the domains are where they were.'],
    'once the routes are in' => [2, 'Switched back: Dokploy serves every domain again.'],
]);

test('a switch that fails puts back the routes from before', function () {
    $run = runSwitchScript(DokploySwitch::switchCommand(), [], switchAnswers(routed: 'HTTP/1.1 502 Bad Gateway'), ['serveros-import-7.yml' => "before\n"]);

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('shop.example.com/ answered 502 through Traefik, and 200 from ServerOS’s copy.')->toContain("@live prev\nKept the switch from before")
        ->and(file_get_contents("{$run['dir']}/dyn/serveros-import-7.yml"))->toBe("before\n")
        ->and(glob("{$run['dir']}/dyn/*"))->toBe(["{$run['dir']}/dyn/serveros-import-7.yml"]);
    exec('rm -rf '.escapeshellarg($run['dir']));
});

test('a switch Traefik doesn’t take puts everything back', function () {
    $run = runSwitchScript(DokploySwitch::switchCommand(), [], switchAnswers(), loads: false);

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('Traefik didn’t take ServerOS’s route serveros-import-7-abc-1-web.')->toContain('@live none')
        ->and(glob("{$run['dir']}/dyn/*"))->toBe([]);
    exec('rm -rf '.escapeshellarg($run['dir']));
});

test('a switch ends by itself before its time is up when its domains hang, at the first one', function () {
    $probes = implode("\n", array_map(fn (int $i) => "d{$i}.example.com / http storefront 3000 serveros-import-7-abc-{$i} - ^serveros-storefront-", range(1, 10)));
    $answers = [];
    foreach (range(1, 10) as $i) {
        $answers["storefront 3000 d{$i}.example.com"] = 'HTTP/1.1 200 OK';
        $answers["127.0.0.1 80 d{$i}.example.com"] = 'hang';
    }
    $run = runSwitchScript(DokploySwitch::switchCommand(), ['PROBES' => $probes, 'LIMIT' => '60'], $answers);

    // It stops at the first that hangs, well within its time, and doesn't ask the rest.
    expect($run['code'])->toBe(4)
        ->and($run['took'])->toBeLessThanOrEqual(60 + 9)
        ->and($run['out'])->toContain('d1.example.com/ didn’t answer through Traefik.')->toContain('@live none')
        ->and($run['out'])->not->toContain('d2.example.com')
        ->and(glob("{$run['dir']}/dyn/*"))->toBe([]);
    exec('rm -rf '.escapeshellarg($run['dir']));
});

/** The files a script left in Traefik's folder, by name. */
function switchFilesLeft(array $run): array
{
    $left = [];
    foreach (glob("{$run['dir']}/dyn/*") as $file) {
        $left[basename($file)] = (string) file_get_contents($file);
    }

    return $left;
}

test('a switch stopped as it keeps the routes from before leaves the ones that work, and so does the check after it', function () {
    // The container stops (a restart, say) while the routes from before are being kept.
    $stopped = runSwitchScript(DokploySwitch::switchCommand(), [], switchAnswers(), ['serveros-import-7.yml' => "before\n"], stubs: ['cp' => 'kill -9 $PPID']);
    $left = switchFilesLeft($stopped);
    exec('rm -rf '.escapeshellarg($stopped['dir']));
    expect($stopped['code'])->not->toBe(0)
        ->and($left['serveros-import-7.yml'])->toBe("before\n")
        // Nothing marks it partway, so nothing is put back.
        ->and($left)->not->toHaveKey('serveros-import-7.pending');

    $run = runSwitchScript(DokploySwitch::switchCommand(), ['MODE' => 'settle'], switchAnswers(), $left);
    expect($run['out'])->toContain('@live prev')
        ->and(file_get_contents("{$run['dir']}/dyn/serveros-import-7.yml"))->toBe("before\n");
    exec('rm -rf '.escapeshellarg($run['dir']));
});

test('a mark that a switch is partway, with no routes from before beside it, was put back already: the routes stay', function () {
    // Stopped as it put the routes from before back, after the move and before taking the mark away.
    $run = runSwitchScript(DokploySwitch::switchCommand(), ['MODE' => 'settle'], switchAnswers(routed: 'HTTP/1.1 502 Bad Gateway'), ['serveros-import-7.yml' => "before\n", 'serveros-import-7.pending' => '']);

    expect($run['out'])->toContain('@live prev')
        ->and(switchFilesLeft($run))->toBe(['serveros-import-7.yml' => "before\n"]);
    exec('rm -rf '.escapeshellarg($run['dir']));
});

test('a switch that never finished, with no routes before it, takes its own out when they don’t answer', function () {
    $run = runSwitchScript(DokploySwitch::switchCommand(), ['MODE' => 'settle'], switchAnswers(routed: 'HTTP/1.1 502 Bad Gateway'), [
        'serveros-import-7.yml' => "routes\n", 'serveros-import-7.prev' => '', 'serveros-import-7.pending' => '',
    ]);

    expect($run['out'])->toContain('@live none')->and(switchFilesLeft($run))->toBe([]);
    exec('rm -rf '.escapeshellarg($run['dir']));
});

test('a switch that never finished is finished by the check after it', function (bool $answers, string $live, string $file) {
    $run = runSwitchScript(DokploySwitch::switchCommand(), ['MODE' => 'settle'], switchAnswers(routed: $answers ? 'HTTP/1.1 200 OK' : 'HTTP/1.1 502 Bad Gateway'), [
        // The machine restarted halfway: the new routes are in, the ones before kept, and the mark it's partway still there.
        'serveros-import-7.yml' => "routes\n", 'serveros-import-7.prev' => "before\n", 'serveros-import-7.pending' => '',
    ]);

    expect($run['out'])->toContain("@live {$live}")
        ->and(file_get_contents("{$run['dir']}/dyn/serveros-import-7.yml"))->toBe($file)
        ->and(glob("{$run['dir']}/dyn/*"))->toBe(["{$run['dir']}/dyn/serveros-import-7.yml"]);
    exec('rm -rf '.escapeshellarg($run['dir']));
})->with([
    'its routes answer' => [true, 'new', "routes\n"],
    'they don’t' => [false, 'prev', "before\n"],
]);

test('the check after a switch that finished says what’s in Traefik', function (array $files, string $live) {
    $run = runSwitchScript(DokploySwitch::switchCommand(), ['MODE' => 'settle'], [], $files);

    expect($run['code'])->toBe(0)->and($run['out'])->toBe("@live {$live}\nChecked what’s in Traefik.");
    exec('rm -rf '.escapeshellarg($run['dir']));
})->with([
    'its routes' => [['serveros-import-7.yml' => "routes\n"], 'new'],
    'the ones before' => [['serveros-import-7.yml' => "before\n"], 'prev'],
    'none' => [[], 'none'],
]);

test('a switch back waits for a switch still running in Traefik’s container', function () {
    $dir = sys_get_temp_dir().'/switch-'.Str::random(8);
    mkdir("{$dir}/dyn", 0777, true);
    file_put_contents("{$dir}/dyn/serveros-import-7.yml", "routes\n");
    file_put_contents("{$dir}/revert.sh", DokploySwitch::revertCommand());
    // A switch stopped in the panel goes on in the container, holding the lock until it ends.
    $holder = proc_open(['flock', "{$dir}/lock", 'sleep', '2'], [], $pipes);
    usleep(200000);

    $started = microtime(true);
    exec('env FILE='.escapeshellarg("{$dir}/dyn/serveros-import-7.yml").' PREV=x PENDING=y LOCK='.escapeshellarg("{$dir}/lock").' sh '.escapeshellarg("{$dir}/revert.sh").' 2>&1', $out, $code);
    $took = microtime(true) - $started;
    proc_close($holder);

    expect($code)->toBe(0)
        ->and($took)->toBeGreaterThan(1.5)
        ->and($out)->toBe(['@live none', 'Dokploy serves every domain again.'])
        ->and(file_exists("{$dir}/dyn/serveros-import-7.yml"))->toBeFalse();
    exec('rm -rf '.escapeshellarg($dir));
});

test('a switch back that can’t remove the route file fails, and keeps the domains switched with the apps on Dokploy’s network', function () {
    // A read-only folder, say: rm says it removed nothing and gives up on each file.
    $run = runSwitchScript(DokploySwitch::revertCommand(), [], files: ['serveros-import-7.yml' => "routes\n"], stubs: ['rm' => 'echo "rm: can’t remove: Permission denied" >&2; exit 1']);
    expect($run['code'])->toBe(1)
        ->and($run['out'])->not->toContain('@live none')
        ->and($run['out'])->toContain('ServerOS couldn’t remove '.$run['dir'].'/dyn/serveros-import-7.yml, so its routes may still be in Traefik.')
        ->and(file_exists($run['dir'].'/dyn/serveros-import-7.yml'))->toBeTrue();
    exec('rm -rf '.escapeshellarg($run['dir']));

    // With every file gone, it says so.
    $done = runSwitchScript(DokploySwitch::revertCommand(), [], files: ['serveros-import-7.yml' => "routes\n", 'serveros-import-7.pending' => '']);
    expect($done['code'])->toBe(0)->and($done['out'])->toBe("@live none\nDokploy serves every domain again.")
        ->and(glob($done['dir'].'/dyn/*'))->toBe([]);
    exec('rm -rf '.escapeshellarg($done['dir']));

    // The panel hears it failed: nothing leaves Dokploy's network, and Traefik isn't let go.
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    $import->forceFill(['switch_adopted' => true])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    $sent = count(dokploySwitchJobsSent());

    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => $run['code']], explode("\n", $run['out']));
    expect(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and($import->fresh())->switch_state->toBe('switched')->switched_at->not->toBeNull()->switch_adopted->toBeTrue()
        ->and($import->fresh()->switch_note)->toContain('so its routes may still be in Traefik. Switch back again once it can.')
        ->and(ImportItem::query()->where('routed', true)->count())->toBe(2)
        ->and(ImportItem::query()->whereNotNull('route_from')->count())->toBe(2);
});

test('a switch back takes ServerOS’s routes out only once Dokploy’s app answers for each domain, as Traefik will send it on', function () {
    $back = "shop.example.com / https shop-storefront-1 3000\nedge.example.com /api http shop-edge-1-web-1 80";
    $run = runSwitchScript(DokploySwitch::revertCommand(), ['BACK' => $back], ['shop-storefront-1 3000 shop.example.com' => 'HTTP/1.1 200 OK', 'shop-edge-1-web-1 80 edge.example.com' => 'HTTP/1.1 404 Not Found'], ['serveros-import-7.yml' => "routes\n"]);

    expect($run['code'])->toBe(0)
        ->and($run['out'])->toBe("@live none\nDokploy serves every domain again.")
        ->and(glob("{$run['dir']}/dyn/*"))->toBe([])
        // Asked straight from Traefik's container, as Traefik sends it on, never through Traefik.
        ->and(file_get_contents("{$run['dir']}/requests"))->toContain("GET / HTTP/1.1\r\nHost: shop.example.com\r\nX-Forwarded-Proto: https\r\n")
        ->toContain("GET /api HTTP/1.1\r\nHost: edge.example.com\r\nX-Forwarded-Proto: http\r\n")
        ->and(file_get_contents("{$run['dir']}/calls"))->not->toContain('127.0.0.1');
    exec('rm -rf '.escapeshellarg($run['dir']));
});

test('a switch back changes nothing while Dokploy’s app for a domain doesn’t answer, or answers a server error, unless it’s told to go ahead anyway', function (string $back, array $answers, string $dead, bool $waits) {
    $run = runSwitchScript(DokploySwitch::revertCommand(), ['BACK' => $back], $answers, ['serveros-import-7.yml' => "routes\n"]);

    expect($run['code'])->toBe(3)
        ->and($run['out'])->toContain($dead)->toContain('Nothing changed: Dokploy doesn’t answer for every domain.')->not->toContain('@live')
        ->and(file_get_contents("{$run['dir']}/dyn/serveros-import-7.yml"))->toBe("routes\n")
        // One that doesn't answer gets up to 15 seconds.
        ->and($run['took'])->toBe($waits ? 15 : 0);
    exec('rm -rf '.escapeshellarg($run['dir']));

    $anyway = runSwitchScript(DokploySwitch::revertCommand(), ['BACK' => $back, 'ANYWAY' => '1'], $answers, ['serveros-import-7.yml' => "routes\n"]);
    expect($anyway['code'])->toBe(0)
        ->and($anyway['out'])->toBe("@live none\nDokploy serves every domain again.")
        ->and(glob("{$anyway['dir']}/dyn/*"))->toBe([])
        ->and(file_exists("{$anyway['dir']}/calls"))->toBeFalse();
    exec('rm -rf '.escapeshellarg($anyway['dir']));
})->with([
    'stopped in Dokploy' => ["shop.example.com / https shop-storefront-1 3000\nedge.example.com /api http shop-edge-1-web-1 80", ['shop-edge-1-web-1 80 edge.example.com' => 'HTTP/1.1 200 OK'], '@dead shop.example.com / none', true],
    'a server error' => ['shop.example.com / https shop-storefront-1 3000', ['shop-storefront-1 3000 shop.example.com' => 'HTTP/1.1 502 Bad Gateway'], '@dead shop.example.com / 502', false],
    'nowhere ServerOS knows to ask' => ['edge.example.com /api http - -', [], '@dead edge.example.com /api none', false],
]);

test('switching back asks Dokploy’s app for each switched domain first, says which didn’t answer, and goes ahead anyway only when told to', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    expect(DaemonJob::query()->find($import->fresh()->switch_job_id)->trigger)->toBe(DokploySwitch::BACK);
    dokploySwitchLooked($import);
    $revert = DaemonJob::query()->find($import->fresh()->switch_job_id);
    // Where Dokploy's own routes send each domain: the app's service, and the Compose service's container.
    expect($revert->command['job'])->toMatchArray(['command' => DokploySwitch::revertCommand(), 'timeout_secs' => 170])
        ->and($revert->command['job']['env'])->toMatchArray(['BACK' => "shop.example.com / https shop-storefront-1 3000\nedge.example.com / http shop-edge-1-web-1 80", 'ANYWAY' => '', 'LIMIT' => '80'])
        ->and($revert->trigger)->toBe(DokploySwitch::BACK);
    $sent = count(dokploySwitchJobsSent());

    // The storefront's app was stopped in Dokploy since: nothing changed.
    finishSwitchJob($revert->id, 'failed', ['exit_code' => 3], ['@dead shop.example.com / none', 'Nothing changed: Dokploy doesn’t answer for every domain.']);
    expect($import->fresh())->switch_state->toBe('switched')->switched_at->not->toBeNull()
        ->and($import->fresh()->switch_note)->toBe('Nothing changed. Dokploy doesn’t answer for shop.example.com, so they’d stop working if they switched back. Start those apps in Dokploy, then switch back again, or keep the domains on ServerOS.')
        ->and(ImportItem::query()->where('routed', true)->count())->toBe(2)
        ->and(count(dokploySwitchJobsSent()))->toBe($sent)
        ->and(Imports::present($import->fresh())['switch']['silent'])->toBe(['shop.example.com']);
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('summary.switch.silent', ['shop.example.com']));

    // Told to go ahead anyway, every job of it says so, and so does the script.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true, 'force' => true])->assertSessionHasNoErrors();
    expect(DaemonJob::query()->find($import->fresh()->switch_job_id)->trigger)->toBe(DokploySwitch::BACK_ANYWAY);
    dokploySwitchLooked($import);
    $anyway = DaemonJob::query()->find($import->fresh()->switch_job_id);
    expect($anyway->command['job']['env']['ANYWAY'])->toBe('1')
        ->and(Imports::present($import->fresh())['switch']['silent'])->toBe([])
        ->and(Activity::query()->where('action', 'import.switch_back')->latest('id')->first()->meta)->toMatchArray(['force' => true]);
    finishSwitchJob($anyway->id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect($import->fresh()->switch_state)->toBe('reverted');
});

test('an agent switches back anyway only with back, and says so before it asks for the machine’s name', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchAll($workspace, $import);
    $key = mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]);

    $alone = mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'force' => true, 'confirm' => 'old-box']);
    expect($alone['error'])->toBeTrue()->and($alone['text'])->toContain('force goes with back: true only.');
    $ask = mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'back' => true, 'force' => true]);
    expect($ask['error'])->toBeTrue()->and($ask['text'])->toContain('even ones its apps don’t answer for, which stop working until they run in Dokploy again');
    expect(mcpCall($workspace, $key, 'switch_import_domains', ['import' => $import->id, 'back' => true, 'force' => true, 'confirm' => 'old-box'])['error'])->toBeFalse();
    dokploySwitchLooked($import);
    expect(DaemonJob::query()->find($import->fresh()->switch_job_id)->command['job']['env']['ANYWAY'])->toBe('1');
});

test('the check reads every route Traefik has and each copy’s name, asks each copy, and each domain as it’s served now', function () {
    $run = runSwitchScript(DokploySwitch::checkCommand(), ['PROBES' => 'shop.example.com / https storefront 3000 serveros-import-7-check-1 -'], ['storefront 3000 shop.example.com' => 'HTTP/1.1 404 Not Found', 'tls shop.example.com' => 'HTTP/1.1 200 OK']);

    expect($run['code'])->toBe(0)->and(explode("\n", $run['out']))->toBe([
        '@routers [{"name":"api@internal", "rule":"PathPrefix(`/api`)"}]',
        '@tcp []',
        '@dns storefront 10.0.1.9 serveros-storefront-abcdef1.dokploy-network',
        '@direct storefront 3000 shop.example.com / 404',
        '@before shop.example.com / 200',
        'Checked Traefik’s routes and each copy.',
    ]);
    exec('rm -rf '.escapeshellarg($run['dir']));

    $off = runSwitchScript(DokploySwitch::checkCommand(), [], [], api: false);
    expect($off['out'])->toBe('@api none');
    exec('rm -rf '.escapeshellarg($off['dir']));
});

test('the switch scripts are valid shell', function () {
    foreach ([DokploySwitch::checkCommand(), DokploySwitch::switchCommand(), DokploySwitch::revertCommand()] as $script) {
        $file = tempnam(sys_get_temp_dir(), 'switch');
        file_put_contents($file, $script);
        exec('sh -n '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        expect($code)->toBe(0, implode("\n", $out));
    }
    // Nothing of an answer but its status is kept, and a redirect isn't followed.
    expect(DokploySwitch::switchCommand())->not->toContain('wget -S')->toContain("trap 'put_back; said; exit 5' TERM INT HUP");
});

test('a switched import keeps what it read past a month, and isn’t read again while a switch step runs', function () {
    [$workspace, , $import] = dokploySwitchImport();
    $import->forceFill(['label' => 'https://dokploy.example.com', 'source' => 'api', 'read_at' => now()->subDays(40), 'switch_state' => 'switched', 'switched_at' => now()])->save();
    $idle = $import->replicate();
    $idle->forceFill(['switch_state' => null, 'switched_at' => null])->save();
    ImportItem::query()->forceCreate(['import_id' => $idle->id, 'key' => 'application:store', 'service' => 'storefront', 'state' => ImportItem::DONE]);

    $this->artisan('imports:tidy')->assertSuccessful();
    // Switching back, and keeping the switched apps on Traefik's network, read it.
    expect($import->fresh()->snapshot)->not->toBeNull()
        ->and($idle->fresh()->snapshot)->toBeNull();

    $import->forceFill(['switch_state' => 'switching'])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/read", ['api_key' => 'dk_good'])
        ->assertSessionHasErrors(['import' => 'The domains are switching. Wait for it to finish, then read it again.']);
    expect(mcpCall($workspace, mcpKey($workspace), 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_good'])['text'])
        ->toContain('The domains are switching')
        ->and($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull();
});

test('a switch doesn’t start while the import is being read again, nor from what it read before a read that finished as it looked', function () {
    [$workspace, , $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    $import->forceFill(['status' => Import::READING, 'read_at' => now()->subHour()])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")
        ->assertSessionHasErrors(['import' => 'Wait until it’s read, then switch.']);
    expect(mcpCall($workspace, mcpKey($workspace), 'switch_import_domains', ['import' => $import->id, 'confirm' => 'old-box'])['text'])
        ->toContain('Wait until it’s read, then switch.');

    // A read again starts after the switch made its plan, before it claimed the import.
    $import->forceFill(['status' => Import::READY])->save();
    $seen = $import->fresh();
    Import::query()->whereKey($import->id)->update(['status' => Import::READING]);
    expect(fn () => app(DokploySwitch::class)->start($seen, $workspace->owner))->toThrow(RuntimeException::class, 'Wait until it’s read, then switch.');

    // Or finishes then, with a new snapshot the plan wasn't made from.
    Import::query()->whereKey($import->id)->update(['status' => Import::READY, 'read_at' => now()]);
    expect(fn () => app(DokploySwitch::class)->start($seen, $workspace->owner))->toThrow(RuntimeException::class, 'Wait until it’s read, then switch.')
        ->and($import->fresh()->switch_state)->toBeNull()
        ->and($import->items()->whereNotNull('route_state')->exists())->toBeFalse()
        ->and(dokploySwitchJobsSent())->toBe([]);

    // Read, it switches.
    expect(app(DokploySwitch::class)->start($import->fresh(), $workspace->owner))->not->toBe([])
        ->and($import->fresh()->switch_state)->toBe('checking');
});

test('an import isn’t read again once a switch has claimed it, even one that began after the page looked', function (string $state) {
    [, , $import] = dokploySwitchImport();
    $import->forceFill(['read_at' => now()->subHour()])->save();
    $seen = $import->fresh();
    // The switch, or the switch back, claims it after the read's own check.
    Import::query()->whereKey($import->id)->update(['switch_state' => $state]);

    expect(Imports::readAgain($seen, ['url' => 'https://dokploy.example.com', 'key' => 'dk_good']))->toBeNull()
        ->and($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull()
        ->and($import->fresh()->read_at->lt(now()->subMinutes(59)))->toBeTrue();
})->with(['preparing', 'switching', 'reverting']);

/** Switches the import's domains all the way, joining its apps to Dokploy's network as it goes. */
function dokploySwitchJoining(Workspace $workspace, Import $import): void
{
    test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch")->assertSessionHasNoErrors();
    foreach (ImportItem::query()->whereNotNull('route_job_id')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    finishSwitchCheck($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live new', 'Switched 2 domains to ServerOS.']);
    expect($import->fresh()->switch_state)->toBe('switched');
}

/** Switches the import's domains back, and has the machine say the routes are out. Its apps' deploys off Dokploy's network are left on their way. */
function dokploySwitchBack(Workspace $workspace, Import $import): void
{
    test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])->assertSessionHasNoErrors();
    dokploySwitchLooked($import);
    finishSwitchJob($import->fresh()->switch_job_id, 'succeeded', ['exit_code' => 0], ['@live none', 'Dokploy serves every domain again.']);
    expect($import->fresh()->switch_state)->toBe('reverted');
}

test('a machine serving switched domains, or one a switch back isn’t finished on, doesn’t move to another workspace', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $owner = $workspace->owner;
    $other = Workspace::factory()->create(['owner_id' => $owner->id]);
    $move = fn () => app(MoveMachines::class)->move(collect([$machine->fresh()]), $other, $owner);
    $switched = 'old-box serves domains the import from https://dokploy.example.com switched to ServerOS. Switch them back on the import first.';
    $unfinished = 'The import from https://dokploy.example.com hasn’t finished switching back on old-box. Wait for it to finish, or switch back again, first.';
    dokploySwitchJoining($workspace, $import);

    expect($move)->toThrow(ValidationException::class, $switched)
        ->and($machine->fresh()->workspace_id)->toBe($workspace->id);
    // Nor as a new workspace's first machines.
    $this->actingAs($owner)->post('/workspaces', ['name' => 'Elsewhere', 'machines' => [$machine->id]])
        ->assertSessionHasErrors(['machines' => $switched]);
    expect($machine->fresh()->workspace_id)->toBe($workspace->id)
        ->and(Workspace::query()->where('name', 'Elsewhere')->exists())->toBeFalse();

    // Switched back, its apps are on their way off Dokploy's network: the record that takes them off stays with the machine.
    dokploySwitchBack($workspace, $import);
    expect($move)->toThrow(ValidationException::class, $unfinished)
        ->and($machine->fresh()->workspace_id)->toBe($workspace->id);

    foreach (ImportItem::query()->where('route_state', 'leaving')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    $move();
    expect($machine->fresh()->workspace_id)->toBe($other->id);
});

test('a switch whose machine moves to another workspace after the switch looked doesn’t claim it', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    // The switch looked at the machine, then the move went ahead before the switch took the import's row.
    $seen = $import->fresh()->load('machine');
    Machine::query()->whereKey($machine->id)->update(['workspace_id' => Workspace::factory()->create()->id]);

    expect(fn () => app(DokploySwitch::class)->start($seen, $workspace->owner))
        ->toThrow(RuntimeException::class, 'old-box isn’t in this workspace any more, so nothing more is sent to it.')
        ->and($import->fresh()->switch_state)->toBeNull()
        ->and($import->items()->whereNotNull('route_state')->exists())->toBeFalse()
        ->and(dokploySwitchJobsSent())->toBe([]);
});

test('a machine serving switched domains, or one a switch back isn’t finished on, isn’t removed, on the page or by an agent', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $owner = $workspace->owner;
    $remove = fn () => $this->actingAs($owner)->delete($workspace->url()."/machines/{$machine->id}");
    $switched = 'old-box serves domains the import from https://dokploy.example.com switched to ServerOS. Switch them back on the import first.';
    $unfinished = 'The import from https://dokploy.example.com hasn’t finished switching back on old-box. Wait for it to finish, or switch back again, first.';
    dokploySwitchJoining($workspace, $import);

    $remove()->assertRedirect()->assertInertiaFlash('toast', ['type' => 'error', 'message' => $switched]);
    expect(mcpCall($workspace, mcpKey($workspace), 'remove_machine', ['machine' => 'old-box', 'confirm' => 'old-box']))
        ->error->toBeTrue()->text->toContain($switched);
    expect(Machine::query()->whereKey($machine->id)->exists())->toBeTrue()
        ->and($import->fresh()->machine_id)->toBe($machine->id);

    dokploySwitchBack($workspace, $import);
    $remove()->assertRedirect()->assertInertiaFlash('toast', ['type' => 'error', 'message' => $unfinished]);
    expect(mcpCall($workspace, mcpKey($workspace), 'remove_machine', ['machine' => 'old-box', 'confirm' => 'old-box'])['text'])->toContain($unfinished)
        ->and(Machine::query()->whereKey($machine->id)->exists())->toBeTrue();

    foreach (ImportItem::query()->where('route_state', 'leaving')->pluck('route_job_id') as $id) {
        finishSwitchJob($id, 'succeeded');
    }
    $remove()->assertRedirect()->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Removed old-box.']);
    expect(Machine::query()->whereKey($machine->id)->exists())->toBeFalse();
});

test('an import isn’t read again while its domains are switched, as the routes in Traefik and the checks on its apps’ deploys go by what it read', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    $owner = $workspace->owner;
    $import->forceFill(['read_at' => now()->subHour()])->save();
    dokploySwitchJoining($workspace, $import);
    Queue::fake([ReadImport::class]);
    $refused = 'Its domains are switched to ServerOS. Switch them back before reading it again.';

    // Traefik's route goes to storefront:3000. Read again with Dokploy's domain on 4000 now, a deploy on 4000 would pass the port check.
    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/read", ['api_key' => 'dk_good'])
        ->assertSessionHasErrors(['import' => $refused]);
    expect(mcpCall($workspace, mcpKey($workspace), 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_good'])['text'])
        ->toContain('Its domains are switched to ServerOS. Switch them back (switch_import_domains with back) before reading it again.');
    // Nor once a request that looked before the switch gets to the row.
    expect(Imports::readAgain($import->fresh(), ['url' => 'https://dokploy.example.com', 'key' => 'dk_good']))->toBeNull()
        ->and($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull();
    Queue::assertNotPushed(ReadImport::class);

    $storefront = DaemonJob::query()->where('service', 'storefront')->where('kind', 'deploy')->latest('created_at')->first()->command['job'];
    expect(fn () => app(DaemonJobQueue::class)->deploy($machine, $owner, [...$storefront, 'port' => 4000]))
        ->toThrow(RuntimeException::class, 'storefront serves domains switched from Dokploy, which Traefik reaches on port 3000');

    // Nor while a switch back that didn't finish may have left the routes in.
    $import->forceFill(['switch_state' => 'failed'])->save();
    expect(Imports::readAgain($import->fresh(), ['url' => 'https://dokploy.example.com', 'key' => 'dk_good']))->toBeNull();
    $import->forceFill(['switch_state' => 'switched'])->save();

    // Switched back, it reads.
    dokploySwitchBack($workspace, $import);
    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/read", ['api_key' => 'dk_good'])->assertSessionHasNoErrors();
    expect($import->fresh()->status)->toBe(Import::READING);
});

test('a switch stops at the first domain that doesn’t answer, and puts the routes back without asking the rest', function () {
    $answers = [...switchAnswers(), '127.0.0.1 80 shop.example.com' => 'HTTP/1.1 502 Bad Gateway'];
    $run = runSwitchScript(DokploySwitch::switchCommand(), [], $answers);
    $calls = (string) @file_get_contents("{$run['dir']}/calls");

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('shop.example.com/ answered 502 through Traefik, and 200 from ServerOS’s copy.')->toContain('@live none')
        ->and($run['out'])->not->toContain('edge.example.com/api')
        ->and($calls)->not->toContain('127.0.0.1 443 edge.example.com/api')
        ->and(glob("{$run['dir']}/dyn/*"))->toBe([]);
    exec('rm -rf '.escapeshellarg($run['dir']));
});

test('once the ports are handed over, a switched app still may not move off the port Traefik’s routes use, as a hand back puts it behind them again', function () {
    [$workspace, $machine, $import] = dokploySwitchImport(traefikManaged: true);
    dokploySwitchJoined($import);
    dokploySwitchSpec('storefront', fn (array $spec) => [...$spec, 'build' => ['method' => 'image', 'image' => 'nginx']]);
    dokploySwitchAll($workspace, $import);
    $storefront = DaemonJob::query()->where('service', 'storefront')->where('kind', 'deploy')->sole()->command['job'];

    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    expect(fn () => app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, [...$storefront, 'port' => 4000]))
        ->toThrow(RuntimeException::class, 'storefront serves domains switched from Dokploy, which Traefik reaches on port 3000, and this deploy moves it off that port.');
    // Anything else about it still deploys.
    app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, [...$storefront, 'env' => ['LOG_LEVEL' => 'debug']]);
    expect(DaemonJob::query()->where('service', 'storefront')->where('kind', 'deploy')->where('state', 'queued')->count())->toBe(1);
});
