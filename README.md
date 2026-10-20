# EET 2.0: napojení pokladny v PHP

Ukázka k článku [EET 2.0: Jak napojit pokladnu, aby výpadek finanční správy nezastavil prodej?](https://blog.katuscak.cz/eet-2-0-jak-napojit-pokladnu-aby-vypadek-nezastavil-prodej/).

Nic neposílá po síti. Odpovědi finanční správy jsou simulované (`SimulovanyEet`), takže timeout, chybu -1 i opakované doručení už potvrzené tržby si můžete přehrát, kolikrát chcete (scénář je v `demo.php`). Podpis ale simulovaný není: stejný postup ověří podpisy všech tří vzorových zpráv z eet.gov.cz.

## Co v ní je

- `src/TrzbaStore.php`: tržba se nejdřív uloží u vás (SQLite) a teprve pak se posílá. Unikátní pětice ze specifikace chytí dvojklik i opakované doručení. Každý pokus se zapíše dřív, než cokoli odejde, a `prvni_zaslani=true` může mít jen jeden.
- `src/EetMessage.php`: sestavení zprávy a kontrola proti oficiálnímu XSD ještě před odesláním.
- `src/WsSecurity.php`: podpis WS-Security (Exclusive C14N, SHA-256, RSA-SHA256) a jeho lokální ověření.
- `src/Odeslani.php`: jeden pokus o odeslání. Každý pokus má nové `uuid_zpravy`, element `<Data>` je pokaždé stejný. Podle chybového kódu určí, jestli opakovat, nebo jde o chybu k opravě. Alert jen označí, nic neposílá.
- `src/SimulovanyEet.php`: simulované odpovědi (POK s `-ff` jako z Playgroundu, chyby, timeout).
- `symfony/`: náčrt, jak to napojit na Symfony Messenger. Ten jsem nespouštěl, ověřená je jen syntaxe.

## Spuštění

Potřebujete PHP 8.2+ s rozšířeními `dom`, `openssl` a `pdo_sqlite`. Composer není potřeba.

Z [dokumentů k EET 2.0](https://eet.gov.cz/cs/o-eet/dokumenty-k-eet-2-0) si stáhněte:

- do jednoho adresáře `EETXMLSchema.xsd` a tři vzorové zprávy (`CZ00000019.eet.v4.req.xml`, `CZ683555118.eet.v4.req.xml`, `CZ8551015704.eet.v4.req.xml`),
- do druhého rozbalený `CAEET_Playground_2026_v1.zip` s testovacími certifikáty.

Soubory z eet.gov.cz v repozitáři nejsou, stáhněte si je vždy aktuální.

```sh
sh run.sh ./eet ./playground
```

Na Windows ještě nastavte `OPENSSL_MODULES` na adresář s `legacy.dll`, u XAMPP je to `C:\xampp\php\extras\ssl`.

## Proč legacy provider

Soubor `.p12` z Playgroundu OpenSSL 3 bez legacy provideru neotevře. Certifikáty v něm jsou šifrované RC2-40 a to OpenSSL 3 ve výchozím stavu neumí. `run.sh` to nejdřív ukáže bez provideru (`bool(false)`) a pak ukázku pustí s `openssl-legacy.cnf`. Druhá možnost je soubor jednou přebalit:

```sh
openssl pkcs12 -legacy -in CA_EET-Playground-CZ00000019.p12 -nodes -out tmp.pem
openssl pkcs12 -export -in tmp.pem -out prebaleny.p12
rm tmp.pem
```

`tmp.pem` je klíč bez hesla, proto ho hned mažte.

## Jak vypadá výstup

Hlavní část je průběh jedné tržby (zkráceně, ve skutečnosti je na řádku i čas, UUID a velikost zprávy):

```
pokus 1: prvni_zaslani=true   -> timeout
pokus 2: prvni_zaslani=false  -> chyba:-1 -> opakovat
pokus 3: prvni_zaslani=false  -> pok
pokus 4: prvni_zaslani=false  -> uz_potvrzeno
element <Data> ve všech odeslaných pokusech bajtově shodný: ANO
UUID všech pokusů různá: ANO
```

Kromě toho ukázka zkontroluje vzorové zprávy, platnost testovacího certifikátu, typické chyby, které chytí XSD dřív než server (částka bez haléřů, čas bez časové zóny, diakritika v `id_pokl`), a co se stane se zprávou změněnou po podpisu.

## Licence

MIT
