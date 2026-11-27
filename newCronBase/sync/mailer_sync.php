<?php
declare(strict_types=1);

/**
 * mailer_sync.php
 *
 * Sync: source.mailer -> dest.mailer
 * - Ziel hat auto_increment id => id wird NICHT inserted
 * - Cursor: (timestamp, id) aus Quelle (weil timestamp nicht eindeutig)
 * - Dedup: Wenn checksum vorhanden -> nur insert, wenn checksum im Ziel nicht existiert
 *
 * Cron: * * * * * /usr/bin/php /data/app/scripts/mailer_sync.php >> /var/log/mailer_sync.log 2>&1
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../env_loader.php';

// Credentials aus zentraler .env
$config = [
  'src' => [
    'dsn'  => 'mysql:host=' . dhsCfg('DB_TEST_HOST') . ':' . dhsCfg('DB_TEST_PORT', '24964') . ';dbname=' . dhsCfg('DB_TEST_NAME') . ';charset=utf8mb4',
    'user' => dhsCfg('DB_TEST_USER'),
    'pass' => dhsCfg('DB_TEST_PASS'),
  ],
  'dst' => [
    'dsn'  => 'mysql:host=' . dhsCfg('DB_ADAPTER_HOST') . ';dbname=' . dhsCfg('DB_ADAPTER_NAME') . ';charset=utf8mb4',
    'user' => dhsCfg('DB_ADAPTER_USER'),
    'pass' => dhsCfg('DB_ADAPTER_PASS'),
  ],

  'table' => 'mailer',

  // Max. Datensätze pro Lauf
  'limit' => 500,

  // Merkt sich den letzten Cursor
  'state_file' => __DIR__ . '/mailer_sync.state.json',

  // Dedup: checksum im Ziel abgleichen (empfohlen)
  'dedup_by_checksum' => true,
];

function pdo(array $db): PDO {
  return new PDO($db['dsn'], $db['user'], $db['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4",
  ]);
}

function loadState(string $file): array {
  if (!is_file($file)) {
    return ['last_ts' => null, 'last_id' => 0];
  }
  $json = json_decode((string)file_get_contents($file), true);
  if (!is_array($json)) {
    return ['last_ts' => null, 'last_id' => 0];
  }
  return [
    'last_ts' => $json['last_ts'] ?? null,
    'last_id' => (int)($json['last_id'] ?? 0),
  ];
}

function saveState(string $file, ?string $lastTs, int $lastId): void {
  $tmp = $file . '.tmp';
  file_put_contents($tmp, json_encode(['last_ts' => $lastTs, 'last_id' => $lastId], JSON_PRETTY_PRINT));
  rename($tmp, $file);
}

function qid(string $name): string {
  return '`' . str_replace('`', '``', $name) . '`';
}

$now = date('c');
echo "[$now] mailer_sync start\n";

$src = pdo($config['src']);
$dst = pdo($config['dst']);

$state  = loadState($config['state_file']);
$lastTs = $state['last_ts']; // string wie "2026-02-23 06:12:00"
$lastId = (int)$state['last_id'];

$limit = (int)$config['limit'];
$table = $config['table'];

/**
 * 1) Neue Daten aus Quelle holen.
 * Cursor-Logik:
 * - wenn lastTs null: hole die letzten $limit (oder alles ab Beginn, je nach Wunsch)
 * - sonst: (timestamp > lastTs) OR (timestamp = lastTs AND id > lastId)
 */
if ($lastTs === null) {
  // Erstlauf: sinnvollerweise "ab jetzt" oder "letzte N" – hier: letzte N (damit nicht riesig).
  $sql = "SELECT `timestamp`, `address`, `subject`, `content`, `checksum`, `id`
          FROM " . qid($table) . "
          ORDER BY `timestamp` ASC, `id` ASC
          LIMIT " . $limit;
  $stmt = $src->query($sql);
} else {
  $sql = "SELECT `timestamp`, `address`, `subject`, `content`, `checksum`, `id`
          FROM " . qid($table) . "
          WHERE (`timestamp` > :ts)
             OR (`timestamp` = :ts AND `id` > :id)
          ORDER BY `timestamp` ASC, `id` ASC
          LIMIT " . $limit;
  $stmt = $src->prepare($sql);
  $stmt->execute([':ts' => $lastTs, ':id' => $lastId]);
}

$rows = $stmt->fetchAll();
echo "[$now] fetched: " . count($rows) . " (cursor last_ts=" . var_export($lastTs, true) . ", last_id=$lastId)\n";

if (!$rows) {
  echo "[$now] nothing to do\n";
  exit(0);
}

/**
 * 2) Optional: Dedup über checksum gegen Ziel
 */
$filtered = $rows;

if ($config['dedup_by_checksum']) {
  $checksums = [];
  foreach ($rows as $r) {
    if (!empty($r['checksum'])) {
      $checksums[] = (string)$r['checksum'];
    }
  }
  $checksums = array_values(array_unique($checksums));

  if ($checksums) {
    // IN(...) in Chunks, damit es nicht zu groß wird
    $existing = [];
    $chunkSize = 500;

    for ($i = 0; $i < count($checksums); $i += $chunkSize) {
      $chunk = array_slice($checksums, $i, $chunkSize);
      $ph = implode(',', array_fill(0, count($chunk), '?'));

      $q = "SELECT `checksum` FROM " . qid($table) . " WHERE `checksum` IN ($ph)";
      $st = $dst->prepare($q);
      $st->execute($chunk);

      foreach ($st->fetchAll() as $e) {
        if (!empty($e['checksum'])) {
          $existing[(string)$e['checksum']] = true;
        }
      }
    }

    $filtered = array_values(array_filter($rows, function ($r) use ($existing) {
      $cs = $r['checksum'] ?? null;
      if (!$cs) {
        // wenn checksum NULL/leer => nicht dedupbar, wir ignorieren ihn
        return false;
      }
      // Nur synchronisieren, wenn checksum im Ziel NICHT existiert (ungleich/neu)
      return !isset($existing[(string)$cs]);
    }));

    echo "[$now] dedup_by_checksum: kept " . count($filtered) . " / " . count($rows) . "\n";
  }
}

/**
 * 3) Insert in Ziel (ohne id)
 */
if (!$filtered) {
  // Nichts zu inserten, aber Cursor trotzdem vorschieben, damit wir nicht hängen bleiben.
  $lastRow = end($rows);
  $newLastTs = (string)$lastRow['timestamp'];
  $newLastId = (int)$lastRow['id'];
  saveState($config['state_file'], $newLastTs, $newLastId);
  echo "[$now] nothing inserted (all deduped), cursor advanced to ts=$newLastTs id=$newLastId\n";
  exit(0);
}

$dst->beginTransaction();
try {
  $cols = ['timestamp', 'address', 'subject', 'content', 'checksum']; // id bewusst NICHT
  $colList = implode(', ', array_map('qid', $cols));

  $one = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
  $all = implode(',', array_fill(0, count($filtered), $one));

  $insSql = "INSERT INTO " . qid($table) . " ($colList) VALUES $all";
  $ins = $dst->prepare($insSql);

  $bind = [];
  foreach ($filtered as $r) {
    foreach ($cols as $c) {
      $bind[] = $r[$c] ?? null;
    }
  }

  $ins->execute($bind);
  $dst->commit();

  // Cursor immer auf letzte gelesene Zeile der Quelle setzen (nicht nur auf inserted)
  $lastRow = end($rows);
  $newLastTs = (string)$lastRow['timestamp'];
  $newLastId = (int)$lastRow['id'];

  saveState($config['state_file'], $newLastTs, $newLastId);

  echo "[" . date('c') . "] inserted=" . count($filtered) . ", cursor ts=$newLastTs id=$newLastId\n";
} catch (Throwable $e) {
  $dst->rollBack();
  echo "[" . date('c') . "] ERROR: " . $e->getMessage() . "\n";
  throw $e;
}
