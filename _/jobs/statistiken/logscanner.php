<?php
/**
 * Multi-Logfile-Analyse-Skript mit Gruppierung
 * Sucht in mehreren Logfiles nach Fehlern und Exceptions der letzten vollen Stunde
 * Gruppiert identische Einträge und zählt Vorkommen
 * Erstellt eine zusammenfassende Statistik
 */

$logfiles = [
    '/var/log/syslog',
    '/var/log/auth.log',
    '/var/log/mysql/error.log',
    '/var/log/apache2/error_adapter.log',
    '/var/log/apache2/access_adapter.log',
    '/home/adapter/logs/stage.log'
];

$outputDir = '/home/adapter/statustool';
$outputFile = $outputDir . '/log.txt';

// Zeitfenster bestimmen (letzte volle Stunde)
$now = time();
$lastHourEnd = strtotime(date('Y-m-d H:00:00', $now));
$lastHourStart = $lastHourEnd - 7200;

$nowString = date('Y-m-d H:i:s');
$rangeString = date('Y-m-d H:i:s', $lastHourStart) . ' bis ' . date('Y-m-d H:i:s', $lastHourEnd - 2);

$output = "Multi-Logfile-Analyse vom $nowString\n";
$output .= "Analysierter Zeitraum: $rangeString\n\n";

foreach ($logfiles as $logfile) {
    $output .= "========================================\n";
    $output .= "Logfile: $logfile\n";

    if (!file_exists($logfile)) {
        $output .= "Datei nicht gefunden.\n\n";
        continue;
    }

    $errorCount = 0;
    $exceptionCount = 0;
    $matchingLines = [];

    $handle = fopen($logfile, 'r');
    if (!$handle) {
        $output .= "Fehler beim Öffnen der Datei.\n\n";
        continue;
    }

    while (($line = fgets($handle)) !== false) {
        if (preg_match('/^([A-Z][a-z]{2})\s+(\d{1,2})\s+(\d{2}):(\d{2}):(\d{2})/', $line, $matches)) {
            $monthStr = $matches[1];
            $day = (int)$matches[2];
            $hour = (int)$matches[3];
            $minute = (int)$matches[4];
            $second = (int)$matches[5];

            $months = [
                'Jan'=>1, 'Feb'=>2, 'Mar'=>3, 'Apr'=>4, 'May'=>5, 'Jun'=>6,
                'Jul'=>7, 'Aug'=>8, 'Sep'=>9, 'Oct'=>10, 'Nov'=>11, 'Dec'=>12
            ];
            $month = $months[$monthStr] ?? null;
            if ($month === null) {
                continue;
            }

            $year = date('Y');
            $timestamp = mktime($hour, $minute, $second, $month, $day, $year);

            if ($timestamp >= $lastHourStart && $timestamp < $lastHourEnd) {
                if (stripos($line, 'error') !== false) {
                    $errorCount++;
                    $matchingLines[] = trim($line);
                } elseif (stripos($line, 'exception') !== false) {
                    $exceptionCount++;
                    $matchingLines[] = trim($line);
                }
            }
        }
    }
    fclose($handle);

    $output .= "Gefundene Einträge:\n";
    $output .= "error: $errorCount\n";
    $output .= "exception: $exceptionCount\n\n";

    if (!empty($matchingLines)) {
        // Zeilen gruppieren und zählen
        $lineCounts = [];
        foreach ($matchingLines as $l) {
            if (isset($lineCounts[$l])) {
                $lineCounts[$l]++;
            } else {
                $lineCounts[$l] = 1;
            }
        }

        // Ausgabe der gruppierten Einträge
        $output .= "Einträge (gruppiert):\n\n";
        foreach ($lineCounts as $text => $count) {
            $output .= "[$count] $text\n";
        }
    } else {
        $output .= "Keine passenden Einträge gefunden.\n";
    }

    $output .= "\n";
}

// Verzeichnis prüfen/anlegen
if (!is_dir($outputDir)) {
    if (!mkdir($outputDir, 0775, true)) {
        die("Konnte Zielverzeichnis $outputDir nicht anlegen.\n");
    }
}

// In Datei schreiben
if (file_put_contents($outputFile, $output) === false) {
    die("Konnte Statistikdatei nicht schreiben.\n");
}

echo "Analyse abgeschlossen. Ergebnis unter: $outputFile\n";
?>
