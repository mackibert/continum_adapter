<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$dsn  = 'mysql:host=localhost;dbname=DHSADAPTER_TEST;charset=utf8mb4';
$user = 'admin';
$pass = dhsRequiredEnv('DHS_MIGRATED_MONITOR_OVERVIEW_PHP_48C7476F_PASS_1');

// Optional: simple key protection (?key=...)
// $expectedKey = 'CHANGE_ME_LONG_RANDOM';
// $gotKey = $_GET['key'] ?? '';
// if (!hash_equals($expectedKey, (string)$gotKey)) { http_response_code(401); echo '{"error":"unauthorized"}'; exit; }

function db_health(PDO $pdo): array {
  $t0 = microtime(true);
  $pdo->query('SELECT 1')->fetch();
  $ms = (int)round((microtime(true) - $t0) * 1000);

  $want = ['Threads_running','Connections','Slow_queries','Uptime'];
  $status = [];
  foreach ($pdo->query("SHOW GLOBAL STATUS") as $row) {
    if (in_array($row['Variable_name'], $want, true)) {
      $status[$row['Variable_name']] = is_numeric($row['Value']) ? (int)$row['Value'] : $row['Value'];
    }
  }
  return ['ok' => true, 'latency_ms' => $ms, 'status' => $status];
}

function iso(?string $dt): ?string { return $dt ? (new DateTime($dt))->format(DateTime::ATOM) : null; }

$sla = [
  // aus deinem Cronfile abgeleitet (konservativ)
  'server-status' => 6 * 60,
  'mailer_sync'   => 6 * 60,
  'gob_sts_order' => 6 * 60,
  'cronwatch'     => 15 * 60,
  'overall_report'=> 10 * 60,

  'git_cron'      => 45 * 60,
  'event_sync'    => 45 * 60,
  'event_catcher' => 45 * 60,

  'ba_bestellungen_sync' => 15 * 60,

  'morning_news'  => 6 * 60 * 60,     // 0 */2
  'nav_sync'      => 36 * 60 * 60,    // täglich 04:10
  'nav_sync_neu'  => 36 * 60 * 60,    // täglich 04:20

  'ba_sync'       => 3 * 60 * 60,     // stündlich
  'ap_sync'       => 3 * 60 * 60,

  'sprechstunde'  => 60 * 60,         // */20
  'stats'         => 36 * 60 * 60,    // täglich
  'status'        => 36 * 60 * 60,
  'report'        => 36 * 60 * 60,
  'z2cleanup'     => 36 * 60 * 60,
  'z2'            => 36 * 60 * 60,
  'ord_beauftragte'=> 36 * 60 * 60,
  'ordernumber'   => 36 * 60 * 60,
  'ordernumber_companies'=> 36 * 60 * 60,
  'tcheck'        => 12 * 60 * 60,    // 05:30
];

// falls Job nicht in Map: default SLA
$defaultSla = 6 * 60;

try {
  $pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);

  // DB Health
  try {
    $db = db_health($pdo);
  } catch (Throwable $e) {
    $db = ['ok' => false, 'error' => 'db_health_failed', 'detail' => $e->getMessage()];
  }

  // latest per machine+job
  $rows = $pdo->query("
    SELECT h1.machine, h1.job, h1.status, h1.ts, h1.duration_ms, h1.exit_code, h1.message
    FROM monitor_heartbeats h1
    INNER JOIN (
      SELECT machine, job, MAX(ts) AS max_ts
      FROM monitor_heartbeats
      GROUP BY machine, job
    ) h2
    ON h1.machine=h2.machine AND h1.job=h2.job AND h1.ts=h2.max_ts
    ORDER BY h1.machine, h1.job
  ")->fetchAll();

  $now = time();
  $byMachine = [];
  foreach ($rows as $r) {
    $m = $r['machine'];
    $job = $r['job'];
    $ts = strtotime($r['ts']) ?: 0;

    $jobSla = $sla[$job] ?? $defaultSla;
    $age = $now - $ts;

    $state = 'ok';
    if ($r['status'] === 'failed') $state = 'fail';
    elseif ($age > $jobSla) $state = 'stale';

    $byMachine[$m] ??= ['machine' => $m, 'jobs' => [], 'summary' => ['ok'=>0,'stale'=>0,'fail'=>0,'total'=>0]];
    $byMachine[$m]['jobs'][] = [
      'job' => $job,
      'status' => $r['status'],
      'state' => $state,
      'ts' => iso($r['ts']),
      'age_seconds' => $age,
      'sla_seconds' => $jobSla,
      'duration_ms' => $r['duration_ms'] !== null ? (int)$r['duration_ms'] : null,
      'exit_code' => $r['exit_code'] !== null ? (int)$r['exit_code'] : null,
      'message' => $r['message'],
    ];

    $byMachine[$m]['summary']['total']++;
    $byMachine[$m]['summary'][$state === 'ok' ? 'ok' : ($state === 'fail' ? 'fail' : 'stale')]++;
  }

  echo json_encode([
    'ts' => (new DateTime())->format(DateTime::ATOM),
    'db' => $db,
    'machines' => array_values($byMachine),
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['error' => 'backend_failed', 'detail' => $e->getMessage()]);
}
