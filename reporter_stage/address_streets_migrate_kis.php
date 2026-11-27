<?php
declare(strict_types=1);
/**
 * address_streets_migrate_kis.php — Einmalige Migration der alten
 * PostCode/StreetCode-Tabellen (KIS-DB) nach address_postal_codes/
 * address_streets.
 *
 * NUR per CLI ausführen (StreetCode hat ~1,3 Mio. Zeilen — ein Web-Request
 * würde das Server-Zeitlimit sprengen, siehe frühere 503-Probleme mit dem
 * BC-Sync):
 *
 *   php address_streets_migrate_kis.php
 *
 * Danach liefert address_streets_api.php vollständige Daten statt der
 * lückenhaften BC-„Street Directories".
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Nur per CLI ausführbar: php address_streets_migrate_kis.php\n");
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/address_streets_data.php';

$db    = getDb();
$kisDb = getKisDb();

echo "Migriere PostCode -> address_postal_codes ...\n";
$t0 = microtime(true);
$postalStats = addrStreetsMigrateKisPostalCodes($db, $kisDb);
printf(
    "  %d Zeilen (%d neu, %d aktualisiert, %d übersprungen) in %.1fs\n",
    $postalStats['total'], $postalStats['inserted'], $postalStats['updated'], $postalStats['skipped'],
    microtime(true) - $t0
);

echo "Migriere StreetCode -> address_streets ...\n";
$t0 = microtime(true);
$streetStats = addrStreetsMigrateKisStreets($db, $kisDb);
printf(
    "  %d Zeilen (%d neu, %d aktualisiert, %d übersprungen) in %.1fs\n",
    $streetStats['total'], $streetStats['inserted'], $streetStats['updated'], $streetStats['skipped'],
    microtime(true) - $t0
);

echo "Fertig.\n";
