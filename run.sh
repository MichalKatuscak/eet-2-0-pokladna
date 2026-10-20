#!/bin/sh
# Spuštění bez sítě: sh run.sh <adresář se soubory z eet.gov.cz> <adresář s rozbaleným Playground ZIP>
# Legacy provider OpenSSL je potřeba kvůli .p12 (certifikáty jsou šifrované RC2-40).
# Na Windows nastavte i OPENSSL_MODULES na adresář s legacy.dll (u XAMPP třeba C:\xampp\php\extras\ssl).
set -e
D="$(cd "$(dirname "$0")" && pwd)"
DL="${1:?chybí adresář se soubory z eet.gov.cz}"
PG="${2:?chybí adresář s rozbaleným Playground ZIP}"

CNF="$D/openssl-legacy.cnf"
command -v cygpath >/dev/null 2>&1 && CNF="$(cygpath -w "$CNF")"

echo "--- bez legacy provideru:"
php -r '$ok = openssl_pkcs12_read(file_get_contents($argv[1]), $c, trim(file_get_contents($argv[2]))); var_dump($ok); echo openssl_error_string(), PHP_EOL;' \
    "$PG/CA_EET-Playground-CZ00000019.p12" "$PG/password_pokladni_cert_playground.txt"

echo "--- s legacy providerem:"
OPENSSL_CONF="$CNF" php "$D/demo.php" "$DL" "$PG"
