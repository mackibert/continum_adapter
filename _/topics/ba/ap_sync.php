<?php

declare(strict_types=1);

/**
 * Läuft auf dem dbAdapter-Server und führt die SQL-Textdatei des NAV-Exporters aus.
 * Aufruf: php ap_sync_import.php
 */

include '/data/app/paths.php';
include $project_root . 'helper/connect_ohne_nav.php';

const AP_SYNC_EXPORT_URL = 'http://dhs.tips/ap_sync_export.txt';

if (!function_exists('curl_init')) {
    throw new RuntimeException('PHP-cURL ist für den AP-Sync-Import nicht verfügbar.');
}

$curl = curl_init(AP_SYNC_EXPORT_URL);
curl_setopt_array($curl, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 120,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_USERAGENT => 'DHS-AP-Sync-Import/1.0',
]);
$content = curl_exec($curl);
$curlError = curl_error($curl);
$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
$contentType = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
curl_close($curl);

if ($content === false) {
    throw new RuntimeException('SQL-Export konnte nicht geladen werden: ' . $curlError);
}
if ($status !== 200) {
    throw new RuntimeException('SQL-Export lieferte HTTP ' . $status . '.');
}
if (!str_starts_with($content, '-- AP-Sync-Export,')) {
    throw new RuntimeException('Ungültiges Exportformat von ' . AP_SYNC_EXPORT_URL . ' (Content-Type: ' . ($contentType ?: 'unbekannt') . ').');
}

$executed = 0;
$lineNumber = 0;
foreach (explode("\n", $content) as $line) {
    $lineNumber++;
    $statement = trim($line);
    if ($statement === '' || str_starts_with($statement, '--')) {
        continue;
    }
    if (!str_ends_with($statement, ';')) {
        throw new RuntimeException('Unvollständiges SQL in Zeile ' . $lineNumber . '.');
    }
    $statement = substr($statement, 0, -1);
    if (!mysqli_query($dbAdapter, $statement)) {
        throw new RuntimeException('SQL-Fehler in Zeile ' . $lineNumber . ': ' . mysqli_error($dbAdapter));
    }
    $executed++;
}

mysqli_close($dbAdapter);
echo 'AP-Sync-Import erfolgreich: ' . $executed . ' SQL-Anweisungen ausgeführt.' . PHP_EOL;
