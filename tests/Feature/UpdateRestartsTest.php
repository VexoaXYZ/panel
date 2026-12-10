<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachinePackageUpdate;
use App\Models\PackageRollout;
use App\Models\PackageRolloutMachine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Machines\MachinePolicies;
use App\Support\Machines\PackageRollouts;
use App\Support\Machines\PackageUpdates;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function urWorkspace(): Workspace
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    return Workspace::factory()->onPlan(Plan::Business)->create();
}

function urMachine(Workspace $workspace, string $name = 'db-1', array $attributes = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'connected_at' => now()->subDay(),
        'daemon_version' => 'v0.1.1-pre.26',
        ...$attributes,
    ])->save();

    return $machine;
}

/**
 * A check's packages as a daemon sends them. services: null leaves the field
 * out, as a daemon from before it does.
 *
 * @param  array<string, array{0: string, 1: string, 2?: bool, 3?: list<array<string, mixed>>|null}>  $packages
 */
function urCheck(Machine $machine, array $packages): void
{
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'package_updates', 'state' => 'succeeded', 'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'result' => ['manager' => 'apt', 'upgradable' => [], 'security' => [], 'reboot_required' => false, 'applied' => false, 'held' => [],
            'packages' => collect($packages)->map(fn (array $p, string $name) => array_filter([
                'name' => $name, 'installed' => $p[0], 'candidate' => $p[1], 'security' => $p[2] ?? false, 'arch' => 'amd64',
                'services' => $p[3] ?? null,
            ], fn ($v) => $v !== null))->values()->all()],
        'finished_at' => now(),
    ]);
    PackageUpdates::ingest($job);
}

/** A machine with a PostgreSQL update waiting, and nginx and curl, as a new daemon reports them. */
function urPostgresMachine(Workspace $workspace, array $attributes = []): Machine
{
    $machine = urMachine($workspace, 'db-1', $attributes);
    urCheck($machine, [
        'postgresql-16' => ['16.4-1', '16.6-1', true, [['unit' => 'postgresql@16-main.service', 'running' => true, 'via' => 'program']]],
        'postgresql-common' => ['262', '263', false, [
            ['unit' => 'postgresql.service', 'running' => true, 'via' => 'unit'],
            ['unit' => 'postgresql@16-main.service', 'running' => true, 'via' => 'unit'],
        ]],
        'nginx' => ['1.24.0-2', '1.24.0-3', false, [['unit' => 'nginx.service', 'running' => true, 'via' => 'unit']]],
        'curl' => ['8.5.0-2', '8.5.0-3', false, []],
    ]);

    return $machine;
}

function urSent(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_ends_with($r->url(), '/commands'))
        ->map(fn ($r) => $r['command']['job'])->values()->all();
}

function urFinish(Machine $machine, string $jobId, array $result): void
{
    test()->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])
        ->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [[
            'v' => 1, 'kind' => 'job_update',
            'payload' => ['job_id' => $jobId, 'state' => 'succeeded', 'result' => $result],
        ]]])
        ->assertOk();
}

test('a machine with a PostgreSQL update waiting says postgresql.service will restart before anything is installed', function () {
    $workspace = urWorkspace();
    $machine = urPostgresMachine($workspace);

    expect(MachinePackageUpdate::query()->where('name', 'postgresql-common')->value('services'))
        ->toBe([['unit' => 'postgresql.service', 'running' => true, 'via' => 'unit'], ['unit' => 'postgresql@16-main.service', 'running' => true, 'via' => 'unit']]);

    $snapshot = test()->actingAs($workspace->owner)->getJson($workspace->url()."/machines/{$machine->id}/updates")->assertOk();
    $snapshot->assertJsonPath('restartsKnown', true)
        ->assertJsonPath('heldBack', [])
        ->assertJsonPath('scheduled', []);
    $restarts = collect($snapshot->json('mayRestart'))->keyBy('unit');
    expect($restarts->keys()->all())->toEqualCanonicalizing(['postgresql.service', 'postgresql@16-main.service', 'nginx.service'])
        ->and($restarts['postgresql.service'])->toMatchArray(['certain' => true, 'kind' => 'database', 'packages' => ['postgresql-common']])
        ->and($restarts['postgresql@16-main.service']['packages'])->toEqualCanonicalizing(['postgresql-16', 'postgresql-common'])
        ->and($restarts['nginx.service']['kind'])->toBeNull()
        ->and(collect($snapshot->json('packages'))->firstWhere('name', 'curl')['services'])->toBe([]);

    // The machine page has the same, so the Updates tab can say it without asking.
    test()->get($workspace->url()."/machines/{$machine->id}/system-updates")->assertOk()
        ->assertInertia(fn ($page) => $page->where('overview.updates.restartsKnown', true)
            ->where('overview.updates.mayRestart.0.unit', 'postgresql.service')
            ->etc());
});

test('install_updates tells an agent what may restart, and needs confirm_protected for a protected service', function () {
    $workspace = urWorkspace();
    $machine = urPostgresMachine($workspace, ['protected_services' => ['postgresql.service']]);
    $key = mcpKey($workspace);

    $refused = mcpCall($workspace, $key, 'install_updates', ['machine' => 'db-1', 'confirm' => 'db-1']);
    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain('postgresql@16-main.service')->toContain('confirm_protected')
        ->and(urSent())->toBe([]);

    $result = mcpCall($workspace, $key, 'install_updates', ['machine' => 'db-1', 'confirm' => 'db-1', 'packages' => ['nginx']]);
    expect($result['error'])->toBeFalse()
        ->and($result['data']['restartsKnown'])->toBeTrue()
        ->and(array_column($result['data']['mayRestart'], 'unit'))->toBe(['nginx.service']);
    DaemonJob::query()->update(['state' => 'succeeded']);

    $all = mcpCall($workspace, $key, 'install_updates', ['machine' => 'db-1', 'confirm' => 'db-1', 'confirm_protected' => true]);
    expect($all['error'])->toBeFalse()
        ->and(array_column($all['data']['mayRestart'], 'unit'))->toContain('postgresql.service');

    $waiting = mcpCall($workspace, $key, 'get_updates_result', ['machine' => 'db-1'])['data']['waiting'];
    expect($waiting['protected'])->toBe(['postgresql.service'])
        ->and(array_column($waiting['heldBack'], 'name'))->toBe(['postgresql-16', 'postgresql-common']);
});

test('an older daemon sends no restart list, and the panel says nothing about restarts as before', function () {
    $workspace = urWorkspace();
    $machine = urMachine($workspace, 'old-1', ['daemon_version' => 'v0.1.1-pre.26']);
    urCheck($machine, ['postgresql-16' => ['16.4-1', '16.6-1', true], 'curl' => ['8.5.0-2', '8.5.0-3']]);

    expect(MachinePackageUpdate::query()->where('machine_id', $machine->id)->pluck('services')->all())->toBe([null, null]);

    $machine->forceFill(['protected_services' => ['postgresql.service', 'postgresql@16-main.service']])->save();
    test()->actingAs($workspace->owner)->getJson($workspace->url()."/machines/{$machine->id}/updates")->assertOk()
        ->assertJsonPath('restartsKnown', false)
        ->assertJsonPath('mayRestart', [])
        ->assertJsonPath('heldBack', [])
        ->assertJsonPath('packages.0.services', null);

    // Nothing to hold back: installing works as it did, with no confirm.
    test()->postJson($workspace->url()."/machines/{$machine->id}/updates", ['security_only' => false])->assertAccepted();
    expect(urSent()[0])->toBe(['type' => 'package_updates', 'apply' => true, 'security_only' => false]);
});

test('updates can be set for a later time on one machine, wait, and can be cancelled', function () {
    $workspace = urWorkspace();
    $machine = urPostgresMachine($workspace);
    $at = now()->addDay()->startOfHour();
    $url = $workspace->url()."/machines/{$machine->id}/updates";

    test()->actingAs($workspace->owner)->postJson($url, ['security_only' => false, 'at' => now()->subHour()->toIso8601String()])
        ->assertUnprocessable()->assertJsonValidationErrors(['at' => 'future']);

    $created = test()->postJson($url, ['security_only' => false, 'packages' => ['nginx', 'curl'], 'at' => $at->toIso8601String()])->assertCreated();
    $created->assertJsonPath('rollout.state', 'pending')
        ->assertJsonPath('rollout.total', 1)
        ->assertJsonPath('mayRestart', ['nginx.service']);
    expect(urSent())->toBe([]);

    $rollout = PackageRollout::query()->sole();
    expect($rollout->scheduled_for->equalTo($at))->toBeTrue()
        ->and(array_column($rollout->packages, 'name'))->toBe(['nginx', 'curl'])
        ->and($rollout->targets()->sole()->machine_id)->toBe($machine->id);

    test()->getJson($url)->assertOk()
        ->assertJsonPath('scheduled.0.id', $rollout->id)
        ->assertJsonPath('scheduled.0.machines', 1)
        ->assertJsonPath('scheduled.0.scheduledFor', $at->toIso8601String());

    // Before it starts, the rollout says what it may restart there.
    test()->getJson($workspace->url()."/updates/rollouts/{$rollout->id}")->assertOk()
        ->assertJsonPath('rollout.machines.0.mayRestart', ['nginx.service']);

    app(PackageRollouts::class)->tick();
    expect(urSent())->toBe([]);

    test()->deleteJson($workspace->url()."/updates/rollouts/{$rollout->id}")->assertOk();
    expect($rollout->fresh()->state)->toBe('cancelled');
    test()->getJson($url)->assertJsonPath('scheduled', []);

    $this->travelTo($at->addMinute());
    app(PackageRollouts::class)->tick();
    expect(urSent())->toBe([]);

    // Security only, for later: the security updates by name.
    test()->postJson($url, ['security_only' => true, 'at' => now()->addHour()->toIso8601String()])->assertCreated();
    expect(PackageRollout::query()->latest('id')->first()->packages)->toBe([['name' => 'postgresql-16', 'version' => null]]);

    // Viewers can't.
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    test()->actingAs($viewer)->postJson($url, ['security_only' => false, 'at' => now()->addHour()->toIso8601String()])->assertForbidden();
});

test('a machine that protects postgresql.service installs its other updates on a scheduled run and leaves PostgreSQL waiting, with the reason', function () {
    $workspace = urWorkspace();
    $machine = urPostgresMachine($workspace, ['protected_services' => ['postgresql.service']]);
    $url = $workspace->url()."/machines/{$machine->id}/updates";
    $at = now()->addHours(3);

    $snapshot = test()->actingAs($workspace->owner)->getJson($url)->assertOk();
    $snapshot->assertJsonPath('protected', ['postgresql.service']);
    expect($snapshot->json('heldBack'))->toBe([
        ['name' => 'postgresql-16', 'security' => true, 'units' => ['postgresql@16-main.service']],
        ['name' => 'postgresql-common', 'security' => false, 'units' => ['postgresql.service', 'postgresql@16-main.service']],
    ]);

    test()->postJson($url, ['security_only' => false, 'at' => $at->toIso8601String()])->assertCreated()
        ->assertJsonPath('heldBack.0.name', 'postgresql-16')
        ->assertJsonPath('mayRestart', ['nginx.service']);

    $this->travelTo($at->addMinute());
    $machine->forceFill(['last_seen_at' => now()])->save();
    app(PackageRollouts::class)->tick();

    // Every update but PostgreSQL's, by name.
    $sent = urSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['type'])->toBe('package_install')
        ->and($sent[0]['packages'])->toEqualCanonicalizing(['nginx', 'curl']);

    $target = PackageRolloutMachine::query()->sole();
    expect(array_column($target->held_back, 'name'))->toBe(['postgresql-16', 'postgresql-common'])
        ->and($target->restarts)->toBe(['nginx.service']);

    urFinish($machine, $target->job_id, ['manager' => 'apt', 'applied' => true, 'reboot_required' => false, 'upgradable' => [], 'security' => []]);
    app(PackageRollouts::class)->tick();

    $target->refresh();
    expect($target->state)->toBe('done')
        ->and($target->outcome)->toBe('Installed. Held back: postgresql-16, because it may restart postgresql@16-main.service; postgresql-common, because it may restart postgresql.service and postgresql@16-main.service.');

    // The security fix still waits, still counts, and is still shown as held back.
    $machine->refresh();
    expect(MachinePackageUpdate::query()->where('machine_id', $machine->id)->orderBy('name')->pluck('name')->all())->toBe(['postgresql-16', 'postgresql-common'])
        ->and($machine->updates_count)->toBe(2)
        ->and($machine->security_updates_count)->toBe(1);
    test()->getJson($url)->assertJsonPath('heldBack.0.name', 'postgresql-16')->assertJsonPath('heldBack.0.security', true);

    // The finish names what it may have restarted and what it held back.
    $done = Activity::query()->where('action', 'updates.rollout_done')->sole();
    expect($done->meta)->toMatchArray(['restarted' => ['nginx.service'], 'held' => ['postgresql-16', 'postgresql-common']]);
});

test('a scheduled run where every update is held back installs nothing and says why', function () {
    $workspace = urWorkspace();
    $machine = urMachine($workspace, 'db-1', ['protected_services' => ['postgresql.service']]);
    urCheck($machine, ['postgresql-16' => ['16.4-1', '16.6-1', true, [['unit' => 'postgresql@16-main.service', 'running' => true, 'via' => 'program']]]]);

    test()->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$machine->id}/updates", ['security_only' => false, 'at' => now()->addHour()->toIso8601String()])->assertCreated();
    $this->travel(2)->hours();
    $machine->forceFill(['last_seen_at' => now()])->save();
    app(PackageRollouts::class)->tick();

    expect(urSent())->toBe([])
        ->and(PackageRolloutMachine::query()->sole()->only(['state', 'outcome']))->toBe([
            'state' => 'skipped',
            'outcome' => 'Held back: postgresql-16, because it may restart postgresql@16-main.service.',
        ])
        ->and(MachinePackageUpdate::query()->where('machine_id', $machine->id)->count())->toBe(1);
});

test('rollouts across machines leave out what each machine protects, from its policy too', function () {
    $workspace = urWorkspace();
    $db = urPostgresMachine($workspace);
    $web = urMachine($workspace, 'web-1');
    urCheck($web, ['nginx' => ['1.24.0-2', '1.24.0-3', false, [['unit' => 'nginx.service', 'running' => true, 'via' => 'unit']]]]);

    $policy = MachinePolicies::defaultFor($workspace);
    test()->actingAs($workspace->owner)->put($workspace->url()."/settings/machine-policies/{$policy->id}", [
        ...$policy->settings(), 'name' => $policy->name, 'protected_services' => ['postgresql', 'docker.service'],
    ])->assertSessionHasNoErrors();
    expect($policy->fresh()->protected_services)->toBe(['docker.service', 'postgresql.service']);

    $rollout = app(PackageRollouts::class)->create($workspace, $workspace->owner, ['all' => true, 'mode' => 'latest']);

    $sent = collect(urSent());
    expect($sent)->toHaveCount(2)
        ->and($sent->firstWhere('type', 'package_install')['packages'])->toEqualCanonicalizing(['nginx', 'curl'])
        ->and($sent->firstWhere('type', 'package_updates'))->toBe(['type' => 'package_updates', 'apply' => true, 'security_only' => false]);
    expect(PackageRollouts::detail($rollout)['machines'][0]['heldBack'][0]['name'])->toBe('postgresql-16');
});

test('installing a protected service’s update by hand needs a confirm that names it', function () {
    $workspace = urWorkspace();
    $machine = urPostgresMachine($workspace, ['protected_services' => ['postgresql.service']]);
    $url = $workspace->url()."/machines/{$machine->id}/updates";

    test()->actingAs($workspace->owner)->postJson($url, ['security_only' => false, 'packages' => ['postgresql-16']])
        ->assertStatus(409)
        ->assertJsonPath('error', 'This may restart postgresql@16-main.service, which this machine protects. Confirm to install it anyway.')
        ->assertJsonPath('heldBack.0.name', 'postgresql-16');
    expect(urSent())->toBe([]);

    // What doesn't touch a protected service needs nothing more.
    test()->postJson($url, ['security_only' => false, 'packages' => ['nginx']])->assertAccepted();
    DaemonJob::query()->update(['state' => 'succeeded']);

    test()->postJson($url, ['security_only' => false, 'packages' => ['postgresql-16'], 'confirm_protected' => true])->assertAccepted();
    expect(urSent()[1])->toBe(['type' => 'package_install', 'packages' => ['postgresql-16']])
        ->and(Activity::query()->where('action', 'machine.update')->latest('id')->first()->meta)->toMatchArray(['protected' => ['postgresql@16-main.service']]);
});

test('the services a machine protects are set on the machine, cleaned, and only by those who manage machines', function () {
    $workspace = urWorkspace();
    $machine = urPostgresMachine($workspace);
    $url = $workspace->url()."/machines/{$machine->id}/updates/protected";

    test()->actingAs($workspace->owner)->putJson($url, ['services' => ['-x.service']])->assertUnprocessable();
    test()->putJson($url, ['services' => ['postgresql', 'docker.service', 'postgresql.service']])->assertOk()
        ->assertJsonPath('protected', ['docker.service', 'postgresql.service'])
        ->assertJsonPath('heldBack.0.name', 'postgresql-16');
    expect($machine->fresh()->protected_services)->toBe(['docker.service', 'postgresql.service'])
        ->and(Activity::query()->where('action', 'machine.protect_services')->exists())->toBeTrue();

    test()->putJson($url, ['services' => []])->assertOk()->assertJsonPath('protected', []);
    expect($machine->fresh()->protected_services)->toBeNull();

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    test()->actingAs($viewer)->putJson($url, ['services' => ['nginx.service']])->assertForbidden();
});
