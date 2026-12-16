<?php

use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Sso\Models\SsoIdentity;
use App\Sso\SsoSession;
use App\Support\Activity\ActivityLine;
use App\Support\Audit\AccountEventLine;
use App\Support\Auth\GoogleTeamAccess;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeOidc();
});

function linkOwner(Workspace $workspace): User
{
    $workspace->owner->forceFill(['email' => 'boss@acme.com'])->save();

    return $workspace->owner->refresh();
}

function linkOwnerSignIn(object $test, Workspace $workspace, array $claims = []): TestResponse
{
    return ssoOidcSignIn($test, $workspace, ['sub' => 'idp-boss', 'email' => 'boss@acme.com', ...$claims]);
}

test('an IdP asserting the owner’s email doesn’t sign in as the owner: it asks for the account first', function () {
    $workspace = ssoWorkspace();
    $owner = linkOwner($workspace);

    linkOwnerSignIn($this, $workspace)->assertRedirect(ssoRoot('/sso/link'));

    $this->assertGuest();
    expect(SsoIdentity::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'sso.identity_link')->exists())->toBeFalse();

    $this->get(ssoRoot('/sso/link'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/SsoLink')
        ->where('email', 'boss@acme.com')
        ->where('workspace', $workspace->name)
        ->where('connection', 'Acme IdP')
        ->where('stage', 'password'));
    expect($owner->fresh()->two_factor_confirmed_at)->toBeNull();
});

test('any way in of its own means the account is proved first', function (Closure $give) {
    $workspace = ssoWorkspace();
    $other = ssoWorkspace(domain: 'other.com');
    $ada = User::factory()->withoutPassword()->create(['email' => 'ada@acme.com']);
    $give($ada, $other);

    ssoOidcSignIn($this, $workspace)->assertRedirect(ssoRoot('/sso/link'));

    $this->assertGuest();
    expect(SsoIdentity::query()->where('connection_id', ssoConnection($workspace)->id)->count())->toBe(0);
})->with([
    'a password' => [fn (User $user) => $user->forceFill(['password_set_at' => now()])->save()],
    'two-factor' => [fn (User $user) => $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save()],
    'a passkey' => [fn (User $user) => $user->passkeys()->forceCreate(['name' => 'Laptop', 'credential_id' => 'abc', 'credential' => ['x' => 1]])],
    'Google' => [fn (User $user) => $user->socialAccounts()->create(['provider' => 'google', 'provider_id' => 'g-1', 'email' => 'ada@acme.com'])],
    'SSO through another connection' => [fn (User $user, Workspace $other) => ssoConnection($other)->identities()->create(['user_id' => $user->id, 'subject' => 'elsewhere', 'email' => 'ada@acme.com'])],
    'a workspace of its own' => [fn (User $user) => Workspace::factory()->create(['owner_id' => $user->id])],
]);

test('an account SSO or SCIM made, with no other way in, links straight away', function () {
    $workspace = ssoWorkspace();
    $ada = User::factory()->withoutPassword()->create(['email' => 'ada@acme.com']);

    ssoOidcSignIn($this, $workspace)->assertRedirect($workspace->url());

    $this->assertAuthenticatedAs($ada);
    expect(SsoIdentity::query()->sole()->user_id)->toBe($ada->id);
});

test('proving the account with its password links it, signs in through SSO, and is recorded', function () {
    $workspace = ssoWorkspace();
    $owner = linkOwner($workspace);
    linkOwnerSignIn($this, $workspace)->assertRedirect(ssoRoot('/sso/link'));

    $this->post(ssoRoot('/sso/link'), ['password' => 'password'])->assertRedirect($workspace->url());

    $this->assertAuthenticatedAs($owner);
    $identity = SsoIdentity::query()->sole();
    expect($identity->user_id)->toBe($owner->id)
        ->and($identity->subject)->toBe('idp-boss')
        ->and(session(GoogleTeamAccess::VIA))->toBe(SsoSession::VIA)
        ->and(session(SsoSession::CONNECTION))->toBe(ssoConnection($workspace)->id);

    $line = Activity::query()->where('action', 'sso.identity_link')->sole();
    expect($line->user_id)->toBe($owner->id)
        ->and($line->subject)->toBe('Acme IdP')
        ->and($line->meta)->toMatchArray(['email' => 'boss@acme.com', 'proof' => 'password'])
        ->and(ActivityLine::describe($line, true)['verb'])->toBe('linked their ServerOS account to');
    $event = AccountEvent::query()->where('user_id', $owner->id)->where('event', 'sso.linked')->sole();
    expect(AccountEventLine::text($event))->toBe('Linked your account to Acme IdP at '.$workspace->name);
    auth()->logout();

    linkOwnerSignIn($this, $workspace)->assertRedirect($workspace->url());
    $this->assertAuthenticatedAs($owner);
});

test('a wrong password links nothing, and tries run out', function () {
    $workspace = ssoWorkspace();
    $owner = linkOwner($workspace);
    linkOwnerSignIn($this, $workspace);

    foreach (range(1, 5) as $try) {
        $this->post(ssoRoot('/sso/link'), ['password' => 'guess-'.$try])->assertSessionHasErrors(['password' => 'That password isn’t right.']);
    }
    $this->post(ssoRoot('/sso/link'), ['password' => 'password'])
        ->assertSessionHasErrors(['password' => 'Too many tries. Wait 10 minutes and try again.']);

    $this->assertGuest();
    expect(SsoIdentity::query()->count())->toBe(0)
        ->and(AccountEvent::query()->where('user_id', $owner->id)->where('event', 'signin.failed')->count())->toBe(5);
    RateLimiter::clear('sso-link|'.$owner->id);
});

test('with two-factor on, the code comes after the password', function () {
    $workspace = ssoWorkspace();
    $owner = linkOwner($workspace);
    $google2fa = app(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $owner->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_recovery_codes' => encrypt(json_encode(['recovery-1'])), 'two_factor_confirmed_at' => now()])->save();
    linkOwnerSignIn($this, $workspace);

    $this->post(ssoRoot('/sso/link/code'), ['code' => $google2fa->getCurrentOtp($secret)])->assertRedirect(ssoRoot('/sso/link'));
    $this->assertGuest();

    $this->post(ssoRoot('/sso/link'), ['password' => 'password'])->assertRedirect(ssoRoot('/sso/link'));
    $this->assertGuest();
    $this->get(ssoRoot('/sso/link'))->assertInertia(fn (Assert $page) => $page->where('stage', 'code'));

    $this->post(ssoRoot('/sso/link/code'), ['code' => '000000'])->assertSessionHasErrors('code');
    $this->assertGuest();

    $this->post(ssoRoot('/sso/link/code'), ['code' => $google2fa->getCurrentOtp($secret)])->assertRedirect($workspace->url());
    $this->assertAuthenticatedAs($owner);
    expect(Activity::query()->where('action', 'sso.identity_link')->sole()->meta['proof'])->toBe('password_and_code');
});

test('a recovery code works for the second step, once', function () {
    $workspace = ssoWorkspace();
    $owner = linkOwner($workspace);
    $owner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt(json_encode(['recovery-1', 'recovery-2'])), 'two_factor_confirmed_at' => now()])->save();
    linkOwnerSignIn($this, $workspace);
    $this->post(ssoRoot('/sso/link'), ['password' => 'password']);

    $this->post(ssoRoot('/sso/link/code'), ['recovery_code' => 'recovery-1'])->assertRedirect($workspace->url());

    $this->assertAuthenticatedAs($owner);
    expect($owner->fresh()->recoveryCodes())->not->toContain('recovery-1');
});

test('a passkey from the link page gets options, and one that doesn’t check out links nothing', function () {
    $workspace = ssoWorkspace();
    linkOwner($workspace);
    linkOwnerSignIn($this, $workspace);

    $this->getJson(ssoRoot('/sso/link/passkey/options'))->assertOk()->assertJsonStructure(['options' => ['challenge']]);
    expect(session('passkey.verification_options'))->toBeString();

    $this->postJson(ssoRoot('/sso/link/passkey'), ['credential' => ['id' => 'x', 'rawId' => 'eA', 'type' => 'public-key', 'response' => ['clientDataJSON' => 'e30', 'authenticatorData' => 'AA', 'signature' => 'AA']]])
        ->assertStatus(422);

    $this->assertGuest();
    expect(SsoIdentity::query()->count())->toBe(0);
});

test('without a sign-in waiting, the link page sends you to sign in', function () {
    $this->get(ssoRoot('/sso/link'))->assertRedirect(ssoRoot('/login'));
    $this->post(ssoRoot('/sso/link'), ['password' => 'password'])->assertRedirect(ssoRoot('/login'));
    $this->getJson(ssoRoot('/sso/link/passkey/options'))->assertStatus(419);

    $workspace = ssoWorkspace();
    linkOwner($workspace);
    linkOwnerSignIn($this, $workspace);
    $this->travel(11)->minutes();
    $this->post(ssoRoot('/sso/link'), ['password' => 'password'])->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();
});

test('SAML sign-ins ask for the account too', function () {
    $workspace = ssoWorkspace('saml');
    $owner = linkOwner($workspace);
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'nameId' => 'boss@acme.com', 'email' => 'boss@acme.com']), $relay)
        ->assertRedirect(ssoRoot('/sso/link'));
    $this->assertGuest();

    $this->post(ssoRoot('/sso/link'), ['password' => 'password'])->assertRedirect($workspace->url());
    $this->assertAuthenticatedAs($owner);
    expect(SsoIdentity::query()->sole()->subject)->toBe('boss@acme.com');
});

test('only the owner can unlink the owner’s SSO sign-in; admins can unlink everyone else', function () {
    $workspace = ssoWorkspace();
    $owner = linkOwner($workspace);
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $ownerIdentity = ssoConnection($workspace)->identities()->create(['user_id' => $owner->id, 'subject' => 'idp-boss', 'email' => 'boss@acme.com']);
    $ada = User::factory()->withoutPassword()->create(['email' => 'ada@acme.com']);
    $adaIdentity = ssoConnection($workspace)->identities()->create(['user_id' => $ada->id, 'subject' => 'idp-user-1', 'email' => 'ada@acme.com']);

    $this->actingAs($admin)->delete(ssoHost($workspace, "/settings/sso/identities/{$ownerIdentity->id}"))->assertForbidden();
    expect($ownerIdentity->fresh())->not->toBeNull();

    $this->actingAs($admin)->delete(ssoHost($workspace, "/settings/sso/identities/{$adaIdentity->id}"))->assertSessionHasNoErrors();
    expect($adaIdentity->fresh())->toBeNull();

    $this->actingAs($owner)->delete(ssoHost($workspace, "/settings/sso/identities/{$ownerIdentity->id}"))->assertSessionHasNoErrors();
    expect($ownerIdentity->fresh())->toBeNull();
});

test('the settings page lists linked people by email and last use, never the IdP’s subject', function () {
    $workspace = ssoWorkspace();
    $owner = linkOwner($workspace);
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    ssoConnection($workspace)->identities()->create(['user_id' => $owner->id, 'subject' => 'secret-subject-1', 'email' => 'boss@acme.com', 'last_login_at' => now()]);

    $page = $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security'))->viewData('page');
    $identity = $page['props']['sso']['connections'][0]['identities'][0];

    expect(json_encode($page))->not->toContain('secret-subject-1')
        ->and(array_keys($identity))->toEqualCanonicalizing(['id', 'name', 'email', 'lastLoginAt', 'canUnlink'])
        ->and($identity['canUnlink'])->toBeFalse();
});

test('trusting a new IdP certificate unlinks the accounts that have their own way in, so they prove them again', function () {
    $workspace = ssoWorkspace('saml');
    $owner = linkOwner($workspace);
    $connection = ssoConnection($workspace);
    $connection->identities()->create(['user_id' => $owner->id, 'subject' => 'boss@acme.com', 'email' => 'boss@acme.com']);
    $made = User::factory()->withoutPassword()->create(['email' => 'ada@acme.com']);
    $connection->identities()->create(['user_id' => $made->id, 'subject' => 'ada@acme.com', 'email' => 'ada@acme.com']);

    $pem = fn (array $pairs) => implode("\n", array_map(fn ($pair) => $pair['cert'], $pairs));
    $this->actingAs($owner)->put(ssoHost($workspace, "/settings/sso/{$connection->uid}"), ['idp_certificates' => $pem([ssoSamlKeys()])])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(2);

    $this->actingAs($owner)->put(ssoHost($workspace, "/settings/sso/{$connection->uid}"), ['idp_certificates' => $pem([ssoSamlKeys(), ssoSamlKeys('mallory')])])->assertSessionHasNoErrors();

    expect($connection->identities()->pluck('user_id')->all())->toBe([$made->id])
        ->and(Activity::query()->where('action', 'sso.identities_reset')->sole()->meta)->toBe(['count' => 1]);
});

test('another OIDC issuer unlinks them too', function () {
    $workspace = ssoWorkspace();
    $owner = linkOwner($workspace);
    $connection = ssoConnection($workspace);
    $connection->identities()->create(['user_id' => $owner->id, 'subject' => 'idp-boss', 'email' => 'boss@acme.com']);
    $connection->forceFill(['issuer' => 'https://old-idp.example.com'])->save();

    $this->actingAs($owner)->put(ssoHost($workspace, "/settings/sso/{$connection->uid}"), ['issuer' => SSO_ISSUER])->assertSessionHasNoErrors();

    expect($connection->identities()->count())->toBe(0);
});

test('emptying the certificates first and adding one later still unlinks, and the new key doesn’t sign in as the owner', function () {
    $workspace = ssoWorkspace('saml');
    $owner = linkOwner($workspace);
    $admin = User::factory()->create(['email' => 'admin@acme.com']);
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $connection = ssoConnection($workspace);
    $connection->identities()->create(['user_id' => $owner->id, 'subject' => 'boss@acme.com', 'email' => 'boss@acme.com']);
    $made = User::factory()->withoutPassword()->create(['email' => 'ada@acme.com']);
    $connection->identities()->create(['user_id' => $made->id, 'subject' => 'ada@acme.com', 'email' => 'ada@acme.com']);
    $url = ssoHost($workspace, "/settings/sso/{$connection->uid}");

    $this->actingAs($admin)->put($url, ['idp_certificates' => ''])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(2)
        ->and($connection->refresh()->proved_trust)->toHaveCount(2);

    $this->actingAs($admin)->put($url, ['idp_certificates' => ssoSamlKeys('mallory')['cert']])->assertSessionHasNoErrors();
    expect($connection->identities()->pluck('user_id')->all())->toBe([$made->id])
        ->and(Activity::query()->where('action', 'sso.identities_reset')->sole()->meta)->toBe(['count' => 1]);

    auth()->logout();
    $this->flushSession();
    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    ssoSamlPost($this, $connection->refresh(), ssoSamlResponse($connection, [
        'inResponseTo' => $requestId,
        'keys' => ssoSamlKeys('mallory'),
        'nameId' => 'boss@acme.com',
        'email' => 'boss@acme.com',
    ]), $relay);
    $this->assertGuest();
});

test('a certificate taken out and put back later is new trust again', function () {
    $workspace = ssoWorkspace('saml');
    $owner = linkOwner($workspace);
    $connection = ssoConnection($workspace);
    $url = ssoHost($workspace, "/settings/sso/{$connection->uid}");
    $pem = fn (string ...$names) => implode("\n", array_map(fn (string $name) => ssoSamlKeys($name)['cert'], $names));
    $this->actingAs($owner);

    $this->put($url, ['idp_certificates' => $pem('idp', 'old')])->assertSessionHasNoErrors();
    $this->put($url, ['idp_certificates' => $pem('idp')])->assertSessionHasNoErrors();
    $connection->identities()->create(['user_id' => $owner->id, 'subject' => 'boss@acme.com', 'email' => 'boss@acme.com']);

    $this->put($url, ['idp_certificates' => $pem('idp', 'old')])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(0);
});

test('emptying the entity ID or the issuer first is no way round either, and another client unlinks too', function () {
    $workspace = ssoWorkspace('saml');
    $owner = linkOwner($workspace);
    $connection = ssoConnection($workspace);
    $connection->identities()->create(['user_id' => $owner->id, 'subject' => 'boss@acme.com', 'email' => 'boss@acme.com']);
    $url = ssoHost($workspace, "/settings/sso/{$connection->uid}");
    $this->actingAs($owner);

    $this->put($url, ['idp_entity_id' => ''])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(1);
    $this->put($url, ['idp_entity_id' => 'https://other-idp.example.com/metadata'])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(0);

    $workspace = ssoWorkspace(domain: 'beta.com');
    $owner = $workspace->owner;
    $connection = ssoConnection($workspace);
    $connection->forceFill(['issuer' => 'https://old-idp.example.com'])->save();
    $connection->identities()->create(['user_id' => $owner->id, 'subject' => 'idp-boss', 'email' => $owner->email]);
    $url = ssoHost($workspace, "/settings/sso/{$connection->uid}");
    $this->actingAs($owner);

    $this->put($url, ['issuer' => ''])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(1);
    $this->put($url, ['issuer' => SSO_ISSUER])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(0);

    $connection->identities()->create(['user_id' => $owner->id, 'subject' => 'idp-boss', 'email' => $owner->email]);
    $this->put($url, ['client_secret' => 'a-new-secret'])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(1);
    $this->put($url, ['client_id' => 'another-client'])->assertSessionHasNoErrors();
    expect($connection->identities()->count())->toBe(0);
});
