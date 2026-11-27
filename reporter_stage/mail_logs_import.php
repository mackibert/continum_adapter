<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$options = getopt('', ['init', 'help', 'log-dir:', 'max-seconds:']);
if (isset($options['help'])) {
    echo "php mail_logs_import.php [--init] [--log-dir=/var/log] [--max-seconds=240]\n";
    echo "--init legt die InnoDB-Tabellen an und importiert anschließend. Verbindung: getDb() / DB_ORIGIN aus .env.\n";
    exit(0);
}
define('DHS_API_REQUEST', true);
try {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/lib/mail_log_import.php';
    $directory = $options['log-dir'] ?? '/var/log';
    $seconds = filter_var($options['max-seconds'] ?? 240, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!is_string($directory) || !is_dir($directory) || $seconds === false) throw new InvalidArgumentException('Logverzeichnis oder Zeitlimit ungültig. Siehe --help.');
    $import = new MailLogImport(getDb());
    if (isset($options['init'])) $import->init();
    $result = $import->run($directory, $seconds);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
    exit(!$result['ok'] ? 1 : ($result['paused'] ? 2 : 0));
} catch (Throwable $error) {
    fwrite(STDERR, 'Mail-Log-Import fehlgeschlagen: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
