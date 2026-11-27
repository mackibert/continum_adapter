<?php
/**
 * Order Sync V6
 *
 * Optimizations over V4:
 *  1. fetchOrdersToProcess: includes pending orders with PENDING_RETRY_AFTER timeout
 *  2. BATCH_SIZE constant + LIMIT ? added to fetchOrdersToProcess query
 *  3. SELECT z.* replaced with explicit column list
 *  4. upsertOrderStatus uses static $stmt to avoid re-preparing every call
 *  5. resolveOrderArticle caches article lookups by medium and mediumcodierung
 *  6. Token handling: getAccessToken() returns array with expires_at; ensureValidToken() refreshes proactively
 *  7. determineNextCsvId reads only last line via SEEK_END backwards scan
 *  8. logMessage fflush only on ERROR level
 *  9. CSV append + final upsertOrderStatus(SENT) wrapped in DB transaction
 *
 * DB-Fixes over V5:
 *  A. Transaction: upsertOrderStatus(SENT) vor appendCsvMapping — bei DB-Fehler bleibt CSV unberührt
 *  B. begin_transaction()-Rückgabewert wird geprüft und wirft RuntimeException
 *  C. Prepared Statements in resolveOrderArticle/upsertOrderStatus gegen Verbindungswechsel gesichert
 *  D. Deduplizierung in fetchOrdersToProcess — gleiche order_id nur einmal pro Lauf
 *  E. EntityWithSameKeyExists (BC 400) wird als bereits gesendet gewertet, nicht als Fehler
 *  F. isAlreadySuccessfullySent-Skip schreibt jetzt STATUS_SENT (http_code=0) für die konkrete
 *     order_id, sodass fetchOrdersToProcess sie nicht bei jedem Lauf erneut selektiert
 *
 * Log-Dateien:
 *  - run_log   (LOG_FILE):         Letzter Lauf vollständig — wird bei jedem Start überschrieben
 *  - success_log (SUCCESS_LOG_FILE): Nur erfolgreiche Übertragungen — wird dauerhaft angehängt
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Aufruf / Betriebsarten
 * ─────────────────────────────────────────────────────────────────────────────
 * Es wird IMMER der vollständige Lebenszyklus durchlaufen (queued → transmitting →
 * sent/error) und je übertragener Order der an BC gesendete Request sowie dessen
 * Antwort in orderstatus gespeichert (Spalten request_body / response_body).
 *
 *  1) Standard-Lookback (Cron):       php order.php
 *       Überträgt offene/fehlerhafte Orders der letzten LOOKBACK_DAYS, überspringt
 *       bereits erfolgreich gesendete.
 *
 *  2) Gezielte Einzel-/Mehrfach-Übertragung (CLI ODER Backend):
 *       php order.php --order-ids=123,124        (eine oder mehrere z2.id)
 *       php order.php --identifikation=B2020-1,B2020-2
 *     Optional mit Force (auch bereits gesendete erneut übertragen):
 *       php order.php --order-ids=123 --force-ids
 *     → Es werden AUSSCHLIESSLICH die angegebenen Orders übertragen, niemals mehr.
 *       (Backend-Äquivalent: Env ORDER_SYNC_ORDER_IDS / ORDER_SYNC_IDENTIFIKATION,
 *        Force über ORDER_SYNC_FORCE=1.)
 *
 *  3) Force-Lookback (nur Cron, bewusst):  php order.php --force
 *       Überträgt ALLE Orders im Lookback erneut — egal welcher Status. Wird NIE aus
 *       dem Web-Kontext ausgelöst (Backend nutzt --force-ids bzw. ORDER_SYNC_FORCE,
 *       die den Lookback nicht scharf schalten).
 *
 *  4) ID-Range: php order.php --id-from=17319102 --id-to=17320236
 *       Beide Grenzen inklusive; bereits erfolgreich gesendete Orders bleiben ausgeschlossen.
 *  5) Datumsrange: php order.php --date-from=2026-09-28T12:00 --date-to=2026-09-30T00:00
 *       Anfang inklusive, Ende exklusiv (DB-Zeit); auch YYYY-MM-DD ist erlaubt.
 *  6) Lookback einmalig: php order.php --lookback-days=2
 *
 * Throttle: Zwischen zwei BC-Requests wird BC_MIN_INTERVAL_SECONDS (Default 5)
 * eingehalten — prozessübergreifend (siehe bcThrottle).
 *
 * Robustheit:
 *  - Versuchslimit: Nach MAX_ATTEMPTS Übermittlungsversuchen (gezählt über orderstatus_log)
 *    erhält eine Order den Terminal-Status 'aborted' und wird vom automatischen Sync NICHT
 *    mehr selektiert (verhindert Endlosschleifen). Erneuter Versuch nur per Force-Sync
 *    (--force-ids / ORDER_SYNC_FORCE bzw. --order-ids --force).
 *  - Kandidaten-Selektion OHNE JOIN auf orderstatus (append-only!) — EXISTS-Subqueries,
 *    eine Zeile je z2.id; sonst würde das LIMIT durch Status-Duplikate gefüllt.
 *  - Historie: pruneOrderStatusHistory begrenzt orderstatus je Order auf HISTORY_KEEP Zeilen
 *    (orderstatus_log als Audit bleibt vollständig).
 */
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

const STATUS_QUEUED       = 'queued';       // Zur Übermittlung vorgemerkt
const STATUS_TRANSMITTING = 'transmitting'; // Wird übermittelt
const STATUS_SENT         = 'sent';         // Erfolgreich übertragen
const STATUS_ERROR        = 'error';        // Fehler (Fehlergrund in error_message)
const STATUS_RETRY        = 'retry';        // Erneuter Versuch
const STATUS_ABORTED      = 'aborted';      // Terminal: Versuchslimit erreicht, kein weiterer Versuch
const STATUS_EXCLUDED     = 'excluded';     // Terminal: Absender-E-Mail von Übertragung ausgeschlossen
const STATUS_INCOMPLETE   = 'incomplete';   // Terminal: Besteller-Pflichtdaten fehlen, nicht übertragen

const CSV_SEPARATOR = ',';
const CSV_ENCLOSURE = '"';
const CSV_ESCAPE    = '\\';

const BATCH_SIZE           = 200;   // Max orders per run
const TOKEN_REFRESH_MARGIN = 120;   // Seconds before expiry to refresh
const PENDING_RETRY_AFTER  = 300;   // Seconds: retry pending orders older than this
const MAX_ATTEMPTS         = 5;     // Max. Übermittlungsversuche je Order, danach Status 'aborted'
const HISTORY_KEEP         = 25;    // orderstatus-Historie je Order auf max. N Zeilen begrenzen

// E-Mail-Adressen, deren Bestellungen NIEMALS an die Schnittstelle übertragen werden
// (z. B. interne Test-/Mitarbeiter-Bestellungen). Abgleich case-insensitive, getrimmt.
const EXCLUDED_EMAILS = [
    'schramm@objectix.de',
    'merz@herzstiftung.de',
    'stroebel@herzstiftung.de',
    'thevis@herzstiftung.de',
    'lari.thevis@gmx.de'
];

// Empfänger der Info-Mail bei Bestellungen ohne Besteller-Pflichtdaten
// (Vorname, Nachname, Strasse, Ort). Diese Bestellungen werden NICHT übertragen.
const INCOMPLETE_NOTIFY_EMAIL = 'schramm@objectix.de';

// Pflichtfelder des Bestellers (Label => z2-Spalte). Fehlt eines davon, wird die
// Bestellung nicht an die Schnittstelle geliefert, sondern per Mail gemeldet.
const REQUIRED_CUSTOMER_FIELDS = [
    'Vorname'  => 'vorname',
    'Nachname' => 'nachname',
    'Strasse'  => 'strasse',
    'Ort'      => 'ort',
];

// Standard-Ziel-Schnittstelle: Produktion (DHS_PRD). Wird verwendet, sofern nicht per
// ORDER_SYNC_BC_API_URL explizit überschrieben — identisch zur Backend-Logik, damit
// Cron und „Force sync" aus dem Backend gegen dieselbe Schnittstelle laufen.
const BC_API_URL_DEFAULT = 'https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)/orders';

bootstrapEnv(__DIR__ . '/.env');
$sharedEnvFile = getenv('ORDER_SYNC_ENV_FILE');
if ($sharedEnvFile !== false && $sharedEnvFile !== '') {
    if (!is_readable($sharedEnvFile)) {
        throw new RuntimeException('ORDER_SYNC_ENV_FILE ist nicht lesbar.');
    }
    bootstrapEnv($sharedEnvFile);
}

if (in_array('--check-config', $_SERVER['argv'] ?? [], true)) {
    $config = buildConfig();
    echo 'DB: ' . $config['db']['host'] . '/' . $config['db']['name'] . PHP_EOL;
    echo 'BC: ' . $config['bc_api_url'] . PHP_EOL;
    echo 'Auswahl: ' . $config['selection']['mode'] . ' ' . implode(' .. ', $config['selection']['bounds']) . PHP_EOL;
    echo "Pflicht-Konfiguration vorhanden; keine Verbindung hergestellt.\n";
    exit(0);
}

if (in_array('--schema', $_SERVER['argv'] ?? [], true)) {
    printSchema();
    exit(0);
}

if (in_array('--db-schema', $_SERVER['argv'] ?? [], true)) {
    printDbSchema();
    exit(0);
}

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
        logStartupInfo($db, $config, $runtime);

        // Spalte orderstatus.request_body sicherstellen (für die Ablage des BC-Requests).
        $GLOBALS['OS_STORE_REQUEST'] = ensureRequestBodyColumn($db);
        if (empty($GLOBALS['OS_STORE_REQUEST'])) {
            logMessage("Spalte orderstatus.request_body fehlt und konnte nicht angelegt werden — Request wird nicht gespeichert.", 'ERROR', $runtime);
        }

        // Kritische Indizes für die Kandidaten-Selektion sicherstellen (sonst Full-Scans).
        ensureIndexes($db, $runtime);

        logMessage('Hole OAuth-Token für Business Central API...', 'INFO', $runtime);
        $tokenData = getAccessToken($config);
        logMessage('OAuth-Token erfolgreich geladen.', 'INFO', $runtime);

        logMessage(
            'Suche Kandidaten: ' . $config['selection']['mode'] . ' ('
            . implode(' .. ', $config['selection']['bounds']) . '), max. ' . BATCH_SIZE . ' Orders pro Batch.',
            'INFO',
            $runtime
        );
        $processed = 0;
        do {
            $orders = fetchOrdersToProcess($db, $config, $runtime);
            logMessage(count($orders) . ' Kandidaten im Batch gefunden.', 'INFO', $runtime);
            if ($orders === [] && !empty($config['identifikations'])) {
                logManualOrderDiagnostics($db, $config['identifikations'], $runtime);
            }
            foreach ($orders as $row) {
                processOrder($db, $row, $tokenData, $config, $runtime);
                $config['selection']['cursor'] = (int)$row['id'];
                $processed++;
            }
        } while (in_array($config['selection']['mode'], ['id-range', 'date-range'], true)
            && $orders !== []);

        // Performance-Metriken aggregieren, ins Log schreiben und (best-effort) persistieren.
        writeRunMetrics($db, $config, $runtime, $processed);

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

    // Metrik-CSV (append; Kopfzeile nur bei Neuanlage). Metriken sind optional → kein Abbruch.
    $metricsHandle = null;
    if (!empty($config['metrics_file'])) {
        ensureParentDirectoryExists($config['metrics_file']);
        $metricsExisted = file_exists($config['metrics_file']) && filesize($config['metrics_file']) > 0;
        $metricsHandle  = fopen($config['metrics_file'], 'ab') ?: null;
        if ($metricsHandle !== null && !$metricsExisted) {
            fputcsv($metricsHandle, [
                'run_id', 'ts', 'order_id', 'identifikation', 'http_code', 'status', 'force', 'item_ms',
                'bc_total_ms', 'bc_dns_ms', 'bc_connect_ms', 'bc_tls_ms', 'bc_ttfb_ms', 'bc_server_ms',
                'bc_download_bytes', 'backend_ms', 'total_ms',
            ], CSV_SEPARATOR, CSV_ENCLOSURE, CSV_ESCAPE);
        }
    }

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
        // ── Metriken ──
        'run_id'              => date('Ymd_His') . '_' . getmypid(),
        'started_at'          => date('Y-m-d H:i:s'),
        'started_hrtime'      => hrtime(true),
        'metrics_file'        => $config['metrics_file'] ?? '',
        'metrics_handle'      => $metricsHandle,
        'metrics'             => [],
        'sent_count'          => 0,
        'error_count'         => 0,
    ];
}

function shutdownRuntime(array &$runtime): void
{
    if (isset($runtime['metrics_handle']) && is_resource($runtime['metrics_handle'])) {
        fclose($runtime['metrics_handle']);
    }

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
    $selection   = selectionConfig();
    $dbOrigin    = env('DB_ORIGIN', '');
    $dbSetting   = static function (string $key) use ($dbOrigin): string {
        $value = env($key, '');
        if ($value !== '') return $value;
        return $dbOrigin !== '' ? envRequired($key . '_' . $dbOrigin) : envRequired($key);
    };

    return [
        'environment' => $environment,
        'base_dir'    => $baseDir,

        'db' => [
            'host' => $dbSetting('DB_HOST'),
            'name' => $dbSetting('DB_NAME'),
            'user' => $dbSetting('DB_USER'),
            'pass' => $dbSetting('DB_PASS'),
        ],

        'oauth' => [
            'tenant_id'     => envRequired('OAUTH_TENANT_ID'),
            'client_id'     => envRequired('OAUTH_CLIENT_ID'),
            'client_secret' => envRequired('OAUTH_CLIENT_SECRET'),
            'scope'         => env('OAUTH_SCOPE', 'https://api.businesscentral.dynamics.com/.default'),
        ],

        // Ziel-Schnittstelle: standardmäßig Produktion (DHS_PRD). Überschreibbar via
        // ORDER_SYNC_BC_API_URL (z. B. auf DHS_TEST). Ein in der .env gesetztes BC_API_URL
        // wird bewusst NICHT mehr verwendet, damit Cron und Backend identisch laufen.
        'bc_api_url'    => env('ORDER_SYNC_BC_API_URL', BC_API_URL_DEFAULT),
        'ct_event_url'  => env('ORDER_CT_EVENT_URL', ''),
        'ct_event_token' => env('ORDER_CT_EVENT_TOKEN', ''),
        // Mindestabstand zwischen zwei BC-Requests (Sekunden) — prozessübergreifend erzwungen.
        'bc_min_interval'  => (int)env('BC_MIN_INTERVAL_SECONDS', '5'),
        'bc_throttle_file' => env('BC_THROTTLE_FILE', $baseDir . '/bc_throttle.lock'),
        'lookback_days' => $selection['mode'] === 'lookback' ? $selection['bounds'][0] : (int)env('LOOKBACK_DAYS', '1'),
        'selection' => $selection,
        // Optionaler manueller Sync: eine oder mehrere identifikationen (per Komma oder
        // Zeilenumbruch getrennt). Wenn gesetzt, werden ausschließlich diese identifikationen
        // verarbeitet (ohne Lookback-/Staleness-Filter). Vom Admin-Backend gesetzt;
        // im Nightly-Cron leer → unverändertes Verhalten.
        // Gezielte Identifikation(en): Env (Backend) ODER CLI --identifikation=…
        'identifikations' => array_values(array_unique(array_merge(
            parseIdentifikationList(env('ORDER_SYNC_IDENTIFIKATION', '')),
            parseIdentifikationList(cliArg('identifikation'))
        ))),
        // Präzises Ziel: ausschließlich diese z2.id — Env ORDER_SYNC_ORDER_IDS ODER CLI --order-ids=…
        'order_ids'       => array_values(array_unique(array_merge(
            parseIntList(env('ORDER_SYNC_ORDER_IDS', '')),
            parseIntList(cliArg('order-ids'))
        ))),
        // Pro-Order-Override (erneut senden trotz 'sent') — Env ORDER_SYNC_FORCE, CLI --force oder --force-ids.
        'force'           => envBool('ORDER_SYNC_FORCE', false)
                              || in_array('--force', $_SERVER['argv'] ?? [], true)
                              || in_array('--force-ids', $_SERVER['argv'] ?? [], true)
                              || in_array('--force-range', $_SERVER['argv'] ?? [], true),
        'force_range'     => in_array('--force-range', $_SERVER['argv'] ?? [], true),
        // Force-Lookback (ALLE Orders im Zeitraum erneut) NUR per CLI --force — niemals aus
        // dem Web-Kontext, damit der Button kein Massen-Resync auslösen kann.
        'force_lookback'  => in_array('--force', $_SERVER['argv'] ?? [], true),
        'log_file'         => env('LOG_FILE', $baseDir . '/order_run.log'),
        'success_log_file' => env('SUCCESS_LOG_FILE', $baseDir . '/order_success.log'),
        'transmit_log_file' => env('TRANSMIT_LOG_FILE', $baseDir . '/transmit.log'),
        'csv_file'      => env('CSV_FILE', $baseDir . '/id_map.csv'),
        'lock_file'     => env('LOCK_FILE', $baseDir . '/order.lock'),
        // Performance-Metriken (BC + Backend): CSV-Datei + best-effort DB-Tabellen.
        'metrics_file'  => env('METRICS_FILE', $baseDir . '/order_metrics.csv'),
        'metrics_db'    => envBool('METRICS_DB', true),
        'debug'         => envBool('APP_DEBUG', true),

        'timeouts' => [
            'connect' => (int)env('HTTP_CONNECT_TIMEOUT', '10'),
            'request' => (int)env('HTTP_TIMEOUT', '30'),
        ],
    ];
}

function selectionConfig(): array
{
    $idFrom = cliArg('id-from');
    $idTo = cliArg('id-to');
    $dateFrom = cliArg('date-from');
    $dateTo = cliArg('date-to');
    $lookback = cliArg('lookback-days');
    $idMode = $idFrom !== null || $idTo !== null;
    $dateMode = $dateFrom !== null || $dateTo !== null;
    $forceRange = in_array('--force-range', $_SERVER['argv'] ?? [], true);
    $manualOrderIds = array_values(array_unique(array_merge(
        parseIntList(env('ORDER_SYNC_ORDER_IDS', '')),
        parseIntList(cliArg('order-ids'))
    )));
    $manualIdentifications = array_values(array_unique(array_merge(
        parseIdentifikationList(env('ORDER_SYNC_IDENTIFIKATION', '')),
        parseIdentifikationList(cliArg('identifikation'))
    )));
    $manualMode = cliArg('order-ids') !== null || cliArg('identifikation') !== null
        || env('ORDER_SYNC_ORDER_IDS', '') !== '' || env('ORDER_SYNC_IDENTIFIKATION', '') !== '';
    if (($idMode && $dateMode) || (($idMode || $dateMode) && ($manualMode || $lookback !== null
        || envBool('ORDER_SYNC_FORCE', false)
        || in_array('--force', $_SERVER['argv'] ?? [], true)
        || in_array('--force-ids', $_SERVER['argv'] ?? [], true)))) {
        throw new InvalidArgumentException('ID-Range, Datumsrange, Lookback, Einzel-IDs und Force nicht kombinieren.');
    }
    if ($forceRange && (!$dateMode || $idMode || $manualMode || $lookback !== null)) {
        throw new InvalidArgumentException('--force-range ist nur zusammen mit einer Datumsrange zulässig.');
    }
    if ($lookback !== null && $manualMode) {
        throw new InvalidArgumentException('Lookback und Einzel-IDs nicht kombinieren.');
    }
    if ($idMode) {
        if ($idFrom === null || $idTo === null || !ctype_digit($idFrom) || !ctype_digit($idTo)
            || (int)$idFrom < 1 || (int)$idTo < (int)$idFrom) {
            throw new InvalidArgumentException('ID-Range: --id-from und --id-to als aufsteigende positive IDs angeben.');
        }
        return ['mode' => 'id-range', 'bounds' => [(int)$idFrom, (int)$idTo]];
    }
    if ($dateMode) {
        if ($dateFrom === null || $dateTo === null) {
            throw new InvalidArgumentException('Datumsrange: --date-from und --date-to gemeinsam angeben.');
        }
        $bounds = [];
        foreach ([$dateFrom, $dateTo] as $value) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2})?)?$/', $value)) {
                throw new InvalidArgumentException('Datum im Format YYYY-MM-DD oder YYYY-MM-DDTHH:MM[:SS] angeben.');
            }
            $normalized = str_replace('T', ' ', $value);
            if (strlen($normalized) === 10) $normalized .= ' 00:00:00';
            if (strlen($normalized) === 16) $normalized .= ':00';
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized);
            if ($date === false || $date->format('Y-m-d H:i:s') !== $normalized) {
                throw new InvalidArgumentException('Ungueltiges Datum: ' . $value);
            }
            $bounds[] = $normalized;
        }
        if ($bounds[0] >= $bounds[1]) {
            throw new InvalidArgumentException('Datumsrange: --date-to muss nach --date-from liegen.');
        }
        return ['mode' => 'date-range', 'bounds' => $bounds];
    }
    if ($manualMode) {
        if (!$manualOrderIds && !$manualIdentifications) {
            throw new InvalidArgumentException('Einzel-Auswahl benötigt mindestens eine gültige Order-ID oder Identifikation.');
        }
        return ['mode' => 'manual', 'bounds' => array_merge(
            array_map(static fn(int $id): string => 'ID ' . $id, $manualOrderIds),
            array_map(static fn(string $identifikation): string => 'Identifikation ' . $identifikation, $manualIdentifications)
        )];
    }
    $days = $lookback ?? env('LOOKBACK_DAYS', '1');
    if (!ctype_digit($days) || (int)$days < 1) {
        throw new InvalidArgumentException('Lookback muss eine positive Anzahl Tage sein.');
    }
    return ['mode' => 'lookback', 'bounds' => [(int)$days]];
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

/**
 * Liest ein CLI-Argument der Form --name=wert (bzw. das Flag --name ohne Wert).
 *
 * @return ?string Wert, '' bei wertlosem Flag, null wenn nicht vorhanden.
 */
function cliArg(string $name): ?string
{
    foreach ($_SERVER['argv'] ?? [] as $arg) {
        if (str_starts_with($arg, "--{$name}=")) {
            return substr($arg, strlen($name) + 3);
        }
        if ($arg === "--{$name}") {
            return '';
        }
    }
    return null;
}

/**
 * Zerlegt ORDER_SYNC_IDENTIFIKATION (Komma- oder Zeilenumbruch-getrennt) in eine
 * deduplizierte Liste nicht-leerer identifikationen.
 *
 * @return string[]
 */
function parseIdentifikationList(?string $raw): array
{
    if ($raw === null || trim($raw) === '') {
        return [];
    }
    $parts = preg_split('/[,\r\n]+/', $raw) ?: [];
    $out   = [];
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p !== '') {
            $out[$p] = $p; // dedupliziert über den Schlüssel
        }
    }
    return array_values($out);
}

/**
 * Zerlegt ORDER_SYNC_ORDER_IDS (Komma-/Zeilenumbruch-getrennt) in eine deduplizierte
 * Liste positiver Integer-IDs (z2.id).
 *
 * @return int[]
 */
function parseIntList(?string $raw): array
{
    if ($raw === null || trim($raw) === '') {
        return [];
    }
    $parts = preg_split('/[,\r\n]+/', $raw) ?: [];
    $out   = [];
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p !== '' && ctype_digit($p) && (int)$p > 0) {
            $out[(int)$p] = (int)$p;
        }
    }
    return array_values($out);
}

/**
 * Prüft, ob die Absender-E-Mail einer Bestellung von der Übertragung an die
 * Schnittstelle ausgeschlossen ist (Abgleich gegen EXCLUDED_EMAILS,
 * case-insensitive und getrimmt).
 */
function isBlockedEmail(?string $email): bool
{
    if ($email === null) {
        return false;
    }
    $needle = strtolower(trim($email));
    if ($needle === '') {
        return false;
    }
    foreach (EXCLUDED_EMAILS as $blocked) {
        if (strtolower(trim($blocked)) === $needle) {
            return true;
        }
    }
    return false;
}

/**
 * Prüft, ob die Pflichtdaten des Bestellers vorhanden sind, und liefert die Liste
 * der fehlenden Felder (leeres Array = vollständig). Geprüft werden die in
 * REQUIRED_CUSTOMER_FIELDS definierten Spalten (Vorname, Nachname, Strasse, Ort);
 * ein nach Entfernen von HTML-Zeilenumbrüchen getrimmt leerer Wert gilt als fehlend.
 *
 * @return string[] Menschenlesbare Bezeichnungen der fehlenden Felder.
 */
function findMissingCustomerFields(array $row): array
{
    $missing = [];
    foreach (REQUIRED_CUSTOMER_FIELDS as $label => $column) {
        $value = trim(removeOrderBreakTags((string)($row[$column] ?? '')));
        if ($value === '') {
            $missing[] = $label;
        }
    }
    return $missing;
}

/**
 * Verschickt eine Info-Mail an INCOMPLETE_NOTIFY_EMAIL über eine Bestellung, die
 * mangels Besteller-Pflichtdaten NICHT an die Schnittstelle übertragen wurde.
 * Enthält so viele Vorgangsinformationen wie möglich. Best-effort: ein
 * Fehlversand bricht den Sync nicht ab.
 *
 * @param string[] $missingFields
 */
function notifyIncompleteOrder(array $row, array $missingFields, array $config, ?array $runtime = null): void
{
    $to      = INCOMPLETE_NOTIFY_EMAIL;
    $orderId = (int)($row['id'] ?? 0);
    $ident   = trim((string)($row['identifikation'] ?? ''));
    $subject = "[Order-Sync] Bestellung {$orderId} unvollständig — nicht übertragen";

    $lines   = [];
    $lines[] = 'Eine Bestellung wurde NICHT an die Schnittstelle übertragen, weil Besteller-Pflichtdaten fehlen.';
    $lines[] = '';
    $lines[] = 'Order-ID:         ' . $orderId;
    $lines[] = 'Identifikation:   ' . ($ident !== '' ? $ident : '-');
    $lines[] = 'Fehlende Felder:  ' . implode(', ', $missingFields);
    $lines[] = 'Umgebung:         ' . (string)($config['environment'] ?? '-');
    $lines[] = 'BC-Schnittstelle: ' . (string)($config['bc_api_url'] ?? '-');
    $lines[] = 'Zeitpunkt:        ' . date('Y-m-d H:i:s');
    if (is_array($runtime) && isset($runtime['run_id'])) {
        $lines[] = 'Lauf-ID:          ' . (string)$runtime['run_id'];
    }
    $lines[] = '';
    $lines[] = '── Vorgangsdaten (z2) ───────────────────────────';
    foreach ($row as $key => $value) {
        if ($key === 'existing_status') {
            continue;
        }
        $lines[] = str_pad((string)$key, 22) . ': ' . trim((string)($value ?? ''));
    }

    $body    = implode("\n", $lines) . "\n";
    $headers = implode("\r\n", [
        'From: order-sync@' . (gethostname() ?: 'localhost'),
        'Content-Type: text/plain; charset=utf-8',
        'X-Mailer: order-sync',
    ]);

    $sent = @mail($to, $subject, $body, $headers);
    if ($sent === false) {
        logMessage(
            "Info-Mail über unvollständige Order {$orderId} an {$to} konnte NICHT versendet werden.",
            'ERROR',
            $runtime
        );
    }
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

/**
 * Setzt die gebundenen Werte zu Logging-Zwecken in die ?-Platzhalter ein (einzeilig).
 * Nur zur Anzeige im Log — NICHT für die Ausführung (die nutzt Prepared Statements).
 */
function fillQueryPreview(string $sql, array $params): string
{
    $sql = (string)preg_replace('/\s+/', ' ', trim($sql));
    $i   = 0;
    return (string)preg_replace_callback('/\?/', static function () use (&$i, $params) {
        if (!array_key_exists($i, $params)) { $i++; return '?'; }
        $v = $params[$i++];
        return (is_int($v) || is_float($v)) ? (string)$v : "'" . str_replace("'", "''", (string)$v) . "'";
    }, $sql);
}

// FIX 1, 2, 3: includes pending with retry timeout, adds LIMIT, uses explicit column list
function fetchOrdersToProcess(mysqli $db, array $config, ?array $runtime = null): array
{
    $batchSize     = BATCH_SIZE;
    $orderIds      = $config['order_ids'] ?? [];
    $manualIdfs    = $config['identifikations'] ?? [];
    $force         = !empty($config['force']);
    $forceLookback = !empty($config['force_lookback']);
    $selection     = $config['selection'];

    // WICHTIG: orderstatus ist append-only (viele Zeilen je order_id). Daher KEIN JOIN auf
    // orderstatus (das würde Zeilen vervielfachen und das LIMIT füllen → nur wenige Orders).
    // Stattdessen genau eine Zeile je z2.id, Bedingungen über EXISTS-Subqueries, letzter
    // Status über eine Skalar-Subquery. So begrenzt LIMIT echte Orders, nicht Join-Zeilen.
    $columns = "
            z.id, z.identifikation, z.medium, z.mediumcodierung,
            z.adresszusatz, z.konto, z.firmaprivat, z.email, z.blz,
            z.betrag, z.bearbeitet, z.bank, z.zahlungsmethode,
            z.weitere_bestellungen, z.vorname, z.titel, z.street_alt,
            z.strasse, z.plz_alt, z.plz, z.ort_alt, z.ort, z.nachname,
            z.mnr, z.land_alt, z.land, z.kontoinhaber, z.institution,
            z.anzahlprivate, z.anrede,
            (SELECT s.status FROM orderstatus s WHERE s.order_id = z.id ORDER BY s.id DESC LIMIT 1) AS existing_status";

    // Bereits erfolgreich gesendet (http_code < 300) → ausschließen (außer bei Force).
    $sentGuard = "
              AND NOT EXISTS (
                SELECT 1 FROM orderstatus s
                WHERE s.order_id = z.id
                  AND s.http_code IS NOT NULL
                  AND s.http_code < 300
              )";

    if ($selection['mode'] === 'id-range' || $selection['mode'] === 'date-range') {
        [$from, $to] = $selection['bounds'];
        $range = $selection['mode'] === 'id-range'
            ? 'z.id BETWEEN ? AND ?'
            : 'z.`timestamp` >= ? AND z.`timestamp` < ?';
        $cursor = (int)($selection['cursor'] ?? 0);
        $rangeSentGuard = $selection['mode'] === 'date-range' && !empty($config['force_range']) ? '' : $sentGuard;
        $sql = "
            SELECT {$columns}
            FROM z2 z
            WHERE {$range}
              AND z.id > ?
              {$rangeSentGuard}
              AND NOT EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id = z.id AND s.status IN ('aborted', 'excluded', 'incomplete'))
            ORDER BY z.id ASC
            LIMIT ?
        ";
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare fetchOrdersToProcess (range) fehlgeschlagen: ' . $db->error);
        }
        if ($selection['mode'] === 'id-range') $stmt->bind_param('iiii', $from, $to, $cursor, $batchSize);
        else $stmt->bind_param('ssii', $from, $to, $cursor, $batchSize);
        $logParams = [$from, $to, $cursor, $batchSize];
    } elseif (!empty($orderIds)) {
        // Präzises Ziel (Force-Sync-Button): AUSSCHLIESSLICH diese z2.id. Kein Lookback-Fallback.
        // Ohne Force bleiben bereits gesendete Orders ausgeschlossen; mit Force werden sie einbezogen.
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $guard = $force ? '' : $sentGuard;
        $sql = "
            SELECT {$columns}
            FROM z2 z
            WHERE z.id IN ({$placeholders})
              {$guard}
            ORDER BY z.id ASC
            LIMIT ?
        ";
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare fetchOrdersToProcess (order_ids) fehlgeschlagen: ' . $db->error);
        }
        $types    = str_repeat('i', count($orderIds)) . 'i';
        $bindArgs = array_merge([$types], $orderIds, [$batchSize]);
        $refs     = [];
        foreach ($bindArgs as $k => $v) {
            $refs[$k] = &$bindArgs[$k];
        }
        call_user_func_array([$stmt, 'bind_param'], $refs);
        $logParams = array_merge($orderIds, [$batchSize]);
    } elseif (!empty($manualIdfs)) {
        // Manueller Sync: nur diese identifikation(en), ohne Datums-/Staleness-Filter.
        // Ohne Force bleiben bereits erfolgreich gesendete Orders (http_code < 300) ausgeschlossen;
        // mit Force werden sie ebenfalls einbezogen (erneute Übertragung, egal welcher Status).
        $placeholders = implode(',', array_fill(0, count($manualIdfs), '?'));
        $guard = $force ? '' : $sentGuard;
        $sql = "
            SELECT {$columns}
            FROM z2 z
            WHERE z.identifikation IN ({$placeholders})
              {$guard}
            ORDER BY z.id ASC
            LIMIT ?
        ";
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare fetchOrdersToProcess (manuell) fehlgeschlagen: ' . $db->error);
        }
        $types     = str_repeat('s', count($manualIdfs)) . 'i';
        $bindArgs  = array_merge([$types], $manualIdfs, [$batchSize]);
        $refs      = [];
        foreach ($bindArgs as $k => $v) {
            $refs[$k] = &$bindArgs[$k];
        }
        call_user_func_array([$stmt, 'bind_param'], $refs);
        $logParams = array_merge($manualIdfs, [$batchSize]);
    } elseif ($forceLookback) {
        // Force-Lookback (nur Cron via --force): ALLE Orders im Lookback erneut übertragen,
        // egal welchen Status sie hatten. Weiterhin auf BATCH_SIZE gekappt.
        // Lookback wird in der DB gerechnet (CURDATE der DB) — NICHT in PHP, da ein Uhr-/
        // Zeitzonen-Versatz zwischen Cron-Host und DB-Server sonst aktuelle Orders ausfiltert.
        $lookbackDays = max(1, (int)$config['lookback_days']);

        $sql = "
            SELECT {$columns}
            FROM z2 z
            WHERE z.`timestamp` >= (CURDATE() - INTERVAL ? DAY)
              AND NOT EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id = z.id AND s.status = 'aborted')
              AND NOT EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id = z.id AND s.status = 'excluded')
              AND NOT EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id = z.id AND s.status = 'incomplete')
            ORDER BY z.id ASC
            LIMIT ?
        ";
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare fetchOrdersToProcess (force) fehlgeschlagen: ' . $db->error);
        }
        $stmt->bind_param('ii', $lookbackDays, $batchSize);
        $logParams = [$lookbackDays, $batchSize];
    } else {
        // Lookback in der DB rechnen (CURDATE der DB), nicht in PHP — verhindert Fehlauswahl
        // bei Uhr-/Zeitzonen-Versatz zwischen Cron-Host und DB-Server.
        $lookbackDays = max(1, (int)$config['lookback_days']);
        $retryAfter   = PENDING_RETRY_AFTER;

        $sql = "
            SELECT {$columns}
            FROM z2 z
            WHERE z.`timestamp` >= (CURDATE() - INTERVAL ? DAY)
              AND NOT EXISTS (
                SELECT 1 FROM orderstatus s
                WHERE s.order_id = z.id
                  AND s.http_code IS NOT NULL
                  AND s.http_code < 300
              )
              AND NOT EXISTS (
                SELECT 1 FROM orderstatus s WHERE s.order_id = z.id AND s.status = 'aborted'
              )
              AND NOT EXISTS (
                SELECT 1 FROM orderstatus s WHERE s.order_id = z.id AND s.status = 'excluded'
              )
              AND NOT EXISTS (
                SELECT 1 FROM orderstatus s WHERE s.order_id = z.id AND s.status = 'incomplete'
              )
              AND (
                NOT EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id = z.id)
                OR EXISTS (
                    SELECT 1 FROM orderstatus s
                    WHERE s.order_id = z.id
                      AND (s.status LIKE 'error%' OR s.status = 'retry')
                )
                OR EXISTS (
                    SELECT 1 FROM orderstatus s
                    WHERE s.order_id = z.id
                      AND s.status IN ('queued', 'transmitting', 'pending')
                      AND s.updated_at <= DATE_SUB(NOW(), INTERVAL ? SECOND)
                )
              )
            ORDER BY z.id ASC
            LIMIT ?
        ";
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare fetchOrdersToProcess fehlgeschlagen: ' . $db->error);
        }
        $stmt->bind_param('iii', $lookbackDays, $retryAfter, $batchSize);
        $logParams = [$lookbackDays, $retryAfter, $batchSize];
    }

    // Verwendete Kandidaten-Query (mit eingesetzten Werten) ins Log schreiben.
    logMessage('[QUERY] Kandidaten-Selektion: ' . fillQueryPreview($sql, $logParams ?? []), 'INFO', $runtime);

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

/** Explain why targeted identifications produced no candidates, without dumping PII. */
function logManualOrderDiagnostics(mysqli $db, array $identifikations, array &$runtime): void
{
    $stmt = $db->prepare("SELECT z.id,
            (SELECT s.status FROM orderstatus s WHERE s.order_id=z.id ORDER BY s.id DESC LIMIT 1) AS latest_status,
            EXISTS(SELECT 1 FROM orderstatus s WHERE s.order_id=z.id AND s.http_code IS NOT NULL AND s.http_code < 300) AS has_success
        FROM z2 z WHERE z.identifikation=? ORDER BY z.id DESC LIMIT 10");
    if (!$stmt) {
        logMessage('Gezielte Diagnose fehlgeschlagen: SELECT konnte nicht vorbereitet werden: ' . $db->error, 'ERROR', $runtime);
        return;
    }

    foreach ($identifikations as $identifikation) {
        $stmt->bind_param('s', $identifikation);
        if (!$stmt->execute()) {
            logMessage('Gezielte Diagnose für ' . $identifikation . ' fehlgeschlagen: ' . $stmt->error, 'ERROR', $runtime);
            continue;
        }
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        if (!$rows) {
            logMessage("Diagnose {$identifikation}: keine passende Zeile in z2 gefunden.", 'ERROR', $runtime);
            continue;
        }
        foreach ($rows as $row) {
            $reason = !empty($row['has_success'])
                ? 'bereits mit erfolgreichem HTTP-Status markiert; ohne Force ausgeschlossen'
                : 'nicht durch den Erfolgsfilter ausgeschlossen';
            logMessage(sprintf(
                'Diagnose %s: z2.id=%d, letzter_status=%s, %s.',
                $identifikation,
                (int)$row['id'],
                (string)($row['latest_status'] ?? 'kein Status'),
                $reason
            ), 'INFO', $runtime);
        }
    }
    $stmt->close();
}

/** @return array{item_id: string, name: string}|null */
function resolveOrderArticle(mysqli $db, string $medium, string $mediumcodierung): ?array
{
    static $connection = null;
    static $cache    = [];
    static $threadId = null;
    static $codeStmts = [];
    static $nameStmts = [];

    if ($connection !== $db || $threadId !== $db->thread_id) {
        $connection = $db;
        $threadId = $db->thread_id;
        $cache = [];
        $codeStmts = [];
        $nameStmts = [];
    }

    $medium = trim($medium);
    $mediumcodierung = trim($mediumcodierung);
    $cacheKey = serialize([$medium, $mediumcodierung]);
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    $firstWord = explode(' ', $medium, 2)[0];
    foreach (['item', 'item_ap'] as $table) {
        foreach (array_unique([$mediumcodierung, $medium, $firstWord]) as $code) {
            if ($code === '') {
                continue;
            }

            if (!($codeStmts[$table] ?? null) instanceof mysqli_stmt) {
                $codeStmts[$table] = $db->prepare("SELECT item_id, name FROM $table WHERE item_id = ? AND item_id <> '' ORDER BY name DESC LIMIT 1");
            }
            $codeStmt = $codeStmts[$table];
            if (!$codeStmt) {
                throw new RuntimeException('Prepare resolveOrderArticle fehlgeschlagen: ' . $db->error);
            }
            $codeStmt->bind_param('s', $code);
            if (!$codeStmt->execute()) {
                throw new RuntimeException('Execute resolveOrderArticle fehlgeschlagen: ' . $codeStmt->error);
            }
            $result = $codeStmt->get_result();
            $row = $result->fetch_assoc();
            $result->free();
            if ($row !== null) {
                return $cache[$cacheKey] = ['item_id' => (string)$row['item_id'], 'name' => (string)$row['name']];
            }
        }

        if ($medium === '') {
            continue;
        }
        if (!($nameStmts[$table] ?? null) instanceof mysqli_stmt) {
            $nameStmts[$table] = $db->prepare("SELECT item_id, MIN(name) AS name FROM $table WHERE RTRIM(name) = ? AND item_id <> '' GROUP BY item_id LIMIT 2");
        }
        $nameStmt = $nameStmts[$table];
        if (!$nameStmt) {
            throw new RuntimeException('Prepare resolveOrderArticle fehlgeschlagen: ' . $db->error);
        }
        $nameStmt->bind_param('s', $medium);
        if (!$nameStmt->execute()) {
            throw new RuntimeException('Execute resolveOrderArticle fehlgeschlagen: ' . $nameStmt->error);
        }
        $result = $nameStmt->get_result();
        $count = $result->num_rows;
        $row = $count === 1 ? $result->fetch_assoc() : null;
        $result->free();
        if ($count > 0) {
            return $cache[$cacheKey] = $row === null ? null : ['item_id' => (string)$row['item_id'], 'name' => (string)$row['name']];
        }
    }

    return $cache[$cacheKey] = null;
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
    ?string $errorMessage = null,
    ?string $requestBody = null
): void {
    static $stmtWith    = null;
    static $stmtWithout = null;
    static $threadId    = null;

    // Nur wenn die Spalte request_body vorhanden ist (siehe ensureRequestBodyColumn),
    // wird das Request-JSON mitgeschrieben — sonst Fallback auf das alte Schema.
    $store = !empty($GLOBALS['OS_STORE_REQUEST']);

    if ($db->thread_id !== $threadId) {
        $stmtWith = null;
        $stmtWithout = null;
        $threadId = $db->thread_id;
    }

    $httpCodeStr = $httpCode !== null ? (string)$httpCode : null;

    if ($store) {
        if (!$stmtWith instanceof mysqli_stmt) {
            $stmtWith = $db->prepare("
                INSERT INTO orderstatus
                    (order_id, identifikation, external_id, status, http_code, response_body, error_message, request_body, updated_at)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE
                    identifikation = VALUES(identifikation),
                    external_id    = VALUES(external_id),
                    status         = VALUES(status),
                    http_code      = VALUES(http_code),
                    response_body  = VALUES(response_body),
                    error_message  = VALUES(error_message),
                    request_body   = VALUES(request_body),
                    updated_at     = CURRENT_TIMESTAMP
            ");
            if (!$stmtWith) {
                throw new RuntimeException('Prepare upsertOrderStatus (mit request_body) fehlgeschlagen: ' . $db->error);
            }
        }
        $stmtWith->bind_param(
            'isisssss',
            $orderId, $sourceIdentifikation, $externalMapId, $status,
            $httpCodeStr, $responseBody, $errorMessage, $requestBody
        );
        if (!$stmtWith->execute()) {
            throw new RuntimeException('Execute upsertOrderStatus fehlgeschlagen: ' . $stmtWith->error);
        }
        return;
    }

    if (!$stmtWithout instanceof mysqli_stmt) {
        $stmtWithout = $db->prepare("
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
        ");
        if (!$stmtWithout) {
            throw new RuntimeException('Prepare upsertOrderStatus fehlgeschlagen: ' . $db->error);
        }
    }
    $stmtWithout->bind_param(
        'isissss',
        $orderId, $sourceIdentifikation, $externalMapId, $status,
        $httpCodeStr, $responseBody, $errorMessage
    );
    if (!$stmtWithout->execute()) {
        throw new RuntimeException('Execute upsertOrderStatus fehlgeschlagen: ' . $stmtWithout->error);
    }
}

/**
 * Stellt sicher, dass orderstatus die Spalte request_body besitzt (best-effort).
 * Gibt true zurück, wenn die Spalte vorhanden ist bzw. angelegt werden konnte.
 */
function ensureRequestBodyColumn(mysqli $db): bool
{
    try {
        $res    = $db->query("SHOW COLUMNS FROM orderstatus LIKE 'request_body'");
        $exists = $res instanceof mysqli_result && $res->num_rows > 0;
        if ($res instanceof mysqli_result) { $res->free(); }
        if ($exists) {
            return true;
        }
        // Nullable LONGTEXT → in MySQL 8 InnoDB i.d.R. Instant-DDL (kein langes Lock).
        return (bool)$db->query("ALTER TABLE orderstatus ADD COLUMN request_body LONGTEXT NULL AFTER response_body");
    } catch (Throwable $e) {
        return false;
    }
}

/** Prüft, ob auf $column ein Index (als erste Spalte) existiert. */
function hasIndexOn(mysqli $db, string $table, string $column): bool
{
    try {
        $res = $db->query("SHOW INDEX FROM `{$table}` WHERE Column_name = '{$column}' AND Seq_in_index = 1");
        $ok  = $res instanceof mysqli_result && $res->num_rows > 0;
        if ($res instanceof mysqli_result) { $res->free(); }
        return $ok;
    } catch (Throwable $e) {
        return true; // im Zweifel keinen Index anlegen
    }
}

/**
 * Stellt die für die Kandidaten-Selektion kritischen Indizes sicher (best-effort):
 *  - orderstatus(order_id): ohne ihn werden die EXISTS-Subqueries zu Full-Scans (sehr langsam!)
 *  - z2(timestamp):         Treiber-Filter des Lookbacks
 * Wird nur angelegt, wenn noch kein Index auf der Spalte existiert.
 */
function ensureIndexes(mysqli $db, ?array $runtime = null): void
{
    $needed = [
        ['orderstatus', 'order_id',  'idx_os_order_id',  '(order_id)'],
        ['z2',          'timestamp', 'idx_z2_timestamp', '(`timestamp`)'],
    ];
    foreach ($needed as [$table, $col, $name, $def]) {
        if (hasIndexOn($db, $table, $col)) {
            continue;
        }
        logMessage("Performance: lege fehlenden Index {$table}({$col}) an — einmalig, kann auf großen Tabellen dauern…", 'INFO', $runtime);
        try {
            if ($db->query("ALTER TABLE `{$table}` ADD INDEX `{$name}` {$def}")) {
                logMessage("Index {$name} auf {$table} angelegt.", 'INFO', $runtime);
            } else {
                logMessage("Index {$name} auf {$table} fehlgeschlagen: " . $db->error, 'ERROR', $runtime);
            }
        } catch (Throwable $e) {
            logMessage("Index {$name} auf {$table} fehlgeschlagen: " . $e->getMessage(), 'ERROR', $runtime);
        }
    }
}

function insertOrderStatusLog(
    mysqli  $db,
    int     $orderId,
    string  $identifikation,
    ?int    $externalId,
    string  $status,
    ?int    $httpCode     = null,
    ?string $errorMessage = null
): void {
    $sql  = "INSERT INTO orderstatus_log
                 (order_id, identifikation, external_id, status, http_code, error_message)
             VALUES (?, ?, ?, ?, ?, ?)";
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare insertOrderStatusLog fehlgeschlagen: ' . $db->error);
    }

    $httpCodeStr = $httpCode !== null ? (string)$httpCode : null;
    $stmt->bind_param('sissss', $orderId, $identifikation, $externalId, $status, $httpCodeStr, $errorMessage);

    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Execute insertOrderStatusLog fehlgeschlagen: ' . $err);
    }

    $stmt->close();
}

function setOrderStatus(
    mysqli  $db,
    int     $orderId,
    string  $identifikation,
    ?int    $externalId,
    string  $status,
    ?int    $httpCode     = null,
    ?string $responseBody = null,
    ?string $errorMessage = null,
    ?string $requestBody  = null
): void {
    upsertOrderStatus($db, $orderId, $identifikation, $externalId, $status, $httpCode, $responseBody, $errorMessage, $requestBody);
    insertOrderStatusLog($db, $orderId, $identifikation, $externalId, $status, $httpCode, $errorMessage);
}

/**
 * Zählt die bisherigen Übermittlungsversuche einer Order anhand des Audit-Logs
 * (orderstatus_log, status='transmitting'). Das Log wird NICHT beschnitten, daher
 * bleibt der Zähler auch bei begrenzter orderstatus-Historie korrekt.
 */
function countSendAttempts(mysqli $db, int $orderId): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM orderstatus_log WHERE order_id = ? AND status = ?");
    if (!$stmt) {
        return 0;
    }
    $t = STATUS_TRANSMITTING;
    $stmt->bind_param('is', $orderId, $t);
    $n = 0;
    if ($stmt->execute()) {
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_row() : null;
        $n   = (int)($row[0] ?? 0);
    }
    $stmt->close();
    return $n;
}

/**
 * Begrenzt die orderstatus-Historie einer Order auf die letzten $keep Zeilen
 * (löscht ältere). Bounded den Wuchs der append-only-Tabelle; orderstatus_log
 * (Audit) bleibt unangetastet. Best-effort: Fehler brechen den Sync nicht ab.
 */
function pruneOrderStatusHistory(mysqli $db, int $orderId, int $keep): void
{
    $keep = max(1, (int)$keep);
    $sql  = "DELETE FROM orderstatus
             WHERE order_id = ?
               AND id NOT IN (
                 SELECT id FROM (
                   SELECT id FROM orderstatus WHERE order_id = ? ORDER BY id DESC LIMIT {$keep}
                 ) keep
               )";
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('ii', $orderId, $orderId);
    @$stmt->execute();
    $stmt->close();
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
    $existingStatus       = $row['existing_status'] ?? null;
    $isRetry              = $existingStatus !== null;

    // Messpunkte für Performance-Metriken
    $orderStart   = hrtime(true);
    $metricItemMs = 0.0;
    $metricBc     = [];
    $payloadJson  = null;   // an BC gesendeter Request (wird im orderstatus mitgespeichert)

    try {
        if ($orderId <= 0) {
            throw new RuntimeException('Ungültige Order-ID.');
        }

        // ── E-Mail-Ausschluss: bestimmte Absender NIE an die Schnittstelle ────
        // Greift bewusst VOR Force-/Dedup-/Versuchslogik, sodass diese Bestellungen
        // auch per --force bzw. --order-ids niemals übertragen werden.
        $email = trim((string)($row['email'] ?? ''));
        if (isBlockedEmail($email)) {
            // Status nur einmal schreiben (verhindert Log-Spam bei wiederholten Läufen).
            if ($existingStatus !== STATUS_EXCLUDED) {
                setOrderStatus(
                    $db, $orderId, $sourceIdentifikation, null, STATUS_EXCLUDED,
                    null, null, "Absender-E-Mail '{$email}' ist von der Übertragung ausgeschlossen."
                );
            }
            logMessage(
                "Order {$orderId} ('{$sourceIdentifikation}') übersprungen — Absender-E-Mail '{$email}' ausgeschlossen.",
                'INFO',
                $runtime
            );
            return;
        }

        // ── Pflichtdaten des Bestellers: ohne Vorname/Nachname/Strasse/Ort NICHT übertragen ─
        // Greift bewusst VOR Force-/Dedup-/Versuchslogik, sodass unvollständige Bestellungen
        // auch per --force bzw. --order-ids niemals übertragen werden. Stattdessen Info-Mail.
        $missingFields = findMissingCustomerFields($row);
        if (!empty($missingFields)) {
            $reason = 'Besteller-Pflichtdaten fehlen: ' . implode(', ', $missingFields);
            // Status nur einmal schreiben und Mail nur einmal versenden (kein Spam bei
            // wiederholten Läufen) — solange sich der fehlende-Daten-Zustand nicht ändert.
            if ($existingStatus !== STATUS_INCOMPLETE) {
                setOrderStatus(
                    $db, $orderId, $sourceIdentifikation, null, STATUS_INCOMPLETE,
                    null, null, $reason
                );
                notifyIncompleteOrder($row, $missingFields, $config, $runtime);
                logMessage(
                    "Order {$orderId} ('{$sourceIdentifikation}') NICHT übertragen — {$reason}. "
                    . 'Info-Mail an ' . INCOMPLETE_NOTIFY_EMAIL . ' gesendet.',
                    'ERROR',
                    $runtime
                );
                notifyCtOrder($config, $orderId, 'error', $reason);
            } else {
                logMessage(
                    "Order {$orderId} ('{$sourceIdentifikation}') weiterhin unvollständig ({$reason}) — übersprungen.",
                    'INFO',
                    $runtime
                );
            }
            return;
        }

        $force = !empty($config['force']);
        if (!$force && isAlreadySuccessfullySent($db, $orderId)) {
            // orderstatus für diese order_id auf sent setzen, damit fetchOrdersToProcess
            // sie beim nächsten Lauf nicht erneut selektiert (http_code=0 = Dedup-Marker).
            upsertOrderStatus($db, $orderId, $sourceIdentifikation, null, STATUS_SENT, 0, null, 'dedup');
            logMessage(
                "Order {$orderId} ('{$sourceIdentifikation}') bereits erfolgreich übertragen — überspringe.",
                'INFO',
                $runtime
            );
            return;
        }
        if ($force && isAlreadySuccessfullySent($db, $orderId)) {
            logMessage(
                "Order {$orderId} ('{$sourceIdentifikation}') wird trotz vorhandenem 'sent'-Status erneut übertragen (Force-Sync).",
                'INFO',
                $runtime
            );
        }

        // ── Versuchslimit: Endlosschleifen verhindern (außer bei Force) ──────
        if (!$force) {
            $attempts = countSendAttempts($db, $orderId);
            if ($attempts >= MAX_ATTEMPTS) {
                setOrderStatus(
                    $db, $orderId, $sourceIdentifikation, null, STATUS_ABORTED, null, null,
                    'Versuchslimit (' . MAX_ATTEMPTS . ') erreicht — kein weiterer automatischer Versuch.', $payloadJson
                );
                pruneOrderStatusHistory($db, $orderId, HISTORY_KEEP);
                logMessage(
                    "Order {$orderId} nach {$attempts} Versuch(en) abgebrochen (Status 'aborted'). "
                    . "Erneuter Versuch nur per Force-Sync möglich.",
                    'ERROR',
                    $runtime
                );
                notifyCtOrder($config, $orderId, 'error', 'Versuchslimit erreicht');
                return;
            }
        }

        // orderstatus-Historie dieser Order vor dem neuen Versuch begrenzen (Wuchs bremsen).
        pruneOrderStatusHistory($db, $orderId, HISTORY_KEEP);

        // ── Schritt 1: Erneuter Versuch kennzeichnen ─────────────────────────
        if ($isRetry) {
            logMessage("Order {$orderId} — Erneuter Versuch (vorheriger Status: {$existingStatus}).", 'INFO', $runtime);
            setOrderStatus($db, $orderId, $sourceIdentifikation, null, STATUS_RETRY);
        }

        // ── Schritt 2: Zur Übermittlung vorgemerkt ───────────────────────────
        $externalMapId = allocateNextExternalId($runtime);
        setOrderStatus($db, $orderId, $sourceIdentifikation, $externalMapId, STATUS_QUEUED);
        logMessage("Order {$orderId} zur Übermittlung vorgemerkt (ext. ID {$externalMapId}).", 'INFO', $runtime);

        $itemStart    = hrtime(true);
        $article      = resolveOrderArticle($db, (string)($row['medium'] ?? ''), (string)($row['mediumcodierung'] ?? ''));
        $metricItemMs = round((hrtime(true) - $itemStart) / 1e6, 2);
        if ($article === null) {
            throw new RuntimeException(
                "Keine eindeutige item_id für medium '" . (string)($row['medium'] ?? '')
                . "' und mediumcodierung '" . (string)($row['mediumcodierung'] ?? '') . "'"
            );
        }

        $payload     = buildPayload($row, $article['item_id']);
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($payloadJson === false) {
            throw new RuntimeException('JSON-Fehler: ' . json_last_error_msg());
        }

        logMessage(
            'Order-Payload Diagnose: ' . json_encode(orderPayloadLogSummary($payload, $payloadJson), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'INFO',
            $runtime
        );

        // ── Schritt 3: Übermittlung läuft ────────────────────────────────────
        setOrderStatus($db, $orderId, $sourceIdentifikation, $externalMapId, STATUS_TRANSMITTING);
        logMessage("Order {$orderId} wird übermittelt.", 'INFO', $runtime);

        ensureValidToken($tokenData, $config);
        $apiResult = sendOrderToBusinessCentral($payloadJson, $tokenData['access_token'], $config, $article);
        $metricBc  = $apiResult['metrics'] ?? [];
        logMessage(
            'BC-Antwortdiagnose: ' . json_encode([
                'run_id' => $runtime['run_id'] ?? null,
                'order_id' => $orderId,
                'identifikation' => $sourceIdentifikation,
                'http_code' => (int)$apiResult['httpCode'],
                'content_type' => $metricBc['content_type'] ?? null,
                'response_bytes' => strlen((string)$apiResult['responseBody']),
                'request_body_bytes' => $metricBc['request_bytes'] ?? null,
                'request_sha256' => $metricBc['request_sha256'] ?? null,
                'payload_transform' => $metricBc['payload_transform'] ?? 'none',
                'primary_ip' => $metricBc['primary_ip'] ?? null,
                'timing' => array_intersect_key($metricBc, array_flip(['bc_total_ms', 'bc_dns_ms', 'bc_connect_ms', 'bc_tls_ms', 'bc_ttfb_ms', 'bc_server_ms', 'throttle_wait_ms', 'http_version', 'ssl_verify_result'])),
                'request_ids' => $apiResult['responseHeaders'] ?? [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            (int)$apiResult['httpCode'] >= 400 ? 'ERROR' : 'INFO',
            $runtime
        );

        if ($apiResult['httpCode'] >= 400) {
            // FIX E: EntityWithSameKeyExists → bereits in BC vorhanden → als SENT werten.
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
                    // ── Schritt 4a: Erfolgreich (bereits vorhanden) ───────────
                    upsertOrderStatus(
                        $db, $orderId, $sourceIdentifikation, $externalMapId,
                        STATUS_SENT, $apiResult['httpCode'],
                        truncateText($apiResult['responseBody'], 60000), null, $payloadJson
                    );
                    insertOrderStatusLog(
                        $db, $orderId, $sourceIdentifikation, $externalMapId,
                        STATUS_SENT, $apiResult['httpCode'], null
                    );

                    $db->commit();
                } catch (Throwable $txEx) {
                    $db->rollback();
                    throw $txEx;
                }
                // CSV nach commit — DB-Locks freigegeben bevor File-I/O beginnt
                appendCsvMapping($runtime['csv_append_handle'], $externalMapId, $sourceIdentifikation, $orderId);

                logSuccess($runtime, $orderId, $externalMapId, $sourceIdentifikation,
                    (string)($row['medium'] ?? ''), $apiResult['httpCode'], true);
                notifyCtOrder($config, $orderId, 'resolved', 'Bestellung bereits in BC vorhanden');
                logMessage("Order {$orderId} erfolgreich abgeschlossen (bereits vorhanden).", 'INFO', $runtime);
                recordOrderMetric($runtime, $config, $orderId, $sourceIdentifikation, STATUS_SENT,
                    (int)$apiResult['httpCode'], $metricItemMs, round((hrtime(true) - $orderStart) / 1e6, 2), $metricBc);
                return;
            }

            // ── Schritt 4b: Fehler bei Übermittlung ──────────────────────────
            $errorMsg = 'HTTP-Fehler ' . $apiResult['httpCode'] . ' beim Senden';
            setOrderStatus(
                $db, $orderId, $sourceIdentifikation, $externalMapId,
                STATUS_ERROR, $apiResult['httpCode'],
                truncateText($apiResult['responseBody'], 60000),
                $errorMsg, $payloadJson
            );
            logMessage(
                "Order {$orderId} fehlgeschlagen — {$errorMsg}; BC-Antwort (redigiert, max. 12000 Zeichen): "
                . formatBcResponseForLog((string)$apiResult['responseBody'], 12000),
                'ERROR',
                $runtime
            );
            notifyCtOrder($config, $orderId, 'error', $errorMsg . ': ' . truncateText($apiResult['responseBody'], 700), (int)$apiResult['httpCode']);
            recordOrderMetric($runtime, $config, $orderId, $sourceIdentifikation, STATUS_ERROR,
                (int)$apiResult['httpCode'], $metricItemMs, round((hrtime(true) - $orderStart) / 1e6, 2), $metricBc);
            return;
        }

        // ── Schritt 4c: Erfolgreich übertragen ───────────────────────────────
        if (!$db->begin_transaction()) {
            throw new RuntimeException('DB-Transaktion konnte nicht gestartet werden: ' . $db->error);
        }
        try {
            upsertOrderStatus(
                $db, $orderId, $sourceIdentifikation, $externalMapId,
                STATUS_SENT, $apiResult['httpCode'],
                truncateText($apiResult['responseBody'], 60000), null
            );
            insertOrderStatusLog(
                $db, $orderId, $sourceIdentifikation, $externalMapId,
                STATUS_SENT, $apiResult['httpCode'], null
            );

            $db->commit();
        } catch (Throwable $txEx) {
            $db->rollback();
            throw $txEx;
        }
        // CSV nach commit — DB-Locks freigegeben bevor File-I/O beginnt
        appendCsvMapping($runtime['csv_append_handle'], $externalMapId, $sourceIdentifikation, $orderId);

        logSuccess($runtime, $orderId, $externalMapId, $sourceIdentifikation,
            (string)($row['medium'] ?? ''), $apiResult['httpCode'], false);
        notifyCtOrder($config, $orderId, 'resolved', 'Bestellung erfolgreich übertragen');
        logMessage("Order {$orderId} erfolgreich übertragen.", 'INFO', $runtime);
        recordOrderMetric($runtime, $config, $orderId, $sourceIdentifikation, STATUS_SENT,
            (int)$apiResult['httpCode'], $metricItemMs, round((hrtime(true) - $orderStart) / 1e6, 2), $metricBc);

    } catch (Throwable $e) {
        // ── Fehler: Exception während der Verarbeitung ────────────────────────
        try {
            setOrderStatus(
                $db, $orderId, $sourceIdentifikation, null,
                STATUS_ERROR, null, null,
                truncateText($e->getMessage(), 1000), $payloadJson
            );
        } catch (Throwable $nested) {
            logMessage(
                "Fehler beim Schreiben des Fehlerstatus für Order {$orderId}: " . $nested->getMessage(),
                'ERROR',
                $runtime
            );
        }

        logMessage("Order {$orderId} abgebrochen: " . $e->getMessage(), 'ERROR', $runtime);
        if ($orderId > 0) notifyCtOrder($config, $orderId, 'error', truncateText($e->getMessage(), 900));
        recordOrderMetric($runtime, $config, $orderId, $sourceIdentifikation, STATUS_ERROR,
            null, $metricItemMs, round((hrtime(true) - $orderStart) / 1e6, 2), $metricBc);
    }
}

function notifyCtOrder(array $config, int $orderId, string $status, string $message, ?int $httpCode = null): void
{
    $url = (string)($config['ct_event_url'] ?? '');
    $token = (string)($config['ct_event_token'] ?? '');
    if ($url === '' || $token === '' || !function_exists('curl_init')) return;
    $payload = json_encode([
        'source' => 'order-sync', 'key' => (string)$orderId, 'status' => $status,
        'message' => mb_substr($message, 0, 1000), 'http_code' => $httpCode,
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    if ($payload === false) return;
    $curl = curl_init($url);
    if ($curl === false) return;
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CT-Token: ' . $token],
        CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2,
        CURLOPT_RETURNTRANSFER => true,
    ]);
    $response = curl_exec($curl);
    $code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $result = is_string($response) ? json_decode($response, true) : null;
    if ($code !== 200 || !is_array($result) || ($result['ok'] ?? false) !== true) {
        error_log("Order {$orderId}: CT-Meldung konnte nicht zugestellt werden (HTTP {$code}).");
    }
}

function isAlreadySuccessfullySent(mysqli $db, int $orderId): bool
{
    $sql  = "SELECT 1 FROM orderstatus WHERE order_id = ? AND http_code IS NOT NULL AND http_code < 300 LIMIT 1";
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare isAlreadySuccessfullySent fehlgeschlagen: ' . $db->error);
    }

    $stmt->bind_param('i', $orderId);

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

function printSchema(): void
{
    $config      = buildConfig();
    $tokenData   = getAccessToken($config);
    // $metadata liegt am OData-Service-Root, nicht am Entity-Set.
    // Alles ab dem ersten "companies(...)" (inkl.) abschneiden.
    $apiUrl      = rtrim($config['bc_api_url'], '/');
    $serviceRoot = (string)preg_replace('#/companies\(.*$#', '', $apiUrl);
    $metadataUrl = $serviceRoot . '/$metadata';

    echo "GET {$metadataUrl}" . PHP_EOL;

    $ch = curl_init($metadataUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET        => true,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/xml',
            'Authorization: Bearer ' . $tokenData['access_token'],
        ],
        CURLOPT_CONNECTTIMEOUT => $config['timeouts']['connect'],
        CURLOPT_TIMEOUT        => $config['timeouts']['request'],
    ]);

    $body     = (string)curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr !== '') {
        throw new RuntimeException("cURL-Fehler: {$curlErr}");
    }

    echo "HTTP {$httpCode}" . PHP_EOL . PHP_EOL;

    if ($httpCode >= 400) {
        echo $body . PHP_EOL;
        return;
    }

    echo indentXml($body) . PHP_EOL;
}

function indentXml(string $xml): string
{
    $result  = '';
    $depth   = 0;
    $indent  = '  ';
    $tokens  = preg_split('/(<[^>]+>)/', trim($xml), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

    foreach ($tokens as $token) {
        if (preg_match('/^<\?/', $token)) {
            $result .= $token . PHP_EOL;
        } elseif (preg_match('/^<\//', $token)) {
            $depth--;
            $result .= str_repeat($indent, max(0, $depth)) . $token . PHP_EOL;
        } elseif (preg_match('/\/>$/', $token)) {
            $result .= str_repeat($indent, $depth) . $token . PHP_EOL;
        } elseif (preg_match('/^<[^\/!]/', $token)) {
            $result .= str_repeat($indent, $depth) . $token . PHP_EOL;
            $depth++;
        } else {
            $text = trim($token);
            if ($text !== '') {
                $result .= str_repeat($indent, $depth) . $text . PHP_EOL;
            }
        }
    }

    return rtrim($result);
}
 
function fetchUrl(string $url, string $accessToken, array $timeouts): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('curl_init fehlgeschlagen für: ' . $url);
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET        => true,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, application/xml, */*',
            'Authorization: Bearer ' . $accessToken,
        ],
        CURLOPT_CONNECTTIMEOUT => $timeouts['connect'],
        CURLOPT_TIMEOUT        => $timeouts['request'],
    ]);

    $body     = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException("cURL-Fehler für {$url}: {$error}");
    }

    return ['httpCode' => $httpCode, 'responseBody' => (string)$body];
}

function removeOrderBreakTags(string $value): string
{
    $pattern = <<<'REGEX'
~<br(?=[\s/>])(?:[^<>"']|"[^"]*"|'[^']*')*>|(?:&lt;|&#0*60;|&#x0*3c;)br\s*/?\s*(?:&gt;|&#0*62;|&#x0*3e;)~i
REGEX;
    $clean = preg_replace($pattern, ' ', $value, -1, $count);
    if ($clean === null) {
        throw new RuntimeException('HTML-Zeilenumbrüche konnten nicht aus den Bestelldaten entfernt werden.');
    }
    return $count > 0 ? trim($clean) : $value;
}

function buildPayload(array $row, string $itemId): array
{
    $payload = [
        'id'                  => (int)($row['id'] ?? 0),
        'adresszusatz'        => (string)($row['adresszusatz'] ?? ''),
        'iban'                => (string)($row['konto'] ?? ''),
        'firmaprivat'         => (string)(($row['firmaprivat'] ?? '') === '' ? 'firma' : ''),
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
        'medium'              => (string)($row['mediumcodierung'] ?? ''),
        'mediumcodierung'     => $itemId,
        'landAlt'             => (string)($row['land_alt'] ?? ''),
        'land'                => (string)($row['land'] ?? ''),
        'kontoinhaber'        => (string)($row['kontoinhaber'] ?? ''),
        'konto'               => '',
        'institution'         => (string)($row['firmaprivat'] ?? ''),
        'identifikation'      => (string)($row['identifikation'] ?? ''),
        'anzahl'              => (string)($row['anzahlprivate'] ?? ''),
        'anrede'              => (string)($row['anrede'] ?? ''),
        'createdOnWebsite'   => gmdate('Y-m-d\TH:i:s\Z'),
    ];

    array_walk_recursive($payload, static function (&$value): void {
        if (is_string($value)) {
            $value = removeOrderBreakTags(mb_convert_encoding($value, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252'));
        }
    });
    $payload['iban'] = mb_strcut($payload['iban'], 0, 22, 'UTF-8');
    $payload['medium'] = mb_substr($payload['medium'], 0, 6, 'UTF-8');
    $payload['institution'] = mb_substr($payload['institution'], 0, 150, 'UTF-8');

    if (strtoupper(trim($payload['zahlungsmethode'])) === 'VORKASSE') {
        $payload['kontoinhaber'] = '';
        $payload['iban']         = '';
        $payload['konto']        = '';
    }

    if (strtoupper(trim($payload['zahlungsmethode'])) === 'LAST') {
        $payload['zahlungsmethode']        = 'LASTDEB';
    }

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

function appendTransmitLog(string $file, string $articleName, string $articleId): void
{
    ensureParentDirectoryExists($file);
    $article = str_replace(["\r\n", "\r", "\n", "\0"], ' ', trim($articleName) . ' (' . $articleId . ')');
    $line = date('Y-m-d;H:i:s') . ';"' . str_replace('"', '""', $article) . '"' . "\n";
    if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
        throw new RuntimeException("Transmit-Log konnte nicht geschrieben werden: {$file}");
    }
}

/** @param array{item_id: string, name: string} $article */
function sendOrderToBusinessCentral(string $payloadJson, string $accessToken, array $config, array $article): array
{
    $ch = curl_init($config['bc_api_url']);
    if ($ch === false) {
        throw new RuntimeException('curl_init für Order-Request fehlgeschlagen.');
    }

    // Textwerte wurden vor der JSON-Kodierung bereinigt; das JSON unverändert übertragen.
    $wirePayload = $payloadJson;
    $responseHeaders = [];
    $safeHeaderNames = [
        'request-id', 'client-request-id', 'x-ms-correlation-request-id',
        'x-ms-diagnostics', 'retry-after', 'date', 'content-type',
    ];

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $wirePayload,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
            'Authorization: Bearer ' . $accessToken,
        ],
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders, $safeHeaderNames): int {
            $length = strlen($line);
            $parts = explode(':', $line, 2);
            if (count($parts) !== 2) return $length;
            $name = strtolower(trim($parts[0]));
            if (in_array($name, $safeHeaderNames, true)) {
                $responseHeaders[$name] = mb_substr(trim($parts[1]), 0, 500);
            }
            return $length;
        },
        CURLOPT_CONNECTTIMEOUT => $config['timeouts']['connect'],
        CURLOPT_TIMEOUT        => $config['timeouts']['request'],
    ]);

    // Rate-Limit: Mindestabstand zwischen zwei BC-Requests einhalten (prozessübergreifend).
    $throttleMs = bcThrottle($config);

    appendTransmitLog($config['transmit_log_file'], $article['name'], $article['item_id']);
    $responseBody = curl_exec($ch);

    if ($responseBody === false) {
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        $info = curl_getinfo($ch);
        $diagnostic = [
            'errno' => $errno,
            'error' => $error,
            'http_code' => (int)($info['http_code'] ?? 0),
            'primary_ip' => $info['primary_ip'] ?? null,
            'namelookup_ms' => round((float)($info['namelookup_time'] ?? 0) * 1000, 2),
            'connect_ms' => round((float)($info['connect_time'] ?? 0) * 1000, 2),
            'tls_verify_result' => $info['ssl_verify_result'] ?? null,
            'total_ms' => round((float)($info['total_time'] ?? 0) * 1000, 2),
            'request_bytes' => (int)($info['request_size'] ?? 0),
            'request_sha256' => hash('sha256', $wirePayload),
        ];
        curl_close($ch);
        throw new RuntimeException('cURL-Transportfehler: ' . json_encode($diagnostic, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $timing   = bcCurlTiming($ch);   // Messpunkt: BC-Übermittlung (DNS/Connect/TLS/TTFB/Total)
    $timing['throttle_wait_ms'] = $throttleMs;
    $timing['request_bytes'] = strlen($wirePayload);
    $timing['request_sha256'] = hash('sha256', $wirePayload);
    $timing['payload_transform'] = 'none';
    curl_close($ch);

    return [
        'httpCode'     => $httpCode,
        'responseBody' => $responseBody,
        'metrics'      => $timing,
        'responseHeaders' => $responseHeaders,
    ];
}

/**
 * Erzwingt eine Mindestlatenz zwischen zwei BC-Requests — prozessübergreifend über eine
 * Lock-Datei mit dem Zeitstempel des letzten Requests. Die exklusive Sperre wird während
 * des Wartens gehalten, sodass auch parallele Läufe (Cron + Force-Sync) den Abstand einhalten.
 *
 * @return float Tatsächliche Wartezeit in Millisekunden.
 */
function bcThrottle(array $config): float
{
    $minSec = max(0, (int)($config['bc_min_interval'] ?? 5));
    $file   = (string)($config['bc_throttle_file'] ?? '');
    if ($minSec <= 0 || $file === '') {
        return 0.0;
    }

    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        // Fallback: prozesslokaler Throttle, falls die Datei nicht nutzbar ist.
        static $lastLocal = 0.0;
        $now  = microtime(true);
        $wait = ($lastLocal > 0.0 && ($now - $lastLocal) < $minSec) ? ($minSec - ($now - $lastLocal)) : 0.0;
        if ($wait > 0) { usleep((int)round($wait * 1_000_000)); }
        $lastLocal = microtime(true);
        return round($wait * 1000, 2);
    }

    $waited = 0.0;
    if (flock($fh, LOCK_EX)) {
        rewind($fh);
        $raw  = stream_get_contents($fh);
        $last = (is_string($raw) && is_numeric(trim($raw))) ? (float)trim($raw) : 0.0;
        $now  = microtime(true);
        if ($last > 0.0 && ($now - $last) < $minSec) {
            $sleep  = $minSec - ($now - $last);
            usleep((int)round($sleep * 1_000_000));
            $waited = $sleep * 1000;
        }
        // Zeitstempel des jetzt ausgelösten Requests festhalten
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string)microtime(true));
        fflush($fh);
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    return round($waited, 2);
}

// ─────────────────────────────────────────────────────────────────────────────
// PERFORMANCE-METRIKEN (BC-API + Backend)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Liest die cURL-Timing-Messpunkte einer abgeschlossenen BC-Übertragung aus und
 * rechnet sie in Millisekunden um — DNS, TCP-Connect, TLS-Handshake,
 * Server-Verarbeitung (TTFB) und Gesamtdauer.
 *
 * @param \CurlHandle|resource $ch
 * @return array<string, float|int>
 */
function bcCurlTiming($ch): array
{
    $info = curl_getinfo($ch);
    $ms = static fn(string $k): float => round(((float)($info[$k] ?? 0)) * 1000, 2);

    $namelookup  = $ms('namelookup_time');
    $connect     = $ms('connect_time');
    $appconnect  = $ms('appconnect_time');    // TLS fertig (0 wenn wiederverwendet/kein TLS)
    $pretransfer = $ms('pretransfer_time');
    $starttransfer = $ms('starttransfer_time'); // TTFB

    return [
        'bc_total_ms'       => $ms('total_time'),
        'bc_dns_ms'         => $namelookup,
        'bc_connect_ms'     => max(0.0, $connect - $namelookup),
        'bc_tls_ms'         => $appconnect > 0 ? max(0.0, $appconnect - $connect) : 0.0,
        'bc_ttfb_ms'        => $starttransfer,
        'bc_server_ms'      => max(0.0, $starttransfer - $pretransfer), // reine BC-Serververarbeitung
        'bc_download_bytes' => (int)($info['size_download'] ?? 0),
        'http_version'      => (int)($info['http_version'] ?? 0),
        'content_type'      => $info['content_type'] ?? null,
        'primary_ip'        => $info['primary_ip'] ?? null,
        'ssl_verify_result' => $info['ssl_verify_result'] ?? null,
        'request_size'      => (int)($info['request_size'] ?? 0),
    ];
}

/**
 * Erfasst die Performance-Metrik einer Order: CSV-Zeile + [METRIC]-Logzeile,
 * und sammelt sie in $runtime für die Lauf-Aggregation (DB-Insert gebündelt am Ende).
 */
function recordOrderMetric(
    array &$runtime,
    array $config,
    int $orderId,
    string $identifikation,
    string $status,
    ?int $httpCode,
    float $itemMs,
    float $totalMs,
    array $bc
): void {
    // Die erzwungene Rate-Limit-Wartezeit (Throttle) ist keine Performance → aus total/backend herausrechnen.
    $throttle  = isset($bc['throttle_wait_ms']) ? (float)$bc['throttle_wait_ms'] : 0.0;
    $realTotal = max(0.0, $totalMs - $throttle);
    $bcTotal   = isset($bc['bc_total_ms']) ? (float)$bc['bc_total_ms'] : null;
    $backendMs = $bcTotal !== null ? round($realTotal - $bcTotal, 2) : round($realTotal, 2);

    $m = [
        'run_id'            => $runtime['run_id'] ?? '',
        'ts'                => date('Y-m-d H:i:s'),
        'order_id'          => $orderId,
        'identifikation'    => $identifikation,
        'http_code'         => $httpCode,
        'status'            => $status,
        'force'             => !empty($config['force']) ? 1 : 0,
        'item_ms'           => round($itemMs, 2),
        'bc_total_ms'       => $bcTotal,
        'bc_dns_ms'         => $bc['bc_dns_ms']         ?? null,
        'bc_connect_ms'     => $bc['bc_connect_ms']     ?? null,
        'bc_tls_ms'         => $bc['bc_tls_ms']         ?? null,
        'bc_ttfb_ms'        => $bc['bc_ttfb_ms']        ?? null,
        'bc_server_ms'      => $bc['bc_server_ms']      ?? null,
        'bc_download_bytes' => $bc['bc_download_bytes'] ?? null,
        'backend_ms'        => $backendMs,
        'total_ms'          => round($realTotal, 2),
    ];

    $runtime['metrics'][] = $m;
    if ($status === STATUS_SENT)      { $runtime['sent_count']  = ($runtime['sent_count']  ?? 0) + 1; }
    elseif ($status === STATUS_ERROR) { $runtime['error_count'] = ($runtime['error_count'] ?? 0) + 1; }

    if (isset($runtime['metrics_handle']) && is_resource($runtime['metrics_handle'])) {
        $csv = array_map(static fn($v) => $v === null ? '' : $v, array_values($m));
        fputcsv($runtime['metrics_handle'], $csv, CSV_SEPARATOR, CSV_ENCLOSURE, CSV_ESCAPE);
    }

    logMessage(sprintf(
        '[METRIC] order=%d http=%s status=%s bc_total=%sms bc_server=%sms bc_ttfb=%sms backend=%sms item=%sms total=%sms throttle=%sms',
        $orderId,
        $httpCode === null ? '-' : (string)$httpCode,
        $status,
        $bcTotal === null ? '-' : (string)$bcTotal,
        $m['bc_server_ms'] === null ? '-' : (string)$m['bc_server_ms'],
        $m['bc_ttfb_ms']   === null ? '-' : (string)$m['bc_ttfb_ms'],
        (string)$backendMs,
        (string)$m['item_ms'],
        (string)$m['total_ms'],
        (string)round($throttle, 2)
    ), 'INFO', $runtime);
}

/** Lineare Interpolations-Perzentile (p in 0..100) über numerische Werte. */
function metricsPercentile(array $values, float $p): ?float
{
    $vals = array_values(array_filter($values, static fn($v) => $v !== null));
    if (empty($vals)) {
        return null;
    }
    sort($vals);
    $rank = ($p / 100) * (count($vals) - 1);
    $low  = (int)floor($rank);
    $high = (int)ceil($rank);
    if ($low === $high) {
        return round((float)$vals[$low], 2);
    }
    return round((float)$vals[$low] + ((float)$vals[$high] - (float)$vals[$low]) * ($rank - $low), 2);
}

/**
 * Lauf-Zusammenfassung: aggregiert die gesammelten Order-Metriken, schreibt sie ins
 * Log und persistiert sie best-effort in die DB (order_sync_metrics + order_sync_runs).
 * Darf den Lauf niemals abbrechen.
 */
function writeRunMetrics(?mysqli $db, array $config, array &$runtime, int $candidates): void
{
    $metrics = $runtime['metrics'] ?? [];
    $runMs   = isset($runtime['started_hrtime'])
        ? round((hrtime(true) - $runtime['started_hrtime']) / 1e6, 2)
        : null;

    $bcTimes = array_values(array_filter(
        array_map(static fn($m) => $m['bc_total_ms'] ?? null, $metrics),
        static fn($v) => $v !== null
    ));

    $sent   = (int)($runtime['sent_count']  ?? 0);
    $errors = (int)($runtime['error_count'] ?? 0);
    $bcAvg  = !empty($bcTimes) ? round(array_sum($bcTimes) / count($bcTimes), 2) : null;
    $bcMax  = !empty($bcTimes) ? round((float)max($bcTimes), 2) : null;
    $bcP50  = metricsPercentile($bcTimes, 50);
    $bcP95  = metricsPercentile($bcTimes, 95);
    $thr    = ($runMs && $runMs > 0) ? round(count($metrics) / ($runMs / 1000), 2) : null;
    $mode   = !empty($config['identifikations']) ? 'manual' : 'lookback';

    $s = static fn($v) => $v === null ? '-' : (string)$v;
    logMessage('── Performance-Zusammenfassung ───────────────────', 'INFO', $runtime);
    logMessage(sprintf('  Lauf-ID     : %s  (Modus: %s, Force: %s)', $runtime['run_id'] ?? '-', $mode, !empty($config['force']) ? 'ja' : 'nein'), 'INFO', $runtime);
    logMessage(sprintf('  Kandidaten  : %d | übertragen: %d | Fehler: %d | gemessen: %d', $candidates, $sent, $errors, count($metrics)), 'INFO', $runtime);
    logMessage(sprintf('  BC-Zeit ms  : avg %s | p50 %s | p95 %s | max %s', $s($bcAvg), $s($bcP50), $s($bcP95), $s($bcMax)), 'INFO', $runtime);
    logMessage(sprintf('  Laufdauer   : %s ms | Durchsatz: %s Orders/s', $s($runMs), $s($thr)), 'INFO', $runtime);
    logMessage('──────────────────────────────────────────────────', 'INFO', $runtime);

    if (!empty($config['metrics_db']) && $db instanceof mysqli) {
        try {
            ensureMetricsTables($db);
            persistOrderMetrics($db, $metrics);
            persistRunSummary($db, [
                'run_id'      => (string)($runtime['run_id'] ?? ''),
                'started_at'  => (string)($runtime['started_at'] ?? date('Y-m-d H:i:s')),
                'finished_at' => date('Y-m-d H:i:s'),
                'mode'        => $mode,
                'force'       => !empty($config['force']) ? 1 : 0,
                'candidates'  => $candidates,
                'sent'        => $sent,
                'errors'      => $errors,
                'run_ms'      => $runMs,
                'bc_avg_ms'   => $bcAvg,
                'bc_p50_ms'   => $bcP50,
                'bc_p95_ms'   => $bcP95,
                'bc_max_ms'   => $bcMax,
                'throughput'  => $thr,
            ]);
        } catch (Throwable $e) {
            logMessage('Metrik-DB-Persistenz übersprungen: ' . $e->getMessage(), 'INFO', $runtime);
        }
    }
}

function ensureMetricsTables(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS order_sync_metrics (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        run_id VARCHAR(40) NOT NULL,
        order_id INT NOT NULL,
        identifikation VARCHAR(255) NOT NULL DEFAULT '',
        http_code SMALLINT NULL,
        status VARCHAR(50) NOT NULL DEFAULT '',
        `force` TINYINT NOT NULL DEFAULT 0,
        item_ms DOUBLE NULL,
        bc_total_ms DOUBLE NULL,
        bc_dns_ms DOUBLE NULL,
        bc_connect_ms DOUBLE NULL,
        bc_tls_ms DOUBLE NULL,
        bc_ttfb_ms DOUBLE NULL,
        bc_server_ms DOUBLE NULL,
        bc_download_bytes INT NULL,
        backend_ms DOUBLE NULL,
        total_ms DOUBLE NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_osm_run (run_id),
        INDEX idx_osm_order (order_id),
        INDEX idx_osm_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS order_sync_runs (
        run_id VARCHAR(40) NOT NULL PRIMARY KEY,
        started_at DATETIME NOT NULL,
        finished_at DATETIME NOT NULL,
        mode VARCHAR(20) NOT NULL DEFAULT 'lookback',
        `force` TINYINT NOT NULL DEFAULT 0,
        candidates INT NOT NULL DEFAULT 0,
        sent INT NOT NULL DEFAULT 0,
        errors INT NOT NULL DEFAULT 0,
        run_ms DOUBLE NULL,
        bc_avg_ms DOUBLE NULL,
        bc_p50_ms DOUBLE NULL,
        bc_p95_ms DOUBLE NULL,
        bc_max_ms DOUBLE NULL,
        throughput_per_s DOUBLE NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_osr_started (started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function persistOrderMetrics(mysqli $db, array $metrics): void
{
    if (empty($metrics)) {
        return;
    }
    $sql = "INSERT INTO order_sync_metrics
        (run_id, order_id, identifikation, http_code, status, `force`, item_ms,
         bc_total_ms, bc_dns_ms, bc_connect_ms, bc_tls_ms, bc_ttfb_ms, bc_server_ms,
         bc_download_bytes, backend_ms, total_ms)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare order_sync_metrics fehlgeschlagen: ' . $db->error);
    }
    foreach ($metrics as $m) {
        $runId  = (string)$m['run_id'];
        $oid    = (int)$m['order_id'];
        $idf    = (string)$m['identifikation'];
        $http   = $m['http_code'] !== null ? (int)$m['http_code'] : null;
        $status = (string)$m['status'];
        $force  = (int)$m['force'];
        $item   = $m['item_ms'];
        $bt     = $m['bc_total_ms'];
        $dns    = $m['bc_dns_ms'];
        $conn   = $m['bc_connect_ms'];
        $tls    = $m['bc_tls_ms'];
        $ttfb   = $m['bc_ttfb_ms'];
        $srv    = $m['bc_server_ms'];
        $dl     = $m['bc_download_bytes'] !== null ? (int)$m['bc_download_bytes'] : null;
        $bend   = $m['backend_ms'];
        $tot    = $m['total_ms'];
        // Typen: s i s i s i d d d d d d d i d d
        $stmt->bind_param(
            'sisisidddddddidd',
            $runId, $oid, $idf, $http, $status, $force, $item,
            $bt, $dns, $conn, $tls, $ttfb, $srv, $dl, $bend, $tot
        );
        $stmt->execute();
    }
    $stmt->close();
}

function persistRunSummary(mysqli $db, array $r): void
{
    $sql = "INSERT INTO order_sync_runs
        (run_id, started_at, finished_at, mode, `force`, candidates, sent, errors,
         run_ms, bc_avg_ms, bc_p50_ms, bc_p95_ms, bc_max_ms, throughput_per_s)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
         finished_at=VALUES(finished_at), candidates=VALUES(candidates), sent=VALUES(sent),
         errors=VALUES(errors), run_ms=VALUES(run_ms), bc_avg_ms=VALUES(bc_avg_ms),
         bc_p50_ms=VALUES(bc_p50_ms), bc_p95_ms=VALUES(bc_p95_ms), bc_max_ms=VALUES(bc_max_ms),
         throughput_per_s=VALUES(throughput_per_s)";
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare order_sync_runs fehlgeschlagen: ' . $db->error);
    }
    $runId = (string)$r['run_id'];
    $sa    = (string)$r['started_at'];
    $fa    = (string)$r['finished_at'];
    $mode  = (string)$r['mode'];
    $force = (int)$r['force'];
    $cand  = (int)$r['candidates'];
    $sent  = (int)$r['sent'];
    $errs  = (int)$r['errors'];
    $runMs = $r['run_ms'];
    $avg   = $r['bc_avg_ms'];
    $p50   = $r['bc_p50_ms'];
    $p95   = $r['bc_p95_ms'];
    $max   = $r['bc_max_ms'];
    $thr   = $r['throughput'];
    // Typen: s s s s i i i i d d d d d d
    $stmt->bind_param(
        'ssssiiiidddddd',
        $runId, $sa, $fa, $mode, $force, $cand, $sent, $errs,
        $runMs, $avg, $p50, $p95, $max, $thr
    );
    $stmt->execute();
    $stmt->close();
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

function logStartupInfo(mysqli $db, array $config, array $runtime): void
{
    $schema = 'unbekannt';
    $result = $db->query('SELECT DATABASE()');
    if ($result instanceof mysqli_result) {
        $row    = $result->fetch_row();
        $schema = $row[0] ?? 'unbekannt';
        $result->free();
    }

    $host        = $config['db']['host'];
    $lookback    = max(1, (int)$config['lookback_days']);
    $csvFile     = $config['csv_file'];
    $logFile     = $config['log_file'];
    $successLog  = $config['success_log_file'];
    $bcUrl       = $config['bc_api_url'];
    // Nur Host+Pfad zeigen, keinen Query-String (könnte Credentials enthalten)
    $bcDisplay   = preg_replace('/\?.*$/', '', $bcUrl) ?: $bcUrl;

    logMessage('── Konfiguration ────────────────────────────────', 'INFO', $runtime);
    logMessage("  DB-Host    : {$host}", 'INFO', $runtime);
    logMessage("  DB-Schema  : {$schema}", 'INFO', $runtime);
    logMessage("  Tabellen   : z2 (Bestellquelle), orderstatus (Übertragungsstatus),", 'INFO', $runtime);
    logMessage("               orderstatus_log (Lifecycle), item (Medium→item_id-Mapping)", 'INFO', $runtime);
    logMessage("  Lookback   : {$lookback} Tag(e) rückwirkend ab heute 00:00 Uhr", 'INFO', $runtime);
    logMessage("  Batch-Limit: " . BATCH_SIZE . " Orders pro Lauf", 'INFO', $runtime);
    logMessage("  BC-API     : {$bcDisplay}", 'INFO', $runtime);
    logMessage("  CSV-Mapping: {$csvFile}", 'INFO', $runtime);
    logMessage("  Run-Log    : {$logFile}  (wird bei jedem Start überschrieben)", 'INFO', $runtime);
    logMessage("  Success-Log: {$successLog}  (dauerhaftes Append)", 'INFO', $runtime);
    logMessage("  Transmit-Log: {$config['transmit_log_file']}  (ein Eintrag je BC-POST-Versuch)", 'INFO', $runtime);
    logMessage('─────────────────────────────────────────────────', 'INFO', $runtime);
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

/** Diagnostic shape only: never put payment credentials or customer data in run logs. */
function orderPayloadLogSummary(array $payload, string $payloadJson): array
{
    $shape = [];
    foreach ($payload as $key => $value) {
        $shape[$key] = [
            'type' => get_debug_type($value),
            'length' => is_string($value) ? mb_strlen($value) : null,
            'empty' => $value === null || $value === '' || $value === [],
        ];
    }

    return [
        'json_bytes' => strlen($payloadJson),
        'sha256' => hash('sha256', $payloadJson),
        'fields' => $shape,
        'safe_values' => array_intersect_key($payload, array_flip([
            'id', 'identifikation', 'medium', 'mediumcodierung', 'betrag',
            'zahlungsmethode', 'anzahl', 'createdOnWebsite',
        ])),
        'required_present' => [
            'vorname' => trim((string)($payload['vorname'] ?? '')) !== '',
            'nachname' => trim((string)($payload['nachname'] ?? '')) !== '',
            'strasse' => trim((string)($payload['strasse'] ?? '')) !== '',
            'ort' => trim((string)($payload['ort'] ?? '')) !== '',
        ],
        'bank_fields_present' => [
            'iban' => trim((string)($payload['iban'] ?? '')) !== '',
            'konto' => trim((string)($payload['konto'] ?? '')) !== '',
            'blz' => trim((string)($payload['blz'] ?? '')) !== '',
            'bic' => trim((string)($payload['bic'] ?? '')) !== '',
        ],
    ];
}

function redactDiagnosticValue(mixed $value, string $key = ''): mixed
{
    if (preg_match('/iban|konto|blz|bic|kontoinhaber|password|secret|token|authorization|email|e-mail|firstname|lastname|vorname|nachname|strasse|straße|ort|plz|address/i', $key)) {
        return '[REDACTED]';
    }
    if (is_array($value)) {
        foreach ($value as $childKey => $child) {
            $value[$childKey] = redactDiagnosticValue($child, (string)$childKey);
        }
        return $value;
    }
    if (!is_string($value)) return $value;
    $value = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[EMAIL]', $value) ?? $value;
    return preg_replace('/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]){11,30}\b/i', '[IBAN]', $value) ?? $value;
}

function formatBcResponseForLog(string $body, int $maxLength): string
{
    $decoded = json_decode($body, true);
    if (is_array($decoded)) {
        $body = (string)json_encode(redactDiagnosticValue($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        $body = (string)redactDiagnosticValue($body);
    }
    $body = str_replace(["\r", "\n"], ['\\r', '\\n'], $body);
    return (string)truncateText($body, $maxLength);
}

function printDbSchema(): void
{
    echo <<<'SQL'
-- ─────────────────────────────────────────────────────────────────────────────
-- orderstatus  —  Aktueller Status jeder Bestellung (UPSERTable)
-- ─────────────────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS orderstatus (
    order_id         INT             NOT NULL PRIMARY KEY,
    identifikation   VARCHAR(255)    NOT NULL DEFAULT '',
    external_id      INT                      DEFAULT NULL,
    status           VARCHAR(50)     NOT NULL
                         COMMENT 'queued | transmitting | sent | error | retry | pending',
    http_code        SMALLINT                 DEFAULT NULL,
    response_body    LONGTEXT                 DEFAULT NULL,
    error_message    TEXT                     DEFAULT NULL,
    updated_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_os_identifikation (identifikation(40)),
    INDEX idx_os_status         (status),
    INDEX idx_os_updated_at     (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Aktueller Status pro Bestellung — wird geupsertet';

-- ─────────────────────────────────────────────────────────────────────────────
-- orderstatus_log  —  Vollständiger Lifecycle jeder Bestellung (append-only)
-- Jede Statusänderung erzeugt eine neue Zeile; kein UPDATE, kein DELETE.
-- ─────────────────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS orderstatus_log (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id       INT             NOT NULL,
    identifikation VARCHAR(255)    NOT NULL DEFAULT '',
    external_id    INT                      DEFAULT NULL,
    status         VARCHAR(50)     NOT NULL
                       COMMENT 'queued | transmitting | sent | error | retry',
    http_code      SMALLINT                 DEFAULT NULL,
    error_message  TEXT                     DEFAULT NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_osl_order_id   (order_id),
    INDEX idx_osl_status     (status),
    INDEX idx_osl_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Lifecycle-Log jeder Bestellung — ein Eintrag pro Statuswechsel';

-- ─────────────────────────────────────────────────────────────────────────────
-- Lifecycle-Übersicht für das Admin-Backend
-- ─────────────────────────────────────────────────────────────────────────────
-- SELECT
--     l.order_id,
--     l.identifikation,
--     l.external_id,
--     l.status,
--     l.http_code,
--     l.error_message,
--     l.created_at,
--     TIMESTAMPDIFF(SECOND,
--         LAG(l.created_at) OVER (PARTITION BY l.order_id ORDER BY l.id),
--         l.created_at
--     ) AS sekunden_seit_vorherigem_schritt
-- FROM orderstatus_log l
-- ORDER BY l.order_id, l.id;

SQL;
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
