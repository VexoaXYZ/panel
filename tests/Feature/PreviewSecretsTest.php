<?php

/*
 * A pull request's preview runs code anyone who can push a branch wrote, so nothing it is
 * given may hold one of Production's secrets: not the running app's settings, and not what
 * its build gets (build arguments, the build's env file), which the pull request's own
 * Dockerfile reads.
 */

use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\Project;
use App\Models\Workspace;
use App\Support\Deploys\BuildSettings;
use App\Support\Monitors\HostResolver;
use App\Support\Projects\Previews;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOpenBao;

const PVW_PROD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

const PVW_PR_HEAD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

const PVW_DAEMON = '0.1.1-pre.60';

function pvwGateway(array $more = []): void
{
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('services.github.token', null);
    config()->set('services.github_app.webhook_secret', 'hook-secret');
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        ...$more,
        '*' => Http::response(null, 404),
    ]);
}

function pvwMachine(Workspace $workspace, string $name, string $ip, array $services = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => $ip]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => PVW_DAEMON,
        'inventory' => ['services' => $services],
        'facts' => ['docker_version' => '27.3.1', 'interfaces' => [['name' => 'docker0', 'addresses' => ['172.17.0.1/16']]]],
    ])->save();

    return $machine;
}

/** A finished deploy, as the daemon would have reported it. */
function pvwDeployed(Machine $machine, string $service, array $job, string $state = 'succeeded'): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $machine->workspace->owner_id,
        'kind' => 'deploy',
        'service' => $service,
        'state' => $state,
        'command' => ['job' => $job],
        'result' => [],
    ]);
}

/** @return list<array<string, mixed>> every job the panel sent to the gateway, as sent (with what is added at send time) */
function pvwSent(?string $service = null, string $type = 'deploy'): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $r) => str_ends_with($r->url(), '/commands'))
        ->map(fn (GatewayRequest $r) => json_decode($r->body(), true)['command']['job'])
        ->filter(fn (array $job) => ($job['type'] ?? null) === $type && ($service === null || ($job['service'] ?? null) === $service))
        ->values()
        ->all();
}

/** A pull_request event signed with the GitHub App's webhook secret, as GitHub sends it. */
function pvwPullRequest(string $action, int $number, string $head, string $headRepo = 'acme/shop'): TestResponse
{
    $body = json_encode([
        'action' => $action,
        'installation' => ['id' => 42],
        'repository' => ['full_name' => 'acme/shop'],
        'pull_request' => ['number' => $number, 'title' => 'Tidy the cart', 'head' => ['sha' => $head, 'repo' => ['full_name' => $headRepo]]],
    ]);

    return test()->call('POST', '/api/github/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'pull_request',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'hook-secret'),
    ], $body);
}

/**
 * A project whose Production runs "shop" from github.com/acme/shop, built from
 * the repository's Dockerfile (or as $spec says), with pull request previews
 * turned on by the owner through the dashboard route.
 *
 * @return array{0: Workspace, 1: Project, 2: Machine, 3: Machine, 4: string}
 */
function pvwPreviewProject(array $spec = [], bool $sameMachine = false): array
{
    pvwGateway();
    $workspace = Workspace::factory()->create();
    $web = pvwMachine($workspace, 'web-1', '203.0.113.10', [
        ['key' => 'docker:shop', 'name' => 'serveros-shop-aaaaaaaaaaaa', 'kind' => 'app', 'status' => 'running', 'details' => []],
    ]);
    $stage = $sameMachine ? $web : pvwMachine($workspace, 'stage-1', '203.0.113.30');
    $base = $workspace->url();
    $owner = $workspace->owner;

    pvwDeployed($web, 'shop', [
        'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => PVW_PROD,
        'dockerfile' => 'Dockerfile', 'files' => [], 'domains' => ['shop.example.com'], 'port' => 3000,
        'env' => ['APP_ENV' => 'production', 'PORT' => '3000'],
        'build' => ['method' => 'dockerfile'],
        ...$spec,
    ]);

    $project = $workspace->projects()->create(['name' => 'Shop']);
    $project->production();
    test()->actingAs($owner)->post($base."/projects/{$project->uid}/nodes", ['machine' => $web->id, 'name' => 'shop'])->assertRedirect();
    $workspace->githubInstallations()->create(['installation_id' => 42, 'account_login' => 'acme', 'account_type' => 'Organization']);
    test()->actingAs($owner)->patch($base."/projects/{$project->uid}/previews", [
        'enabled' => true, 'repo' => 'acme/shop', 'machine' => $stage->id, 'copy_data' => false, 'domain' => 'preview.example.com', 'limit' => 3,
    ])->assertSessionHasNoErrors();
    auth()->logout();

    return [$workspace, $project->fresh(), $web, $stage, $base];
}

const PVW_STRIPE = 'sk_'.'live_xxxxxxxxxxxxxxxxxxxxxxxx';

const PVW_DATABASE = 'postgres://shop:hunter2@db.internal:5432/shop';

function pvwSaveSettings(Workspace $workspace, Machine $web, string $base): void
{
    test()->actingAs($workspace->owner)->putJson($base."/machines/{$web->id}/apps/shop/env", ['set' => [
        'STRIPE_SECRET_KEY' => PVW_STRIPE,
        'DATABASE_URL' => PVW_DATABASE,
        'MAIL_HOST' => 'smtp.example.com',
        'NEXT_PUBLIC_SITE' => 'https://shop.example.com',
        'NEXT_PUBLIC_MAPS_KEY' => 'AIza'.str_repeat('m', 35),
    ]])->assertSuccessful();
    $deploy = DaemonJob::query()->where('machine_id', $web->id)->where('service', 'shop')->where('state', 'queued')->sole();
    // Production's own build still gets every setting.
    expect($deploy->command['job']['build']['args']['STRIPE_SECRET_KEY'])->toBe(PVW_STRIPE)
        ->and($deploy->command['job']['files'][BuildSettings::BUILD_ENV_FILE])->toContain('NEXT_PUBLIC_MAPS_KEY');
    $deploy->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    auth()->logout();
}

test('a preview’s build gets none of Production’s secrets, as its running app gets none', function () {
    [$workspace, , $web, $stage, $base] = pvwPreviewProject(['release_command' => 'curl -fsS https://deploy:s3cret@hooks.example.com/released', 'post_deploy_command' => 'php artisan optimize']);
    pvwSaveSettings($workspace, $web, $base);

    pvwPullRequest('opened', 77, PVW_PR_HEAD)->assertStatus(202)->assertJson(['projects' => 1]);

    $preview = collect(pvwSent('shop-pr-77'))->last();
    expect($preview)->not->toBeNull()
        ->and($preview['commit'])->toBe(PVW_PR_HEAD)
        ->and($preview['env'])->not->toHaveKey('STRIPE_SECRET_KEY')
        ->and($preview['env'])->not->toHaveKey('DATABASE_URL')
        ->and($preview['env']['MAIL_HOST'])->toBe('smtp.example.com')
        // The build keeps what isn't a secret, and nothing else.
        ->and($preview['build']['args'])->toHaveKey('MAIL_HOST')
        ->and($preview['build']['args'])->toHaveKey('NEXT_PUBLIC_SITE')
        ->and($preview['build']['args'])->not->toHaveKey('STRIPE_SECRET_KEY')
        ->and($preview['build']['args'])->not->toHaveKey('DATABASE_URL')
        ->and($preview['build']['args'])->not->toHaveKey('NEXT_PUBLIC_MAPS_KEY')
        ->and($preview['files'][BuildSettings::BUILD_ENV_FILE])->toBe("NEXT_PUBLIC_SITE=\"https://shop.example.com\"\n")
        // A command with a secret typed into it doesn't come along; an ordinary one does.
        ->and($preview)->not->toHaveKey('release_command')
        ->and($preview['post_deploy_command'])->toBe('php artisan optimize');

    // Not anywhere in what was sent or kept, whatever the field.
    $stored = DaemonJob::query()->where('machine_id', $stage->id)->where('service', 'shop-pr-77')->sole();
    foreach ([json_encode($preview), json_encode($stored->command)] as $everything) {
        expect($everything)->not->toContain(PVW_STRIPE)->not->toContain('hunter2')->not->toContain('s3cret')->not->toContain('AIza');
    }
});

test('a later push to the pull request builds without them too, even for a preview opened before this was fixed', function () {
    [$workspace, , $web, $stage, $base] = pvwPreviewProject();
    pvwSaveSettings($workspace, $web, $base);

    pvwPullRequest('opened', 78, PVW_PR_HEAD)->assertStatus(202);
    $first = DaemonJob::query()->where('machine_id', $stage->id)->where('service', 'shop-pr-78')->sole();
    // As an older panel left it: Production's build arguments, copied whole.
    $command = $first->command;
    $command['job']['build']['args'] = ['MAIL_HOST' => 'smtp.example.com', 'STRIPE_SECRET_KEY' => PVW_STRIPE, 'DATABASE_URL' => PVW_DATABASE];
    $command['job']['files'] = [BuildSettings::BUILD_ENV_FILE => 'NEXT_PUBLIC_MAPS_KEY="AIza'.str_repeat('m', 35)."\"\n"];
    $first->forceFill(['command' => $command, 'state' => 'succeeded'])->save();

    $next = str_repeat('c', 40);
    pvwPullRequest('synchronize', 78, $next)->assertStatus(202);

    $again = collect(pvwSent('shop-pr-78'))->last();
    expect($again['commit'])->toBe($next)
        ->and($again['build']['args'])->toBe(['MAIL_HOST' => 'smtp.example.com'])
        ->and($again['env'])->not->toHaveKey('STRIPE_SECRET_KEY')
        ->and(json_encode($again))->not->toContain(PVW_STRIPE)->not->toContain('hunter2')->not->toContain('AIza');
});

test('a preview whose build settings were all secrets is given no build arguments', function () {
    $spec = Previews::withoutSecrets([
        'env' => ['API_TOKEN' => 'abc', 'PORT' => '3000'],
        'build' => ['method' => 'dockerfile', 'args' => ['API_TOKEN' => 'abc'], 'build_command' => 'npm run build'],
        'files' => [],
    ]);

    expect((array) $spec['env'])->toBe(['PORT' => '3000'])
        ->and($spec['build'])->toBe(['method' => 'dockerfile', 'build_command' => 'npm run build']);
});

test('a setting that points at a secret in OpenBao never reaches a preview, whatever its name', function () {
    // An OpenBao the preview's machine could fetch from, and names that look like neither a secret nor a connection, so only the bao:// value can keep them out.
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
    $bao = FakeOpenBao::install();
    $bao->secrets = ['secret/data/shop' => ['checkout_url' => 'value-the-preview-never-sees', 'site' => 'value-the-preview-never-sees']];
    [$workspace, , , $stage] = pvwPreviewProject([
        'env' => ['APP_ENV' => 'production', 'PORT' => '3000', 'CHECKOUT_URL' => 'bao://secret/shop#checkout_url'],
        'build' => ['method' => 'dockerfile', 'args' => ['SITE_URL' => 'bao://secret/shop#site', 'MAIL_HOST' => 'smtp.example.com']],
    ]);
    $credentials = ['url' => 'https://bao.example.com:8200', 'secret' => FakeOpenBao::TOKEN, 'mount' => 'secret', 'namespace' => ''];
    Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'openbao', 'label' => 'bao.example.com', 'status' => Integration::CONNECTED,
        'fingerprint' => Integration::fingerprintOf('openbao', $credentials), 'credentials' => $credentials,
        'meta' => ['address' => $credentials['url'], 'mount' => 'secret', 'kv' => 2, 'namespace' => null, 'auth' => 'token'],
    ]);
    $stage->forceFill(['deploy_secrets' => true])->save();

    pvwPullRequest('opened', 79, PVW_PR_HEAD)->assertStatus(202);

    $preview = collect(pvwSent('shop-pr-79'))->last();
    expect($preview)->not->toBeNull()
        ->and($preview['env'])->toBe(['APP_ENV' => 'production', 'PORT' => '3000'])
        ->and($preview)->not->toHaveKey('secrets')
        ->and($preview['build']['args'])->toBe(['MAIL_HOST' => 'smtp.example.com'])
        ->and($bao->wrapped)->toBe([])
        ->and(json_encode(DaemonJob::query()->where('service', 'shop-pr-79')->sole()->command))->not->toContain('bao://');
});
