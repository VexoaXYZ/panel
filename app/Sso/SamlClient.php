<?php

namespace App\Sso;

use App\Sso\Models\WorkspaceSsoConnection;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\IdPMetadataParser;
use OneLogin\Saml2\Metadata;
use OneLogin\Saml2\Response;
use OneLogin\Saml2\Settings;
use OneLogin\Saml2\Utils;
use OneLogin\Saml2\ValidationError;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use Throwable;

final class SamlClient
{
    public const array EMAIL_ATTRIBUTES = [
        'email', 'mail', 'emailaddress', 'Email', 'EmailAddress',
        WorkspaceSsoConnection::ENTRA_EMAIL,
        'urn:oid:0.9.2342.19200300.100.1.3',
    ];

    public const array GROUP_ATTRIBUTES = [
        'groups', 'Groups', 'memberOf', WorkspaceSsoConnection::ENTRA_GROUPS,
    ];

    public const int ENCRYPTION_KEY_BITS = 3072;

    public const array SIGNATURE_METHODS = [XMLSecurityKey::RSA_SHA256, XMLSecurityKey::RSA_SHA384, XMLSecurityKey::RSA_SHA512];

    public const array DIGEST_METHODS = [
        'http://www.w3.org/2001/04/xmlenc#sha256',
        'http://www.w3.org/2001/04/xmldsig-more#sha384',
        'http://www.w3.org/2001/04/xmlenc#sha512',
    ];

    public const array NAME_ATTRIBUTES = [
        'name', 'displayName', 'displayname', WorkspaceSsoConnection::ENTRA_NAME, 'urn:oid:2.16.840.1.113730.3.1.241',
    ];

    /** @return array{0: string, 1: string} */
    public function loginUrl(WorkspaceSsoConnection $connection, string $relayState): array
    {
        if (! SsoHttp::isBrowserSafe($connection->idp_sso_url)) {
            throw new SsoException('This connection’s sign-in URL needs to start with https://. Ask your admin to check it.');
        }
        $this->ensureKeys($connection);
        $auth = new Auth($this->settings($connection));
        $url = $auth->login($relayState, [], false, false, true, false);

        return [$url, (string) $auth->getLastRequestID()];
    }

    public function metadata(WorkspaceSsoConnection $connection): string
    {
        $this->ensureKeys($connection);
        $sp = [
            'entityId' => $connection->spEntityId(),
            'assertionConsumerService' => ['url' => $connection->acsUrl(), 'binding' => Constants::BINDING_HTTP_POST],
            'singleLogoutService' => ['url' => $connection->slsUrl(), 'binding' => Constants::BINDING_HTTP_REDIRECT],
            'NameIDFormat' => Constants::NAMEID_EMAIL_ADDRESS,
        ];
        $xml = Metadata::builder($sp, $connection->sign_requests && filled($connection->sp_certificate), $connection->want_assertions_signed);

        $dom = new DOMDocument;
        $dom->loadXML($xml);
        $descriptor = $dom->getElementsByTagNameNS(Constants::NS_MD, 'SPSSODescriptor')->item(0);
        if (! $descriptor instanceof DOMElement) {
            return $xml;
        }
        $redirectSls = $dom->getElementsByTagNameNS(Constants::NS_MD, 'SingleLogoutService')->item(0);
        if ($redirectSls instanceof DOMElement) {
            $post = $dom->createElementNS(Constants::NS_MD, 'md:SingleLogoutService');
            $post->setAttribute('Binding', Constants::BINDING_HTTP_POST);
            $post->setAttribute('Location', $connection->slsUrl());
            $redirectSls->parentNode?->insertBefore($post, $redirectSls->nextSibling);
        }

        $keys = [];
        if (filled($connection->sp_certificate)) {
            $keys[] = ['signing', (string) $connection->sp_certificate];
        }
        foreach ([$connection->sp_encryption_certificate, $connection->sp_encryption_next_certificate] as $cert) {
            if (filled($cert)) {
                $keys[] = ['encryption', (string) $cert];
            }
        }
        $first = $descriptor->firstChild;
        foreach ($keys as [$use, $pem]) {
            $descriptor->insertBefore($this->keyDescriptor($dom, $use, $pem), $first);
        }

        return (string) $dom->saveXML();
    }

    public function ensureKeys(WorkspaceSsoConnection $connection): void
    {
        if (! $connection->isSaml() || ! $this->needsKeys($connection)) {
            return;
        }
        if (! $connection->exists) {
            $this->makeKeys($connection);

            return;
        }

        // One at a time: two requests mustn't each make and publish a different key pair.
        Cache::lock('sso:keys:'.$connection->id, 30)->block(15, function () use ($connection): void {
            $fresh = WorkspaceSsoConnection::query()->whereKey($connection->id)->first();
            if ($fresh !== null) {
                $keys = ['sp_encryption_certificate', 'sp_encryption_private_key', 'sp_certificate', 'sp_private_key'];
                foreach ($keys as $key) {
                    if (blank($connection->{$key}) && filled($fresh->{$key})) {
                        $connection->{$key} = $fresh->{$key};
                        $connection->syncOriginalAttribute($key);
                    }
                }
            }
            if ($this->needsKeys($connection)) {
                $this->makeKeys($connection);
            }
        });
    }

    private function needsKeys(WorkspaceSsoConnection $connection): bool
    {
        return blank($connection->sp_encryption_certificate) || blank($connection->sp_encryption_private_key)
            || (($connection->sign_requests || filled($connection->idp_slo_url)) && (blank($connection->sp_certificate) || blank($connection->sp_private_key)));
    }

    private function makeKeys(WorkspaceSsoConnection $connection): void
    {
        $label = 'ServerOS SSO '.$connection->workspace->slug;
        if (blank($connection->sp_encryption_certificate) || blank($connection->sp_encryption_private_key)) {
            $pair = self::generateKeyPair($label.' encryption', self::ENCRYPTION_KEY_BITS);
            $connection->forceFill(['sp_encryption_certificate' => $pair['certificate'], 'sp_encryption_private_key' => $pair['key']]);
        }
        if (($connection->sign_requests || filled($connection->idp_slo_url)) && (blank($connection->sp_certificate) || blank($connection->sp_private_key))) {
            $pair = self::generateKeyPair($label);
            $connection->forceFill(['sp_certificate' => $pair['certificate'], 'sp_private_key' => $pair['key']]);
        }
        if ($connection->exists && $connection->isDirty()) {
            $connection->save();
        }
    }

    public function startRotation(WorkspaceSsoConnection $connection): void
    {
        $this->ensureKeys($connection);
        $pair = self::generateKeyPair('ServerOS SSO '.$connection->workspace->slug.' encryption', self::ENCRYPTION_KEY_BITS);
        $connection->forceFill(['sp_encryption_next_certificate' => $pair['certificate'], 'sp_encryption_next_private_key' => $pair['key']])->save();
    }

    public function finishRotation(WorkspaceSsoConnection $connection): void
    {
        if (blank($connection->sp_encryption_next_certificate) || blank($connection->sp_encryption_next_private_key)) {
            throw new SsoException('There’s no rotation to finish.');
        }
        $connection->forceFill([
            'sp_encryption_certificate' => $connection->sp_encryption_next_certificate,
            'sp_encryption_private_key' => $connection->sp_encryption_next_private_key,
            'sp_encryption_next_certificate' => null,
            'sp_encryption_next_private_key' => null,
        ])->save();
    }

    /** @return list<string> */
    public static function decryptionKeys(WorkspaceSsoConnection $connection): array
    {
        return array_values(array_filter([
            (string) $connection->sp_encryption_private_key,
            (string) $connection->sp_encryption_next_private_key,
        ], fn (string $key) => $key !== ''));
    }

    private function keyDescriptor(DOMDocument $dom, string $use, string $pem): DOMElement
    {
        $descriptor = $dom->createElementNS(Constants::NS_MD, 'md:KeyDescriptor');
        $descriptor->setAttribute('use', $use);
        $info = $dom->createElementNS(Constants::NS_DS, 'ds:KeyInfo');
        $data = $dom->createElementNS(Constants::NS_DS, 'ds:X509Data');
        $data->appendChild($dom->createElementNS(Constants::NS_DS, 'ds:X509Certificate', (string) self::normalizeCertificate($pem)));
        $info->appendChild($data);
        $descriptor->appendChild($info);
        if ($use === 'encryption') {
            foreach ([XMLSecurityKey::AES256_GCM, XMLSecurityKey::AES128_GCM, XMLSecurityKey::RSA_OAEP_MGF1P, XMLSecurityKey::RSA_OAEP] as $algorithm) {
                $method = $dom->createElementNS(Constants::NS_MD, 'md:EncryptionMethod');
                $method->setAttribute('Algorithm', $algorithm);
                $descriptor->appendChild($method);
            }
        }

        return $descriptor;
    }

    /** @return array{profile: SsoProfile, inResponseTo: string|null, attributes: array<string, list<string>>, nameId: string, nameIdFormat: string|null, sessionIndex: string|null, encrypted: bool} */
    public function consume(WorkspaceSsoConnection $connection, string $samlResponse): array
    {
        if (! $connection->isConfigured()) {
            throw new SsoException('SSO isn’t finished setting up for this workspace.');
        }

        $this->ensureKeys($connection);
        try {
            $settings = new Settings($this->settings($connection, decrypting: true));
            $response = new SamlResponse($settings, $samlResponse, self::decryptionKeys($connection));
        } catch (SsoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new SsoException('The sign-in from your identity provider couldn’t be read.', $e->getMessage());
        }
        if (! self::validSchema($response->document)) {
            throw new SsoException('The sign-in from your identity provider didn’t check out. Try again, or ask your admin to check the connection.', 'The response doesn’t match the SAML protocol schema.');
        }
        if ($response->wasEncrypted() && ! self::validSchema($response->decryptedDocument)) {
            throw SamlDecrypter::failed();
        }
        // php-saml accepts SHA-1 signatures and digests; we don't.
        foreach (array_filter([$response->document, $response->wasEncrypted() ? $response->decryptedDocument : null]) as $document) {
            if (($weak = self::weakSignatureAlgorithm($document)) !== null) {
                throw new SsoException(
                    'Your identity provider signs the sign-in with an algorithm ServerOS doesn’t accept. Set it to sign with RSA-SHA256 and a SHA-256 digest.',
                    'Signature or digest algorithm '.$weak.' isn’t accepted.',
                );
            }
        }

        $valid = $this->atUrl($connection->acsUrl(), fn () => $response->isValid());
        if (! $valid) {
            if ($response->getErrorException()?->getCode() === ValidationError::NO_ENCRYPTED_ASSERTION) {
                throw new SsoException(
                    'Your identity provider sent the sign-in unencrypted, and this connection requires encrypted assertions. Turn on assertion encryption there with ServerOS’s encryption certificate, or ask your admin.',
                    'The assertion isn’t encrypted and Require encrypted assertions is on.',
                );
            }

            throw new SsoException('The sign-in from your identity provider didn’t check out. Try again, or ask your admin to check the connection.', $response->getError());
        }

        $assertionId = (string) $response->getAssertionId();
        $expires = $response->getAssertionNotOnOrAfter() ?: time() + 300;
        $ttl = max(60, $expires - time() + Constants::ALLOWED_CLOCK_DRIFT);
        if ($assertionId === '' || ! Cache::add('sso:saml:seen:'.$connection->id.':'.hash('sha256', $assertionId), true, $ttl)) {
            throw new SsoException('That sign-in has already been used. Start again.', 'Assertion '.$assertionId.' was seen before.');
        }

        try {
            $attributes = $this->attributes($response);
        } catch (Throwable $e) {
            throw new SsoException('The sign-in from your identity provider couldn’t be read.', $e->getMessage());
        }

        return [
            'profile' => $this->toProfile($connection, $response, $attributes),
            'inResponseTo' => $this->inResponseTo($response),
            'attributes' => $attributes,
            'nameId' => (string) $response->getNameId(),
            'nameIdFormat' => $response->getNameIdFormat() ?: null,
            'sessionIndex' => $response->getSessionIndex() ?: null,
            'encrypted' => $response->wasEncrypted(),
        ];
    }

    /** @return array{entityId: string, ssoUrl: string, certificates: list<string>, sloUrl: string|null, sloResponseUrl: string|null} */
    public function parseMetadata(string $xml): array
    {
        try {
            $info = IdPMetadataParser::parseXML($xml);
        } catch (Throwable $e) {
            throw new SsoException('That metadata couldn’t be read.', $e->getMessage());
        }
        $idp = $info['idp'] ?? [];
        $certificates = $idp['x509certMulti']['signing'] ?? (isset($idp['x509cert']) ? [$idp['x509cert']] : []);
        $entityId = $idp['entityId'] ?? null;
        $ssoUrl = $idp['singleSignOnService']['url'] ?? null;

        if (! is_string($entityId) || $entityId === '' || ! is_string($ssoUrl) || $ssoUrl === '') {
            throw new SsoException('That metadata doesn’t describe an identity provider (no entity ID or sign-in URL).');
        }
        $certificates = array_values(array_filter(array_map(fn ($cert) => is_string($cert) ? self::normalizeCertificate($cert) : null, $certificates)));
        if ($certificates === []) {
            throw new SsoException('That metadata has no signing certificate.');
        }

        $slo = $idp['singleLogoutService'] ?? [];
        $sloUrl = is_string($slo['url'] ?? null) && $slo['url'] !== '' ? $slo['url'] : null;
        $sloResponseUrl = is_string($slo['responseUrl'] ?? null) && $slo['responseUrl'] !== '' && $slo['responseUrl'] !== $sloUrl ? $slo['responseUrl'] : null;

        // Browsers are sent to all three, so nothing but a web address gets in, on save or on the daily refresh.
        if (! SsoHttp::isBrowserSafe($ssoUrl)) {
            throw new SsoException('The sign-in URL in that metadata needs to start with https://.');
        }
        foreach ([$sloUrl, $sloResponseUrl] as $logout) {
            if ($logout !== null && ! SsoHttp::isBrowserSafe($logout)) {
                throw new SsoException('The logout URL in that metadata needs to start with https://.');
            }
        }

        return ['entityId' => $entityId, 'ssoUrl' => $ssoUrl, 'certificates' => $certificates, 'sloUrl' => $sloUrl, 'sloResponseUrl' => $sloResponseUrl];
    }

    public function fetchMetadata(string $url): string
    {
        try {
            $response = SsoHttp::get($url, fn (PendingRequest $request) => $request->accept('application/xml, text/xml, */*'));
        } catch (HttpClientException $e) {
            throw new SsoException('We couldn’t fetch the metadata from that address.', $e->getMessage());
        }
        if (! $response->successful() || trim($response->body()) === '') {
            throw new SsoException('We couldn’t fetch the metadata from that address.', 'It answered '.$response->status().'.');
        }

        return $response->body();
    }

    // php-saml's XML Encryption schema predates 1.1: Keycloak's xenc11 parameters are left out of the copy checked.
    public static function validSchema(DOMDocument $document): bool
    {
        $copy = new DOMDocument;
        $copy->loadXML((string) $document->saveXML());
        $xpath = new DOMXPath($copy);
        $xpath->registerNamespace('xenc', Constants::NS_XENC);
        $found = $xpath->query('//xenc:EncryptionMethod/*[namespace-uri()="http://www.w3.org/2009/xmlenc11#"]');
        foreach ($found === false ? [] : iterator_to_array($found) as $node) {
            if ($node instanceof DOMElement) {
                $node->parentNode?->removeChild($node);
            }
        }

        return Utils::validateXML($copy, 'saml-schema-protocol-2.0.xsd') instanceof DOMDocument;
    }

    public static function weakSignatureAlgorithm(DOMDocument $document): ?string
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ds', Constants::NS_DS);
        foreach (['//ds:Signature/ds:SignedInfo/ds:SignatureMethod' => self::SIGNATURE_METHODS, '//ds:Signature/ds:SignedInfo/ds:Reference/ds:DigestMethod' => self::DIGEST_METHODS] as $query => $allowed) {
            $nodes = $xpath->query($query);
            foreach ($nodes === false ? [] : $nodes as $node) {
                $algorithm = $node instanceof DOMElement ? $node->getAttribute('Algorithm') : '';
                if (! in_array($algorithm, $allowed, true)) {
                    return $algorithm !== '' ? $algorithm : 'missing';
                }
            }
        }

        return null;
    }

    public static function normalizeCertificate(string $cert): ?string
    {
        $body = preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $cert) ?? '';
        if ($body === '' || base64_decode($body, true) === false) {
            return null;
        }
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($body, 64, "\n")."-----END CERTIFICATE-----\n";

        return @openssl_x509_read($pem) === false ? null : $body;
    }

    /** @return array{certificate: string, key: string} */
    public static function generateKeyPair(string $commonName, int $bits = 2048): array
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            throw new SsoException('We couldn’t make a signing key. Try again?');
        }
        $csr = openssl_csr_new(['commonName' => mb_substr($commonName, 0, 64)], $key, ['digest_alg' => 'sha256']);
        $cert = $csr === false || $csr === true ? false : openssl_csr_sign($csr, null, $key, 3650, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        if ($cert === false || ! openssl_x509_export($cert, $certPem) || ! openssl_pkey_export($key, $keyPem)) {
            throw new SsoException('We couldn’t make a signing key. Try again?');
        }

        return ['certificate' => $certPem, 'key' => $keyPem];
    }

    /** @return array<string, mixed> */
    public function settings(WorkspaceSsoConnection $connection, bool $decrypting = false): array
    {
        $hasSigningKey = filled($connection->sp_certificate) && filled($connection->sp_private_key);
        $sign = $connection->sign_requests && $hasSigningKey;
        $useEncryptionPair = $decrypting && filled($connection->sp_encryption_certificate) && filled($connection->sp_encryption_private_key);
        $spCert = $useEncryptionPair ? (string) $connection->sp_encryption_certificate : ($hasSigningKey ? (string) $connection->sp_certificate : '');
        $spKey = $useEncryptionPair ? (string) $connection->sp_encryption_private_key : ($hasSigningKey ? (string) $connection->sp_private_key : '');

        return [
            'strict' => true,
            'debug' => false,
            'sp' => [
                'entityId' => $connection->spEntityId(),
                'assertionConsumerService' => [
                    'url' => $connection->acsUrl(),
                    'binding' => Constants::BINDING_HTTP_POST,
                ],
                'singleLogoutService' => [
                    'url' => $connection->slsUrl(),
                    'binding' => Constants::BINDING_HTTP_REDIRECT,
                ],
                'NameIDFormat' => Constants::NAMEID_EMAIL_ADDRESS,
                'x509cert' => $spCert,
                'privateKey' => $spKey,
            ],
            'idp' => [
                'entityId' => (string) $connection->idp_entity_id,
                'singleSignOnService' => [
                    'url' => (string) $connection->idp_sso_url,
                    'binding' => Constants::BINDING_HTTP_REDIRECT,
                ],
                'x509certMulti' => ['signing' => $connection->idp_certificates ?? []],
            ] + (filled($connection->idp_slo_url) ? ['singleLogoutService' => [
                'url' => (string) $connection->idp_slo_url,
                'responseUrl' => (string) ($connection->idp_slo_response_url ?: $connection->idp_slo_url),
                'binding' => Constants::BINDING_HTTP_REDIRECT,
            ]] : []),
            'security' => [
                'authnRequestsSigned' => $sign,
                'logoutRequestSigned' => $hasSigningKey && ! $decrypting,
                'logoutResponseSigned' => $hasSigningKey && ! $decrypting,
                'wantAssertionsEncrypted' => $connection->require_encrypted_assertions && $useEncryptionPair,
                'wantAssertionsSigned' => $connection->want_assertions_signed,
                // Without signed assertions, the whole response must be signed.
                'wantMessagesSigned' => ! $connection->want_assertions_signed,
                'wantNameId' => true,
                'wantXMLValidation' => ! $decrypting,
                'requestedAuthnContext' => false,
                'destinationStrictlyMatches' => true,
                'relaxDestinationValidation' => false,
                'rejectUnsolicitedResponsesWithInResponseTo' => false,
                'allowRepeatAttributeName' => true,
                'signatureAlgorithm' => 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256',
                'digestAlgorithm' => 'http://www.w3.org/2001/04/xmlenc#sha256',
            ],
        ];
    }

    /**
     * @param  array<string, list<string>>  $attributes
     */
    private function toProfile(WorkspaceSsoConnection $connection, Response $response, array $attributes): SsoProfile
    {
        $nameId = trim((string) $response->getNameId());
        $format = (string) $response->getNameIdFormat();
        if ($nameId === '') {
            throw new SsoException('Your identity provider didn’t say who signed in.', 'The assertion has no NameID.');
        }
        if ($format === Constants::NAMEID_TRANSIENT) {
            throw new SsoException('Your identity provider sends a different ID each time. Set its NameID format to email or persistent.', 'NameID format is transient.');
        }

        $email = null;
        foreach (array_filter([$connection->email_attribute, ...self::EMAIL_ATTRIBUTES]) as $name) {
            if (isset($attributes[$name]) && ($email = SsoProfile::normalizeEmail($attributes[$name])) !== null) {
                break;
            }
        }
        $email ??= SsoProfile::normalizeEmail($nameId);
        if ($email === null) {
            throw new SsoException('Your identity provider didn’t send an email address. Send it as the NameID or an email attribute.');
        }

        $groupNames = array_values(array_unique([$connection->group_attribute, ...self::GROUP_ATTRIBUTES]));
        $groups = [];
        foreach ($groupNames as $name) {
            if (isset($attributes[$name])) {
                $groups = SsoProfile::groupsFrom($attributes[$name]);
                break;
            }
        }

        $name = null;
        foreach (array_filter([$connection->name_attribute, ...self::NAME_ATTRIBUTES]) as $attribute) {
            if (isset($attributes[$attribute][0]) && trim($attributes[$attribute][0]) !== '') {
                $name = trim($attributes[$attribute][0]);
                break;
            }
        }
        if ($name === null) {
            $first = $attributes['firstName'][0] ?? $attributes['givenName'][0] ?? $attributes['http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname'][0] ?? '';
            $last = $attributes['lastName'][0] ?? $attributes['sn'][0] ?? $attributes['http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname'][0] ?? '';
            $name = trim($first.' '.$last) ?: null;
        }

        return new SsoProfile($nameId, $email, $name, $groups);
    }

    /** @return array<string, list<string>> */
    private function attributes(Response $response): array
    {
        $out = [];
        foreach ([$response->getAttributes(), $response->getAttributesWithFriendlyName()] as $set) {
            foreach ($set as $name => $values) {
                if (! isset($out[$name])) {
                    $out[$name] = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : null, (array) $values), fn ($v) => $v !== null));
                }
            }
        }

        return $out;
    }

    private function inResponseTo(SamlResponse $response): ?string
    {
        $root = $response->document->documentElement;
        if ($root !== null && $root->hasAttribute('InResponseTo')) {
            return $root->getAttribute('InResponseTo') ?: null;
        }
        $document = $response->wasEncrypted() ? $response->decryptedDocument : $response->document;
        $nodes = Utils::query($document, '//saml:SubjectConfirmationData[@InResponseTo]');
        $node = $nodes->length > 0 ? $nodes->item(0) : null;

        return $node instanceof DOMElement ? ($node->getAttribute('InResponseTo') ?: null) : null;
    }

    // php-saml reads the URL from $_SERVER: pin it to our ACS URL, whatever proxy is in front.
    /**
     * @template T
     *
     * @param  callable(): T  $check
     * @return T
     */
    public function atUrl(string $url, callable $check): mixed
    {
        $parts = parse_url($url);
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $saved = [$_SERVER['REQUEST_URI'] ?? null, $_SERVER['QUERY_STRING'] ?? null];

        Utils::setSelfProtocol($scheme);
        Utils::setSelfHost((string) ($parts['host'] ?? ''));
        Utils::setSelfPort((int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)));
        Utils::setBaseURLPath('');
        $_SERVER['REQUEST_URI'] = (string) ($parts['path'] ?? '/');
        unset($_SERVER['QUERY_STRING']);

        try {
            return $check();
        } finally {
            Utils::setBaseURL('');
            foreach (['REQUEST_URI', 'QUERY_STRING'] as $i => $key) {
                if ($saved[$i] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $saved[$i];
                }
            }
        }
    }
}
