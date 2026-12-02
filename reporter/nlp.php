<?php
declare(strict_types=1);

// --------------------------------------------------
// CORS / Preflight
// --------------------------------------------------
$allowedOrigins = [
    'https://herzstiftung.de',
    'https://www.herzstiftung.de',
    'https://adapter.herzstiftung.de',
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --------------------------------------------------
// Konfiguration
// --------------------------------------------------
$csvFile = __DIR__ . '/newsletter.csv';
$txLog   = __DIR__ . '/transactions.log';
$baseUrl = 'https://adapter.herzstiftung.de/epi/esc.php';

// --------------------------------------------------
// .env laden
// --------------------------------------------------
$nlpEnv = [];
$envFile = '/data/app/vhosts/adapter/.env';
if (is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $nlpEnv[trim($k)] = trim($v, " \t\"'");
    }
}

$dbDsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
    $nlpEnv['DB_HOST_continum_stage'] ?? 'localhost',
    $nlpEnv['DB_PORT_continum_stage'] ?? '3306',
    $nlpEnv['DB_NAME_continum_stage'] ?? ''
);
$dbUser = $nlpEnv['DB_USER_continum_stage'] ?? '';
$dbPass = $nlpEnv['DB_PASS_continum_stage'] ?? '';

// --------------------------------------------------
// Eingaben aus Query, Form-POST und JSON zusammenführen
// --------------------------------------------------
$raw = file_get_contents('php://input') ?: '';
$jsonData = json_decode($raw, true);

if (!is_array($jsonData)) {
    $jsonData = [];
}

$data = array_replace($_GET, $_POST, $jsonData);

$email = trim((string)($data['email'] ?? $data['ernie'] ?? ''));
$firstname = trim((string)($data['firstname'] ?? $data['first_name'] ?? $data['ernie_first'] ?? ''));
$lastname = trim((string)($data['lastname'] ?? $data['last_name'] ?? $data['ernie_last'] ?? ''));
$salutation = trim((string)($data['salutation'] ?? $data['ernie_sal'] ?? ''));
$created = isset($data['created']) && is_numeric($data['created']) ? (string)(int)$data['created'] : (string)time();
$modeValue = $data['mode'] ?? $data['bert'] ?? 0;
$mode = (int)$modeValue === 1 ? 1 : 0;
$action = strtolower(trim((string)($data['action'] ?? 'subscribe')));
$debugEnabled = ($_GET['debug'] ?? '') === '1';

// Der Status-Endpunkt darf keine Anmelde-Nebenwirkungen auslösen.
if ($action === 'status') {
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(422);
        echo json_encode([
            'ok' => false,
            'status' => 'invalid',
            'email' => $email,
            'error' => 'Invalid or missing email',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $statusUrl = trim((string)($nlpEnv['OPTIMIZELY_STATUS_URL'] ?? ''));
    if ($statusUrl === '') {
        http_response_code(503);
        echo json_encode([
            'ok' => false,
            'status' => 'unavailable',
            'email' => $email,
            'error' => 'OPTIMIZELY_STATUS_URL is not configured',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $separator = str_contains($statusUrl, '?') ? '&' : '?';
    $statusRequestUrl = $statusUrl . $separator . http_build_query([
        'email' => $email,
        'action' => 'status',
    ], '', '&', PHP_QUERY_RFC3986);

    $statusCurl = curl_init($statusRequestUrl);
    curl_setopt_array($statusCurl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'ObjectixNewsletterStatus/1.0',
    ]);
    $statusRaw = curl_exec($statusCurl);
    $statusErr = curl_error($statusCurl);
    $statusHttp = (int)curl_getinfo($statusCurl, CURLINFO_HTTP_CODE);
    curl_close($statusCurl);

    if ($statusErr !== '') {
        http_response_code(502);
        echo json_encode([
            'ok' => false,
            'status' => 'unavailable',
            'email' => $email,
            'error' => 'Optimizely status request failed: ' . $statusErr,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $statusPayload = json_decode((string)$statusRaw, true);
    if ($statusHttp < 200 || $statusHttp >= 300 || !is_array($statusPayload)) {
        http_response_code(502);
        echo json_encode([
            'ok' => false,
            'status' => 'unavailable',
            'email' => $email,
            'http_code' => $statusHttp,
            'error' => 'Optimizely returned an invalid status response',
            'raw' => mb_substr(trim((string)$statusRaw), 0, 500),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $normalizedStatus = $statusPayload['status']
        ?? $statusPayload['subscription_status']
        ?? $statusPayload['state']
        ?? 'unknown';
    echo json_encode([
        'ok' => true,
        'email' => $email,
        'status' => $normalizedStatus,
        'data' => $statusPayload,
        'message' => $statusPayload['message'] ?? null,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$internalStatus = [
    'csv_written' => false,
    'forwarded' => false,
    'db_saved' => false,
    'errors' => [],
];

// --------------------------------------------------
// Debug-Log
// --------------------------------------------------
if ($debugEnabled) {
    file_put_contents(
        __DIR__ . '/request_debug.log',
        json_encode([
            'ts' => date('c'),
            'method' => $_SERVER['REQUEST_METHOD'] ?? null,
            'origin' => $origin ?: null,
            'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
            'parsed_data_keys' => array_keys($data),
            'fields' => compact('email', 'firstname', 'lastname', 'salutation', 'created', 'mode'),
            'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL . '---' . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

// --------------------------------------------------
// Validierung
// --------------------------------------------------
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $internalStatus['errors'][] = 'Invalid or missing email';
}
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
        date('c'),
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
$forwardData = [
    'ernie' => $email,
    'ernie_sal' => $salutation,
    'ernie_first' => $firstname,
    'ernie_last' => $lastname,
    'bert' => $mode,
    'show' => 'DHS',
];
$targetUrl = $baseUrl . '?' . http_build_query($forwardData, '', '&', PHP_QUERY_RFC3986);

$httpCode = null;
$curlErrNo = null;
$curlErrMsg = null;
$response = null;

if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $targetUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'ObjectixNewsletterForwarder/1.0',
    ]);

    $response = curl_exec($ch);
    $curlErrNo = curl_errno($ch);
    $curlErrMsg = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlErrNo === 0 && $httpCode >= 200 && $httpCode < 400) {
        $internalStatus['forwarded'] = true;
    } else {
        $internalStatus['errors'][] = sprintf(
            'Forwarding failed: HTTP %s, cURL %s%s',
            $httpCode !== null ? (string)$httpCode : 'none',
            $curlErrNo !== null ? (string)$curlErrNo : 'none',
            $curlErrMsg !== null && $curlErrMsg !== '' ? ' (' . $curlErrMsg . ')' : ''
        );
    }
}

// --------------------------------------------------
// 3) newsletter-Tabelle: Anfrage hinterlegen (best effort)
// --------------------------------------------------
if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && $dbUser !== '' && $nlpEnv !== []) {
    try {
        $pdo = new PDO($dbDsn, $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $curlSummary = $httpCode !== null
            ? sprintf('HTTP %d | %s', $httpCode, mb_substr(trim((string)$response), 0, 300))
            : 'kein cURL-Aufruf';
        $message = 'Newsletter angefordert | ' . $curlSummary;

        $stmt = $pdo->prepare(
            "INSERT INTO newsletter (firstname, lastname, email, `remove`, company, message, timestamp)
             VALUES (:firstname, :lastname, :email, '', '-', :message, NOW())"
        );
        $stmt->execute([
            ':firstname' => $firstname !== '' ? $firstname : '-',
            ':lastname' => $lastname !== '' ? $lastname : '-',
            ':email' => $email,
            ':message' => $message,
        ]);
        $internalStatus['db_saved'] = true;
    } catch (Throwable $ex) {
        $internalStatus['errors'][] = 'DB: ' . $ex->getMessage();
    }
}

// --------------------------------------------------
// 4) transactions.log
// --------------------------------------------------
$txEntry = [
    'ts' => date('c'),
    'request' => [
        'method' => $_SERVER['REQUEST_METHOD'] ?? null,
        'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
        'content_length' => isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : strlen($raw),
        'raw_body_length' => strlen($raw),
        'query' => $_GET,
        'post' => $_POST,
        'json' => $jsonData,
    ],
    'received' => $data,
    'normalized' => compact('email', 'firstname', 'lastname', 'salutation', 'created', 'mode'),
    'sent' => $forwardData,
    'url' => $targetUrl,
    'http_code' => $httpCode,
    'curl_errno' => $curlErrNo,
    'curl_error' => $curlErrMsg,
    'csv_written' => $internalStatus['csv_written'],
    'forwarded' => $internalStatus['forwarded'],
    'db_saved' => $internalStatus['db_saved'],
    'errors' => $internalStatus['errors'],
];

$txJson = json_encode($txEntry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($txJson === false) {
    $txJson = json_encode([
        'ts' => date('c'),
        'errors' => ['Transaction log JSON encoding failed: ' . json_last_error_msg()],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

file_put_contents(
    $txLog,
    $txJson . PHP_EOL,
    FILE_APPEND | LOCK_EX
);
error_log('[newsletter] ' . $txJson);

// --------------------------------------------------
// Antwort
// --------------------------------------------------
http_response_code(200);
echo json_encode([
    'status' => $internalStatus['forwarded'] ? 'ok' : 'accepted_with_errors',
    'csv_written' => $internalStatus['csv_written'],
    'forwarded' => $internalStatus['forwarded'],
    'db_saved' => $internalStatus['db_saved'],
    'errors' => $internalStatus['errors'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
