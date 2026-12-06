<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Deploys\SettingNames;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** @return array{0: Workspace, 1: Machine, 2: User, 3: string} */
function settingNamesSetup(): array
{
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('services.github.token', null);
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        'api.github.com/repos/acme/shop' => Http::response(['default_branch' => 'main']),
        'api.github.com/repos/acme/shop/commits/*' => Http::response(['sha' => str_repeat('c', 40)]),
        '*' => Http::response(null, 404),
    ]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '10.0.0.5']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.51', 'facts' => ['docker_version' => '27.1'], 'inventory' => ['services' => []]])->save();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    return [$workspace, $machine, $member, mcpKey($workspace, $member, [Scopes::READ, Scopes::WRITE])];
}

/** @param  array<string, string>  $settings */
function settingNamesApp(Workspace $workspace, Machine $machine, array $settings = [], string $state = 'succeeded'): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop', 'state' => $state,
        'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('c', 40), 'dockerfile' => 'Dockerfile', 'port' => 3000,
            'env' => ['PORT' => '3000', ...$settings], 'build' => ['method' => 'dockerfile', 'args' => $settings], 'domains' => []]],
    ]);
}

/** @return list<array<string, mixed>> the deploy jobs that went to the gateway */
function settingNamesSent(): array
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), '127.0.0.1:8090'))
        ->map(fn (array $pair) => $pair[0]->data()['job'] ?? $pair[0]->data()['command']['job'] ?? [])
        ->filter(fn (mixed $job) => is_array($job) && ($job['type'] ?? null) === 'deploy')
        ->values()->all();
}

test('names every program reads are not settings, and a container runtime’s own are', function (string $name, bool $refused) {
    expect(SettingNames::refused($name))->toBe($refused);
})->with([
    ['LD_PRELOAD', true], ['LD_LIBRARY_PATH', true], ['LD_AUDIT', true], ['GCONV_PATH', true], ['GLIBC_TUNABLES', true],
    ['MALLOC_TRACE', true], ['HOSTALIASES', true], ['RES_OPTIONS', true], ['LOCPATH', true], ['NLSPATH', true],
    ['DBUS_SYSTEM_BUS_ADDRESS', true], ['SYSTEMD_LOG_LEVEL', true], ['BASH_ENV', true], ['IFS', true],
    ['NODE_OPTIONS', false], ['PYTHONPATH', false], ['RUBYOPT', false], ['PATH', false], ['ENV', false],
    ['MALLOC_ARENA_MAX', false], ['LDAP_URL', false], ['DATABASE_URL', false], ['ld_preload', false],
]);

test('update_app_settings refuses a loader name and queues nothing', function () {
    [$workspace, $machine, , $key] = settingNamesSetup();
    settingNamesApp($workspace, $machine);

    foreach (['LD_PRELOAD' => './marker.so', 'LD_LIBRARY_PATH' => '/data', 'GLIBC_TUNABLES' => 'x=1'] as $name => $value) {
        $set = mcpCall($workspace, $key, 'update_app_settings', ['machine' => 'web-1', 'app' => 'shop', 'set' => [$name => $value]]);

        expect($set['error'])->toBeTrue()
            ->and($set['text'])->toContain("{$name} can’t be an app setting");
    }
    expect(DaemonJob::query()->where('state', 'queued')->exists())->toBeFalse();

    $fine = mcpCall($workspace, $key, 'update_app_settings', ['machine' => 'web-1', 'app' => 'shop', 'set' => ['NODE_OPTIONS' => '--max-old-space-size=512']]);
    expect($fine['error'])->toBeFalse($fine['text'])
        ->and((array) DaemonJob::query()->where('state', 'queued')->sole()->command['job']['env'])->toMatchArray(['NODE_OPTIONS' => '--max-old-space-size=512']);
});

test('the dashboard refuses a loader name too, typed or pasted', function () {
    [$workspace, $machine] = settingNamesSetup();
    settingNamesApp($workspace, $machine);
    $url = $workspace->url()."/machines/{$machine->id}/apps/shop/env";

    $this->actingAs($workspace->owner)->putJson($url, ['set' => ['LD_PRELOAD' => '/x.so']])
        ->assertStatus(422)->assertJsonValidationErrors('set');
    $this->actingAs($workspace->owner)->putJson($url, ['dotenv' => "API_URL=https://example.com\nLD_AUDIT=/x.so\n"])
        ->assertStatus(422);

    expect(DaemonJob::query()->where('state', 'queued')->exists())->toBeFalse();
});

test('a deploy that already holds a loader name goes to the machine without it', function () {
    [$workspace, $machine, , $key] = settingNamesSetup();
    $old = settingNamesApp($workspace, $machine, ['LD_PRELOAD' => './marker.so', 'API_URL' => 'https://example.com'], 'failed');

    $retried = mcpCall($workspace, $key, 'retry_job', ['job' => $old->id]);
    expect($retried['error'])->toBeFalse($retried['text']);

    $sent = settingNamesSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['env'])->toHaveKey('API_URL')->not->toHaveKey('LD_PRELOAD')
        ->and($sent[0]['build']['args'])->toHaveKey('API_URL')->not->toHaveKey('LD_PRELOAD');
});

test('a setting that already holds a loader name can still be removed', function () {
    [$workspace, $machine, , $key] = settingNamesSetup();
    settingNamesApp($workspace, $machine, ['LD_PRELOAD' => './marker.so']);

    $removed = mcpCall($workspace, $key, 'update_app_settings', ['machine' => 'web-1', 'app' => 'shop', 'remove' => ['LD_PRELOAD']]);

    expect($removed['error'])->toBeFalse($removed['text'])
        ->and((array) DaemonJob::query()->where('state', 'queued')->sole()->command['job']['env'])->not->toHaveKey('LD_PRELOAD');
});
