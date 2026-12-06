<?php

use App\Enums\Plan;
use App\Models\Workspace;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\SamlClient;
use App\Sso\SsoResolver;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Crypt\RSA;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;

const SSO_ISSUER = 'https://idp.example.com';
const SSO_IDP_ENTITY = 'https://idp.example.com/saml';

function ssoWorkspace(string $type = 'oidc', array $connection = [], Plan $plan = Plan::Business, string $domain = 'acme.com'): Workspace
{
    $workspace = Workspace::factory()->onPlan($plan)->create();
    $emailDomain = $workspace->emailDomains()->create(['domain' => $domain]);
    $emailDomain->forceFill(['verified_at' => now()])->save();

    $model = WorkspaceSsoConnection::forWorkspace($workspace)->create(['type' => $type, 'name' => $type === 'saml' ? 'Okta' : 'Acme IdP']);
    $model->domains()->attach($emailDomain);
    $model->forceFill($type === 'saml' ? [
        'idp_entity_id' => SSO_IDP_ENTITY,
        'idp_sso_url' => 'https://idp.example.com/saml/sso',
        'idp_certificates' => [ssoCertBody(ssoSamlKeys())],
        'sp_encryption_certificate' => ssoSpEncryptionKeys()['cert'],
        'sp_encryption_private_key' => ssoSpEncryptionKeys()['key'],
        'require_encrypted_assertions' => false,
    ] : [
        'issuer' => SSO_ISSUER,
        'client_id' => 'serveros-client',
        'client_secret' => 'shh-secret',
    ])->forceFill(['enabled' => true, 'tested_at' => now(), ...$connection])->save();

    return $workspace->refresh();
}

function ssoConnection(Workspace $workspace): WorkspaceSsoConnection
{
    return WorkspaceSsoConnection::forWorkspace($workspace)->firstOrFail();
}

function ssoHost(Workspace $workspace, string $path): string
{
    return $workspace->url($path);
}

function ssoRoot(string $path): string
{
    return rtrim((string) config('app.url'), '/').$path;
}

/** @param  array<string, list<string>>  $answers */
function ssoFakeDns(array $answers = []): void
{
    app()->instance(SsoResolver::class, new class($answers) extends SsoResolver
    {
        /** @param  array<string, list<string>>  $answers */
        public function __construct(private array $answers) {}

        public function lookup(string $host): array
        {
            $host = trim($host, '[]');

            return $this->answers[$host] ?? (filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ['93.184.216.34']);
        }
    });
}

/** @return array{private: string, jwk: array<string, string>} */
function ssoOidcKeys(string $kid = 'key-1'): array
{
    static $keys = [];
    if (! isset($keys[$kid])) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $details = openssl_pkey_get_details($key);
        $keys[$kid] = [
            'private' => $private,
            'jwk' => [
                'kty' => 'RSA',
                'use' => 'sig',
                'alg' => 'RS256',
                'kid' => $kid,
                'n' => rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '='),
                'e' => rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '='),
            ],
        ];
    }

    return $keys[$kid];
}

function ssoIdToken(array $claims, string $kid = 'key-1', string $alg = 'RS256'): string
{
    $claims += [
        'iss' => SSO_ISSUER,
        'aud' => 'serveros-client',
        'sub' => 'idp-user-1',
        'email' => 'ada@acme.com',
        'name' => 'Ada Lovelace',
        'iat' => now()->getTimestamp(),
        'exp' => now()->addMinutes(5)->getTimestamp(),
    ];
    $claims = array_filter($claims, fn ($value) => $value !== null);

    return JWT::encode($claims, ssoOidcKeys($kid)['private'], $alg, $kid);
}

function ssoFakeOidc(): void
{
    ssoFakeDns();
    $GLOBALS['ssoJwks'] = [ssoOidcKeys()['jwk']];
    $GLOBALS['ssoTokenAnswer'] = fn () => [];
    $GLOBALS['ssoUserinfo'] = ['sub' => 'idp-user-1', 'email' => 'ada@acme.com'];

    Http::fake(function (HttpRequest $request) {
        return match (true) {
            $request->url() === SSO_ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => SSO_ISSUER,
                'authorization_endpoint' => SSO_ISSUER.'/authorize',
                'token_endpoint' => SSO_ISSUER.'/token',
                'jwks_uri' => SSO_ISSUER.'/jwks',
                'userinfo_endpoint' => SSO_ISSUER.'/userinfo',
                'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            ]),
            $request->url() === SSO_ISSUER.'/jwks' => Http::response(['keys' => $GLOBALS['ssoJwks']]),
            $request->url() === SSO_ISSUER.'/token' => Http::response(($GLOBALS['ssoTokenAnswer'])($request)),
            $request->url() === SSO_ISSUER.'/userinfo' => Http::response($GLOBALS['ssoUserinfo']),
            default => Http::response('not found', 404),
        };
    });
}

function ssoOidcSignIn(object $test, Workspace $workspace, array $claims = [], string $query = '', string $kid = 'key-1', ?string $token = null): TestResponse
{
    $start = $test->get(ssoRoot('/sso/'.$workspace->slug.$query));
    $start->assertRedirect();
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $params);

    $GLOBALS['ssoTokenAnswer'] = fn () => ['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $token ?? ssoIdToken($claims + ['nonce' => $params['nonce']], $kid)];

    return $test->get($params['redirect_uri'].'?'.http_build_query(['state' => $params['state'], 'code' => 'the-code']));
}

function ssoSpEncryptionKeys(string $name = 'sp'): array
{
    static $pairs = [];
    if (! isset($pairs[$name])) {
        $pair = SamlClient::generateKeyPair("ServerOS test {$name}", 2048);
        $pairs[$name] = ['cert' => $pair['certificate'], 'key' => $pair['key']];
    }

    return $pairs[$name];
}

/** @return array{cert: string, key: string} */
function ssoSamlKeys(string $name = 'idp'): array
{
    static $pairs = [];
    if (! isset($pairs[$name])) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => "Test {$name}"], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);
        $pairs[$name] = ['cert' => $certPem, 'key' => $keyPem];
    }

    return $pairs[$name];
}

/** @param  array{cert: string, key: string}  $pair */
function ssoCertBody(array $pair): string
{
    return (string) preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $pair['cert']);
}

/** @param  array{nameId?: string, email?: string|null, groups?: list<string>, inResponseTo?: string|null, audience?: string, destination?: string, recipient?: string, issuer?: string, notBefore?: int, notOnOrAfter?: int, assertionId?: string, sign?: 'assertion'|'response'|'none', keys?: array{cert: string, key: string}, attributes?: array<string, list<string>>, sessionIndex?: string, encrypt?: string, dataAlg?: string, keyAlg?: string, digest?: string|null}  $o */
function ssoSamlResponse(WorkspaceSsoConnection $connection, array $o = []): string
{
    $now = time();
    $t = fn (int $at) => gmdate('Y-m-d\TH:i:s\Z', $at);
    $acs = $connection->acsUrl();
    $issuer = $o['issuer'] ?? SSO_IDP_ENTITY;
    $inResponseTo = array_key_exists('inResponseTo', $o) ? $o['inResponseTo'] : null;
    $irt = $inResponseTo === null ? '' : ' InResponseTo="'.$inResponseTo.'"';
    $notBefore = $o['notBefore'] ?? $now - 60;
    $notOnOrAfter = $o['notOnOrAfter'] ?? $now + 300;
    $assertionId = $o['assertionId'] ?? '_a'.Str::random(32);
    $keys = $o['keys'] ?? ssoSamlKeys();
    $sign = $o['sign'] ?? 'assertion';

    $attributes = $o['attributes'] ?? array_filter([
        'email' => array_key_exists('email', $o) ? ($o['email'] === null ? null : [$o['email']]) : ['ada@acme.com'],
        'displayName' => ['Ada Lovelace'],
        'groups' => $o['groups'] ?? [],
    ], fn ($values) => $values !== null && $values !== []);
    $attributeXml = '';
    foreach ($attributes as $name => $values) {
        $attributeXml .= '<saml:Attribute Name="'.htmlspecialchars($name).'" NameFormat="urn:oasis:names:tc:SAML:2.0:attrname-format:basic">';
        foreach ($values as $value) {
            $attributeXml .= '<saml:AttributeValue xsi:type="xs:string">'.htmlspecialchars($value).'</saml:AttributeValue>';
        }
        $attributeXml .= '</saml:Attribute>';
    }
    foreach ($o['roles'] ?? [] as $role) {
        $attributeXml .= '<saml:Attribute Name="Role"><saml:AttributeValue xsi:type="xs:string">'.htmlspecialchars($role).'</saml:AttributeValue></saml:Attribute>';
    }

    $assertion = '<saml:Assertion xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" ID="'.$assertionId.'" Version="2.0" IssueInstant="'.$t($now).'">'
        .'<saml:Issuer>'.$issuer.'</saml:Issuer>'
        .'<saml:Subject><saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">'.htmlspecialchars($o['nameId'] ?? 'ada@acme.com').'</saml:NameID>'
        .'<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer"><saml:SubjectConfirmationData NotOnOrAfter="'.$t($notOnOrAfter).'" Recipient="'.($o['recipient'] ?? $acs).'"'.$irt.'/></saml:SubjectConfirmation></saml:Subject>'
        .'<saml:Conditions NotBefore="'.$t($notBefore).'" NotOnOrAfter="'.$t($notOnOrAfter).'"><saml:AudienceRestriction><saml:Audience>'.($o['audience'] ?? $connection->spEntityId()).'</saml:Audience></saml:AudienceRestriction></saml:Conditions>'
        .'<saml:AuthnStatement AuthnInstant="'.$t($now).'" SessionIndex="'.($o['sessionIndex'] ?? '_s1').'"><saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:PasswordProtectedTransport</saml:AuthnContextClassRef></saml:AuthnContext></saml:AuthnStatement>'
        .($attributeXml === '' ? '' : '<saml:AttributeStatement>'.$attributeXml.'</saml:AttributeStatement>')
        .'</saml:Assertion>';

    $sigAlg = $o['sigAlg'] ?? XMLSecurityKey::RSA_SHA256;
    $digestAlg = $o['digestAlg'] ?? XMLSecurityDSig::SHA256;
    if ($sign === 'assertion') {
        $assertion = ssoSignXml($assertion, $keys, $sigAlg, $digestAlg);
    }
    if (isset($o['encrypt'])) {
        $assertion = '<saml:EncryptedAssertion>'.ssoEncryptXml($assertion, $o['encrypt'], $o['dataAlg'] ?? XMLSecurityKey::AES256_GCM, $o['keyAlg'] ?? XMLSecurityKey::RSA_OAEP_MGF1P, array_key_exists('digest', $o) ? $o['digest'] : null, $o['mgf'] ?? null).'</saml:EncryptedAssertion>';
    }

    $response = '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_r'.Str::random(32).'" Version="2.0" IssueInstant="'.$t($now).'" Destination="'.($o['destination'] ?? $acs).'"'.$irt.'>'
        .'<saml:Issuer>'.$issuer.'</saml:Issuer>'
        .'<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
        .$assertion
        .'</samlp:Response>';

    if ($sign === 'response') {
        $response = ssoSignXml($response, $keys, $sigAlg, $digestAlg);
    }

    return base64_encode($response);
}

/** @param  array{cert: string, key: string}  $keys */
function ssoSignXml(string $xml, array $keys, string $sigAlg = XMLSecurityKey::RSA_SHA256, string $digestAlg = XMLSecurityDSig::SHA256): string
{
    $dom = new DOMDocument;
    $dom->loadXML($xml);
    $root = $dom->documentElement;

    $dsig = new XMLSecurityDSig;
    $dsig->setCanonicalMethod(XMLSecurityDSig::EXC_C14N);
    $dsig->addReference($root, $digestAlg, ['http://www.w3.org/2000/09/xmldsig#enveloped-signature', XMLSecurityDSig::EXC_C14N], ['id_name' => 'ID', 'overwrite' => false]);
    $key = new XMLSecurityKey($sigAlg, ['type' => 'private']);
    $key->loadKey($keys['key']);
    $dsig->sign($key);
    $dsig->add509Cert($keys['cert']);

    $issuer = null;
    foreach ($root->childNodes as $child) {
        if ($child instanceof DOMElement && $child->localName === 'Issuer') {
            $issuer = $child;
            break;
        }
    }
    $dsig->insertSignature($root, $issuer?->nextSibling);

    return $dom->saveXML($root);
}

function ssoSamlStart(object $test, Workspace $workspace, string $query = ''): array
{
    $start = $test->get(ssoRoot('/sso/'.$workspace->slug.$query));
    $start->assertRedirect();
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $params);
    $xml = gzinflate(base64_decode($params['SAMLRequest']));
    preg_match('/ID="([^"]+)"/', $xml, $m);

    return [$m[1], $params['RelayState']];
}

function ssoSamlPost(object $test, WorkspaceSsoConnection $connection, string $response, ?string $relay = null): TestResponse
{
    $acs = $test->post($connection->acsUrl(), array_filter(['SAMLResponse' => $response, 'RelayState' => $relay]));
    $acs->assertStatus(303);

    return $test->get((string) $acs->headers->get('Location'));
}

function ssoEncryptXml(string $element, string $certPem, string $dataAlg, string $keyAlg, ?string $digest = null, ?string $mgf = null): string
{
    $content = new XMLSecurityKey($dataAlg);
    $content->generateSessionKey();
    $cipher = base64_encode($content->encryptData($element));

    $public = PublicKeyLoader::loadPublicKey(openssl_pkey_get_details(openssl_pkey_get_public($certPem))['key']);
    if ($keyAlg === XMLSecurityKey::RSA_1_5) {
        $wrapped = $public->withPadding(RSA::ENCRYPTION_PKCS1)->encrypt($content->key);
    } else {
        $hash = match ($digest) {
            'http://www.w3.org/2001/04/xmlenc#sha256' => 'sha256',
            'http://www.w3.org/2001/04/xmlenc#sha512' => 'sha512',
            default => 'sha1',
        };
        $wrapped = $public->withPadding(RSA::ENCRYPTION_OAEP)->withHash($hash)->withMGFHash($mgf === 'http://www.w3.org/2009/xmlenc11#mgf1sha256' ? 'sha256' : 'sha1')->encrypt($content->key);
    }
    $digestXml = ($digest !== null ? '<ds:DigestMethod Algorithm="'.$digest.'"/>' : '')
        .($mgf !== null ? '<xenc11:MGF xmlns:xenc11="http://www.w3.org/2009/xmlenc11#" Algorithm="'.$mgf.'"/>' : '');

    return '<xenc:EncryptedData xmlns:xenc="http://www.w3.org/2001/04/xmlenc#" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" Type="http://www.w3.org/2001/04/xmlenc#Element">'
        .'<xenc:EncryptionMethod Algorithm="'.$dataAlg.'"/>'
        .'<ds:KeyInfo><xenc:EncryptedKey><xenc:EncryptionMethod Algorithm="'.$keyAlg.'">'.$digestXml.'</xenc:EncryptionMethod>'
        .'<xenc:CipherData><xenc:CipherValue>'.base64_encode($wrapped).'</xenc:CipherValue></xenc:CipherData></xenc:EncryptedKey></ds:KeyInfo>'
        .'<xenc:CipherData><xenc:CipherValue>'.$cipher.'</xenc:CipherValue></xenc:CipherData>'
        .'</xenc:EncryptedData>';
}
