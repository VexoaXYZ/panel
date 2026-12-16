<?php

namespace App\Sso;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\Response;
use OneLogin\Saml2\Settings;
use OneLogin\Saml2\Utils;
use RobRichards\XMLSecLibs\XMLSecEnc;
use Throwable;

final class SamlResponse extends Response
{
    /** @var list<string> */
    private array $decryptionKeys = [];

    /** @param  list<string>  $decryptionKeys */
    public function __construct(Settings $settings, string $response, array $decryptionKeys)
    {
        $this->decryptionKeys = $decryptionKeys;
        parent::__construct($settings, $response);
    }

    public function wasEncrypted(): bool
    {
        return $this->encrypted;
    }

    /** @throws SsoException */
    protected function decryptAssertion(DOMNode $dom)
    {
        if ($this->decryptionKeys === []) {
            throw new SsoException('Your identity provider encrypted the sign-in, but this connection has no encryption key yet. Open it in Settings and save it once.');
        }
        try {
            return $this->open($dom);
        } catch (SsoException $e) {
            throw $e;
        } catch (Throwable) {
            throw SamlDecrypter::failed();
        }
    }

    private function open(DOMNode $dom): DOMDocument
    {
        $document = $dom instanceof DOMDocument ? $dom : $dom->ownerDocument;
        $xpath = new DOMXPath($document ?? new DOMDocument);
        $xpath->registerNamespace('saml', Constants::NS_SAML);
        $xpath->registerNamespace('xenc', XMLSecEnc::XMLENCNS);
        $found = $xpath->query('//saml:EncryptedAssertion/xenc:EncryptedData');
        $encryptedData = $found !== false ? $found->item(0) : null;
        if (! $encryptedData instanceof DOMElement || ! $encryptedData->parentNode instanceof DOMElement) {
            throw SamlDecrypter::failed();
        }

        $decrypted = SamlDecrypter::decrypt($encryptedData, $this->decryptionKeys);
        if ($decrypted->namespaceURI !== Constants::NS_SAML || $decrypted->localName !== 'Assertion') {
            throw SamlDecrypter::failed();
        }

        $inner = new DOMXPath($decrypted->ownerDocument ?? new DOMDocument);
        $inner->registerNamespace('saml', Constants::NS_SAML);
        $inner->registerNamespace('xenc', XMLSecEnc::XMLENCNS);
        $ids = $inner->query('./saml:Subject/saml:EncryptedID/xenc:EncryptedData', $decrypted);
        $encryptedId = $ids !== false ? $ids->item(0) : null;
        if ($encryptedId instanceof DOMElement && $encryptedId->parentNode instanceof DOMElement) {
            $this->encryptedNameId = true;
            $nameId = SamlDecrypter::decrypt($encryptedId, $this->decryptionKeys);
            Utils::treeCopyReplace($encryptedId->parentNode, $nameId);
        }

        $encryptedAssertion = $encryptedData->parentNode;
        if (! $decrypted->hasAttributeNS('http://www.w3.org/2000/xmlns/', 'saml')) {
            $decrypted->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:saml', Constants::NS_SAML);
        }
        Utils::treeCopyReplace($encryptedAssertion, $decrypted);

        $rebuilt = Utils::loadXML(new DOMDocument, (string) $encryptedAssertion->ownerDocument?->saveXML());
        if (! $rebuilt instanceof DOMDocument) {
            throw SamlDecrypter::failed();
        }

        return $rebuilt;
    }
}
