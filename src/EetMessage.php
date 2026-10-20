<?php

declare(strict_types=1);

/**
 * Sestavení datové zprávy EET 2.0 (rozhraní v4.1) a lokální kontroly před odesláním.
 * Zdroj: EET_popis_rozhrani_v1.2.pdf (25. 8. 2026), EETXMLSchema.xsd (verze 4.1).
 */
final class EetMessage
{
    public const NS_SOAP = 'http://schemas.xmlsoap.org/soap/envelope/';
    public const NS_EET  = 'http://fs.gov.cz/eet/schema/v4';
    public const NS_WSSE = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';
    public const NS_WSU  = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd';

    /** Kritická kontrola č. 5: zpráva včetně SOAP obálky nesmí přesáhnout 12 kB. */
    public const MAX_BYTES = 12 * 1024;

    /** Pořadí položek "jednoznačného kódu tržby" (kap. 4 specifikace). */
    public const KLIC_TRZBY = ['eic_popl', 'id_jednotky', 'id_pokl', 'porad_cis', 'dat_trzby', 'celk_trzba'];

    /**
     * @param array<string,string> $hlavicka uuid_zpravy, dat_odesl, prvni_zaslani[, overeni]
     * @param array<string,string> $data     atributy elementu <Data>
     */
    public static function obalka(array $hlavicka, array $data, string $bodyId): DOMDocument
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $env = $doc->createElementNS(self::NS_SOAP, 'soapenv:Envelope');
        $env->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:v4', self::NS_EET);
        $doc->appendChild($env);

        $header = $doc->createElementNS(self::NS_SOAP, 'soapenv:Header');
        $env->appendChild($header);

        $body = $doc->createElementNS(self::NS_SOAP, 'soapenv:Body');
        $body->setAttributeNS(self::NS_WSU, 'wsu:Id', $bodyId);
        $env->appendChild($body);

        $trzba = $doc->createElementNS(self::NS_EET, 'v4:Trzba');
        $body->appendChild($trzba);

        $h = $doc->createElementNS(self::NS_EET, 'v4:Hlavicka');
        foreach ($hlavicka as $k => $v) {
            $h->setAttribute($k, $v);
        }
        $trzba->appendChild($h);

        $d = $doc->createElementNS(self::NS_EET, 'v4:Data');
        foreach ($data as $k => $v) {
            if ($v === null || $v === '') {
                continue; // prázdné položky jsou ve zprávě nepřípustné (3.3.2)
            }
            $d->setAttribute($k, $v);
        }
        $trzba->appendChild($d);

        return $doc;
    }

    /** Validace elementu <Trzba> (nebo <Odpoved>) proti oficiálnímu XSD. Vrací seznam chyb. */
    public static function validuj(DOMDocument $doc, string $localName, string $xsdPath): array
    {
        $el = $doc->getElementsByTagNameNS(self::NS_EET, $localName)->item(0);
        if ($el === null) {
            return ["element $localName nenalezen"];
        }
        $samostatny = new DOMDocument('1.0', 'UTF-8');
        $samostatny->appendChild($samostatny->importNode($el, true));

        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $ok = $samostatny->schemaValidate($xsdPath);
        $chyby = array_map(static fn(LibXMLError $e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $ok ? [] : $chyby;
    }

    /** Jednoznačný kód tržby: 6 položek oddělených "|" (kap. 4). */
    public static function jednoznacnyKod(array $data): string
    {
        return implode('|', array_map(static fn(string $k) => (string) ($data[$k] ?? ''), self::KLIC_TRZBY));
    }

    /** RFC 9562 UUID v4 (doporučená verze dle 3.3.3.1). */
    public static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);

        return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20));
    }

    /** Částka ve formátu ^((0|-?[1-9]\d{0,7})\.\d\d|-0\.(0[1-9]|[1-9]\d))$ z celých haléřů. */
    public static function castka(int $halere): string
    {
        $abs = intdiv(abs($halere), 100) . '.' . str_pad((string) (abs($halere) % 100), 2, '0', STR_PAD_LEFT);

        return ($halere < 0 ? '-' : '') . $abs;
    }
}
