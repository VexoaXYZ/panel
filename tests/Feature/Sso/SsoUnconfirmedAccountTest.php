<?php

use App\Mcp\Scopes;
use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\McpToken;
use App\Models\User;
use App\Sso\Models\SsoIdentity;
use App\Support\Activity\ActivityLine;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeOidc();
});

/** The test client is one browser. Save it, so another can be used and this one resumed. */
function ssoUnconfirmedSaveBrowser(): array
{
    return session()->all();
}

function ssoUnconfirmedUseBrowser(array $saved = []): void
{
    session()->flush();
    session()->regenerate(true);
    foreach ($saved as $key => $value) {
        session()->put($key, $value);
    }
    auth('web')->forgetUser();
}

test('an account moved to an address it never confirmed is taken over by that address’s first SSO sign-in, and whoever set it up is signed out for good', function () {
    // Someone's own workspace and identity provider: one SSO sign-in makes an account with no password.
    $own = ssoWorkspace('oidc', domain: 'attacker.example');
    ssoOidcSignIn($this, $own, ['sub' => 'mallory-1', 'email' => 'mallory@attacker.example', 'name' => 'New Hire'])->assertRedirect($own->url());
    $planted = User::query()->where('email', 'mallory@attacker.example')->sole();
    $earlier = ssoUnconfirmedSaveBrowser();

    // They unlink it, so the account has no way in, and move it to a new hire's address from the browser still signed in.
    ssoUnconfirmedUseBrowser();
    $this->actingAs($own->owner)
        ->delete(ssoHost($own, '/settings/sso/identities/'.SsoIdentity::query()->where('user_id', $planted->id)->sole()->id))
        ->assertSessionHasNoErrors();
    ssoUnconfirmedUseBrowser($earlier);
    $this->patch('/settings/profile', ['name' => 'New Hire', 'email' => 'newhire@acme.com'])->assertSessionHasNoErrors();
    expect($planted->refresh()->email_verified_at)->toBeNull();
    $earlier = ssoUnconfirmedSaveBrowser();

    // The real new hire signs in through the company's identity provider.
    ssoUnconfirmedUseBrowser();
    $company = ssoWorkspace('oidc');
    ssoOidcSignIn($this, $company, ['sub' => 'corp-newhire', 'email' => 'newhire@acme.com'])->assertRedirect($company->url());
    $this->assertAuthenticatedAs($planted);
    $this->get($company->url())->assertOk();
    expect($planted->refresh()->email_verified_at)->not->toBeNull()
        ->and($planted->password_set_at)->toBeNull()
        ->and($company->roleOf($planted)?->value)->toBe('member')
        ->and(Activity::query()->where('workspace_id', $company->id)->where('action', 'sso.account_reclaimed')->exists())->toBeTrue()
        ->and(AccountEvent::query()->where('user_id', $planted->id)->where('event', 'sign_in_methods.cleared')->exists())->toBeTrue();

    // The browser from before is signed out: it can't set a password or open the company's workspace.
    ssoUnconfirmedUseBrowser($earlier);
    $this->put('/settings/password', ['password' => 'Attackers-Own-Passw0rd!', 'password_confirmation' => 'Attackers-Own-Passw0rd!'])->assertRedirect();
    $this->assertGuest();
    $this->get($company->url())->assertRedirect();
    expect($planted->refresh()->password_set_at)->toBeNull();
});

test('an unconfirmed account with a password, a connected account and a key is taken over too, and none of them work afterwards', function () {
    $company = ssoWorkspace('oidc');
    $elsewhere = ssoWorkspace('oidc', domain: 'attacker.example');
    $squatter = User::factory()->unverified()->create(['email' => 'newhire@acme.com', 'password' => 'the-squatters-password-1']);
    $squatter->forceFill(['two_factor_secret' => encrypt('planted'), 'two_factor_confirmed_at' => now()])->save();
    $squatter->socialAccounts()->create(['provider' => 'github', 'provider_id' => 'gh-mallory', 'email' => 'mallory@attacker.example']);
    $squatter->passkeys()->create(['name' => 'Key', 'credential_id' => 'cred', 'credential' => ['publicKey' => 'key']]);
    ssoConnection($elsewhere)->identities()->create(['user_id' => $squatter->id, 'subject' => 'mallory-1', 'email' => 'mallory@attacker.example']);
    $elsewhere->members()->attach($squatter, ['role' => 'admin']);
    [$key] = McpToken::issueKey($elsewhere, $squatter, 'Planted', Scopes::ALL, McpToken::API);

    ssoOidcSignIn($this, $company, ['sub' => 'corp-newhire', 'email' => 'newhire@acme.com'])->assertRedirect($company->url());

    $this->assertAuthenticatedAs($squatter);
    $squatter->refresh();
    expect($squatter->email_verified_at)->not->toBeNull()
        ->and($squatter->password_set_at)->toBeNull()
        ->and($squatter->two_factor_secret)->toBeNull()
        ->and($squatter->passkeys()->count())->toBe(0)
        ->and($squatter->socialAccounts()->count())->toBe(0)
        ->and(SsoIdentity::query()->where('user_id', $squatter->id)->pluck('subject')->all())->toBe(['corp-newhire'])
        ->and($key->fresh()->revoked_at)->not->toBeNull();

    $this->post('/logout');
    $this->post('/login', ['email' => 'newhire@acme.com', 'password' => 'the-squatters-password-1']);
    $this->assertGuest();
});

test('a confirmed account with a password still has to prove itself before SSO links to it', function () {
    $company = ssoWorkspace('oidc');
    $existing = User::factory()->create(['email' => 'newhire@acme.com']);

    ssoOidcSignIn($this, $company, ['sub' => 'corp-newhire', 'email' => 'newhire@acme.com'])->assertRedirect(ssoRoot('/sso/link'));

    $this->assertGuest();
    expect(SsoIdentity::query()->count())->toBe(0)
        ->and($existing->fresh()->sessions_ended_at)->toBeNull();
});

test('a confirmed account with no way in of its own is linked, and anything still signed in to it is signed out', function () {
    $company = ssoWorkspace('oidc');
    $existing = User::factory()->create(['email' => 'newhire@acme.com']);
    $existing->forceFill(['password_set_at' => null])->save();
    $this->actingAs($existing)->get('/settings/profile')->assertOk();
    $earlier = ssoUnconfirmedSaveBrowser();

    ssoUnconfirmedUseBrowser();
    ssoOidcSignIn($this, $company, ['sub' => 'corp-newhire', 'email' => 'newhire@acme.com'])->assertRedirect($company->url());
    $this->assertAuthenticatedAs($existing);
    $this->get('/settings/profile')->assertOk();

    ssoUnconfirmedUseBrowser($earlier);
    $this->get('/settings/profile')->assertRedirect();
    $this->assertGuest();
});

test('an unconfirmed install admin is never taken over by SSO', function () {
    $company = ssoWorkspace('oidc');
    $admin = User::factory()->unverified()->create(['email' => 'newhire@acme.com']);
    $admin->forceFill(['is_admin' => true])->save();

    ssoOidcSignIn($this, $company, ['sub' => 'corp-newhire', 'email' => 'newhire@acme.com'])
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $m) => str_contains($m, 'never confirmed'));

    $this->assertGuest();
    expect(SsoIdentity::query()->count())->toBe(0)
        ->and($admin->fresh()->email_verified_at)->toBeNull();
});

test('taking over an unconfirmed account reads as a sentence in the activity log', function () {
    $line = ActivityLine::describe(new Activity(['action' => 'sso.account_reclaimed', 'meta' => []]), true);

    expect($line['verb'])->toContain('took over an account');
});
