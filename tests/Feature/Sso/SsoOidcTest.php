<?php

use App\Enums\Plan;
use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\User;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoRoleMapping;
use App\Sso\OidcClient;
use App\Sso\SsoSession;
use App\Support\Auth\GoogleTeamAccess;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeOidc();
});

test('starting sends the browser to the provider with PKCE, state and nonce', function () {
    $workspace = ssoWorkspace();

    $response = $this->get(ssoRoot('/sso/'.$workspace->slug));

    $location = (string) $response->headers->get('Location');
    expect($location)->toStartWith(SSO_ISSUER.'/authorize?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
    expect($params)->toMatchArray([
        'response_type' => 'code',
        'client_id' => 'serveros-client',
        'redirect_uri' => ssoRoot('/sso/callback/'.ssoConnection($workspace)->uid),
        'scope' => 'openid email profile',
        'code_challenge_method' => 'S256',
    ])
        ->and($params['state'])->toHaveLength(48)
        ->and($params['nonce'])->toHaveLength(48);

    $flow = session(SsoSession::FLOWS)[$params['state']];
    expect($flow['nonce'])->toBe($params['nonce'])
        ->and(OidcClient::challenge($flow['verifier']))->toBe($params['code_challenge']);
});

test('signing in makes the account, links it and joins the workspace with the default role', function () {
    $workspace = ssoWorkspace();

    $response = ssoOidcSignIn($this, $workspace);

    $response->assertRedirect($workspace->url());
    $user = User::query()->where('email', 'ada@acme.com')->sole();
    expect($user->name)->toBe('Ada Lovelace')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($workspace->roleOf($user)?->value)->toBe('member')
        ->and($user->workspaces()->count())->toBe(1)
        ->and(SsoIdentity::query()->sole()->only(['user_id', 'subject', 'email']))->toBe(['user_id' => $user->id, 'subject' => 'idp-user-1', 'email' => 'ada@acme.com']);

    $this->assertAuthenticatedAs($user);
    expect(session(GoogleTeamAccess::VIA))->toBe('sso')
        ->and(session(SsoSession::CONNECTION))->toBe(ssoConnection($workspace)->id)
        ->and(AccountEvent::query()->where('user_id', $user->id)->value('method'))->toBe('sso')
        ->and(Activity::query()->where('action', 'member.join')->sole()->meta)->toMatchArray(['via' => 'sso', 'role' => 'Member'])
        ->and(ssoConnection($workspace)->last_used_at)->not->toBeNull();
});

test('the code is swapped with the PKCE verifier and the client secret', function () {
    $workspace = ssoWorkspace();

    ssoOidcSignIn($this, $workspace)->assertRedirect($workspace->url());

    $flowChallenge = null;
    Http::assertSent(function (HttpRequest $request) use (&$flowChallenge, $workspace) {
        if ($request->url() !== SSO_ISSUER.'/token') {
            return false;
        }
        expect($request['grant_type'])->toBe('authorization_code')
            ->and($request['code'])->toBe('the-code')
            ->and($request['redirect_uri'])->toBe(ssoRoot('/sso/callback/'.ssoConnection($workspace)->uid))
            ->and(strlen($request['code_verifier']))->toBe(64)
            ->and($request->header('Authorization')[0])->toBe('Basic '.base64_encode('serveros-client:shh-secret'));

        return true;
    });
});

test('a group mapped to a role gives that role', function () {
    $workspace = ssoWorkspace();
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'Platform Admins', 'role' => 'admin']);

    ssoOidcSignIn($this, $workspace, ['groups' => ['everyone', 'platform admins']]);

    expect($workspace->roleOf(User::query()->where('email', 'ada@acme.com')->sole())?->value)->toBe('admin');
});

test('a token the provider did not sign is turned down', function () {
    $workspace = ssoWorkspace();
    $forged = JWT::encode([
        'iss' => SSO_ISSUER, 'aud' => 'serveros-client', 'sub' => 'idp-user-1', 'email' => 'ada@acme.com',
        'iat' => time(), 'exp' => time() + 300, 'nonce' => 'x',
    ], ssoOidcKeys('other')['private'], 'RS256', 'key-1');

    ssoOidcSignIn($this, $workspace, token: $forged)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error');

    $this->assertGuest();
    expect(User::query()->where('email', 'ada@acme.com')->exists())->toBeFalse();
});

test('tokens with the wrong issuer, audience, times or nonce are turned down', function (array $claims) {
    $workspace = ssoWorkspace();

    ssoOidcSignIn($this, $workspace, $claims)->assertRedirect(ssoRoot('/login'))->assertSessionHas('oauth_error');

    $this->assertGuest();
    expect(SsoIdentity::query()->count())->toBe(0);
})->with([
    'issuer' => [['iss' => 'https://evil.example.com']],
    'audience' => [['aud' => 'someone-else']],
    'several audiences, azp not us' => [['aud' => ['serveros-client', 'other'], 'azp' => 'other']],
    'expired' => [['exp' => time() - 3600, 'iat' => time() - 7200]],
    'not yet valid' => [['nbf' => time() + 3600]],
    'nonce' => [['nonce' => 'not-the-one-we-sent']],
    'no expiry' => [['exp' => null]],
]);

test('a shared-secret or unsigned token is refused', function (string $alg) {
    $workspace = ssoWorkspace();
    $header = rtrim(strtr(base64_encode(json_encode(['alg' => $alg, 'typ' => 'JWT', 'kid' => 'key-1'])), '+/', '-_'), '=');
    $body = rtrim(strtr(base64_encode(json_encode(['iss' => SSO_ISSUER, 'aud' => 'serveros-client', 'sub' => 'x', 'email' => 'ada@acme.com', 'iat' => time(), 'exp' => time() + 60])), '+/', '-_'), '=');
    $token = $alg === 'none' ? "{$header}.{$body}." : JWT::encode(['iss' => SSO_ISSUER, 'aud' => 'serveros-client', 'sub' => 'x', 'email' => 'ada@acme.com', 'iat' => time(), 'exp' => time() + 60], 'shh-secret-shh-secret-shh-secret-32', 'HS256', 'key-1');

    ssoOidcSignIn($this, $workspace, token: $token)->assertRedirect(ssoRoot('/login'));

    $this->assertGuest();
})->with(['none', 'HS256']);

test('a callback with an unknown state goes nowhere', function () {
    $workspace = ssoWorkspace();
    $this->get(ssoRoot('/sso/'.$workspace->slug));

    $this->get(ssoRoot('/sso/callback/'.ssoConnection($workspace)->uid.'?state=forged&code=x'))
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', 'That sign-in expired or was started in another browser. Start again.');
    Http::assertNotSent(fn (HttpRequest $request) => $request->url() === SSO_ISSUER.'/token');
});

test('a state works once', function () {
    $workspace = ssoWorkspace();
    $start = $this->get(ssoRoot('/sso/'.$workspace->slug));
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $params);
    $GLOBALS['ssoTokenAnswer'] = fn () => ['id_token' => ssoIdToken(['nonce' => $params['nonce']])];

    $this->get($params['redirect_uri'].'?state='.$params['state'].'&code=x')->assertRedirect($workspace->url());
    auth()->logout();
    $this->get($params['redirect_uri'].'?state='.$params['state'].'&code=x')->assertRedirect(ssoRoot('/login'));
});

test('a new signing key is fetched when a token uses one we have not seen', function () {
    $workspace = ssoWorkspace();
    ssoOidcSignIn($this, $workspace)->assertRedirect($workspace->url());
    auth()->logout();
    $this->travel(2)->minutes();

    $GLOBALS['ssoJwks'] = [ssoOidcKeys()['jwk'], ssoOidcKeys('key-2')['jwk']];
    ssoOidcSignIn($this, $workspace, kid: 'key-2')->assertRedirect($workspace->url());

    expect(ssoConnection($workspace)->jwks['keys'])->toHaveCount(2);
});

test('the email comes from userinfo when the token has none', function () {
    $workspace = ssoWorkspace();

    ssoOidcSignIn($this, $workspace, ['email' => null])->assertRedirect($workspace->url());

    expect(User::query()->where('email', 'ada@acme.com')->exists())->toBeTrue();
});

test('an email off the workspace’s verified domains is turned down', function () {
    $workspace = ssoWorkspace();

    ssoOidcSignIn($this, $workspace, ['email' => 'mallory@evil.com'])
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $message) => str_contains($message, 'isn’t on a domain'));

    $this->assertGuest();
    expect(User::query()->where('email', 'mallory@evil.com')->exists())->toBeFalse();
});

test('a domain added but not verified does not count', function () {
    $workspace = ssoWorkspace();
    $workspace->emailDomains()->create(['domain' => 'unverified.com']);

    ssoOidcSignIn($this, $workspace, ['email' => 'ada@unverified.com'])->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();
});

test('an existing account with no other way in is linked the first time, then only the subject counts', function () {
    $workspace = ssoWorkspace();
    $ada = User::factory()->withoutPassword()->create(['email' => 'Ada@Acme.com']);

    ssoOidcSignIn($this, $workspace)->assertRedirect($workspace->url());
    $this->assertAuthenticatedAs($ada);
    expect(SsoIdentity::query()->sole()->user_id)->toBe($ada->id)
        ->and(User::query()->count())->toBe(2);
    auth()->logout();

    ssoOidcSignIn($this, $workspace, ['email' => 'ada.lovelace@acme.com'])->assertRedirect($workspace->url());
    $this->assertAuthenticatedAs($ada);
    auth()->logout();

    ssoOidcSignIn($this, $workspace, ['sub' => 'someone-else', 'email' => 'ada@acme.com'])
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $message) => str_contains($message, 'already linked'));
    $this->assertGuest();
});

test('once linked, two-factor accounts skip the code prompt: the identity provider handles that', function () {
    $workspace = ssoWorkspace(connection: [], plan: Plan::Business);
    $workspace->forceFill(['require_two_factor' => true])->save();
    $ada = User::factory()->create(['email' => 'ada@acme.com']);
    $ada->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    ssoConnection($workspace)->identities()->create(['user_id' => $ada->id, 'subject' => 'idp-user-1', 'email' => 'ada@acme.com']);

    ssoOidcSignIn($this, $workspace)->assertRedirect($workspace->url());

    $this->assertAuthenticatedAs($ada);
});

test('a workspace that requires two-factor lets an SSO session in', function () {
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_two_factor' => true])->save();

    ssoOidcSignIn($this, $workspace);
    $ada = User::query()->where('email', 'ada@acme.com')->sole();

    $this->get(ssoHost($workspace, '/machines'))->assertOk();
    $session = function (int $connection): Request {
        $store = new Store('test', new ArraySessionHandler(10));
        $store->put([GoogleTeamAccess::VIA => SsoSession::VIA, SsoSession::CONNECTION => $connection]);
        $request = Request::create('/');
        $request->setLaravelSession($store);

        return $request;
    };
    expect($workspace->satisfiesTwoFactor($ada))->toBeFalse()
        ->and($workspace->satisfiesTwoFactor($ada, $session(ssoConnection($workspace)->id)))->toBeTrue()
        ->and($workspace->satisfiesTwoFactor($ada, $session(ssoConnection($workspace)->id + 1)))->toBeFalse();
});

test('someone removed from the workspace needs an invite to come back', function () {
    $workspace = ssoWorkspace();
    ssoOidcSignIn($this, $workspace);
    $ada = User::query()->where('email', 'ada@acme.com')->sole();
    auth()->logout();

    $this->actingAs($workspace->owner)->delete(ssoHost($workspace, "/settings/members/{$ada->id}"))->assertSessionHasNoErrors();
    auth()->logout();

    ssoOidcSignIn($this, $workspace)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $message) => str_contains($message, 'invite you again'));
    expect($workspace->hasMember($ada))->toBeFalse();
});

test('SSO works on every plan', function () {
    $workspace = ssoWorkspace(plan: Plan::Essential);

    expect((string) $this->get(ssoRoot('/sso/'.$workspace->slug))->headers->get('Location'))->toStartWith(SSO_ISSUER.'/authorize?');
});

test('SSO only works while the workspace has a plan and the connection is on', function (string $case) {
    $workspace = ssoWorkspace();
    if ($case === 'no plan') {
        $workspace->forceFill(['plan' => null, 'trial_ends_at' => now()->subDay()])->save();
    }
    if ($case === 'off') {
        ssoConnection($workspace)->forceFill(['enabled' => false])->save();
    }

    $this->get(ssoRoot('/sso/'.$workspace->slug))
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error');
})->with(['no plan', 'off']);

test('an unknown workspace has no SSO', function () {
    $this->get(ssoRoot('/sso/nope'))->assertRedirect(ssoRoot('/login'))->assertSessionHas('oauth_error');
});

test('the provider saying no lands on the sign-in page', function () {
    $workspace = ssoWorkspace();
    $start = $this->get(ssoRoot('/sso/'.$workspace->slug));
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $params);

    $this->get($params['redirect_uri'].'?state='.$params['state'].'&error=access_denied')
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $m) => str_contains($m, 'didn’t let you in'));
});

test('signing in as someone else replaces the session', function () {
    $workspace = ssoWorkspace();
    $other = User::factory()->create();
    $this->actingAs($other);

    ssoOidcSignIn($this, $workspace)->assertRedirect($workspace->url());

    $this->assertAuthenticatedAs(User::query()->where('email', 'ada@acme.com')->sole());
});
