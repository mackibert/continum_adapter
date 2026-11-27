<?php
/**
 * Order Sync V6
 *
 * Optimizations over V4:
 *  1. fetchOrdersToProcess: includes pending orders with PENDING_RETRY_AFTER timeout
 *  2. BATCH_SIZE constant + LIMIT ? added to fetchOrdersToProcess query
 *  3. SELECT z.* replaced with explicit column list
 *  4. upsertOrderStatus uses static $stmt to avoid re-preparing every call
 *  5. resolveItemId has static $cache to avoid duplicate queries for same medium
 *  6. Token handling: getAccessToken() returns array with expires_at; ensureValidToken() refreshes proactively
 *  7. determineNextCsvId reads only last line via SEEK_END backwards scan
 *  8. logMessage fflush only on ERROR level
 *  9. CSV append + final upsertOrderStatus(SENT) wrapped in DB transaction
 *
 * DB-Fixes over V5:
 *  A. Transaction: upsertOrderStatus(SENT) vor appendCsvMapping — bei DB-Fehler bleibt CSV unberührt
 *  B. begin_transaction()-Rückgabewert wird geprüft und wirft RuntimeException
 *  C. static $stmt in resolveItemId/upsertOrderStatus durch thread_id gegen Verbindungswechsel gesichert
 *  D. Deduplizierung in fetchOrdersToProcess — gleiche order_id nur einmal pro Lauf
 *  E. EntityWithSameKeyExists (BC 400) wird als bereits gesendet gewertet, nicht als Fehler
 *
 * Log-Dateien:
 *  - run_log   (LOG_FILE):         Letzter Lauf vollständig — wird bei jedem Start überschrieben
 *  - success_log (SUCCESS_LOG_FILE): Nur erfolgreiche Übertragungen — wird dauerhaft angehängt
 */
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

const STATUS_PENDING = 'pending';
const STATUS_SENT    = 'sent';

const CSV_SEPARATOR = ',';
const CSV_ENCLOSURE = '"';
const CSV_ESCAPE    = '\\';

const BATCH_SIZE           = 200;   // Max orders per run
const TOKEN_REFRESH_MARGIN = 120;   // Seconds before expiry to refresh
const PENDING_RETRY_AFTER  = 300;   // Seconds: retry pending orders older than this

bootstrapEnv(__DIR__ . '/.env');
main();

function main(): void
{
    $config  = buildConfig();
    $runtime = null;
    $db      = null;

    try {
        $runtime = initRuntime($config);
        logMessage('Bestell-Sync V6 gestartet.', 'INFO', $runtime);

        $db = dbConnect($config);

        $tokenData = getAccessToken($config);
        logMessage('OAuth-Token erfolgreich geladen.', 'INFO', $runtime);

        $orders = fetchOrdersToProcess($db, $config);
        logMessage('Gefundene Kandidaten: ' . count($orders), 'INFO', $runtime);

        foreach ($orders as $row) {
            processOrder($db, $row, $tokenData, $config, $runtime);
        }

        logMessage('Bestell-Sync V6 abgeschlossen.', 'INFO', $runtime);
        echo "done\n";
    } catch (Throwable $e) {
        if (is_array($runtime)) {
            logMessage('Fataler Fehler: ' . $e->getMessage(), 'ERROR', $runtime);
        } else {
            echo '[FATAL] ' . $e->getMessage() . PHP_EOL;
        }
        echo "Fataler Fehler: " . $e->getMessage() . "\n";
    } finally {
        if ($db instanceof mysqli) {
            $db->close();
        }
        if (is_array($runtime)) {
            shutdownRuntime($runtime);
        }
    }
}

function initRuntime(array $config): array
{
    $lockFile   = $config['lock_file'];
    $lockHandle = fopen($lockFile, 'c+');
    if ($lockHandle === false) {
        throw new RuntimeException("Lock-Datei konnte nicht geöffnet werden: {$lockFile}");
    }

    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        throw new RuntimeException('Es läuft bereits ein anderer Order-Sync-Prozess.');
    }

    ftruncate($lockHandle, 0);
    fwrite($lockHandle, (string)getmypid());
    fflush($lockHandle);

    // Run-Log: wird bei jedem Start überschrieben (wb) — dokumentiert nur den letzten Lauf
    ensureParentDirectoryExists($config['log_file']);
    $logHandle = fopen($config['log_file'], 'wb');
    if ($logHandle === false) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        throw new RuntimeException("Run-Log konnte nicht geöffnet werden: {$config['log_file']}");
    }

    // Success-Log: wird dauerhaft angehängt (ab) — nur erfolgreiche Übertragungen
    ensureParentDirectoryExists($config['success_log_file']);
    $successLogHandle = fopen($config['success_log_file'], 'ab');
    if ($successLogHandle === false) {
        fclose($logHandle);
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        throw new RuntimeException("Success-Log konnte nicht geöffnet werden: {$config['success_log_file']}");
    }

    ensureCsvFileExists($config['csv_file']);

    $csvAppendHandle = fopen($config['csv_file'], 'ab');
    if ($csvAppendHandle === false) {
        fclose($logHandle);
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        throw new RuntimeException("CSV-Datei konnte nicht geöffnet werden: {$config['csv_file']}");
    }

    $nextExternalId = determineNextCsvId($config['csv_file']);

    return [
        'log_file'            => $config['log_file'],
        'log_handle'          => $logHandle,
        'success_log_file'    => $config['success_log_file'],
        'success_log_handle'  => $successLogHandle,
        'csv_file'            => $config['csv_file'],
        'csv_append_handle'   => $csvAppendHandle,
        'next_external_id'    => $nextExternalId,
        'lock_file'           => $lockFile,
        'lock_handle'         => $lockHandle,
        'debug'               => $config['debug'] ?? false,
    ];
}

function shutdownRuntime(array &$runtime): void
{
    if (isset($runtime['csv_append_handle']) && is_resource($runtime['csv_append_handle'])) {
        fclose($runtime['csv_append_handle']);
    }

    if (isset($runtime['success_log_handle']) && is_resource($runtime['success_log_handle'])) {
        fclose($runtime['success_log_handle']);
    }

    if (isset($runtime['log_handle']) && is_resource($runtime['log_handle'])) {
        fclose($runtime['log_handle']);
    }

    if (isset($runtime['lock_handle']) && is_resource($runtime['lock_handle'])) {
        @ftruncate($runtime['lock_handle'], 0);
        flock($runtime['lock_handle'], LOCK_UN);
        fclose($runtime['lock_handle']);
    }
}

function allocateNextExternalId(array &$runtime): int
{
    $id = (int)$runtime['next_external_id'];
    $runtime['next_external_id'] = $id + 1;
    return $id;
}

function bootstrapEnv(string $envFile): void
{
    if (!file_exists($envFile)) {
        return;
    }

    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException("ENV-Datei konnte nicht gelesen werden: {$envFile}");
    }

    foreach ($lines as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $key   = trim($parts[0]);
        $value = trim($parts[1]);

        if ($value !== '' && (
            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
        )) {
            $value = substr($value, 1, -1);
        }

        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key]    = $value;
            $_SERVER[$key] = $value;
        }
    }
}

function buildConfig(): array
{
    $environment = env('APP_ENV', 'stage');
    $baseDir     = env('APP_BASE_DIR', __DIR__);

    return [
        'environment' => $environment,
        'base_dir'    => $baseDir,

        'db' => [
            'host' => envRequired('DB_HOST'),
            'name' => envRequired('DB_NAME'),
            'user' => envRequired('DB_USER'),
            'pass' => envRequired('DB_PASS'),
        ],

        'oauth' => [
            'tenant_id'     => envRequired('OAUTH_TENANT_ID'),
            'client_id'     => envRequired('OAUTH_CLIENT_ID'),
            'client_secret' => envRequired('OAUTH_CLIENT_SECRET'),
            'scope'         => env('OAUTH_SCOPE', 'https://api.businesscentral.dynamics.com/.default'),
        ],

        'bc_api_url'    => envRequired('BC_API_URL'),
        'lookback_days' => (int)env('LOOKBACK_DAYS', '1'),
        'log_file'         => env('LOG_FILE', $baseDir . '/order_run.log'),
        'success_log_file' => env('SUCCESS_LOG_FILE', $baseDir . '/order_success.log'),
        'csv_file'      => env('CSV_FILE', $baseDir . '/id_map.csv'),
        'lock_file'     => env('LOCK_FILE', $baseDir . '/order.lock'),
        'debug'         => envBool('APP_DEBUG', true),

        'timeouts' => [
            'connect' => (int)env('HTTP_CONNECT_TIMEOUT', '10'),
            'request' => (int)env('HTTP_TIMEOUT', '30'),
        ],
    ];
}

function env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}

function envRequired(string $key): string
{
    $value = env($key);
    if ($value === null || $value === '') {
        throw new RuntimeException("Fehlende Pflicht-Konfiguration: {$key}");
    }
    return $value;
}

function envBool(string $key, bool $default = false): bool
{
    $value = env($key);
    if ($value === null) {
        return $default;
    }
    return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
}

function dbConnect(array $config): mysqli
{
    $db = new mysqli(
        $config['db']['host'],
        $config['db']['user'],
        $config['db']['pass'],
        $config['db']['name']
    );

    if ($db->connect_error) {
        throw new RuntimeException(
            'DB-Verbindung fehlgeschlagen (' . $db->connect_errno . '): ' . $db->connect_error
        );
    }

    $db->set_charset('utf8mb4');
    return $db;
}

// FIX 1, 2, 3: includes pending with retry timeout, adds LIMIT, uses explicit column list
function fetchOrdersToProcess(mysqli $db, array $config): array
{
    $lookbackDays = max(1, (int)$config['lookback_days']);
    $startDate    = date('Y-m-d 00:00:00', strtotime('-' . $lookbackDays . ' day'));
    $batchSize    = BATCH_SIZE;
    $retryAfter   = PENDING_RETRY_AFTER;

    $sql = "
        SELECT
            z.id, z.identifikation, z.medium, z.mediumcodierung,
            z.adresszusatz, z.konto, z.firmaprivat, z.email, z.blz,
            z.betrag, z.bearbeitet, z.bank, z.zahlungsmethode,
            z.weitere_bestellungen, z.vorname, z.titel, z.street_alt,
            z.strasse, z.plz_alt, z.plz, z.ort_alt, z.ort, z.nachname,
            z.mnr, z.land_alt, z.land, z.kontoinhaber, z.institution,
            z.anzahlprivate, z.anrede
        FROM z2 z
        LEFT JOIN orderstatus os ON os.order_id = z.id
        WHERE z.`timestamp` >= ?
          AND (
            os.order_id IS NULL
            OR os.status LIKE 'error%'
            OR (os.status = 'pending' AND os.updated_at <= DATE_SUB(NOW(), INTERVAL ? SECOND))
          )
        ORDER BY z.id ASC
        LIMIT ?
    ";

    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare fetchOrdersToProcess fehlgeschlagen: ' . $db->error);
    }

    $stmt->bind_param('sii', $startDate, $retryAfter, $batchSize);

    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Execute fetchOrdersToProcess fehlgeschlagen: ' . $stmt->error);
    }

    $result = $stmt->get_result();
    $rows   = [];

    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }

    $stmt->close();

    // Deduplizierung: falls z2 mehrere Zeilen mit gleicher id existieren oder der
    // JOIN Duplikate erzeugt, darf jede order_id nur einmal pro Lauf verarbeitet werden.
    $seen   = [];
    $unique = [];
    foreach ($rows as $row) {
        $rowId = (int)($row['id'] ?? 0);
        if ($rowId > 0 && !isset($seen[$rowId])) {
            $seen[$rowId] = true;
            $unique[]     = $row;
        }
    }

    return $unique;
}

// FIX 5: static $cache to avoid duplicate queries for same medium
// FIX C: thread_id-Guard stellt sicher, dass $stmt zur aktiven Verbindung gehört
function resolveItemId(mysqli $db, string $mediumName): ?string
{
    static $stmt     = null;
    static $cache    = [];
    static $threadId = null;

    if (array_key_exists($mediumName, $cache)) {
        return $cache[$mediumName];
    }

    if (!$stmt instanceof mysqli_stmt || $db->thread_id !== $threadId) {
        $sql      = "SELECT item_id FROM item WHERE name LIKE ? ORDER BY item_id ASC LIMIT 1";
        $stmt     = $db->prepare($sql);
        $threadId = $db->thread_id;

        if (!$stmt) {
            throw new RuntimeException('Prepare resolveItemId fehlgeschlagen: ' . $db->error);
        }
    }

    $like = $mediumName . '%';
    $stmt->bind_param('s', $like);

    if (!$stmt->execute()) {
        throw new RuntimeException('Execute resolveItemId fehlgeschlagen: ' . $stmt->error);
    }

    $result          = $stmt->get_result();
    $row             = $result->fetch_assoc();
    $itemId          = $row['item_id'] ?? null;
    $cache[$mediumName] = $itemId;

    return $itemId;
}

// FIX 4: static $stmt to avoid re-preparing every call
// FIX C: thread_id-Guard stellt sicher, dass $stmt zur aktiven Verbindung gehört
function upsertOrderStatus(
    mysqli $db,
    int $orderId,
    string $sourceIdentifikation,
    ?int $externalMapId,
    string $status,
    ?int $httpCode = null,
    ?string $responseBody = null,
    ?string $errorMessage = null
): void {
    static $stmt     = null;
    static $threadId = null;

    if (!$stmt instanceof mysqli_stmt || $db->thread_id !== $threadId) {
        $sql = "
            INSERT INTO orderstatus
                (order_id, identifikation, external_id, status, http_code, response_body, error_message, updated_at)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
            ON DUPLICATE KEY UPDATE
                identifikation = VALUES(identifikation),
                external_id    = VALUES(external_id),
                status         = VALUES(status),
                http_code      = VALUES(http_code),
                response_body  = VALUES(response_body),
                error_message  = VALUES(error_message),
                updated_at     = CURRENT_TIMESTAMP
        ";

        $stmt     = $db->prepare($sql);
        $threadId = $db->thread_id;
        if (!$stmt) {
            throw new RuntimeException('Prepare upsertOrderStatus fehlgeschlagen: ' . $db->error);
        }
    }

    $httpCodeStr = $httpCode !== null ? (string)$httpCode : null;

    $stmt->bind_param(
        'isissss',
        $orderId,
        $sourceIdentifikation,
        $externalMapId,
        $status,
        $httpCodeStr,
        $responseBody,
        $errorMessage
    );

    if (!$stmt->execute()) {
        throw new RuntimeException('Execute upsertOrderStatus fehlgeschlagen: ' . $stmt->error);
    }
}

// FIX 6: processOrder accepts array &$tokenData, calls ensureValidToken before HTTP call
function processOrder(
    mysqli $db,
    array $row,
    array &$tokenData,
    array $config,
    array &$runtime
): void {
    $orderId              = (int)($row['id'] ?? 0);
    $sourceIdentifikation = trim((string)($row['identifikation'] ?? ''));

    try {
        if ($orderId <= 0) {
            throw new RuntimeException('Ungültige Order-ID.');
        }

        if (isAlreadySuccessfullySent($db, $sourceIdentifikation)) {
            logMessage(
                "Order {$orderId} (Identifikation '{$sourceIdentifikation}') bereits erfolgreich übertragen (http_code < 300) — überspringe.",
                'INFO',
                $runtime
            );
            return;
        }

        $externalMapId = allocateNextExternalId($runtime);

        upsertOrderStatus(
            $db,
            $orderId,
            $sourceIdentifikation,
            $externalMapId,
            STATUS_PENDING
        );

        $itemId = resolveItemId($db, (string)($row['medium'] ?? ''));
        if ($itemId === null) {
            throw new RuntimeException(
                "Kein item_id-Treffer für medium '" . (string)($row['medium'] ?? '') . "'"
            );
        }

        $payload     = buildPayload($row, $itemId);
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($payloadJson === false) {
            throw new RuntimeException('JSON-Fehler: ' . json_last_error_msg());
        }

        logMessage("Sende Order {$orderId} mit externer Mapping-ID {$externalMapId}.", 'INFO', $runtime);

        // Refresh token proactively before HTTP call (outside transaction)
        ensureValidToken($tokenData, $config);

        $apiResult = sendOrderToBusinessCentral($payloadJson, $tokenData['access_token'], $config);

        if ($apiResult['httpCode'] >= 400) {
            // FIX E: BC meldet 400 + EntityWithSameKeyExists → Order ist bereits in BC vorhanden.
            // Als SENT behandeln statt als Fehler, damit der Retry-Loop endet.
            if (isAlreadyExistsError($apiResult['responseBody'])) {
                logMessage(
                    "Order {$orderId} bereits in BC vorhanden (EntityWithSameKeyExists) — markiere als gesendet.",
                    'INFO',
                    $runtime
                );

                if (!$db->begin_transaction()) {
                    throw new RuntimeException('DB-Transaktion konnte nicht gestartet werden: ' . $db->error);
                }
                try {
                    upsertOrderStatus(
                        $db,
                        $orderId,
                        $sourceIdentifikation,
                        $externalMapId,
                        STATUS_SENT,
                        $apiResult['httpCode'],
                        truncateText($apiResult['responseBody'], 60000),
                        null
                    );

                    appendCsvMapping(
                        $runtime['csv_append_handle'],
                        $externalMapId,
                        $sourceIdentifikation,
                        $orderId
                    );

                    $db->commit();
                } catch (Throwable $txEx) {
                    $db->rollback();
                    throw $txEx;
                }

                logSuccess(
                    $runtime,
                    $orderId,
                    $externalMapId,
                    $sourceIdentifikation,
                    (string)($row['medium'] ?? ''),
                    $apiResult['httpCode'],
                    true
                );
                logMessage("Order {$orderId} erfolgreich abgeschlossen (bereits vorhanden).", 'INFO', $runtime);
                return;
            }

            upsertOrderStatus(
                $db,
                $orderId,
                $sourceIdentifikation,
                $externalMapId,
                'error ' . $apiResult['httpCode'],
                $apiResult['httpCode'],
                truncateText($apiResult['responseBody'], 60000),
                'HTTP-Fehler beim Senden'
            );

            logMessage(
                "Order {$orderId} fehlgeschlagen mit HTTP {$apiResult['httpCode']}: "
                . truncateText($apiResult['responseBody'], 500),
                'ERROR',
                $runtime
            );
            return;
        }

        // FIX A+B: DB-Write vor CSV — bei DB-Fehler → Rollback, CSV bleibt unberührt.
        // Reihenfolge umgekehrt gegenüber V5: erst upsertOrderStatus, dann appendCsvMapping.
        // Schlägt begin_transaction() fehl, wird sofort eine Exception geworfen.
        if (!$db->begin_transaction()) {
            throw new RuntimeException('DB-Transaktion konnte nicht gestartet werden: ' . $db->error);
        }
        try {
            upsertOrderStatus(
                $db,
                $orderId,
                $sourceIdentifikation,
                $externalMapId,
                STATUS_SENT,
                $apiResult['httpCode'],
                truncateText($apiResult['responseBody'], 60000),
                null
            );

            appendCsvMapping(
                $runtime['csv_append_handle'],
                $externalMapId,
                $sourceIdentifikation,
                $orderId
            );

            $db->commit();
        } catch (Throwable $txEx) {
            $db->rollback();
            throw $txEx;
        }

        logSuccess(
            $runtime,
            $orderId,
            $externalMapId,
            $sourceIdentifikation,
            (string)($row['medium'] ?? ''),
            $apiResult['httpCode'],
            false
        );
        logMessage("Order {$orderId} erfolgreich gesendet.", 'INFO', $runtime);
    } catch (Throwable $e) {
        try {
            upsertOrderStatus(
                $db,
                $orderId,
                $sourceIdentifikation,
                null,
                'error',
                null,
                null,
                truncateText($e->getMessage(), 1000)
            );
        } catch (Throwable $nested) {
            logMessage(
                "Fehler beim Schreiben des Fehlerstatus für Order {$orderId}: " . $nested->getMessage(),
                'ERROR',
                $runtime
            );
        }

        logMessage("Order {$orderId} abgebrochen: " . $e->getMessage(), 'ERROR', $runtime);
    }
}

function isAlreadySuccessfullySent(mysqli $db, string $identifikation): bool
{
    $sql  = "SELECT 1 FROM orderstatus WHERE identifikation = ? AND http_code IS NOT NULL AND http_code < 300 LIMIT 1";
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare isAlreadySuccessfullySent fehlgeschlagen: ' . $db->error);
    }

    $stmt->bind_param('s', $identifikation);

    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Execute isAlreadySuccessfullySent fehlgeschlagen: ' . $err);
    }

    $result = $stmt->get_result();
    $found  = $result->num_rows > 0;
    $stmt->close();

    return $found;
}

function isAlreadyExistsError(?string $responseBody): bool
{
    if ($responseBody === null || $responseBody === '') {
        return false;
    }

    $data = json_decode($responseBody, true);
    $code = $data['error']['code'] ?? '';

    return $code === 'Internal_EntityWithSameKeyExists';
}

function buildPayload(array $row, string $itemId): array
{
    $firma = ((string)($row['firmaprivat'] ?? '') === '<br>') ? '' : (string)($row['firmaprivat'] ?? '');

    $payload = [
        'id'                  => (int)($row['id'] ?? 0),
        'adresszusatz'        => (string)($row['adresszusatz'] ?? ''),
        'iban'                => (string)($row['konto'] ?? ''),
        'firmaprivat'         => $firma,
        'email'               => (string)($row['email'] ?? ''),
        'dublett'             => '',
        'blz'                 => (string)($row['blz'] ?? ''),
        'bic'                 => '',
        'betrag'              => (float)($row['betrag'] ?? 0),
        'bearbeitet'          => (string)($row['bearbeitet'] ?? ''),
        'bank'                => (string)($row['bank'] ?? ''),
        'zahlungsmethode'     => (string)($row['zahlungsmethode'] ?? ''),
        'weitereBestellungen' => (string)($row['weitere_bestellungen'] ?? ''),
        'vorname'             => (string)($row['vorname'] ?? ''),
        'titel'               => (string)($row['titel'] ?? ''),
        'strasseAlt'          => (string)($row['street_alt'] ?? ''),
        'strasse'             => (string)($row['strasse'] ?? ''),
        'plzAlt'              => (string)($row['plz_alt'] ?? ''),
        'plz'                 => (string)($row['plz'] ?? ''),
        'ortAlt'              => (string)($row['ort_alt'] ?? ''),
        'ort'                 => (string)($row['ort'] ?? ''),
        'nachname'            => (string)($row['nachname'] ?? ''),
        'mnr'                 => (string)($row['mnr'] ?? ''),
        'mitgliedchecked'     => (string)($row['mnr'] ?? ''),
        'medium'              => mb_substr((string)($row['mediumcodierung'] ?? ''), 0, 19),
        'mediumcodierung'     => $itemId,
        'landAlt'             => (string)($row['land_alt'] ?? ''),
        'land'                => (string)($row['land'] ?? ''),
        'kontoinhaber'        => (string)($row['kontoinhaber'] ?? ''),
        'konto'               => (string)($row['konto'] ?? ''),
        'institution'         => (string)($row['institution'] ?? ''),
        'identifikation'      => (string)($row['identifikation'] ?? ''),
        'anzahl'              => (string)($row['anzahlprivate'] ?? ''),
        'anrede'              => (string)($row['anrede'] ?? ''),
    ];

    if (strtoupper(trim($payload['zahlungsmethode'])) === 'VORKASSE') {
        $payload['kontoinhaber'] = '';
        $payload['iban']         = '';
        $payload['konto']        = '';
    }

    array_walk_recursive($payload, static function (&$value): void {
        if (is_string($value)) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252');
        }
    });

    return $payload;
}

// FIX 6: getAccessToken() now returns array with access_token and expires_at
function getAccessToken(array $config): array
{
    $tokenUrl = 'https://login.microsoftonline.com/' . $config['oauth']['tenant_id'] . '/oauth2/v2.0/token';

    $ch = curl_init($tokenUrl);
    if ($ch === false) {
        throw new RuntimeException('curl_init für Token fehlgeschlagen.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => $config['oauth']['client_id'],
            'client_secret' => $config['oauth']['client_secret'],
            'scope'         => $config['oauth']['scope'],
        ]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_CONNECTTIMEOUT => $config['timeouts']['connect'],
        CURLOPT_TIMEOUT        => $config['timeouts']['request'],
    ]);

    $response = curl_exec($ch);

    if ($response === false) {
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        throw new RuntimeException("Token-Request fehlgeschlagen ({$errno}): {$error}");
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 400) {
        throw new RuntimeException("Token-Request lieferte HTTP {$httpCode}: {$response}");
    }

    $data = json_decode($response, true);
    if (!is_array($data) || empty($data['access_token'])) {
        throw new RuntimeException('Kein Access Token erhalten: ' . $response);
    }

    $expiresIn = isset($data['expires_in']) ? (int)$data['expires_in'] : 3600;

    return [
        'access_token' => (string)$data['access_token'],
        'expires_at'   => time() + $expiresIn - 60,
    ];
}

// FIX 6: ensureValidToken refreshes token when within TOKEN_REFRESH_MARGIN seconds of expiry
function ensureValidToken(array &$tokenData, array $config): void
{
    if (time() >= $tokenData['expires_at'] - TOKEN_REFRESH_MARGIN) {
        $tokenData = getAccessToken($config);
    }
}

function sendOrderToBusinessCentral(string $payloadJson, string $accessToken, array $config): array
{
    $ch = curl_init($config['bc_api_url']);
    if ($ch === false) {
        throw new RuntimeException('curl_init für Order-Request fehlgeschlagen.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payloadJson,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
            'Authorization: Bearer ' . $accessToken,
        ],
        CURLOPT_CONNECTTIMEOUT => $config['timeouts']['connect'],
        CURLOPT_TIMEOUT        => $config['timeouts']['request'],
    ]);

    $responseBody = curl_exec($ch);

    if ($responseBody === false) {
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        throw new RuntimeException("cURL Fehler ({$errno}): {$error}");
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'httpCode'     => $httpCode,
        'responseBody' => $responseBody,
    ];
}

function ensureCsvFileExists(string $csvFile): void
{
    if (file_exists($csvFile)) {
        return;
    }

    ensureParentDirectoryExists($csvFile);

    $fh = fopen($csvFile, 'wb');
    if ($fh === false) {
        throw new RuntimeException("CSV-Datei konnte nicht angelegt werden: {$csvFile}");
    }

    fputcsv($fh, ['external_id', 'identifikation', 'order_id'], CSV_SEPARATOR, CSV_ENCLOSURE, CSV_ESCAPE);
    fclose($fh);
}

// FIX 7: reads only the last line via SEEK_END backwards scan
function determineNextCsvId(string $csvFile): int
{
    $fh = fopen($csvFile, 'rb');
    if ($fh === false) {
        throw new RuntimeException("CSV-Datei konnte nicht gelesen werden: {$csvFile}");
    }

    $fileSize = fstat($fh)['size'] ?? 0;

    // File too small to have data beyond header
    if ($fileSize === 0) {
        fclose($fh);
        return 1;
    }

    // Seek backwards from end, skipping trailing newlines, to find last complete line
    $pos = $fileSize - 1;

    // Skip trailing newlines/carriage returns
    while ($pos >= 0) {
        fseek($fh, $pos, SEEK_SET);
        $char = fread($fh, 1);
        if ($char !== "\n" && $char !== "\r") {
            break;
        }
        $pos--;
    }

    if ($pos < 0) {
        // File contains only newlines
        fclose($fh);
        return 1;
    }

    // Now walk backwards to find the start of this last line
    $lineEnd = $pos + 1;
    while ($pos > 0) {
        fseek($fh, $pos - 1, SEEK_SET);
        $char = fread($fh, 1);
        if ($char === "\n") {
            break;
        }
        $pos--;
    }

    $lineStart = $pos;
    fseek($fh, $lineStart, SEEK_SET);
    $lastLine = fread($fh, $lineEnd - $lineStart);
    fclose($fh);

    if ($lastLine === false || trim($lastLine) === '') {
        return 1;
    }

    $fields = str_getcsv(trim($lastLine), CSV_SEPARATOR, CSV_ENCLOSURE, CSV_ESCAPE);

    // If the first field is the header value or not numeric, return 1
    if (!isset($fields[0]) || !is_numeric($fields[0])) {
        return 1;
    }

    return (int)$fields[0] + 1;
}

function appendCsvMapping($csvHandle, int $externalId, string $identifikation, int $orderId): void
{
    if (!is_resource($csvHandle)) {
        throw new RuntimeException('Ungültiger CSV-Handle.');
    }

    if (!flock($csvHandle, LOCK_EX)) {
        throw new RuntimeException('CSV-Datei konnte nicht exklusiv gelockt werden.');
    }

    try {
        if (fseek($csvHandle, 0, SEEK_END) !== 0) {
            throw new RuntimeException('CSV-Datei konnte nicht ans Ende positioniert werden.');
        }

        $ok = fputcsv(
            $csvHandle,
            [$externalId, $identifikation, $orderId],
            CSV_SEPARATOR,
            CSV_ENCLOSURE,
            CSV_ESCAPE
        );

        if ($ok === false) {
            throw new RuntimeException('CSV-Mapping konnte nicht geschrieben werden.');
        }

        fflush($csvHandle);
    } finally {
        flock($csvHandle, LOCK_UN);
    }
}

function logSuccess(
    array  &$runtime,
    int    $orderId,
    int    $externalMapId,
    string $identifikation,
    string $medium,
    int    $httpCode,
    bool   $alreadyExisted = false
): void {
    $date  = date('Y-m-d H:i:s');
    $flag  = $alreadyExisted ? 'already_existed' : 'new';
    $entry = "[{$date}][SENT] order={$orderId} ext={$externalMapId}"
           . " ident={$identifikation} medium={$medium}"
           . " http={$httpCode} ({$flag})\n";

    if (isset($runtime['success_log_handle']) && is_resource($runtime['success_log_handle'])) {
        fwrite($runtime['success_log_handle'], $entry);
        fflush($runtime['success_log_handle']);
    }
}

// FIX 8: fflush only on ERROR level
function logMessage(string $message, string $level = 'INFO', ?array $runtime = null): void
{
    $date  = date('Y-m-d H:i:s');
    $entry = "[{$date}][{$level}] {$message}\n";

    echo $entry;

    if ($runtime !== null && isset($runtime['log_handle']) && is_resource($runtime['log_handle'])) {
        fwrite($runtime['log_handle'], $entry);
        if ($level === 'ERROR') {
            fflush($runtime['log_handle']);
        }
        return;
    }

    error_log($entry, 3, __DIR__ . '/order.log');
}

function truncateText(?string $text, int $maxLen): ?string
{
    if ($text === null) {
        return null;
    }

    if (mb_strlen($text) <= $maxLen) {
        return $text;
    }

    return mb_substr($text, 0, $maxLen);
}

function ensureParentDirectoryExists(string $file): void
{
    $dir = dirname($file);
    if (is_dir($dir)) {
        return;
    }

    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Verzeichnis konnte nicht angelegt werden: {$dir}");
    }
}
