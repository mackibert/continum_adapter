<?php
/**
 * ba-test.php
 *
 * Ruft drei URLs auf und protokolliert die Ergebnisse.
 */

// Logdatei definieren
$logFile = __DIR__ . '/ba-test.log';

echo "Test-log nach " . $logFile . "\n";

// Zufällige Session-ID erzeugen
$sessionId = bin2hex(random_bytes(8));

// URLs definieren
$urls = [
    "https://adapter.herzstiftung.de/_/ba/babasket.php?target=shop&sessionId=$sessionId&id=PL03&amount=13&db_name=BB_STAGE",
    "https://adapter.herzstiftung.de/_/ba/babasket.php?target=list&sessionId=$sessionId&db_name=BB_STAGE",
    "https://adapter.herzstiftung.de/_/ba/babasket.php?target=data&sessionId=$sessionId&db_name=BB_STAGE"
];

// cURL initialisieren
$ch = curl_init();

// Ergebnisse sammeln
$results = [];

foreach ($urls as $url) {
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);

    $response = curl_exec($ch);

    if ($response === false) {
        $error = curl_error($ch);
        $results[] = "URL: $url\nFEHLER: $error\n";
    } else {
        $results[] = "URL: $url\nANTWORT:\n$response\n";
    }
}

// cURL schließen
curl_close($ch);

// In Logdatei schreiben
$logContent = "=== BA-TEST ".date('Y-m-d H:i:s')." ===\n" . implode("\n------------------------\n", $results) . "\n\n";
file_put_contents($logFile, $logContent, FILE_APPEND);

echo "Fertig. Ergebnisse wurden in ba-test.log geschrieben.\n";
