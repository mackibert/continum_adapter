<?php
declare(strict_types=1);

// CLI on dbAdapter: php ap_tables_sync_import.php [--check] or php ap_tables_sync_import.php /local/file.jsonl [--check]
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

const AP_IMPORT_TABLES = [
    'aktionspartner_adressen',
    'aktionspartner_aktionsmaterial',
    'aktionspartner_bestellung',
    'lksk',
    'landkreise',
];

function apImportProgress(string $message): void
{
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] AP-Import: ' . $message . PHP_EOL);
}

function apImportConnection(): mysqli
{
    if (($envFile = getenv('AP_TABLES_IMPORT_ENV_FILE')) !== false && $envFile !== '') {
        if (!is_readable($envFile)) throw new RuntimeException('Import-Konfiguration nicht lesbar.');
        $env = [];
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
            [$key, $value] = explode('=', $line, 2);
            $env[trim($key)] = trim(trim($value), "\"'");
        }
        $origin = $env['DB_ORIGIN'] ?? '';
        if ($origin === '') throw new RuntimeException('DB_ORIGIN fehlt.');
        foreach (['HOST', 'USER', 'PASS', 'NAME'] as $field) {
            if (!isset($env['DB_' . $field . '_' . $origin])) throw new RuntimeException('DB-' . $field . ' fehlt.');
        }
        return new mysqli($env['DB_HOST_' . $origin], $env['DB_USER_' . $origin], $env['DB_PASS_' . $origin],
            $env['DB_NAME_' . $origin], (int)($env['DB_PORT_' . $origin] ?? 3306));
    }
    include '/data/app/paths.php';
    include $project_root . 'helper/connect_ohne_nav.php';
    if (!isset($dbAdapter) || !$dbAdapter instanceof mysqli) throw new RuntimeException('dbAdapter-Verbindung fehlt.');
    return $dbAdapter;
}

function apImportRecord($handle, int &$lineNumber): array
{
    $line = fgets($handle);
    if ($line === false) throw new RuntimeException('Exportdatei unvollständig.');
    $lineNumber++;
    $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($record)) throw new RuntimeException('Ungültiger Eintrag in Zeile ' . $lineNumber);
    return $record;
}

function apImportSetting(string $name): string
{
    $value = getenv($name);
    if ($value !== false && $value !== '') return $value;
    $envFile = getenv('AP_TABLES_IMPORT_ENV_FILE') ?: __DIR__ . '/../.env';
    if (!is_readable($envFile)) return '';
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if (str_starts_with($line, $name . '=')) return trim(trim(substr($line, strlen($name) + 1)), "\"'");
    }
    return '';
}

function apImportDownload(string $url, string $token, string $path): void
{
    $host = parse_url($url, PHP_URL_HOST);
    $scheme = parse_url($url, PHP_URL_SCHEME);
    if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true))) {
        throw new RuntimeException('NAV-Export-URL muss HTTPS verwenden.');
    }
    if ($token === '') throw new RuntimeException('AP_TABLES_SYNC_TOKEN fehlt.');
    if (!function_exists('curl_init')) throw new RuntimeException('PHP-cURL fehlt.');
    if (file_exists($path) && !unlink($path)) throw new RuntimeException('Alter lokaler Export konnte nicht entfernt werden.');
    $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    $handle = fopen($temporary, 'wb');
    if ($handle === false) throw new RuntimeException('Lokaler Exportpfad nicht beschreibbar.');
    try {
        if (!chmod($temporary, 0600)) throw new RuntimeException('Exportdatei konnte nicht geschützt werden.');
        $write = static function (array $record) use ($handle): void {
            $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($handle, $line) !== strlen($line)) throw new RuntimeException('Lokaler Export konnte nicht geschrieben werden.');
        };
        $write(['format' => 'ap-tables-v1', 'tables' => AP_IMPORT_TABLES]);
        $counts = array_fill_keys(AP_IMPORT_TABLES, 0);
        $tableIndex = 0;
        $cursor = null;
        $seen = [];
        do {
            $requestUrl = $url . ($cursor === null ? '' : (str_contains($url, '?') ? '&' : '?') . http_build_query(['continue_at' => $cursor]));
            $curl = curl_init($requestUrl);
            if ($curl === false) throw new RuntimeException('Download konnte nicht gestartet werden.');
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-AP-Sync-Token: ' . $token],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_LOW_SPEED_LIMIT => 1,
                CURLOPT_LOW_SPEED_TIME => 60,
            ]);
            apImportProgress('Fordere NAV-Chunk für ' . AP_IMPORT_TABLES[$tableIndex] . ' an ...');
            $body = curl_exec($curl);
            if ($body === false) throw new RuntimeException('NAV-Download fehlgeschlagen: ' . curl_error($curl));
            $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $contentType = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
            unset($curl);
            if ($status !== 200 || !str_starts_with(strtolower($contentType), 'application/json')) {
                throw new RuntimeException('NAV-Export lieferte HTTP ' . $status . ' (' . $contentType . ').');
            }
            $page = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $table = AP_IMPORT_TABLES[$tableIndex];
            if (!is_array($page) || ($page['format'] ?? null) !== 'ap-tables-chunk-v1'
                || ($page['table'] ?? null) !== $table || !is_array($page['rows'] ?? null)
                || !array_is_list($page['rows']) || !$page['rows'] || count($page['rows']) > 500
                || !is_bool($page['has_next'] ?? null)) {
                throw new RuntimeException('Ungültiger NAV-Chunk für ' . $table . '.');
            }
            foreach ($page['rows'] as $row) {
                if (!is_array($row)) throw new RuntimeException('Ungültige NAV-Zeile in ' . $table . '.');
                $write(['table' => $table, 'row' => $row]);
                $counts[$table]++;
            }
            $next = $page['continue_at'] ?? null;
            if ($page['has_next']) {
                if (!is_string($next) || $next === '' || isset($seen[$next])) {
                    throw new RuntimeException('Ungültiger oder wiederholter Aufsetzpunkt.');
                }
                $seen[$next] = true;
                $nextTable = apImportCursorTable($next, $token);
                if ($nextTable === $tableIndex + 1) $tableIndex++;
                elseif ($nextTable !== $tableIndex) throw new RuntimeException('NAV-Tabellenreihenfolge ungültig.');
            } elseif ($next !== null || $tableIndex !== count(AP_IMPORT_TABLES) - 1) {
                throw new RuntimeException('NAV-Export vorzeitig beendet.');
            }
            $cursor = $next;
            apImportProgress($table . ': ' . $counts[$table] . ' Zeilen geladen; has_next=' . ($page['has_next'] ? 'true' : 'false') . '.');
        } while ($cursor !== null);
        if (in_array(0, $counts, true)) throw new RuntimeException('Leere NAV-Quelltabelle.');
        $write(['complete' => $counts]);
        if (!fclose($handle)) throw new RuntimeException('Lokaler Export konnte nicht geschlossen werden.');
        $handle = null;
        if (!rename($temporary, $path)) throw new RuntimeException('Lokaler Export konnte nicht gespeichert werden.');
        apImportProgress('NAV-Export lokal gespeichert (' . filesize($path) . ' Bytes).');
    } finally {
        if (is_resource($handle)) fclose($handle);
        if (is_file($temporary)) unlink($temporary);
    }
}

function apImportCursorTable(string $cursor, string $token): int
{
    $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
    if (!is_string($decoded) || !preg_match('/^(\d+):(\d+):([a-f0-9]{64})$/', $decoded, $parts)
        || !hash_equals(hash_hmac('sha256', $parts[1] . ':' . $parts[2], $token), $parts[3])) {
        throw new RuntimeException('Ungültiger NAV-Aufsetzpunkt.');
    }
    return (int)$parts[1];
}

$paths = array_values(array_filter(array_slice($argv, 1), static fn(string $arg): bool => $arg !== '--check'));
if (count($paths) > 1) throw new InvalidArgumentException('Nur eine Exportdatei angeben.');
$path = $paths[0] ?? '';
if ($path === '') {
    $path = apImportSetting('AP_TABLES_LOCAL_FILE') ?: sys_get_temp_dir() . '/ap_tables_sync.jsonl';
    if (!str_starts_with($path, '/')) throw new RuntimeException('AP_TABLES_LOCAL_FILE muss ein absoluter Pfad sein.');
    $url = apImportSetting('AP_TABLES_EXPORT_URL');
    if ($url === '') throw new RuntimeException('AP_TABLES_EXPORT_URL fehlt.');
    apImportDownload($url, apImportSetting('AP_TABLES_SYNC_TOKEN'), $path);
}
if ($path === '' || !is_readable($path)) throw new RuntimeException('Lokale Exportdatei fehlt oder ist nicht lesbar.');
$check = in_array('--check', $argv, true);
apImportProgress('Start (' . ($check ? 'Prüfung' : 'Import') . ', ' . filesize($path) . ' Bytes).');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$started = microtime(true);
apImportProgress('Verbinde Zieldatenbank ...');
$db = apImportConnection();
$db->set_charset('utf8mb4');
apImportProgress('Zieldatenbank verbunden nach ' . round(microtime(true) - $started, 1) . ' s.');
$handle = fopen($path, 'rb');
if ($handle === false) throw new RuntimeException('Exportdatei nicht lesbar.');
$lineNumber = 0;
try {
    $header = apImportRecord($handle, $lineNumber);
    if (($header['format'] ?? '') !== 'ap-tables-v1' || ($header['tables'] ?? null) !== AP_IMPORT_TABLES) {
        throw new RuntimeException('Falsches Exportformat oder unvollständige Tabellenliste.');
    }
    apImportProgress('Dateikopf gültig, bereite temporäre Tabellen vor.');
    $counts = array_fill_keys(AP_IMPORT_TABLES, 0);
    $columns = [];
    $inserts = [];
    foreach (AP_IMPORT_TABLES as $table) {
        apImportProgress($table . ': prüfe Zielschema und lege temporäre Tabelle an ...');
        $columns[$table] = [];
        foreach ($db->query('SHOW COLUMNS FROM `' . $table . '`') as $column) $columns[$table][] = $column['Field'];
        $db->query('CREATE TEMPORARY TABLE `ap_stage_' . $table . '` LIKE `' . $table . '`');
        $fields = implode(', ', array_map(static fn(string $field): string => '`' . $field . '`', $columns[$table]));
        $placeholders = implode(', ', array_fill(0, count($columns[$table]), '?'));
        $inserts[$table] = $db->prepare('INSERT INTO `ap_stage_' . $table . '` (' . $fields . ') VALUES (' . $placeholders . ')');
        apImportProgress($table . ': temporäre Tabelle bereit.');
    }
    $complete = null;
    $currentTable = null;
    $tableStarted = microtime(true);
    while (($line = fgets($handle)) !== false) {
        $lineNumber++;
        $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($record)) throw new RuntimeException('Ungültiger Eintrag in Zeile ' . $lineNumber);
        if (array_key_exists('complete', $record)) {
            $complete = $record['complete'];
            if (fgets($handle) !== false) throw new RuntimeException('Zusätzliche Daten nach dem Exportende.');
            break;
        }
        $table = $record['table'] ?? null;
        $row = $record['row'] ?? null;
        if (!is_string($table) || !isset($counts[$table]) || !is_array($row)
            || array_keys($row) !== $columns[$table]) {
            throw new RuntimeException('Unbekannte Tabelle oder abweichendes Schema in Zeile ' . $lineNumber);
        }
        if ($table !== $currentTable) {
            if ($currentTable !== null) apImportProgress($currentTable . ': ' . $counts[$currentTable] . ' Zeilen vorbereitet in ' . round(microtime(true) - $tableStarted, 1) . ' s.');
            $currentTable = $table;
            $tableStarted = microtime(true);
            apImportProgress($table . ': beginne Einlesen.');
        }
        $values = array_values($row);
        $inserts[$table]->bind_param(str_repeat('s', count($values)), ...$values);
        $inserts[$table]->execute();
        $counts[$table]++;
        if ($counts[$table] % 1000 === 0) apImportProgress($table . ': ' . $counts[$table] . ' Zeilen vorbereitet (' . round(microtime(true) - $tableStarted, 1) . ' s).');
    }
    if ($currentTable !== null) apImportProgress($currentTable . ': ' . $counts[$currentTable] . ' Zeilen vorbereitet in ' . round(microtime(true) - $tableStarted, 1) . ' s.');
    if ($complete !== $counts || in_array(0, $counts, true)) throw new RuntimeException('Export unvollständig oder Quelltabelle leer.');
    apImportProgress('Prüfe Zeilenzahlen aller temporären Tabellen ...');
    foreach ($counts as $table => $count) {
        if ((int)$db->query('SELECT COUNT(*) FROM `ap_stage_' . $table . '`')->fetch_row()[0] !== $count) {
            throw new RuntimeException('Abweichende Anzahl in temporärer Tabelle: ' . $table);
        }
    }
    if (!$check) {
        apImportProgress('Alle Prüfungen erfolgreich; starte Transaktion.');
        $db->begin_transaction();
        try {
            foreach (AP_IMPORT_TABLES as $table) {
                $tableStarted = microtime(true);
                apImportProgress($table . ': ersetze Zieldaten ...');
                $db->query('DELETE FROM `' . $table . '`');
                $db->query('INSERT INTO `' . $table . '` SELECT * FROM `ap_stage_' . $table . '`');
                apImportProgress($table . ': ersetzt (' . $counts[$table] . ' Zeilen, ' . round(microtime(true) - $tableStarted, 1) . ' s).');
            }
            apImportProgress('Commit ...');
            $db->commit();
            apImportProgress('Commit abgeschlossen.');
        } catch (Throwable $error) {
            apImportProgress('Fehler beim Ersetzen: Rollback ...');
            $db->rollback();
            throw $error;
        }
    }
    apImportProgress('Abgeschlossen in ' . round(microtime(true) - $started, 1) . ' s.');
    echo ($check ? 'Geprüft (keine Änderungen)' : 'Importiert') . ': '
        . json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    fclose($handle);
    $db->close();
}