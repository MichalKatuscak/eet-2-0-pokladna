<?php

declare(strict_types=1);

// Náčrt napojení na Symfony Messenger. Nespouštěl jsem ho, ověřená je jen syntaxe (php -l).

namespace App\Eet;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final readonly class OdeslatTrzbu
{
    public function __construct(public int $trzbaId)
    {
    }
}

#[AsMessageHandler]
final readonly class OdeslatTrzbuHandler
{
    public function __construct(
        private TrzbaRepository $trzby,
        private EetKlient $eet,          // sestaví zprávu s NOVÝM uuid_zpravy, podepíše, pošle s timeoutem
        private EetMonitoring $monitoring,
    ) {
    }

    public function __invoke(OdeslatTrzbu $zprava): void
    {
        $trzba = $this->trzby->get($zprava->trzbaId);
        if ($trzba->jePotvrzena()) {
            return; // opakované doručení zprávy z fronty: nic nedělat (idempotence přes stav tržby)
        }

        // prvni_zaslani se odvozuje z historie pokusů, ne z čísla retry v Messengeru
        $pokus = $this->trzby->zalozPokus($trzba);   // write-ahead: uuid, prvni_zaslani, dat_odesl
        $vysledek = $this->eet->odesli($trzba, $pokus);

        match ($vysledek->akce()) {
            'potvrzeno' => $this->trzby->potvrd($trzba, $vysledek->pok(), $vysledek->globalTransactionId()),
            'opakovat' => throw new RecoverableMessageHandlingException(
                'EET: ' . $vysledek->popis(),
                retryDelay: $this->monitoring->dalsiPokusZa($trzba), // ms; Symfony 7.2+
            ),
            default => throw new UnrecoverableMessageHandlingException('EET: ' . $vysledek->popis()), // -> failure transport + alert
        };
    }
}

interface TrzbaRepository
{
    public function get(int $id): object;
    public function zalozPokus(object $trzba): object;
    public function potvrd(object $trzba, string $pok, ?string $globalTransactionId): void;
}

interface EetKlient
{
    public function odesli(object $trzba, object $pokus): object;
}

interface EetMonitoring
{
    public function dalsiPokusZa(object $trzba): int;
}
