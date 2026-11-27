<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

/**
 * CLI Heartbeat writer
 *
 * Usage:
 *   php heartbeat.php <machine> <job> <started|success|failed> <duration_ms_or_null> <exit_code_or_null> <message_or_empty>
 *
 * Examples:
 *   php heartbeat.php app01 mailer_sync started null null "started"
 *   php heartbeat.php app01 mailer_sync success 1234 0 "ok"
 *   php heartbeat.php app01 mailer_sync failed 9000 1 "Fatal: ..."
 */

$machine = $argv[1] ?? gethostname();
$job     = $argv[2] ?? '';
$status  = $argv[3] ?? '';

$duration_ms = $argv[4] ?? null;
$exit_code   = $argv[5] ?? null;
$message     = $argv[6] ?? null;

if ($job === '' || !in_array($status, ['started','success','failed'], true)) {
  fwrite(STDERR, "Usage: php heartbeat.php <machine> <job> <started|success|failed> <duration_ms_or_null> <exit_code_or_null> <message>\n");
  exit(2);
}

$duration_ms = ($duration_ms === null || $duration_ms === 'null' || $duration_ms === '') ? null : (int)$duration_ms;
$exit_code   = ($exit_code === null || $exit_code === 'null' || $exit_code === '') ? null : (int)$exit_code;
$message     = $message === null ? null : mb_substr((string)$message, 0, 1024);

$dsn  = 'mysql:host=localhost;dbname=DHSADAPTER_TEST;charset=utf8mb4';
$user = 'admin';
$pass = dhsRequiredEnv('DHS_MIGRATED_MONITOR_HEARTBEAT_PHP_421FD083_PASS_1');

try {
  $pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);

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
  // Cron darf nicht wegen Monitoring scheitern
  fwrite(STDERR, "heartbeat db error: " . $e->getMessage() . "\n");
  exit(0);
}
