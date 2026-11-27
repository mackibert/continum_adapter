<?php

declare(strict_types=1);

/**
 * Laeuft auf dem dbAdapter-Server und importiert die Transferdatei des NAV-Exporters.
 * Aufruf: php ba_bestellungen_import.php /pfad/zu/ba_bestellungen_export.txt
 */

include '/data/app/paths.php';
include $project_root . 'helper/connect_ohne_nav.php';

$inputFile = $argv[1] ?? '';
if ($inputFile === '' || !is_readable($inputFile)) {
    throw new RuntimeException('Lesbare BA-Bestellungen-Exportdatei als erster Parameter erforderlich.');
}

$input = fopen($inputFile, 'rb');
if ($input === false) {
    throw new RuntimeException('Exportdatei kann nicht geoeffnet werden: ' . $inputFile);
}

$header = fgets($input);
if (!is_string($header) || !str_starts_with($header, '-- BA-Bestellungen-Export,')) {
    throw new RuntimeException('Ungueltiges BA-Bestellungen-Exportformat.');
}

mysqli_autocommit($dbAdapter, false);
$executed = 0;
$lineNumber = 1;
try {
    while (($line = fgets($input)) !== false) {
        $lineNumber++;
        $statement = trim($line);
        if ($statement === '' || str_starts_with($statement, '--')) {
            continue;
        }
        if (!str_ends_with($statement, ';')) {
            throw new RuntimeException('Unvollstaendiges SQL in Zeile ' . $lineNumber . '.');
        }
        if (!mysqli_query($dbAdapter, substr($statement, 0, -1))) {
            throw new RuntimeException('SQL-Fehler in Zeile ' . $lineNumber . ': ' . mysqli_error($dbAdapter));
        }
        $executed++;
    }
    mysqli_commit($dbAdapter);
} catch (Throwable $error) {
    mysqli_rollback($dbAdapter);
    throw $error;
} finally {
    fclose($input);
    mysqli_autocommit($dbAdapter, true);
    mysqli_close($dbAdapter);
}

echo 'BA-Bestellungen-Import erfolgreich: ' . $executed . ' SQL-Anweisungen ausgefuehrt.' . PHP_EOL;