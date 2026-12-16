<?php

use App\Models\Activity;
use App\Models\User;
use App\Sso\Models\TrackedSsoSession;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\OidcClient;
use App\Sso\SessionKiller;
use App\Sso\SsoSession;
use App\Support\Activity\ActivityGroups;
use App\Support\Activity\ActivityLine;
use Firebase\JWT\JWT;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeOidc();
});

test('the session killer deletes a session row with the database driver', function () {
    config()->set('session.driver', 'database');
    app('session')->forgetDrivers();
    DB::table('sessions')->insert(['id' => 'victim-session', 'user_id' => null, 'ip_address' => null, 'user_agent' => null, 'payload' => base64_encode(serialize([])), 'last_activity' => time()]);
    DB::table('sessions')->insert(['id' => 'bystander', 'user_id' => null, 'ip_address' => null, 'user_agent' => null, 'payload' => base64_encode(serialize([])), 'last_activity' => time()]);

    expect(app(SessionKiller::class)->destroy('victim-session'))->toBeTrue()
        ->and(DB::table('sessions')->pluck('id')->all())->toBe(['bystander']);
});

test('the session killer deletes the session file with the file driver', function () {
    $dir = sys_get_temp_dir().'/sso-sessions-'.Str::random(8);
    mkdir($dir);
    config()->set(['session.driver' => 'file', 'session.files' => $dir]);
    app('session')->forgetDrivers();
    file_put_contents("{$dir}/victim-session", 'payload');
    file_put_contents("{$dir}/bystander", 'payload');

    expect(app(SessionKiller::class)->destroy('victim-session'))->toBeTrue()
        ->and(file_exists("{$dir}/victim-session"))->toBeFalse()
        ->and(file_exists("{$dir}/bystander"))->toBeTrue();
    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);
});

test('the session killer forgets the key with a cache-backed driver (redis, memcached)', function () {
    $store = Cache::store('array');
    app('session')->extend('cachey', fn () => new CacheBasedSessionHandler($store, 120));
    config()->set('session.driver', 'cachey');
    app('session')->forgetDrivers();
    $store->put('victim-session', 'payload', 600);
    $store->put('bystander', 'payload', 600);

    expect(app(SessionKiller::class)->destroy('victim-session'))->toBeTrue()
        ->and($store->has('victim-session'))->toBeFalse()
        ->and($store->has('bystander'))->toBeTrue();
});

test('the session killer says it can’t with the cookie driver', function () {
    config()->set('session.driver', 'cookie');
    app('session')->forgetDrivers();

    expect(app(SessionKiller::class)->destroy('anything'))->toBeFalse();
});

test('a SAML sign-in remembers its NameID and SessionIndex against the session', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'sessionIndex' => '_idp-session-9']), $relay);

    $tracked = TrackedSsoSession::query()->sole();
    expect($tracked->only(['connection_id', 'user_id', 'saml_name_id', 'saml_name_id_format', 'saml_session_index']))->toBe([
        'connection_id' => $connection->id,
        'user_id' => User::query()->where('email', 'ada@acme.com')->value('id'),
        'saml_name_id' => 'ada@acme.com',
        'saml_name_id_format' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
        'saml_session_index' => '_idp-session-9',
    ])
        ->and($tracked->session_id)->toBe(session()->getId())
        ->and(session(SsoSession::TRACKED))->toBe($tracked->id);
});

test('an OIDC sign-in remembers its sid, sub and ID token, the token encrypted', function () {
    $workspace = ssoWorkspace();

    ssoOidcSignIn($this, $workspace, ['sid' => 'kc-session-1']);

    $tracked = TrackedSsoSession::query()->sole();
    expect($tracked->oidc_sid)->toBe('kc-session-1')
        ->and($tracked->oidc_sub)->toBe('idp-user-1')
        ->and($tracked->id_token)->toStartWith('eyJ')
        ->and(DB::table('sso_sessions')->value('id_token'))->not->toBe($tracked->id_token)->not->toContain('.');
});

test('logging out of a SAML session sends a signed LogoutRequest to the IdP', function () {
    $workspace = ssoWorkspace('saml', ['idp_slo_url' => 'https://idp.example.com/saml/slo']);
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'sessionIndex' => '_idp-session-9']), $relay);

    $response = $this->post(ssoRoot('/logout'), [], ['X-Inertia' => 'true']);

    $response->assertStatus(409);
    $location = (string) $response->headers->get('X-Inertia-Location');
    expect($location)->toStartWith('https://idp.example.com/saml/slo?SAMLRequest=');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
    $xml = gzinflate(base64_decode($params['SAMLRequest']));
    expect($xml)->toContain('<saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">ada@acme.com</saml:NameID>')
        ->toContain('<samlp:SessionIndex>_idp-session-9</samlp:SessionIndex>')
        ->toContain('Destination="https://idp.example.com/saml/slo"')
        ->and($params['SigAlg'])->toBe(XMLSecurityKey::RSA_SHA256);

    $connection->refresh();
    $signed = 'SAMLRequest='.urlencode($params['SAMLRequest']).'&RelayState='.urlencode($params['RelayState']).'&SigAlg='.urlencode($params['SigAlg']);
    expect(openssl_verify($signed, base64_decode($params['Signature']), (string) $connection->sp_certificate, OPENSSL_ALGO_SHA256))->toBe(1);

    $this->assertGuest();
    expect(TrackedSsoSession::query()->count())->toBe(0);
});

test('logging out of an OIDC session goes to the provider’s end_session_endpoint with the ID token', function () {
    $workspace = ssoWorkspace();
    $connection = ssoConnection($workspace);
    $connection->forceFill(['discovery' => ['end_session_endpoint' => SSO_ISSUER.'/logout'] + app(OidcClient::class)->fetchDiscovery(SSO_ISSUER), 'discovery_fetched_at' => now()])->save();
    ssoOidcSignIn($this, $workspace, ['sid' => 'kc-session-1']);
    $idToken = TrackedSsoSession::query()->sole()->id_token;

    $location = (string) $this->post(ssoRoot('/logout'), [], ['X-Inertia' => 'true'])->headers->get('X-Inertia-Location');

    expect($location)->toStartWith(SSO_ISSUER.'/logout?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
    expect($params['id_token_hint'])->toBe($idToken)
        ->and($params['client_id'])->toBe('serveros-client')
        ->and($params['post_logout_redirect_uri'])->toBe(ssoRoot('/login'));
    $this->assertGuest();
});

test('with nowhere to log out at the IdP, it’s just ServerOS', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId]), $relay);

    $this->post(ssoRoot('/logout'), [], ['X-Inertia' => 'true'])->assertHeader('X-Inertia-Location', ssoRoot(''));
    $this->assertGuest();
});

test('a password session logs out as it always did', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(ssoRoot('/logout'), [], ['X-Inertia' => 'true'])->assertHeader('X-Inertia-Location', ssoRoot(''));
    $this->assertGuest();
});

function ssoLogoutRequestUrl(WorkspaceSsoConnection $connection, array $o = []): string
{
    $xml = ssoLogoutRequestXml($connection, $o);
    $query = 'SAMLRequest='.urlencode(base64_encode(gzdeflate($xml))).'&RelayState='.urlencode('relay-1').'&SigAlg='.urlencode(XMLSecurityKey::RSA_SHA256);
    if (($o['sign'] ?? true) === true) {
        openssl_sign($query, $signature, ($o['keys'] ?? ssoSamlKeys())['key'], OPENSSL_ALGO_SHA256);
        $query .= '&Signature='.urlencode(base64_encode($signature));
    }

    return $connection->slsUrl().'?'.$query;
}

function ssoLogoutRequestXml(WorkspaceSsoConnection $connection, array $o = []): string
{
    $t = gmdate('Y-m-d\TH:i:s\Z', $o['issueInstant'] ?? time());
    $indexes = '';
    foreach ($o['sessionIndexes'] ?? ['_idp-session-9'] as $index) {
        $indexes .= '<samlp:SessionIndex>'.$index.'</samlp:SessionIndex>';
    }

    return '<samlp:LogoutRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="'.($o['id'] ?? '_lr'.Str::random(24)).'" Version="2.0" IssueInstant="'.$t.'" Destination="'.($o['destination'] ?? $connection->slsUrl()).'">'
        .'<saml:Issuer>'.($o['issuer'] ?? SSO_IDP_ENTITY).'</saml:Issuer>'
        .'<saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">'.($o['nameId'] ?? 'ada@acme.com').'</saml:NameID>'
        .$indexes
        .'</samlp:LogoutRequest>';
}

function ssoSamlSignedIn(object $test, array $connection = []): WorkspaceSsoConnection
{
    $workspace = ssoWorkspace('saml', ['idp_slo_url' => 'https://idp.example.com/saml/slo', ...$connection]);
    $model = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($test, $workspace);
    ssoSamlPost($test, $model, ssoSamlResponse($model, ['inResponseTo' => $requestId, 'sessionIndex' => '_idp-session-9']), $relay)->assertRedirect($workspace->url());

    return $model->fresh();
}

test('a signed LogoutRequest from the IdP ends the session and is answered with a signed LogoutResponse', function () {
    $connection = ssoSamlSignedIn($this);
    $tracked = TrackedSsoSession::query()->sole();
    $handler = app('session')->driver()->getHandler();
    $handler->write($tracked->session_id, 'payload');

    $response = $this->get(ssoLogoutRequestUrl($connection));

    $location = (string) $response->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith('https://idp.example.com/saml/slo?SAMLResponse=');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
    $xml = gzinflate(base64_decode($params['SAMLResponse']));
    expect($xml)->toContain('urn:oasis:names:tc:SAML:2.0:status:Success')
        ->and($params['RelayState'])->toBe('relay-1')
        ->and($params['Signature'])->not->toBe('');

    expect($handler->read($tracked->session_id))->toBe('')
        ->and(TrackedSsoSession::query()->count())->toBe(0);
    $this->get(ssoRoot('/settings/profile'))->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();

    $line = Activity::query()->where('action', 'sso.logout_by_idp')->sole();
    expect($line->subject)->toBe('Okta')
        ->and($line->meta)->toMatchArray(['via' => 'saml', 'sessions' => 1])
        ->and($line->user_id)->toBe(User::query()->where('email', 'ada@acme.com')->value('id'));
});

test('a LogoutRequest for another SessionIndex leaves the session alone', function () {
    $connection = ssoSamlSignedIn($this);

    $this->get(ssoLogoutRequestUrl($connection, ['sessionIndexes' => ['_some-other-session']]))->assertRedirect();

    expect(TrackedSsoSession::query()->count())->toBe(1);
    $this->assertAuthenticated();
});

test('LogoutRequests that don’t check out are refused', function (array $o) {
    $connection = ssoSamlSignedIn($this);

    $this->get(ssoLogoutRequestUrl($connection, $o))->assertStatus(400);

    expect(TrackedSsoSession::query()->count())->toBe(1);
})->with([
    'unsigned' => [['sign' => false]],
    'signed by someone else' => [['keys' => ssoSamlKeys('mallory')]],
    'another issuer' => [['issuer' => 'https://evil.example.com']],
    'another destination' => [['destination' => 'https://evil.example.com/sls']],
    'too old' => [['issueInstant' => time() - 3600]],
]);

test('the same LogoutRequest works once', function () {
    $connection = ssoSamlSignedIn($this);
    $url = ssoLogoutRequestUrl($connection, ['id' => '_replayed']);

    $this->get($url)->assertRedirect();
    $this->get($url)->assertStatus(400);
});

test('a LogoutRequest posted with an XML signature is answered with a form that posts back', function () {
    $connection = ssoSamlSignedIn($this);
    $signed = ssoSignXml(ssoLogoutRequestXml($connection), ssoSamlKeys());

    $response = $this->call('POST', $connection->slsUrl(), ['SAMLRequest' => base64_encode($signed), 'RelayState' => 'relay-2']);

    $response->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
    expect($response->getContent())->toContain('action="https://idp.example.com/saml/slo"')->toContain('name="SAMLResponse"')->toContain('value="relay-2"')
        ->and(TrackedSsoSession::query()->count())->toBe(0);
});

test('a posted LogoutRequest signed by someone else is refused', function () {
    $connection = ssoSamlSignedIn($this);

    $this->call('POST', $connection->slsUrl(), ['SAMLRequest' => base64_encode(ssoSignXml(ssoLogoutRequestXml($connection), ssoSamlKeys('mallory')))])->assertStatus(400);

    expect(TrackedSsoSession::query()->count())->toBe(1);
});

test('the IdP’s LogoutResponse to ours lands on the sign-in page', function () {
    $connection = ssoSamlSignedIn($this);
    $xml = '<samlp:LogoutResponse xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_resp1" Version="2.0" IssueInstant="'.gmdate('Y-m-d\TH:i:s\Z').'" Destination="'.$connection->slsUrl().'" InResponseTo="_ours">'
        .'<saml:Issuer>'.SSO_IDP_ENTITY.'</saml:Issuer><samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status></samlp:LogoutResponse>';
    $query = 'SAMLResponse='.urlencode(base64_encode(gzdeflate($xml))).'&SigAlg='.urlencode(XMLSecurityKey::RSA_SHA256);
    openssl_sign($query, $signature, ssoSamlKeys()['key'], OPENSSL_ALGO_SHA256);

    $this->get($connection->slsUrl().'?'.$query.'&Signature='.urlencode(base64_encode($signature)))->assertRedirect(ssoRoot('/login'));
});

test('the SLS address keeps no session and needs no CSRF token', function () {
    $connection = ssoSamlSignedIn($this);

    $response = $this->call('POST', $connection->slsUrl(), ['SAMLRequest' => base64_encode(ssoSignXml(ssoLogoutRequestXml($connection), ssoSamlKeys()))]);

    $response->assertOk();
    expect($response->headers->getCookies())->toBe([]);
});

function ssoLogoutToken(array $claims = [], string $kid = 'key-1', array $header = ['typ' => 'logout+jwt']): string
{
    $claims += [
        'iss' => SSO_ISSUER,
        'aud' => 'serveros-client',
        'iat' => now()->getTimestamp(),
        'jti' => Str::random(20),
        'sid' => 'kc-session-1',
        'events' => ['http://schemas.openid.net/event/backchannel-logout' => new stdClass],
    ];

    return JWT::encode(array_filter($claims, fn ($v) => $v !== null), ssoOidcKeys($kid)['private'], 'RS256', $kid, $header);
}

test('a back-channel logout token ends the matching sessions', function () {
    $workspace = ssoWorkspace();
    ssoOidcSignIn($this, $workspace, ['sid' => 'kc-session-1']);
    $tracked = TrackedSsoSession::query()->sole();

    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => ssoLogoutToken()])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');

    expect(TrackedSsoSession::query()->count())->toBe(0);
    $this->get(ssoRoot('/settings/profile'))->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();
    expect(Activity::query()->where('action', 'sso.logout_by_idp')->sole()->meta)->toMatchArray(['via' => 'oidc']);
    expect($tracked->id)->toBeInt();
});

test('a logout token with only sub ends every session of that person', function () {
    $workspace = ssoWorkspace();
    ssoOidcSignIn($this, $workspace, ['sid' => 'kc-session-1']);

    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => ssoLogoutToken(['sid' => null, 'sub' => 'idp-user-1'])])->assertOk();

    expect(TrackedSsoSession::query()->count())->toBe(0);
});

test('a logout token for another session answers 200 and ends nothing', function () {
    $workspace = ssoWorkspace();
    ssoOidcSignIn($this, $workspace, ['sid' => 'kc-session-1']);

    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => ssoLogoutToken(['sid' => 'someone-else'])])->assertOk();

    expect(TrackedSsoSession::query()->count())->toBe(1);
});

test('logout tokens that don’t check out get a 400 and end nothing', function (Closure $token) {
    $workspace = ssoWorkspace();
    ssoOidcSignIn($this, $workspace, ['sid' => 'kc-session-1']);

    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => $token()])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');

    expect(TrackedSsoSession::query()->count())->toBe(1);
})->with([
    'signed with a key the provider doesn’t have' => [fn () => ssoLogoutToken(kid: 'stranger')],
    'another issuer' => [fn () => ssoLogoutToken(['iss' => 'https://evil.example.com'])],
    'another audience' => [fn () => ssoLogoutToken(['aud' => 'someone-else'])],
    'no logout event' => [fn () => ssoLogoutToken(['events' => ['http://example.com/other' => new stdClass]])],
    'a nonce' => [fn () => ssoLogoutToken(['nonce' => 'n'])],
    'neither sid nor sub' => [fn () => ssoLogoutToken(['sid' => null])],
    'too old' => [fn () => ssoLogoutToken(['iat' => now()->subHour()->getTimestamp()])],
    'no jti' => [fn () => ssoLogoutToken(['jti' => null])],
    'not a JWT' => [fn () => 'nope'],
    'alg none' => [fn () => rtrim(strtr(base64_encode('{"alg":"none"}'), '+/', '-_'), '=').'.'.rtrim(strtr(base64_encode(json_encode(['iss' => SSO_ISSUER, 'aud' => 'serveros-client'])), '+/', '-_'), '=').'.'],
]);

test('the same logout token works once', function () {
    $workspace = ssoWorkspace();
    ssoOidcSignIn($this, $workspace, ['sid' => 'kc-session-1']);
    $token = ssoLogoutToken(['jti' => 'once']);

    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => $token])->assertOk();
    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => $token])->assertStatus(400);
});

test('the back-channel address needs no CSRF token or session', function () {
    $response = $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => 'a.b.c']);

    $response->assertStatus(400);
    expect($response->headers->getCookies())->toBe([]);
});

test('the logout token ends sessions on every connection it checks out for, not just the first', function () {
    $first = ssoWorkspace();
    $second = ssoWorkspace(domain: 'other.com');
    ssoOidcSignIn($this, $first, ['sid' => 'kc-session-1']);
    auth()->logout();
    ssoOidcSignIn($this, $second, ['sid' => 'kc-session-1', 'email' => 'ada@other.com', 'sub' => 'idp-user-2']);
    auth()->logout();
    expect(TrackedSsoSession::query()->count())->toBe(2);

    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => ssoLogoutToken()])->assertOk();

    expect(TrackedSsoSession::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'sso.logout_by_idp')->pluck('workspace_id')->sort()->values()->all())
        ->toBe(collect([$first->id, $second->id])->sort()->values()->all());
});

test('a logout token only counts for connections that are on, in workspaces with SSO', function () {
    $first = ssoWorkspace();
    $second = ssoWorkspace(domain: 'other.com');
    ssoOidcSignIn($this, $first, ['sid' => 'kc-session-1']);
    auth()->logout();
    ssoOidcSignIn($this, $second, ['sid' => 'kc-session-1', 'email' => 'ada@other.com', 'sub' => 'idp-user-2']);
    auth()->logout();
    ssoConnection($second)->forceFill(['enabled' => false])->save();

    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => ssoLogoutToken()])->assertOk();

    expect(TrackedSsoSession::query()->sole()->connection_id)->toBe(ssoConnection($second)->id);
});

test('a logout query naming a field twice is refused, so the value checked is the value used', function (Closure $tamper) {
    $connection = ssoSamlSignedIn($this);
    $url = ssoLogoutRequestUrl($connection, ['sessionIndexes' => ['_some-other-session']]);
    $evil = urlencode(base64_encode(gzdeflate(ssoLogoutRequestXml($connection))));

    $this->get($tamper($url, $evil))->assertStatus(400);

    expect(TrackedSsoSession::query()->count())->toBe(1);
    $this->assertAuthenticated();
})->with([
    'twice' => [fn (string $url, string $evil) => $url.'&SAMLRequest='.$evil],
    'encoded name' => [fn (string $url, string $evil) => $url.'&SAML%52equest='.$evil],
    'as an array' => [fn (string $url, string $evil) => $url.'&SAMLRequest[]='.$evil],
    'relay state twice' => [fn (string $url, string $evil) => $url.'&RelayState=other'],
    'request and response' => [fn (string $url, string $evil) => $url.'&SAMLResponse='.$evil],
]);

test('a posted LogoutRequest signed with SHA-1 is refused', function () {
    $connection = ssoSamlSignedIn($this);

    $this->call('POST', $connection->slsUrl(), ['SAMLRequest' => base64_encode(ssoSignXml(ssoLogoutRequestXml($connection), ssoSamlKeys(), XMLSecurityKey::RSA_SHA1))])->assertStatus(400);
    $this->call('POST', $connection->slsUrl(), ['SAMLRequest' => base64_encode(ssoSignXml(ssoLogoutRequestXml($connection), ssoSamlKeys(), XMLSecurityKey::RSA_SHA256, XMLSecurityDSig::SHA1))])->assertStatus(400);

    expect(TrackedSsoSession::query()->count())->toBe(1);
});

test('logouts by the IdP read as a sentence and sit under Security', function () {
    $line = ActivityLine::describe(new Activity(['action' => 'sso.logout_by_idp', 'subject' => 'Okta', 'meta' => ['via' => 'saml']]), true);

    expect($line['verb'])->toBe('was signed out by')
        ->and(ActivityGroups::of('sso.logout_by_idp'))->toBe('security');
});
