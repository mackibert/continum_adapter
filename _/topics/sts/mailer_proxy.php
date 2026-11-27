<?php
declare(strict_types=1);
/**
 * mail-proxy.php
 *
 * Proxy für send.php – nimmt Requests entgegen und leitet sie
 * an den Mailservice-Endpunkt weiter.
 *
 * Erwartet POST (form-data oder JSON):
 *   Variante 1 (Template):
 *     - template, to, subject, placeholders (JSON-Objekt)
 *
 *   Variante 2 (Raw-Content, abwärtskompatibel):
 *     - address, subject, content
 *     → wird intern auf template=raw + placeholders={CONTENT: ...} gemappt
 *
 * Benötigt: SEND_API_URL und SEND_API_KEY in cred.php oder als Konstanten.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors', '0');
error_reporting(E_ALL);

// ---- CORS ----
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Max-Age: 86400');
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    }
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }
    http_response_code(204);
    exit;
}

// ---- Konfiguration ----
require_once '/data/app/credentials/cred.php';

// Diese Werte in cred.php definieren oder hier anpassen:
// $send_api_url = 'https://dein-server.de/mailservice/send.php';
// $send_api_key = 'dein-api-key';

if (empty($send_api_url) || empty($send_api_key)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'proxy_not_configured']);
    exit;
}

// ---- Input lesen (form-data ODER JSON) ----
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

if (str_contains($contentType, 'application/json')) {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
} else {
    $input = $_POST;
}

// ---- Payload für send.php aufbauen ----
$payload = [];

if (!empty($input['template'])) {
    // Variante 1: Template-Modus – direkt durchreichen
    $payload = [
        'template'     => trim((string)$input['template']),
        'to'           => trim((string)($input['to'] ?? '')),
        'subject'      => trim((string)($input['subject'] ?? '')),
        'placeholders' => $input['placeholders'] ?? [],
    ];
} elseif (!empty($input['address']) || !empty($input['content'])) {
    // Variante 2: Legacy/Raw-Modus – Content direkt übergeben
    // Setzt voraus, dass template_raw.html existiert mit {{CONTENT}}
    $payload = [
        'template'     => 'raw',
        'to'           => trim((string)($input['address'] ?? '')),
        'subject'      => trim((string)($input['subject'] ?? '')),
        'placeholders' => [
            'CONTENT' => (string)($input['content'] ?? ''),
        ],
    ];
} else {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'no_data_provided']);
    exit;
}

// Pflichtfelder prüfen
if ($payload['to'] === '' || $payload['subject'] === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'missing_fields', 'detail' => 'to und subject sind Pflicht']);
    exit;
}

// ---- Request an send.php senden ----
$jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);

$ch = curl_init($send_api_url);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $jsonPayload,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json; charset=utf-8',
        'X-API-Key: ' . $send_api_key,
    ],
]);

$response   = curl_exec($ch);
$httpCode   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError  = curl_error($ch);
curl_close($ch);

if ($response === false) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'upstream_unreachable', 'detail' => $curlError]);
    exit;
}

// ---- Antwort von send.php durchreichen ----
$decoded = json_decode($response, true);

http_response_code($httpCode);

if ($httpCode === 200 && isset($decoded['success'])) {
    // Antwort im bisherigen Format des Proxys zurückgeben
    echo json_encode([
        'ok' => true,
        'id' => $decoded['id'] ?? null,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} else {
    // Fehler von send.php weiterleiten
    echo json_encode([
        'ok'            => false,
        'error'         => $decoded['error'] ?? 'upstream_error',
        'upstream_code' => $httpCode,
        'detail'        => $decoded,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
