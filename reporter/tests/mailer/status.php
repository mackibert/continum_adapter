<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function env(string $key, string $default = ''): string { return $default; }
require dirname(__DIR__, 2) . '/mailer.php';

$checks = 0;
function check(bool $ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}

$attempt = str_repeat('a', 32);
$messageId = '<' . $attempt . '@example.invalid>';
$accepted = "=== receiver@example.invalid ===\nattempt_id: {$attempt}\nmessage_id: {$messageId}\n"
    . "started_at: 2026-10-19T12:00:00+00:00\nconnect: smtp.example.invalid:587 enc=tls from=sender@example.invalid\n"
    . "< 220 smtp fixture\n> EHLO < 250-fixture\n> AUTH LOGIN < 235 OK\n"
    . "> MAIL FROM < 250 OK\n> RCPT TO:receiver@example.invalid < 250 OK\n"
    . "dsn: requested SUCCESS,FAILURE,DELAY; return=HDRS; envid={$attempt}\n"
    . "> DATA < 250 2.0.0 Ok: queued as ABC123DEF456\naccepted_at: 2026-10-19T12:00:01+00:00\noutcome: accepted\n";
$trace = mailerSmtpTrace($accepted);
check(count($trace) === 1, 'One trace per recipient, not one per SMTP line');
$entry = $trace[0];
foreach ([
    'recipient' => 'receiver@example.invalid', 'status' => 'accepted', 'code' => 250,
    'message_id' => $messageId, 'attempt_id' => $attempt, 'server' => 'smtp.example.invalid:587',
    'envelope_from' => 'sender@example.invalid', 'queue_id' => 'ABC123DEF456',
    'started_at' => '2026-10-19T12:00:00+00:00', 'accepted_at' => '2026-10-19T12:00:01+00:00',
    'delivery' => 'unknown',
] as $field => $value) check($entry[$field] === $value, 'Parsed field ' . $field);
check(mailerSmtpCode($accepted) === 250, 'Final DATA reply, not 220 greeting or 235 AUTH');
check(mailerSmtpCode(str_replace("\n", "\r\n", $accepted)) === 250, 'CRLF dialogue retains acceptance evidence');
check(mailerSmtpCode("connect: smtp:587 enc=tls from=sender@example.invalid\n> DATA < 250-incomplete") === null, 'Incomplete legacy DATA continuation is not acceptance');
check(mailerSmtpCode("connect: smtp:587 enc=tls from=sender@example.invalid\n> DATA < 250-first\r\n250 final\r\n") === 250, 'Valid multiline final DATA reply is acceptance');
check(mailerSmtpCode($accepted . "stage: QUIT\nwarning: received 500 on QUIT\n") === 250, 'QUIT warning cannot undo acceptance');
check(mailerSmtpCode(str_replace("outcome: accepted\n", '', $accepted) . "stage: QUIT\nFEHLER: Erwartet 221, erhalten: 500\n") === 250, 'Legacy quit failure with proven DATA acceptance remains accepted');

$prefix = "=== receiver@example.invalid ===\nconnect: smtp:587 enc=tls from=sender@example.invalid\n< 220 greeting\n> EHLO < 250 OK\n";
foreach ([
    [$prefix . "FEHLER: SMTP-Fehler: Erwartet 250, erhalten: 550 5.1.1 no user\nstage: RCPT TO\n", 'failed', 550],
    [$prefix . "FEHLER: Erwartet 250, erhalten: 451 4.4.1 temporary\n", 'failed', 451],
    [$prefix . "FEHLER: SMTP-Verbindung fehlgeschlagen\noutcome: not_sent\n", 'failed', null],
    [$prefix . "FEHLER: SMTP-Antwort unvollständig\noutcome: unknown\n", 'unknown', null],
    [$prefix, 'unknown', null],
    ['', 'unknown', null],
    ['(kein Response)', 'unknown', null],
    ['source: test 250 220 235', 'unknown', null],
    ['HTTP 200 OK', 'unknown', null],
    ['250 2.0.0 OK ABC123DEF456 - smtp.example.invalid', 'accepted', 250],
    ['receiver@example.invalid: 250 2.0.0 OK ABC123DEF456', 'accepted', 250],
    ['receiver@example.invalid: FEHLER: Erwartet 250, erhalten: 550 no user', 'failed', 550],
    ['550 5.1.1 no user', 'failed', 550],
] as [$raw, $status, $code]) {
    check(mailerSmtpTrace($raw)[0]['status'] === $status, 'Trace status: ' . $raw);
    check(mailerSmtpCode($raw) === $code, 'Effective code: ' . $raw);
}
$mixed = $accepted . "\n=== failed@example.invalid ===\nFEHLER: Erwartet 250, erhalten: 550 no user";
check(count(mailerSmtpTrace($mixed)) === 2, 'Multiple modern recipient blocks');
check(mailerSmtpCode($mixed) === 550, 'Mixed result must not conceal rejected recipient');
$mixed = "one@example.invalid: 250 OK\ntwo@example.invalid: FEHLER: Erwartet 250, erhalten: 550 no user";
check(count(mailerSmtpTrace($mixed)) === 2 && mailerSmtpCode($mixed) === 550, 'Multiple legacy recipients');
$exchange = mailerSmtpTrace('250 2.6.0 <fixture@exchange.invalid> [InternalId=12345678] Queued mail for delivery')[0];
check($exchange['queue_id'] === '12345678', 'Exchange InternalId');
check($exchange['server_message_id'] === '<fixture@exchange.invalid>', 'Server response ID retained separately from generated Message-ID');
check($exchange['message_id'] === null, 'No fabricated own Message-ID for historical mail');
check(mailerSmtpTrace('250 2.0.0 OK completed')[0]['queue_id'] === null, 'Do not mistake ordinary SMTP text for queue ID');
check(mailerSmtpCode('2500 invalid') === null, 'No partial status-code match');

$mail = ['id' => 42, 'address' => 'receiver@example.invalid', 'subject' => 'Fixture',
    'timestamp' => '2026-10-19 14:00:00', 'smtp_response' => $accepted];
$report = mailerTraceReport($mail);
foreach (['ABC123DEF456', $messageId, 'smtp.example.invalid:587', '2026-10-19T12:00:01',
    'Envelope-Absender / DSN-Ziel', 'Kein Nachweis', 'SMTP-Rohdialog:'] as $needle) {
    check(str_contains($report, $needle), 'Trace export contains ' . $needle);
}
check(!str_contains($report, 'Zugestellt'), 'Export never fabricates delivery');

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE mailer (id INTEGER PRIMARY KEY, address TEXT, subject TEXT, content TEXT,
    checksum TEXT UNIQUE, timestamp TEXT, smtp_response TEXT)');
check(logMailerEntry($db, 'receiver@example.invalid', 'Fixture', '<p>Test</p>', $accepted, 'test'), 'First send attempt logged');
$second = str_replace($attempt, str_repeat('b', 32), $accepted);
check(logMailerEntry($db, 'receiver@example.invalid', 'Fixture', '<p>Test</p>', $second, 'test'), 'Identical resend logged separately by attempt ID');
check((int)$db->query('SELECT COUNT(*) FROM mailer')->fetchColumn() === 2, 'Repeated content no longer silently deduplicated');
$multi = $accepted . "\n=== second@example.invalid ===\nattempt_id: " . str_repeat('c', 32)
    . "\n> DATA < 250 queued as SECOND123456\noutcome: accepted\n";
check(logMailerEntry($db, 'second@example.invalid', 'Fixture', '', $multi), 'Reused mailer can log one recipient');
$saved = $db->query("SELECT smtp_response FROM mailer WHERE address = 'second@example.invalid'")->fetchColumn();
check(str_contains($saved, 'SECOND123456') && !str_contains($saved, 'ABC123DEF456'), 'No previous recipient trace leaks into next row');
foreach (['timestamp', 'smtp_response'] as $column) {
    check($db->query("SELECT {$column} FROM mailer LIMIT 1")->fetchColumn() !== '', 'Saved ' . $column);
}
$log = tempnam(sys_get_temp_dir(), 'mailer_error_test_');
$oldLog = ini_get('error_log');
try {
    ini_set('error_log', $log);
    check(!logMailerEntry($db, 'receiver@example.invalid', 'Fixture', '<p>Test</p>', $accepted), 'Duplicate logging is explicit, not INSERT IGNORE');
    $db->exec('DROP TABLE mailer');
    check(!logMailerEntry($db, 'receiver@example.invalid', 'Fixture', '', $second), 'Log failure returned separately');
    check(str_contains(file_get_contents($log), 'Mailer-Protokollierung fehlgeschlagen'), 'Log errors visible in standard error log');
} finally {
    ini_set('error_log', $oldLog);
    unlink($log);
}

class PartialSmtpWriter {
    public $context;
    public static string $written = '';
    public static bool $fail = false;
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool { return true; }
    public function stream_write(string $data): int {
        if (self::$fail) return 0;
        $part = substr($data, 0, 7);
        self::$written .= $part;
        return strlen($part);
    }
}
stream_wrapper_register('smtp-partial-test', PartialSmtpWriter::class);
$socket = fopen('smtp-partial-test://fixture', 'w');
try {
    $write = new ReflectionMethod(SmtpMailer::class, 'writeAll');
    $payload = str_repeat('abc', 10000);
    $write->invoke(new SmtpMailer(), $socket, $payload);
    check(PartialSmtpWriter::$written === $payload, 'Partial socket writes are fully drained across chunks');
    PartialSmtpWriter::$fail = true;
    try {
        $write->invoke(new SmtpMailer(), $socket, 'fail');
        throw new LogicException('Write failure not raised');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'SMTP-Schreibfehler'), 'Zero-byte write fails explicitly');
    }
} finally {
    fclose($socket);
    stream_wrapper_unregister('smtp-partial-test');
}
echo "{$checks} mailer status/logging checks passed.\n";
