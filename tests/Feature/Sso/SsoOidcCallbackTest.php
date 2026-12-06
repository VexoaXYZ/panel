<?php

use App\Enums\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Sso\Models\WorkspaceSsoConnection;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../../SsoHelpers.php';

const SSO_OTHER_ISSUER = 'https://login.other.example';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeDns();
    $GLOBALS['ssoCallbackTokenCalls'] = [];
    $GLOBALS['ssoCallbackIssSupported'] = false;
    Http::fake(function (HttpRequest $request) {
        foreach ([SSO_ISSUER, SSO_OTHER_ISSUER] as $issuer) {
            if ($request->url() === $issuer.'/.well-known/openid-configuration') {
                return Http::response([
                    'issuer' => $issuer,
                    'authorization_endpoint' => $issuer.'/authorize',
                    'token_endpoint' => $issuer.'/token',
                    'jwks_uri' => $issuer.'/jwks',
                    'authorization_response_iss_parameter_supported' => $GLOBALS['ssoCallbackIssSupported'],
                ]);
            }
            if ($request->url() === $issuer.'/jwks') {
                return Http::response(['keys' => [ssoOidcKeys()['jwk']]]);
            }
            if ($request->url() === $issuer.'/token') {
                $GLOBALS['ssoCallbackTokenCalls'][] = [$issuer, $request->data()];

                return Http::response(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => ssoIdToken(['iss' => $issuer, 'nonce' => $GLOBALS['ssoCallbackNonce'] ?? 'none'])]);
            }
        }

        return Http::response('not found', 404);
    });
});

/** A second workspace whose connection points at another provider. */
function ssoCallbackOther(array $connection = []): Workspace
{
    return ssoWorkspace('oidc', ['issuer' => SSO_OTHER_ISSUER, 'client_id' => 'other-client', ...$connection], Plan::Business, 'other.example');
}

/** @return array<string, string> */
function ssoCallbackStart(object $test, Workspace $workspace, string $query = ''): array
{
    $start = $test->get(ssoRoot('/sso/'.$workspace->slug.$query));
    $start->assertRedirect();
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $params);
    $GLOBALS['ssoCallbackNonce'] = $params['nonce'];

    return $params;
}

function ssoCallbackRefused(TestResponse $response): void
{
    $response->assertRedirect(ssoRoot('/login'))->assertSessionHas('oauth_error');
    expect($GLOBALS['ssoCallbackTokenCalls'])->toBe([]);
    test()->assertGuest();
}

test('each connection signs in on a redirect URI of its own', function () {
    $workspace = ssoWorkspace();
    $connection = ssoConnection($workspace);

    $params = ssoCallbackStart($this, $workspace);

    expect($params['redirect_uri'])->toBe(ssoRoot('/sso/callback/'.$connection->uid))
        ->and($connection->ownRedirectUri())->toBe($params['redirect_uri']);
    $this->get($params['redirect_uri'].'?'.http_build_query(['state' => $params['state'], 'code' => 'c1']))->assertRedirect($workspace->url());
    expect($GLOBALS['ssoCallbackTokenCalls'])->toHaveCount(1)
        ->and($GLOBALS['ssoCallbackTokenCalls'][0][0])->toBe(SSO_ISSUER)
        ->and($GLOBALS['ssoCallbackTokenCalls'][0][1]['redirect_uri'])->toBe($params['redirect_uri']);
});

test('a code that lands on one connection’s callback is never sent to another connection’s provider', function () {
    $company = ssoWorkspace();
    $other = ssoCallbackOther();

    // The browser started a sign-in at the other connection, and its provider bounced it to the company's provider,
    // which answers on the only address registered for the company's client.
    $params = ssoCallbackStart($this, $other);
    $response = $this->get(ssoConnection($company)->ownRedirectUri().'?'.http_build_query(['state' => $params['state'], 'code' => 'company-code']));

    ssoCallbackRefused($response);
    $response->assertSessionHas('oauth_error', 'That sign-in came back to the wrong place. Start again.');
});

test('the shared callback takes nothing for a connection that has its own', function () {
    $workspace = ssoWorkspace();
    $params = ssoCallbackStart($this, $workspace);

    ssoCallbackRefused($this->get(ssoRoot('/sso/callback?'.http_build_query(['state' => $params['state'], 'code' => 'c1']))));
});

test('a connection made before this keeps signing in on the shared callback', function () {
    $workspace = ssoWorkspace('oidc', ['shared_redirect_uri' => true]);
    $connection = ssoConnection($workspace);

    $params = ssoCallbackStart($this, $workspace);
    expect($params['redirect_uri'])->toBe(ssoRoot('/sso/callback'));

    // Its own address is not in use yet, so an answer there is refused.
    ssoCallbackRefused($this->get($connection->ownRedirectUri().'?'.http_build_query(['state' => $params['state'], 'code' => 'c1'])));

    $params = ssoCallbackStart($this, $workspace);
    $this->get(ssoRoot('/sso/callback?'.http_build_query(['state' => $params['state'], 'code' => 'c1'])))->assertRedirect($workspace->url());
    expect($GLOBALS['ssoCallbackTokenCalls'][0][1]['redirect_uri'])->toBe(ssoRoot('/sso/callback'));
});

test('a sign-in started at a connection with its own callback is refused on the shared one, even when another connection still uses it', function () {
    ssoWorkspace('oidc', ['shared_redirect_uri' => true]);
    $other = ssoCallbackOther();

    $params = ssoCallbackStart($this, $other);

    ssoCallbackRefused($this->get(ssoRoot('/sso/callback?'.http_build_query(['state' => $params['state'], 'code' => 'company-code']))));
});

test('a test sign-in uses the connection’s own callback, and passing it retires the shared one', function () {
    $workspace = ssoWorkspace('oidc', ['shared_redirect_uri' => true]);
    $connection = ssoConnection($workspace);
    $this->actingAs($workspace->owner);

    $params = ssoCallbackStart($this, $workspace, '?test=1&connection='.$connection->uid);
    expect($params['redirect_uri'])->toBe($connection->ownRedirectUri());
    $this->get($params['redirect_uri'].'?'.http_build_query(['state' => $params['state'], 'code' => 'c1']))->assertRedirect();

    expect($connection->refresh()->shared_redirect_uri)->toBeFalse()
        ->and($connection->tested_at)->not->toBeNull();
    auth()->logout();
    expect(ssoCallbackStart($this, $workspace)['redirect_uri'])->toBe($connection->ownRedirectUri());
});

test('pointing a connection at another provider or client moves it to its own callback', function (array $change) {
    $workspace = ssoWorkspace('oidc', ['shared_redirect_uri' => true]);
    $connection = ssoConnection($workspace);

    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/sso/'.$connection->uid), $change)->assertSessionHasNoErrors();

    expect($connection->refresh()->shared_redirect_uri)->toBeFalse();
})->with([
    'issuer' => [['issuer' => SSO_OTHER_ISSUER]],
    'client' => [['client_id' => 'another-client']],
]);

test('a response that names another issuer is refused before the code is used', function () {
    $workspace = ssoWorkspace();
    $params = ssoCallbackStart($this, $workspace);

    ssoCallbackRefused($this->get($params['redirect_uri'].'?'.http_build_query(['state' => $params['state'], 'code' => 'c1', 'iss' => SSO_OTHER_ISSUER])));
});

test('a response that names the right issuer signs in', function () {
    $GLOBALS['ssoCallbackIssSupported'] = true;
    $workspace = ssoWorkspace();
    $params = ssoCallbackStart($this, $workspace);

    $this->get($params['redirect_uri'].'?'.http_build_query(['state' => $params['state'], 'code' => 'c1', 'iss' => SSO_ISSUER]))->assertRedirect($workspace->url());
    $this->assertAuthenticatedAs(User::query()->where('email', 'ada@acme.com')->sole());
});

test('a provider that says it names itself must do so', function () {
    $GLOBALS['ssoCallbackIssSupported'] = true;
    $workspace = ssoWorkspace();
    $params = ssoCallbackStart($this, $workspace);

    ssoCallbackRefused($this->get($params['redirect_uri'].'?'.http_build_query(['state' => $params['state'], 'code' => 'c1'])));
});

test('a sign-in started before the connection was pointed elsewhere is refused', function () {
    $workspace = ssoWorkspace();
    $params = ssoCallbackStart($this, $workspace);
    ssoConnection($workspace)->forceFill(['issuer' => SSO_OTHER_ISSUER, 'discovery' => null])->save();

    ssoCallbackRefused($this->get($params['redirect_uri'].'?'.http_build_query(['state' => $params['state'], 'code' => 'c1'])));
});

test('the settings page shows each connection its own redirect URI', function () {
    $workspace = ssoWorkspace('oidc', ['shared_redirect_uri' => true]);
    $connection = ssoConnection($workspace);

    expect($connection->toPageProps())->toMatchArray(['redirectUri' => ssoRoot('/sso/callback/'.$connection->uid), 'sharedRedirectUri' => true])
        ->and(WorkspaceSsoConnection::redirectUri())->toBe(ssoRoot('/sso/callback'));
});
