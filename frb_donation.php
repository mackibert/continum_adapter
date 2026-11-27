<?php
// erforderliche Parameter prüfen
$required = ['target', 'token', 'amount', 'successURL', 'jwt', 'usage', 'housenumber'];
foreach ($required as $param) {
    if (!isset($_GET[$param])) {
        http_response_code(400);
        echo "Missing parameter: $param";
        exit;
    }
}

// Parameter auslesen
$target      = urlencode($_GET['target']);
$token       = urlencode($_GET['token']);
$amount      = urlencode($_GET['amount']);
$successURL  = urlencode($_GET['successURL']);
$jwt         = urlencode($_GET['jwt']);
$usage       = urlencode($_GET['usage']);
$housenumber = urlencode($_GET['housenumber']);

// Ziel-URL zusammenbauen
$targetUrl = "http://localhost:8081/users/frb/$target/$token"
           . "?amount=$amount"
           . "&successURL=$successURL"
           . "&jwt=$jwt"
           . "&usage=$usage"
           . "&housenumber=$housenumber";

//echo $targetUrl;

// cURL-Request einrichten
$ch = curl_init($targetUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

$response = curl_exec($ch);

if ($response === false) {
    http_response_code(502);
    echo "Error forwarding request: " . curl_error($ch);
    curl_close($ch);
    exit;
}

$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

// --- successURL NORMALISIEREN ---
// Fall 1: FundraisingBox liefert bereits decodiert -> fängt mit "http" an
// Fall 2: Sie kommt noch encodiert an -> z.B. "https%3A%2F%2Fherzstiftung.de%2F..."
if (preg_match('~^https%3A%2F%2F~i', $successURL) || preg_match('~^http%3A%2F%2F~i', $successURL)) {
    $successURL = urldecode($successURL);
}

// Optionaler Sicherheitscheck: Nur absolute URLs zulassen
if (!preg_match('~^https?://~i', $successURL)) {
    // Hier kannst du alternativ abbrechen oder eine Fallback-URL setzen
    // Zur Not:
    http_response_code(400);
    echo "Invalid successURL";
    exit;
}

header('Location: ' . $successURL, true, 302);
exit;
