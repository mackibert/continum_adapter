<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function env(string $key, string $default = ''): string { return $default; }
require dirname(__DIR__, 2) . '/mailer.php';

$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$mailer = new SmtpMailer($input['config']);
$db = null;
$errorLog = null;
if (!empty($input['send_and_log'])) {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if (empty($input['log_failure'])) {
        $db->exec('CREATE TABLE mailer (address TEXT,subject TEXT,content TEXT,checksum TEXT,timestamp TEXT,smtp_response TEXT)');
    }
    $errorLog = tempnam(sys_get_temp_dir(), 'smtp_client_log_');
    ini_set('error_log', $errorLog);
}
$results = [];
for ($i = 0; $i < ($input['repeat'] ?? 1); $i++) {
    $ok = $db ? $mailer->sendAndLog($db, 'recipient@example.invalid', 'SMTP-Test', '<p>Test</p>', 'fixture')
        : $mailer->send($input['to'] ?? 'recipient@example.invalid',
            $input['subject'] ?? 'SMTP-Test – äöü', '<p>Test</p>', ".dot\n..two\nTest", $input['attachments'] ?? []);
    $results[] = [
        'ok' => $ok, 'errors' => $mailer->getErrors(),
        'log' => $mailer->getSmtpLogText(), 'trace' => mailerSmtpTrace($mailer->getSmtpLogText()),
        'code' => mailerSmtpCode($mailer->getSmtpLogText()),
    ];
}
if ($errorLog !== null) {
    $results[0]['logging_error'] = file_get_contents($errorLog);
    $results[0]['logged_rows'] = empty($input['log_failure']) ? (int)$db->query('SELECT COUNT(*) FROM mailer')->fetchColumn() : 0;
    unlink($errorLog);
}
echo json_encode($results, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
