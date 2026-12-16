<?php

use App\Models\Activity;
use App\Models\User;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoRoleMapping;
use App\Sso\SamlClient;
use App\Sso\SsoSession;
use App\Support\Auth\GoogleTeamAccess;
use OneLogin\Saml2\Utils;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeDns();
});

test('starting sends a SAML request to the IdP and remembers its ID', function () {
    $workspace = ssoWorkspace('saml');

    $response = $this->get(ssoRoot('/sso/'.$workspace->slug));

    $location = (string) $response->headers->get('Location');
    expect($location)->toStartWith('https://idp.example.com/saml/sso?SAMLRequest=');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
    $xml = gzinflate(base64_decode($params['SAMLRequest']));
    preg_match('/ID="([^"]+)"/', $xml, $m);

    expect($xml)->toContain('AssertionConsumerServiceURL="'.ssoConnection($workspace)->acsUrl().'"')
        ->toContain('<saml:Issuer>'.ssoConnection($workspace)->spEntityId().'</saml:Issuer>')
        ->not->toContain('NameIDPolicy')
        ->and(session(SsoSession::FLOWS)[$params['RelayState']]['request_id'])->toBe($m[1]);
});

test('a signed response signs in, links the NameID and joins with the mapped role', function () {
    $workspace = ssoWorkspace('saml');
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'ops', 'role' => 'admin']);
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'groups' => ['ops', 'staff']]), $relay)
        ->assertRedirect($workspace->url());

    $ada = User::query()->where('email', 'ada@acme.com')->sole();
    $this->assertAuthenticatedAs($ada);
    expect($ada->name)->toBe('Ada Lovelace')
        ->and($workspace->roleOf($ada)?->value)->toBe('admin')
        ->and(SsoIdentity::query()->sole()->subject)->toBe('ada@acme.com')
        ->and(session(GoogleTeamAccess::VIA))->toBe('sso')
        ->and(session(SsoSession::CONNECTION))->toBe($connection->id)
        ->and(Activity::query()->where('action', 'member.join')->sole()->meta['via'])->toBe('sso');
});

test('the ACS keeps no session and needs no CSRF token', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);

    $response = $this->post($connection->acsUrl(), ['SAMLResponse' => ssoSamlResponse($connection)]);

    $response->assertStatus(303);
    expect($response->headers->getCookies())->toBe([]);
});

test('responses that don’t check out are turned down', function (array $override) {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, $override + ['inResponseTo' => $requestId]), $relay)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error');

    $this->assertGuest();
    expect(User::query()->where('email', 'ada@acme.com')->exists())->toBeFalse();
})->with([
    'unsigned' => [['sign' => 'none']],
    'signed by someone else' => [['keys' => ssoSamlKeys('mallory')]],
    'expired' => [['notBefore' => time() - 3600, 'notOnOrAfter' => time() - 1800]],
    'not yet valid' => [['notBefore' => time() + 3600, 'notOnOrAfter' => time() + 7200]],
    'another audience' => [['audience' => 'https://other-sp.example.com']],
    'another destination' => [['destination' => 'https://evil.example.com/acs']],
    'another recipient' => [['recipient' => 'https://evil.example.com/acs']],
    'another issuer' => [['issuer' => 'https://evil.example.com']],
    'an answer to another request' => [['inResponseTo' => '_not-our-request']],
    'no email' => [['email' => null, 'nameId' => 'opaque-id-123']],
    'email off the verified domains' => [['email' => 'mallory@evil.com', 'nameId' => 'mallory@evil.com']],
]);

test('a tampered response is turned down', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    $xml = base64_decode(ssoSamlResponse($connection, ['inResponseTo' => $requestId]));
    $tampered = str_replace('ada@acme.com', 'eve@acme.com', $xml);

    ssoSamlPost($this, $connection, base64_encode($tampered), $relay)->assertRedirect(ssoRoot('/login'));
    expect(User::query()->where('email', 'eve@acme.com')->exists())->toBeFalse();
    $this->assertGuest();
});

test('the same assertion signs in once', function () {
    $workspace = ssoWorkspace('saml', ['allow_idp_initiated' => true]);
    $connection = ssoConnection($workspace);
    $response = ssoSamlResponse($connection);

    ssoSamlPost($this, $connection, $response)->assertRedirect($workspace->url());
    auth()->logout();

    ssoSamlPost($this, $connection, $response)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', 'That sign-in has already been used. Start again.');
    $this->assertGuest();
});

test('an answer to a request works once', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId]), $relay)->assertRedirect($workspace->url());
    auth()->logout();

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId]), $relay)->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();
});

test('sign-ins started at the IdP need the workspace to allow them', function (bool $allowed) {
    $workspace = ssoWorkspace('saml', ['allow_idp_initiated' => $allowed]);
    $connection = ssoConnection($workspace);

    $result = ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => null]));

    if ($allowed) {
        $result->assertRedirect($workspace->url());
        $this->assertAuthenticated();
    } else {
        $result->assertRedirect(ssoRoot('/login'))->assertSessionHas('oauth_error', fn (string $m) => str_contains($m, 'only takes sign-ins started from ServerOS'));
        $this->assertGuest();
    }
})->with([true, false]);

test('a signed response (not assertion) works only when the connection allows it', function (bool $wantAssertionsSigned) {
    $workspace = ssoWorkspace('saml', ['want_assertions_signed' => $wantAssertionsSigned]);
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    $result = ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'sign' => 'response']), $relay);

    $wantAssertionsSigned ? $result->assertRedirect(ssoRoot('/login')) : $result->assertRedirect($workspace->url());
})->with([true, false]);

test('either of two certificates works, for rotation', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    $connection->forceFill(['idp_certificates' => [ssoCertBody(ssoSamlKeys('old')), ssoCertBody(ssoSamlKeys())]])->save();
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId]), $relay)->assertRedirect($workspace->url());
});

test('Entra’s claim names are understood', function () {
    $workspace = ssoWorkspace('saml');
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'f2a1c0de-0000-4000-8000-000000000001', 'role' => 'viewer']);
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, [
        'inResponseTo' => $requestId,
        'nameId' => 'Kz0mKkOpaquePersistentId',
        'attributes' => [
            'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress' => ['grace@acme.com'],
            'http://schemas.microsoft.com/identity/claims/displayname' => ['Grace Hopper'],
            'http://schemas.microsoft.com/ws/2008/06/identity/claims/groups' => ['f2a1c0de-0000-4000-8000-000000000001'],
        ],
    ]), $relay)->assertRedirect($workspace->url());

    $grace = User::query()->where('email', 'grace@acme.com')->sole();
    expect($grace->name)->toBe('Grace Hopper')
        ->and($workspace->roleOf($grace)?->value)->toBe('viewer')
        ->and(SsoIdentity::query()->sole()->subject)->toBe('Kz0mKkOpaquePersistentId');
});

test('attributes repeated under one name are read, as Keycloak sends roles', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'roles' => ['offline_access', 'uma_authorization']]), $relay)
        ->assertRedirect($workspace->url());
});

test('our metadata lists the entity ID and the ACS URL', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);

    $response = $this->get($connection->metadataUrl());

    $response->assertOk()->assertHeader('Content-Type', 'application/samlmetadata+xml');
    expect($response->getContent())
        ->toContain('entityID="'.$connection->spEntityId().'"')
        ->toContain('Location="'.$connection->acsUrl().'"')
        ->toContain('WantAssertionsSigned="true"');
});

test('signing requests makes a key pair and signs the redirect', function () {
    $workspace = ssoWorkspace('saml');
    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['sign_requests' => true])
        ->assertSessionHasNoErrors();
    $connection = ssoConnection($workspace);
    auth()->logout();

    expect($connection->sp_certificate)->toContain('BEGIN CERTIFICATE')
        ->and($this->get($connection->metadataUrl())->getContent())->toContain('AuthnRequestsSigned="true"')->toContain('<ds:X509Certificate>');
    $location = (string) $this->get(ssoRoot('/sso/'.$workspace->slug))->headers->get('Location');
    expect($location)->toContain('&SigAlg=')->toContain('&Signature=');
});

test('IdP metadata is read for its entity ID, sign-in URL and certificates', function () {
    $cert = ssoCertBody(ssoSamlKeys());
    $cert2 = ssoCertBody(ssoSamlKeys('old'));
    $xml = <<<XML
        <md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" entityID="http://www.okta.com/exk123">
          <md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">
            <md:KeyDescriptor use="signing"><ds:KeyInfo><ds:X509Data><ds:X509Certificate>{$cert}</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>
            <md:KeyDescriptor use="signing"><ds:KeyInfo><ds:X509Data><ds:X509Certificate>{$cert2}</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>
            <md:NameIDFormat>urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress</md:NameIDFormat>
            <md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST" Location="https://acme.okta.com/app/post"/>
            <md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="https://acme.okta.com/app/sso/saml"/>
          </md:IDPSSODescriptor>
        </md:EntityDescriptor>
        XML;

    expect(app(SamlClient::class)->parseMetadata($xml))->toBe([
        'entityId' => 'http://www.okta.com/exk123',
        'ssoUrl' => 'https://acme.okta.com/app/sso/saml',
        'certificates' => [$cert, $cert2],
        'sloUrl' => null,
        'sloResponseUrl' => null,
    ]);

    $workspace = ssoWorkspace('saml');
    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['idp_metadata_xml' => $xml])
        ->assertSessionHasNoErrors();
    $connection = ssoConnection($workspace);
    expect($connection->idp_entity_id)->toBe('http://www.okta.com/exk123')
        ->and($connection->idp_sso_url)->toBe('https://acme.okta.com/app/sso/saml')
        ->and($connection->idp_certificates)->toBe([$cert, $cert2])
        ->and($connection->tested_at)->toBeNull();
});

test('metadata that isn’t an IdP’s is refused', function () {
    $workspace = ssoWorkspace('saml');

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['idp_metadata_xml' => '<foo/>'])
        ->assertSessionHasErrors('idp_metadata_xml');
});

test('pasted certificates are checked and kept without their armour', function () {
    $workspace = ssoWorkspace('saml');

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['idp_certificates' => ssoSamlKeys()['cert']."\n".ssoSamlKeys('old')['cert']])
        ->assertSessionHasNoErrors();
    expect(ssoConnection($workspace)->idp_certificates)->toBe([ssoCertBody(ssoSamlKeys()), ssoCertBody(ssoSamlKeys('old'))]);

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['idp_certificates' => "-----BEGIN CERTIFICATE-----\nnope\n-----END CERTIFICATE-----"])
        ->assertSessionHasErrors('idp_certificates');
});

test('the current URL php-saml sees is put back afterwards', function () {
    $workspace = ssoWorkspace('saml', ['allow_idp_initiated' => true]);
    $connection = ssoConnection($workspace);
    $_SERVER['REQUEST_URI'] = '/something';

    app(SamlClient::class)->consume($connection, ssoSamlResponse($connection));

    expect($_SERVER['REQUEST_URI'])->toBe('/something')
        ->and(Utils::getBaseURLPath())->toBeNull();
});
