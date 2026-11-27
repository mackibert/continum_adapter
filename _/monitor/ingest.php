<?php
declare(strict_types=1);

$cfg = require __DIR__ . '/config.php';
echo var_dump($cfg);
require __DIR__ . '/lib.php';

require_api_key($cfg['api_key']);

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '[]', true);

if (!is_array($data)) {
  json_response(['error' => 'invalid_json'], 400);
}

$machine = (string)($data['machine'] ?? '');
$job     = (string)($data['job'] ?? '');
$status  = (string)($data['status'] ?? '');
$duration_ms = isset($data['duration_ms']) ? (int)$data['duration_ms'] : null;
$exit_code   = isset($data['exit_code']) ? (int)$data['exit_code'] : null;
$message     = isset($data['message']) ? mb_substr((string)$data['message'], 0, 1024) : null;

if ($machine === '' || $job === '' || !in_array($status, ['started','success','failed'], true)) {
  json_response(['error' => 'missing_fields'], 400);
}

try {
  $pdo = pdo($cfg['db']);
  $stmt = $pdo->prepare("
    INSERT INTO monitor_heartbeats (machine, job, status, duration_ms, exit_code, message)
    VALUES (:machine, :job, :status, :duration_ms, :exit_code, :message)
  ");
  $stmt->execute([
    ':machine' => $machine,
    ':job' => $job,
    ':status' => $status,
    ':duration_ms' => $duration_ms,
    ':exit_code' => $exit_code,
    ':message' => $message,
  ]);
} catch (Throwable $e) {
  json_response(['error' => 'db_error', 'detail' => $e->getMessage()], 500);
}

json_response(['ok' => true]);
