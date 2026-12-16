<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\Tools\BackupTools;
use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\McpToolCall;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request as StorageRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const DEST_ACCESS = 'AKIAEXAMPLE0007XYZ';
const DEST_SECRET = 'not-a-real-secret-0123456789';

beforeEach(fn () => config()->set('mcp.groups', [BackupTools::class]));

/**
 * A panel whose gateway queues work, and whose storage answers with $storage
 * (a 200 by default). No request leaves the test.
 *
 * @return array{0: Workspace, 1: Machine, 2: string}
 */
function destToolSetup(?object $storage = null): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        '*' => $storage ?? Http::response('', 200),
    ]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return [str_contains($host, 'internal') ? '10.0.0.5' : '52.95.150.10'];
        }
    });

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);

    return [$workspace, destToolMachine($workspace, 'game-box'), mcpKey($workspace)];
}

function destToolMachine(Workspace $workspace, string $name, bool $online = true): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => '203.0.113.'.random_int(2, 250)]);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => $online ? now() : now()->subHour(), 'inventory' => ['services' => []]])->save();

    return $machine;
}

function destToolBucket(Workspace $workspace, string $name = 'R2'): BackupDestination
{
    $destination = new BackupDestination(['name' => $name, 'type' => 's3', 'settings' => [
        'endpoint' => 'acc.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => 'worlds',
        'access_key' => DEST_ACCESS, 'secret_key' => DEST_SECRET, 'path_style' => true, 'prefix' => 'serveros',
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->save();

    return $destination;
}

function destToolReceiver(Workspace $workspace, Machine $machine, string $status = 'ready'): BackupDestination
{
    $destination = new BackupDestination(['name' => 'Vault', 'type' => 'machine', 'machine_id' => $machine->id]);
    $destination->workspace_id = $workspace->id;
    $destination->forceFill(['public_key' => 'ssh-ed25519 AAAAvault', 'status' => $status])->save();

    return $destination;
}

/** @return array<string, mixed> */
function destToolS3Fields(array $overrides = []): array
{
    return [
        'type' => 's3', 'name' => 'Worlds', 'endpoint' => 'https://s3.eu-west-2.amazonaws.com/', 'region' => 'eu-west-2',
        'bucket' => 'my-worlds', 'access_key' => DEST_ACCESS, 'secret_key' => DEST_SECRET, 'prefix' => '/serveros/', ...$overrides,
    ];
}

function destToolViewer(Workspace $workspace, string $audience = McpToken::WORKSPACE): string
{
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    return McpToken::issueKey($workspace, $viewer, 'Viewer key', Scopes::ALL, $audience)[1];
}

function destToolPuts(): int
{
    return collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'PUT')->count();
}

function destApi(string $method, string $path, string $key, array $body = []): TestResponse
{
    return test()->withHeader('Authorization', "Bearer {$key}")->json($method, "/api/v1/{$path}", $body);
}

function expectNoSecrets(string $text): void
{
    expect($text)->not->toContain(DEST_SECRET)->not->toContain(DEST_ACCESS);
}

test('add_backup_destination adds a bucket once a test upload works, and never shows or logs its keys', function () {
    [$workspace, , $key] = destToolSetup();

    $result = mcpCall($workspace, $key, 'add_backup_destination', destToolS3Fields(['type' => null]));

    expect($result['error'])->toBeFalse()
        ->and($result['data']['destination'])->toMatchArray([
            'name' => 'Worlds', 'type' => 's3', 'where' => 's3://my-worlds/serveros', 'status' => 'ready', 'accessKey' => '…7XYZ', 'machines' => [],
        ])
        ->and($result['data']['note'])->toContain('A test upload went through');
    expectNoSecrets($result['text']);

    $destination = BackupDestination::query()->sole();
    expect($destination->workspace_id)->toBe($workspace->id)
        ->and($destination->settings)->toMatchArray(['endpoint' => 's3.eu-west-2.amazonaws.com', 'prefix' => 'serveros', 'secret_key' => DEST_SECRET, 'path_style' => false])
        ->and($destination->getRawOriginal('settings'))->not->toContain(DEST_SECRET);
    Http::assertSent(fn (StorageRequest $r) => $r->method() === 'PUT'
        && $r->url() === 'https://my-worlds.s3.eu-west-2.amazonaws.com/serveros/.serveros-check'
        && str_starts_with($r->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential='.DEST_ACCESS.'/'));

    $activity = Activity::query()->where('action', 'backup_destination.add')->sole();
    expect($activity->subject)->toBe('Worlds')
        ->and($activity->meta)->toMatchArray(['type' => 's3', 'via' => 'mcp']);

    $call = McpToolCall::query()->where('tool', 'add_backup_destination')->sole();
    expect($call->arguments)->toMatchArray(['access_key' => '[hidden]', 'secret_key' => '[hidden]', 'bucket' => 'my-worlds']);
    expectNoSecrets(McpToolCall::query()->get()->toJson().Activity::query()->get()->toJson());
});

test('add_backup_destination checks a bucket’s fields as the Backups page does', function () {
    [$workspace, , $key] = destToolSetup();
    $add = fn (array $overrides) => mcpCall($workspace, $key, 'add_backup_destination', destToolS3Fields($overrides));

    expect($add(['secret_key' => null])['text'])->toContain('Invalid arguments')->toContain('secret key')
        ->and($add(['endpoint' => 'not a host'])['text'])->toContain('Use the storage endpoint\'s host')
        ->and($add(['bucket' => 'No_Caps'])['text'])->toContain('Invalid arguments')->toContain('bucket')
        ->and($add(['prefix' => 'a b'])['text'])->toContain('Invalid arguments')->toContain('prefix')
        ->and($add(['name' => str_repeat('x', 61)])['text'])->toContain('Invalid arguments')->toContain('name')
        ->and($add(['type' => 'ftp'])['text'])->toContain('Invalid arguments')->toContain('type')
        ->and($add(['endpoint' => 'minio.internal.example:9000'])['text'])->toContain("Couldn't reach minio.internal.example:9000, or it points into a private network.")->not->toContain('Invalid arguments');

    expect(BackupDestination::query()->count())->toBe(0)
        ->and(destToolPuts())->toBe(0)
        ->and(Activity::query()->where('action', 'backup_destination.add')->count())->toBe(0);
});

test('a bucket that turns the keys down is not added, and the answer says why', function () {
    [$workspace, , $key] = destToolSetup(Http::response('<Error><Code>SignatureDoesNotMatch</Code></Error>', 403));

    $result = mcpCall($workspace, $key, 'add_backup_destination', destToolS3Fields());

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Those keys were turned down. Check the access key and secret.')->not->toContain('Invalid arguments')
        ->and(BackupDestination::query()->count())->toBe(0);
    expectNoSecrets($result['text']);
});

test('add_backup_destination sets another machine up to take backups, if it’s online', function () {
    [$workspace, , $key] = destToolSetup();
    $vault = destToolMachine($workspace, 'vault');
    destToolMachine($workspace, 'asleep', online: false);
    $theirs = destToolMachine(Workspace::factory()->create(), 'theirs');

    expect(mcpCall($workspace, $key, 'add_backup_destination', ['type' => 'machine', 'name' => 'Vault'])['text'])->toContain('Say which machine')
        ->and(mcpCall($workspace, $key, 'add_backup_destination', ['name' => 'Asleep', 'machine' => 'asleep'])['text'])->toContain('asleep is offline')
        ->and(mcpCall($workspace, $key, 'add_backup_destination', ['name' => 'Theirs', 'machine' => (string) $theirs->id])['text'])->toContain('No machine')
        ->and(BackupDestination::query()->count())->toBe(0);

    $result = mcpCall($workspace, $key, 'add_backup_destination', ['name' => ' Vault ', 'machine' => 'vault']);

    expect($result['error'])->toBeFalse()
        ->and($result['data']['destination'])->toMatchArray([
            'name' => 'Vault', 'type' => 'machine', 'status' => 'setting_up', 'accessKey' => null,
            'receivingMachine' => ['id' => $vault->id, 'name' => 'vault'],
        ]);
    $destination = BackupDestination::query()->sole();
    $job = DaemonJob::query()->where('kind', 'backup_receiver')->sole();
    expect($job->machine_id)->toBe($vault->id)
        ->and($job->command['job']['public_key'])->toBe($destination->public_key)
        ->and($result['text'])->not->toContain('PRIVATE KEY')->not->toContain((string) $destination->public_key)
        ->and(Activity::query()->where('action', 'backup_destination.add')->sole()->meta)->toMatchArray(['type' => 'machine', 'via' => 'mcp']);
});

test('check_backup_destination tries a test upload with the saved keys, and changes nothing', function () {
    [$workspace, , $key] = destToolSetup();
    $r2 = destToolBucket($workspace);
    $before = $r2->fresh()->updated_at;

    $result = mcpCall($workspace, $key, 'check_backup_destination', ['destination' => 'r2']);

    expect($result['error'])->toBeFalse()
        ->and($result['data'])->toMatchArray(['ok' => true, 'problem' => null, 'note' => 'R2 took a test upload.'])
        ->and($result['data']['destination'])->toMatchArray(['id' => $r2->id, 'accessKey' => '…7XYZ', 'status' => 'ready']);
    expectNoSecrets($result['text']);
    Http::assertSent(fn (StorageRequest $r) => $r->method() === 'PUT'
        && $r->url() === 'https://acc.r2.cloudflarestorage.com/worlds/serveros/.serveros-check'
        && str_starts_with($r->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential='.DEST_ACCESS.'/'));
    expect($r2->fresh()->updated_at->equalTo($before))->toBeTrue()
        ->and(Activity::query()->count())->toBe(0);
});

test('check_backup_destination says why a bucket turns the upload down', function () {
    [$workspace, , $key] = destToolSetup(Http::response('<Error><Code>NoSuchBucket</Code></Error>', 404));
    $r2 = destToolBucket($workspace);

    $result = mcpCall($workspace, $key, 'check_backup_destination', ['destination' => (string) $r2->id]);

    expect($result['error'])->toBeFalse()
        ->and($result['data'])->toMatchArray(['ok' => false, 'problem' => "There's no bucket called worlds there."])
        ->and($result['data']['note'])->toContain('Backups can’t go to R2 right now')
        ->and($r2->fresh()->status)->toBe('ready');
});

test('check_backup_destination never names the endpoint, as the list doesn’t', function () {
    [$workspace, , $key] = destToolSetup();
    $r2 = destToolBucket($workspace);
    $r2->forceFill(['settings' => [...$r2->settings, 'endpoint' => 'minio.internal.example:9000']])->save();

    $result = mcpCall($workspace, $key, 'check_backup_destination', ['destination' => 'R2']);

    expect($result['data'])->toMatchArray(['ok' => false, 'problem' => "Couldn't reach the storage endpoint, or it points into a private network."])
        ->and($result['text'])->not->toContain('minio.internal')
        ->and(destApi('POST', "backups/destinations/{$r2->id}/check", McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API)[1])->json('data.problem'))->toBe("Couldn't reach the storage endpoint, or it points into a private network.");
});

test('check_backup_destination looks at a machine’s set up and whether it’s online', function () {
    [$workspace, , $key] = destToolSetup();
    $vault = destToolMachine($workspace, 'vault');
    $receiver = destToolReceiver($workspace, $vault, 'setting_up');
    $check = fn () => mcpCall($workspace, $key, 'check_backup_destination', ['destination' => 'Vault'])['data'];

    expect($check())->toMatchArray(['ok' => false, 'problem' => 'vault is still being set up to take backups.']);

    $receiver->forceFill(['status' => 'failed', 'status_message' => 'Port 22 is closed.'])->save();
    expect($check())->toMatchArray(['ok' => false, 'problem' => 'Port 22 is closed.']);

    $receiver->forceFill(['status' => 'ready', 'status_message' => null])->save();
    expect($check())->toMatchArray(['ok' => true, 'problem' => null, 'note' => 'Vault is set up and online.']);

    $vault->forceFill(['last_seen_at' => now()->subHour()])->save();
    expect($check()['problem'])->toContain('vault is offline')
        ->and(destToolPuts())->toBe(0);
});

test('checks and adds share one limit per person with the Backups page: 20 a minute in all', function () {
    [$workspace, , $key] = destToolSetup();
    $r2 = destToolBucket($workspace);
    foreach (range(1, 18) as $_) {
        RateLimiter::hit("backup-destinations:{$workspace->id}:{$workspace->owner->id}", 60);
    }

    $this->actingAs($workspace->owner)->put($workspace->url()."/backup-destinations/{$r2->id}", [...destToolS3Fields(['name' => 'R2']), 'secret_key' => ''])->assertSessionHasNoErrors();
    expect(mcpCall($workspace, $key, 'check_backup_destination', ['destination' => 'R2'])['data']['ok'])->toBeTrue()
        ->and(destToolPuts())->toBe(2)
        ->and(mcpCall($workspace, $key, 'check_backup_destination', ['destination' => 'R2'])['text'])->toContain('That’s a lot of checks in a minute.')
        ->and(mcpCall($workspace, $key, 'add_backup_destination', destToolS3Fields())['text'])->toContain('That’s a lot of destinations added in a minute.');
    $this->actingAs($workspace->owner)->post($workspace->url().'/backup-destinations', destToolS3Fields())->assertStatus(429);

    expect(destToolPuts())->toBe(2)
        ->and(BackupDestination::query()->count())->toBe(1);
});

test('remove_backup_destination needs the name typed back, and turns off the schedules that used it', function () {
    [$workspace, $machine, $key] = destToolSetup();
    $r2 = destToolBucket($workspace);
    $machine->forceFill(['backup_destination_id' => $r2->id, 'backup_schedule' => 'daily'])->save();

    expect(mcpCall($workspace, $key, 'remove_backup_destination', ['destination' => 'R2'])['text'])->toContain('This can’t be undone')
        ->and(mcpCall($workspace, $key, 'remove_backup_destination', ['destination' => 'R2', 'confirm' => 'r2'])['text'])->toContain('confirm doesn’t match')
        ->and(BackupDestination::query()->count())->toBe(1);

    $result = mcpCall($workspace, $key, 'remove_backup_destination', ['destination' => 'R2', 'confirm' => 'R2']);

    expect($result['error'])->toBeFalse()
        ->and($result['data']['removed'])->toBe(['id' => $r2->id, 'name' => 'R2', 'type' => 's3', 'where' => 's3://worlds/serveros'])
        ->and($result['data']['machinesStopped'])->toBe(['game-box'])
        ->and(BackupDestination::query()->count())->toBe(0)
        ->and($machine->fresh()->only(['backup_destination_id', 'backup_schedule']))->toBe(['backup_destination_id' => null, 'backup_schedule' => 'off'])
        ->and(Activity::query()->where('action', 'backup_destination.remove')->sole()->meta)->toMatchArray(['via' => 'mcp']);
    expectNoSecrets($result['text']);
});

test('removing a machine destination stops its key working there', function () {
    [$workspace, , $key] = destToolSetup();
    $vault = destToolMachine($workspace, 'vault');
    destToolReceiver($workspace, $vault);

    mcpCall($workspace, $key, 'remove_backup_destination', ['destination' => 'Vault', 'confirm' => 'Vault']);

    $job = DaemonJob::query()->where('kind', 'backup_receiver')->sole();
    expect(BackupDestination::query()->count())->toBe(0)
        ->and($job->machine_id)->toBe($vault->id)
        ->and($job->command['job'])->toMatchArray(['public_key' => '', 'public_keys' => []]);
});

test('destination tools need a role that manages machines, a connection that may change things, and stay in the workspace', function () {
    [$workspace, , $key] = destToolSetup();
    $r2 = destToolBucket($workspace);
    $theirs = destToolBucket(Workspace::factory()->create(), 'Theirs');
    $viewer = destToolViewer($workspace);
    $readOnly = mcpKey($workspace, scopes: [Scopes::READ]);

    foreach ([$viewer, $readOnly] as $refused) {
        expect(mcpCall($workspace, $refused, 'add_backup_destination', destToolS3Fields())['text'])->toMatch('/doesn’t allow that|read-only/')
            ->and(mcpCall($workspace, $refused, 'check_backup_destination', ['destination' => 'R2'])['text'])->toMatch('/doesn’t allow that|read-only/')
            ->and(mcpCall($workspace, $refused, 'remove_backup_destination', ['destination' => 'R2', 'confirm' => 'R2'])['text'])->toMatch('/doesn’t allow that|read-only/');
    }
    expect(mcpCall($workspace, $viewer, 'check_backup_destination', ['destination' => 'R2'])['text'])->toContain('doesn’t allow that')
        ->and(mcpCall($workspace, $readOnly, 'check_backup_destination', ['destination' => 'R2'])['text'])->toContain('read-only')
        ->and(mcpCall($workspace, $key, 'check_backup_destination', ['destination' => (string) $theirs->id])['text'])->toContain('No backup destination')
        ->and(mcpCall($workspace, $key, 'remove_backup_destination', ['destination' => (string) $theirs->id, 'confirm' => 'Theirs'])['text'])->toContain('No backup destination');

    expect(BackupDestination::query()->pluck('name')->sort()->values()->all())->toBe(['R2', 'Theirs'])
        ->and($r2->fresh())->not->toBeNull()
        ->and(destToolPuts())->toBe(0);
});

test('the API adds, lists, checks and removes destinations, and never echoes or logs the secret', function () {
    [$workspace] = destToolSetup();
    [, $key] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);

    $added = destApi('POST', 'backups/destinations', $key, destToolS3Fields(['path_style' => 'false']))->assertOk();
    $id = $added->json('data.destination.id');
    expect($added->json('data.destination'))->toMatchArray(['name' => 'Worlds', 'type' => 's3', 'accessKey' => '…7XYZ']);
    expectNoSecrets($added->getContent());

    $listed = destApi('GET', 'backups/destinations', $key)->assertOk()->assertJsonPath('data.destinations.0.id', $id);
    expectNoSecrets($listed->getContent());

    destApi('POST', "backups/destinations/{$id}/check", $key)->assertOk()->assertJsonPath('data.ok', true);

    destApi('POST', 'backups/destinations', $key, destToolS3Fields(['bucket' => 'X']))->assertStatus(422)->assertJsonPath('error.type', 'invalid_arguments');
    destApi('POST', 'backups/destinations', $key, destToolS3Fields(['endpoint' => 'minio.internal.example']))->assertStatus(422)->assertJsonPath('error.type', 'unprocessable');
    destApi('DELETE', "backups/destinations/{$id}", $key)->assertStatus(422)->assertJsonPath('error.type', 'unprocessable');
    // A name or id that isn't there is a 422 with the names there are, as for machines.
    destApi('DELETE', 'backups/destinations/999999', $key, ['confirm' => 'Worlds'])->assertStatus(422)
        ->assertJsonPath('error.type', 'unprocessable')->assertJsonPath('error.message', fn (string $m) => str_contains($m, 'No backup destination “999999”') && str_contains($m, 'There are: Worlds.'));
    destApi('POST', 'machines/999999/backups', $key)->assertStatus(422)->assertJsonPath('error.type', 'unprocessable');

    $viewer = destToolViewer($workspace, McpToken::API);
    destApi('POST', 'backups/destinations', $viewer, destToolS3Fields(['name' => 'Nope']))->assertForbidden()->assertJsonPath('error.type', 'forbidden');
    destApi('POST', "backups/destinations/{$id}/check", $viewer)->assertForbidden();
    destApi('DELETE', "backups/destinations/{$id}", $viewer, ['confirm' => 'Worlds'])->assertForbidden();
    destApi('GET', 'backups/destinations', $viewer)->assertOk();

    destApi('DELETE', "backups/destinations/{$id}", $key, ['confirm' => 'Worlds'])->assertOk()->assertJsonPath('data.removed.id', $id);

    expect(BackupDestination::query()->count())->toBe(0)
        ->and(Activity::query()->where('workspace_id', $workspace->id)->get()->pluck('meta.via')->unique()->values()->all())->toBe(['api'])
        ->and(McpToolCall::query()->where('via', 'api')->where('tool', 'add_backup_destination')->count())->toBe(4);
    expectNoSecrets(McpToolCall::query()->get()->toJson());
});

test('the API refuses a secret in the query string, where access logs would keep it', function () {
    [$workspace] = destToolSetup();
    [, $key] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $fields = destToolS3Fields();

    foreach (['secret_key', 'access_key'] as $field) {
        $query = http_build_query([$field => $fields[$field]]);
        $body = array_diff_key($fields, [$field => true]);
        destApi('POST', "backups/destinations?{$query}", $key, $body)->assertStatus(400)
            ->assertJsonPath('error.type', 'secret_in_query')
            ->assertJsonPath('error.message', "Send {$field} in the JSON body, not the query string: query strings end up in access logs.");
    }

    // The generic tool route doesn't read the query, but turns a secret there down the same way.
    destApi('POST', 'tools/add_backup_destination?secret_key='.DEST_SECRET, $key, $fields)->assertStatus(400)
        ->assertJsonPath('error.type', 'secret_in_query')
        ->assertJsonPath('error.message', 'Send secret_key in the JSON body, not the query string: query strings end up in access logs.');

    foreach (['x[secret_key]', 'x[y][0][access_key]'] as $nested) {
        destApi('POST', 'backups/destinations?'.$nested.'='.DEST_SECRET, $key, $fields)->assertStatus(400)
            ->assertJsonPath('error.type', 'secret_in_query')
            ->assertJsonPath('error.message', "Send {$nested} in the JSON body, not the query string: query strings end up in access logs.");
    }

    expect(BackupDestination::query()->count())->toBe(0)
        ->and(destToolPuts())->toBe(0);
    expectNoSecrets(McpToolCall::query()->get()->toJson());

    destApi('POST', 'backups/destinations?name=Worlds', $key, array_diff_key($fields, ['name' => true]))->assertOk();
});

test('the OpenAPI spec lists the destination routes with their scopes', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->json();

    expect($spec['paths']['/backups/destinations']['post']['x-scope'])->toBe(Scopes::WRITE)
        ->and($spec['paths']['/backups/destinations/{destination}/check']['post']['x-tool'])->toBe('check_backup_destination')
        ->and($spec['paths']['/backups/destinations/{destination}']['delete']['x-destructive'])->toBeTrue()
        ->and(json_encode($spec['paths']['/backups/destinations']['post']))->toContain('secret_key');
});
