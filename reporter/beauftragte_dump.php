<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_OFF);

function baDumpEnv(string $key, string $default = ''): string
{
    $value = getenv($key);
    return is_string($value) && $value !== '' ? $value : (string)($_ENV[$key] ?? $_SERVER[$key] ?? $default);
}

function baDumpLoadEnv(string $filename): void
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
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) || baDumpEnv($key) !== '') continue;
        if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = substr($value, 1, -1);
        }
        putenv($key . '=' . $value);
    }
}

function baDumpDebug(string $message): void
{
    if (in_array(strtolower(baDumpEnv('BA_DUMP_DEBUG', '1')), ['0', 'false', 'off', 'no'], true)) return;
    baDumpLog('DEBUG: ' . $message);
}

function baDumpSetting(array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        $value = baDumpEnv($key);
        if ($value !== '') return $value;
    }
    if ($default !== '') return $default;
    throw new RuntimeException('Quell-DB-Konfiguration fehlt: ' . implode(' / ', $keys));
}

function baDumpLog(string $message): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] BA-Sync: ' . $message;
    $logFile = baDumpEnv('BA_DUMP_LOG_FILE', __DIR__ . '/beauftragte_dump.log');
    if (!str_starts_with($logFile, '/')) $logFile = __DIR__ . '/' . $logFile;
    $handle = @fopen($logFile, 'ab');
    $logged = false;
    if ($handle !== false) {
        try {
            if (flock($handle, LOCK_EX)) {
                $logged = fwrite($handle, $line . PHP_EOL) === strlen($line . PHP_EOL)
                    && fflush($handle);
                flock($handle, LOCK_UN);
                @chmod($logFile, 0600);
            }
        } finally {
            fclose($handle);
        }
    }
    if (!$logged) {
        error_log('BA-Sync: lokales Log konnte nicht geschrieben werden: ' . $logFile);
    }
    if (PHP_SAPI === 'cli') fwrite(STDERR, $line . PHP_EOL);
    else error_log($line);
}

function baDumpPost(string $url, string $token, array $payload): array
{
    $started = microtime(true);
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true)))) {
        throw new RuntimeException('Push-Ziel muss HTTPS verwenden.');
    }
    if (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
        throw new RuntimeException('Zugangsdaten in Ziel-URLs sind nicht erlaubt.');
    }
    if ($token === '' || str_contains($token, "\r") || str_contains($token, "\n")) {
        throw new RuntimeException('RF_API_TOKEN fehlt oder ist ungueltig.');
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (strlen($json) > 12 * 1024 * 1024) throw new RuntimeException('BA-Snapshot ueberschreitet 12 MiB.');
    baDumpDebug('POST Ziel=' . $host . (string)parse_url($url, PHP_URL_PATH)
        . '; Bytes=' . strlen($json) . '; HTTPS=' . ($scheme === 'https' ? 'ja' : 'lokaler HTTP-Test') . '.');
    $curl = curl_init($url);
    if ($curl === false) throw new RuntimeException('HTTP-Request konnte nicht gestartet werden.');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json; charset=utf-8',
            'Authorization: Bearer ' . $token, 'X-RF-Token: ' . $token],
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $body = curl_exec($curl);
    $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlErrno = curl_errno($curl);
    $contentType = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    $failed = $body === false;
    curl_close($curl);
    $response = is_string($body) ? json_decode($body, true) : null;
    $ok = !$failed && $http >= 200 && $http < 300
        && is_array($response) && ($response['ok'] ?? false) === true;
    baDumpDebug('POST Antwort HTTP=' . $http . '; cURL errno=' . $curlErrno . '; Content-Type='
        . ($contentType !== '' ? $contentType : 'unbekannt') . '; Antwortbytes='
        . (is_string($body) ? strlen($body) : 0) . '; JSON=' . (is_array($response) ? 'gueltig' : 'ungueltig')
        . '; ok=' . ($ok ? 'true' : 'false') . '; bestaetigt='
        . (is_array($response) && isset($response['received']) ? (string)$response['received'] : 'unbekannt')
        . '; Dauer=' . number_format(microtime(true) - $started, 3, '.', '') . ' s.');
    if ($failed || !$ok) {
        baDumpDebug('POST nicht bestaetigt; Fehlerklasse=' . ($failed ? 'Transportfehler' : 'HTTP/API-Antwort') . '.');
    }
    return ['http' => $http ?: 503, 'ok' => $ok,
        'received' => is_array($response) ? ($response['received'] ?? null) : null];
}

$runId = bin2hex(random_bytes(16));
$started = microtime(true);
$db = null;
$count = 0;
$http = 503;
$failed = false;
$description = 'BA-Uebertragung nicht gestartet.';
$statusUrl = '';
$token = '';
try {
    require_once __DIR__ . '/lib/beauftragte_dump_data.php';
    $envFiles = array_unique(array_filter([
        baDumpEnv('BA_DUMP_ENV_FILE'), baDumpEnv('DHS_SECRETS_FILE'), __DIR__ . '/.env',
        dirname(__DIR__) . '/.env', '/data/app/vhosts/adapter/_/topics/.env',
        '/data/app/vhosts/adapter/.env',
    ]));
    foreach ($envFiles as $filename) baDumpLoadEnv($filename);
    baDumpDebug('Lauf gestartet; Run-ID=' . $runId . '; PHP=' . PHP_VERSION . '; SAPI=' . PHP_SAPI
        . '; Konfigurationsdateien geprueft=' . count($envFiles) . '.');
    $base = rtrim(baDumpEnv('RF_API_BASE_URL', 'https://adapter.herzstiftung.de/reporter_stage'), '/');
    $url = baDumpEnv('RF_BA_URL', $base . '/rf_ba');
    $statusUrl = baDumpEnv('RF_STATUS_URL', $base . '/rf_status');
    $token = trim(baDumpEnv('RF_API_TOKEN'));
    $origin = baDumpEnv('DB_ORIGIN');
    $suffix = $origin !== '' ? '_' . $origin : '';
    $host = baDumpSetting(['DB_HOST_nav', 'DB_HOST_NAV', 'NAV_DB_HOST', 'DB_HOST' . $suffix, 'DB_HOST']);
    $user = baDumpSetting(['DB_USER_nav', 'DB_USER_NAV', 'NAV_DB_USER', 'DB_USER' . $suffix, 'DB_USER']);
    $pass = baDumpSetting(['DB_PASS_nav', 'DB_PASS_NAV', 'NAV_DB_PASS', 'DB_PASS' . $suffix, 'DB_PASS']);
    $name = baDumpSetting(['DB_NAME_nav', 'DB_NAME_NAV', 'NAV_DB_NAME', 'DB_NAME' . $suffix, 'DB_NAME']);
    $port = (int)baDumpSetting(['DB_PORT_nav', 'DB_PORT_NAV', 'NAV_DB_PORT', 'DB_PORT' . $suffix, 'DB_PORT'], '3306');
    baDumpLog('Lauf ' . $runId . ' gestartet.');
    baDumpDebug('Konfiguration geladen; Push-Token=' . ($token !== '' ? 'vorhanden' : 'fehlt')
        . '; Quell-DB-Konfiguration vollstaendig; Verbindung wird aufgebaut.');
    $dbStarted = microtime(true);
    $db = @new mysqli($host, $user, $pass, $name, $port);
    if ($db->connect_errno) throw new RuntimeException('Quellverbindung fehlgeschlagen; MySQL errno ' . $db->connect_errno);
    if (!$db->set_charset('utf8mb4')) throw new RuntimeException('Quellzeichensatz konnte nicht gesetzt werden.');
    $schemaResult = $db->query('SELECT DATABASE()');
    if (!$schemaResult) throw new RuntimeException('Ausgewaehltes Quellschema konnte nicht ermittelt werden.');
    $schemaRow = $schemaResult->fetch_row();
    $schemaResult->free();
    $selectedSchema = (string)($schemaRow[0] ?? '');
    baDumpDebug('Quell-DB verbunden; Schema=' . $selectedSchema . '; Zeichensatz=utf8mb4; Verbindungsdauer='
        . number_format(microtime(true) - $dbStarted, 3, '.', '') . ' s.');
    $readStarted = microtime(true);
    baDumpDebug('SELECT gestartet: Beauftragte ORDER BY B_NR.');
    $result = $db->query('SELECT * FROM `Beauftragte` ORDER BY `B_NR`', MYSQLI_USE_RESULT);
    if (!$result) throw new RuntimeException('BA-SELECT fehlgeschlagen; MySQL errno ' . $db->errno);
    $rows = [];
    try {
        while ($row = $result->fetch_assoc()) {
            $rows[] = baDumpMapSourceRow($row);
            if (count($rows) % 1000 === 0) baDumpDebug('BA: ' . count($rows) . ' Zeilen gelesen.');
            if (count($rows) > 10000) throw new RuntimeException('Mehr als 10000 BA-Datensaetze; Snapshot nicht gesendet.');
        }
        if ($db->errno !== 0) throw new RuntimeException('BA-Lesen fehlgeschlagen; MySQL errno ' . $db->errno);
    } finally {
        $result->free();
    }
    $count = count($rows);
    baDumpDebug('SELECT beendet; Datensaetze=' . $count . '; Dauer='
        . number_format(microtime(true) - $readStarted, 3, '.', '') . ' s.');
    if ($count === 0) throw new RuntimeException('Leere BA-Quelle; Snapshot nicht gesendet.');
    baDumpDebug('Snapshot bereit; Datensaetze=' . $count . '; Push startet.');
    $response = baDumpPost($url, $token, ['run_id' => $runId, 'source' => 'beauftragte_dump.php', 'ba' => $rows]);
    $http = $response['http'];
    baDumpDebug('Mengenkontrolle: gelesen=' . $count . '; bestaetigt='
        . ($response['received'] === null ? 'unbekannt' : (string)$response['received']) . '.');
    if (!$response['ok'] || (int)$response['received'] !== $count) throw new RuntimeException('BA-Push nicht bestaetigt; HTTP ' . $http);
    $description = $count . ' Beauftragte erfolgreich an /rf_ba uebertragen.';
    baDumpLog($description . ' Run-ID ' . $runId);
    echo $description . ' Run-ID: ' . $runId . PHP_EOL;
} catch (Throwable $error) {
    $failed = true;
    if ($http < 400) $http = 500;
    $description = 'BA-Sync fehlgeschlagen: ' . $error->getMessage();
    baDumpDebug('Abbruch; Fehlerklasse=' . get_class($error) . '.');
    baDumpLog($description);
} finally {
    if ($db instanceof mysqli) {
        $db->close();
        baDumpDebug('Quellverbindung geschlossen; Abschlussstatus folgt.');
    }
    if ($statusUrl !== '') {
        try {
            $status = baDumpPost($statusUrl, $token, ['timestamp' => gmdate(DATE_ATOM),
                'used_endpoint' => '/rf_ba', 'status' => $http,
                'description' => $description . ' Datensaetze: ' . $count . '.', 'run_id' => $runId]);
            baDumpDebug('Abschlussstatus: HTTP=' . $status['http'] . '; bestaetigt=' . ($status['ok'] ? 'ja' : 'nein') . '.');
            if (!$status['ok']) baDumpLog('Abschlussstatus nicht bestaetigt; HTTP ' . $status['http']);
        } catch (Throwable) {
            baDumpDebug('Abschlussstatus konnte wegen eines Fehlers nicht gesendet werden.');
            baDumpLog('Abschlussstatus konnte nicht gesendet werden.');
        }
    }
    baDumpDebug('Lauf beendet; Ergebnis=' . ($failed ? 'fehlgeschlagen' : 'bestaetigt')
        . '; Datensaetze=' . $count . '; Dauer=' . number_format(microtime(true) - $started, 3, '.', '') . ' s.');
}
if ($failed) exit(1);
