<?php

declare(strict_types=1);

/**
 * Empfängt JSON-Beauftragte per POST und synchronisiert die lokale ba-Tabelle.
 * Als Web-Endpunkt auf dem neuen Server deployen.
 */

const LOCAL_ENV_FILE = __DIR__ . '/../backend/.env';

function debugLog(string $message): void
{
    $line = '[' . date('c') . '] [receive-beauftragte] ' . $message . PHP_EOL;
    error_log(rtrim($line));
    if (PHP_SAPI === 'cli') fwrite(STDERR, $line);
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

function localConnection(array $env): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', configValue($env, ['DB_HOST']), (int) configValue($env, ['DB_PORT'], '3306'), configValue($env, ['DB_DATABASE', 'DB_NAME']));
    return new PDO($dsn, configValue($env, ['DB_USERNAME', 'DB_USER']), configValue($env, ['DB_PASSWORD', 'DB_PASS']), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function rowsFromPayload(mixed $payload): array
{
    if (is_array($payload) && isset($payload['rows']) && is_array($payload['rows'])) return $payload['rows'];
    if (is_array($payload) && isset($payload['data']) && is_array($payload['data'])) return $payload['data'];
    if (is_array($payload) && array_is_list($payload)) return $payload;
    throw new RuntimeException('Keine Datensatzliste in rows, data oder als Array gefunden.');
}

try {
    $startedAt = microtime(true);
    debugLog('Start. Methode=' . ($_SERVER['REQUEST_METHOD'] ?? 'CLI'));
    $expectedToken = getenv('BEAUFTRAGTE_SYNC_TOKEN') ?: configValue(loadEnvFile(LOCAL_ENV_FILE), ['BEAUFTRAGTE_SYNC_TOKEN']);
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
    debugLog('Tabelle ba wird geleert.');
    $db->exec('DELETE FROM `ba`');
    debugLog('Tabelle ba geleert. Insert-Statement wird vorbereitet.');

    $insert = $db->prepare('INSERT INTO `ba` (`baid`,`memberid`,`salutation`,`title`,`firstname`,`lastname`,`company1`,`company2`,`zipcode`,`city`,`street`,`phone`,`fax`,`mobile`,`email`,`country`,`password`,`role`,`status`,`streetno`,`userid`,`addressaddition`,`maincontact`,`plzliste`) VALUES (:baid,:memberid,:salutation,:title,:firstname,:lastname,:company1,:company2,:zipcode,:city,:street,:phone,:fax,:mobile,:email,:country,:password,:role,:status,:streetno,:userid,:addressaddition,:maincontact,:plzliste)');
    $processed = 0;
    foreach ($rows as $index => $row) {
        if (!is_array($row)) continue;
        $email = trim((string) ($row['EMAIL'] ?? ''));
        $number = trim((string) ($row['B_NR'] ?? ''));
        $insert->execute([
            ':baid' => $row['B_NR'] ?? null, ':memberid' => $row['KDNR'] ?? null, ':salutation' => $row['ANR'] ?? null, ':title' => $row['TITEL'] ?? null,
            ':firstname' => $row['VORNAME'] ?? null, ':lastname' => $row['NACHNAME'] ?? null, ':company1' => $row['FIRMBEZ1'] ?? null, ':company2' => $row['FIRMBEZ2'] ?? null,
            ':zipcode' => $row['PLZ_N'] ?? null, ':city' => $row['ORT'] ?? null, ':street' => $row['STRASSE'] ?? null, ':phone' => $row['TELEFON'] ?? null,
            ':fax' => $row['FAX'] ?? null, ':mobile' => $row['HANDY'] ?? null, ':email' => $email !== '' ? $email : (string) ($row['KDNR'] ?? ''),
            ':country' => '', ':password' => strlen($number) < 4 ? str_pad($number, 4, '0', STR_PAD_LEFT) : $number,
            ':role' => '', ':status' => '', ':streetno' => '', ':userid' => '', ':addressaddition' => '', ':maincontact' => '', ':plzliste' => '',
        ]);
        $processed++;
        if ($processed === 1 || $processed % 25 === 0 || $processed === count($rows)) {
            debugLog("Fortschritt: {$processed}/" . count($rows) . ' Datensätze eingefügt.');
        }
    }
    debugLog('Alle Datensätze eingefügt. Logeintrag wird geschrieben.');
    $message = sprintf('%d Beauftragte synchronisiert.', count($rows));
    $log = $db->prepare('INSERT INTO `logbook` (`job`,`message`,`full`) VALUES (:job,:message,:full)');
    $log->execute([':job' => 'ba_sync', ':message' => 'BA synchronisiert', ':full' => $message . ' via POST']);
    debugLog('Logeintrag geschrieben. Commit wird ausgeführt.');
    $db->commit();
    debugLog(sprintf('Synchronisation erfolgreich. Dauer=%.3fs.', microtime(true) - $startedAt));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'count' => count($rows)], JSON_UNESCAPED_UNICODE) . PHP_EOL;
} catch (Throwable $error) {
    debugLog('FEHLER: ' . $error->getMessage());
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) $db->rollBack();
    debugLog('Transaktion zurückgerollt bzw. keine aktive Transaktion.');
    http_response_code(http_response_code() >= 400 ? http_response_code() : 500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $error->getMessage()], JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
