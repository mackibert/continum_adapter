<?php
require_once __DIR__ . '/config/bootstrap.php';

// =========================
// DB KONFIGURATION
// =========================
$db = [
  'host' => dhsRequiredEnv('APP_DB_HOST'),
  'db'   => dhsRequiredEnv('APP_DB_NAME'),
  'user' => dhsRequiredEnv('APP_DB_USER'),
  'pass' => dhsRequiredEnv('APP_DB_PASS'),
  'charset' => dhsEnvValue('APP_DB_CHARSET', 'utf8mb4'),
];

$config = [
  'host' => dhsRequiredEnv('APP_DB_HOST'),
  'db'   => dhsRequiredEnv('APP_DB_NAME'),
  'user' => dhsRequiredEnv('APP_DB_USER'),
  'pass' => dhsRequiredEnv('APP_DB_PASS'),
  'charset' => dhsEnvValue('APP_DB_CHARSET', 'utf8mb4'),
];