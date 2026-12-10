<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeOpenBao;

beforeEach(function () {
    Sleep::fake();
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('services.github.token', null);

    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
});

/** An OpenBao holding secrets inside and outside secret/apps, and the gateway. */
function pathsBao(): FakeOpenBao
{
    $bao = FakeOpenBao::install();
    $bao->secrets = [
        'secret/data/apps/shop' => ['DB_PASSWORD' => 'value-the-panel-never-sees'],
        'secret/data/infra/root' => ['KEY' => 'value-the-panel-never-sees'],
    ];
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        'api.github.com/repos/acme/shop/commits/*' => Http::response(['sha' => str_repeat('c', 40)]),
    ]);

    return $bao;
}

/** @param  list<string>  $paths */
function pathsAccount(Workspace $workspace, array $paths = [], string $mount = 'secret', int $kv = 2): Integration
{
    $credentials = ['url' => 'https://bao.example.com:8200', 'secret' => FakeOpenBao::TOKEN, 'mount' => $mount, 'namespace' => ''];

    return Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'openbao',
        'label' => 'bao.example.com',
        'fingerprint' => Integration::fingerprintOf('openbao', $credentials),
        'credentials' => $credentials,
        'meta' => ['address' => $credentials['url'], 'mount' => $mount, 'kv' => $kv, 'auth' => 'token'],
        'settings' => $paths === [] ? null : ['paths' => $paths],
        'status' => Integration::CONNECTED,
    ]);
}

/** A machine that takes secrets, with the app shop deployed from $env. */
function pathsApp(Workspace $workspace, array $env = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.2.0', 'deploy_secrets' => true, 'facts' => ['docker_version' => '27.1'], 'inventory' => ['services' => []]])->save();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'succeeded',
        'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('c', 40), 'dockerfile' => 'Dockerfile', 'port' => 3000,
            'env' => ['PORT' => '3000', ...$env], 'domains' => []]],
    ]);

    return $machine;
}

/** @return list<array<string, mixed>> the deploy jobs the gateway was handed */
function pathsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (HttpRequest $request) => json_decode($request->body(), true)['command']['job'])
        ->values()
        ->all();
}

test('an allowed path matches whole segments, case by case, and data/ the way references read it', function (array $allowed, string $path, bool $allows, int $kv = 2) {
    $account = pathsAccount(Workspace::factory()->create(), $allowed, kv: $kv);

    expect(SecretReferences::allows($account, $path))->toBe($allows);
})->with([
    'inside' => [['secret/apps'], 'secret/apps/shop', true],
    'deeper' => [['secret/apps'], 'secret/apps/shop/db', true],
    'the path itself' => [['secret/apps/shop'], 'secret/apps/shop', true],
    'a longer name is not inside' => [['secret/app'], 'secret/apps-other/x', false],
    'a sibling' => [['secret/apps'], 'secret/infra/root', false],
    'case' => [['secret/apps'], 'secret/Apps/shop', false],
    'the whole mount' => [['secret'], 'secret/infra/root', true],
    'data/ spelled out in the reference' => [['secret/apps'], 'secret/data/apps/shop', true],
    'data/ spelled out in the path' => [['secret/data/apps'], 'secret/apps/shop', true],
    'data/ spelled out does not widen it' => [['secret/data/apps'], 'secret/infra/root', false],
    'version 1 has no data/' => [['secret/apps'], 'secret/data/apps/shop', false, 1],
    'another mount' => [['secret/apps'], 'other/apps/shop', false],
    'one of several' => [['secret/infra/web', 'secret/apps'], 'secret/apps/shop', true],
    'no list allows any' => [[], 'secret/infra/root', true],
]);

test('allowed paths are saved without extra slashes, and . or .., wildcards or another mount are refused', function () {
    $workspace = Workspace::factory()->create();
    $account = pathsAccount($workspace);
    $url = $workspace->url('/integrations/'.$account->id.'/openbao-paths');

    $this->actingAs($workspace->owner)->put($url, ['paths' => ['/secret//apps/', 'secret/apps', '', 'secret/web']])->assertSessionHasNoErrors();
    expect(SecretReferences::allowedPaths($account->refresh()))->toBe(['secret/apps', 'secret/web'])
        ->and(ActivityLine::describe(Activity::query()->where('action', 'integration.openbao_paths')->sole(), false))
        ->toMatchArray(['verb' => 'changed the paths settings can point at in', 'after' => 'to secret/apps, secret/web']);

    foreach (['secret/apps/../infra', 'secret/./apps', 'secret/apps/*', 'other/apps', 'Secret/apps'] as $bad) {
        $this->actingAs($workspace->owner)->put($url, ['paths' => [$bad]])->assertSessionHasErrors('paths');
    }
    expect(SecretReferences::allowedPaths($account->refresh()))->toBe(['secret/apps', 'secret/web']);

    // Emptied, any path is allowed again.
    $this->actingAs($workspace->owner)->put($url, ['paths' => []])->assertSessionHasNoErrors();
    expect(SecretReferences::allowedPaths($account->refresh()))->toBe([]);
});

test('only people who manage settings change the paths, and the account page shows them', function () {
    $workspace = Workspace::factory()->create();
    $account = pathsAccount($workspace, ['secret/apps']);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $this->withoutVite();

    $this->actingAs($member)->put($workspace->url('/integrations/'.$account->id.'/openbao-paths'), ['paths' => []])->assertForbidden();
    expect(SecretReferences::allowedPaths($account->refresh()))->toBe(['secret/apps']);

    $this->actingAs($workspace->owner)->get($workspace->url('/integrations/'.$account->id))
        ->assertInertia(fn (Assert $page) => $page->where('openBaoPaths', ['paths' => ['secret/apps'], 'stale' => [], 'mount' => 'secret', 'kv' => 2]));
});

test('a setting outside the allowed paths is refused as it is saved, in the dashboard and over MCP', function () {
    pathsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    pathsAccount($workspace, ['secret/apps']);
    $machine = pathsApp($workspace);
    $url = $workspace->url()."/machines/{$machine->id}/apps/shop/env";

    $this->actingAs($workspace->owner)->putJson($url, ['set' => ['ROOT_KEY' => 'bao://secret/infra/root#KEY']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['set' => 'ROOT_KEY points at secret/infra/root, which bao.example.com doesn’t allow. It allows secret/apps.']);
    $this->actingAs($workspace->owner)->putJson($url, ['dotenv' => "ROOT_KEY=bao://secret/apps-other/x#KEY\n"])
        ->assertUnprocessable()->assertJsonValidationErrors('set');

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $mcp = mcpCall($workspace, mcpKey($workspace, $member, [Scopes::READ, Scopes::WRITE]), 'update_app_settings', ['machine' => 'web-1', 'app' => 'shop', 'set' => ['ROOT_KEY' => 'bao://secret/infra/root#KEY']]);
    expect($mcp['error'])->toBeTrue()
        ->and($mcp['text'])->toContain('ROOT_KEY points at secret/infra/root');

    expect(DaemonJob::query()->where('state', '!=', 'succeeded')->exists())->toBeFalse()
        ->and(pathsSent())->toBe([]);

    // One inside is saved and deployed.
    $this->actingAs($workspace->owner)->putJson($url, ['set' => ['DB_PASSWORD' => 'bao://secret/apps/shop#DB_PASSWORD']])->assertAccepted();
    expect(pathsSent())->toHaveCount(1);
});

test('a setting saved before the list was narrowed is refused as it is deployed, before any token is minted, with no value in the message', function () {
    $bao = pathsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = pathsAccount($workspace);
    $machine = pathsApp($workspace, ['ROOT_KEY' => 'bao://secret/infra/root#KEY', 'DB_PASSWORD' => 'bao://secret/apps/shop#DB_PASSWORD']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
        $logged[] = $e->message.json_encode($e->context);
    });
    $account->forceFill(['settings' => ['paths' => ['secret/apps']]])->save();

    expect(fn () => app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, (array) DaemonJob::query()->sole()->command['job']))
        ->toThrow(RuntimeException::class, 'ROOT_KEY points at secret/infra/root, which bao.example.com doesn’t allow. It allows secret/apps.');

    $refused = DaemonJob::query()->where('state', 'refused')->sole();
    expect($refused->error['message'])->toBe('ROOT_KEY points at secret/infra/root, which bao.example.com doesn’t allow. It allows secret/apps. Someone who can manage settings can change that in Integrations.')
        ->and($bao->calls)->toBe([])
        ->and($bao->wrapped)->toBe([])
        ->and(pathsSent())->toBe([]);
    $kept = json_encode([DaemonJob::query()->get()->map->toArray(), Activity::query()->pluck('meta'), $logged]);
    expect($kept)->not->toContain('value-the-panel-never-sees')->not->toContain('s.wrap');

    // With the list emptied, the same deploy goes, as it did before lists.
    $account->forceFill(['settings' => ['paths' => []]])->save();
    app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, (array) DaemonJob::query()->where('state', 'succeeded')->sole()->command['job']);
    expect(pathsSent())->toHaveCount(1)
        ->and(pathsSent()[0]['secrets']['wraps'])->toHaveCount(2);
});

test('with no list, any path the sign-in can read is saved and deployed as before', function () {
    $bao = pathsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    pathsAccount($workspace);
    $machine = pathsApp($workspace);

    $this->actingAs($workspace->owner)->putJson($workspace->url()."/machines/{$machine->id}/apps/shop/env", ['set' => ['ROOT_KEY' => 'bao://secret/infra/root#KEY']])->assertAccepted();

    expect(pathsSent())->toHaveCount(1)
        ->and($bao->called())->toBe(['GET secret/metadata/infra/root', 'GET secret/data/infra/root']);
});

test('on a version 2 mount a path is saved without data/, so both spellings are one entry', function (array $typed, array $saved, string $inside, string $outside, int $kv = 2) {
    $workspace = Workspace::factory()->create();
    $account = pathsAccount($workspace, kv: $kv);

    $this->actingAs($workspace->owner)->put($workspace->url('/integrations/'.$account->id.'/openbao-paths'), ['paths' => $typed])->assertSessionHasNoErrors();

    // What the saved path allows is what it allowed as typed.
    expect(SecretReferences::allowedPaths($account->refresh()))->toBe($saved)
        ->and(SecretReferences::allows($account, $inside))->toBeTrue()
        ->and(SecretReferences::allows($account, $outside))->toBeFalse();
})->with([
    'with and without data/' => [['secret/apps', 'secret/data/apps', 'secret/data/apps/'], ['secret/apps'], 'secret/apps/shop', 'secret/web/shop'],
    'the secret named data' => [['secret/data', 'secret/data/data'], ['secret/data'], 'secret/data/data/x', 'secret/data/x'],
    'a secret whose name starts with data/' => [['secret/data/data/x'], ['secret/data/data/x'], 'secret/data/data/x/y', 'secret/data/x'],
    'the whole mount' => [['secret'], ['secret'], 'secret/web/shop', 'other/web/shop'],
    'version 1 keeps data/ as typed' => [['secret/apps', 'secret/data/apps'], ['secret/apps', 'secret/data/apps'], 'secret/data/apps/shop', 'secret/web/shop', 1],
]);

test('paths saved before the mount was changed allow nothing, are marked, and do not stop the list being saved', function () {
    pathsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = pathsAccount($workspace, ['secret/apps']);
    $account->forceFill(['meta' => [...$account->meta, 'mount' => 'kv']])->save();
    $url = $workspace->url('/integrations/'.$account->id.'/openbao-paths');
    $this->withoutVite();

    expect(SecretReferences::stalePaths($account))->toBe(['secret/apps'])
        ->and(SecretReferences::allows($account, 'kv/apps/shop'))->toBeFalse();
    $this->actingAs($workspace->owner)->get($workspace->url('/integrations/'.$account->id))
        ->assertInertia(fn (Assert $page) => $page->where('openBaoPaths', ['paths' => ['secret/apps'], 'stale' => ['secret/apps'], 'mount' => 'kv', 'kv' => 2]));

    // Saved as the dialog sends it back, with a new path in the new mount.
    $this->actingAs($workspace->owner)->put($url, ['paths' => ['secret/apps', 'kv/apps']])->assertSessionHasNoErrors();
    expect(SecretReferences::allowedPaths($account->refresh()))->toBe(['secret/apps', 'kv/apps'])
        ->and(SecretReferences::allows($account, 'kv/apps/shop'))->toBeTrue();

    // A new path outside the mount is still refused.
    $this->actingAs($workspace->owner)->put($url, ['paths' => ['secret/apps', 'secret/web']])->assertSessionHasErrors('paths');
    expect(SecretReferences::allowedPaths($account->refresh()))->toBe(['secret/apps', 'kv/apps']);

    // Taken out, it's gone.
    $this->actingAs($workspace->owner)->put($url, ['paths' => ['kv/apps']])->assertSessionHasNoErrors();
    expect(SecretReferences::allowedPaths($account->refresh()))->toBe(['kv/apps'])
        ->and(SecretReferences::stalePaths($account))->toBe([]);
});

test('with no OpenBao connected, a setting that starts with bao:// is saved and deployed as plain text', function () {
    $bao = pathsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = pathsApp($workspace);

    $this->actingAs($workspace->owner)->putJson($workspace->url()."/machines/{$machine->id}/apps/shop/env", ['set' => ['NOTE' => 'bao://not a reference']])->assertAccepted();

    expect(pathsSent()[0]['env']['NOTE'])->toBe('bao://not a reference')
        ->and($bao->calls)->toBe([]);
});

test('a reference in quotes is refused as it is saved', function () {
    pathsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    pathsAccount($workspace);
    $machine = pathsApp($workspace);

    $this->actingAs($workspace->owner)->putJson($workspace->url()."/machines/{$machine->id}/apps/shop/env", ['set' => ['DB_PASSWORD' => '"bao://secret/apps/shop#DB_PASSWORD"']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['set' => 'DB_PASSWORD has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.']);
    expect(pathsSent())->toBe([]);
});

test('saving the paths keeps what a secrets check wrote after the account was loaded', function () {
    $workspace = Workspace::factory()->create();
    $account = pathsAccount($workspace, ['secret/apps']);
    $apps = ['1:shop' => ['machine' => 1, 'service' => 'shop', 'job' => null, 'versions' => ['secret/apps/shop' => 3], 'newer' => ['secret/apps/shop' => 4]]];

    // Right after the request loads the account, and outside the save's lock, a check notes a newer secret.
    $level = DB::transactionLevel();
    $written = false;
    Integration::retrieved(function (Integration $loaded) use ($account, $apps, $level, &$written) {
        if ($written || $loaded->id !== $account->id || DB::transactionLevel() !== $level) {
            return;
        }
        $written = true;
        DB::table('integrations')->where('id', $account->id)->update(['settings' => json_encode(['paths' => ['secret/apps'], 'apps' => $apps])]);
    });

    $this->actingAs($workspace->owner)->put($workspace->url('/integrations/'.$account->id.'/openbao-paths'), ['paths' => ['secret/apps', 'secret/web']])->assertSessionHasNoErrors();

    expect($written)->toBeTrue()
        ->and($account->refresh()->settings)->toBe(['paths' => ['secret/apps', 'secret/web'], 'apps' => $apps]);
});

test('a reference to a path longer than machines take is refused as it is saved', function () {
    pathsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    pathsAccount($workspace);
    $machine = pathsApp($workspace);

    $this->actingAs($workspace->owner)->putJson($workspace->url()."/machines/{$machine->id}/apps/shop/env", ['set' => ['DB_PASSWORD' => 'bao://secret/apps/'.str_repeat('p', 498).'#DB_PASSWORD']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['set' => 'DB_PASSWORD points at a secret path longer than 507 characters, which machines can’t take. Use a shorter path.']);
    expect(pathsSent())->toBe([]);
});
