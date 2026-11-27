<?php
// Zugangsdaten

$env = 'lokal'; 
//$env = 'live';
$email = 'schramm@objectix.de';

echo "\n\n*********" . $env . "************\n";
if ($env=="lokal") {
	$password = '1303';
	$port = "8083";
} else {	
	$password='MackiBert1!';
	$port = '8081';
}
// Endpoint URL
$url = 'http://adapter.herzstiftung.de:' . $port . '/users/login';

// POST-Daten als JSON
$data = json_encode([
    'email' => $email,
    'password' => $password
]);

// cURL-Session initialisieren
$ch = curl_init($url);

// cURL-Optionen setzen
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json'
]);
curl_setopt($ch, CURLOPT_POSTFIELDS, $data);

// Request ausführen
$response = curl_exec($ch);

// Fehler prüfen
if ($response === false) {
    die('cURL-Fehler: ' . curl_error($ch));
}

// Verbindung schließen
curl_close($ch);

// Antwort dekodieren
$result = json_decode($response, true);

// Prüfen, ob Token vorhanden ist
if (!isset($result['token'])) {
    echo "Login fehlgeschlagen. Antwort:\n";
    print_r($result);
    exit;
}

$token = $result['token'];

$dateiname = "token.txt";
//$inhalt = "Dieser Text wird in die Datei geschrieben.";

// Schreibe den Inhalt in die Datei
if (file_put_contents($dateiname, $token) !== false) {
    echo "Der Text wurde erfolgreich in die Datei geschrieben.";
} else {
    echo "Fehler beim Schreiben in die Datei.";
}

echo "Login erfolgreich!\n";
echo "Token:\n$token\n\n";

// JWT zerlegen
$parts = explode('.', $token);
if (count($parts) !== 3) {
    die("Ungültiger JWT-Token.\n");
}

list($headerB64, $payloadB64, $signatureB64) = $parts;

// Base64URL-Dekodierung
function base64url_decode($data) {
    $remainder = strlen($data) % 4;
    if ($remainder) {
        $padlen = 4 - $remainder;
        $data .= str_repeat('=', $padlen);
    }
    return base64_decode(strtr($data, '-_', '+/'));
}

// Header und Payload dekodieren
$header = json_decode(base64url_decode($headerB64), true);
$payload = json_decode(base64url_decode($payloadB64), true);

echo "JWT Header:\n";
print_r($header);

echo "\nJWT Payload:\n";
print_r($payload);

// Wichtige Felder extrahieren
echo "\nWichtige Felder:\n";
if (isset($payload['sub'])) {
    echo "Subject (sub): " . $payload['sub'] . "\n";
}
if (isset($payload['iat'])) {
    echo "Issued At (iat): " . date('Y-m-d H:i:s', $payload['iat']) . "\n";
}
if (isset($payload['exp'])) {
    echo "Expires (exp): " . date('Y-m-d H:i:s', $payload['exp']) . "\n";
}
if (isset($payload['roles'])) {
    echo "Roles: " . implode(', ', $payload['roles']) . "\n";
}
if (isset($payload['username'])) {
    echo "Username: " . $payload['username'] . "\n";
}
if (isset($payload['email'])) {
    echo "Email: " . $payload['email'] . "\n";
}
?>
