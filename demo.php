<?php

declare(strict_types=1);

// Použití: php demo.php <adresář se soubory z eet.gov.cz> <adresář s rozbaleným CAEET_Playground_2026_v1.zip>
// Nic neposílá po síti. Odpovědi finanční správy jsou SIMULOVANÉ (SimulovanyEet).

require __DIR__ . '/src/EetMessage.php';
require __DIR__ . '/src/WsSecurity.php';
require __DIR__ . '/src/TrzbaStore.php';
require __DIR__ . '/src/SimulovanyEet.php';
require __DIR__ . '/src/Odeslani.php';

[$_, $dl, $pg] = $argv;
$xsd = realpath("$dl/EETXMLSchema.xsd");
$sqlite = (new PDO('sqlite::memory:'))->query('select sqlite_version()')->fetchColumn();
printf("PHP %s, %s, SQLite %s, libxml %s\n\n", PHP_VERSION, OPENSSL_VERSION_TEXT, $sqlite, LIBXML_DOTTED_VERSION);

echo "== 1) Oficiální vzorové zprávy z eet.gov.cz: XSD + podpis ověřený lokálně ==\n";
foreach (['CZ00000019', 'CZ683555118', 'CZ8551015704'] as $eic) {
    $d = new DOMDocument();
    $d->load("$dl/$eic.eet.v4.req.xml");
    $o = WsSecurity::over($d);
    printf("  %-13s XSD %s | digest %s | podpis %s | CN=%s | %d B\n", $eic,
        EetMessage::validuj($d, 'Trzba', $xsd) ? 'CHYBA' : 'OK', $o['digest_ok'] ? 'OK' : 'CHYBA',
        $o['podpis_ok'] ? 'OK' : 'CHYBA', $o['subjekt'], filesize("$dl/$eic.eet.v4.req.xml"));
}

echo "\n== 2) Testovací certifikát CZ00000019 z CAEET_Playground_2026_v1.zip ==\n";
$heslo = trim(file_get_contents("$pg/password_pokladni_cert_playground.txt"));
if (!openssl_pkcs12_read(file_get_contents("$pg/CA_EET-Playground-CZ00000019.p12"), $p12, $heslo)) {
    exit('  openssl_pkcs12_read selhal: ' . openssl_error_string() . "\n");
}
$x = openssl_x509_parse($p12['cert']);
$sub = file_get_contents("$pg/ca_eet-sub_cert-playground.crt");
// Certifikát CA může být v PEM i v DER, kód zvládne oba.
printf("  ca_eet-sub_cert-playground.crt začíná na: %s\n", strtok($sub, "\n"));
$subPem = str_starts_with($sub, '-----BEGIN') ? $sub
    : "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($sub), 64, "\n") . "-----END CERTIFICATE-----\n";
printf("  CN=%s, vydavatel=%s\n", $x['subject']['CN'], $x['issuer']['CN']);
printf("  platnost %s -> %s, keyUsage=%s\n", date('Y-m-d', $x['validFrom_time_t']), date('Y-m-d', $x['validTo_time_t']), $x['extensions']['keyUsage'] ?? '?');
printf("  podpis certifikátu ověřen klíčem SubCA ze ZIPu: %s\n", openssl_x509_verify($p12['cert'], $subPem) === 1 ? 'ANO' : 'NE');
$vzor = new DOMDocument();
$vzor->load("$dl/CZ00000019.eet.v4.req.xml");
printf("  stejný certifikát jako ve vzorové zprávě: %s\n",
    openssl_x509_fingerprint($p12['cert'], 'sha256') === openssl_x509_fingerprint(WsSecurity::over($vzor)['cert_pem'], 'sha256') ? 'ANO' : 'NE');
foreach (['2026-10-12', '2027-01-09', '2027-04-23'] as $den) {
    $zbyva = (int) floor(($x['validTo_time_t'] - strtotime("$den 00:00:00 Europe/Prague")) / 86400);
    printf("  k %s zbývá %3d dní -> %s\n", $den, $zbyva, $zbyva <= 21 ? 'OBNOVIT (doporučení CA: 2-3 týdny předem)' : 'ok');
}
$key = openssl_pkey_get_private($p12['pkey']);

echo "\n== 3) Tržba se nejdřív uloží lokálně (unikátní pětice) ==\n";
$store = new TrzbaStore(new PDO('sqlite::memory:'));
$store->schema();
$data = [
    'eic_popl' => 'CZ00000019', 'id_jednotky' => '243', 'id_pokl' => '24/A-6/Brno_2',
    'porad_cis' => '#135433c/11/2027', 'dat_trzby' => '2027-01-09T16:45:36+01:00', 'celk_trzba' => EetMessage::castka(326450),
];
$r1 = $store->uloz($data, '2027-01-09T16:45:36+01:00');
printf("  první uložení:        id=%d nova=%s\n", $r1['id'], var_export($r1['nova'], true));
$r2 = $store->uloz($data, '2027-01-09T16:45:37+01:00');
printf("  dvojklik / redelivery: id=%d nova=%s\n", $r2['id'], var_export($r2['nova'], true));
try {
    $store->uloz(['celk_trzba' => '3265.50'] + $data, '2027-01-09T16:45:38+01:00');
} catch (DomainException $e) {
    printf("  stejná pětice, jiná částka: %s\n", $e->getMessage());
}
printf("  jednoznačný kód (kap. 4): %s\n", EetMessage::jednoznacnyKod($data));
printf("  řádků v trzba=%s, v outbox=%s\n", $store->dotaz('select count(*) n from trzba')[0]['n'], $store->dotaz('select count(*) n from outbox')[0]['n']);

echo "\n== 4) Odesílání: timeout -> chyba -1 -> POK -> opakované doručení (odpovědi SIMULOVANÉ) ==\n";
$eet = new SimulovanyEet(['timeout', 'chyba:-1', 'pok']);
$od = new Odeslani($store, $eet, $xsd, $p12['cert'], $key);
$pokusy = [];
foreach (['2027-01-09T16:45:36+01:00', '2027-01-10T09:30:40+01:00', '2027-01-10T09:31:10+01:00', '2027-01-10T09:31:11+01:00'] as $i => $kdy) {
    $p = $od->pokus($r1['id'], $kdy);
    $pokusy[] = $p;
    printf("  pokus %d (%s): prvni_zaslani=%-5s uuid=%s  %5d B  -> %s%s\n", $i + 1, $kdy, $p['prvni_zaslani'] ? 'true' : 'false',
        $p['uuid'], $p['bajty'], $p['vysledek'], $p['pok'] ? '  POK=' . $p['pok'] : '');
}
$c14n = array_unique(array_filter(array_column($pokusy, 'data_c14n')));
printf("  element <Data> ve všech odeslaných pokusech bajtově shodný: %s\n", count($c14n) === 1 ? 'ANO' : 'NE');
printf("  UUID všech pokusů různá: %s\n", count(array_unique(array_column(array_slice($pokusy, 0, 3), 'uuid'))) === 3 ? 'ANO' : 'NE');

echo "\n  tabulka trzba:\n";
foreach ($store->dotaz('select id, porad_cis, dat_trzby, celk_trzba, stav, pok from trzba') as $row) {
    echo '    ', json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
}
echo "  tabulka pokus:\n";
foreach ($store->dotaz('select uuid_zpravy, prvni_zaslani, dat_odesl, vysledek, kod_chyby, pok from pokus order by dat_odesl') as $row) {
    echo '    ', json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
}
try {
    $ref = new ReflectionProperty(TrzbaStore::class, 'db');
    $ref->getValue($store)->exec("insert into pokus values ('00000000-0000-4000-8000-000000000000', {$r1['id']}, 1, 'x', 'timeout', null, null, null)");
    echo "  druhý pokus s prvni_zaslani=1: prošel (CHYBA)\n";
} catch (PDOException $e) {
    echo '  druhý pokus s prvni_zaslani=1 odmítnut: ', $e->getMessage(), "\n";
}

$uskut = new DateTimeImmutable($data['dat_trzby']);
$potvrz = new DateTimeImmutable('2027-01-10T09:31:10+01:00');
printf("  lhůta § 20 (48 h): %s; POK získán po %.1f h\n", $uskut->modify('+48 hours')->format(DATE_ATOM), ($potvrz->getTimestamp() - $uskut->getTimestamp()) / 3600);

echo "\n== 5) Lokální kontroly odhalí chybu dřív než server ==\n";
$zkus = static function (string $popis, array $h, array $d) use ($xsd): void {
    $doc = EetMessage::obalka($h + ['uuid_zpravy' => EetMessage::uuid4(), 'dat_odesl' => '2027-04-26T09:30:40+02:00', 'prvni_zaslani' => 'false'], $d, 'id-x');
    $ch = EetMessage::validuj($doc, 'Trzba', $xsd);
    printf("  %-48s %s\n", $popis, $ch ? 'NEPROŠLO: ' . $ch[0] : 'OK');
};
$zaklad = ['eic_popl' => 'CZ00000019', 'id_jednotky' => '282', 'id_pokl' => '25', 'porad_cis' => '5616', 'dat_trzby' => '2027-04-25T15:30:40+02:00', 'celk_trzba' => '350.00'];
$zkus('dat_odesl bez pomlčky v datu:', ['dat_odesl' => '2027-0426T09:30:40+02:00'], $zaklad);
$zkus('správně vyplněná zpráva:', [], $zaklad);
$zkus('celk_trzba="-0.00":', [], ['celk_trzba' => '-0.00'] + $zaklad);
$zkus('celk_trzba="350" (bez haléřů):', [], ['celk_trzba' => '350'] + $zaklad);
$zkus('dat_trzby bez časové zóny:', [], ['dat_trzby' => '2027-04-25T15:30:40'] + $zaklad);
$zkus('id_pokl s diakritikou ("Pokladna č. 1"):', [], ['id_pokl' => 'Pokladna č. 1'] + $zaklad);
$doc = EetMessage::obalka(['uuid_zpravy' => EetMessage::uuid4(), 'dat_odesl' => '2027-04-26T09:30:40+02:00', 'prvni_zaslani' => 'false'], $zaklad, 'id-y');
$doc->getElementsByTagNameNS(EetMessage::NS_EET, 'Data')->item(0)->setAttribute('eic_poverujiciho', '');
$ch = EetMessage::validuj($doc, 'Trzba', $xsd);
printf("  %-48s %s\n", 'prázdný atribut eic_poverujiciho="":', $ch ? 'NEPROŠLO: ' . $ch[0] : 'OK');

echo "\n== 6) Změna obsahu po podpisu ==\n";
$doc = EetMessage::obalka(['uuid_zpravy' => EetMessage::uuid4(), 'dat_odesl' => '2027-04-26T09:30:40+02:00', 'prvni_zaslani' => 'false'], $zaklad, 'id-z');
WsSecurity::podepis($doc, $p12['cert'], $key);
$o = WsSecurity::over($doc);
printf("  po podpisu:        digest %s, podpis %s\n", $o['digest_ok'] ? 'OK' : 'CHYBA', $o['podpis_ok'] ? 'OK' : 'CHYBA');
$doc->getElementsByTagNameNS(EetMessage::NS_EET, 'Data')->item(0)->setAttribute('celk_trzba', '35.00');
$o = WsSecurity::over($doc);
printf("  po změně částky:   digest %s, podpis %s\n", $o['digest_ok'] ? 'OK' : 'CHYBA', $o['podpis_ok'] ? 'OK' : 'CHYBA');

echo "\n== 7) Klasifikace odpovědí ==\n";
foreach ([null, -1, 0, 2, 3, 4, 6, 7, 8, 99] as $k) {
    printf("  %-8s -> %s\n", $k === null ? 'timeout' : 'kod ' . $k, Odeslani::klasifikuj($k));
}
