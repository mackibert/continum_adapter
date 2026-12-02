<?php
declare(strict_types=1);

// --------------------------------------------------
// Konfiguration
// --------------------------------------------------
$csvFile = __DIR__ . '/newsletter.csv';
$txLog   = __DIR__ . '/transactions.log';
$baseUrl = 'https://adapter.herzstiftung.de/epi/esc.php';

header('Content-Type: application/json; charset=utf-8');

// --------------------------------------------------
// Body lesen (JSON) + Fallback (Form-POST)
// --------------------------------------------------
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data) || empty($data)) {
  // Fallback, falls doch form-urlencoded/multipart kommt
  $data = $_POST;
}

// Felder lesen. Drupal sendet firstname/lastname, ältere Clients ggf.
// first_name/last_name.
$email      = trim((string)($data['email'] ?? ''));
$firstname  = trim((string)($data['firstname'] ?? $data['first_name'] ?? ''));
$lastname   = trim((string)($data['lastname'] ?? $data['last_name'] ?? ''));
$salutation = trim((string)($data['salutation'] ?? ''));

// Optional: created/mode, falls vorhanden
$created = isset($data['created']) && is_numeric($data['created']) ? (string)(int)$data['created'] : (string)time();
$mode    = isset($data['mode']) && (int)$data['mode'] === 1 ? 1 : 0;

/*
declare(strict_types=1);

// --------------------------------------------------
// Konfiguration
// --------------------------------------------------
$csvFile = __DIR__ . '/newsletter.csv';
$txLog   = __DIR__ . '/transactions.log';
$baseUrl = 'https://adapter.herzstiftung.de/epi/esc.php';

header('Content-Type: application/json; charset=utf-8');

// ==================================================
// DEBUG: Eingehende Request-Daten vollständig loggen
// ==================================================


$raw = file_get_contents('php://input');
$data = json_decode($raw, true) ?? [];

$email      = $data['email'] ?? '';
$firstname  = $data['first_name'] ?? '';
$lastname   = $data['last_name'] ?? '';
$salutation = $data['salutation'] ?? '';


$debugFile = __DIR__ . '/request_debug.log';

$debugData = [
    'timestamp'      => date('c'),
    'method'         => $_SERVER['REQUEST_METHOD'] ?? null,
    'content_type'   => $_SERVER['CONTENT_TYPE'] ?? null,
    'query_string'   => $_SERVER['QUERY_STRING'] ?? null,
    'get'            => $_GET,
    'post'           => $_POST,
    'files'          => $_FILES,
    'headers'        => function_exists('getallheaders') ? getallheaders() : [],
    'raw_body'       => file_get_contents('php://input'),
    'server_subset'  => [
        'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? null,
        'HTTP_USER_AGENT' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        'HTTP_REFERER' => $_SERVER['HTTP_REFERER'] ?? null,
    ]
];

// Schön formatiert schreiben
file_put_contents(
    $debugFile,
    json_encode($debugData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
    FILE_APPEND | LOCK_EX
);

*/

// Sammelstatus (nur intern)
$internalStatus = [
    'csv_written' => false,
    'forwarded'   => false,
    'errors'      => []
];

// Validierung nur intern
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $internalStatus['errors'][] = 'Invalid or missing email';
}
//if ($firstname === '' || $lastname === '' || $salutation === '') {
//    $internalStatus['errors'][] = 'Missing name/salutation';
//}
if ($created === '' || !ctype_digit($created)) {
    $internalStatus['errors'][] = 'Invalid created timestamp';
}

// --------------------------------------------------
// 1) CSV schreiben (best effort)
// --------------------------------------------------
if (empty($internalStatus['errors'])) {

    $csvHeader = ['created', 'email', 'firstname', 'lastname', 'salutation', 'received_at'];
    $csvRow = [
        (int)$created,
        $email,
        $firstname,
        $lastname,
        $salutation,
        date('c')
    ];

    $isNewFile = !file_exists($csvFile) || filesize($csvFile) === 0;

    if ($fh = @fopen($csvFile, 'ab')) {
        if (flock($fh, LOCK_EX)) {
            if ($isNewFile) {
                fputcsv($fh, $csvHeader, ';');
            }
            fputcsv($fh, $csvRow, ';');
            flock($fh, LOCK_UN);
            $internalStatus['csv_written'] = true;
        } else {
            $internalStatus['errors'][] = 'CSV lock failed';
        }
        fclose($fh);
    } else {
        $internalStatus['errors'][] = 'CSV open failed';
    }
}

// --------------------------------------------------
// 2) Weiterleitung (best effort)
// --------------------------------------------------
$targetUrl = $baseUrl . '?' . http_build_query([
    'ernie'       => $email,
    'ernie_sal'   => $salutation,
    'ernie_first' => $firstname,
    'ernie_last'  => $lastname,
    'bert'        => $mode,
    'show'        => 'KHS',
], '', '&', PHP_QUERY_RFC3986);

$httpCode   = null;
$curlErrNo  = null;
$curlErrMsg = null;

if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $targetUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'ObjectixNewsletterForwarder/1.0'
    ]);

    $response = curl_exec($ch);
    $curlErrNo = curl_errno($ch);
    $curlErrMsg = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlErrNo === 0 && $httpCode >= 200 && $httpCode < 400) {
        $internalStatus['forwarded'] = true;
    } else {
        $internalStatus['errors'][] = 'Forwarding failed';
    }
}

// --------------------------------------------------
// 3) transactions.log
// --------------------------------------------------
$txEntry = [
    'ts'         => date('c'),
    'ernie'      => $email,
    'url'        => $targetUrl,
    'http_code'  => $httpCode,
    'curl_errno' => $curlErrNo,
    'curl_error' => $curlErrMsg,
    'csv_written' => $internalStatus['csv_written'],
    'forwarded'   => $internalStatus['forwarded'],
    'errors'      => $internalStatus['errors']
];

file_put_contents(
    $txLog,
    json_encode($txEntry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL,
    FILE_APPEND | LOCK_EX
);

http_response_code($internalStatus['forwarded'] ? 200 : 502);
echo json_encode([
    'status'        => $internalStatus['forwarded'] ? 'ok' : 'error',
    'csv_written'  => $internalStatus['csv_written'],
    'forwarded'    => $internalStatus['forwarded'],
    'errors'       => $internalStatus['errors']
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
