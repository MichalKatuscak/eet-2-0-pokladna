<?php

declare(strict_types=1);

/**
 * Jeden pokus o zaslání tržby: write-ahead záznam pokusu -> sestavení -> lokální kontroly
 * -> podpis -> (simulované) odeslání -> zpracování odpovědi.
 */
final class Odeslani
{
    public function __construct(
        private readonly TrzbaStore $store,
        private readonly SimulovanyEet $eet,
        private readonly string $xsd,
        private readonly string $certPem,
        private readonly OpenSSLAsymmetricKey $key,
    ) {
    }

    /** Klasifikace výsledku: co dělat dál. */
    public static function klasifikuj(?int $kod): string
    {
        return match (true) {
            $kod === null => 'opakovat',            // timeout / bez odpovědi (pozor: může jít i o tiše zahozenou zprávu, kap. 2.2.3)
            $kod === -1, $kod === 8 => 'opakovat',  // -1 dle specifikace; 8 dle semináře 23. 6. 2026 (specifikace: "technicka chyba nebo chyba dat")
            $kod === 0 => 'overovaci_mod',          // overeni=true: neeviduje se
            default => 'opravit_a_alert',           // 2, 3, 4, 6, 7 a neznámé: opakování stejné zprávy nepomůže
        };
    }

    /** @return array{vysledek:string, prvni_zaslani:bool, uuid:string, kod:?int, pok:?string, bajty:int, data_c14n:string} */
    public function pokus(int $trzbaId, string $datOdesl): array
    {
        $t = $this->store->trzba($trzbaId);
        if ($t['stav'] === 'potvrzeno') {
            return ['vysledek' => 'uz_potvrzeno', 'prvni_zaslani' => false, 'uuid' => '-', 'kod' => null, 'pok' => $t['pok'], 'bajty' => 0, 'data_c14n' => ''];
        }

        $uuid = EetMessage::uuid4();                                    // nové UUID pro KAŽDÝ pokus
        $prvni = $this->store->zalozPokus($trzbaId, $uuid, $datOdesl);  // zapsáno dřív, než cokoli odejde

        $data = array_intersect_key($t, array_flip(['eic_popl', 'id_jednotky', 'id_pokl', 'porad_cis', 'dat_trzby', 'celk_trzba']));
        $doc = EetMessage::obalka(
            ['uuid_zpravy' => $uuid, 'dat_odesl' => $datOdesl, 'prvni_zaslani' => $prvni ? 'true' : 'false'],
            $data,
            'id-' . bin2hex(random_bytes(8)),
        );

        if ($chyby = EetMessage::validuj($doc, 'Trzba', $this->xsd)) {
            $this->store->vysledekPokusu($uuid, 'chyba');
            throw new DomainException('XSD: ' . implode('; ', $chyby));
        }
        WsSecurity::podepis($doc, $this->certPem, $this->key);
        $xml = $doc->saveXML();
        if (strlen($xml) > EetMessage::MAX_BYTES) {
            throw new DomainException('zpráva přesahuje 12 kB');
        }
        $overeni = WsSecurity::over($doc);
        if (!$overeni['digest_ok'] || !$overeni['podpis_ok']) {
            throw new DomainException('vlastní podpis neprošel lokálním ověřením');
        }
        $dataC14n = $doc->getElementsByTagNameNS(EetMessage::NS_EET, 'Data')->item(0)->C14N(true);

        try {
            $odp = $this->eet->odesli($doc, $datOdesl);
        } catch (SimulovanyTimeout) {
            $this->store->vysledekPokusu($uuid, 'timeout');

            return ['vysledek' => 'timeout', 'prvni_zaslani' => $prvni, 'uuid' => $uuid, 'kod' => null, 'pok' => null, 'bajty' => strlen($xml), 'data_c14n' => $dataC14n];
        }

        $r = new DOMDocument();
        $r->loadXML($odp['xml']);
        if ($chyby = EetMessage::validuj($r, 'Odpoved', $this->xsd)) {
            throw new DomainException('odpověď neodpovídá XSD: ' . implode('; ', $chyby));
        }
        $pokEl = $r->getElementsByTagNameNS(EetMessage::NS_EET, 'Potvrzeni')->item(0);
        // U chybové odpovědi je uuid_zpravy nepovinné (XSD use="optional", příklady chyb -1 a 3
        // ve specifikaci ho nemají). Porovnává se proto jen tehdy, když v odpovědi je.
        $hlavicka = $r->getElementsByTagNameNS(EetMessage::NS_EET, 'Hlavicka')->item(0);
        $uuidOdp = $hlavicka->hasAttribute('uuid_zpravy') ? $hlavicka->getAttribute('uuid_zpravy') : null;
        if ($uuidOdp !== null ? $uuidOdp !== $uuid : $pokEl instanceof DOMElement) {
            throw new DomainException('odpověď patří k jinému pokusu');
        }

        if ($pokEl instanceof DOMElement) {
            $pok = $pokEl->getAttribute('pok');
            $this->store->vysledekPokusu($uuid, 'pok', null, $pok, $odp['x_global_tx_id']);
            $this->store->potvrd($trzbaId, $pok, $datOdesl);

            return ['vysledek' => 'pok', 'prvni_zaslani' => $prvni, 'uuid' => $uuid, 'kod' => null, 'pok' => $pok, 'bajty' => strlen($xml), 'data_c14n' => $dataC14n];
        }

        $kod = (int) $r->getElementsByTagNameNS(EetMessage::NS_EET, 'Chyba')->item(0)->getAttribute('kod');
        $this->store->vysledekPokusu($uuid, 'chyba', $kod, null, $odp['x_global_tx_id']);

        return ['vysledek' => 'chyba:' . $kod . ' -> ' . self::klasifikuj($kod), 'prvni_zaslani' => $prvni, 'uuid' => $uuid, 'kod' => $kod, 'pok' => null, 'bajty' => strlen($xml), 'data_c14n' => $dataC14n];
    }
}
