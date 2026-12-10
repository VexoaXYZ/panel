<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\AppRemote;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDatabase;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\BuildSettings;
use App\Support\Deploys\DeployHooks;
use App\Support\Deploys\DeployOnPush;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\OpenBao\OpenBaoClient;
use App\Support\Integrations\OpenBao\OpenBaoProvider;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Integrations\OpenBao\SecretRotation;
use App\Support\Monitors\HostResolver;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\FakeOpenBao;

/** When the fake OpenBao's tokens run out: its creation_time, 2026-12-06T09:00:00.123456789Z, plus the 180 seconds asked for. */
const SECRETS_EXPIRE = 1796547780;

beforeEach(function () {
    Sleep::fake();
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');

    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
});

/** A fake OpenBao holding one secret with a value that must never reach the panel, and the gateway. */
function secretsBao(): FakeOpenBao
{
    $bao = FakeOpenBao::install();
    $bao->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'value-the-panel-never-sees', 'stripe' => 'sk_value-the-panel-never-sees']];
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    return $bao;
}

/** @param  array<string, string>  $credentials */
function secretsAccount(Workspace $workspace, array $credentials = [], string $mount = 'secret', int $kv = 2): Integration
{
    $credentials = ['url' => 'https://bao.example.com:8200', 'secret' => FakeOpenBao::TOKEN, 'mount' => $mount, 'namespace' => '', ...$credentials];

    return Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'openbao',
        'label' => 'bao.example.com',
        'fingerprint' => Integration::fingerprintOf('openbao', $credentials),
        'credentials' => $credentials,
        'meta' => ['address' => $credentials['url'], 'mount' => $mount, 'kv' => $kv, 'namespace' => $credentials['namespace'] === '' ? null : $credentials['namespace'], 'auth' => isset($credentials['role_id']) ? 'approle' : 'token'],
        'status' => Integration::CONNECTED,
    ]);
}

/** A machine whose daemon said in its hello whether deploys can carry `secrets`. */
function secretsMachine(Workspace $workspace, bool $deploySecrets = true): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.2.0', 'deploy_secrets' => $deploySecrets])->save();

    return $machine;
}

/**
 * @param  array<string, string>  $env
 * @param  array<string, mixed>  $more  the rest of the job, like its build
 */
function secretsDeploy(Machine $machine, array $env, array $more = []): DaemonJob
{
    return app(DaemonJobQueue::class)->deploy($machine, $machine->workspace->owner, [
        'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://example.com/acme/shop.git', 'commit' => str_repeat('a', 40), 'env' => $env, ...$more,
    ]);
}

/** @return list<array<string, mixed>> the jobs the gateway was handed */
function secretsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (HttpRequest $request) => json_decode($request->body(), true)['command']['job'])
        ->values()
        ->all();
}

test('on a version 2 mount a reference with data/ in front is the secret as written, and one without it gets data/ added', function () {
    $bao = secretsBao();
    $bao->secrets = [
        'secret/data/x' => ['KEY' => 'the-secret-x'],
        'secret/data/data/x' => ['KEY' => 'the-secret-data-x'],
    ];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);

    // secret/x and secret/data/x are the secret x. Only secret/data/data/x reaches the secret named data/x.
    secretsDeploy($machine, ['A' => 'bao://secret/x#KEY', 'B' => 'bao://secret/data/x#KEY', 'C' => 'bao://secret/data/data/x#KEY']);

    [$sent] = secretsSent();
    expect($bao->called())->toBe(['GET secret/metadata/x', 'GET secret/data/x', 'GET secret/metadata/data/x', 'GET secret/data/data/x'])
        ->and(array_column($sent['secrets']['wraps'], 'env'))->toBe([['A' => 'KEY', 'B' => 'KEY'], ['C' => 'KEY']]);
});

test('a setting that points at a secret is sent as a one-time token, and neither the value nor the token is kept', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);

    $job = secretsDeploy($machine, [
        'APP_ENV' => 'production',
        'DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD',
        'STRIPE_KEY' => 'bao://secret/data/shop#stripe',
    ]);

    [$sent] = secretsSent();
    expect($sent['env'])->toBe(['APP_ENV' => 'production'])
        ->and($sent['secrets'])->toBe([
            'address' => 'https://bao.example.com:8200',
            'kv' => 2,
            'wraps' => [['token' => 's.wrap-1', 'expires_at' => SECRETS_EXPIRE, 'env' => ['DB_PASSWORD' => 'DB_PASSWORD', 'STRIPE_KEY' => 'stripe']]],
        ])
        // The secret's version, then one wrapped read for it, with the account's token.
        ->and($bao->called())->toBe(['GET secret/metadata/shop', 'GET secret/data/shop'])
        ->and($bao->calls[1])->toMatchArray(['token' => FakeOpenBao::TOKEN, 'wrap' => (string) SecretReferences::WRAP_TTL])
        ->and($bao->wrapped)->toHaveCount(1);

    // The job keeps the references, as written. Nothing kept holds a token or a value.
    $kept = json_encode([DaemonJob::query()->get()->map->toArray(), Activity::query()->pluck('meta')]);
    expect($job->fresh()->command['job']['env']['DB_PASSWORD'])->toBe('bao://secret/shop#DB_PASSWORD')
        ->and($job->fresh()->command['job'])->not->toHaveKey('secrets')
        ->and($kept)->not->toContain('s.wrap-1')->not->toContain('value-the-panel-never-sees');
    // And no answer from OpenBao carried a value: every read was asked for wrapped.
    expect(collect($bao->calls)->where('path', 'secret/data/shop')->pluck('wrap')->all())->toBe([(string) SecretReferences::WRAP_TTL]);
});

test('every hand-off is in the activity log by app, machine and secret, and on the account’s page', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $provider = new OpenBaoProvider;

    expect($provider->usage($account))->toBe(['No app reads its settings from it yet. Point one at a secret, like bao://secret/shop#DB_PASSWORD.']);

    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'STRIPE_KEY' => 'bao://secret/shop#stripe']);

    $read = Activity::query()->where('action', 'secret.read')->sole();
    expect($read)->subject->toBe('shop')->machine_id->toBe($machine->id)->user_id->toBe($workspace->owner->id)
        ->and($read->meta)->toMatchArray(['integration' => $account->id, 'account' => 'bao.example.com', 'secrets' => ['secret/shop'], 'settings' => ['DB_PASSWORD', 'STRIPE_KEY'], 'job' => $job->id])
        ->and(ActivityLine::describe($read, true))->toMatchArray([
            'verb' => 'sent one-time tokens for secrets to',
            'subject' => 'shop',
            'after' => 'DB_PASSWORD, STRIPE_KEY from secret/shop (OpenBao at bao.example.com)',
        ])
        ->and($provider->usage($account)[0])->toBe('1 app read its settings from it in the last 30 days.')
        ->and($provider->usage($account)[1])->toStartWith('Last: shop on web-1, ');
});

test('the account’s page counts apps by machine and name, with an app’s copies on other machines as that app', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $env = ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'];
    $web = secretsMachine($workspace);
    $other = secretsMachine($workspace);
    $other->forceFill(['name' => 'web-2'])->save();

    // Two apps that are both called shop, on two machines.
    secretsDeploy($web, $env);
    secretsDeploy($other, $env);
    expect((new OpenBaoProvider)->usage($account)[0])->toBe('2 apps read their settings from it in the last 30 days.');

    // The first one's copies on a third machine are still that app.
    $node = secretsMachine($workspace);
    $node->forceFill(['name' => 'web-3'])->save();
    AppRemote::query()->create(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $node->id]);
    app(DaemonJobQueue::class)->deploy($node, $workspace->owner, ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://example.com/acme/shop.git', 'commit' => str_repeat('a', 40), 'env' => $env], trigger: AppNodes::TRIGGER);

    expect(Activity::query()->where('action', 'secret.read')->count())->toBe(3)
        ->and((new OpenBaoProvider)->usage($account))->sequence(
            fn ($line) => $line->toBe('2 apps read their settings from it in the last 30 days.'),
            fn ($line) => $line->toStartWith('Last: shop on web-3, '),
        );
});

test('a read says what started the deploy: a push held until the one before it finished, a deploy hook, or a retry', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $queue = app(DaemonJobQueue::class);
    $env = ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'];

    // A push deploy runs as whoever turned deploying on push on, so the person alone doesn't say why.
    $first = secretsDeploy($machine, $env, ['commit' => str_repeat('b', 40)]);
    $machine->forceFill(['app_settings' => ['shop' => ['deploy_on_push' => true]]])->save();
    $pushes = app(DeployOnPush::class);
    // As GitLab's webhook asks, with its own test for the repository: the deploy before it is still running, so it waits.
    expect($pushes->handle([$workspace->id], 'acme/shop', 'main', str_repeat('c', 40), fn (?string $url) => $url === 'https://example.com/acme/shop.git'))->toBe(['started' => 1, 'skipped' => 0]);
    $held = DaemonJob::query()->where('held', true)->sole();
    expect(Activity::query()->where('action', 'secret.read')->count())->toBe(1);
    $first->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $queue->release($held->refresh());
    $held->refresh()->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    // What DeployHooks asks for a push GitLab sent to the app's deploy hook.
    expect($pushes->deployCommit($machine, 'shop', str_repeat('d', 40), 'main', DeployHooks::GENERIC.':gitlab')['started'])->toBeTrue();
    $queue->retry($held->refresh(), $workspace->owner);

    $reads = Activity::query()->where('action', 'secret.read')->orderBy('id')->get();
    expect($reads)->toHaveCount(4)
        ->and($reads->every(fn (Activity $read) => $read->user_id === $workspace->owner->id))->toBeTrue()
        ->and($reads->map(fn (Activity $read) => array_intersect_key($read->meta, array_flip(['trigger', 'held', 'retry'])))->all())->toBe([
            [],
            ['held' => true, 'trigger' => 'push'],
            ['trigger' => 'hook:gitlab'],
            ['retry' => true],
        ])
        ->and($reads->map(fn (Activity $read) => ActivityLine::describe($read, true)['after'])->all())->toBe([
            'DB_PASSWORD from secret/shop (OpenBao at bao.example.com)',
            'DB_PASSWORD from secret/shop (OpenBao at bao.example.com), after a push to its repository, once the deploy before it finished',
            'DB_PASSWORD from secret/shop (OpenBao at bao.example.com), from a GitLab push to its deploy hook',
            'DB_PASSWORD from secret/shop (OpenBao at bao.example.com), for a deploy sent again',
        ])
        // The deploy's own line says the same, from the same words.
        ->and(Activity::query()->where('action', 'service.deploy')->orderBy('id')->get()->map(fn (Activity $deploy) => ActivityLine::describe($deploy, true)['after'])->all())
        ->toBe([null, 'after a push to its repository', 'from a GitLab push to its deploy hook', null]);
});

test('a read for a copy on another machine, an import or another trigger says so', function (string $trigger, string $cause) {
    $read = (new Activity)->forceFill(['action' => 'secret.read', 'subject' => 'shop', 'meta' => ['account' => 'bao.example.com', 'secrets' => ['secret/shop'], 'settings' => ['DB_PASSWORD'], 'trigger' => $trigger]]);

    expect(ActivityLine::describe($read, true)['after'])->toBe('DB_PASSWORD from secret/shop (OpenBao at bao.example.com), '.$cause);
})->with([
    'a copy' => [AppNodes::TRIGGER, 'as a copy kept in step with its app'],
    'an import' => ['import:12', 'while moving it from another panel'],
    'a push' => [DeployOnPush::TRIGGER, 'after a push to its repository'],
    'a deploy hook' => [DeployHooks::GENERIC, 'from its deploy hook'],
    'anything else' => ['something_new', 'after something new'],
]);

test('a deploy notes each secret’s version, and the app keeps the ones its live deploy read', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $deploy = function () use ($machine): DaemonJob {
        $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
        $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
        SecretRotation::deployed($job);

        return $job;
    };

    $first = $deploy();
    expect(Activity::query()->where('action', 'secret.read')->sole()->meta['versions'])->toBe(['secret/shop' => 3])
        ->and($account->refresh()->setting('apps'))->toBe([$machine->id.':shop' => ['machine' => $machine->id, 'service' => 'shop', 'job' => $first->id, 'versions' => ['secret/shop' => 3], 'newer' => []]])
        // Only version numbers were asked for: no read of the secret without a wrap.
        ->and(collect($bao->calls)->where('path', 'secret/data/shop')->pluck('wrap')->unique()->all())->toBe([(string) SecretReferences::WRAP_TTL]);

    // A new version in OpenBao, deployed: the app runs with that one now.
    $bao->versions['secret/metadata/shop'] = 4;
    $second = $deploy();
    expect($account->refresh()->setting('apps')[$machine->id.':shop'])->toMatchArray(['job' => $second->id, 'versions' => ['secret/shop' => 4]]);
});

test('a deploy whose versions can’t be kept is still reported as finished, and the rest of the report runs', function () {
    secretsBao()->versions = ['secret/metadata/shop' => 3];
    Exceptions::fake();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);

    // Keeping the versions fails, like a lock that timed out.
    Integration::retrieved(fn () => throw new RuntimeException('Lock wait timeout exceeded.'));
    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => [
        'job_id' => $job->id, 'state' => 'succeeded', 'result' => ['pre_deploy_snapshots' => [['service' => 'shop', 'snapshot' => 'snap-1']]],
    ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    Integration::flushEventListeners();

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Lock wait timeout exceeded.');
    expect($job->refresh()->state)->toBe('succeeded')
        ->and($machine->backups()->where('daemon_job_id', $job->id)->sole()->snapshot)->toBe('snap-1')
        ->and($account->refresh()->setting('apps'))->toBeEmpty();
});

test('a secret named data/x is watched at its own metadata, not the one of the secret x', function () {
    $bao = secretsBao();
    $bao->secrets = ['secret/data/x' => ['KEY' => 'the-secret-x'], 'secret/data/data/x' => ['KEY' => 'the-secret-data-x']];
    $bao->versions = ['secret/metadata/x' => 1, 'secret/metadata/data/x' => 7];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['A' => 'bao://secret/data/data/x#KEY']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    // Kept as it's written, so it reads back as the secret data/x and not x.
    expect($account->refresh()->setting('apps')[$machine->id.':shop']['versions'])->toBe(['secret/data/data/x' => 7]);
});

test('a deploy that failed changes nothing, and a newer one without secrets takes the app off the list', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $live = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $live->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($live);

    $failed = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $failed->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    SecretRotation::deployed($failed);
    expect($account->refresh()->setting('apps')[$machine->id.':shop']['job'])->toBe($live->id);

    $plain = secretsDeploy($machine, ['DB_PASSWORD' => 'a-plain-value']);
    $plain->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($plain);

    expect($account->refresh()->setting('apps'))->toBe([]);
});

test('a newer deploy that reads from another OpenBao takes the app off the first one’s list', function () {
    $bao = secretsBao();
    $bao->secrets['kv/data/shop'] = ['DB_PASSWORD' => 'value-the-panel-never-sees'];
    $bao->versions = ['secret/metadata/shop' => 3, 'kv/metadata/shop' => 7];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $first = secretsAccount($workspace);
    $second = secretsAccount($workspace, mount: 'kv');
    $machine = secretsMachine($workspace);
    foreach (['bao://secret/shop#DB_PASSWORD', 'bao://kv/shop#DB_PASSWORD'] as $reference) {
        $job = secretsDeploy($machine, ['DB_PASSWORD' => $reference]);
        $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
        SecretRotation::deployed($job);
    }

    expect($first->refresh()->setting('apps'))->toBe([])
        ->and($second->refresh()->setting('apps')[$machine->id.':shop'])->toMatchArray(['job' => $job->id, 'versions' => ['kv/shop' => 7], 'newer' => []]);
});

test('a deploy no account knows the app from locks no account', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    secretsAccount($workspace, mount: 'kv');
    $machine = secretsMachine($workspace);
    $transactions = 0;
    Event::listen(TransactionBeginning::class, function () use (&$transactions) {
        $transactions++;
    });

    $plain = secretsDeploy($machine, ['APP_ENV' => 'production']);
    $plain->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $transactions = 0;
    SecretRotation::deployed($plain);
    expect($transactions)->toBe(0);

    // One that reads from the first account locks that one only, and the next plain deploy only that one again.
    $live = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $live->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $transactions = 0;
    SecretRotation::deployed($live);
    expect($transactions)->toBe(1)->and($account->refresh()->setting('apps'))->toHaveKey($machine->id.':shop');
    $transactions = 0;
    SecretRotation::deployed($plain);
    expect($transactions)->toBe(1)->and($account->refresh()->setting('apps'))->toBe([]);
});

test('an older deploy that reports while a newer one is deciding which accounts to lock ends as if it had reported first', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $older = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $older->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $newer = secretsDeploy($machine, ['DB_PASSWORD' => 'a-plain-value']);
    $newer->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();

    // The older deploy's report lands right after the newer one read the accounts, before it skipped this one.
    $pending = $older;
    Integration::retrieved(function () use (&$pending) {
        if ($pending !== null) {
            $job = $pending;
            $pending = null;
            SecretRotation::deployed($job);
        }
    });
    SecretRotation::deployed($newer);
    $pending = null;

    // The same as the newer deploy being handled first: the account keeps the older deploy's versions.
    expect($account->refresh()->setting('apps')[$machine->id.':shop']['job'])->toBe($older->id);

    // The app's next deploy clears it.
    $next = secretsDeploy($machine, ['DB_PASSWORD' => 'a-plain-value']);
    $next->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($next);
    expect($account->refresh()->setting('apps'))->toBe([]);
});

test('a deploy that is refused leaves no read in the activity log', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['API_KEY' => 'bao://secret/missing#key']))->toThrow(RuntimeException::class);

    expect(Activity::query()->where('action', 'secret.read')->exists())->toBeFalse();
});

test('a deploy the gateway turns down leaves no read in the activity log', function () {
    FakeOpenBao::install()->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'value-the-panel-never-sees']];
    Http::fake(['127.0.0.1:8090/*/control' => Http::response(['ok' => true]), '127.0.0.1:8090/*/commands' => Http::response(['error' => 'busy'], 500)]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, 'The gateway could not queue the deploy job.');

    expect(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(Activity::query()->where('action', 'secret.read')->exists())->toBeFalse();
});

test('an AppRole account signs in for the wrapped reads in its namespace, then gives its token back', function () {
    $bao = secretsBao();
    $bao->secrets = ['apps/shop/db' => ['password' => 'value-the-panel-never-sees'], 'apps/shop/mail' => ['key' => 'value-the-panel-never-sees']];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'namespace' => 'team-a', 'auth_mount' => 'approle'], mount: 'apps', kv: 1);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://apps/shop/db#password', 'MAIL_KEY' => 'bao://apps/shop/mail#key']);

    [$sent] = secretsSent();
    expect($sent['secrets'])->toBe([
        'address' => 'https://bao.example.com:8200',
        'namespace' => 'team-a',
        'kv' => 1,
        'wraps' => [['token' => 's.wrap-1', 'expires_at' => SECRETS_EXPIRE, 'env' => ['DB_PASSWORD' => 'password']], ['token' => 's.wrap-2', 'expires_at' => SECRETS_EXPIRE, 'env' => ['MAIL_KEY' => 'key']]],
    ])
        ->and($bao->called())->toBe(['POST auth/approle/login', 'GET apps/shop/db', 'GET apps/shop/mail', 'POST auth/token/revoke-self'])
        ->and($bao->calls[1])->toMatchArray(['token' => FakeOpenBao::LOGIN_TOKEN, 'namespace' => 'team-a', 'wrap' => '180'])
        ->and(json_encode($sent))->not->toContain(FakeOpenBao::LOGIN_TOKEN)->not->toContain(FakeOpenBao::SECRET_ID);
});

test('a deploy without references is sent as before, and OpenBao isn’t asked anything', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    secretsDeploy(secretsMachine($workspace, deploySecrets: false), ['APP_ENV' => 'production', 'DOCS' => 'see bao://secret/shop#KEY']);

    [$sent] = secretsSent();
    expect($sent['env'])->toBe(['APP_ENV' => 'production', 'DOCS' => 'see bao://secret/shop#KEY'])
        ->and($sent)->not->toHaveKey('secrets')
        ->and($bao->calls)->toBe([]);
});

test('a deploy that can’t get its secrets is refused with the reason, and nothing is sent', function (Closure $arrange, array $env, string $message) {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $arranged = $arrange($workspace, $bao);
    $machine = $arranged instanceof Machine ? $arranged : secretsMachine($workspace);

    // A build that is given SITE_KEY, as a Dockerfile app's build is when the setting's Build switch is on.
    $build = ['build' => ['method' => 'dockerfile', 'args' => ['SITE_KEY' => 'bao://secret/shop#site']]];
    expect(fn () => secretsDeploy($machine, $env, isset($env['APP_ENV']) ? $build : []))->toThrow(RuntimeException::class, $message);

    $job = DaemonJob::query()->sole();
    expect($job->state)->toBe('refused')
        ->and($job->error['message'])->toBe($message)
        ->and(secretsSent())->toBe([]);
})->with([
    'a daemon that can’t fetch secrets yet' => [
        fn (Workspace $w) => tap(secretsMachine($w, deploySecrets: false), fn () => secretsAccount($w)),
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.',
    ],
    'a reference outside the connected mount' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://kv/shop#DB_PASSWORD'],
        'DB_PASSWORD points at kv/shop, which isn’t in the mount of a connected OpenBao. Start it with the mount, like bao://secret/shop#KEY.',
    ],
    'a reference that isn’t one' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://secret/shop'],
        'DB_PASSWORD isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.',
    ],
    'a reference with a newline at the end' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => "bao://secret/shop#DB_PASSWORD\n"],
        'DB_PASSWORD has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.',
    ],
    'a reference with a newline before its key' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => "bao://secret/shop\n#DB_PASSWORD"],
        'DB_PASSWORD isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.',
    ],
    'a reference pasted with a space in front' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => ' bao://secret/shop#DB_PASSWORD'],
        'DB_PASSWORD has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.',
    ],
    'a reference pasted in quotes' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => '"bao://secret/shop#DB_PASSWORD"'],
        'DB_PASSWORD has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.',
    ],
    'a key longer than machines take' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://secret/shop#'.str_repeat('k', 129)],
        'DB_PASSWORD isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.',
    ],
    'a path longer than machines take' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://secret/'.str_repeat('p', 501).'#DB_PASSWORD'],
        'DB_PASSWORD points at a secret path longer than 507 characters, which machines can’t take. Use a shorter path.',
    ],
    'a reference only the build would get' => [
        fn (Workspace $w) => secretsAccount($w),
        ['APP_ENV' => 'production'],
        'SITE_KEY points at a secret in OpenBao, and only the running app gets those, not its build. Tick Runtime for it, or give the build a plain value.',
    ],
    'a secret OpenBao doesn’t have' => [
        fn (Workspace $w) => secretsAccount($w),
        ['API_KEY' => 'bao://secret/missing#key'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). It has no secret at secret/data/missing, which API_KEY points at.',
    ],
    'a secret the sign-in can’t read' => [
        function (Workspace $w, FakeOpenBao $bao) {
            secretsAccount($w);
            $bao->unreadable = ['secret/data/shop'];
        },
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). Its sign-in can’t read the secret for DB_PASSWORD. Give its policy read on secret/data/shop.',
    ],
    'an OpenBao address with a newline at the end' => [
        fn (Workspace $w) => secretsAccount($w, ['url' => "https://bao.example.com:8200\n"]),
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        "Machines fetch secrets from OpenBao over https at its own address, and https://bao.example.com:8200\n isn’t one. Connect it at an address like https://bao.example.com:8200.",
    ],
    'an OpenBao machines can’t reach over https' => [
        fn (Workspace $w) => secretsAccount($w, ['url' => 'https://bao.example.com:8200/bao']),
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'Machines fetch secrets from OpenBao over https at its own address, and https://bao.example.com:8200/bao isn’t one. Connect it at an address like https://bao.example.com:8200.',
    ],
]);

test('a retried deploy asks for fresh tokens', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $job = secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'failed', 'finished_at' => now()])->save();

    app(DaemonJobQueue::class)->retry($job, $workspace->owner);

    expect(array_column(array_column(array_column(secretsSent(), 'secrets'), 'wraps'), 0))
        ->toBe([['token' => 's.wrap-1', 'expires_at' => SECRETS_EXPIRE, 'env' => ['DB_PASSWORD' => 'DB_PASSWORD']], ['token' => 's.wrap-2', 'expires_at' => SECRETS_EXPIRE, 'env' => ['DB_PASSWORD' => 'DB_PASSWORD']]])
        ->and($bao->wrapped)->toHaveCount(2);
});

test('each token says when it runs out, from OpenBao’s creation time and ttl, and is sent without one OpenBao didn’t date', function (?string $created, ?int $expires) {
    $bao = secretsBao();
    $bao->wrapCreated = $created;
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);

    expect(secretsSent()[0]['secrets']['wraps'])->toBe([array_filter(['token' => 's.wrap-1', 'expires_at' => $expires, 'env' => ['DB_PASSWORD' => 'DB_PASSWORD']], fn (mixed $value) => $value !== null)]);
})->with([
    'nanoseconds, in UTC' => ['2026-12-06T09:00:00.123456789Z', SECRETS_EXPIRE],
    'another offset' => ['2026-12-06T10:00:00+01:00', SECRETS_EXPIRE],
    'not given' => [null, null],
    'not a time' => ['soon', null],
]);

test('a daemon says in its hello whether deploys can carry secrets, and one that leaves it out is never sent them', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace, deploySecrets: false);
    $machine->forceFill(['certificate_serial' => 'abc123'])->save();
    $hello = fn (array $extra) => $this->postJson('/api/gateway/hello', [
        'serial' => 'abc123',
        'hello' => ['machine_id' => $machine->uid, 'daemon_version' => '0.2.0', 'supported_majors' => [1], 'facts' => ['hostname' => 'web-1'], ...$extra],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    $hello(['deploy_secrets' => true]);
    expect($machine->refresh()->deploy_secrets)->toBeTrue();
    secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    expect(secretsSent())->toHaveCount(1);

    // The same machine on an older daemon again: nothing in its hello, so the next deploy is refused.
    $hello([]);
    expect($machine->refresh()->deploy_secrets)->toBeFalse()
        ->and(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))
        ->toThrow(RuntimeException::class, 'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.')
        ->and(secretsSent())->toHaveCount(1);
});

test('a daemon that says in its hello it checks where a token was made is sent each token’s path, and one that leaves it out isn’t', function () {
    $bao = secretsBao();
    $bao->secrets['secret/data/apps/web'] = ['KEY' => 'the-web-key'];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $machine->forceFill(['certificate_serial' => 'abc123'])->save();
    $hello = fn (array $extra) => $this->postJson('/api/gateway/hello', [
        'serial' => 'abc123',
        'hello' => ['machine_id' => $machine->uid, 'daemon_version' => '0.2.0', 'supported_majors' => [1], 'facts' => ['hostname' => 'web-1'], 'deploy_secrets' => true, ...$extra],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    $env = ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'WEB_KEY' => 'bao://secret/apps/web#KEY'];

    // A daemon from before the check: no path, as before.
    $hello([]);
    expect($machine->refresh()->deploy_secrets_path)->toBeFalse();
    secretsDeploy($machine, $env);
    expect(array_map(fn (array $wrap) => array_key_exists('path', $wrap), secretsSent()[0]['secrets']['wraps']))->toBe([false, false]);

    // One that checks it: each token with the API path it was made by reading, the same as OpenBao's creation_path.
    $hello(['deploy_secrets_path' => true]);
    expect($machine->refresh()->deploy_secrets_path)->toBeTrue();
    secretsDeploy($machine, $env);
    expect(array_column(secretsSent()[1]['secrets']['wraps'], 'path'))->toBe(['secret/data/shop', 'secret/data/apps/web'])
        ->and(array_column(secretsSent()[1]['secrets']['wraps'], 'env'))->toBe([['DB_PASSWORD' => 'DB_PASSWORD'], ['WEB_KEY' => 'KEY']]);

    // The longest path a reference can have fits what the daemon takes, data/ and all.
    $longest = str_repeat('p', SecretReferences::MAX_PATH - strlen('secret/'));
    $bao->secrets['secret/data/'.$longest] = ['KEY' => 'the-long-key'];
    secretsDeploy($machine, ['LONG_KEY' => 'bao://secret/'.$longest.'#KEY']);
    expect(strlen(secretsSent()[2]['secrets']['wraps'][0]['path']))->toBe(512);

    // The same machine on an older daemon again, whose hello leaves it out, stops getting it.
    $hello([]);
    expect($machine->refresh()->deploy_secrets_path)->toBeFalse();
    secretsDeploy($machine, $env);
    expect(array_map(fn (array $wrap) => array_key_exists('path', $wrap), secretsSent()[3]['secrets']['wraps']))->toBe([false, false]);
});

test('a machine that isn’t sent secrets is told which side to update, once the first daemon release that says so is known', function (?string $since, string $version, string $message) {
    secretsBao();
    config()->set('daemon.deploy_secrets_since', $since);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace, deploySecrets: false);
    $machine->forceFill(['daemon_version' => $version])->save();

    expect(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, $message)
        ->and(DaemonJob::query()->sole()->error['message'])->toBe($message)
        ->and(secretsSent())->toBe([]);
})->with([
    // The daemon says deploy_secrets from 0.1.1-pre.60, so one at or past it lost it on the way: the gateway is older.
    'a daemon that says it, through a gateway that drops it' => ['0.1.1-pre.60', '0.1.1-pre.61', 'This machine’s daemon can fetch secrets from OpenBao, but the gateway between it and ServerOS is older and leaves that out. Update the gateway, then deploy again.'],
    'a daemon older than that' => ['0.1.1-pre.60', '0.1.1-pre.59', 'This machine’s daemon can’t fetch secrets from OpenBao yet. Update it, then deploy again.'],
    'a daemon version the panel can’t read' => ['0.1.1-pre.60', 'nightly', 'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.'],
    // Built from source, it may be from before the capability or after it: only a release number says.
    'a build made on the machine' => ['0.1.1-pre.60', '0.1.1-pre.61-local', 'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.'],
    'no release known to say it yet' => [null, '0.1.1-pre.61', 'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.'],
]);

test('a token something else unwrapped first is in the activity log by app, machine and setting, and other events are left alone', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    $event = fn (string $kind) => ['v' => 1, 'kind' => 'event', 'payload' => [
        'kind' => $kind, 'severity' => 'warning', 'summary' => 'A one-time OpenBao token for API_KEY, DB_PASSWORD was already used before this machine could unwrap it',
        'detail' => 'OpenBao at bao.example.com:8200 turned the token down before it ran out.', 'service' => 'shop',
        'data' => ['host' => 'bao.example.com:8200', 'settings' => 'API_KEY,DB_PASSWORD'],
    ]];

    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [$event('secret_token_used'), $event('disk_threshold')]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    $used = Activity::query()->sole();
    expect($used)->action->toBe('secret.token_used')->subject->toBe('shop')->machine_id->toBe($machine->id)->user_id->toBeNull()
        ->and($used->meta)->toMatchArray(['host' => 'bao.example.com:8200', 'settings' => ['API_KEY', 'DB_PASSWORD']])
        ->and(ActivityLine::describe($used, true))->toMatchArray([
            'verb' => 'found a one-time OpenBao token already used for',
            'subject' => 'shop',
            'after' => '(API_KEY, DB_PASSWORD from OpenBao at bao.example.com:8200). Something else unwrapped it first, so the deploy stopped. OpenBao’s audit log shows who.',
            'tone' => 'bad',
        ]);
});

test('a machine can’t fill the activity log by changing the app it names: only a few names the panel never deployed there get an entry', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    $other = secretsMachine($workspace);
    foreach ([[$machine, 'shop'], [$machine, 'blog'], [$other, 'made-up-0']] as [$on, $service]) {
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $on->id, 'kind' => 'deploy', 'service' => $service, 'state' => 'failed', 'log' => [], 'command' => ['job' => ['type' => 'deploy', 'service' => $service]]]);
    }
    $used = fn (Machine $on, string $service) => SecretReferences::tokenUsed($on, ['kind' => 'secret_token_used', 'service' => $service, 'data' => ['host' => 'bao.example.com:8200', 'settings' => 'DB_PASSWORD']]);

    // Twenty names it was never sent a deploy for, one of them deployed on another machine: the first few get an entry, each once.
    foreach ([...range(0, 19), 0, 1] as $i) {
        $used($machine, "made-up-{$i}");
    }
    expect(Activity::query()->pluck('subject')->all())->toBe(['made-up-0', 'made-up-1', 'made-up-2', 'made-up-3', 'made-up-4'])
        ->and(SecretReferences::TOKEN_USED_UNNAMED)->toBe(5);

    // Each app it was sent a deploy for gets its own entry, once.
    $used($machine, 'shop');
    $used($machine, 'shop');
    $used($machine, 'blog');
    expect(Activity::query()->orderBy('id')->pluck('subject')->all())->toBe(['made-up-0', 'made-up-1', 'made-up-2', 'made-up-3', 'made-up-4', 'shop', 'blog']);

    // An app's deploy from long ago doesn't count, and a new window starts after 5 minutes.
    DaemonJob::query()->where('service', 'blog')->update(['updated_at' => now()->subDays(2)]);
    $this->travel(10)->minutes();
    $used($machine, 'blog');
    $used($machine, 'made-up-5');
    expect(Activity::query()->orderBy('id')->pluck('subject')->all())->toBe(['made-up-0', 'made-up-1', 'made-up-2', 'made-up-3', 'made-up-4', 'shop', 'blog', 'blog', 'made-up-5']);
});

test('two apps the panel can’t name each get an entry from the same machine within 5 minutes', function () {
    $machine = secretsMachine(Workspace::factory()->onPlan(Plan::Pro)->create());
    $used = fn (string $service) => SecretReferences::tokenUsed($machine, ['kind' => 'secret_token_used', 'service' => $service, 'data' => ['host' => 'bao.example.com:8200', 'settings' => 'DB_PASSWORD']]);

    $used('shop');
    $used('blog');
    $used('shop');

    expect(Activity::query()->orderBy('id')->pluck('subject')->all())->toBe(['shop', 'blog']);
});

test('an app’s database is never found from a setting that points at a secret', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:pg', 'name' => 'secret', 'kind' => 'database', 'ports' => [5432], 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']]]]])->save();

    // Read as a URL, bao://secret/shop#url is at the host secret, which is the database's name here.
    expect(AppDatabase::detect($machine, ['DATABASE_URL' => 'bao://secret/shop#url', 'DB_HOST' => 'bao://secret/shop#host']))->toBeNull()
        ->and(AppDatabase::detect($machine, ['DATABASE_URL' => 'postgres://app:pw@secret:5432/app'])['key'] ?? null)->toBe('docker:pg');
});

test('a build is never given a reference, only the running app its value', function () {
    $bao = secretsBao();
    $bao->secrets['secret/data/shop']['site'] = 'value-the-panel-never-sees';
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $file = BuildSettings::BUILD_ENV_FILE;

    $job = secretsDeploy(secretsMachine($workspace), ['NEXT_PUBLIC_SITE' => 'bao://secret/shop#site', 'NEXT_PUBLIC_NAME' => 'Shop'], [
        'build' => ['method' => 'dockerfile', 'args' => ['NEXT_PUBLIC_SITE' => 'bao://secret/shop#site', 'NEXT_PUBLIC_NAME' => 'Shop']],
        'files' => [$file => "NEXT_PUBLIC_NAME=\"Shop\"\nNEXT_PUBLIC_SITE=\"bao://secret/shop#site\"\n"],
    ]);

    [$sent] = secretsSent();
    expect($sent['build']['args'])->toBe(['NEXT_PUBLIC_NAME' => 'Shop'])
        ->and($sent['files'][$file])->toBe("NEXT_PUBLIC_NAME=\"Shop\"\n")
        ->and($sent['env'])->toBe(['NEXT_PUBLIC_NAME' => 'Shop'])
        ->and($sent['secrets']['wraps'][0]['env'])->toBe(['NEXT_PUBLIC_SITE' => 'site'])
        // The job keeps what was asked for: it's only left out as it goes to the machine.
        ->and($job->fresh()->command['job']['build']['args']['NEXT_PUBLIC_SITE'])->toBe('bao://secret/shop#site');

    // A build that held nothing else is sent an empty list, never none, as BuildSettings sends one.
    secretsDeploy(secretsMachine($workspace), ['SITE' => 'bao://secret/shop#site'], ['build' => ['method' => 'dockerfile', 'args' => ['SITE' => 'bao://secret/shop#site']]]);
    expect(json_decode(collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))->last()->body())->command->job->build->args)->toEqual((object) []);
});

test('a namespace longer than machines take is refused when connecting', function () {
    expect(fn () => (new OpenBaoProvider)->verify(['url' => 'https://bao.example.com:8200', 'secret' => FakeOpenBao::TOKEN, 'namespace' => str_repeat('a', 257)]))
        ->toThrow(fn (IntegrationFailed $e) => expect($e->field)->toBe('namespace'));
});

test('an OpenBao that never answers holds a deploy for one short try, then it is refused', function (array $credentials, string $hangs) {
    $bao = secretsBao();
    $bao->hanging = [$hangs];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, $credentials);
    $machine = secretsMachine($workspace);
    $timeouts = [];
    // What each request to OpenBao was allowed, as Guzzle is handed it.
    Http::globalMiddleware(function (callable $handler) use (&$timeouts) {
        return function ($request, array $options) use ($handler, &$timeouts) {
            if (str_contains((string) $request->getUri(), '/v1/')) {
                $timeouts[] = $options['timeout'] ?? null;
            }

            return $handler($request, $options);
        };
    });

    expect(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, 'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com).');

    expect(collect($bao->calls)->where('path', $hangs)->count())->toBe(1)
        ->and(array_unique($timeouts))->toBe([OpenBaoClient::QUICK_TIMEOUT])
        ->and(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(secretsSent())->toBe([]);
    Sleep::assertNeverSlept();
})->with([
    'the wrapped read' => [[], 'secret/data/shop'],
    'the AppRole sign-in' => [['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle'], 'auth/approle/login'],
]);

test('a deploy refused as it is sent never mints a token, since tokens are asked for last', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    // A private repository on a daemon too old to be given its token: GitHubAppTest's set-up, refused as the repository token is added.
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    config()->set('services.github_app', ['id' => '12345', 'slug' => 'serveros', 'client_id' => 'Iv1.abc', 'client_secret' => 'shh', 'private_key' => base64_encode($pem)]);
    config()->set('daemon.repo_token_since', '9.0.0');
    $workspace->githubInstallations()->create(['installation_id' => 777, 'account_login' => 'acme', 'account_type' => 'Organization']);
    Http::fake(['api.github.com/app/installations/777/access_tokens' => Http::response(['token' => 'ghs_deploy'], 201)]);
    $machine = secretsMachine($workspace);

    expect(fn () => app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, [
        'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('a', 40), 'env' => ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
    ]))->toThrow(RuntimeException::class, 'daemon is too old to deploy private repositories');

    expect($bao->wrapped)->toBe([])
        ->and($bao->calls)->toBe([])
        ->and(DaemonJob::query()->sole()->state)->toBe('refused');
});

test('a deploy whose settings are all references still sends its settings as a map', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);

    $body = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))->sole()->body();
    expect($body)->toContain('"env":{}');
});

test('a daemon that says a token was used again and again gets one entry per app and machine every 5 minutes', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    foreach (['shop', 'blog'] as $service) {
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'service' => $service, 'state' => 'failed', 'log' => [], 'command' => ['job' => ['type' => 'deploy', 'service' => $service]]]);
    }
    $used = fn (string $service) => test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'event', 'payload' => [
        'kind' => 'secret_token_used', 'severity' => 'warning', 'summary' => 'A one-time OpenBao token was already used', 'service' => $service,
        'data' => ['host' => 'bao.example.com:8200', 'settings' => 'DB_PASSWORD'],
    ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    $entries = fn () => Activity::query()->where('action', 'secret.token_used')->pluck('subject')->all();

    $used('shop');
    $used('shop');
    $used('shop');
    // Another app on the same machine is its own entry.
    $used('blog');
    expect($entries())->toBe(['shop', 'blog']);

    $this->travel(SecretReferences::TOKEN_USED_QUIET + 1)->seconds();
    $used('shop');
    expect($entries())->toBe(['shop', 'blog', 'shop']);
});

test('a proxy that drops the wrap header gets the deploy refused, and the plain value it let through is kept nowhere', function () {
    $bao = secretsBao();
    $bao->dropsWrapHeader = true;
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged) {
        $logged[] = $message->message.json_encode($message->context);
    });
    Exceptions::fake();

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))
        ->toThrow(RuntimeException::class, 'OpenBao answered without a one-time token for the secret. Check nothing between ServerOS and OpenBao drops the X-Vault-Wrap-TTL header.');

    // OpenBao did answer with the value: the panel read it and threw it away.
    expect(collect($bao->calls)->where('path', 'secret/data/shop')->count())->toBe(1)
        ->and(secretsSent())->toBe([]);
    $kept = json_encode([DaemonJob::query()->get()->toArray(), Activity::query()->get()->toArray(), $logged]);
    expect($kept)->not->toContain('value-the-panel-never-sees');
    Exceptions::assertNothingReported();
});

test('a deploy reading many secrets from a slow OpenBao waits 20 seconds in all, then it is refused', function (array $credentials) {
    $bao = secretsBao();
    $env = [];
    foreach (range(1, 10) as $n) {
        $bao->secrets["secret/data/app{$n}"] = ['KEY' => 'value-the-panel-never-sees'];
        $env["SETTING_{$n}"] = "bao://secret/app{$n}#KEY";
    }
    // Each call answers, just before its own 5 second timeout would.
    $bao->takes = 4;
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, $credentials);
    $machine = secretsMachine($workspace);
    $timeouts = [];
    Http::globalMiddleware(function (callable $handler) use (&$timeouts) {
        return function ($request, array $options) use ($handler, &$timeouts) {
            if (str_contains((string) $request->getUri(), '/v1/')) {
                $timeouts[] = $options['timeout'] ?? null;
            }

            return $handler($request, $options);
        };
    });
    $this->freezeTime();

    expect(fn () => secretsDeploy($machine, $env))->toThrow(RuntimeException::class, 'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). OpenBao took longer than 20 seconds in all to answer for this deploy. Check it’s answering quickly, then deploy again.');

    // Five calls of 4 seconds fill the 20: the last is given only what was left, and nothing is asked after it, not even to give the token back.
    expect($timeouts)->toBe([5, 5, 5, 5, 4.0])
        ->and(count($bao->calls))->toBe(5)
        ->and($bao->called())->not->toContain('POST auth/token/revoke-self')
        ->and(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(secretsSent())->toBe([]);
    // Well inside the 3 minutes a token lasts, so the first one is still good when the job goes.
    expect(OpenBaoClient::DEADLINE)->toBeLessThan(SecretReferences::WRAP_TTL / 2);
})->with([
    'a token' => [[]],
    'an AppRole' => [['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle']],
]);

test('a deploy reading many secrets inside the 20 seconds is sent, and an AppRole gives its token back', function () {
    $bao = secretsBao();
    $env = [];
    foreach (range(1, 6) as $n) {
        $bao->secrets["secret/data/app{$n}"] = ['KEY' => 'value-the-panel-never-sees'];
        $env["SETTING_{$n}"] = "bao://secret/app{$n}#KEY";
    }
    $bao->takes = 1;
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle']);
    $this->freezeTime();

    secretsDeploy(secretsMachine($workspace), $env);

    // The sign-in, each secret's version and wrapped read, and the revoke: 14 seconds.
    expect($bao->called())->toHaveCount(14)
        ->and(end($bao->calls)['path'])->toBe('auth/token/revoke-self')
        ->and(secretsSent()[0]['secrets']['wraps'])->toHaveCount(6);
});

test('with no OpenBao connected, a value that starts with bao:// is a plain value and goes as it is', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace, deploySecrets: false);

    secretsDeploy($machine, ['NOTE' => 'bao://secret/shop#DB_PASSWORD', 'SITE_KEY' => ' bao://x'], ['build' => ['method' => 'dockerfile', 'args' => ['SITE_KEY' => ' bao://x']]]);

    $job = secretsSent()[0];
    expect($job['env'])->toBe(['NOTE' => 'bao://secret/shop#DB_PASSWORD', 'SITE_KEY' => ' bao://x'])
        ->and($job['build']['args'])->toBe(['SITE_KEY' => ' bao://x'])
        ->and($job)->not->toHaveKey('secrets')
        ->and($bao->calls)->toBe([]);
});

test('a build argument that is a reference pasted in quotes is refused, not given to the build as text', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['APP_ENV' => 'production'], ['build' => ['method' => 'dockerfile', 'args' => ['SITE_KEY' => "'bao://secret/shop#site'"]]]))
        ->toThrow(RuntimeException::class, 'SITE_KEY has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.');
    expect(secretsSent())->toBe([]);
});

/** A resolver that counts its lookups of OpenBao's host, each taking $takes seconds on the app's clock. */
function countingResolver(float $takes = 0): HostResolver
{
    $resolver = new class extends HostResolver
    {
        public int $lookups = 0;

        public float $takes = 0;

        protected function addresses(string $host): array
        {
            if ($host === 'bao.example.com') {
                $this->lookups++;
                if ($this->takes > 0) {
                    Carbon::setTestNow(Carbon::now()->addMilliseconds((int) round($this->takes * 1000)));
                }
            }

            return ['93.184.215.14'];
        }
    };
    $resolver->takes = $takes;
    app()->instance(HostResolver::class, $resolver);

    return $resolver;
}

test('a deploy looks OpenBao’s host up once, however many calls it makes', function () {
    $bao = secretsBao();
    $bao->secrets['secret/data/web'] = ['KEY' => 'value-the-panel-never-sees'];
    $bao->secrets['secret/data/api'] = ['KEY' => 'value-the-panel-never-sees'];
    $resolver = countingResolver();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle']);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'WEB' => 'bao://secret/web#KEY', 'API' => 'bao://secret/api#KEY']);

    // The sign-in, each secret's version and wrapped read, and the revoke, all pinned to one lookup.
    expect($bao->called())->toHaveCount(8)
        ->and($resolver->lookups)->toBe(1)
        ->and(secretsSent())->toHaveCount(1);
});

test('a lookup of OpenBao’s host that ends after the deadline refuses the deploy before anything is sent', function () {
    $bao = secretsBao();
    $resolver = countingResolver(takes: OpenBaoClient::DEADLINE + 5);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $this->freezeTime();

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))
        ->toThrow(RuntimeException::class, 'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). OpenBao took longer than 20 seconds in all to answer for this deploy. Check it’s answering quickly, then deploy again.');

    expect($resolver->lookups)->toBe(1)
        ->and($bao->calls)->toBe([])
        ->and(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(secretsSent())->toBe([]);
});

test('no lookup of OpenBao’s host is started once the deadline has passed', function () {
    $bao = secretsBao();
    $resolver = countingResolver();

    expect(fn () => (new OpenBaoClient('https://bao.example.com:8200', FakeOpenBao::TOKEN))->quick(within: 0)->wrapped('secret/data/shop', SecretReferences::WRAP_TTL))
        ->toThrow(IntegrationFailed::class, 'OpenBao took longer than 20 seconds in all to answer for this deploy.');

    expect($resolver->lookups)->toBe(0)
        ->and($bao->calls)->toBe([]);
});
