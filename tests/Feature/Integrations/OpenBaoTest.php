<?php

use App\Models\Activity;
use App\Models\Integration;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeOpenBao;

beforeEach(function () {
    Sleep::fake();
    $this->withoutDefer();

    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return str_ends_with($host, '.internal') ? ['10.9.9.9'] : ['93.184.215.14'];
        }
    });
});

/** @param  array<string, string|null>  $credentials */
function openBaoConnect(Workspace $workspace, array $credentials = [], ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? $workspace->owner)
        ->from($workspace->url('/integrations'))
        ->post($workspace->url('/integrations/connect/openbao'), ['credentials' => [
            'url' => 'https://bao.example.com:8200',
            'secret' => FakeOpenBao::TOKEN,
            ...$credentials,
        ]]);
}

function openBaoMember(Workspace $workspace, string $role): User
{
    $user = User::factory()->create();
    $workspace->members()->attach($user, ['role' => $role]);

    return $user;
}

test('connecting OpenBao with a token checks the mount, keeps the token encrypted and shows what it found', function () {
    $bao = FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['url' => 'bao.example.com:8200/v1/', 'mount' => '/secret/'])->assertSessionHasNoErrors()->assertRedirect();

    $integration = Integration::query()->sole();
    expect($integration->label)->toBe('bao.example.com')
        ->and($integration->credential('secret'))->toBe(FakeOpenBao::TOKEN)
        ->and($integration->credential('url'))->toBe('https://bao.example.com:8200')
        ->and($integration->credential('mount'))->toBe('secret')
        ->and(DB::table('integrations')->value('credentials'))->not->toContain(FakeOpenBao::TOKEN)
        ->and($integration->meta)->toMatchArray([
            'address' => 'https://bao.example.com:8200', 'version' => '2.4.1', 'cluster' => 'bao-prod', 'auth' => 'token',
            'mount' => 'secret', 'kv' => 2, 'namespace' => null, 'policies' => 'default, serveros-read', 'expires' => '2027-01-15T10:00:00Z',
        ])
        ->and($bao->called())->toBe(['GET sys/health', 'GET auth/token/lookup-self', 'GET sys/internal/ui/mounts/secret'])
        ->and($bao->calls[0]['token'])->toBeNull();
    Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-Vault-Token', FakeOpenBao::TOKEN) && str_starts_with($r->url(), 'https://bao.example.com:8200/v1/'));

    $activity = Activity::query()->where('action', 'integration.connect')->sole();
    expect(json_encode($activity->meta))->not->toContain(FakeOpenBao::TOKEN);

    $page = $this->actingAs($workspace->owner)->get($workspace->url('/integrations/'.$integration->id))->assertOk();
    $page->assertInertia(fn (Assert $p) => $p
        ->where('integration.summary', 'secret on bao.example.com')
        ->where('provider.capabilities.0.key', 'secrets_mount'));
    expect(json_encode($page->viewData('page')['props']))->not->toContain(FakeOpenBao::TOKEN);
});

test('an AppRole signs in for a short-lived token, in its namespace, and gives it back after the check', function () {
    $bao = FakeOpenBao::install();
    $bao->mounts = ['apps/kv' => ['type' => 'kv', 'options' => null]];
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'mount' => 'apps/kv', 'namespace' => 'team-a/'])
        ->assertSessionHasNoErrors();

    $integration = Integration::query()->sole();
    expect($integration->meta)->toMatchArray(['auth' => 'approle', 'mount' => 'apps/kv', 'kv' => 1, 'namespace' => 'team-a', 'expires' => null])
        ->and($bao->called())->toBe(['GET sys/health', 'POST auth/approle/login', 'GET sys/internal/ui/mounts/apps/kv', 'POST auth/token/revoke-self'])
        ->and($bao->calls[0]['namespace'])->toBeNull()
        ->and($bao->calls[1])->toMatchArray(['namespace' => 'team-a', 'token' => null, 'body' => ['role_id' => FakeOpenBao::ROLE_ID, 'secret_id' => FakeOpenBao::SECRET_ID]])
        ->and($bao->calls[2])->toMatchArray(['namespace' => 'team-a', 'token' => FakeOpenBao::LOGIN_TOKEN])
        ->and(json_encode($integration->meta).DB::table('integrations')->value('credentials'))->not->toContain(FakeOpenBao::SECRET_ID)
        ->and(json_encode($integration->meta))->not->toContain(FakeOpenBao::LOGIN_TOKEN);
});

test('a sign-in OpenBao turns down is never saved', function (array $credentials, string $message) {
    FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, $credentials)->assertSessionHasErrors(['credentials.secret' => $message]);

    expect(Integration::query()->count())->toBe(0);
})->with([
    'a wrong token' => [['secret' => 's.not-the-right-token'], 'OpenBao turned the token down. Check it’s copied in full, hasn’t expired and has the default policy.'],
    'a wrong secret ID' => [['role_id' => FakeOpenBao::ROLE_ID, 'secret' => 'not-the-secret-id'], 'OpenBao turned the role ID and secret ID down. Check both are copied in full and the secret ID hasn’t expired.'],
]);

test('a root token is refused, and an AppRole that signs in as root gives its token back', function () {
    $bao = FakeOpenBao::install();
    $bao->policies = ['root'];
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace)->assertSessionHasErrors(['credentials.secret' => 'That signs in as root. Use an AppRole or token with a policy that only reads your secrets mount.']);
    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID])->assertSessionHasErrors('credentials.secret');

    expect(Integration::query()->count())->toBe(0)
        ->and(end($bao->calls))->toMatchArray(['path' => 'auth/token/revoke-self', 'token' => FakeOpenBao::LOGIN_TOKEN]);
});

test('the mount has to be a key-value mount the sign-in can see', function () {
    $bao = FakeOpenBao::install();
    $bao->mounts['pki'] = ['type' => 'pki', 'options' => null];
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['mount' => 'other'])->assertSessionHasErrors(['credentials.mount' => 'That sign-in can’t read anything in other. Give its policy read on that mount, or check the mount’s path.']);
    openBaoConnect($workspace, ['mount' => 'pki'])->assertSessionHasErrors(['credentials.mount' => 'pki isn’t a key-value mount. Use the mount your secrets are in.']);
    openBaoConnect($workspace, ['mount' => 'secret/data'])->assertSessionHasErrors(['credentials.mount' => 'secret/data is inside the mount secret. Use secret.']);
    openBaoConnect($workspace, ['mount' => '../sys'])->assertSessionHasErrors(['credentials.mount' => 'Use the mount’s path, like secret or apps/kv.']);
    openBaoConnect($workspace, ['namespace' => 'team a'])->assertSessionHasErrors(['credentials.namespace' => 'Use the namespace’s path, like team-a or team-a/prod.']);

    expect(Integration::query()->count())->toBe(0);
});

test('a sealed OpenBao, or one that isn’t set up, says so before any sign-in is sent', function (string $state, string $message) {
    $bao = FakeOpenBao::install();
    $bao->sealed = $state === 'sealed';
    $bao->initialized = $state !== 'new';
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace)->assertSessionHasErrors(['credentials.url' => $message]);

    expect($bao->called())->toBe(['GET sys/health']);
})->with([
    ['sealed', 'That OpenBao is sealed. Unseal it, then try again.'],
    ['new', 'That OpenBao isn’t set up yet. Initialize it, then try again.'],
]);

test('an OpenBao address in a private network, or one that isn’t https, is refused before anything is sent', function (string $url) {
    FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['url' => $url])->assertSessionHasErrors('credentials.url');

    expect(Integration::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'plain http' => ['http://bao.example.com:8200'],
    'loopback' => ['https://127.0.0.1:8200'],
    'a private address' => ['https://10.0.0.7:8200'],
    'link local' => ['https://169.254.169.254'],
    'a name that points inside' => ['https://bao.internal:8200'],
]);

test('a self-hosted panel can reach its own OpenBao on a private address when it allows that', function () {
    config()->set('serveros.edition', 'self-hosted');
    config()->set('monitors.allow_private', true);
    $bao = FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['url' => 'http://10.0.0.7:8200'])->assertSessionHasNoErrors();

    expect(Integration::query()->sole()->credential('url'))->toBe('http://10.0.0.7:8200')
        ->and($bao->calls[0]['host'])->toBe('10.0.0.7');
});

test('only people who manage settings connect OpenBao, and Check again marks an account that lost its mount as failing', function () {
    $bao = FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, as: openBaoMember($workspace, 'member'))->assertForbidden();
    openBaoConnect($workspace, as: openBaoMember($workspace, 'admin'))->assertSessionHasNoErrors();
    $integration = Integration::query()->sole();

    $bao->mounts = [];
    $this->actingAs($workspace->owner)->post($workspace->url('/integrations/'.$integration->id.'/check'))->assertRedirect();

    expect($integration->refresh()->status)->toBe(Integration::FAILING)
        ->and($integration->last_error)->toBe('That sign-in can’t read anything in secret. Give its policy read on that mount, or check the mount’s path.');
});
