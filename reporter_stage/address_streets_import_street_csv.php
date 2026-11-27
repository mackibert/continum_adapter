<?php
declare(strict_types=1);
/**
 * address_streets_import_street_csv.php — Einmal-Import der lokalen
 * Street.csv (Original-Export hinter der alten StreetCode-Tabelle, siehe
 * street_import.php im dhs_adapter-Backend) in address_streets.
 *
 * NUR per CLI (Street.csv hat ~1,3 Mio. Zeilen — kein Web-Request-Zeitlimit):
 *
 *   php address_streets_import_street_csv.php /pfad/zu/Street.csv
 *
 * Street.csv hat KEINE Ortsspalte (nur "Post Code" + "Street Name"). Der Ort
 * wird, falls für die PLZ bereits in address_postal_codes bekannt (z.B. aus
 * dem BC-Sync), mit übernommen; sonst bleibt city leer (kein Platzhaltertext)
 * — der öffentliche Endpunkt filtert Straßen ohnehin primär nach PLZ, city
 * ist dort nur ein optionaler Zusatzfilter.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Nur per CLI ausführbar: php address_streets_import_street_csv.php /pfad/zu/Street.csv\n");
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/address_streets_data.php';

$path = $argv[1] ?? '';
if ($path === '' || !is_readable($path)) {
    fwrite(STDERR, "Bitte Pfad zur Street.csv angeben: php address_streets_import_street_csv.php /pfad/zu/Street.csv\n");
    exit(1);
}

$db = getDb();
addrStreetsEnsureSchema($db);

echo "Lade bekannte PLZ->Ort-Zuordnung aus address_postal_codes ...\n";
$citiesByPlz = [];
foreach ($db->query("SELECT postal_code, city FROM address_postal_codes WHERE country_code = 'DE'") as $row) {
    $citiesByPlz[$row['postal_code']] ??= $row['city']; // erste bekannte Stadt je PLZ
}
printf("  %d PLZ mit bekanntem Ort (aus BC-Sync o.ä., wird best-effort mitgenommen).\n", count($citiesByPlz));

$fh = fopen($path, 'rb');
if ($fh === false) { fwrite(STDERR, "Datei nicht lesbar: {$path}\n"); exit(1); }

$header = fgetcsv($fh, 0, ';');
if ($header === false) { fwrite(STDERR, "Leere Datei.\n"); exit(1); }
$header    = array_map(static fn($h) => trim((string)$h), $header);
$plzIdx    = array_search('Post Code', $header, true);
$streetIdx = array_search('Street Name', $header, true);
if ($plzIdx === false || $streetIdx === false) {
    fwrite(STDERR, "Erwartete Spalten 'Post Code'/'Street Name' nicht im Header gefunden.\n");
    exit(1);
}

$batch     = [];
$batchSize = 5000;
$totals    = ['total' => 0, 'inserted' => 0, 'updated' => 0, 'skipped' => 0];
$rowsRead  = 0;
$t0        = microtime(true);

while (($cols = fgetcsv($fh, 0, ';')) !== false) {
    $rowsRead++;
    $plz    = addrStreetsNormalize((string)($cols[$plzIdx] ?? ''));
    $street = addrStreetsNormalize((string)($cols[$streetIdx] ?? ''));
    if ($plz === '' || $street === '') continue;
    $batch[] = ['postal_code' => $plz, 'city' => $citiesByPlz[$plz] ?? '', 'street' => $street];

    if (count($batch) >= $batchSize) {
        $stats = addrStreetsImportStreets($db, $batch, 'DE', false);
        foreach ($stats as $k => $v) $totals[$k] += $v;
        $batch = [];
        printf("  ... %d Zeilen gelesen, %d importiert (%.0fs)\n", $rowsRead, $totals['total'], microtime(true) - $t0);
    }
}
if ($batch) {
    $stats = addrStreetsImportStreets($db, $batch, 'DE', false);
    foreach ($stats as $k => $v) $totals[$k] += $v;
}
fclose($fh);

printf(
    "Fertig: %d Zeilen gelesen, %d importiert (%d neu, %d aktualisiert, %d übersprungen) in %.0fs.\n",
    $rowsRead, $totals['total'], $totals['inserted'], $totals['updated'], $totals['skipped'], microtime(true) - $t0
);
