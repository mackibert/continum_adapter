<?php
declare(strict_types=1);


$cfg = require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

// Wenn CLI, setze $_SERVER['HTTP_X_API_KEY'] auf den erwarteten Key
if (php_sapi_name() === 'cli') {
  $_SERVER['HTTP_X_API_KEY'] = $cfg['api_key'];
}
require_api_key($cfg['api_key']);

$pdo = pdo($cfg['db']);

$machines = [];
$stmt = $pdo->query("
  SELECT machine, MAX(ts) AS last_seen
  FROM monitor_heartbeats
  GROUP BY machine
  ORDER BY machine
");
foreach ($stmt as $row) {
  $machines[$row['machine']] = [
    'machine' => $row['machine'],
    'last_seen' => $row['last_seen'],
  ];
}

// DB Health zentral
$db = ['ok' => false];
try { $db = db_health($pdo); } catch (Throwable $e) {
  $db = ['ok' => false, 'error' => 'db_connect_failed', 'detail' => $e->getMessage()];
}

// Cron-Status je Maschine: pro Job letztes Event
$cron = [];
$stmt = $pdo->query("
  SELECT h1.machine, h1.job, h1.status, h1.ts, h1.duration_ms, h1.exit_code, h1.message
  FROM monitor_heartbeats h1
  INNER JOIN (
    SELECT machine, job, MAX(ts) AS max_ts
    FROM monitor_heartbeats
    GROUP BY machine, job
  ) h2
  ON h1.machine = h2.machine AND h1.job = h2.job AND h1.ts = h2.max_ts
  ORDER BY h1.machine, h1.job
");
foreach ($stmt as $row) {
  $cron[$row['machine']] ??= [];
  $cron[$row['machine']][] = $row;
}

// Zusammenfassung je Maschine (Counts)
$cron_summary = [];
foreach ($cron as $m => $jobs) {
  $ok = $warn = $fail = 0;
  foreach ($jobs as $j) {
    if ($j['status'] === 'success') $ok++;
    elseif ($j['status'] === 'failed') $fail++;
    else $warn++; // started/unknown -> warn
  }
  $cron_summary[$m] = ['ok' => $ok, 'warn' => $warn, 'fail' => $fail, 'total' => count($jobs)];
}

json_response([
  'ts' => date('c'),
  'db' => $db,
  'machines' => array_values($machines),
  'cron_summary' => $cron_summary,
  'cron_latest' => $cron,
]);
