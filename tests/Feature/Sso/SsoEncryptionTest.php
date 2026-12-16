<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\SamlClient;
use App\Sso\SamlDecrypter;
use App\Sso\SsoException;
use App\Support\Activity\ActivityGroups;
use App\Support\Activity\ActivityLine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeDns();
});

function encryptedWorkspace(array $connection = []): Workspace
{
    return ssoWorkspace('saml', ['require_encrypted_assertions' => true, ...$connection]);
}

test('an encrypted assertion is decrypted and signs in', function (string $dataAlg, string $keyAlg, ?string $digest, ?string $mgf = null) {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, [
        'inResponseTo' => $requestId,
        'encrypt' => ssoSpEncryptionKeys()['cert'],
        'dataAlg' => $dataAlg,
        'keyAlg' => $keyAlg,
        'digest' => $digest,
        'mgf' => $mgf,
    ]), $relay)->assertRedirect($workspace->url());

    $this->assertAuthenticatedAs(User::query()->where('email', 'ada@acme.com')->sole());
})->with([
    'AES-256-GCM, RSA-OAEP-MGF1P' => [XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP_MGF1P, null],
    'AES-128-GCM, RSA-OAEP with SHA-256' => [XMLSecurityKey::AES128_GCM, XMLSecurityKey::RSA_OAEP, 'http://www.w3.org/2001/04/xmlenc#sha256'],
    'AES-256-GCM, RSA-OAEP-MGF1P with SHA-256' => [XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP_MGF1P, 'http://www.w3.org/2001/04/xmlenc#sha256'],
    'AES-256-GCM, RSA-OAEP with SHA-256 and MGF1-SHA-256' => [XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP, 'http://www.w3.org/2001/04/xmlenc#sha256', 'http://www.w3.org/2009/xmlenc11#mgf1sha256'],
]);

test('an unencrypted assertion is refused, with a message that says why, when encryption is required', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId]), $relay)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $message) => str_contains($message, 'sent the sign-in unencrypted, and this connection requires encrypted assertions'));
    $this->assertGuest();
});

test('with the requirement off, plain and encrypted assertions both sign in', function () {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);

    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId]), $relay)->assertRedirect($workspace->url());
    auth()->logout();

    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => ssoSpEncryptionKeys()['cert']]), $relay)
        ->assertRedirect($workspace->url());
    $this->assertAuthenticated();
});

test('an assertion encrypted to another key is refused', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => ssoSpEncryptionKeys('stranger')['cert']]), $relay)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', SamlDecrypter::FAILED);
    $this->assertGuest();
});

test('RSA 1.5 key transport, AES-CBC and other content ciphers are refused', function (string $dataAlg, string $keyAlg) {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => ssoSpEncryptionKeys()['cert'], 'dataAlg' => $dataAlg, 'keyAlg' => $keyAlg]), $relay)
        ->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();
})->with([
    'RSA 1.5' => [XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_1_5],
    'AES-256-CBC' => [XMLSecurityKey::AES256_CBC, XMLSecurityKey::RSA_OAEP_MGF1P],
    'AES-128-CBC' => [XMLSecurityKey::AES128_CBC, XMLSecurityKey::RSA_OAEP_MGF1P],
    'AES-192-GCM' => [XMLSecurityKey::AES192_GCM, XMLSecurityKey::RSA_OAEP_MGF1P],
    'Triple DES' => [XMLSecurityKey::TRIPLEDES_CBC, XMLSecurityKey::RSA_OAEP_MGF1P],
]);

function encryptedResponseWith(WorkspaceSsoConnection $connection, string $requestId, Closure $encryptedData): string
{
    $xml = base64_decode(ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => ssoSpEncryptionKeys()['cert']]));

    return base64_encode((string) preg_replace('#<xenc:EncryptedData .*</xenc:EncryptedData>#s', $encryptedData(), $xml));
}

test('every way an encrypted assertion fails to open or read says the same thing, here and in a test sign-in', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    $cert = ssoSpEncryptionKeys()['cert'];
    $cases = [
        'another key' => fn () => ssoEncryptXml('<saml:Assertion xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"/>', ssoSpEncryptionKeys('stranger')['cert'], XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP_MGF1P),
        'not XML inside' => fn () => ssoEncryptXml('this is not < xml', $cert, XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP_MGF1P),
        'not an assertion inside' => fn () => ssoEncryptXml('<saml:Foo xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion">x</saml:Foo>', $cert, XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP_MGF1P),
        'an assertion that breaks the schema' => fn () => ssoEncryptXml('<saml:Assertion xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_x" Version="2.0" IssueInstant="2026-01-01T00:00:00Z"><saml:Nonsense/></saml:Assertion>', $cert, XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP_MGF1P),
        'a broken ciphertext' => fn () => (string) preg_replace_callback('#(<xenc:CipherData><xenc:CipherValue>)([^<]+)(</xenc:CipherValue></xenc:CipherData></xenc:EncryptedData>)#', fn ($m) => $m[1].base64_encode(substr(base64_decode($m[2]), 0, 20)).$m[3], ssoEncryptXml('<x/>', $cert, XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP_MGF1P)),
        'no key' => fn () => (string) preg_replace('#<ds:KeyInfo>.*</ds:KeyInfo>#s', '', ssoEncryptXml('<x/>', $cert, XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_OAEP_MGF1P)),
    ];

    foreach ($cases as $case => $data) {
        [$requestId, $relay] = ssoSamlStart($this, $workspace);
        ssoSamlPost($this, $connection, encryptedResponseWith($connection, $requestId, $data), $relay)
            ->assertRedirect(ssoRoot('/login'))
            ->assertSessionHas('oauth_error', SamlDecrypter::FAILED);
        $this->assertGuest();
    }

    foreach ($cases as $case => $data) {
        $this->actingAs($workspace->owner);
        [$requestId, $relay] = ssoSamlStart($this, $workspace, '?test=1');
        $finish = ssoSamlPost($this, $connection, encryptedResponseWith($connection, $requestId, $data), $relay);
        parse_str((string) parse_url((string) $finish->headers->get('Location'), PHP_URL_QUERY), $query);
        $outcome = Cache::get('sso:test:'.$query['sso_test']);
        expect($outcome['ok'])->toBeFalse()
            ->and($outcome['error'])->toBe(SamlDecrypter::FAILED)
            ->and($outcome['detail'])->toBe(SamlDecrypter::FAILED_DETAIL);
    }
    expect(Activity::query()->where('action', 'sso.connection_test')->pluck('meta')->unique()->values()->all())->toBe([['ok' => false]]);
});

test('signatures and digests weaker than SHA-256 are refused', function (string $signature, string $digest) {
    $workspace = ssoWorkspace('saml');
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'sigAlg' => $signature, 'digestAlg' => $digest]), $relay)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $message) => str_contains($message, 'signs the sign-in with an algorithm ServerOS doesn’t accept'));
    $this->assertGuest();

    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'sigAlg' => $signature, 'digestAlg' => $digest, 'encrypt' => ssoSpEncryptionKeys()['cert']]), $relay)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $message) => str_contains($message, 'algorithm ServerOS doesn’t accept'));

    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    WorkspaceSsoConnection::forWorkspace($workspace)->update(['want_assertions_signed' => false]);
    ssoSamlPost($this, ssoConnection($workspace), ssoSamlResponse(ssoConnection($workspace), ['inResponseTo' => $requestId, 'sign' => 'response', 'sigAlg' => $signature, 'digestAlg' => $digest]), $relay)
        ->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();
})->with([
    'RSA-SHA1' => [XMLSecurityKey::RSA_SHA1, XMLSecurityDSig::SHA256],
    'SHA-1 digest' => [XMLSecurityKey::RSA_SHA256, XMLSecurityDSig::SHA1],
]);

test('a decrypted assertion is checked against the schema, and InResponseTo is read from it', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    $xml = base64_decode(ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => ssoSpEncryptionKeys()['cert']]));
    $xml = (string) preg_replace('#(<samlp:Response [^>]*) InResponseTo="[^"]+"#', '$1', $xml, 1);
    ssoSamlPost($this, $connection, base64_encode($xml), $relay)->assertRedirect($workspace->url());
    $this->assertAuthenticated();
});

test('a tampered encrypted assertion is refused', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    $xml = base64_decode(ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => ssoSpEncryptionKeys()['cert']]));
    $xml = preg_replace_callback('#(<xenc:CipherValue>)([^<]+)(</xenc:CipherValue></xenc:CipherData></xenc:EncryptedData>)#', function ($m) {
        $raw = base64_decode($m[2]);
        $raw[20] = chr(ord($raw[20]) ^ 0x01);

        return $m[1].base64_encode($raw).$m[3];
    }, $xml);

    ssoSamlPost($this, $connection, base64_encode($xml), $relay)->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();
});

test('an encrypted assertion still needs its signature', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    [$requestId, $relay] = ssoSamlStart($this, $workspace);

    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'sign' => 'none', 'encrypt' => ssoSpEncryptionKeys()['cert']]), $relay)
        ->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();
});

test('rotation: the next certificate works alongside the old one, and once finished only it does', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    $old = $connection->sp_encryption_certificate;
    $this->actingAs($workspace->owner);

    $this->post(ssoHost($workspace, "/settings/sso/{$connection->uid}/rotation"))->assertSessionHasNoErrors();
    $connection->refresh();
    $next = (string) $connection->sp_encryption_next_certificate;
    expect($next)->toContain('BEGIN CERTIFICATE')->not->toBe($old)
        ->and(substr_count($this->get($connection->metadataUrl())->getContent(), 'use="encryption"'))->toBe(2);
    $this->post(ssoHost($workspace, "/settings/sso/{$connection->uid}/rotation"))->assertSessionHasErrors('rotation');
    auth()->logout();

    foreach ([$old, $next] as $cert) {
        [$requestId, $relay] = ssoSamlStart($this, $workspace);
        ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => $cert]), $relay)->assertRedirect($workspace->url());
        auth()->logout();
    }

    $this->actingAs($workspace->owner)->delete(ssoHost($workspace, "/settings/sso/{$connection->uid}/rotation"))->assertSessionHasNoErrors();
    $connection->refresh();
    expect($connection->sp_encryption_certificate)->toBe($next)
        ->and($connection->sp_encryption_next_certificate)->toBeNull()
        ->and(substr_count($this->get($connection->metadataUrl())->getContent(), 'use="encryption"'))->toBe(1);
    auth()->logout();

    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => $old]), $relay)->assertRedirect(ssoRoot('/login'));
    $this->assertGuest();

    [$requestId, $relay] = ssoSamlStart($this, $workspace);
    ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => $next]), $relay)->assertRedirect($workspace->url());

    expect(Activity::query()->where('workspace_id', $workspace->id)->pluck('action')->all())
        ->toContain('sso.encryption_rotation_start', 'sso.encryption_rotation_finish');
});

test('finishing a rotation that wasn’t started says so', function () {
    $workspace = encryptedWorkspace();

    $this->actingAs($workspace->owner)
        ->delete(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid.'/rotation'))
        ->assertSessionHasErrors('rotation');
});

test('a new SAML connection gets its own 3072-bit encryption key, kept encrypted, and requires encrypted assertions', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();

    $this->actingAs($workspace->owner)->post(ssoHost($workspace, '/settings/sso'), ['type' => 'saml', 'name' => 'Okta'])->assertSessionHasNoErrors();

    $connection = ssoConnection($workspace);
    $key = openssl_pkey_get_details(openssl_pkey_get_public((string) $connection->sp_encryption_certificate));
    $cert = openssl_x509_parse((string) $connection->sp_encryption_certificate);
    expect($connection->require_encrypted_assertions)->toBeTrue()
        ->and($key['bits'])->toBe(3072)
        ->and($cert['validTo_time_t'])->toBeGreaterThan(now()->addYears(9)->getTimestamp())
        ->and(openssl_x509_check_private_key((string) $connection->sp_encryption_certificate, (string) $connection->sp_encryption_private_key))->toBeTrue()
        ->and(DB::table('workspace_sso_connections')->value('sp_encryption_private_key'))->not->toContain('PRIVATE KEY')
        ->and($connection->sp_certificate)->toBeNull();

    expect(json_encode($this->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security'))->viewData('page')))
        ->not->toContain('PRIVATE KEY');
});

test('the metadata keeps the signing and encryption certificates apart, with the algorithms we take', function () {
    $workspace = encryptedWorkspace();
    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['sign_requests' => true])->assertSessionHasNoErrors();
    $connection = ssoConnection($workspace);
    auth()->logout();

    $xml = $this->get($connection->metadataUrl())->assertOk()->getContent();
    $dom = new DOMDocument;
    $dom->loadXML($xml);
    $descriptors = [];
    foreach ($dom->getElementsByTagNameNS('urn:oasis:names:tc:SAML:2.0:metadata', 'KeyDescriptor') as $node) {
        $descriptors[$node->getAttribute('use')] = trim($node->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'X509Certificate')->item(0)->textContent);
    }
    $algorithms = [];
    foreach ($dom->getElementsByTagNameNS('*', 'EncryptionMethod') as $node) {
        $algorithms[] = $node->getAttribute('Algorithm');
    }

    expect($descriptors['signing'])->toBe(SamlClient::normalizeCertificate((string) $connection->sp_certificate))
        ->and($descriptors['encryption'])->toBe(SamlClient::normalizeCertificate((string) $connection->sp_encryption_certificate))
        ->and($descriptors['signing'])->not->toBe($descriptors['encryption'])
        ->and($xml)->toContain('Algorithm="http://www.w3.org/2009/xmlenc11#aes256-gcm"')
        ->toContain('Algorithm="http://www.w3.org/2009/xmlenc11#aes128-gcm"')
        ->and($algorithms)->not->toBeEmpty()
        ->and(array_filter($algorithms, fn (string $algorithm) => str_ends_with($algorithm, '-cbc')))->toBe([])
        ->and($xml)
        ->toContain('Algorithm="http://www.w3.org/2001/04/xmlenc#rsa-oaep-mgf1p"')
        ->toContain('SingleLogoutService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="'.$connection->slsUrl().'"')
        ->toContain('AuthnRequestsSigned="true"');
});

test('the encryption certificate downloads as PEM, for managers only', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($workspace->owner)->get(ssoHost($workspace, "/settings/sso/{$connection->uid}/certificate"))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/x-pem-file')
        ->assertHeader('Content-Disposition', 'attachment; filename="serveros-sso-'.$workspace->slug.'-encryption.pem"')
        ->assertContent((string) $connection->sp_encryption_certificate);
    $this->actingAs($workspace->owner)->get(ssoHost($workspace, "/settings/sso/{$connection->uid}/certificate?use=next"))->assertNotFound();
    $this->actingAs($workspace->owner)->get(ssoHost($workspace, "/settings/sso/{$connection->uid}/certificate?use=signing"))->assertNotFound();
    $this->actingAs($member)->get(ssoHost($workspace, "/settings/sso/{$connection->uid}/certificate"))->assertForbidden();
});

test('the settings page shows each encryption certificate’s fingerprints and expiry', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);
    $der = base64_decode((string) SamlClient::normalizeCertificate((string) $connection->sp_encryption_certificate));

    $this->actingAs($workspace->owner)->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sso.connections.0.requireEncryptedAssertions', true)
            ->where('sso.connections.0.encryptionCertificate.sha256', implode(':', str_split(strtoupper(hash('sha256', $der)), 2)))
            ->where('sso.connections.0.encryptionCertificate.sha1', implode(':', str_split(strtoupper(hash('sha1', $der)), 2)))
            ->has('sso.connections.0.encryptionCertificate.expiresAt')
            ->where('sso.connections.0.nextEncryptionCertificate', null));
});

test('turning the requirement off is a change that needs a new test sign-in', function () {
    $workspace = encryptedWorkspace();
    $connection = ssoConnection($workspace);

    $this->actingAs($workspace->owner)->put(ssoHost($workspace, "/settings/sso/{$connection->uid}"), ['require_encrypted_assertions' => false])->assertSessionHasNoErrors();

    expect($connection->fresh()->require_encrypted_assertions)->toBeFalse()
        ->and($connection->fresh()->tested_at)->toBeNull();
});

test('a SAML test sign-in says whether the assertion was encrypted', function () {
    $workspace = encryptedWorkspace(['tested_at' => null]);
    $connection = ssoConnection($workspace);
    $this->actingAs($workspace->owner);
    [$requestId, $relay] = ssoSamlStart($this, $workspace, '?test=1&connection='.$connection->uid);

    $result = ssoSamlPost($this, $connection, ssoSamlResponse($connection, ['inResponseTo' => $requestId, 'encrypt' => ssoSpEncryptionKeys()['cert']]), $relay);

    $this->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security?'.parse_url((string) $result->headers->get('Location'), PHP_URL_QUERY)))
        ->assertInertia(fn (Assert $page) => $page->where('sso.test.ok', true)->where('sso.test.encrypted', true)->where('sso.test.connection', $connection->uid));
});

test('a connection made before keys existed gets them the first time it needs them', function () {
    $workspace = ssoWorkspace('saml', ['sp_encryption_certificate' => null, 'sp_encryption_private_key' => null]);
    $connection = ssoConnection($workspace);

    $this->get($connection->metadataUrl())->assertOk()->assertSee('use="encryption"', false);
    expect($connection->fresh()->sp_encryption_certificate)->toContain('BEGIN CERTIFICATE');
});

test('rotation and its activity lines read as sentences under Security', function () {
    foreach (['sso.encryption_rotation_start', 'sso.encryption_rotation_finish'] as $action) {
        expect(ActivityLine::describe(new Activity(['action' => $action, 'subject' => 'Okta']), true)['verb'])->not->toBe($action)
            ->and(ActivityGroups::of($action))->toBe('security');
    }
    expect(WorkspaceSsoConnection::describePem(ssoSpEncryptionKeys()['cert'])['sha256'])->toMatch('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/');
});

test('finishing a rotation with nothing next throws', function () {
    $workspace = encryptedWorkspace();

    app(SamlClient::class)->finishRotation(ssoConnection($workspace));
})->throws(SsoException::class);

test('keys made by another request in the meantime are used, not made again', function () {
    $workspace = ssoWorkspace('saml', ['sp_encryption_certificate' => null, 'sp_encryption_private_key' => null]);
    $stale = ssoConnection($workspace);
    expect($stale->sp_encryption_certificate)->toBeNull();

    app(SamlClient::class)->ensureKeys(ssoConnection($workspace));
    $saved = ssoConnection($workspace)->sp_encryption_certificate;

    app(SamlClient::class)->ensureKeys($stale);

    expect($stale->sp_encryption_certificate)->toBe($saved)
        ->and(ssoConnection($workspace)->sp_encryption_certificate)->toBe($saved);
});

test('connections made before encryption existed don’t require it; new ones do', function () {
    $workspace = Workspace::factory()->create();
    $id = DB::table('workspace_sso_connections')->insertGetId([
        'workspace_id' => $workspace->id, 'uid' => str_repeat('a', 24), 'type' => 'saml', 'name' => 'Okta', 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect((bool) DB::table('workspace_sso_connections')->where('id', $id)->value('require_encrypted_assertions'))->toBeTrue();
    expect(file_get_contents(__DIR__.'/../../../database/migrations/2026_11_21_000000_complete_sso.php'))
        ->toContain("boolean('require_encrypted_assertions')->default(false)")
        ->toContain("boolean('require_encrypted_assertions')->default(true)->change()");
});
