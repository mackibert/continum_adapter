<?php
declare(strict_types=1);
/**
 * FRB-Proxy Monitoring — Receiver
 * POST https://app01-live/monitoring/events
 *
 * Erwartet JSON-Body (Monitor::buildPayload-Schema):
 *   request_id, timestamp, source, event_type, severity, context
 *
 * Auth: Authorization: Bearer <MONITOR_AUTH_TOKEN>
 * Kein Session-Start, kein HTML-Output.
 */
require_once dirname(__DIR__) . '/config.php';

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

// ── Auth ──────────────────────────────────────────────────────────────────────
$expected = env('MONITOR_AUTH_TOKEN', '');
if ($expected !== '') {
    $sent = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!hash_equals('Bearer ' . $expected, $sent)) {
        http_response_code(401);
        echo json_encode(['error' => 'unauthorized']);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

// ── Payload ───────────────────────────────────────────────────────────────────
$body    = (string)file_get_contents('php://input');
$payload = json_decode($body, true);

if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_json']);
    exit;
}

foreach (['request_id', 'event_type', 'severity'] as $f) {
    if (empty($payload[$f])) {
        http_response_code(400);
        echo json_encode(['error' => 'missing_field', 'field' => $f]);
        exit;
    }
}

if (!in_array($payload['severity'], ['INFO', 'WARN', 'ERROR'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_severity']);
    exit;
}

// ── DB ────────────────────────────────────────────────────────────────────────
$db = getDb();

$db->exec("CREATE TABLE IF NOT EXISTS frb_monitor_events (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id  VARCHAR(64)                      NOT NULL DEFAULT '',
    ts          DATETIME(3)                      NULL,
    source      VARCHAR(50)                      NOT NULL DEFAULT '',
    event_type  VARCHAR(50)                      NOT NULL DEFAULT '',
    severity    ENUM('INFO','WARN','ERROR')       NOT NULL DEFAULT 'INFO',
    context     JSON                             NULL,
    received_at TIMESTAMP                        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fme_ts    (ts),
    INDEX idx_fme_type  (event_type),
    INDEX idx_fme_sev   (severity),
    INDEX idx_fme_req   (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Timestamp parsen (ISO-8601 mit Millisekunden)
$ts = gmdate('Y-m-d H:i:s');
if (!empty($payload['timestamp'])) {
    try {
        $dt = new DateTimeImmutable($payload['timestamp']);
        $ts = $dt->format('Y-m-d H:i:s.v');
    } catch (\Exception $e) {}
}

$db->prepare(
    "INSERT INTO frb_monitor_events (request_id, ts, source, event_type, severity, context)
     VALUES (:rid, :ts, :src, :type, :sev, :ctx)"
)->execute([
    ':rid'  => substr($payload['request_id'], 0, 64),
    ':ts'   => $ts,
    ':src'  => substr($payload['source'] ?? 'frb-proxy', 0, 50),
    ':type' => substr($payload['event_type'], 0, 50),
    ':sev'  => $payload['severity'],
    ':ctx'  => json_encode($payload['context'] ?? [], JSON_UNESCAPED_UNICODE),
]);

http_response_code(204);
