<?php

use App\Models\Activity;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Health\MachineWatcher;
use App\Support\Health\ServiceWatcher;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.gateway_secret', 'wis-secret');
    Notification::fake();
});

/** @param  array<string, mixed>  $payload */
function wisIngest(Machine $machine, array $payload): TestResponse
{
    return test()->withHeaders(['X-Gateway-Secret' => 'wis-secret'])
        ->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'inventory', 'payload' => $payload]]]);
}

/** @return array{0: Machine, 1: Machine, 2: Workspace} one workspace's reporting machine, and another's that has gone quiet */
function wisMachines(): array
{
    $first = Workspace::factory()->create();
    $reporting = Machine::factory()->for($first)->create(['name' => 'reporter', 'environment' => 'production']);
    $reporting->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();
    $second = Workspace::factory()->create();
    $victim = Machine::factory()->for($second)->create(['name' => 'web-1', 'environment' => 'production']);
    $victim->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    return [$reporting, $victim, $second];
}

/** @return array<string, mixed> */
function wisService(string $status, mixed $mounts): array
{
    return [
        'key' => 'docker:aaa111aaa111', 'name' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', 'kind' => 'app', 'manager' => 'docker',
        'status' => $status, 'ports' => [], 'details' => ['image' => 'nginx:latest', 'mounts' => $mounts],
    ];
}

test('a report with a list where text belongs is stored in the shape the protocol says, and the watcher goes on to other workspaces', function () {
    [$reporting, $victim, $second] = wisMachines();
    $inventory = fn (array $service) => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [$service]];

    wisIngest($reporting, $inventory(wisService('running', '')))->assertOk();
    app(MachineWatcher::class)->run();
    $victim->forceFill(['last_seen_at' => now()->subHours(2)])->saveQuietly();

    $this->travel(2)->minutes();
    wisIngest($reporting, $inventory(wisService('stopped', ['unexpected', 'list'])))->assertOk();

    // What isn't text isn't kept as a detail.
    expect($reporting->refresh()->inventory['services'][0]['details'])->toBe(['image' => 'nginx:latest']);

    app(MachineWatcher::class)->run();

    expect(Activity::query()->where('workspace_id', $second->id)->where('action', 'machine.offline')->exists())->toBeTrue();
});

test('every field of a stored inventory has the type its readers expect, whatever was sent', function () {
    [$reporting] = wisMachines();

    wisIngest($reporting, [
        'scanned_at' => now()->getTimestamp(), 'complete' => 'yes', 'duration_ms' => ['x'],
        'services' => [
            'not a service',
            ['name' => 'no key'],
            ['key' => ['docker:x'], 'name' => 'list for a key'],
            [
                'key' => 'docker:ok', 'name' => 'web', 'kind' => ['app'], 'manager' => 'docker', 'status' => ['running'], 'version' => 7,
                'ports' => [80, '443', ['x'], 'http'], 'config_paths' => ['/etc/a', ['b']], 'capabilities' => 'all', 'confidence' => 'high',
                'details' => ['image' => 'nginx', 'restarts' => 3, 'managed' => true, 'mounts' => ['a'], 'labels' => ['a' => ['b']]],
                'extra' => ['nested' => ['deep']],
            ],
        ],
        'listeners' => [['proto' => 'tcp', 'address' => ['0.0.0.0'], 'port' => '80', 'pid' => ['x']], 'junk'],
        'certificates' => [['path' => '/etc/ssl/a.pem', 'names' => ['a.example.com', ['b']], 'not_after' => 'soon']],
        'scheduled' => 'none',
        'warnings' => ['one', ['two']],
    ])->assertOk();

    $inventory = $reporting->refresh()->inventory;
    expect($inventory['complete'])->toBeFalse()
        ->and($inventory)->not->toHaveKey('duration_ms')
        ->and($inventory['services'])->toHaveCount(1)
        ->and($inventory['services'][0])->toMatchArray([
            'key' => 'docker:ok', 'name' => 'web', 'kind' => null, 'manager' => 'docker', 'status' => null, 'version' => null,
            'ports' => [80, 443], 'config_paths' => ['/etc/a'], 'capabilities' => [], 'confidence' => 0,
            'details' => ['image' => 'nginx', 'restarts' => '3', 'managed' => 'true'],
            'extra' => [],
        ])
        ->and($inventory['listeners'])->toBe([['proto' => 'tcp', 'address' => null, 'port' => 80, 'pid' => null]])
        ->and($inventory['certificates'])->toBe([['path' => '/etc/ssl/a.pem', 'names' => ['a.example.com'], 'not_after' => null]])
        ->and($inventory['scheduled'])->toBe([])
        ->and($inventory['warnings'])->toBe(['one']);

    // Not an inventory at all is still turned down.
    wisIngest($reporting, ['services' => 'none', 'listeners' => []])->assertStatus(422);
});

test('a machine whose check fails is reported and skipped, and the machines after it are still checked', function () {
    [$reporting, $victim, $second] = wisMachines();
    // A report stored before reports were checked on the way in, or anything else that goes wrong for one machine.
    $reporting->forceFill(['inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [wisService('running', '')]]])->saveQuietly();
    $victim->forceFill(['last_seen_at' => now()->subHours(2)])->saveQuietly();

    $this->mock(ServiceWatcher::class)->shouldReceive('check')->andThrow(new ErrorException('Array to string conversion'));
    $reported = [];
    app('Illuminate\Contracts\Debug\ExceptionHandler')->reportable(function (Throwable $e) use (&$reported) {
        $reported[] = $e->getMessage();

        return false;
    });

    $sent = app(MachineWatcher::class)->run();

    expect($sent)->toBe(1)
        ->and($reported)->toBe(['Array to string conversion'])
        ->and(Activity::query()->where('workspace_id', $second->id)->where('action', 'machine.offline')->exists())->toBeTrue();
});
