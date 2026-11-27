<?php
declare(strict_types=1);

final class LkskDumpException extends RuntimeException {}

function lkskDumpEnv(string $key, string $default = ''): string
{
    $value = getenv($key);
    return is_string($value) && $value !== '' ? $value : (string)($_ENV[$key] ?? $_SERVER[$key] ?? $default);
}

function lkskDumpLog(string $message): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] LKSK-Sync: ' . $message;
    if (PHP_SAPI === 'cli') fwrite(STDERR, $line . PHP_EOL);
    else error_log($line);
}

function lkskDumpDebug(string $message): void
{
    if (in_array(strtolower(lkskDumpEnv('LKSK_DEBUG', '1')), ['0', 'false', 'off', 'no'], true)) return;
    lkskDumpLog('DEBUG: ' . $message);
    if (PHP_SAPI !== 'cli') {
        echo '<pre style="white-space:pre-wrap">' . htmlspecialchars('DEBUG: ' . $message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>' . PHP_EOL;
        flush();
    }
}

function lkskDumpLoadEnv(string $filename): void
{
    if (!is_readable($filename)) {
        lkskDumpDebug('Env-Kandidat nicht lesbar; uebersprungen.');
        return;
    }
    $loaded = 0;
    foreach (@file($filename, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (str_starts_with($line, 'export ')) $line = substr($line, 7);
        if (!str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) || lkskDumpEnv($key) !== '') continue;
        if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"'))
            || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = substr($value, 1, -1);
        }
        putenv($key . '=' . $value);
        $loaded++;
    }
    lkskDumpDebug('Env-Datei geladen; ' . $loaded . ' Variablen gesetzt (Werte verborgen).');
}

function lkskDumpSetting(array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        $value = lkskDumpEnv($key);
        if ($value !== '') return $value;
    }
    if ($default !== '') return $default;
    throw new LkskDumpException('Quell-DB-Konfiguration fehlt: ' . implode(' / ', $keys));
}

function lkskDumpApiError(mixed $response): string
{
    $error = is_array($response) ? ($response['error'] ?? null) : null;
    if (!is_string($error)) return 'Keine kontrollierte JSON-Fehlermeldung empfangen.';
    if (preg_match('/^[a-z_]{1,80}$/D', $error)
        || preg_match('/^LKSK-Zielspalte fehlt: (BLKR|KREIS|SITZ|B_NR|B_NAME|UMGEBUNG)$/D', $error)
        || preg_match('/^LKSK-Zeile [0-9]+: ungueltiges Feld (BLKR|KREIS|SITZ|B_NR|B_NAME|UMGEBUNG)$/D', $error)
        || in_array($error, ['Leerer oder doppelter LKSK-Kreiscode.', 'Unbekannte LKSK-Quellspalte.',
            'LKSK-Zeile muss ein Objekt sein.', 'lksk muss eine Liste mit 1 bis 10000 Datensaetzen sein.'], true)) {
        return $error;
    }
    return 'API meldet einen Fehler; Details im Adapter-Log pruefen.';
}

function lkskDumpPost(string $url, string $token, array $payload): array
{
    if (strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https'
        || !parse_url($url, PHP_URL_HOST)
        || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
        throw new LkskDumpException('Push-Ziel muss HTTPS ohne URL-Zugangsdaten verwenden.');
    }
    if ($token === '' || str_contains($token, "\r") || str_contains($token, "\n")) {
        throw new LkskDumpException('RF_API_TOKEN fehlt oder ist ungueltig.');
    }
    if (!extension_loaded('curl')) throw new LkskDumpException('PHP-Erweiterung cURL fehlt.');
    try {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new LkskDumpException('Snapshot konnte nicht als JSON kodiert werden.');
    }
    if (strlen($json) > 12 * 1024 * 1024) throw new LkskDumpException('Snapshot ueberschreitet 12 MiB.');
    $kind = isset($payload['lksk']) ? 'Import' : 'Abschlussstatus';
    lkskDumpDebug($kind . ': Zielhost=' . (string)parse_url($url, PHP_URL_HOST)
        . '; Pfad=' . (string)parse_url($url, PHP_URL_PATH) . '.');
    lkskDumpDebug($kind . ': POST vorbereitet; ' . strlen($json) . ' Bytes; HTTPS.');
    $started = microtime(true);
    $curl = curl_init($url);
    if ($curl === false) throw new LkskDumpException('HTTP-Request konnte nicht gestartet werden.');
    try {
        if (!curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json; charset=utf-8',
                'Authorization: Bearer ' . $token, 'X-RF-Token: ' . $token],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ])) throw new LkskDumpException('HTTP-Request konnte nicht konfiguriert werden.');
        $body = curl_exec($curl);
        $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $errno = curl_errno($curl);
        $contentType = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    } finally {
        curl_close($curl);
    }
    $response = is_string($body) ? json_decode($body, true) : null;
    $ok = $body !== false && $http >= 200 && $http < 300
        && is_array($response) && ($response['ok'] ?? false) === true;
    lkskDumpDebug($kind . ': HTTP=' . $http . '; cURL errno=' . $errno
        . '; Dauer=' . number_format(microtime(true) - $started, 3, '.', '') . ' s; Antwortbytes='
        . (is_string($body) ? strlen($body) : 0) . '; Content-Type=' . $contentType
        . '; JSON=' . (is_array($response) ? 'gueltig' : 'ungueltig')
        . '; ok=' . ($ok ? 'true' : 'false') . '.');
    $apiError = lkskDumpApiError($response);
    if (!$ok) lkskDumpDebug($kind . ': Fehlergrund=' . $apiError
        . ($errno !== 0 ? '; Transport=' . curl_strerror($errno) : '') . '.');
    return ['http' => $http ?: 503, 'ok' => $ok, 'error' => $apiError,
        'received' => is_array($response) ? ($response['received'] ?? null) : null];
}

function lkskDumpEmptyRow(array $row): bool
{
    foreach (['BLKR', 'KREIS', 'SITZ', 'B_NR', 'B_NAME', 'UMGEBUNG'] as $field) {
        if (!array_key_exists($field, $row)) return false;
        $value = $row[$field];
        if ($value !== null && (!is_scalar($value) || trim((string)$value) !== '')) return false;
    }
    return true;
}

function lkskDumpRows(mysqli $db, int &$skippedEmpty): array
{
    $skippedEmpty = 0;
    lkskDumpDebug('SELECT gestartet: Landkreise; sechs Quellspalten.');
    $readStarted = microtime(true);
    $result = $db->query('SELECT `BLKR`, `KREIS`, `SITZ`, `B_NR`, `B_NAME`, `UMGEBUNG` FROM `Landkreise`', MYSQLI_USE_RESULT);
    if (!$result) throw new LkskDumpException('Quell-SELECT fehlgeschlagen; MySQL errno ' . $db->errno);
    $rows = [];
    $bytes = 0;
    try {
        while ($row = $result->fetch_assoc()) {
            if (lkskDumpEmptyRow($row)) {
                $skippedEmpty++;
                continue;
            }
            if (count($rows) >= 10000) throw new LkskDumpException('Mehr als 10000 Datensaetze; Snapshot nicht gesendet.');
            try {
                $bytes += strlen(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) + 1;
            } catch (JsonException) {
                throw new LkskDumpException('Quellzeile konnte nicht als JSON kodiert werden.');
            }
            if ($bytes > 12 * 1024 * 1024) throw new LkskDumpException('Snapshot ueberschreitet 12 MiB.');
            $rows[] = $row;
            if (count($rows) % 1000 === 0) lkskDumpDebug('Landkreise: ' . count($rows) . ' Zeilen gelesen.');
        }
        if ($db->errno !== 0) throw new LkskDumpException('Quell-Lesen fehlgeschlagen; MySQL errno ' . $db->errno);
    } finally {
        $result->free();
        lkskDumpLog('Vollstaendig leere Platzhalterzeilen uebersprungen: ' . $skippedEmpty . '.');
    }
    if ($rows === []) throw new LkskDumpException('Quelle leer; Snapshot nicht gesendet.');
    lkskDumpDebug('SELECT beendet; ' . count($rows) . ' Zeilen; '
        . number_format(microtime(true) - $readStarted, 3, '.', '') . ' s.');
    return $rows;
}

$started = microtime(true);
$runId = '';
$db = null;
$count = 0;
$skippedEmpty = 0;
$received = null;
$http = 503;
$failed = false;
$description = 'LKSK-Uebertragung nicht gestartet.';
$statusUrl = 'http://app01-live/reporter_stage/rf_status';
$token = '';
$statusDelivery = 'nicht gestartet';
try {
    $runId = bin2hex(random_bytes(16));
    lkskDumpDebug('Start; Run-ID ' . $runId . '; PHP ' . PHP_VERSION . '; SAPI=' . PHP_SAPI
        . '; mysqli=' . (extension_loaded('mysqli') ? 'ja' : 'nein')
        . '; cURL=' . (extension_loaded('curl') ? 'ja' : 'nein') . '.');
    foreach (array_unique(array_filter([
        lkskDumpEnv('LKSK_DUMP_ENV_FILE'), lkskDumpEnv('AP_DUMP_ENV_FILE'),
        __DIR__ . '/.env', dirname(__DIR__) . '/.env',
        '/data/app/vhosts/adapter/_/topics/.env', '/data/app/vhosts/adapter/.env',
    ])) as $filename) lkskDumpLoadEnv($filename);
    $base = rtrim(lkskDumpEnv('RF_API_BASE_URL', 'http://app01-live/reporter_stage'), '/');
    $url = lkskDumpEnv('RF_LKSK_URL', $base . '/rf_lksk');
    $statusUrl = lkskDumpEnv('RF_STATUS_URL', $base . '/rf_status');
    $token = trim(lkskDumpEnv('RF_API_TOKEN'));
    lkskDumpDebug('REST-Konfiguration geladen; Token=' . ($token !== '' ? 'vorhanden' : 'FEHLT')
        . '; Importziel=' . ($url !== '' ? 'gesetzt' : 'FEHLT')
        . '; Statusziel=' . ($statusUrl !== '' ? 'gesetzt' : 'FEHLT') . '.');
    if (!extension_loaded('mysqli')) throw new LkskDumpException('PHP-Erweiterung mysqli fehlt.');
    mysqli_report(MYSQLI_REPORT_OFF);
    $origin = lkskDumpEnv('DB_ORIGIN');
    $suffix = $origin !== '' ? '_' . $origin : '';
    $host = lkskDumpSetting(['DB_HOST_nav', 'DB_HOST_NAV', 'NAV_DB_HOST', 'DB_HOST' . $suffix, 'DB_HOST']);
    $user = lkskDumpSetting(['DB_USER_nav', 'DB_USER_NAV', 'NAV_DB_USER', 'DB_USER' . $suffix, 'DB_USER']);
    $pass = lkskDumpSetting(['DB_PASS_nav', 'DB_PASS_NAV', 'NAV_DB_PASS', 'DB_PASS' . $suffix, 'DB_PASS']);
    $name = lkskDumpSetting(['DB_NAME_nav', 'DB_NAME_NAV', 'NAV_DB_NAME', 'DB_NAME' . $suffix, 'DB_NAME']);
    $port = (int)lkskDumpSetting(['DB_PORT_nav', 'DB_PORT_NAV', 'NAV_DB_PORT', 'DB_PORT' . $suffix, 'DB_PORT'], '3306');
    lkskDumpDebug('Quell-DB-Konfiguration vollstaendig; Verbindungsaufbau.');
    $db = @new mysqli($host, $user, $pass, $name, $port);
    if ($db->connect_errno) throw new LkskDumpException('Quellverbindung fehlgeschlagen; MySQL errno ' . $db->connect_errno);
    if (!$db->set_charset('utf8mb4')) throw new LkskDumpException('Quellzeichensatz konnte nicht gesetzt werden.');
    lkskDumpDebug('Quell-DB verbunden; utf8mb4 gesetzt.');
    if (!$db->query('START TRANSACTION READ ONLY')) throw new LkskDumpException('Read-only-Transaktion konnte nicht gestartet werden.');
    lkskDumpDebug('Read-only-Quelltransaktion gestartet.');
    $rows = lkskDumpRows($db, $skippedEmpty);
    $count = count($rows);
    if (!$db->rollback()) throw new LkskDumpException('Read-only-Transaktion konnte nicht beendet werden.');
    lkskDumpDebug('Snapshot bereit: lksk=' . $count . '; Read-only-Quelltransaktion beendet.');
    $response = lkskDumpPost($url, $token, ['run_id' => $runId, 'source' => 'lksk_dump.php', 'lksk' => $rows]);
    $http = $response['http'];
    $responseCount = $response['received'];
    if (is_int($responseCount) || (is_string($responseCount) && preg_match('/^[0-9]{1,5}$/D', $responseCount))) {
        $received = (int)$responseCount;
    }
    lkskDumpDebug('Mengenkontrolle: erwartet=' . $count . '; bestaetigt=' . ($received === null ? 'unbekannt' : (string)$received) . '.');
    if (!$response['ok'] || $received !== $count) throw new LkskDumpException('LKSK-Push nicht bestaetigt; HTTP ' . $http
        . '; ' . (!$response['ok'] ? $response['error'] : 'Bestaetigte Datensatzanzahl weicht ab.'));
    $description = $count . ' Datensaetze erfolgreich an /rf_lksk uebertragen.';
    lkskDumpLog($description . ' Run-ID ' . $runId);
    echo $description . ' Run-ID: ' . $runId . PHP_EOL;
} catch (Throwable $error) {
    lkskDumpDebug('Abbruch; Fehlerklasse=' . get_class($error) . '.');
    $failed = true;
    if ($http < 400) $http = 500;
    $description = 'LKSK-Sync fehlgeschlagen: ' . ($error instanceof LkskDumpException
        ? $error->getMessage() : 'Interner Fehler; keine technischen Details protokolliert.');
    lkskDumpLog($description . ' Run-ID ' . $runId);
} finally {
    if ($db instanceof mysqli) {
        try { $db->close(); } catch (Throwable) { lkskDumpLog('Quellverbindung konnte nicht geschlossen werden.'); }
    }
    lkskDumpDebug('Quellverbindung beendet; Abschlussstatus folgt.');
    try {
        $status = lkskDumpPost($statusUrl, $token, ['timestamp' => gmdate(DATE_ATOM),
            'used_endpoint' => '/rf_lksk', 'status' => $http,
            'description' => $description . ' lksk: ' . $count . '. Leere Platzhalterzeilen uebersprungen: ' . $skippedEmpty . '.', 'run_id' => $runId]);
        $statusDelivery = $status['ok'] ? 'bestaetigt' : 'nicht bestaetigt';
        if (!$status['ok']) lkskDumpLog('Abschlussstatus nicht bestaetigt; HTTP ' . $status['http']);
    } catch (Throwable) {
        $statusDelivery = 'fehlgeschlagen';
        lkskDumpLog('Abschlussstatus konnte nicht gesendet werden.');
    }
    lkskDumpDebug('Lauf beendet; Import=' . ($failed ? 'fehlgeschlagen' : 'bestaetigt')
        . '; Statusmeldung=' . $statusDelivery
        . '; Dauer=' . number_format(microtime(true) - $started, 3, '.', '') . ' s.');
}
if ($failed) exit(1);