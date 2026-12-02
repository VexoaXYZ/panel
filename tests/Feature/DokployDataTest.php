<?php

use App\Enums\Plan;
use App\Enums\WorkspacePermission;
use App\Mcp\Scopes;
use App\Mcp\Tools\Import\CopyImportData;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCustomRole;
use App\Support\Activity\ActivityLine;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\Imports;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A machine running Dokploy's Postgres, MySQL and Redis containers, and an
 * import whose databases have moved next to them.
 *
 * @return array{0: Workspace, 1: Machine, 2: Import}
 */
function dokployCopyImport(bool $managed = false): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'old-box']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53',
        'facts' => ['docker_version' => '28.5.0', 'interfaces' => [['name' => 'docker0', 'addresses' => ['172.17.0.1/16']]]],
        'inventory' => ['services' => [
            // Swarm keeps a task that exited before the running one.
            ['key' => 'docker:pg0', 'name' => 'shop-db-k2j8x1.1.old999', 'manager' => 'docker', 'status' => 'exited', 'details' => []],
            ['key' => 'docker:pg1', 'name' => 'shop-db-k2j8x1.1.abc123', 'manager' => 'docker', 'status' => 'running', 'details' => $managed ? ['managed' => 'true'] : []],
            ['key' => 'docker:my1', 'name' => 'blog-db-q9w8e7.1.def456', 'manager' => 'docker', 'details' => []],
        ]],
    ])->save();

    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'prj', 'name' => 'Shop'],
        'environments' => [['environmentId' => 'env', 'name' => 'production']],
        'services' => [
            ['kind' => 'postgres', 'postgresId' => 'pg', 'environmentId' => 'env', 'name' => 'shop-db', 'appName' => 'shop-db-k2j8x1', 'databaseName' => 'shop', 'databaseUser' => 'shop', 'databasePassword' => 'pg-secret'],
            ['kind' => 'mysql', 'mysqlId' => 'my', 'environmentId' => 'env', 'name' => 'blog-db', 'appName' => 'blog-db-q9w8e7', 'databaseName' => 'blog', 'databaseUser' => 'blog', 'databasePassword' => 'my-secret', 'databaseRootPassword' => 'root-secret'],
            ['kind' => 'redis', 'redisId' => 'rd', 'environmentId' => 'env', 'name' => 'cache', 'appName' => 'cache-z1', 'databasePassword' => 'rd-secret'],
            ['kind' => 'mariadb', 'mariadbId' => 'gone', 'environmentId' => 'env', 'name' => 'old-db', 'appName' => 'old-db-x0', 'databaseName' => 'old', 'databaseRootPassword' => 'x'],
        ],
    ]]);
    $import = Import::query()->forceCreate([
        'workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id,
        'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot,
    ]);
    foreach (['postgres:pg' => ['shop-db', 5433], 'mysql:my' => ['blog-db', 3306], 'redis:rd' => ['cache', 6379], 'mariadb:gone' => ['old-db', 3307]] as $key => [$service, $port]) {
        $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => $service,
            'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => $service, 'port' => $port]]]);
        ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => $key, 'service' => $service, 'state' => ImportItem::DONE, 'daemon_job_id' => $job->id]);
    }

    return [$workspace, $machine, $import];
}

/** @return list<array<string, mixed>> the jobs sent to the gateway, in order */
function dokployCopyJobsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (GatewayRequest $request) => json_decode($request->body(), true)['command']['job'] ?? null)
        ->filter()->values()->all();
}

function finishCopyJob(string $id, string $state, array $result = [], array $log = []): DaemonJob
{
    $job = DaemonJob::query()->findOrFail($id);
    $job->forceFill(['state' => $state, 'finished_at' => now(), 'result' => $result, 'log' => $log])->save();
    app(DokployData::class)->jobFinished($job);

    return $job;
}

test('copying adopts Dokploy’s database container, then copies into the moved one and checks the rows', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $owner = $workspace->owner;

    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/data")->assertSessionHasNoErrors();

    // Dokploy's containers aren't ServerOS's yet: they're adopted first, which changes nothing about them.
    expect(collect(dokployCopyJobsSent())->map(fn ($j) => [$j['type'], $j['service']])->all())->toBe([['adopt', 'docker:pg1'], ['adopt', 'docker:my1']]);
    $moves = Imports::moves($import);
    expect($moves['postgres:pg']['data']['state'])->toBe('adopting')
        ->and($moves['redis:rd']['data'])->toMatchArray(['state' => 'skipped', 'note' => 'Redis starts empty: it’s a cache. Copy it yourself if it holds more.'])
        ->and($moves['mariadb:gone']['data'])->toMatchArray(['state' => 'failed', 'note' => 'Dokploy’s old-db isn’t running on old-box, so there’s nothing to copy from.']);

    // Once adopted, the copy runs in Dokploy's container, with both logins as settings, not in the command.
    finishCopyJob(ImportItem::query()->where('key', 'postgres:pg')->value('data_job_id'), 'succeeded');
    $exec = collect(dokployCopyJobsSent())->last();
    expect($exec)->toMatchArray(['type' => 'service_exec', 'service' => 'docker:pg1', 'timeout_secs' => 3600])
        ->and($exec['env'])->toBe([
            'TARGET_HOST' => '172.17.0.1', 'TARGET_PORT' => '5433',
            'SOURCE_USER' => 'shop', 'SOURCE_PASSWORD' => 'pg-secret', 'SOURCE_DB' => 'shop',
            'TARGET_USER' => 'shop', 'TARGET_PASSWORD' => 'pg-secret', 'TARGET_DB' => 'shop',
        ])
        ->and($exec['command'])->toContain('pg_dump')->not->toContain('pg-secret')
        ->and(Imports::moves($import)['postgres:pg']['data']['state'])->toBe('copying');

    finishCopyJob(ImportItem::query()->where('key', 'postgres:pg')->value('data_job_id'), 'succeeded', ['exit_code' => 0], ['$ sh', 'Rows match in 3 tables.']);
    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'copied', 'note' => 'Rows match in 3 tables.'])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.data')->sole()))->toContain('copied the data of shop-db from Dokploy (Rows match in 3 tables.)');

    // A copy whose rows don't match fails, saying which.
    finishCopyJob(ImportItem::query()->where('key', 'mysql:my')->value('data_job_id'), 'succeeded');
    finishCopyJob(ImportItem::query()->where('key', 'mysql:my')->value('data_job_id'), 'succeeded', ['exit_code' => 3], ['The row counts differ. In Dokploy:', 'posts 2', 'In ServerOS:', 'posts 1']);
    expect(Imports::moves($import)['mysql:my']['data'])->toMatchArray(['state' => 'failed', 'note' => "The row counts differ. In Dokploy:\nposts 2\nIn ServerOS:\nposts 1"]);

    expect(ActivityLine::sentence(Activity::query()->where('action', 'import.copy')->sole()))->toContain("{$owner->name} started copying the databases’ data from https://dokploy.example.com");
});

test('a container ServerOS already manages copies straight away, and copying again replaces the data', function () {
    [$workspace, , $import] = dokployCopyImport(managed: true);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data");
    expect(collect(dokployCopyJobsSent())->map(fn ($j) => [$j['type'], $j['service']])->all())->toBe([['service_exec', 'docker:pg1'], ['adopt', 'docker:my1']]);
    finishCopyJob(ImportItem::query()->where('key', 'postgres:pg')->value('data_job_id'), 'succeeded', ['exit_code' => 0], ['Rows match in 3 tables.']);

    // While one copy runs, another isn't started for it.
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data");
    expect(collect(dokployCopyJobsSent())->map(fn ($j) => [$j['type'], $j['service']])->all())->toBe([['service_exec', 'docker:pg1']]);
});

test('an older daemon is told to update before copying, and a copy already claimed isn’t started twice', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.30'])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'old-box’s daemon is too old to copy data. It updates itself, or run “sudo serverosd update” on the machine.']);
    expect(dokployCopyJobsSent())->toBe([]);

    $machine->forceFill(['daemon_version' => '0.1.1-pre.53'])->save();
    // Another request claimed Postgres a moment ago.
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copying']);
    app(DokployData::class)->start($import->fresh(), $workspace->owner);
    expect(collect(dokployCopyJobsSent())->pluck('service')->all())->toBe(['docker:my1']);
});

test('a copy whose job ended without word can be started again, but not one that may still run', function () {
    [$workspace, $machine, $import] = dokployCopyImport(managed: true);
    $job = fn (string $state, $at) => DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:pg1', 'state' => $state, 'created_at' => $at, 'updated_at' => $at, 'command' => ['job' => ['type' => 'service_exec']]]);
    $copying = fn (DaemonJob $j) => ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copying', 'data_job_id' => $j->id]);
    $sent = fn () => collect(dokployCopyJobsSent())->where('type', 'service_exec')->pluck('service')->all();
    $data = app(DokployData::class);

    // Still running on the machine: left alone.
    $copying($job('running', now()));
    $data->start($import->fresh(), $workspace->owner);
    expect($sent())->toBe([]);

    // The panel stopped waiting a moment ago: the copy may still be running there.
    $copying($job('cancelled', now()));
    $data->start($import->fresh(), $workspace->owner);
    expect($sent())->toBe([]);

    // Its job finished, but the item never heard: it's copied again.
    $copying($job('failed', now()));
    $data->start($import->fresh(), $workspace->owner);
    expect($sent())->toBe(['docker:pg1']);
});

test('Copy data says so when nothing started, and the MCP tool is marked destructive', function () {
    [$workspace, , $import] = dokployCopyImport();
    ImportItem::query()->whereIn('key', ['postgres:pg', 'mysql:my', 'mariadb:gone'])->update(['state' => ImportItem::FAILED]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'No copy started. Each database’s row says why.']);
    expect(Imports::moves($import)['redis:rd']['data']['state'])->toBe('skipped')
        ->and(Activity::query()->where('action', 'import.copy')->count())->toBe(0)
        ->and(app(CopyImportData::class)->definition()['annotations']['destructiveHint'] ?? null)->toBeTrue();
});

test('copying needs an admin and something moved', function () {
    [$workspace, , $import] = dokployCopyImport();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)->post($workspace->url()."/imports/{$import->id}/data")->assertForbidden();
    ImportItem::query()->update(['state' => ImportItem::FAILED]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")->assertSessionHasErrors('import');
    expect(dokployCopyJobsSent())->toBe([]);
});

test('copying takes what managing machines does, as well as settings', function () {
    [$workspace, , $import] = dokployCopyImport();
    $workspace->forceFill(['plan' => Plan::Business, 'trial_ends_at' => null])->save();
    $role = WorkspaceCustomRole::query()->forceCreate(['workspace_id' => $workspace->id, 'name' => 'Settings only', 'permissions' => [WorkspacePermission::ManageSettings->value]]);
    $sam = User::factory()->create();
    $workspace->members()->attach($sam, ['role' => 'member', 'custom_role_id' => $role->id]);
    expect($workspace->fresh()->allows($sam, WorkspacePermission::ManageSettings))->toBeTrue();

    $this->actingAs($sam)->post($workspace->url()."/imports/{$import->id}/data")->assertForbidden();
    expect(dokployCopyJobsSent())->toBe([]);
});

test('nothing is copied on a machine moved to another workspace, or one that’s offline', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'old-box isn’t in this workspace any more. Choose another machine to move it to.']);

    $machine->forceFill(['workspace_id' => $workspace->id, 'last_seen_at' => now()->subHour()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")->assertSessionHasErrors('import');
    expect(dokployCopyJobsSent())->toBe([])
        ->and(ImportItem::query()->whereNotNull('data_state')->count())->toBe(0);
});

test('an agent copies data only with a key that may run commands', function () {
    [$workspace, , $import] = dokployCopyImport();

    $writeOnly = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]), 'copy_import_data', ['import' => $import->id]);
    expect($writeOnly['error'])->toBeTrue()
        ->and($writeOnly['text'])->toContain('can’t run commands')
        ->and(dokployCopyJobsSent())->toBe([]);

    $commands = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]), 'copy_import_data', ['import' => $import->id]);
    expect($commands['error'])->toBeFalse()
        ->and(collect(dokployCopyJobsSent())->pluck('type')->all())->toBe(['adopt', 'adopt']);
});

test('a copy stuck adopting or copying is settled from its job', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $job = fn (string $state, array $result = [], array $log = []) => DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id,
        'kind' => 'service_exec', 'service' => 'docker:pg1', 'state' => $state, 'result' => $result, 'log' => $log, 'command' => ['job' => ['type' => 'service_exec']]]);
    // Postgres's copy finished without word reaching it; MySQL's adopt never went out; MariaDB's copy is still running.
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copying', 'data_job_id' => $job('succeeded', ['exit_code' => 0], ['Rows match in 2 tables.'])->id]);
    ImportItem::query()->where('key', 'mysql:my')->update(['data_state' => 'adopting', 'data_job_id' => null]);
    ImportItem::query()->where('key', 'mariadb:gone')->update(['data_state' => 'copying', 'data_job_id' => $job('running')->id]);
    ImportItem::query()->update(['updated_at' => now()->subMinutes(20)]);

    $this->artisan('imports:tidy')->assertSuccessful();

    $moves = Imports::moves($import);
    expect($moves['postgres:pg']['data'])->toMatchArray(['state' => 'copied', 'note' => 'Rows match in 2 tables.'])
        ->and($moves['mysql:my']['data'])->toMatchArray(['state' => 'failed', 'note' => 'The copy didn’t start. Copy the data again.'])
        ->and($moves['mariadb:gone']['data']['state'])->toBe('copying');
});

test('a MySQL database whose name would break out of its quotes isn’t copied', function () {
    [$workspace, , $import] = dokployCopyImport();
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['kind'] === 'mysql') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['database']['name'] = 'blog`; drop database mysql; -- ';
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data");
    finishCopyJob(ImportItem::query()->where('key', 'mysql:my')->value('data_job_id'), 'succeeded');

    expect(Imports::moves($import)['mysql:my']['data'])->toMatchArray(['state' => 'failed', 'note' => 'ServerOS can’t copy a database whose name has a backtick in it.'])
        ->and(collect(dokployCopyJobsSent())->where('type', 'service_exec')->pluck('service')->all())->toBe([]);
});

test('the copy scripts are valid shell and keep logins out of the command', function (string $kind) {
    $script = DokployData::command($kind);
    $file = tempnam(sys_get_temp_dir(), 'copy');
    file_put_contents($file, $script);
    exec('sh -n '.escapeshellarg($file).' 2>&1', $out, $code);
    unlink($file);

    expect($code)->toBe(0, implode("\n", $out))
        ->and($script)->toContain('Rows match in')->toContain('exit 3')
        ->and($script)->not->toContain('cmp ')->not->toContain('diff ');
})->with(['postgres', 'mysql', 'mariadb', 'mongo']);
