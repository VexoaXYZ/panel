<?php

namespace App\Sso;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OneLogin\Saml2\Utils;
use phpseclib4\Crypt\RSA;
use phpseclib4\Crypt\RSA\PrivateKey;
use RobRichards\XMLSecLibs\XMLSecEnc;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use Throwable;

final class SamlDecrypter
{
    public const array DATA_ALGORITHMS = [
        XMLSecurityKey::AES128_GCM => 16, XMLSecurityKey::AES256_GCM => 32,
    ];

    public const string FAILED = 'The encrypted sign-in from your identity provider couldn’t be opened. Check that it encrypts with AES-GCM to ServerOS’s current encryption certificate.';

    public const string FAILED_DETAIL = 'The encrypted assertion couldn’t be decrypted or read.';

    private const string DSIG = 'http://www.w3.org/2000/09/xmldsig#';

    private const string XENC11 = 'http://www.w3.org/2009/xmlenc11#';

    private const array DIGESTS = [
        'http://www.w3.org/2000/09/xmldsig#sha1' => 'sha1',
        'http://www.w3.org/2001/04/xmlenc#sha256' => 'sha256',
        'http://www.w3.org/2001/04/xmldsig-more#sha384' => 'sha384',
        'http://www.w3.org/2001/04/xmlenc#sha512' => 'sha512',
    ];

    private const array MGFS = [
        'http://www.w3.org/2009/xmlenc11#mgf1sha1' => 'sha1',
        'http://www.w3.org/2009/xmlenc11#mgf1sha224' => 'sha224',
        'http://www.w3.org/2009/xmlenc11#mgf1sha256' => 'sha256',
        'http://www.w3.org/2009/xmlenc11#mgf1sha384' => 'sha384',
        'http://www.w3.org/2009/xmlenc11#mgf1sha512' => 'sha512',
    ];

    /** @param  list<string>  $privateKeys */
    public static function decrypt(DOMElement $encryptedData, array $privateKeys): DOMElement
    {
        $dataAlgorithm = self::childAlgorithm($encryptedData, 'EncryptionMethod');
        if ($dataAlgorithm === null || ! isset(self::DATA_ALGORITHMS[$dataAlgorithm])) {
            throw new SsoException(
                'Your identity provider encrypted the sign-in in a way ServerOS doesn’t accept. Use AES-256-GCM (or AES-128-GCM).',
                'Content encryption '.($dataAlgorithm ?? 'missing').' isn’t supported.',
            );
        }
        $encryptedKey = self::encryptedKey($encryptedData);
        if ($encryptedKey === null) {
            throw self::failed();
        }
        [$hash, $mgfHash] = self::keyTransport($encryptedKey);
        $wrapped = self::cipherValue($encryptedKey);
        $length = self::DATA_ALGORITHMS[$dataAlgorithm];

        $contentKey = null;
        foreach ($privateKeys as $pem) {
            try {
                $private = RSA::loadPrivateKey($pem);
                if (! $private instanceof PrivateKey) {
                    continue;
                }
                $candidate = $private
                    ->withPadding(RSA::ENCRYPTION_OAEP)
                    ->withHash($hash)
                    ->withMGFHash($mgfHash)
                    ->decrypt($wrapped);
            } catch (Throwable) {
                continue;
            }
            if (strlen($candidate) === $length) {
                $contentKey = $candidate;
                break;
            }
        }
        $contentKey ??= random_bytes($length);

        try {
            $enc = new XMLSecEnc;
            $enc->setNode($encryptedData);
            $enc->type = $encryptedData->getAttribute('Type');
            $key = new XMLSecurityKey($dataAlgorithm);
            $key->loadKey($contentKey);
            $plain = $enc->decryptNode($key, false);
        } catch (Throwable) {
            throw self::failed();
        }
        if (! is_string($plain) || $plain === '') {
            throw self::failed();
        }

        $wrapper = '<root xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" xmlns:saml2="urn:oasis:names:tc:SAML:2.0:assertion" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xs="http://www.w3.org/2001/XMLSchema">'.$plain.'</root>';
        try {
            $doc = Utils::loadXML(new DOMDocument, $wrapper);
        } catch (Throwable) {
            throw self::failed();
        }
        $element = $doc instanceof DOMDocument ? $doc->documentElement?->firstChild : null;
        while ($element !== null && ! $element instanceof DOMElement) {
            $element = $element->nextSibling;
        }
        if (! $element instanceof DOMElement) {
            throw self::failed();
        }
        $out = new DOMDocument;
        $imported = $out->importNode($element, true);
        $out->appendChild($imported);

        return $out->documentElement ?? throw self::failed();
    }

    public static function failed(): SsoException
    {
        return new SsoException(self::FAILED, self::FAILED_DETAIL);
    }

    private static function encryptedKey(DOMElement $encryptedData): ?DOMElement
    {
        $xpath = new DOMXPath($encryptedData->ownerDocument ?? new DOMDocument);
        $xpath->registerNamespace('xenc', XMLSecEnc::XMLENCNS);
        $xpath->registerNamespace('ds', self::DSIG);

        $inside = $xpath->query('./ds:KeyInfo/xenc:EncryptedKey', $encryptedData);
        if ($inside !== false && $inside->item(0) instanceof DOMElement) {
            return $inside->item(0);
        }
        $parent = $encryptedData->parentNode;
        if ($parent instanceof DOMElement) {
            $sibling = $xpath->query('./xenc:EncryptedKey', $parent);
            if ($sibling !== false && $sibling->item(0) instanceof DOMElement) {
                return $sibling->item(0);
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string} */
    private static function keyTransport(DOMElement $encryptedKey): array
    {
        $method = self::child($encryptedKey, XMLSecEnc::XMLENCNS, 'EncryptionMethod');
        $algorithm = $method?->getAttribute('Algorithm');
        if ($algorithm !== XMLSecurityKey::RSA_OAEP_MGF1P && $algorithm !== XMLSecurityKey::RSA_OAEP) {
            throw new SsoException(
                'Your identity provider wraps the encryption key in a way ServerOS doesn’t accept. Use RSA-OAEP.',
                'Key transport '.($algorithm ?: 'missing').' isn’t supported'.($algorithm === XMLSecurityKey::RSA_1_5 ? ' (RSA 1.5 is open to padding-oracle attacks)' : '').'.',
            );
        }

        $digest = $method->getElementsByTagNameNS(self::DSIG, 'DigestMethod')->item(0);
        $digestUri = $digest instanceof DOMElement ? $digest->getAttribute('Algorithm') : 'http://www.w3.org/2000/09/xmldsig#sha1';
        $hash = self::DIGESTS[$digestUri] ?? throw new SsoException('Your identity provider wraps the encryption key with a digest ServerOS doesn’t know.', 'OAEP digest '.$digestUri.'.');

        $mgfHash = 'sha1';
        if ($algorithm === XMLSecurityKey::RSA_OAEP) {
            $mgf = $method->getElementsByTagNameNS(self::XENC11, 'MGF')->item(0);
            if ($mgf instanceof DOMElement) {
                $mgfHash = self::MGFS[$mgf->getAttribute('Algorithm')] ?? throw new SsoException('Your identity provider wraps the encryption key with a mask ServerOS doesn’t know.', 'MGF '.$mgf->getAttribute('Algorithm').'.');
            }
        }

        return [$hash, $mgfHash];
    }

    private static function cipherValue(DOMElement $encryptedKey): string
    {
        $data = self::child($encryptedKey, XMLSecEnc::XMLENCNS, 'CipherData');
        $value = $data !== null ? self::child($data, XMLSecEnc::XMLENCNS, 'CipherValue') : null;
        $raw = $value !== null ? base64_decode((string) preg_replace('/\s+/', '', $value->textContent), true) : false;
        if ($raw === false || $raw === '') {
            throw self::failed();
        }

        return $raw;
    }

    private static function childAlgorithm(DOMElement $element, string $name): ?string
    {
        $child = self::child($element, XMLSecEnc::XMLENCNS, $name);

        return $child?->getAttribute('Algorithm') ?: null;
    }

    private static function child(DOMElement $element, string $namespace, string $name): ?DOMElement
    {
        foreach ($element->childNodes as $node) {
            if ($node instanceof DOMElement && $node->namespaceURI === $namespace && $node->localName === $name) {
                return $node;
            }
        }

        return null;
    }
}
