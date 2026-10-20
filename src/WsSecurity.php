<?php

declare(strict_types=1);

/**
 * Podpis WS-Security dle kap. 5.2 specifikace EET 2.0:
 * podepisuje se jen <soap:Body>, Exclusive C14N, digest SHA-256, podpis RSA-SHA256,
 * certifikát v BinarySecurityToken (X509v3, Base64Binary). Bez Timestamp a WS-Addressing.
 * InclusiveNamespaces PrefixList přebírá tvar oficiální vzorové zprávy CZ00000019.eet.v4.req.xml.
 */
final class WsSecurity
{
    private const NS_DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const NS_EC = 'http://www.w3.org/2001/10/xml-exc-c14n#';
    private const C14N_EXC = 'http://www.w3.org/2001/10/xml-exc-c14n#';
    private const SHA256 = 'http://www.w3.org/2001/04/xmlenc#sha256';
    private const RSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';
    private const X509V3 = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-x509-token-profile-1.0#X509v3';
    private const B64 = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary';

    public static function podepis(DOMDocument $doc, string $certPem, OpenSSLAsymmetricKey $key): void
    {
        $xp = self::xpath($doc);
        $header = $xp->query('/soapenv:Envelope/soapenv:Header')->item(0);
        $body = $xp->query('/soapenv:Envelope/soapenv:Body')->item(0);
        $bodyId = $body->getAttributeNS(EetMessage::NS_WSU, 'Id');
        $tokenId = 'X509-' . bin2hex(random_bytes(8));

        $sec = $doc->createElementNS(EetMessage::NS_WSSE, 'wsse:Security');
        $sec->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:wsu', EetMessage::NS_WSU);
        $header->appendChild($sec);

        $der = self::pemNaDer($certPem);
        $bst = $doc->createElementNS(EetMessage::NS_WSSE, 'wsse:BinarySecurityToken', base64_encode($der));
        $bst->setAttribute('EncodingType', self::B64);
        $bst->setAttribute('ValueType', self::X509V3);
        $bst->setAttributeNS(EetMessage::NS_WSU, 'wsu:Id', $tokenId);
        $sec->appendChild($bst);

        $sig = $doc->createElementNS(self::NS_DS, 'ds:Signature');
        $sec->appendChild($sig);
        $si = $doc->createElementNS(self::NS_DS, 'ds:SignedInfo');
        $sig->appendChild($si);

        $cm = $doc->createElementNS(self::NS_DS, 'ds:CanonicalizationMethod');
        $cm->setAttribute('Algorithm', self::C14N_EXC);
        $cm->appendChild(self::inclusive($doc, 'soapenv v4'));
        $si->appendChild($cm);

        $sm = $doc->createElementNS(self::NS_DS, 'ds:SignatureMethod');
        $sm->setAttribute('Algorithm', self::RSA_SHA256);
        $si->appendChild($sm);

        $ref = $doc->createElementNS(self::NS_DS, 'ds:Reference');
        $ref->setAttribute('URI', '#' . $bodyId);
        $si->appendChild($ref);
        $trs = $doc->createElementNS(self::NS_DS, 'ds:Transforms');
        $tr = $doc->createElementNS(self::NS_DS, 'ds:Transform');
        $tr->setAttribute('Algorithm', self::C14N_EXC);
        $tr->appendChild(self::inclusive($doc, 'v4'));
        $trs->appendChild($tr);
        $ref->appendChild($trs);
        $dm = $doc->createElementNS(self::NS_DS, 'ds:DigestMethod');
        $dm->setAttribute('Algorithm', self::SHA256);
        $ref->appendChild($dm);

        $digest = base64_encode(hash('sha256', $body->C14N(true, false, null, ['v4']), true));
        $ref->appendChild($doc->createElementNS(self::NS_DS, 'ds:DigestValue', $digest));

        $canon = $si->C14N(true, false, null, ['soapenv', 'v4']);
        if (!openssl_sign($canon, $raw, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('openssl_sign selhal: ' . openssl_error_string());
        }
        $sig->appendChild($doc->createElementNS(self::NS_DS, 'ds:SignatureValue', base64_encode($raw)));

        $ki = $doc->createElementNS(self::NS_DS, 'ds:KeyInfo');
        $str = $doc->createElementNS(EetMessage::NS_WSSE, 'wsse:SecurityTokenReference');
        $r = $doc->createElementNS(EetMessage::NS_WSSE, 'wsse:Reference');
        $r->setAttribute('URI', '#' . $tokenId);
        $r->setAttribute('ValueType', self::X509V3);
        $str->appendChild($r);
        $ki->appendChild($str);
        $sig->appendChild($ki);
    }

    /**
     * Lokální ověření podpisu (stejným postupem jako příjemce).
     * @return array{digest_ok:bool, podpis_ok:bool, subjekt:string, cert_pem:string}
     */
    public static function over(DOMDocument $doc): array
    {
        $xp = self::xpath($doc);
        $ref = $xp->query('//ds:SignedInfo/ds:Reference')->item(0);
        $id = ltrim($ref->getAttribute('URI'), '#');
        $target = $xp->query("//*[@wsu:Id='$id']")->item(0);
        $prefixy = self::prefixy($xp, $ref->getElementsByTagNameNS(self::NS_EC, 'InclusiveNamespaces')->item(0));
        $digest = base64_encode(hash('sha256', $target->C14N(true, false, null, $prefixy), true));
        $digestOk = hash_equals(trim($xp->query('ds:DigestValue', $ref)->item(0)->textContent), $digest);

        $si = $xp->query('//ds:SignedInfo')->item(0);
        $siPrefixy = self::prefixy($xp, $xp->query('ds:CanonicalizationMethod/ec:InclusiveNamespaces', $si)->item(0));
        $tokenId = ltrim($xp->query('//ds:KeyInfo//wsse:Reference')->item(0)->getAttribute('URI'), '#');
        $b64 = preg_replace('/\s+/', '', $xp->query("//wsse:BinarySecurityToken[@wsu:Id='$tokenId']")->item(0)->textContent);
        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split($b64, 64, "\n") . "-----END CERTIFICATE-----\n";
        $sigVal = base64_decode(preg_replace('/\s+/', '', $xp->query('//ds:SignatureValue')->item(0)->textContent));
        $podpisOk = openssl_verify($si->C14N(true, false, null, $siPrefixy), $sigVal, $pem, OPENSSL_ALGO_SHA256) === 1;
        $subj = openssl_x509_parse($pem)['subject']['CN'] ?? '?';

        return ['digest_ok' => $digestOk, 'podpis_ok' => $podpisOk, 'subjekt' => $subj, 'cert_pem' => $pem];
    }

    private static function inclusive(DOMDocument $doc, string $prefixList): DOMElement
    {
        $in = $doc->createElementNS(self::NS_EC, 'ec:InclusiveNamespaces');
        $in->setAttribute('PrefixList', $prefixList);

        return $in;
    }

    private static function prefixy(DOMXPath $xp, ?DOMNode $in): ?array
    {
        if (!$in instanceof DOMElement) {
            return null;
        }

        return preg_split('/\s+/', trim($in->getAttribute('PrefixList')));
    }

    private static function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('soapenv', EetMessage::NS_SOAP);
        $xp->registerNamespace('ds', self::NS_DS);
        $xp->registerNamespace('ec', self::NS_EC);
        $xp->registerNamespace('wsse', EetMessage::NS_WSSE);
        $xp->registerNamespace('wsu', EetMessage::NS_WSU);

        return $xp;
    }

    private static function pemNaDer(string $pem): string
    {
        return base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem));
    }
}
