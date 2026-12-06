<?php

namespace App\Sso;

use App\Sso\Models\TrackedSsoSession;
use App\Sso\Models\WorkspaceSsoConnection;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\LogoutResponse;
use OneLogin\Saml2\Settings;
use OneLogin\Saml2\Utils;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use Throwable;

final class SamlLogout
{
    private const array SIGNATURE_ALGORITHMS = [
        XMLSecurityKey::RSA_SHA256 => OPENSSL_ALGO_SHA256,
        XMLSecurityKey::RSA_SHA384 => OPENSSL_ALGO_SHA384,
        XMLSecurityKey::RSA_SHA512 => OPENSSL_ALGO_SHA512,
    ];

    private const array FIELDS = ['SAMLRequest', 'SAMLResponse', 'RelayState', 'SigAlg', 'Signature'];

    private const int MAX_AGE_SECONDS = 300;

    public function __construct(private readonly SamlClient $saml) {}

    /** @return array{url: string, id: string}|null */
    public function requestUrl(WorkspaceSsoConnection $connection, TrackedSsoSession $session, string $relayState): ?array
    {
        if (! SsoHttp::isBrowserSafe($connection->idp_slo_url) || blank($session->saml_name_id) || ! $connection->isConfigured()) {
            return null;
        }
        $this->saml->ensureKeys($connection);
        $auth = new Auth($this->saml->settings($connection));
        $url = $auth->logout(
            $relayState,
            [],
            (string) $session->saml_name_id,
            $session->saml_session_index,
            true,
            $session->saml_name_id_format,
        );

        return ['url' => $url, 'id' => (string) $auth->getLastRequestID()];
    }

    /** @return array{kind: 'request', id: string, nameId: string, sessionIndexes: list<string>, relayState: string|null, binding: 'redirect'|'post'}|array{kind: 'response', inResponseTo: string|null, success: bool, relayState: string|null} */
    public function receive(WorkspaceSsoConnection $connection, Request $request): array
    {
        $post = $request->isMethod('POST');
        // Redirect: only values from the one signed query parse. POST: the body only, never the query.
        $fields = $post ? $this->postFields($request) : $this->queryFields($request);
        $field = isset($fields['SAMLRequest']) ? 'SAMLRequest' : (isset($fields['SAMLResponse']) ? 'SAMLResponse' : null);
        if (isset($fields['SAMLRequest'], $fields['SAMLResponse'])) {
            throw new SsoException('This address takes SAML logout messages from an identity provider.', 'Both SAMLRequest and SAMLResponse were sent.');
        }
        $raw = $field !== null ? $fields[$field]['value'] : null;
        if ($field === null || ! is_string($raw) || $raw === '' || ! $connection->isConfigured()) {
            throw new SsoException('This address takes SAML logout messages from an identity provider.');
        }
        $relay = $fields['RelayState']['value'] ?? null;

        $decoded = base64_decode($raw, true);
        $xml = $decoded === false ? false : ($post ? $decoded : @gzinflate($decoded));
        if (! is_string($xml) || $xml === '') {
            throw new SsoException('The logout message couldn’t be read.');
        }
        $dom = Utils::loadXML(new DOMDocument, $xml);
        if (! $dom instanceof DOMDocument || ! $dom->documentElement instanceof DOMElement) {
            throw new SsoException('The logout message couldn’t be read.');
        }
        if (! SamlClient::validSchema($dom)) {
            throw new SsoException('The logout message isn’t valid SAML.');
        }
        $root = $dom->documentElement;
        $expected = $field === 'SAMLRequest' ? 'LogoutRequest' : 'LogoutResponse';
        if ($root->namespaceURI !== Constants::NS_SAMLP || $root->localName !== $expected) {
            throw new SsoException('That isn’t a logout message.');
        }

        $this->checkCommon($connection, $root);
        $signed = $post
            ? $this->checkXmlSignature($connection, $dom, $root)
            : $this->checkQuerySignature($connection, $fields, $field);

        if ($expected === 'LogoutResponse') {
            if ($signed === false) {
                throw new SsoException('The logout response from your identity provider didn’t check out.');
            }
            $status = Utils::query($dom, '/samlp:LogoutResponse/samlp:Status/samlp:StatusCode')->item(0);

            return [
                'kind' => 'response',
                'inResponseTo' => $root->getAttribute('InResponseTo') ?: null,
                'success' => $status instanceof DOMElement && $status->getAttribute('Value') === Constants::STATUS_SUCCESS,
                'relayState' => $relay,
            ];
        }

        if ($signed !== true) {
            throw new SsoException('The logout request from your identity provider isn’t signed.', 'Unsigned LogoutRequest.');
        }
        $id = $root->getAttribute('ID');
        if ($id === '' || ! Cache::add('sso:saml:logout:'.$connection->id.':'.hash('sha256', $id), true, self::MAX_AGE_SECONDS * 2 + Constants::ALLOWED_CLOCK_DRIFT)) {
            throw new SsoException('That logout request was used already.');
        }
        if ($root->hasAttribute('NotOnOrAfter') && Utils::parseSAML2Time($root->getAttribute('NotOnOrAfter')) <= time() - Constants::ALLOWED_CLOCK_DRIFT) {
            throw new SsoException('That logout request has expired.');
        }

        return [
            'kind' => 'request',
            'id' => $id,
            'nameId' => $this->nameId($connection, $dom),
            'sessionIndexes' => $this->sessionIndexes($dom),
            'relayState' => $relay,
            'binding' => $post ? 'post' : 'redirect',
        ];
    }

    /** @return array{redirect: string}|array{html: string, nonce: string, origin: string}|null */
    public function answer(WorkspaceSsoConnection $connection, string $inResponseTo, ?string $relayState, string $binding): ?array
    {
        $destination = (string) ($connection->idp_slo_response_url ?: $connection->idp_slo_url);
        // The browser is sent there, by redirect or by a form: a web address or nothing.
        if (blank($connection->idp_slo_url) || ! SsoHttp::isBrowserSafe($connection->idp_slo_url) || ! SsoHttp::isBrowserSafe($destination)) {
            return null;
        }
        $this->saml->ensureKeys($connection);
        $settingsArray = $this->saml->settings($connection);
        $settings = new Settings($settingsArray);
        $hasKey = filled($connection->sp_private_key) && filled($connection->sp_certificate);

        $response = new LogoutResponse($settings);
        $response->build($inResponseTo);

        if ($binding === 'post') {
            $xml = $response->getXML();
            if ($hasKey) {
                $xml = Utils::addSign($xml, (string) $connection->sp_private_key, (string) $connection->sp_certificate, XMLSecurityKey::RSA_SHA256);
            }
            $fields = '<input type="hidden" name="SAMLResponse" value="'.e(base64_encode($xml)).'">'
                .($relayState !== null ? '<input type="hidden" name="RelayState" value="'.e($relayState).'">' : '');

            $nonce = Str::random(32);
            $parts = parse_url($destination) ?: [];

            return [
                'html' => '<!doctype html><html><head><meta charset="utf-8"><title>Signing out</title></head>'
                    .'<body><form method="post" action="'.e($destination).'">'.$fields
                    .'<noscript><p>Signed out of ServerOS.</p><button type="submit">Continue</button></noscript></form>'
                    .'<script nonce="'.$nonce.'">document.forms[0].submit()</script></body></html>',
                'nonce' => $nonce,
                'origin' => strtolower(($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')).(isset($parts['port']) ? ':'.$parts['port'] : ''),
            ];
        }

        $auth = new Auth($settingsArray);
        $deflated = $response->getResponse(true);
        $parameters = ['SAMLResponse' => $deflated];
        if ($relayState !== null) {
            $parameters['RelayState'] = $relayState;
        }
        if ($hasKey) {
            $parameters['SigAlg'] = XMLSecurityKey::RSA_SHA256;
            $parameters['Signature'] = $auth->buildResponseSignature($deflated, $relayState, XMLSecurityKey::RSA_SHA256);
        }

        return ['redirect' => (string) Utils::redirect($destination, $parameters, true)];
    }

    private function checkCommon(WorkspaceSsoConnection $connection, DOMElement $root): void
    {
        $issuer = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'Issuer' && $child->namespaceURI === Constants::NS_SAML) {
                $issuer = trim($child->textContent);
                break;
            }
        }
        if ($issuer !== $connection->idp_entity_id) {
            throw new SsoException('The logout message came from a different identity provider.', 'Issuer '.json_encode($issuer).'.');
        }
        $destination = $root->getAttribute('Destination');
        if ($destination !== '' && $destination !== $connection->slsUrl()) {
            throw new SsoException('The logout message was meant for somewhere else.', 'Destination '.$destination.'.');
        }
        $instant = $root->getAttribute('IssueInstant');
        try {
            $at = $instant !== '' ? Utils::parseSAML2Time($instant) : null;
        } catch (Throwable) {
            $at = null;
        }
        if ($at === null || abs(time() - $at) > self::MAX_AGE_SECONDS + Constants::ALLOWED_CLOCK_DRIFT) {
            throw new SsoException('The logout message is too old, or from the future.');
        }
    }

    // Duplicate names (even once decoded) are refused, so the value checked is the value used.
    /** @return array<string, array{raw: string, value: string}> */
    private function queryFields(Request $request): array
    {
        $query = $request->server->get('QUERY_STRING');
        $out = [];
        foreach (explode('&', is_string($query) ? $query : '') as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $base = urldecode($name);
            if (($bracket = strpos($base, '[')) !== false) {
                $base = substr($base, 0, $bracket);
            }
            if (! in_array($base, self::FIELDS, true)) {
                continue;
            }
            if ($name !== $base || isset($out[$base])) {
                throw new SsoException('The logout message couldn’t be read.', "{$base} appears more than once, or under another spelling.");
            }
            $out[$base] = ['raw' => $value, 'value' => urldecode($value)];
        }

        return $out;
    }

    /** @return array<string, array{raw: string, value: string}> */
    private function postFields(Request $request): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = $request->request->all()[$field] ?? null;
            if ($value === null) {
                continue;
            }
            if (! is_string($value)) {
                throw new SsoException('The logout message couldn’t be read.', "{$field} appears more than once.");
            }
            $out[$field] = ['raw' => $value, 'value' => $value];
        }

        return $out;
    }

    /** @param  array<string, array{raw: string, value: string}>  $fields */
    private function checkQuerySignature(WorkspaceSsoConnection $connection, array $fields, string $field): ?bool
    {
        if (! isset($fields['Signature'])) {
            return null;
        }
        $algorithm = $fields['SigAlg']['value'] ?? '';
        if (! isset(self::SIGNATURE_ALGORITHMS[$algorithm])) {
            throw new SsoException('The logout message is signed in a way ServerOS doesn’t accept. Use RSA-SHA256.', 'SigAlg '.$algorithm.'.');
        }
        $signed = $field.'='.$fields[$field]['raw'];
        if (isset($fields['RelayState'])) {
            $signed .= '&RelayState='.$fields['RelayState']['raw'];
        }
        $signed .= '&SigAlg='.$fields['SigAlg']['raw'];
        $signature = base64_decode($fields['Signature']['value'], true);
        if ($signature === false) {
            return false;
        }
        foreach ($connection->idp_certificates ?? [] as $cert) {
            $key = openssl_pkey_get_public(Utils::formatCert($cert));
            if ($key !== false && openssl_verify($signed, $signature, $key, self::SIGNATURE_ALGORITHMS[$algorithm]) === 1) {
                return true;
            }
        }

        return false;
    }

    private function checkXmlSignature(WorkspaceSsoConnection $connection, DOMDocument $dom, DOMElement $root): ?bool
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ds', Constants::NS_DS);
        $signatures = $xpath->query('./ds:Signature', $root);
        if ($signatures === false || $signatures->length === 0) {
            return null;
        }
        $references = $xpath->query('./ds:Signature/ds:SignedInfo/ds:Reference', $root);
        if ($signatures->length !== 1 || $references === false || $references->length !== 1
            || ! $references->item(0) instanceof DOMElement
            || $references->item(0)->getAttribute('URI') !== '#'.$root->getAttribute('ID')) {
            return false;
        }
        if (($weak = SamlClient::weakSignatureAlgorithm($dom)) !== null) {
            throw new SsoException('The logout message is signed in a way ServerOS doesn’t accept. Use RSA-SHA256.', 'Signature or digest algorithm '.$weak.'.');
        }
        try {
            return Utils::validateSign($dom, null, null, null, '/samlp:'.$root->localName.'/ds:Signature', array_map(fn (string $c) => Utils::formatCert($c), $connection->idp_certificates ?? []));
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private function sessionIndexes(DOMDocument $dom): array
    {
        $out = [];
        foreach (Utils::query($dom, '/samlp:LogoutRequest/samlp:SessionIndex') as $node) {
            if ($node instanceof DOMElement && trim($node->textContent) !== '') {
                $out[] = trim($node->textContent);
            }
        }

        return $out;
    }

    private function nameId(WorkspaceSsoConnection $connection, DOMDocument $dom): string
    {
        $plain = Utils::query($dom, '/samlp:LogoutRequest/saml:NameID')->item(0);
        if ($plain instanceof DOMElement) {
            return trim($plain->textContent);
        }
        $encrypted = Utils::query($dom, '/samlp:LogoutRequest/saml:EncryptedID/xenc:EncryptedData')->item(0);
        if ($encrypted instanceof DOMElement) {
            return trim(SamlDecrypter::decrypt($encrypted, SamlClient::decryptionKeys($connection))->textContent);
        }

        throw new SsoException('The logout request doesn’t say who to sign out.');
    }
}
