<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_OFF);

const LANDKREISE_FIELDS = ['BLKR', 'KREIS', 'SITZ', 'B_NR', 'B_NAME', 'UMGEBUNG'];

function landkreiseLog(string $message): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] Landkreise-Dump: ' . $message;
    if (PHP_SAPI === 'cli') fwrite(STDERR, $line . PHP_EOL);
    else error_log($line);
}

function landkreiseEnv(string $key, string $default = ''): string
{
    $value = getenv($key);
    if (is_string($value) && $value !== '') return $value;
    foreach ([($_ENV[$key] ?? null), ($_SERVER[$key] ?? null)] as $candidate) {
        if (is_string($candidate) && $candidate !== '') return $candidate;
    }
    return $default;
}

function landkreiseLoadEnv(string $path): void
{
    if (!is_readable($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (str_starts_with($line, 'export ')) $line = substr($line, 7);
        $separator = strpos($line, '=');
        if ($separator === false) continue;
        $key = trim(substr($line, 0, $separator));
        $value = trim(substr($line, $separator + 1));
        if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) || landkreiseEnv($key) !== '') continue;
        if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"'))
            || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = substr($value, 1, -1);
        }
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}

function landkreiseSetting(array $env, array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        $value = $env[$key] ?? landkreiseEnv($key);
        if ($value !== '') return $value;
    }
    if ($default !== '') return $default;
    throw new RuntimeException('Quell-DB-Konfiguration fehlt: ' . implode(' / ', $keys));
}

function landkreisePostJson(string $url, string $token, array $payload): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('PHP-cURL ist nicht verfügbar.');
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $path = (string)(parse_url($url, PHP_URL_PATH) ?: '/');
    if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true))) {
        throw new RuntimeException('RESTful-Services-URL muss HTTPS verwenden.');
    }
    if ($token === '') throw new RuntimeException('RF_API_TOKEN fehlt.');
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    landkreiseLog('POST ' . $host . $path . ' gestartet; Payload ' . strlen($json) . ' Bytes. Tokenwert wird nicht protokolliert.');
    $curl = curl_init($url);
    if ($curl === false) throw new RuntimeException('RESTful-Request konnte nicht gestartet werden.');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json; charset=utf-8',
            'Authorization: Bearer ' . $token,
            'X-RF-Token: ' . $token,
        ],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 120,
    ]);
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $contentType = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    $error = $body === false ? curl_error($curl) : '';
    $errno = curl_errno($curl);
    curl_close($curl);
    landkreiseLog('POST ' . $host . $path . ' beendet; HTTP ' . ($status ?: 'keine Antwort')
        . '; Content-Type ' . ($contentType !== '' ? $contentType : 'unbekannt')
        . ($errno !== 0 ? '; cURL ' . $errno . ': ' . $error : '')
        . '; Antwort ' . strlen(is_string($body) ? $body : '') . ' Bytes.');
    return [
        'status' => $status ?: 503,
        'content_type' => $contentType,
        'error' => $error,
        'curl_errno' => $errno,
        'body' => is_string($body) ? $body : '',
    ];
}

$runId = bin2hex(random_bytes(16));
$landkreiseUrl = landkreiseEnv('RF_LANDKREISE_URL', 'http://app01-live/reporter_stage/rf_landkreise');
$statusUrl = landkreiseEnv('RF_STATUS_URL', 'http://app01-live/reporter_stage/rf_status');
$apiToken = trim(landkreiseEnv('RF_API_TOKEN'));
$httpStatus = 503;
$description = 'Landkreis-Übertragung wurde nicht gestartet.';
$count = 0;
$db = null;
$errorMessage = null;

try {
    landkreiseLog('Lauf gestartet; Run-ID ' . $runId . '.');
    $envFile = landkreiseEnv('LANDKREISE_DUMP_ENV_FILE');
    $envCandidates = array_filter([
        $envFile,
        __DIR__ . '/.env',
        __DIR__ . '/../.env',
        '/data/app/vhosts/adapter/_/topics/.env',
        '/data/app/vhosts/adapter/.env',
    ]);
    foreach (array_unique($envCandidates) as $candidate) {
        if (is_readable($candidate)) {
            landkreiseLoadEnv($candidate);
            landkreiseLog('Konfiguration aus lesbarer Env-Datei geladen: ' . $candidate);
        }
    }

    $env = [];
    $origin = landkreiseEnv('DB_ORIGIN');
    $originSuffix = $origin !== '' ? '_' . $origin : '';
    $dbHost = landkreiseSetting($env, ['DB_HOST_nav', 'DB_HOST_NAV', 'NAV_DB_HOST', 'DB_HOST' . $originSuffix, 'DB_HOST']);
    $dbUser = landkreiseSetting($env, ['DB_USER_nav', 'DB_USER_NAV', 'NAV_DB_USER', 'DB_USER' . $originSuffix, 'DB_USER']);
    $dbPass = landkreiseSetting($env, ['DB_PASS_nav', 'DB_PASS_NAV', 'NAV_DB_PASS', 'DB_PASS' . $originSuffix, 'DB_PASS']);
    $dbName = landkreiseSetting($env, ['DB_NAME_nav', 'DB_NAME_NAV', 'NAV_DB_NAME', 'DB_NAME' . $originSuffix, 'DB_NAME']);
    $dbPort = (int)landkreiseSetting($env, ['DB_PORT_nav', 'DB_PORT_NAV', 'NAV_DB_PORT', 'DB_PORT' . $originSuffix, 'DB_PORT'], '3306');
    $apiToken = trim(landkreiseEnv('RF_API_TOKEN'));
    $landkreiseUrl = landkreiseEnv('RF_LANDKREISE_URL', 'http://app01-live/reporter_stage/rf_landkreise');
    $statusUrl = landkreiseEnv('RF_STATUS_URL', 'http://app01-live/reporter_stage/rf_status');

    landkreiseLog('DB-Konfiguration vollständig; Quellziel und REST-Host ermittelt. Zugangsdaten bleiben verborgen.');
    if ($apiToken === '') landkreiseLog('WARNUNG: RF_API_TOKEN ist leer.');
    if ($landkreiseUrl === '') landkreiseLog('WARNUNG: Landkreis-Endpoint-URL ist leer.');
    if ($statusUrl === '') landkreiseLog('WARNUNG: Status-Endpoint-URL ist leer.');

    $db = @new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    if ($db->connect_errno) {
        landkreiseLog('DB-Verbindung fehlgeschlagen; MySQL errno=' . $db->connect_errno . ', SQLSTATE=' . $db->sqlstate . '.');
        throw new RuntimeException('Verbindung zur HostEurope-Quelldatenbank fehlgeschlagen (MySQL errno ' . $db->connect_errno . ', SQLSTATE ' . $db->sqlstate . ').');
    }
    landkreiseLog('HostEurope-DB-Verbindung erfolgreich.');
    if (!$db->set_charset('utf8mb4')) throw new RuntimeException('Zeichensatz utf8mb4 konnte nicht gesetzt werden (MySQL errno ' . $db->errno . ', SQLSTATE ' . $db->sqlstate . ').');
    landkreiseLog('Zeichensatz utf8mb4 gesetzt; starte SELECT HostEurope-Tabelle Landkreise.');

    $columns = implode(', ', array_map(static fn(string $field): string => '`' . $field . '`', LANDKREISE_FIELDS));
    $order = '`BLKR`, `KREIS`, `SITZ`, `B_NR`, `B_NAME`, `UMGEBUNG`';
    $result = $db->query('SELECT ' . $columns . ' FROM `Landkreise` ORDER BY ' . $order, MYSQLI_USE_RESULT);
    if (!$result) throw new RuntimeException('Lesen der HostEurope-Quelltabelle Landkreise fehlgeschlagen (MySQL errno ' . $db->errno . ', SQLSTATE ' . $db->sqlstate . '): ' . $db->error);

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $record = [];
        foreach (LANDKREISE_FIELDS as $field) $record[$field] = (string)($row[$field] ?? '');
        if (trim($record['BLKR']) === '') throw new RuntimeException('Quelltabelle enthält einen Datensatz ohne BLKR.');
        $rows[] = $record;
        if (count($rows) % 1000 === 0) landkreiseLog(count($rows) . ' Quellzeilen gelesen.');
    }
    $result->free();
    $count = count($rows);
    landkreiseLog('SELECT abgeschlossen; ' . $count . ' Landkreise geladen.');
    if ($count < 1) throw new RuntimeException('HostEurope-Quelltabelle Landkreise ist leer; Snapshot wird nicht gesendet.');

    $token = $apiToken;
    $push = landkreisePostJson($landkreiseUrl, $token, [
        'run_id' => $runId,
        'source' => 'landkreise_dump.php',
        'landkreise' => $rows,
    ]);
    $httpStatus = $push['status'];
    $response = json_decode($push['body'], true);
    if ($push['error'] !== '' || $httpStatus < 200 || $httpStatus >= 300 || !is_array($response) || ($response['ok'] ?? false) !== true) {
        $bodyDetail = trim(preg_replace('/\s+/', ' ', strip_tags($push['body'])) ?? '');
        if ($bodyDetail === '') $bodyDetail = '[leerer Response-Body]';
        landkreiseLog('REST-Fehlerdetails: HTTP ' . $httpStatus . '; cURL errno '
            . (int)($push['curl_errno'] ?? 0) . '; Body: ' . mb_substr($bodyDetail, 0, 1000));
        $reason = $push['error'] !== ''
            ? $push['error']
            : ($response['error'] ?? ('HTTP ' . $httpStatus
                . ($push['content_type'] !== '' ? ' (' . $push['content_type'] . ')' : '')
                . ($bodyDetail !== '' ? ': ' . mb_substr($bodyDetail, 0, 500) : '')));
        throw new RuntimeException('Landkreis-Push fehlgeschlagen: ' . mb_substr((string)$reason, 0, 700));
    }

    $runId = (string)($response['run_id'] ?? $runId);
    $description = $count . ' Landkreise erfolgreich an /rf_landkreise übertragen.';
    landkreiseLog($description . ' Adapter-Run-ID ' . $runId . '.');
    echo $description . ' Run-ID: ' . $runId . PHP_EOL;
} catch (Throwable $error) {
    if ($httpStatus < 400) $httpStatus = 500;
    $description = 'Landkreis-Sync fehlgeschlagen: ' . mb_substr($error->getMessage(), 0, 700);
    $errorMessage = $description;
    landkreiseLog('FEHLER: ' . $description);
} finally {
    if ($db instanceof mysqli) $db->close();
    try {
        landkreiseLog('Sende Abschlussstatus an /rf_status; gemeldeter Endpoint-Status ' . $httpStatus . '.');
        $status = landkreisePostJson($statusUrl, $apiToken, [
            'timestamp' => gmdate(DATE_ATOM),
            'used_endpoint' => '/rf_landkreise',
            'status' => $httpStatus >= 100 && $httpStatus <= 599 ? $httpStatus : 500,
            'description' => $description . ' Datensätze: ' . $count . '.',
            'run_id' => $runId,
        ]);
        if ($status['error'] !== '' || $status['status'] < 200 || $status['status'] >= 300) {
            landkreiseLog('Statusmeldung fehlgeschlagen; HTTP ' . $status['status'] . '; cURL errno '
                . (int)($status['curl_errno'] ?? 0) . '; ' . ($status['error'] !== '' ? $status['error'] : mb_substr(strip_tags($status['body']), 0, 500)));
        }
    } catch (Throwable $statusError) {
        landkreiseLog('Statusmeldung fehlgeschlagen: ' . $statusError->getMessage());
    }
}

if ($errorMessage !== null) exit(1);