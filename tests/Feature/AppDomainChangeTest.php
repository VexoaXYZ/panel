<?php

use App\Enums\Plan;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Deploys\ImageDeploy;
use App\Support\Images\ImageReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function imageDigest(): string
{
    return 'sha256:'.str_repeat('c0', 32);
}

/**
 * A machine running "web", deployed from a prebuilt image with settings,
 * files and a volume that a domain change must not touch.
 *
 * @param  list<string>  $domains
 * @return array{0: Workspace, 1: Machine, 2: string, 3: array<string, mixed>}
 */
function imageApp(array $domains = ['acme.io'], string $image = 'ghcr.io/acme/web:1.4', array $env = []): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '203.0.113.7']);
    $commit = ImageDeploy::commitOf(imageDigest());
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.2.0',
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:'.substr($commit, 0, 12), 'name' => 'serveros-web-'.substr($commit, 0, 12), 'kind' => 'container', 'manager' => 'docker',
                'status' => 'running', 'ports' => [8080], 'confidence' => 90, 'details' => ['managed' => 'true', 'image' => 'ghcr.io/acme/web:1.4']],
        ]],
    ])->save();

    $job = [
        ...ImageDeploy::job(['service' => 'web', 'port' => 8080, 'health_path' => '/up'], ImageReference::parse($image), imageDigest(), $env + [
            'APP_URL' => 'https://acme.io',
            'API_URL' => 'https://api.acme.io',
            'SECRET' => 'keep-me',
        ]),
        'domains' => $domains,
        'volumes' => [['name' => 'uploads', 'path' => '/srv/uploads']],
    ];
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'web',
        'state' => 'succeeded', 'log' => [], 'command' => ['job' => $job],
    ]);

    return [$workspace, $machine, $workspace->url('/machines/'.$machine->id), $job];
}

/** @return array<string, mixed> */
function sentImageDeploy(): array
{
    return collect(Http::recorded())
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/commands'))
        ->map(fn (array $pair) => json_decode($pair[0]->body(), true)['command']['job'])
        ->sole();
}

test('an app deployed from an image can change its domain on its page', function () {
    [$workspace, , $url] = imageApp();

    $this->actingAs($workspace->owner)->get($url.'/services/app:web')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('app.domains', ['acme.io'])
            ->where('app.canMove', true));
});

test('an image app moves to a new domain with the same image, settings, files and volumes', function () {
    [$workspace, , $url, $before] = imageApp();

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'https://acme.dev/', 'move_settings' => true])
        ->assertAccepted();

    $job = sentImageDeploy();
    expect($job['domains'])->toBe(['acme.dev'])
        ->and($job['repo'])->toBe('')
        ->and($job['commit'])->toBe($before['commit'])
        ->and($job['files'])->toBe($before['files'])
        ->and($job['volumes'])->toBe($before['volumes'])
        ->and($job['port'])->toBe(8080)
        ->and($job['health']['path'])->toBe('/up')
        ->and($job['env'])->toBe(['APP_URL' => 'https://acme.dev', 'API_URL' => 'https://api.acme.io', 'SECRET' => 'keep-me']);
});

test('other domains are added beside the main one, and its wildcard and settings stay', function () {
    [$workspace, , $url, $before] = imageApp(['acme.io', '*.acme.io']);

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.io', 'others' => ['WWW.acme.io', 'https://acme.co/', 'www.acme.io', 'acme.io']])
        ->assertAccepted();

    $job = sentImageDeploy();
    expect($job['domains'])->toBe(['acme.io', '*.acme.io', 'www.acme.io', 'acme.co'])
        ->and($job['env'])->toBe($before['env']);
});

test('changing the main domain keeps the other domains and moves only the main one in settings', function () {
    [$workspace, , $url] = imageApp(['acme.io', 'www.acme.io']);

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.dev', 'move_settings' => true])
        ->assertAccepted();

    $job = sentImageDeploy();
    expect($job['domains'])->toBe(['acme.dev', 'www.acme.io'])
        ->and($job['env']['APP_URL'])->toBe('https://acme.dev');
});

test('an empty list of other domains removes them', function () {
    [$workspace, , $url] = imageApp(['acme.io', 'www.acme.io', 'acme.co']);

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.io', 'others' => []])
        ->assertAccepted();

    expect(sentImageDeploy()['domains'])->toBe(['acme.io']);
});

test('the same domains twice, a bad other domain, or one another app serves is refused, and nothing is sent', function () {
    [$workspace, $machine, $url] = imageApp(['acme.io', 'www.acme.io']);
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'service' => 'blog', 'state' => 'running', 'log' => [],
        'command' => ['job' => ['type' => 'deploy', 'service' => 'blog', 'repo' => 'https://github.com/acme/blog.git', 'commit' => str_repeat('b', 40), 'domains' => ['blog.acme.io'], 'port' => 3000]],
    ]);

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.io', 'others' => ['www.acme.io']])
        ->assertUnprocessable()->assertJsonValidationErrors(['domain' => 'already on that domain']);

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.io', 'others' => ['not a domain']])
        ->assertUnprocessable()->assertJsonValidationErrors('others');

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.io', 'others' => ['blog.acme.io']])
        ->assertUnprocessable()->assertJsonValidationErrors(['others' => 'blog’s domain']);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/commands'));
});

test('over MCP, get_app says an image app’s domain can change and set_app_domain adds other domains', function () {
    [$workspace, , , $before] = imageApp();
    $key = mcpKey($workspace);

    expect(mcpCall($workspace, $key, 'get_app', ['machine' => 'web-1', 'app' => 'web'])['text'])->toContain('"canChangeDomain":true');

    $result = mcpCall($workspace, $key, 'set_app_domain', ['machine' => 'web-1', 'app' => 'web', 'domain' => 'acme.io', 'others' => ['www.acme.io']]);

    expect($result['error'])->toBeFalse($result['text'])
        ->and($result['data']['domains'])->toBe(['acme.io', 'www.acme.io']);
    $job = sentImageDeploy();
    expect($job['domains'])->toBe(['acme.io', 'www.acme.io'])
        ->and($job['files'])->toBe($before['files'])
        ->and($job['env'])->toBe($before['env']);
});

test('moving an image app never rewrites its image, even on a registry at the old domain', function (string $image) {
    [$workspace, , $url, $before] = imageApp(['acme.io'], $image);
    expect($before['files'][ImageDeploy::DOCKERFILE])->toContain('acme.io/web');

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.dev', 'move_settings' => true])
        ->assertAccepted();

    $job = sentImageDeploy();
    expect($job['files'])->toBe($before['files'])
        ->and($job['env']['APP_URL'])->toBe('https://acme.dev');
})->with(['registry on the domain' => 'acme.io/web:1.4', 'registry on a subdomain' => 'registry.acme.io/web:1.4']);

test('only the main domain as a whole host moves in settings, and only those settings are listed', function () {
    [$workspace, , $url] = imageApp(['acme.io', 'www.acme.io'], env: [
        'WWW_URL' => 'https://www.acme.io',
        'MAIL_FROM' => 'hi@acme.io',
        'OTHER' => 'https://acme.io.example.com',
    ]);

    $this->actingAs($workspace->owner)->get($url.'/services/app:web')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('app.mentions', ['MAIL_FROM', 'APP_URL']));

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.dev', 'move_settings' => true])
        ->assertAccepted();

    expect(sentImageDeploy()['env'])->toBe([
        'WWW_URL' => 'https://www.acme.io',
        'MAIL_FROM' => 'hi@acme.dev',
        'OTHER' => 'https://acme.io.example.com',
        'APP_URL' => 'https://acme.dev',
        'API_URL' => 'https://api.acme.io',
        'SECRET' => 'keep-me',
    ]);
});

test('after a rollback, a domain change sends the version rolled back to', function () {
    [$workspace, $machine, $url, $before] = imageApp();
    $newer = 'sha256:'.str_repeat('d1', 32);

    $this->travel(1)->minutes();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'web',
        'state' => 'succeeded', 'log' => [],
        'command' => ['job' => [...$before, 'commit' => ImageDeploy::commitOf($newer), 'files' => [ImageDeploy::DOCKERFILE => 'FROM ghcr.io/acme/web:1.5@'.$newer."\n"]]],
    ]);
    $this->travel(1)->minutes();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'rollback', 'service' => 'web',
        'state' => 'succeeded', 'log' => [], 'result' => ['commit' => $before['commit']],
        'command' => ['type' => 'rollback', 'service' => 'web', 'release' => substr($before['commit'], 0, 12)],
    ]);
    $this->travelBack();

    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.dev'])
        ->assertAccepted();

    $job = sentImageDeploy();
    expect($job['commit'])->toBe($before['commit'])
        ->and($job['files'])->toBe($before['files']);
});

test('checking that the main and other domains are free reads the machine’s deploys once', function () {
    [$workspace, , $url] = imageApp();
    $others = array_map(fn (int $i) => "w{$i}.acme.io", range(1, 20));

    DB::enableQueryLog();
    $this->actingAs($workspace->owner)
        ->postJson($url.'/apps/web/domain', ['domain' => 'acme.io', 'others' => $others])
        ->assertAccepted();

    $reads = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], '"service" != ?'));
    expect($reads)->toHaveCount(1)
        ->and(sentImageDeploy()['domains'])->toBe(['acme.io', ...$others]);
});
