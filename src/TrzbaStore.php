<?php

declare(strict_types=1);

/**
 * Lokální úložiště tržeb (SQLite přes PDO). Tržba se uloží DŘÍV, než se cokoli posílá.
 * Přirozený klíč = pětice (eic_popl, id_jednotky, id_pokl, porad_cis, dat_trzby),
 * kterou specifikace (3.3.3.10) vyžaduje jako unikátní.
 */
final class TrzbaStore
{
    public function __construct(private readonly PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA foreign_keys = ON');
    }

    public function schema(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE trzba (
                id               INTEGER PRIMARY KEY AUTOINCREMENT,
                eic_popl         TEXT NOT NULL,
                id_jednotky      TEXT NOT NULL,
                id_pokl          TEXT NOT NULL,
                porad_cis        TEXT NOT NULL,
                dat_trzby        TEXT NOT NULL,   -- přesně ten řetězec, který půjde do zprávy
                celk_trzba       TEXT NOT NULL,   -- přesně ten řetězec, který půjde do zprávy
                jednoznacny_kod  TEXT NOT NULL,   -- 6 položek dle kap. 4, jen pro audit/porovnání
                stav             TEXT NOT NULL CHECK (stav IN ('ceka', 'potvrzeno', 'chyba_trvala')),
                pok              TEXT NULL,
                potvrzeno_v      TEXT NULL,
                vytvoreno_v      TEXT NOT NULL,
                UNIQUE (eic_popl, id_jednotky, id_pokl, porad_cis, dat_trzby)
            );
            CREATE TABLE pokus (
                uuid_zpravy      TEXT PRIMARY KEY,
                trzba_id         INTEGER NOT NULL REFERENCES trzba(id),
                prvni_zaslani    INTEGER NOT NULL CHECK (prvni_zaslani IN (0, 1)),
                dat_odesl        TEXT NOT NULL,
                vysledek         TEXT NOT NULL CHECK (vysledek IN ('odesilam', 'timeout', 'pok', 'chyba')),
                kod_chyby        INTEGER NULL,
                pok              TEXT NULL,
                x_global_tx_id   TEXT NULL
            );
            -- nejvýš jeden pokus s prvni_zaslani=true na tržbu
            CREATE UNIQUE INDEX pokus_jen_jeden_prvni ON pokus (trzba_id) WHERE prvni_zaslani = 1;
            CREATE TABLE outbox (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                trzba_id  INTEGER NOT NULL REFERENCES trzba(id),
                vytvoreno TEXT NOT NULL
            );
            SQL);
    }

    /**
     * Uloží tržbu a záznam do outboxu v jedné transakci.
     * @return array{id:int, nova:bool}
     */
    public function uloz(array $data, string $ted): array
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare(
                'INSERT INTO trzba (eic_popl, id_jednotky, id_pokl, porad_cis, dat_trzby, celk_trzba, jednoznacny_kod, stav, vytvoreno_v)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'ceka\', ?)
                 ON CONFLICT (eic_popl, id_jednotky, id_pokl, porad_cis, dat_trzby) DO NOTHING'
            );
            $st->execute([
                $data['eic_popl'], $data['id_jednotky'], $data['id_pokl'], $data['porad_cis'],
                $data['dat_trzby'], $data['celk_trzba'], EetMessage::jednoznacnyKod($data), $ted,
            ]);

            if ($st->rowCount() === 0) {
                $row = $this->najdiPodleKlice($data);
                $this->db->commit();
                if ($row['celk_trzba'] !== $data['celk_trzba']) {
                    throw new DomainException(sprintf(
                        'Stejná pětice, jiná částka (%s vs %s): chyba číslování, ne opakování',
                        $row['celk_trzba'], $data['celk_trzba'],
                    ));
                }

                return ['id' => (int) $row['id'], 'nova' => false];
            }

            $id = (int) $this->db->lastInsertId();
            $this->db->prepare('INSERT INTO outbox (trzba_id, vytvoreno) VALUES (?, ?)')->execute([$id, $ted]);
            $this->db->commit();

            return ['id' => $id, 'nova' => true];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function trzba(int $id): array
    {
        $st = $this->db->prepare('SELECT * FROM trzba WHERE id = ?');
        $st->execute([$id]);

        return $st->fetch(PDO::FETCH_ASSOC);
    }

    /** Write-ahead: pokus se zapíše PŘED odesláním. prvni_zaslani = "dosud žádný pokus". */
    public function zalozPokus(int $trzbaId, string $uuid, string $datOdesl): bool
    {
        $this->db->beginTransaction();
        $st = $this->db->prepare('SELECT COUNT(*) FROM pokus WHERE trzba_id = ?');
        $st->execute([$trzbaId]);
        $prvni = (int) $st->fetchColumn() === 0;
        $this->db->prepare('INSERT INTO pokus (uuid_zpravy, trzba_id, prvni_zaslani, dat_odesl, vysledek) VALUES (?, ?, ?, ?, \'odesilam\')')
            ->execute([$uuid, $trzbaId, $prvni ? 1 : 0, $datOdesl]);
        $this->db->commit();

        return $prvni;
    }

    public function vysledekPokusu(string $uuid, string $vysledek, ?int $kod = null, ?string $pok = null, ?string $txId = null): void
    {
        $this->db->prepare('UPDATE pokus SET vysledek = ?, kod_chyby = ?, pok = ?, x_global_tx_id = ? WHERE uuid_zpravy = ?')
            ->execute([$vysledek, $kod, $pok, $txId, $uuid]);
    }

    public function potvrd(int $trzbaId, string $pok, string $ted): void
    {
        $this->db->prepare('UPDATE trzba SET stav = \'potvrzeno\', pok = ?, potvrzeno_v = ? WHERE id = ? AND stav = \'ceka\'')
            ->execute([$pok, $ted, $trzbaId]);
    }

    public function dotaz(string $sql): array
    {
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function najdiPodleKlice(array $d): array
    {
        $st = $this->db->prepare('SELECT * FROM trzba WHERE eic_popl = ? AND id_jednotky = ? AND id_pokl = ? AND porad_cis = ? AND dat_trzby = ?');
        $st->execute([$d['eic_popl'], $d['id_jednotky'], $d['id_pokl'], $d['porad_cis'], $d['dat_trzby']]);

        return $st->fetch(PDO::FETCH_ASSOC);
    }
}
