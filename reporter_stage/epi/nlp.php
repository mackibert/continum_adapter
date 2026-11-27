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
// Body lesen (JSON) + Fallback (Form-POST)
// --------------------------------------------------
$raw = file_get_contents('php://input') ?: '';
$data = json_decode($raw, true);

if (!is_array($data) || empty($data)) {
    $data = $_POST;
}

$email = trim((string)($data['email'] ?? ''));
$firstname = trim((string)($data['firstname'] ?? $data['first_name'] ?? ''));
$lastname = trim((string)($data['lastname'] ?? $data['last_name'] ?? ''));
$salutation = trim((string)($data['salutation'] ?? ''));
$created = isset($data['created']) && is_numeric($data['created']) ? (string)(int)$data['created'] : (string)time();
$mode = isset($data['mode']) && (int)$data['mode'] === 1 ? 1 : 0;

$internalStatus = [
    'csv_written' => false,
    'forwarded' => false,
    'db_saved' => false,
    'errors' => [],
];

// --------------------------------------------------
// Debug-Log
// --------------------------------------------------
file_put_contents(
    __DIR__ . '/request_debug.log',
    json_encode([
        'ts' => date('c'),
        'method' => $_SERVER['REQUEST_METHOD'] ?? null,
        'origin' => $origin ?: null,
        'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
        'raw_body' => $raw,
        'parsed_data' => $data,
        'fields' => compact('email', 'firstname', 'lastname', 'salutation', 'created', 'mode'),
        'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? null,
        'headers' => function_exists('getallheaders') ? getallheaders() : [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL . '---' . PHP_EOL,
    FILE_APPEND | LOCK_EX
);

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
$targetUrl = $baseUrl . '?' . http_build_query([
    'ernie' => $email,
    'ernie_sal' => $salutation,
    'ernie_first' => $firstname,
    'ernie_last' => $lastname,
    'bert' => $mode,
    'show' => 'DHS',
], '', '&', PHP_QUERY_RFC3986);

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
    'ernie' => $email,
    'url' => $targetUrl,
    'http_code' => $httpCode,
    'curl_errno' => $curlErrNo,
    'curl_error' => $curlErrMsg,
    'csv_written' => $internalStatus['csv_written'],
    'forwarded' => $internalStatus['forwarded'],
    'db_saved' => $internalStatus['db_saved'],
    'errors' => $internalStatus['errors'],
];

file_put_contents(
    $txLog,
    json_encode($txEntry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL,
    FILE_APPEND | LOCK_EX
);

// --------------------------------------------------
// Antwort
// --------------------------------------------------
http_response_code(200);
echo json_encode([
    'status' => empty($internalStatus['errors']) ? 'ok' : 'accepted_with_errors',
    'csv_written' => $internalStatus['csv_written'],
    'forwarded' => $internalStatus['forwarded'],
    'db_saved' => $internalStatus['db_saved'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
