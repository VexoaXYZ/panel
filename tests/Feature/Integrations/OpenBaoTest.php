<?php

use App\Models\Activity;
use App\Models\Integration;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Integrations\OpenBao\OpenBaoProvider;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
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
    'a wrong secret ID' => [['role_id' => FakeOpenBao::ROLE_ID, 'secret' => 'not-the-secret-id'], 'OpenBao turned the role ID and secret ID down. Check both are copied in full and the secret ID hasn’t expired or run out of uses.'],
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

    openBaoConnect($workspace, ['mount' => 'other'])->assertSessionHasErrors(['credentials.mount' => 'That sign-in can’t see other. Give its policy read on that mount, or check the mount’s path.']);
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
        ->and($integration->last_error)->toBe('That sign-in can’t see secret. Give its policy read on that mount, or check the mount’s path.');
});

test('an AppRole turned on at another path signs in there, and the account says where', function () {
    $bao = FakeOpenBao::install();
    $bao->approle = 'apps/approle';
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => '/apps/approle/'])->assertSessionHasNoErrors();

    $integration = Integration::query()->sole();
    expect($integration->credential('auth_mount'))->toBe('apps/approle')
        ->and($integration->meta)->toMatchArray(['auth' => 'approle', 'auth_mount' => 'apps/approle'])
        ->and($bao->called())->toBe(['GET sys/health', 'POST auth/apps/approle/login', 'GET sys/internal/ui/mounts/secret', 'POST auth/token/revoke-self']);
    $this->actingAs($workspace->owner)->get($workspace->url('/integrations/'.$integration->id))
        ->assertInertia(fn (Assert $p) => $p->where('integration.facts', fn ($facts) => collect($facts)->contains(['label' => 'Signs in with', 'value' => 'AppRole at auth/apps/approle'])));

    $this->actingAs($workspace->owner)->post($workspace->url('/integrations/'.$integration->id.'/check'))->assertRedirect();
    expect($integration->refresh()->status)->not->toBe(Integration::FAILING)
        ->and($bao->calls[5]['path'])->toBe('auth/apps/approle/login');
});

test('the AppRole path has to be a path', function (string $path) {
    $bao = FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => $path])
        ->assertSessionHasErrors(['credentials.auth_mount' => 'Use the AppRole’s path, like approle or apps-approle.']);

    expect($bao->calls)->toBe([]);
})->with(['a way out' => ['../sys'], 'a space' => ['app role'], 'a query' => ['approle?x=1'], 'a dot segment' => ['apps/./approle']]);

test('an OpenBao with no AppRole at the path says so on the AppRole path, not that the IDs are wrong', function (?string $approle, string $path) {
    $bao = FakeOpenBao::install();
    $bao->approle = $approle;
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID])
        ->assertSessionHasErrors(['credentials.auth_mount' => "OpenBao has no AppRole sign-in at auth/{$path}. Turn AppRole on there, or check the AppRole path and the namespace."])
        ->assertSessionDoesntHaveErrors('credentials.secret');

    expect(Integration::query()->count())->toBe(0)
        ->and(end($bao->calls))->toMatchArray(['path' => 'auth/approle/login', 'token' => null]);
})->with([
    'AppRole isn’t turned on' => [null, 'approle'],
    'AppRole is at another path' => ['apps-approle', 'approle'],
]);

test('a namespace OpenBao doesn’t have is said on the namespace, for an AppRole and a token alike', function (array $credentials, string $call) {
    $bao = FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, [...$credentials, 'namespace' => 'team-b'])
        ->assertSessionHasErrors(['credentials.namespace' => 'OpenBao has no namespace team-b. Check its path, or leave it empty for the root namespace.'])
        ->assertSessionDoesntHaveErrors(['credentials.secret', 'credentials.role_id', 'credentials.auth_mount']);

    expect(Integration::query()->count())->toBe(0)
        ->and(end($bao->calls))->toMatchArray(['path' => $call, 'namespace' => 'team-b']);
})->with([
    'an AppRole' => [['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID], 'auth/approle/login'],
    'a token' => [[], 'auth/token/lookup-self'],
]);

test('a token signs in and checks the mount in its namespace', function () {
    $bao = FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['namespace' => '/team-a/'])->assertSessionHasNoErrors();

    expect(Integration::query()->sole()->meta)->toMatchArray(['auth' => 'token', 'auth_mount' => null, 'namespace' => 'team-a'])
        ->and(array_column($bao->calls, 'namespace'))->toBe([null, 'team-a', 'team-a']);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/auth/token/lookup-self') && $r->hasHeader('X-Vault-Namespace', 'team-a') && $r->hasHeader('X-Vault-Token', FakeOpenBao::TOKEN));
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sys/internal/ui/mounts/secret') && $r->hasHeader('X-Vault-Namespace', 'team-a'));
    Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sys/health') && $r->hasHeader('X-Vault-Namespace'));
});

test('the token an AppRole signed in for is given back when the mount check fails', function (string $mount, string $message) {
    $bao = FakeOpenBao::install();
    $bao->mounts['pki'] = ['type' => 'pki', 'options' => null];
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'mount' => $mount])
        ->assertSessionHasErrors(['credentials.mount' => $message]);

    expect(Integration::query()->count())->toBe(0)
        ->and($bao->called())->toBe(['GET sys/health', 'POST auth/approle/login', 'GET sys/internal/ui/mounts/'.$mount, 'POST auth/token/revoke-self'])
        ->and(end($bao->calls)['token'])->toBe(FakeOpenBao::LOGIN_TOKEN);
})->with([
    'a mount it can’t see' => ['other', 'That sign-in can’t see other. Give its policy read on that mount, or check the mount’s path.'],
    'a mount that isn’t key-value' => ['pki', 'pki isn’t a key-value mount. Use the mount your secrets are in.'],
]);

test('a token is never given back, even when the mount check fails', function () {
    $bao = FakeOpenBao::install();
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['mount' => 'other'])->assertSessionHasErrors('credentials.mount');

    expect($bao->called())->not->toContain('POST auth/token/revoke-self');
});

test('OpenBao’s own words show when it refuses a login for another reason than the IDs', function () {
    $bao = FakeOpenBao::install();
    $bao->loginRefused = 'source address "203.0.113.9" unauthorized through CIDR restrictions on the secret ID';
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID])
        ->assertSessionHasErrors(['credentials.secret' => 'OpenBao turned the sign-in down: Source address "203.0.113.9" unauthorized through CIDR restrictions on the secret ID.']);
});

test('a secret ID with a use limit stops working on a later check, and one without keeps working', function (?int $uses, bool $failing) {
    $bao = FakeOpenBao::install();
    $bao->secretIdUses = $uses;
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID])->assertSessionHasNoErrors();
    $integration = Integration::query()->sole();
    $this->actingAs($workspace->owner)->post($workspace->url('/integrations/'.$integration->id.'/check'))->assertRedirect();

    expect($integration->refresh()->status === Integration::FAILING)->toBe($failing);
    if ($failing) {
        expect($integration->last_error)->toBe('OpenBao turned the role ID and secret ID down. Check both are copied in full and the secret ID hasn’t expired or run out of uses.');
    }
})->with([
    'one use' => [1, true],
    'no limit' => [null, false],
]);

test('the secret ID’s help asks for one with no use limit', function () {
    $help = collect((new OpenBaoProvider)->fields())->firstWhere('key', 'secret')->help;

    expect($help)->toContain('make it with no use limit; a TTL is fine')
        ->not->toContain('uses the secret ID once');
});

test('a performance standby is an OpenBao like any other', function () {
    $bao = FakeOpenBao::install();
    $bao->performanceStandby = true;
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace)->assertSessionHasNoErrors();

    expect(Integration::query()->count())->toBe(1);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/sys/health?') && str_contains($r->url(), 'perfstandbyok=true'));
});

test('a certificate ServerOS doesn’t trust is said in words about the certificate, without trying again', function () {
    $bao = FakeOpenBao::install();
    $bao->untrusted = true;
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace)->assertSessionHasErrors(['credentials.url' => 'ServerOS doesn’t trust the certificate at bao.example.com. Use an address whose certificate is from a public authority, like Let’s Encrypt, and names that host.']);

    expect($bao->called())->toBe(['GET sys/health']);
});

test('the token’s end says it ran out once it’s past', function (string $expires, string $label, string $value) {
    Carbon::setTestNow('2027-01-15T10:00:00Z');
    $bao = FakeOpenBao::install();
    $bao->expires = $expires;
    $workspace = Workspace::factory()->create();
    openBaoConnect($workspace)->assertSessionHasNoErrors();

    $this->actingAs($workspace->owner)->get($workspace->url('/integrations/'.Integration::query()->sole()->id))
        ->assertInertia(fn (Assert $p) => $p->where('integration.facts', fn ($facts) => collect($facts)->contains(['label' => $label, 'value' => $value])
            && ! collect($facts)->contains('label', $label === 'Token ran out' ? 'Token runs out' : 'Token ran out')));
})->with([
    'still to come' => ['2027-01-18T10:00:00Z', 'Token runs out', '3 days from now'],
    'past' => ['2027-01-12T10:00:00Z', 'Token ran out', '3 days ago'],
]);

test('OpenBao’s errors are said in the person’s language', function () {
    FakeOpenBao::install();
    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['locale' => 'de'])->save();

    openBaoConnect($workspace, ['namespace' => 'team-b'])
        ->assertSessionHasErrors(['credentials.namespace' => 'OpenBao hat keinen Namespace team-b. Prüfen Sie den Pfad, oder lassen Sie ihn für den Root-Namespace leer.']);
});

test('a 400 with no words from OpenBao is about the IDs, not OpenBao’s words twice', function () {
    $bao = FakeOpenBao::install();
    $bao->loginRefused = '';
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID])
        ->assertSessionHasErrors(['credentials.secret' => 'OpenBao turned the role ID and secret ID down. Check both are copied in full and the secret ID hasn’t expired or run out of uses.']);
});

test('an AppRole path is kept as it was typed, so Check again signs in at the same one', function () {
    $bao = FakeOpenBao::install();
    $bao->approle = 'auth/team-login';
    $workspace = Workspace::factory()->create();

    openBaoConnect($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'auth/team-login'])->assertSessionHasNoErrors();
    $integration = Integration::query()->sole();
    $this->actingAs($workspace->owner)->post($workspace->url('/integrations/'.$integration->id.'/check'))->assertRedirect();

    expect($integration->refresh()->credential('auth_mount'))->toBe('auth/team-login')
        ->and($integration->status)->toBe(Integration::CONNECTED)
        ->and(array_values(array_filter($bao->called(), fn (string $call) => str_ends_with($call, '/login'))))->toBe(['POST auth/auth/team-login/login', 'POST auth/auth/team-login/login']);
});

/** An OpenBao account as it was kept before the AppRole path field: the same credentials, without auth_mount. */
function openBaoLegacy(Integration $integration): Integration
{
    $credentials = $integration->credentials;
    unset($credentials['auth_mount']);
    $integration->forceFill(['credentials' => $credentials, 'fingerprint' => Integration::fingerprintOf('openbao', $credentials)])->save();

    return $integration;
}

function openBaoMigrate(): void
{
    (require database_path('migrations/2026_12_31_005700_add_auth_mount_to_openbao_integrations.php'))->up();
}

test('an account connected before the AppRole path field is caught as connected already once it’s migrated', function (array $credentials) {
    FakeOpenBao::install();
    $workspace = Workspace::factory()->create();
    openBaoConnect($workspace, $credentials)->assertSessionHasNoErrors();
    $legacy = openBaoLegacy(Integration::query()->sole());

    openBaoMigrate();

    $legacy->refresh();
    expect($legacy->credential('auth_mount'))->toBe('approle')
        ->and($legacy->credential('secret'))->toBe($credentials['secret'] ?? FakeOpenBao::TOKEN)
        ->and($legacy->fingerprint)->toBe(Integration::fingerprintOf('openbao', $legacy->credentials));
    openBaoConnect($workspace, $credentials)->assertSessionHasErrors(['credentials.secret' => 'This account is connected already, as bao.example.com.']);
    expect(Integration::query()->count())->toBe(1);
})->with([
    'a token' => [[]],
    'an AppRole' => [['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID]],
]);

test('the migration leaves accounts that have an AppRole path, other providers and a duplicate already made as they are', function () {
    FakeOpenBao::install();
    $workspace = Workspace::factory()->create();
    openBaoConnect($workspace)->assertSessionHasNoErrors();
    $legacy = openBaoLegacy(Integration::query()->sole());
    openBaoConnect($workspace)->assertSessionHasNoErrors();
    $current = Integration::query()->whereKeyNot($legacy->id)->sole();
    $other = $workspace->integrations()->create(['provider' => 'grafana', 'label' => 'g', 'credentials' => ['token' => 'x'], 'fingerprint' => Integration::fingerprintOf('grafana', ['token' => 'x'])]);
    $before = Integration::query()->pluck('fingerprint', 'id')->all();

    openBaoMigrate();

    expect(Integration::query()->pluck('fingerprint', 'id')->all())->toBe($before)
        ->and($legacy->refresh()->credentials)->not->toHaveKey('auth_mount')
        ->and($current->refresh()->credential('auth_mount'))->toBe('approle')
        ->and($other->refresh()->credentials)->toBe(['token' => 'x']);
});
