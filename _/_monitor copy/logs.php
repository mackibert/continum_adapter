<?php
declare(strict_types=1);

$cfg = require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

require_api_key($cfg['api_key']);

$key = (string)($_GET['key_name'] ?? '');
$lines = isset($_GET['lines']) ? (int)$_GET['lines'] : 200;

if ($key === '' || !isset($cfg['log_paths'][$key])) {
  json_response(['error' => 'unknown_log_key'], 400);
}

$res = tail_file($cfg['log_paths'][$key], $lines);
json_response($res, $res['ok'] ? 200 : 500);
