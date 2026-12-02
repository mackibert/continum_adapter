<?php
declare(strict_types=1);
define('DHS_API_REQUEST', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/restful_services_data.php';
require_once __DIR__ . '/restful_ap_data.php';
require_once __DIR__ . '/restful_ba_data.php';
require_once __DIR__ . '/restful_ba_orders_data.php';
require_once __DIR__ . '/restful_lksk_data.php';
require_once __DIR__ . '/restful_services_notifications.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function rfRespond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$endpoint = (string)($_GET['endpoint'] ?? basename((string)$path));
$routes = ['rf_status' => 'status', 'rf_events' => 'events', 'rf_landkreise' => 'landkreise', 'rf_aktionspartner' => 'aktionspartner', 'rf_ba' => 'ba', 'rf_ba_bestellungen' => 'ba_bestellungen', 'rf_lksk' => 'lksk'];
if (!isset($routes[$endpoint])) rfRespond(404, ['ok' => false, 'error' => 'not_found']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    rfRespond(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$expectedToken = trim((string)env('RF_API_TOKEN', (string)(getenv('RF_API_TOKEN') ?: '')));
$authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$providedToken = preg_match('/^Bearer\s+(.+)$/i', $authorization, $match)
    ? trim($match[1])
    : trim((string)($_SERVER['HTTP_X_RF_TOKEN'] ?? ''));
if ($expectedToken === '') rfRespond(503, ['ok' => false, 'error' => 'service_not_configured']);
if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    rfRespond(401, ['ok' => false, 'error' => 'unauthorized']);
}

$raw = (string)file_get_contents('php://input');
if ($raw === '' || strlen($raw) > 12 * 1024 * 1024) rfRespond(413, ['ok' => false, 'error' => 'invalid_or_oversized_body']);
try {
    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    rfRespond(400, ['ok' => false, 'error' => 'invalid_json']);
}
if (!is_array($payload)) rfRespond(400, ['ok' => false, 'error' => 'json_object_required']);

try {
    $db = getDb();
    rfEnsureTables($db);

    if ($routes[$endpoint] === 'status') {
        try {
            $timestamp = rfParseTimestamp($payload['timestamp'] ?? null);
        } catch (InvalidArgumentException $error) {
            rfRespond(400, ['ok' => false, 'error' => $error->getMessage()]);
        }
        $usedEndpoint = trim((string)($payload['used_endpoint'] ?? ''));
        $httpStatus = filter_var($payload['status'] ?? null, FILTER_VALIDATE_INT);
        $description = trim((string)($payload['description'] ?? ''));
        $runId = trim((string)($payload['run_id'] ?? ''));
        if ($usedEndpoint === '' || strlen($usedEndpoint) > 255 || !str_starts_with($usedEndpoint, '/')
            || $httpStatus === false || $httpStatus < 100 || $httpStatus > 599 || $description === '') {
            rfRespond(400, ['ok' => false, 'error' => 'timestamp, used_endpoint, HTTP status and description are required']);
        }
        if ($runId !== '' && !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $runId)) {
            rfRespond(400, ['ok' => false, 'error' => 'invalid_run_id']);
        }
        $stmt = $db->prepare('INSERT INTO rf_status_log (run_id, timestamp, used_endpoint, status, description) VALUES (:run, :ts, :endpoint, :status, :description)');
        $stmt->execute([
            ':run' => $runId !== '' ? $runId : null,
            ':ts' => $timestamp,
            ':endpoint' => $usedEndpoint,
            ':status' => $httpStatus,
            ':description' => mb_substr($description, 0, 8000),
        ]);
        rfRespond(201, ['ok' => true, 'id' => (int)$db->lastInsertId()]);
    }

    $runId = trim((string)($payload['run_id'] ?? bin2hex(random_bytes(16))));
    if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $runId)) {
        rfRespond(400, ['ok' => false, 'error' => 'invalid_run_id']);
    }

    if ($routes[$endpoint] === 'lksk') {
        $engine = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lksk'")->fetchColumn();
        if (strcasecmp((string)$engine, 'InnoDB') !== 0) throw new RuntimeException('LKSK-Snapshot erfordert vorhandene InnoDB-Tabelle lksk.');
        $columns = $db->query('SHOW COLUMNS FROM `lksk`')->fetchAll(PDO::FETCH_COLUMN);
        try {
            $districts = rfNormalizeLkskBatch($payload['lksk'] ?? null, $columns);
        } catch (InvalidArgumentException $error) {
            rfRespond(400, ['ok' => false, 'error' => $error->getMessage()]);
        }
        $source = mb_substr(trim((string)($payload['source'] ?? 'lksk_dump.php')), 0, 120);
        $db->prepare("INSERT INTO rf_lksk_runs (run_id, source, state, received_count, result_http, description, started_at, finished_at)
            VALUES (:run, :source, 'processing', :count, NULL, 'LKSK-Snapshot wird verarbeitet.', CURRENT_TIMESTAMP(3), NULL)
            ON DUPLICATE KEY UPDATE source=VALUES(source), state='processing', received_count=VALUES(received_count), result_http=NULL,
                description='LKSK-Snapshot wird verarbeitet.', started_at=CURRENT_TIMESTAMP(3), finished_at=NULL")
            ->execute([':run' => $runId, ':source' => $source, ':count' => count($districts)]);
        rfReplaceLkskSnapshot($db, $districts);
        $db->prepare("UPDATE rf_lksk_runs SET state='succeeded', result_http=200, description=:description, finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run")
            ->execute([':description' => count($districts) . ' LKSK-Datensaetze erfolgreich uebernommen.', ':run' => $runId]);
        rfRespond(200, ['ok' => true, 'run_id' => $runId, 'received' => count($districts), 'state' => 'succeeded']);
    }

    if ($routes[$endpoint] === 'ba_bestellungen') {
        $schemas = [];
        foreach (['baorder', 'bamaterial'] as $table) {
            $engineQuery = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table');
            $engineQuery->execute([':table' => $table]);
            if (strcasecmp((string)$engineQuery->fetchColumn(), 'InnoDB') !== 0) {
                throw new RuntimeException('BA-Snapshot erfordert vorhandene InnoDB-Tabelle ' . $table);
            }
            $schemas[$table] = $db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
        }
        try {
            $snapshots = rfNormalizeBaOrders($payload['baorder'] ?? null, $payload['bamaterial'] ?? null, $schemas['baorder'], $schemas['bamaterial']);
        } catch (InvalidArgumentException $error) {
            rfRespond(400, ['ok' => false, 'error' => $error->getMessage()]);
        }
        $counts = ['baorder' => count($snapshots['baorder']), 'bamaterial' => count($snapshots['bamaterial'])];
        $source = mb_substr(trim((string)($payload['source'] ?? 'ba_bestellungen_dump.php')), 0, 120);
        $db->prepare("INSERT INTO rf_ba_bestellungen_runs (run_id, source, state, received_count, result_http, description, started_at, finished_at)
            VALUES (:run, :source, 'processing', :count, NULL, 'BA-Snapshot wird verarbeitet.', CURRENT_TIMESTAMP(3), NULL)
            ON DUPLICATE KEY UPDATE source=VALUES(source), state='processing', received_count=VALUES(received_count), result_http=NULL,
                description='BA-Snapshot wird verarbeitet.', started_at=CURRENT_TIMESTAMP(3), finished_at=NULL")
            ->execute([':run' => $runId, ':source' => $source, ':count' => array_sum($counts)]);
        rfReplaceBaOrders($db, $snapshots);
        $db->prepare("UPDATE rf_ba_bestellungen_runs SET state='succeeded', result_http=200, description=:description, finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run")
            ->execute([':description' => $counts['baorder'] . ' Bestellungen und ' . $counts['bamaterial'] . ' Material-Datensaetze gemeinsam uebernommen.', ':run' => $runId]);
        rfRespond(200, ['ok' => true, 'run_id' => $runId, 'received' => array_sum($counts), 'counts' => $counts, 'state' => 'succeeded']);
    }

    if ($routes[$endpoint] === 'aktionspartner') {
        $engine = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ap'")->fetchColumn();
        if (strcasecmp((string)$engine, 'InnoDB') !== 0) throw new RuntimeException('AP-Snapshot erfordert eine vorhandene InnoDB-Tabelle ap.');
        $columns = $db->query('SHOW COLUMNS FROM `ap`')->fetchAll(PDO::FETCH_COLUMN);
        try {
            $partners = rfNormalizeApBatch($payload['aktionspartner'] ?? null, $columns);
        } catch (InvalidArgumentException $error) {
            rfRespond(400, ['ok' => false, 'error' => $error->getMessage()]);
        }
        $source = mb_substr(trim((string)($payload['source'] ?? 'aktionspartner_dump.php')), 0, 120);
        $db->prepare("INSERT INTO rf_aktionspartner_runs (run_id, source, state, received_count, result_http, description, started_at, finished_at)
            VALUES (:run, :source, 'processing', :count, NULL, 'AP-Snapshot wird verarbeitet.', CURRENT_TIMESTAMP(3), NULL)
            ON DUPLICATE KEY UPDATE source=VALUES(source), state='processing', received_count=VALUES(received_count), result_http=NULL,
                description='AP-Snapshot wird verarbeitet.', started_at=CURRENT_TIMESTAMP(3), finished_at=NULL")
            ->execute([':run' => $runId, ':source' => $source, ':count' => count($partners)]);
        rfReplaceApSnapshot($db, $partners);
        $db->prepare("UPDATE rf_aktionspartner_runs SET state='succeeded', result_http=200, description=:description, finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run")
            ->execute([':description' => count($partners) . ' Aktionspartner erfolgreich in ap übernommen.', ':run' => $runId]);
        rfRespond(200, ['ok' => true, 'run_id' => $runId, 'received' => count($partners), 'state' => 'succeeded']);
    }

    if ($routes[$endpoint] === 'ba') {
        $engine = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ba'")->fetchColumn();
        if (strcasecmp((string)$engine, 'InnoDB') !== 0) {
            throw new RuntimeException('BA-Snapshot erfordert eine vorhandene InnoDB-Tabelle ba.');
        }
        $columns = $db->query('SHOW COLUMNS FROM `ba`')->fetchAll(PDO::FETCH_COLUMN);
        try {
            $beauftragte = rfNormalizeBaBatch($payload['ba'] ?? null, $columns);
        } catch (InvalidArgumentException $error) {
            rfRespond(400, ['ok' => false, 'error' => $error->getMessage()]);
        }
        $source = mb_substr(trim((string)($payload['source'] ?? 'beauftragte_dump.php')), 0, 120);
        $db->prepare("INSERT INTO rf_ba_runs (run_id, source, state, received_count, result_http, description, started_at, finished_at)
            VALUES (:run, :source, 'processing', :count, NULL, 'BA-Snapshot wird verarbeitet.', CURRENT_TIMESTAMP(3), NULL)
            ON DUPLICATE KEY UPDATE source=VALUES(source), state='processing', received_count=VALUES(received_count), result_http=NULL,
                description='BA-Snapshot wird verarbeitet.', started_at=CURRENT_TIMESTAMP(3), finished_at=NULL")
            ->execute([':run' => $runId, ':source' => $source, ':count' => count($beauftragte)]);
        rfReplaceBaSnapshot($db, $beauftragte);
        $db->prepare("UPDATE rf_ba_runs SET state='succeeded', result_http=200, description=:description, finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run")
            ->execute([':description' => count($beauftragte) . ' Beauftragte erfolgreich in ba übernommen.', ':run' => $runId]);
        rfRespond(200, ['ok' => true, 'run_id' => $runId, 'received' => count($beauftragte), 'state' => 'succeeded']);
    }

    if ($routes[$endpoint] === 'landkreise') {
        try {
            $rows = rfNormalizeLandkreiseBatch($payload['landkreise'] ?? null);
        } catch (InvalidArgumentException $error) {
            rfRespond(400, ['ok' => false, 'error' => $error->getMessage()]);
        }
        $source = mb_substr(trim((string)($payload['source'] ?? 'landkreise_dump.php')), 0, 120);
        $db->prepare("INSERT INTO rf_landkreise_runs (run_id, source, state, received_count, result_http, description, started_at, finished_at)
            VALUES (:run, :source, 'processing', :count, NULL, 'Landkreis-Snapshot wird verarbeitet.', CURRENT_TIMESTAMP(3), NULL)
            ON DUPLICATE KEY UPDATE source=VALUES(source), state='processing', received_count=VALUES(received_count), result_http=NULL,
                                    description='Landkreis-Snapshot wird verarbeitet.', started_at=CURRENT_TIMESTAMP(3), finished_at=NULL")
            ->execute([':run' => $runId, ':source' => $source, ':count' => count($rows)]);

        $fields = rfLandkreiseFields();
        $quotedFields = implode(', ', array_map(static fn(string $field): string => '`' . $field . '`', $fields));
        $placeholders = implode(', ', array_map(static fn(string $field): string => ':' . $field, $fields));
        $insert = $db->prepare('INSERT INTO `landkreise` (' . $quotedFields . ') VALUES (' . $placeholders . ')');
        $db->beginTransaction();
        try {
            $db->exec('DELETE FROM `landkreise`');
            foreach ($rows as $row) $insert->execute($row);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            $db->prepare("UPDATE rf_landkreise_runs SET state='failed', result_http=500, description=:description, finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run")
                ->execute([':description' => 'Landkreis-Snapshot konnte nicht übernommen werden.', ':run' => $runId]);
            throw $error;
        }

        $db->prepare("UPDATE rf_landkreise_runs SET state='succeeded', result_http=200, description=:description, finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run")
            ->execute([':description' => count($rows) . ' Landkreise erfolgreich in landkreise übernommen.', ':run' => $runId]);
        rfRespond(200, ['ok' => true, 'run_id' => $runId, 'received' => count($rows), 'state' => 'succeeded']);
    }

    try {
        $events = rfNormalizeEventBatch($payload['events'] ?? null, $temporaryTitles, $timeCorrections);
    } catch (InvalidArgumentException $error) {
        rfRespond(400, ['ok' => false, 'error' => $error->getMessage()]);
    }
    $source = mb_substr(trim((string)($payload['source'] ?? 'event_dump.php')), 0, 120);
    $db->prepare("INSERT INTO rf_event_runs (run_id, source, state, received_count, result_http, description, started_at, finished_at)
        VALUES (:run, :source, 'processing', :count, NULL, 'Event-Snapshot wird verarbeitet.', CURRENT_TIMESTAMP(3), NULL)
        ON DUPLICATE KEY UPDATE source=VALUES(source), state='processing', received_count=VALUES(received_count), result_http=NULL,
                                description='Event-Snapshot wird verarbeitet.', started_at=CURRENT_TIMESTAMP(3), finished_at=NULL")
        ->execute([':run' => $runId, ':source' => $source, ':count' => count($events)]);

    $fields = rfEventFields();
    $quotedFields = implode(', ', array_map(static fn(string $field): string => '`' . $field . '`', $fields));
    $placeholders = implode(', ', array_map(static fn(string $field): string => ':' . $field, $fields));
    $insert = $db->prepare('INSERT INTO `event` (' . $quotedFields . ') VALUES (' . $placeholders . ')');
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM `event`');
        foreach ($events as $event) $insert->execute($event);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare("UPDATE rf_event_runs SET state='failed', result_http=500, description=:description, finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run")
            ->execute([':description' => 'Event-Snapshot konnte nicht übernommen werden.', ':run' => $runId]);
        throw $error;
    }

    $importDescription = count($events) . ' Events erfolgreich in event übernommen. Temporäre Titel: ' . count($temporaryTitles) . '. Endzeitkorrekturen: ' . count($timeCorrections) . '.';
    $db->prepare("UPDATE rf_event_runs SET state='succeeded', result_http=200, description=:description, finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run")
        ->execute([':description' => $importDescription, ':run' => $runId]);
    $notification = rfNotifyTemporaryEventTitles(trim(env('RF_EVENT_TITLE_NOTIFY_EMAIL', 'schramm@objectix.de')), $runId, $source, 'succeeded', count($events), $temporaryTitles, null, $timeCorrections);
    try {
        $db->prepare('UPDATE rf_event_runs SET description=:description WHERE run_id=:run')
            ->execute([':description' => $importDescription . ' Titel-Benachrichtigung: ' . $notification . '.', ':run' => $runId]);
    } catch (Throwable $notificationLogError) {
        error_log('RF event notification status logging: ' . get_class($notificationLogError));
    }
    rfRespond(200, ['ok' => true, 'run_id' => $runId, 'received' => count($events), 'state' => 'succeeded',
        'temporary_titles' => $temporaryTitles, 'time_corrections' => $timeCorrections, 'title_notification' => $notification]);
} catch (Throwable $error) {
    if ($endpoint === 'rf_lksk' && isset($db, $runId) && $db instanceof PDO) {
        try {
            $db->prepare("UPDATE rf_lksk_runs SET state='failed', result_http=503, description='Interner Fehler bei der LKSK-Verarbeitung.', finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run AND state='processing'")
                ->execute([':run' => $runId]);
        } catch (Throwable) {
        }
    }
    if ($endpoint === 'rf_ba_bestellungen' && isset($db, $runId) && $db instanceof PDO) {
        try {
            $db->prepare("UPDATE rf_ba_bestellungen_runs SET state='failed', result_http=503, description='BA-Import fehlgeschlagen; keine Teiluebernahme.', finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run AND state='processing'")
                ->execute([':run' => $runId]);
        } catch (Throwable) {
        }
    }
    if ($endpoint === 'rf_aktionspartner' && isset($db, $runId) && $db instanceof PDO) {
        try {
            $db->prepare("UPDATE rf_aktionspartner_runs SET state='failed', result_http=503, description='Interner Fehler bei der AP-Verarbeitung.', finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run AND state='processing'")
                ->execute([':run' => $runId]);
        } catch (Throwable) {
        }
    }
    if ($endpoint === 'rf_ba' && isset($db, $runId) && $db instanceof PDO) {
        try {
            $db->prepare("UPDATE rf_ba_runs SET state='failed', result_http=503, description='BA-Snapshot fehlgeschlagen; vorhandener Bestand bleibt erhalten.', finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run AND state='processing'")
                ->execute([':run' => $runId]);
        } catch (Throwable) {
        }
    }
    if ($endpoint === 'rf_events' && isset($db, $runId) && $db instanceof PDO && is_string($runId)) {
        try {
            $db->prepare("UPDATE rf_event_runs SET state='failed', result_http=503, description='Interner Fehler bei der Event-Verarbeitung.', finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run AND state='processing'")
                ->execute([':run' => $runId]);
        } catch (Throwable) {
        }
    }
    if ($endpoint === 'rf_events' && (!empty($temporaryTitles) || !empty($timeCorrections)) && isset($source, $events, $runId) && !isset($notification)) {
        $notification = rfNotifyTemporaryEventTitles(trim(env('RF_EVENT_TITLE_NOTIFY_EMAIL', 'schramm@objectix.de')), $runId, $source, 'failed', count($events), $temporaryTitles, null, $timeCorrections);
        try {
            $db->prepare('UPDATE rf_event_runs SET description=CONCAT(description, :notification) WHERE run_id=:run')
                ->execute([':notification' => ' Temporäre Titel: ' . count($temporaryTitles) . '. Endzeitkorrekturen: ' . count($timeCorrections) . '. Titel-Benachrichtigung: ' . $notification . '.', ':run' => $runId]);
        } catch (Throwable) {
        }
    }
    if (isset($db, $runId) && $db instanceof PDO && is_string($runId) && $endpoint === 'rf_landkreise') {
        try {
            $db->prepare("UPDATE rf_landkreise_runs SET state='failed', result_http=503, description='Interner Fehler bei der Landkreis-Verarbeitung.', finished_at=CURRENT_TIMESTAMP(3) WHERE run_id=:run AND state='processing'")
                ->execute([':run' => $runId]);
        } catch (Throwable) {
        }
    }
    error_log('RF API ' . $endpoint . ': ' . get_class($error) . ': ' . mb_substr($error->getMessage(), 0, 1000));
    rfRespond(503, ['ok' => false, 'error' => 'service_unavailable']);
}