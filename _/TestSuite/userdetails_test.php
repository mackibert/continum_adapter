<?php
// 1. Token aus Datei lesen
$tokenFile = __DIR__ . DIRECTORY_SEPARATOR . 'token.txt';  // Pfad der Token-Datei im selben Verzeichnis
if (!file_exists($tokenFile)) {
    echo "Fehler1: Die Datei token.txt wurde nicht gefunden.\n";
    exit(1);
}
$token = trim(file_get_contents($tokenFile));
if ($token === '' || $token === false) {
    // $token === false würde ein Lesefehler bedeuten, $token === '' leeres Token
    echo "Fehler2: Token ist leer oder ungültig.\n";
    exit(1);
}

// 2. HTTP-Request mit cURL vorbereiten
$ch = curl_init("http://adapter.herzstiftung.de:8083/users/details");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);  // Antwort als String zurückliefern
// Authorization-Header mit Bearer-Token setzen
$headers = "Authorization: Bearer $token";
curl_setopt($ch, CURLOPT_HTTPHEADER, [$headers]);

// 3. Request ausführen und Antwort erhalten
$response = curl_exec($ch);
if ($response === false) {
    // cURL-Fehler (z.B. keine Verbindung)
    $errorMsg = curl_error($ch);
    echo "Fehler3: cURL Anfrage fehlgeschlagen - $errorMsg\n";
    curl_close($ch);
    exit(1);
}
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
//echo $headers;
// HTTP-Statuscode auswerten
if ($httpCode !== 200 && $httpCode !== 404) {
    echo "Fehler4: HTTP Status Code $httpCode erhalten.\n";
    exit(1);
}

// Prüfen, ob Response leer ist
if ($response === '') {
    echo "Fehler5: Leere Antwort vom Server erhalten.\n";
    exit(1);
}

// 4. JSON-Antwort dekodieren
$data = json_decode($response, true);  // JSON zu assoziativem Array dekodieren
//echo var_dump($data);
if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
    // JSON war ungültig
    $jsonError = json_last_error_msg();
	//echo $data;
    echo "Fehler: Antwort ist kein gültiges JSON ($jsonError).\n";
    exit(1);
}

// Erwartet wird eine Liste (Array) von Benutzerdetails
if (!is_array($data)) {
    echo "Fehler: Unerwartetes Format der JSON-Antwort.\n";
    exit(1);
}

// 5. Alle Schlüssel (Feldnamen) sammeln für Tabellenspalten
$columns = [];
foreach ($data as $item) {
    if (is_array($item)) {
        foreach ($item as $key => $_) {
            if (!in_array($key, $columns, true)) {
                $columns[] = $key;
            }
        }
    } else {
        // Falls ein Eintrag kein Array/Objekt ist, Format unerwartet
        echo var_dump($data);
	echo "Fehler: Unerwartetes JSON-Format für Benutzerdetails.\n";
        exit(1);
    }
}

// Optional: Spalten sortieren (falls alphabetische Reihenfolge gewünscht)
// sort($columns);

// 6. HTML-Tabelle aufbauen
$html  = "<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"UTF-8\">\n";
$html .= "<title>Benutzerdetails</title>\n</head>\n<body>\n";
$html .= "<table border=\"1\">\n<tr>";

// Tabellenkopf mit Spaltennamen
foreach ($columns as $col) {
    $html .= "<th>" . htmlspecialchars($col) . "</th>";
}
$html .= "</tr>\n";

// Datenzeilen einfügen
foreach ($data as $item) {
    $html .= "<tr>";
    foreach ($columns as $col) {
        $value = $item[$col] ?? "";  // Wert holen, falls Feld nicht existiert -> leer
        // Wert als Text einfügen (mit htmlspecialchars zum Escapen von HTML-Sonderzeichen)
        $html .= "<td>" . htmlspecialchars((string)$value) . "</td>";
    }
    $html .= "</tr>\n";
}
$html .= "</table>\n</body>\n</html>\n";

// 7. HTML in Datei schreiben
$result = file_put_contents(__DIR__ . DIRECTORY_SEPARATOR . "result.html", $html);
if ($result === false) {
    echo "Fehler: Konnte result.html nicht schreiben.\n";
    exit(1);
}

// Erfolgsmeldung (optional)
echo "HTML-Datei 'result.html' wurde erfolgreich erstellt.\n";
?>
