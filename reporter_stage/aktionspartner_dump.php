<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_OFF);

function apDumpEnv(string $key, string $default = ''): string
{
    $value = getenv($key);
    return is_string($value) && $value !== '' ? $value : (string)($_ENV[$key] ?? $_SERVER[$key] ?? $default);
}

function apDumpLoadEnv(string $filename): void
{
    if (!is_readable($filename)) return;
    foreach (file($filename, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (str_starts_with($line, 'export ')) $line = substr($line, 7);
        if (!str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) || apDumpEnv($key) !== '') continue;
        if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = substr($value, 1, -1);
        }
        putenv($key . '=' . $value);
    }
}

function apDumpSetting(array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        $value = apDumpEnv($key);
        if ($value !== '') return $value;
    }
    if ($default !== '') return $default;
    throw new RuntimeException('Quell-DB-Konfiguration fehlt: ' . implode(' / ', $keys));
}

function apDumpLog(string $message): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] AP-Sync: ' . $message;
    if (PHP_SAPI === 'cli') fwrite(STDERR, $line . PHP_EOL);
    else error_log($line);
}

function apDumpPost(string $url, string $token, array $payload): array
{
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true))) {
        throw new RuntimeException('Push-Ziel muss HTTPS verwenden.');
    }
    if ($token === '') throw new RuntimeException('RF_API_TOKEN fehlt.');
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (strlen($json) > 12 * 1024 * 1024) throw new RuntimeException('AP-Snapshot ueberschreitet 12 MiB.');
    $curl = curl_init($url);
    if ($curl === false) throw new RuntimeException('HTTP-Request konnte nicht gestartet werden.');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json; charset=utf-8',
            'Authorization: Bearer ' . $token, 'X-RF-Token: ' . $token],
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120,
    ]);
    $body = curl_exec($curl);
    $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $failed = $body === false;
    curl_close($curl);
    $response = is_string($body) ? json_decode($body, true) : null;
    return ['http' => $http ?: 503, 'ok' => !$failed && $http >= 200 && $http < 300
        && is_array($response) && ($response['ok'] ?? false) === true,
        'received' => is_array($response) ? ($response['received'] ?? null) : null];
}

$runId = bin2hex(random_bytes(16));
$db = null;
$count = 0;
$http = 503;
$failed = false;
$description = 'AP-Uebertragung nicht gestartet.';
$statusUrl = '';
$token = '';
try {
    foreach (array_unique(array_filter([
        apDumpEnv('AP_DUMP_ENV_FILE'), __DIR__ . '/.env', dirname(__DIR__) . '/.env',
        '/data/app/vhosts/adapter/_/topics/.env', '/data/app/vhosts/adapter/.env',
    ])) as $filename) apDumpLoadEnv($filename);
    $base = rtrim(apDumpEnv('RF_API_BASE_URL', 'http://app01-live/reporter_stage'), '/');
    $url = apDumpEnv('RF_AKTIONSPARTNER_URL', $base . '/rf_aktionspartner');
    $statusUrl = apDumpEnv('RF_STATUS_URL', $base . '/rf_status');
    $token = trim(apDumpEnv('RF_API_TOKEN'));
    $origin = apDumpEnv('DB_ORIGIN');
    $suffix = $origin !== '' ? '_' . $origin : '';
    $host = apDumpSetting(['DB_HOST_nav', 'DB_HOST_NAV', 'NAV_DB_HOST', 'DB_HOST' . $suffix, 'DB_HOST']);
    $user = apDumpSetting(['DB_USER_nav', 'DB_USER_NAV', 'NAV_DB_USER', 'DB_USER' . $suffix, 'DB_USER']);
    $pass = apDumpSetting(['DB_PASS_nav', 'DB_PASS_NAV', 'NAV_DB_PASS', 'DB_PASS' . $suffix, 'DB_PASS']);
    $name = apDumpSetting(['DB_NAME_nav', 'DB_NAME_NAV', 'NAV_DB_NAME', 'DB_NAME' . $suffix, 'DB_NAME']);
    $port = (int)apDumpSetting(['DB_PORT_nav', 'DB_PORT_NAV', 'NAV_DB_PORT', 'DB_PORT' . $suffix, 'DB_PORT'], '3306');
    apDumpLog('Lauf ' . $runId . ' gestartet.');
    $db = @new mysqli($host, $user, $pass, $name, $port);
    if ($db->connect_errno) throw new RuntimeException('Quellverbindung fehlgeschlagen; MySQL errno ' . $db->connect_errno);
    if (!$db->set_charset('utf8mb4')) throw new RuntimeException('Quellzeichensatz konnte nicht gesetzt werden.');
    $result = $db->query('SELECT * FROM `aktionspartner_adressen` ORDER BY `ID`', MYSQLI_USE_RESULT);
    if (!$result) throw new RuntimeException('AP-SELECT fehlgeschlagen; MySQL errno ' . $db->errno);
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
        if (count($rows) > 10000) throw new RuntimeException('Mehr als 10000 AP-Datensaetze; Snapshot nicht gesendet.');
    }
    $result->free();
    $count = count($rows);
    if ($count === 0) throw new RuntimeException('Leere AP-Quelle; Snapshot nicht gesendet.');
    $response = apDumpPost($url, $token, ['run_id' => $runId, 'source' => 'aktionspartner_dump.php', 'aktionspartner' => $rows]);
    $http = $response['http'];
    if (!$response['ok'] || (int)$response['received'] !== $count) throw new RuntimeException('AP-Push nicht bestaetigt; HTTP ' . $http);
    $description = $count . ' Aktionspartner erfolgreich an /rf_aktionspartner uebertragen.';
    apDumpLog($description . ' Run-ID ' . $runId);
    echo $description . ' Run-ID: ' . $runId . PHP_EOL;
} catch (Throwable $error) {
    $failed = true;
    if ($http < 400) $http = 500;
    $description = 'AP-Sync fehlgeschlagen: ' . $error->getMessage();
    apDumpLog($description);
} finally {
    if ($db instanceof mysqli) $db->close();
    if ($statusUrl !== '') {
        try {
            $status = apDumpPost($statusUrl, $token, ['timestamp' => gmdate(DATE_ATOM),
                'used_endpoint' => '/rf_aktionspartner', 'status' => $http,
                'description' => $description . ' Datensaetze: ' . $count . '.', 'run_id' => $runId]);
            if (!$status['ok']) apDumpLog('Abschlussstatus nicht bestaetigt; HTTP ' . $status['http']);
        } catch (Throwable) {
            apDumpLog('Abschlussstatus konnte nicht gesendet werden.');
        }
    }
}
if ($failed) exit(1);