<?php

declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';

/** Neuer Server: empfängt Aktionspartner-JSON und synchronisiert die lokale ap-Tabelle. */
const LOCAL_ENV_FILE = '/data/app/vhosts/adapter/.env';

function debugLog(string $message): void
{
    $line = '[' . date('c') . '] [receive-aktionspartner] ' . $message . PHP_EOL;
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $line);
    } else {
        error_log(rtrim($line));
    }
}

function loadEnvFile(string $file): array
{
    if (!is_readable($file)) return [];
    $values = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        $separator = strpos($line, '=');
        if ($separator === false) continue;
        $key = trim(substr($line, 0, $separator));
        $value = trim(substr($line, $separator + 1));
        if ($value !== '' && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = substr($value, 1, -1);
        }
        $values[$key] = $value;
    }
    return $values;
}

function value(array $env, array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        if (($env[$key] ?? '') !== '') return $env[$key];
        $environmentValue = getenv($key);
        if ($environmentValue !== false && $environmentValue !== '') return $environmentValue;
    }
    if ($default !== '') return $default;
    throw new RuntimeException('Fehlende Konfiguration: ' . implode(' oder ', $keys));
}

function localDb(array $env): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        value($env, ['DB_HOST_ionos', 'DB_HOST']),
        (int) value($env, ['DB_PORT_ionos', 'DB_PORT'], '3306'),
        value($env, ['DB_NAME_ionos', 'DB_DATABASE', 'DB_NAME'])
    );
    return new PDO($dsn, value($env, ['DB_USER_ionos', 'DB_USERNAME', 'DB_USER']), value($env, ['DB_PASS_ionos', 'DB_PASSWORD', 'DB_PASS']), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function localConnection(array $env): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', configValue($env, ['DB_HOST']), (int) configValue($env, ['DB_PORT'], '3306'), configValue($env, ['DB_DATABASE', 'DB_NAME']));
    return new PDO($dsn, configValue($env, ['DB_USERNAME', 'DB_USER']), configValue($env, ['DB_PASSWORD', 'DB_PASS']), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function configValue(array $env, array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        if (($env[$key] ?? '') !== '') return $env[$key];
        $value = getenv($key);
        if ($value !== false && $value !== '') return $value;
    }
    if ($default !== '') return $default;
    throw new RuntimeException('Fehlende Konfiguration: ' . implode(' oder ', $keys));
}

function readRequestBody(): string
{
    if (PHP_SAPI !== 'cli') {
        return (string) file_get_contents('php://input');
    }

    global $argv;
    if (isset($argv[1]) && $argv[1] !== '') {
        $body = @file_get_contents($argv[1]);
        if ($body === false) throw new RuntimeException('JSON-Datei konnte nicht gelesen werden: ' . $argv[1]);
        return $body;
    }

    if (function_exists('posix_isatty') && posix_isatty(STDIN)) {
        throw new RuntimeException('Kein JSON über interaktives Terminal. HTTP-POST verwenden oder CLI-Datei angeben: php receive-aktionspartner.php payload.json');
    }

    // Verhindert, dass ein versehentlicher CLI-Aufruf unbegrenzt auf STDIN wartet.
    $read = [STDIN];
    $write = null;
    $except = null;
    $ready = stream_select($read, $write, $except, 2);
    if ($ready === false || $ready === 0) {
        throw new RuntimeException('Kein JSON erhalten. HTTP-POST verwenden oder CLI-Datei angeben: php receive-aktionspartner.php payload.json');
    }
    return (string) stream_get_contents(STDIN);
}

function rowsFromPayload(mixed $payload): array
{
    if (is_array($payload) && isset($payload['rows']) && is_array($payload['rows'])) return $payload['rows'];
    if (is_array($payload) && isset($payload['data']) && is_array($payload['data'])) return $payload['data'];
    if (is_array($payload) && array_is_list($payload)) return $payload;
    throw new RuntimeException('Keine rows-Datensatzliste gefunden.');
}

try {
    $startedAt = microtime(true);
    debugLog('Start. Methode=' . ($_SERVER['REQUEST_METHOD'] ?? 'CLI'));
//    $expectedToken = getenv('BEAUFTRAGTE_SYNC_TOKEN') ?: configValue(loadEnvFile(LOCAL_ENV_FILE), ['BEAUFTRAGTE_SYNC_TOKEN']);
    $expectedToken = dhsRequiredEnv('DHS_MIGRATED_TOPICS_EVENTS_RECEIVE_AKTIONSPARTNER_PHP_A59B45F1_EXPECTEDTOKEN_1');

    $givenToken = $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '';
    debugLog('Tokenprüfung gestartet. Token vorhanden=' . ($givenToken !== '' ? 'ja' : 'nein'));
    if ($expectedToken === '' || !hash_equals($expectedToken, $givenToken)) {
        http_response_code(401);
        throw new RuntimeException('Ungültiger Synchronisations-Token.');
    }

    debugLog('Tokenprüfung erfolgreich. JSON-Body wird gelesen.');
    $rawInput = PHP_SAPI === 'cli' ? stream_get_contents(STDIN) : file_get_contents('php://input');
    debugLog('JSON-Body gelesen: ' . (is_string($rawInput) ? strlen($rawInput) : 0) . ' Bytes.');
    if (!is_string($rawInput) || trim($rawInput) === '') {
        throw new RuntimeException('Kein JSON-Request-Body erhalten.');
    }
    $payload = json_decode($rawInput, true, 512, JSON_THROW_ON_ERROR);
    debugLog('JSON erfolgreich dekodiert.');
    $rows = rowsFromPayload($payload);
    debugLog(count($rows) . ' Beauftragte im Payload erkannt.');
    debugLog('Lokale DB-Verbindung wird aufgebaut.');
    $db = localConnection(loadEnvFile(LOCAL_ENV_FILE));
    debugLog('Lokale DB-Verbindung hergestellt. Transaktion wird gestartet.');
    $db->beginTransaction();
    debugLog('DB verbunden, Transaktion gestartet. Tabelle ap wird geleert.');
    $db->exec('DELETE FROM `ap`');

    $map = ['id'=>'ID','city'=>'ORT','company1'=>'FIRMA1','company2'=>'FIRMA2','zipcode'=>'PLZ','street'=>'STRASSE','firstname'=>'VORNAME','lastname'=>'NACHNAME','salutation'=>'ANREDE','title'=>'TITEL','nameaddition'=>'NAME_ZUSATZ','salutation2'=>'BRIEFANREDE','email_present'=>'EMAIL_VORHANDEN','memberid'=>'KDNR','password'=>'PASSWORT','phone'=>'TELEFON'];
    $columns = array_map(static fn(string $column): string => '`' . $column . '`', array_keys($map));
    $insert = $db->prepare('INSERT INTO `ap` (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
    $processed = 0;
    foreach ($rows as $sourceRow) {
        if (!is_array($sourceRow)) continue;
        $values = [];
        foreach ($map as $sourceKey => $targetKey) $values[] = $sourceRow[$targetKey] ?? null;
        $insert->execute($values);
        $processed++;
        if ($processed === 1 || $processed % 25 === 0 || $processed === count($rows)) debugLog("Fortschritt: {$processed}/" . count($rows));
    }
    $message = $processed . ' Aktionspartner synchronisiert.';
    $log = $db->prepare('INSERT INTO `logbook` (`job`,`message`,`full`) VALUES (:job,:message,:full)');
    $log->execute([':job'=>'ap_sync', ':message'=>'AP synchronisiert', ':full'=>$message . ' via POST']);
    debugLog('Logeintrag geschrieben, Commit wird ausgeführt.');
    $db->commit();
    debugLog(sprintf('Erfolg. Dauer=%.3fs.', microtime(true) - $startedAt));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success'=>true, 'count'=>$processed], JSON_UNESCAPED_UNICODE) . PHP_EOL;
} catch (Throwable $error) {
    debugLog('FEHLER: ' . $error->getMessage());
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
        debugLog('Transaktion zurückgerollt.');
    }
    http_response_code(http_response_code() >= 400 ? http_response_code() : 500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success'=>false, 'error'=>$error->getMessage()], JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
