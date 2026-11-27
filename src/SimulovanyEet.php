<?php

declare(strict_types=1);

/**
 * SIMULACE odpovědí společného technického zařízení správce daně.
 * Neposílá nic po síti. Odpovědi jsou sestavené ručně podle XSD a kap. 3.4/3.5 specifikace,
 * POK má tvar z neprodukčního prostředí (končí "-ff", test="true") a odpověď NENÍ podepsaná.
 */
final class SimulovanyEet
{
    /** @param list<string> $scenar fronta reakcí: 'timeout' | 'pok' | 'chyba:-1' | 'chyba:3' ... */
    public function __construct(private array $scenar)
    {
    }

    /** @return array{xml:string, x_global_tx_id:string} */
    public function odesli(DOMDocument $pozadavek, string $datPrij): array
    {
        $krok = array_shift($this->scenar) ?? 'pok';
        if ($krok === 'timeout') {
            throw new SimulovanyTimeout('simulace: odpověď nepřišla v mezní době odezvy');
        }

        $uuid = $pozadavek->getElementsByTagNameNS(EetMessage::NS_EET, 'Hlavicka')->item(0)->getAttribute('uuid_zpravy');
        $doc = new DOMDocument('1.0', 'UTF-8');
        $env = $doc->createElementNS(EetMessage::NS_SOAP, 'soapenv:Envelope');
        $doc->appendChild($env);
        $env->appendChild($doc->createElementNS(EetMessage::NS_SOAP, 'soapenv:Header'));
        $body = $doc->createElementNS(EetMessage::NS_SOAP, 'soapenv:Body');
        $env->appendChild($body);
        $odp = $doc->createElementNS(EetMessage::NS_EET, 'eet:Odpoved');
        $body->appendChild($odp);
        $h = $doc->createElementNS(EetMessage::NS_EET, 'eet:Hlavicka');
        $odp->appendChild($h);

        if ($krok === 'pok') {
            $h->setAttribute('uuid_zpravy', $uuid);
            $h->setAttribute('dat_prij', $datPrij);
            $p = $doc->createElementNS(EetMessage::NS_EET, 'eet:Potvrzeni');
            $p->setAttribute('pok', EetMessage::uuid4() . '-ff');
            $p->setAttribute('test', 'true');
            $odp->appendChild($p);
        } else {
            $kod = (int) substr($krok, strlen('chyba:'));
            // Jako příklady chyb ve specifikaci: hlavička bez uuid_zpravy.
            $h->setAttribute('dat_odmit', $datPrij);
            $texty = [-1 => 'Docasna technicka chyba zpracovani - odeslete prosim datovou zpravu pozdeji', 3 => 'XML zprava nevyhovela kontrole XML schematu'];
            $c = $doc->createElementNS(EetMessage::NS_EET, 'eet:Chyba', $texty[$kod] ?? 'simulovana chyba');
            $c->setAttribute('kod', (string) $kod);
            $c->setAttribute('test', 'true');
            $odp->appendChild($c);
        }

        return ['xml' => $doc->saveXML(), 'x_global_tx_id' => 'sim-' . bin2hex(random_bytes(6))];
    }
}

final class SimulovanyTimeout extends RuntimeException
{
}
