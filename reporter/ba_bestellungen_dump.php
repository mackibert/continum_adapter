<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_OFF);

final class BaBestellungenDumpException extends RuntimeException {}

function baBestellungenDumpEnv(string $key, string $default = ''): string
{
    $value = getenv($key);
    return is_string($value) && $value !== '' ? $value : (string)($_ENV[$key] ?? $_SERVER[$key] ?? $default);
}

function baBestellungenDumpLoadEnv(string $filename): void
{
    if (!is_readable($filename)) {
        baBestellungenDumpDebug('Env-Kandidat nicht lesbar; uebersprungen.');
        return;
    }
    $loaded = 0;
    foreach (file($filename, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (str_starts_with($line, 'export ')) $line = substr($line, 7);
        if (!str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) || baBestellungenDumpEnv($key) !== '') continue;
        if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = substr($value, 1, -1);
        }
        putenv($key . '=' . $value);
        $loaded++;
    }
    baBestellungenDumpDebug('Env-Datei geladen; ' . $loaded . ' Variablen gesetzt (Werte verborgen).');
}

function baBestellungenDumpSetting(array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        $value = baBestellungenDumpEnv($key);
        if ($value !== '') return $value;
    }
    if ($default !== '') return $default;
    throw new BaBestellungenDumpException('Quell-DB-Konfiguration fehlt: ' . implode(' / ', $keys));
}

function baBestellungenDumpLog(string $message): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] BA-Bestellungen-Sync: ' . $message;
    if (PHP_SAPI === 'cli') fwrite(STDERR, $line . PHP_EOL);
    else error_log($line);
}

function baBestellungenDumpDebug(string $message): void
{
    if (in_array(strtolower(baBestellungenDumpEnv('BA_BESTELLUNGEN_DEBUG', '1')), ['0', 'false', 'off', 'no'], true)) return;
    $line = 'DEBUG: ' . $message;
    baBestellungenDumpLog($line);
    if (PHP_SAPI !== 'cli') {
        echo '<pre style="white-space:pre-wrap">' . htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>' . PHP_EOL;
        flush();
    }
}

function baBestellungenDumpApiError(mixed $response): string
{
    $error = is_array($response) ? ($response['error'] ?? null) : null;
    if (!is_string($error)) return 'Keine kontrollierte JSON-Fehlermeldung empfangen.';
    if (preg_match('/^[a-z_]{1,80}$/D', $error)
        || preg_match('/^(baorder|bamaterial): (positive ID erforderlich, Zeile [0-9]+|doppelte ID\.|update und ts gleichzeitig geliefert\.|Werte muessen skalar sein\.|uneinheitliche Spalten\.|unbekannte Spalte [A-Za-z_][A-Za-z0-9_]*)$/D', $error)) {
        return $error;
    }
    return 'API meldet einen Fehler; Details im Adapter-Log pruefen.';
}

function baBestellungenDumpPost(string $url, string $token, array $payload): array
{
    $requestStarted = microtime(true);
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true)))) {
        throw new BaBestellungenDumpException('Push-Ziel muss HTTPS verwenden.');
    }
    if (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
        throw new BaBestellungenDumpException('Zugangsdaten in Ziel-URLs sind nicht erlaubt.');
    }
    if ($token === '' || str_contains($token, "\r") || str_contains($token, "\n")) {
        throw new BaBestellungenDumpException('RF_API_TOKEN fehlt oder ist ungueltig.');
    }
    try {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new BaBestellungenDumpException('Snapshot konnte nicht als JSON kodiert werden.');
    }
    if (strlen($json) > 12 * 1024 * 1024) throw new BaBestellungenDumpException('Snapshot ueberschreitet 12 MiB.');
    $requestKind = isset($payload['baorder']) ? 'Import' : 'Abschlussstatus';
    baBestellungenDumpDebug($requestKind . ': Zielhost=' . $host . '; Pfad=' . (string)parse_url($url, PHP_URL_PATH) . '.');
    baBestellungenDumpDebug($requestKind . ': POST vorbereitet; ' . strlen($json) . ' Bytes; HTTPS=' . ($scheme === 'https' ? 'ja' : 'lokaler HTTP-Test') . '.');
    $curl = curl_init($url);
    if ($curl === false) throw new BaBestellungenDumpException('HTTP-Request konnte nicht gestartet werden.');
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
    baBestellungenDumpDebug($requestKind . ': HTTP=' . $http . '; cURL errno=' . $curlErrno
        . '; Dauer=' . number_format(microtime(true) - $requestStarted, 3, '.', '') . ' s; Antwortbytes='
        . (is_string($body) ? strlen($body) : 0) . '; Content-Type=' . $contentType
        . '; JSON=' . (is_array($response) ? 'gueltig' : 'ungueltig')
        . '; ok=' . ((is_array($response) && ($response['ok'] ?? false) === true) ? 'true' : 'false') . '.');
    $apiError = baBestellungenDumpApiError($response);
    if ($failed || $http < 200 || $http >= 300 || !is_array($response) || ($response['ok'] ?? false) !== true) {
        baBestellungenDumpDebug($requestKind . ': Fehlergrund=' . $apiError
            . ($curlErrno !== 0 ? '; Transport=' . curl_strerror($curlErrno) : '') . '.');
    }
    return ['http' => $http ?: 503, 'ok' => !$failed && $http >= 200 && $http < 300
        && is_array($response) && ($response['ok'] ?? false) === true,
        'error' => $apiError,
        'received' => is_array($response) ? ($response['received'] ?? null) : null];
}

function baBestellungenDumpRows(mysqli $db, string $table): array
{
    if (!in_array($table, ['aktionspartner_bestellung', 'aktionspartner_aktionsmaterial'], true)) {
        throw new BaBestellungenDumpException('Unbekannte Quelltabelle.');
    }
    baBestellungenDumpDebug('SELECT gestartet: ' . $table . '.');
    $readStarted = microtime(true);
    $result = $db->query('SELECT * FROM `' . $table . '`', MYSQLI_USE_RESULT);
    if (!$result) throw new BaBestellungenDumpException('Quell-SELECT fehlgeschlagen; MySQL errno ' . $db->errno);
    $rows = [];
    try {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
            if (count($rows) % 1000 === 0) baBestellungenDumpDebug($table . ': ' . count($rows) . ' Zeilen gelesen.');
            if (count($rows) > 10000) {
                throw new BaBestellungenDumpException('Mehr als 10000 Datensaetze in ' . $table . '; Snapshot nicht gesendet.');
            }
        }
        if ($db->errno !== 0) throw new BaBestellungenDumpException('Quell-Lesen fehlgeschlagen; MySQL errno ' . $db->errno);
    } finally {
        $result->free();
    }
    baBestellungenDumpDebug('SELECT beendet: ' . $table . '; ' . count($rows) . ' Zeilen; '
        . number_format(microtime(true) - $readStarted, 3, '.', '') . ' s.');
    return $rows;
}

function baBestellungenDumpReport(string $directory, string $runId, string $startedAt, float $started,
    bool $failed, int $http, int $orderCount, int $materialCount, ?int $received, string $statusDelivery): void
{
    baBestellungenDumpDebug('Markdown-Bericht wird geschrieben.');
    $directory = rtrim($directory, '/');
    if ($directory === '') $directory = '/';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new BaBestellungenDumpException('Berichtsverzeichnis konnte nicht erstellt werden.');
    }
    $report = "# BA-Bestellungen Push\n\n"
        . '- Run-ID: ' . $runId . "\n"
        . '- Start (UTC): ' . $startedAt . "\n"
        . '- Ende (UTC): ' . gmdate(DATE_ATOM) . "\n"
        . '- Status: ' . ($failed ? 'fehlgeschlagen / nicht bestaetigt' : 'erfolgreich bestaetigt') . "\n"
        . '- HTTP-Status: ' . $http . "\n"
        . '- baorder: ' . $orderCount . "\n"
        . '- bamaterial: ' . $materialCount . "\n"
        . '- Gesamt: ' . ($orderCount + $materialCount) . "\n"
        . '- Bestaetigt (received): ' . ($received === null ? 'unbekannt' : (string)$received) . "\n"
        . '- Dauer (Sekunden): ' . number_format(microtime(true) - $started, 3, '.', '') . "\n"
        . '- Abschlussstatus: ' . $statusDelivery . "\n";
    $filename = $directory . '/ba-bestellungen-' . gmdate('Ymd-His') . '-' . $runId . '.md';
    if (@file_put_contents($filename, $report, LOCK_EX) !== strlen($report)) {
        throw new BaBestellungenDumpException('Laufbericht konnte nicht vollstaendig geschrieben werden.');
    }
    baBestellungenDumpDebug('Markdown-Bericht gespeichert; ' . strlen($report) . ' Bytes.');
}

$started = microtime(true);
$startedAt = gmdate(DATE_ATOM);
$runId = bin2hex(random_bytes(16));
$db = null;
$orderCount = 0;
$materialCount = 0;
$received = null;
$http = 503;
$failed = false;
$description = 'BA-Bestellungen-Uebertragung nicht gestartet.';
$statusUrl = '';
$statusDelivery = 'nicht gestartet';
$token = '';
$reportDirectory = __DIR__ . '/_archives/ba_archive';
try {
    baBestellungenDumpDebug('Start; Run-ID ' . $runId . '; PHP ' . PHP_VERSION . '; SAPI=' . PHP_SAPI
        . '; mysqli=' . (extension_loaded('mysqli') ? 'ja' : 'nein') . '; cURL=' . (extension_loaded('curl') ? 'ja' : 'nein') . '.');
    foreach (array_unique(array_filter([
        baBestellungenDumpEnv('BA_BESTELLUNGEN_DUMP_ENV_FILE'), baBestellungenDumpEnv('AP_DUMP_ENV_FILE'),
        __DIR__ . '/.env', dirname(__DIR__) . '/.env',
        '/data/app/vhosts/adapter/_/topics/.env', '/data/app/vhosts/adapter/.env',
    ])) as $filename) baBestellungenDumpLoadEnv($filename);
    $reportDirectory = baBestellungenDumpEnv('BA_BESTELLUNGEN_REPORT_DIR', $reportDirectory);
    $base = rtrim(baBestellungenDumpEnv('RF_API_BASE_URL', 'http://app01-live/reporter_stage'), '/');
    $url = baBestellungenDumpEnv('RF_BA_BESTELLUNGEN_URL', $base . '/rf_ba_bestellungen');
    $statusUrl = baBestellungenDumpEnv('RF_STATUS_URL', $base . '/rf_status');
    $token = trim(baBestellungenDumpEnv('RF_API_TOKEN'));
    baBestellungenDumpDebug('REST-Konfiguration geladen; Token=' . ($token !== '' ? 'vorhanden' : 'FEHLT')
        . '; Importziel=' . ($url !== '' ? 'gesetzt' : 'FEHLT') . '; Statusziel=' . ($statusUrl !== '' ? 'gesetzt' : 'FEHLT') . '.');
    $origin = baBestellungenDumpEnv('DB_ORIGIN');
    $suffix = $origin !== '' ? '_' . $origin : '';
    $host = baBestellungenDumpSetting(['DB_HOST_nav', 'DB_HOST_NAV', 'NAV_DB_HOST', 'DB_HOST' . $suffix, 'DB_HOST']);
    $user = baBestellungenDumpSetting(['DB_USER_nav', 'DB_USER_NAV', 'NAV_DB_USER', 'DB_USER' . $suffix, 'DB_USER']);
    $pass = baBestellungenDumpSetting(['DB_PASS_nav', 'DB_PASS_NAV', 'NAV_DB_PASS', 'DB_PASS' . $suffix, 'DB_PASS']);
    $name = baBestellungenDumpSetting(['DB_NAME_nav', 'DB_NAME_NAV', 'NAV_DB_NAME', 'DB_NAME' . $suffix, 'DB_NAME']);
    $port = (int)baBestellungenDumpSetting(['DB_PORT_nav', 'DB_PORT_NAV', 'NAV_DB_PORT', 'DB_PORT' . $suffix, 'DB_PORT'], '3306');
    baBestellungenDumpLog('Lauf ' . $runId . ' gestartet.');
    baBestellungenDumpDebug('Quell-DB-Konfiguration vollstaendig; Verbindungsaufbau gestartet.');
    $db = @new mysqli($host, $user, $pass, $name, $port);
    if ($db->connect_errno) throw new BaBestellungenDumpException('Quellverbindung fehlgeschlagen; MySQL errno ' . $db->connect_errno);
    if (!$db->set_charset('utf8mb4')) throw new BaBestellungenDumpException('Quellzeichensatz konnte nicht gesetzt werden.');
    baBestellungenDumpDebug('Quell-DB verbunden; utf8mb4 gesetzt.');
    $orders = baBestellungenDumpRows($db, 'aktionspartner_bestellung');
    $orderCount = count($orders);
    $materials = baBestellungenDumpRows($db, 'aktionspartner_aktionsmaterial');
    $materialCount = count($materials);
    $count = $orderCount + $materialCount;
    baBestellungenDumpDebug('Snapshot bereit: baorder=' . $orderCount . '; bamaterial=' . $materialCount . '; gesamt=' . $count . '.');
    if ($count === 0) throw new BaBestellungenDumpException('Beide Quellen leer; Snapshot nicht gesendet.');
    $response = baBestellungenDumpPost($url, $token, ['run_id' => $runId, 'source' => 'ba_bestellungen_dump.php',
        'baorder' => $orders, 'bamaterial' => $materials]);
    $http = $response['http'];
    $responseCount = $response['received'];
    if (is_int($responseCount) || (is_string($responseCount) && preg_match('/^[0-9]{1,5}$/D', $responseCount))) {
        $received = (int)$responseCount;
    }
    baBestellungenDumpDebug('Mengenkontrolle: erwartet=' . $count . '; bestaetigt=' . ($received === null ? 'unbekannt' : (string)$received) . '.');
    if (!$response['ok'] || $received !== $count) {
        throw new BaBestellungenDumpException('BA-Bestellungen-Push nicht bestaetigt; HTTP ' . $http
            . '; ' . (!$response['ok'] ? $response['error'] : 'Bestaetigte Datensatzanzahl weicht ab.'));
    }
    $description = $count . ' Datensaetze erfolgreich an /rf_ba_bestellungen uebertragen.';
    baBestellungenDumpLog($description . ' Run-ID ' . $runId);
    echo $description . ' Run-ID: ' . $runId . PHP_EOL;
} catch (Throwable $error) {
    baBestellungenDumpDebug('Abbruch; Fehlerklasse=' . get_class($error) . '.');
    $failed = true;
    if ($http < 400) $http = 500;
    $description = 'BA-Bestellungen-Sync fehlgeschlagen: ' . ($error instanceof BaBestellungenDumpException
        ? $error->getMessage() : 'Interner Fehler; keine technischen Details protokolliert.');
    baBestellungenDumpLog($description . ' Run-ID ' . $runId);
} finally {
    if ($db instanceof mysqli) $db->close();
    baBestellungenDumpDebug('Quellverbindung geschlossen; Abschlussstatus folgt.');
    if ($statusUrl !== '') {
        try {
            $status = baBestellungenDumpPost($statusUrl, $token, ['timestamp' => gmdate(DATE_ATOM),
                'used_endpoint' => '/rf_ba_bestellungen', 'status' => $http,
                'description' => $description . ' baorder: ' . $orderCount . '; bamaterial: ' . $materialCount . '.',
                'run_id' => $runId]);
            $statusDelivery = $status['ok'] ? 'bestaetigt' : 'nicht bestaetigt';
            if (!$status['ok']) baBestellungenDumpLog('Abschlussstatus nicht bestaetigt; HTTP ' . $status['http']);
        } catch (Throwable) {
            $statusDelivery = 'fehlgeschlagen';
            baBestellungenDumpLog('Abschlussstatus konnte nicht gesendet werden.');
        }
    }
    try {
        baBestellungenDumpReport($reportDirectory, $runId, $startedAt, $started, $failed,
            $http, $orderCount, $materialCount, $received, $statusDelivery);
    } catch (Throwable) {
        baBestellungenDumpLog('Laufbericht konnte nicht geschrieben werden. Run-ID ' . $runId);
    }
    baBestellungenDumpDebug('Lauf beendet; Import=' . ($failed ? 'fehlgeschlagen' : 'bestaetigt')
        . '; Statusmeldung=' . $statusDelivery . '; Dauer=' . number_format(microtime(true) - $started, 3, '.', '') . ' s.');
}
if ($failed) exit(1);