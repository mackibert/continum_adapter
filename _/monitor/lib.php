<?php
declare(strict_types=1);

function json_response(array $data, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function require_api_key(string $expected): void {
  $got = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['key'] ?? '');

  /*if (!hash_equals($expected, (string)$got)) {
    json_response(['error' => 'unauthorized'], 401);
  }*/

}

function pdo(array $cfg): PDO {
  static $pdo;
  if ($pdo instanceof PDO) return $pdo;
  $pdo = new PDO($cfg['dsn'], $cfg['user'], $cfg['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  return $pdo;
}

function tail_file(string $path, int $lines = 200): array {
  if (!is_file($path)) return ['ok' => false, 'error' => 'file_not_found', 'path' => $path];
  if (!is_readable($path)) return ['ok' => false, 'error' => 'file_not_readable', 'path' => $path];

  $lines = max(1, min($lines, 2000));
  $fp = fopen($path, 'rb');
  if (!$fp) return ['ok' => false, 'error' => 'open_failed', 'path' => $path];

  $buffer = '';
  $pos = -1;
  $lineCount = 0;
  $stat = fstat($fp);
  $size = $stat['size'] ?? 0;

  while ($size + $pos >= 0) {
    fseek($fp, $pos, SEEK_END);
    $char = fgetc($fp);
    if ($char === "\n") {
      $lineCount++;
      if ($lineCount > $lines) break;
    }
    $buffer = $char . $buffer;
    $pos--;
    if (strlen($buffer) > 1024 * 1024 * 2) { // max 2MB
      break;
    }
  }
  fclose($fp);

  $out = preg_split("/\r?\n/", trim($buffer));
  return [
    'ok' => true,
    'path' => $path,
    'lines' => array_slice($out, -$lines),
  ];
}

function db_health(PDO $pdo): array {
  $t0 = microtime(true);
  $pdo->query('SELECT 1')->fetch();
  $ms = (int)round((microtime(true) - $t0) * 1000);

  $statusKeys = ['Threads_running', 'Connections', 'Slow_queries', 'Uptime'];
  $status = [];
  $stmt = $pdo->query("SHOW GLOBAL STATUS");
  foreach ($stmt as $row) {
    if (in_array($row['Variable_name'], $statusKeys, true)) {
      $status[$row['Variable_name']] = is_numeric($row['Value']) ? (int)$row['Value'] : $row['Value'];
    }
  }

  return [
    'ok' => true,
    'latency_ms' => $ms,
    'status' => $status,
  ];
}
