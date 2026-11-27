<?php
require_once __DIR__ . '/config/bootstrap.php';

// =========================
// DB KONFIGURATION
// =========================
return [
	'host'     => dhsRequiredEnv('IONOS_DB_HOST'),
	'port'     => (int) dhsRequiredEnv('IONOS_DB_PORT'),
	'name'     => dhsRequiredEnv('IONOS_DB_NAME'),
	'user'     => dhsRequiredEnv('IONOS_DB_USER'),
	'pass'     => dhsRequiredEnv('IONOS_DB_PASS'),
	'charset'  => dhsEnvValue('IONOS_DB_CHARSET', 'utf8')
];
?>
