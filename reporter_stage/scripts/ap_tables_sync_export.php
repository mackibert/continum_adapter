<?php
declare(strict_types=1);

// dbNav: CLI to a file, or authenticated HTTP streaming for the adapter cron.

const AP_TABLES = [
    'aktionspartner_adressen',
    'aktionspartner_aktionsmaterial',
    'aktionspartner_bestellung',
    'lksk',
    'landkreise',
];

function apExportProgress(string $message): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] AP-Export: ' . $message . PHP_EOL;
    if (PHP_SAPI === 'cli') fwrite(STDERR, $line);
    else error_log(trim($line));
}

function apExportEnv(string $path): array
{
    if (!is_readable($path)) throw new RuntimeException('Konfiguration nicht lesbar: ' . $path);
    $values = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $values[trim($key)] = trim(trim($value), "\"'");
    }
    return $values;
}

function apExportSetting(array $env, array $keys, string $default = ''): string
{
    foreach ($keys as $key) if (($env[$key] ?? '') !== '') return $env[$key];
    if ($default !== '') return $default;
    throw new RuntimeException('DB-Konfiguration fehlt: ' . implode(' / ', $keys));
}

function apExportLine($handle, array $data): void
{
    $line = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    if (fwrite($handle, $line) !== strlen($line)) throw new RuntimeException('Exportdatei konnte nicht geschrieben werden.');
}

function apExportCursor(int $tableIndex, int $offset, string $secret): string
{
    $data = $tableIndex . ':' . $offset;
    return rtrim(strtr(base64_encode($data . ':' . hash_hmac('sha256', $data, $secret)), '+/', '-_'), '=');
}

function apExportPage(mysqli $db, string $secret, ?string $cursor, int $limit = 500): array
{
    $tableIndex = 0;
    $offset = 0;
    if ($cursor !== null && $cursor !== '') {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if (!is_string($decoded) || !preg_match('/^(\d+):(\d+):([a-f0-9]{64})$/', $decoded, $parts)) {
            throw new InvalidArgumentException('Ungültiger Aufsetzpunkt.');
        }
        $data = $parts[1] . ':' . $parts[2];
        if (!hash_equals(hash_hmac('sha256', $data, $secret), $parts[3])) {
            throw new InvalidArgumentException('Ungültiger Aufsetzpunkt.');
        }
        $tableIndex = (int)$parts[1];
        $offset = (int)$parts[2];
    }
    if (!isset(AP_TABLES[$tableIndex]) || $offset < 0 || $limit < 1 || $limit > 500) {
        throw new InvalidArgumentException('Ungültiger Aufsetzpunkt oder Chunk-Größe.');
    }
    $table = AP_TABLES[$tableIndex];
    $sort = match ($table) {
        'lksk' => '`blkr`',
        'landkreise' => '`BLKR`, `KREIS`, `SITZ`, `B_NR`, `B_NAME`, `UMGEBUNG`',
        'aktionspartner_aktionsmaterial', 'aktionspartner_bestellung' => implode(', ', array_map(
            static fn(array $column): string => '`' . $column['Field'] . '`',
            $db->query('SHOW COLUMNS FROM `' . $table . '`')->fetch_all(MYSQLI_ASSOC)
        )),
        default => '`ID`',
    };
    $query = $db->query("SELECT * FROM `{$table}` ORDER BY {$sort} LIMIT " . ($limit + 1) . " OFFSET {$offset}");
    $rows = [];
    while ($row = $query->fetch_assoc()) $rows[] = $row;
    $query->free();
    if ($offset === 0 && !$rows) throw new RuntimeException('Leere Quelltabelle: ' . $table);
    $sameTable = count($rows) > $limit;
    if ($sameTable) array_pop($rows);
    $nextIndex = $sameTable ? $tableIndex : $tableIndex + 1;
    $hasNext = isset(AP_TABLES[$nextIndex]);
    return [
        'format' => 'ap-tables-chunk-v1',
        'table' => $table,
        'rows' => $rows,
        'has_next' => $hasNext,
        'continue_at' => $hasNext ? apExportCursor($nextIndex, $sameTable ? $offset + count($rows) : 0, $secret) : null,
    ];
}

$envFile = getenv('AP_TABLES_NAV_ENV_FILE') ?: __DIR__ . '/../.env';
apExportProgress('Start; lese Konfiguration.');
$env = apExportEnv($envFile);
$stream = PHP_SAPI !== 'cli';
if ($stream) {
    $expected = $env['AP_TABLES_SYNC_TOKEN'] ?? '';
    $provided = $_SERVER['HTTP_X_AP_SYNC_TOKEN'] ?? '';
    if ($expected === '' || !is_string($provided) || !hash_equals($expected, $provided)
        || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(403);
        exit;
    }
    @set_time_limit(0);
}
$origin = ($env['DB_ORIGIN'] ?? '') !== '' ? '_' . $env['DB_ORIGIN'] : '';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$started = microtime(true);
apExportProgress('Verbinde Quelldatenbank ...');
$db = new mysqli(
    apExportSetting($env, ['DB_HOST_nav', 'DB_HOST_NAV', 'NAV_DB_HOST', 'DB_HOST' . $origin, 'DB_HOST']),
    apExportSetting($env, ['DB_USER_nav', 'DB_USER_NAV', 'NAV_DB_USER', 'DB_USER' . $origin, 'DB_USER']),
    apExportSetting($env, ['DB_PASS_nav', 'DB_PASS_NAV', 'NAV_DB_PASS', 'DB_PASS' . $origin, 'DB_PASS']),
    apExportSetting($env, ['DB_NAME_nav', 'DB_NAME_NAV', 'NAV_DB_NAME', 'DB_NAME' . $origin, 'DB_NAME']),
    (int)apExportSetting($env, ['DB_PORT_nav', 'DB_PORT_NAV', 'NAV_DB_PORT', 'DB_PORT' . $origin, 'DB_PORT'], '3306')
);
$db->set_charset('utf8mb4');
apExportProgress('Quelldatenbank verbunden nach ' . round(microtime(true) - $started, 1) . ' s.');
if ($stream) {
    try {
        $cursor = $_GET['continue_at'] ?? null;
        if ($cursor !== null && !is_string($cursor)) throw new InvalidArgumentException('Ungültiger Aufsetzpunkt.');
        $page = apExportPage($db, $expected, $cursor);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($page, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (InvalidArgumentException $error) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $error->getMessage()]);
    } catch (Throwable $error) {
        error_log('AP-Export: ' . $error->getMessage());
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'NAV-Export fehlgeschlagen.']);
    } finally {
        $db->close();
    }
    exit;
}
$temporary = null;
{
    $output = $argv[1] ?? '';
    if ($output === '' || !str_starts_with($output, '/')) {
        throw new InvalidArgumentException('Absoluten Exportpfad außerhalb des Webroots angeben.');
    }
    $directory = realpath(dirname($output));
    if ($directory === false || str_starts_with($directory . '/', realpath(dirname(__DIR__)) . '/')) {
        throw new InvalidArgumentException('Exportverzeichnis fehlt oder liegt im Webroot.');
    }
    if (file_exists($output) && !unlink($output)) {
        throw new RuntimeException('Alte Exportdatei konnte nicht entfernt werden.');
    }
    $temporary = $output . '.tmp';
    apExportProgress('Öffne geschützte Exportdatei ...');
    $handle = fopen($temporary, 'wb');
    if ($handle !== false && !chmod($temporary, 0600)) {
        fclose($handle);
        unlink($temporary);
        throw new RuntimeException('Exportdatei konnte nicht geschützt werden.');
    }
}
if ($handle === false) throw new RuntimeException('Exportstrom konnte nicht geöffnet werden.');
try {
    apExportLine($handle, ['format' => 'ap-tables-v1', 'tables' => AP_TABLES]);
    $counts = [];
    foreach (AP_TABLES as $table) {
        $tableStarted = microtime(true);
        apExportProgress($table . ': SELECT startet ...');
        $result = $db->query('SELECT * FROM `' . $table . '`', MYSQLI_USE_RESULT);
        apExportProgress($table . ': SELECT liefert Daten; schreibe Zeilen.');
        $counts[$table] = 0;
        while ($row = $result->fetch_assoc()) {
            apExportLine($handle, ['table' => $table, 'row' => $row]);
            $counts[$table]++;
            if ($counts[$table] % 1000 === 0) apExportProgress($table . ': ' . $counts[$table] . ' Zeilen geschrieben (' . round(microtime(true) - $tableStarted, 1) . ' s).');
        }
        $result->free();
        apExportProgress($table . ': ' . $counts[$table] . ' Zeilen abgeschlossen in ' . round(microtime(true) - $tableStarted, 1) . ' s.');
        if ($counts[$table] === 0) throw new RuntimeException('Leere Quelltabelle: ' . $table);
    }
    apExportProgress('Schreibe Abschlussdatensatz und schließe Datei ...');
    apExportLine($handle, ['complete' => $counts]);
    $closed = fclose($handle);
    $handle = null;
    if (!$closed) throw new RuntimeException('Exportdatei konnte nicht geschlossen werden.');
    apExportProgress('Veröffentliche Exportdatei ...');
    if (!rename($temporary, $output)) throw new RuntimeException('Exportdatei konnte nicht veröffentlicht werden.');
    apExportProgress('Abgeschlossen in ' . round(microtime(true) - $started, 1) . ' s.');
    echo json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    if (is_resource($handle)) fclose($handle);
    if ($temporary !== null && is_file($temporary)) unlink($temporary);
    throw $error;
} finally {
    $db->close();
}