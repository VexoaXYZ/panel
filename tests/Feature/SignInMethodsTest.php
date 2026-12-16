<?php

use App\Actions\Fortify\ResetUserPassword;
use App\Mcp\Scopes;
use App\Models\AccountEvent;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Support\Auth\SessionCutoff;
use Illuminate\Support\Facades\Password;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as ProviderUser;

function signInMethodsGitHubReturns(string $id, string $email): void
{
    config()->set(['services.github.client_id' => 'id', 'services.github.client_secret' => 'secret']);
    $account = (new ProviderUser)->setRaw([])->map(['id' => $id, 'name' => 'Mallory', 'nickname' => 'mallory', 'email' => $email, 'avatar' => null]);
    $driver = Mockery::mock(Provider::class);
    $driver->shouldReceive('user')->andReturn($account);
    $socialite = Mockery::mock(Factory::class);
    $socialite->shouldReceive('driver')->with('github')->andReturn($driver);
    Socialite::swap($socialite);
}

/** An account set up on someone's own confirmed address, then moved to an address they don't own. */
function signInMethodsMoved(object $test): User
{
    $account = User::factory()->create(['email' => 'mallory@evil.example', 'password' => 'correct horse battery staple']);
    $account->socialAccounts()->create(['provider' => 'github', 'provider_id' => 'gh-mallory', 'email' => 'mallory@evil.example']);
    $test->actingAs($account)->patch('/settings/profile', [
        'name' => 'New Hire', 'email' => 'newhire@acme.com', 'current_password' => 'correct horse battery staple',
    ])->assertSessionHasNoErrors();
    auth()->logout();
    $test->flushSession();

    return $account->fresh();
}

function signInMethodsOwnerResets(object $test, User $account): void
{
    $test->post('/reset-password', [
        'token' => Password::broker()->createToken($account),
        'email' => $account->email,
        'password' => 'the-owners-own-password-1',
        'password_confirmation' => 'the-owners-own-password-1',
    ])->assertSessionHasNoErrors();
    auth()->logout();
    $test->flushSession();
}

test('adding a passkey or two-factor needs a confirmed email', function () {
    $user = User::factory()->unverified()->create();
    $confirmed = ['auth.password_confirmed_at' => now()->timestamp];

    $this->actingAs($user)->withSession($confirmed)->getJson('/user/passkeys/options')->assertForbidden();
    $this->actingAs($user)->withSession($confirmed)->postJson('/user/passkeys')->assertForbidden();
    $this->actingAs($user)->withSession($confirmed)->postJson('/user/two-factor-authentication')->assertForbidden();

    expect($user->fresh()->two_factor_secret)->toBeNull();
});

test('a confirmed account can still add a passkey', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => now()->timestamp])
        ->getJson('/user/passkeys/options')
        ->assertOk();
});

test('resetting the password of an unconfirmed account drops its passkeys and two-factor', function () {
    $user = User::factory()->unverified()->create([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt('[]'),
        'two_factor_confirmed_at' => now(),
    ]);
    $user->passkeys()->create(['name' => 'Key', 'credential_id' => 'cred', 'credential' => ['publicKey' => 'key']]);

    app(ResetUserPassword::class)->reset($user->fresh(), [
        'password' => 'New-Password-1!',
        'password_confirmation' => 'New-Password-1!',
    ]);

    $user->refresh();
    expect($user->passkeys()->count())->toBe(0)
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull();
});

test('resetting the password of a confirmed account keeps its passkeys and two-factor', function () {
    $user = User::factory()->create([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_confirmed_at' => now(),
    ]);
    $user->passkeys()->create(['name' => 'Key', 'credential_id' => 'cred', 'credential' => ['publicKey' => 'key']]);

    app(ResetUserPassword::class)->reset($user->fresh(), [
        'password' => 'New-Password-1!',
        'password_confirmation' => 'New-Password-1!',
    ]);

    $user->refresh();
    expect($user->passkeys()->count())->toBe(1)
        ->and($user->two_factor_secret)->not->toBeNull();
});

test('connecting GitHub or Google needs a confirmed email', function () {
    config()->set(['services.github.client_id' => 'id', 'services.github.client_secret' => 'secret']);
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get('/settings/connections/github')->assertRedirect(route('verification.notice'));

    expect(session('oauth.connect'))->toBeNull();
});

test('a GitHub sign-in connected before the address changed no longer gets in once the owner resets the password', function () {
    $account = signInMethodsMoved($this);
    expect($account->email_verified_at)->toBeNull()
        ->and($account->socialAccounts()->count())->toBe(1);

    signInMethodsOwnerResets($this, $account);

    expect($account->socialAccounts()->count())->toBe(0)
        ->and(AccountEvent::query()->where('user_id', $account->id)->where('event', 'sign_in_methods.cleared')->exists())->toBeTrue();

    signInMethodsGitHubReturns('gh-mallory', 'mallory@evil.example');
    $this->get('/auth/github/callback');

    expect(auth()->id())->not->toBe($account->id);
    $this->post('/logout');
    $this->post('/login', ['email' => 'newhire@acme.com', 'password' => 'the-owners-own-password-1']);
    $this->assertAuthenticatedAs($account->fresh());
});

test('resetting the password of an unconfirmed account drops every other way in', function () {
    $workspace = Workspace::factory()->create();
    $user = User::factory()->unverified()->create();
    $workspace->members()->attach($user, ['role' => 'admin']);
    $user->socialAccounts()->create(['provider' => 'google', 'provider_id' => 'g-1', 'email' => $user->email]);
    $user->socialAccounts()->create(['provider' => 'github', 'provider_id' => 'gh-1', 'email' => $user->email]);
    $connection = WorkspaceSsoConnection::forWorkspace($workspace)->create(['type' => 'oidc', 'name' => 'IdP']);
    $connection->identities()->create(['user_id' => $user->id, 'subject' => 'sub-1', 'email' => $user->email]);
    [$key, $secret] = McpToken::issueKey($workspace, $user, 'Planted', Scopes::ALL, McpToken::API);
    [$owners] = McpToken::issueKey($workspace, $workspace->owner, 'Owner', Scopes::ALL, McpToken::API);
    $rememberBefore = $user->fresh()->remember_token;

    app(ResetUserPassword::class)->reset($user->fresh(), ['password' => 'New-Password-1!', 'password_confirmation' => 'New-Password-1!']);

    $user->refresh();
    expect($user->socialAccounts()->count())->toBe(0)
        ->and(SsoIdentity::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and($owners->fresh()->revoked_at)->toBeNull()
        ->and($user->remember_token)->not->toBe($rememberBefore)
        ->and($user->sessions_ended_at)->not->toBeNull();
    $this->withHeaders(['Authorization' => "Bearer {$secret}"])->getJson('/api/v1/machines')->assertUnauthorized();
});

test('resetting the password of a confirmed account keeps its connected accounts, SSO links and keys', function () {
    $workspace = Workspace::factory()->create();
    $user = $workspace->owner;
    $user->socialAccounts()->create(['provider' => 'github', 'provider_id' => 'gh-1', 'email' => $user->email]);
    $connection = WorkspaceSsoConnection::forWorkspace($workspace)->create(['type' => 'oidc', 'name' => 'IdP']);
    $connection->identities()->create(['user_id' => $user->id, 'subject' => 'sub-1', 'email' => $user->email]);
    [$key] = McpToken::issueKey($workspace, $user, 'Mine', Scopes::ALL, McpToken::API);

    app(ResetUserPassword::class)->reset($user->fresh(), ['password' => 'New-Password-1!', 'password_confirmation' => 'New-Password-1!']);

    expect($user->socialAccounts()->count())->toBe(1)
        ->and(SsoIdentity::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and($key->fresh()->revoked_at)->toBeNull();
});

test('a session from before a sign-out everywhere is turned away, whatever the session driver', function () {
    $user = User::factory()->create(['password' => 'correct horse battery staple']);
    $this->post('/login', ['email' => $user->email, 'password' => 'correct horse battery staple']);
    $this->assertAuthenticatedAs($user);
    expect(session(SessionCutoff::SIGNED_IN_AT))->toBeInt();
    $this->get('/settings/profile')->assertOk();

    $user->fresh()->signOutEverywhere();
    // The next request reads the account again, as a real one does.
    auth('web')->forgetUser();

    $this->get('/settings/profile')->assertRedirect();
    $this->assertGuest();

    // A sign-in after it is a session like any other.
    $this->post('/login', ['email' => $user->email, 'password' => 'correct horse battery staple']);
    $this->get('/settings/profile')->assertOk();
    $this->assertAuthenticatedAs($user);
});

test('an account that was never signed out everywhere is left alone', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/settings/profile')->assertOk();
    $this->assertAuthenticatedAs($user);
});
