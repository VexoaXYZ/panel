<?php

use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\SsoHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../../SsoHelpers.php';

const SSO_SCRIPT_ADDRESS = "javascript://serveros/%0Avoid(document.title='MARKER')";

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeDns();
    Http::preventStrayRequests();
});

function ssoAddressMetadata(array $o = []): string
{
    $attr = fn (string $value) => htmlspecialchars($value, ENT_QUOTES | ENT_XML1);

    return '<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" entityID="'.SSO_IDP_ENTITY.'">'
        .'<md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">'
        .'<md:KeyDescriptor use="signing"><ds:KeyInfo><ds:X509Data><ds:X509Certificate>'.ssoCertBody(ssoSamlKeys()).'</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>'
        .'<md:SingleLogoutService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="'.$attr($o['slo'] ?? 'https://idp.example.com/saml/slo').'"'
        .(isset($o['response']) ? ' ResponseLocation="'.$attr($o['response']).'"' : '').'/>'
        .'<md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="'.$attr($o['sso'] ?? 'https://idp.example.com/saml/sso').'"/>'
        .'</md:IDPSSODescriptor></md:EntityDescriptor>';
}

function ssoAddressLogoutPost(object $test, WorkspaceSsoConnection $connection): TestResponse
{
    $xml = '<samlp:LogoutRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_lr'.Str::random(24).'" Version="2.0" IssueInstant="'.gmdate('Y-m-d\TH:i:s\Z').'" Destination="'.$connection->slsUrl().'">'
        .'<saml:Issuer>'.SSO_IDP_ENTITY.'</saml:Issuer>'
        .'<saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">nobody@acme.com</saml:NameID>'
        .'</samlp:LogoutRequest>';

    return $test->call('POST', $connection->slsUrl(), ['SAMLRequest' => base64_encode(ssoSignXml($xml, ssoSamlKeys())), 'RelayState' => 'x']);
}

test('only web addresses count as safe to send a browser to', function (string $url, bool $safe) {
    expect(SsoHttp::isBrowserSafe($url))->toBe($safe);
})->with([
    ['https://idp.example.com/saml/slo', true],
    ['HTTPS://idp.example.com/slo?a=b', true],
    ['http://idp.example.com/slo', false],
    [SSO_SCRIPT_ADDRESS, false],
    ['javascript:alert(1)', false],
    ['data:text/html,hi', false],
    ['https:///no-host', false],
    ['https://idp.example.com/"onmouseover=x', false],
    ["java\tscript://x/", false],
    ['', false],
]);

test('http addresses are safe only where insecure URLs are allowed', function () {
    config()->set('sso.allow_insecure_urls', true);

    expect(SsoHttp::isBrowserSafe('http://idp.test/slo'))->toBeTrue()
        ->and(SsoHttp::isBrowserSafe(SSO_SCRIPT_ADDRESS))->toBeFalse();
});

test('metadata with an address that is not a web address is refused when saved', function (array $metadata) {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, "/settings/sso/{$connection->uid}"), ['idp_metadata_xml' => ssoAddressMetadata($metadata)])
        ->assertSessionHasErrors('idp_metadata_xml');

    $connection->refresh();
    expect($connection->idp_slo_url)->toBeNull()
        ->and($connection->idp_slo_response_url)->toBeNull()
        ->and($connection->idp_sso_url)->toBe('https://idp.example.com/saml/sso');
})->with([
    'logout response address' => [['response' => SSO_SCRIPT_ADDRESS]],
    'logout address' => [['slo' => SSO_SCRIPT_ADDRESS]],
    'sign-in address' => [['sso' => SSO_SCRIPT_ADDRESS]],
]);

test('the daily metadata refresh refuses the same addresses and keeps what it had', function (array $metadata) {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    $served = ssoAddressMetadata(['response' => 'https://idp.example.com/saml/slo-done']);
    Http::fake(['https://idp.example.com/metadata' => function () use (&$served) {
        return Http::response($served);
    }]);
    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, "/settings/sso/{$connection->uid}"), ['idp_metadata_url' => 'https://idp.example.com/metadata'])
        ->assertSessionHasNoErrors();
    expect($connection->refresh()->idp_slo_response_url)->toBe('https://idp.example.com/saml/slo-done');

    $served = ssoAddressMetadata($metadata);
    $this->artisan('sso:refresh-metadata');

    $connection->refresh();
    expect($connection->idp_slo_url)->toBe('https://idp.example.com/saml/slo')
        ->and($connection->idp_slo_response_url)->toBe('https://idp.example.com/saml/slo-done')
        ->and($connection->idp_sso_url)->toBe('https://idp.example.com/saml/sso')
        ->and($connection->idp_metadata_error)->not->toBeNull();
})->with([
    'logout response address' => [['response' => SSO_SCRIPT_ADDRESS]],
    'logout address' => [['slo' => SSO_SCRIPT_ADDRESS]],
    'sign-in address' => [['sso' => SSO_SCRIPT_ADDRESS]],
]);

test('a stored address that is not a web address never reaches the logout page', function (array $stored) {
    $workspace = ssoWorkspace('saml', $stored);
    $connection = ssoConnection($workspace);

    $response = ssoAddressLogoutPost($this, $connection);

    $response->assertRedirect(ssoRoot('/login'));
    expect((string) $response->getContent())->not->toContain('javascript:')->not->toContain('<form');
})->with([
    'response address' => [['idp_slo_url' => 'https://idp.example.com/saml/slo', 'idp_slo_response_url' => SSO_SCRIPT_ADDRESS]],
    'logout address' => [['idp_slo_url' => SSO_SCRIPT_ADDRESS]],
]);

test('a stored sign-in address that is not a web address stops the sign-in', function () {
    $workspace = ssoWorkspace('saml', ['idp_sso_url' => SSO_SCRIPT_ADDRESS]);

    $response = $this->get(ssoRoot('/sso/'.$workspace->slug));

    $response->assertRedirect(ssoRoot('/login'))->assertSessionHas('oauth_error');
    expect((string) $response->headers->get('Location'))->not->toContain('javascript');
});

test('the logout page lets its one script run and its form post to the provider only', function () {
    $workspace = ssoWorkspace('saml', ['idp_slo_url' => 'https://idp.example.com/saml/slo']);

    $response = ssoAddressLogoutPost($this, ssoConnection($workspace))->assertOk();

    $html = (string) $response->getContent();
    $policy = (string) $response->headers->get('Content-Security-Policy');
    expect(preg_match("/script-src 'nonce-([A-Za-z0-9]+)'/", $policy, $nonce))->toBe(1)
        ->and($policy)->toContain("default-src 'none'")->toContain('form-action https://idp.example.com;')->toContain("frame-ancestors 'none'")
        ->and($html)->toContain('<form method="post" action="https://idp.example.com/saml/slo">')
        ->and($html)->toContain('<script nonce="'.$nonce[1].'">')
        ->and($html)->not->toContain('onload=')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

test('a connection that is off, or in a workspace without SSO, ends the sessions and sends the browser nowhere else', function (string $case) {
    $workspace = ssoWorkspace('saml', ['idp_slo_url' => 'https://idp.example.com/saml/slo', 'enabled' => $case !== 'off']);
    if ($case === 'no plan') {
        $workspace->forceFill(['plan' => null, 'trial_ends_at' => now()->subDay()])->save();
        expect($workspace->refresh()->hasSso())->toBeFalse();
    }

    ssoAddressLogoutPost($this, ssoConnection($workspace))->assertRedirect(ssoRoot('/login'));
})->with(['off', 'no plan']);

test('addresses saved before the check are cleared', function () {
    $bad = ssoConnection(ssoWorkspace('saml', [
        'idp_slo_url' => 'JavaScript:alert(1)', 'idp_slo_response_url' => SSO_SCRIPT_ADDRESS, 'idp_metadata_slo_url' => 'data:text/html,x',
    ]));
    $good = ssoConnection(ssoWorkspace('saml', [
        'idp_slo_url' => 'https://idp.example.com/saml/slo', 'idp_slo_response_url' => 'HTTPS://idp.example.com/done',
    ], domain: 'other.com'));

    (require database_path('migrations/2026_12_31_010000_clear_unsafe_sso_urls.php'))->up();

    expect(DB::table('workspace_sso_connections')->where('id', $bad->id)->first(['idp_sso_url', 'idp_slo_url', 'idp_slo_response_url', 'idp_metadata_slo_url']))
        ->toEqual((object) ['idp_sso_url' => 'https://idp.example.com/saml/sso', 'idp_slo_url' => null, 'idp_slo_response_url' => null, 'idp_metadata_slo_url' => null])
        ->and($good->refresh()->idp_slo_url)->toBe('https://idp.example.com/saml/slo')
        ->and($good->idp_slo_response_url)->toBe('HTTPS://idp.example.com/done');
});
