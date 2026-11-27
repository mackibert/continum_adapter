<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/mail_log_import.php';

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$dsn = getenv('MAIL_LOG_TEST_DSN');
if (!$dsn) {
    fwrite(STDERR, "Set MAIL_LOG_TEST_DSN to an EMPTY isolated MySQL database named dhs_mail_log_import_test. No application .env is loaded.\n");
    exit(1);
}
$db = new PDO($dsn, getenv('MAIL_LOG_TEST_USER') ?: 'root', getenv('MAIL_LOG_TEST_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
]);
check($db->query('SELECT DATABASE()')->fetchColumn() === 'dhs_mail_log_import_test', 'Refuse non-test database');
check((int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn() === 0, 'Refuse nonempty test database');
$directory = sys_get_temp_dir() . '/dhs-mail-import-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$created = [];
function writeLog(string $name, string $content, bool $append = false): void {
    global $directory, $created;
    $created[$name] = true;
    file_put_contents($directory . '/' . $name, $content, $append ? FILE_APPEND : 0);
}
function archive(string $source, string $destination): void {
    global $directory, $created;
    $created[$destination] = true;
    $process = proc_open(['xz', '-c', '--', $directory . '/' . $source], [
        0 => ['file', '/dev/null', 'r'], 1 => ['file', $directory . '/' . $destination, 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    check(is_resource($process), 'Start XZ fixture');
    $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
    check(proc_close($process) === 0, 'Create XZ fixture: ' . $error);
}
try {
    $import = new MailLogImport($db);
    $import->init();
    $import->init();
    $sent = "Oct 20 04:01:00 mx postfix/smtp[12]: ABC123: to=<MEMBER@example.invalid>, status=sent (250 accepted)\n";
    $sender = "Oct 20 04:00:00 mx postfix/qmgr[12]: ABC123: from=<sender@example.invalid>, size=512, nrcpt=2\n";
    $removed = "Oct 20 04:02:00 mx postfix/qmgr[12]: ABC123: removed\n";
    writeLog('mail.log', $sent . "Oct 20 04:01:00 mx postfix/smtp[12]: ABC123: to=<other@example.invalid>, status=bounced\n" . $removed);
    writeLog('mail.info', $sent);
    writeLog('mail.log.1', $sender);
    writeLog('archive-source', "Oct 19 04:00:00 mx postfix/smtp[13]: OLD123: to=<member@example.invalid>, status=deferred\n");
    archive('archive-source', 'mail.log.2.xz');
    $result = $import->run($directory);
    check($result['ok'] && !$result['paused'] && $result['inserted'] === 5, 'Initial import/dedup/archive');
    $view = memberMailLogsFromDb($db, 'MEMBER@example.invalid');
    check(count($view['entries']) === 4 && $view['warnings'] === [] && $view['imported_at'] !== null, 'Database-only view with import metadata');
    check(in_array(trim($sender), array_column($view['entries'], 'line'), true), 'Queue correlation across rotations');
    check(!in_array('failed', array_column($view['entries'], 'status'), true), 'Other recipient delivery excluded');
    $sentRows = array_values(array_filter($view['entries'], static fn(array $entry): bool => $entry['status'] === 'sent'));
    check(count($sentRows[0]['files']) === 2, 'Multiple log sources merged');
    check($import->run($directory)['processed'] === 0, 'No re-reading completed files');

    writeLog('mail.log', "Oct 20 04:03:00 mx postfix/smtp[12]: NEW123: to=<member@example.invalid>, status=deferred", true);
    check($import->run($directory)['processed'] === 0, 'Incomplete active line deferred');
    writeLog('mail.log', "\n", true);
    check($import->run($directory)['inserted'] === 1, 'Completed appended line imported exactly once');
    // Existing inode follows rename; the replacement current file starts at offset zero.
    rename($directory . '/mail.log', $directory . '/mail.warn.1');
    $created['mail.warn.1'] = true;
    writeLog('mail.log', "Oct 20 04:04:00 mx postfix/smtp[12]: NEW123: to=<member@example.invalid>, status=sent\n");
    check($import->run($directory)['inserted'] === 1, 'Rename rotation and new live file');
    check($import->run($directory)['processed'] === 0, 'Rotated inode not re-read');
    // copytruncate can regrow beyond the previous offset before the next run.
    writeLog('mail.log', "Oct 20 04:05:00 mx postfix/smtp[12]: TRUNC1: to=<member@example.invalid>, status=sent " . str_repeat('x', 300) . "\n");
    $result = $import->run($directory);
    check($result['ok'] && $result['inserted'] === 1 && $result['messages'] !== [], 'Truncate/regrow detected by prefix');

    writeLog('mail.err', "Oct 20 04:06:00 mx postfix/smtpd[1]: NOQUEUE: reject: RCPT to=<member@example.invalid>\n");
    $import->run($directory);
    $view = memberMailLogsFromDb($db, 'member@example.invalid');
    check($view['entries'][0]['status'] === 'failed' && $view['entries'][0]['queue'] === null, 'NOQUEUE reject stored');
    writeLog('mail.err.2.xz', 'invalid archive');
    $result = $import->run($directory);
    check(!$result['ok'] && (bool)array_filter($result['messages'], static fn(string $text): bool => str_contains($text, 'XZ-Dekomprimierung')), 'Corrupt archive fails visibly');
    check(memberMailLogsFromDb($db, 'member@example.invalid')['warnings'] !== [], 'Importer errors visible in backend');
    unlink($directory . '/mail.err.2.xz');
    unset($created['mail.err.2.xz']);

    $lock = substr('dhs-mail-log-' . hash('sha256', 'dhs_mail_log_import_test'), 0, 64);
    $second = new PDO($dsn, getenv('MAIL_LOG_TEST_USER') ?: 'root', getenv('MAIL_LOG_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $q = $second->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lock]);
    $blocked = false;
    try { $import->run($directory); } catch (RuntimeException $error) { $blocked = str_contains($error->getMessage(), 'bereits'); }
    check($blocked, 'Concurrent import refused');
    $q = $second->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lock]);
    $second = null;

    $db->exec("CREATE TRIGGER mail_log_test_failure BEFORE INSERT ON mail_log_events FOR EACH ROW
        BEGIN IF NEW.raw_line LIKE '%force-failure%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'; END IF; END");
    writeLog('mail.warn', "Oct 20 04:07:00 mx mailer: to=<member@example.invalid> force-failure\n");
    $failed = $import->run($directory);
    check(!$failed['ok'] && $failed['inserted'] === 0, 'DB failure reported without claiming rolled-back inserts');
    $db->exec('DROP TRIGGER mail_log_test_failure');
    check($import->run($directory)['inserted'] === 1, 'Failed transaction did not advance cursor; next run retries');

    // Pause a large XZ import, then resume from the decompressed byte checkpoint.
    $large = '';
    for ($i = 0; $i < 1200; $i++) $large .= 'Oct 18 04:00:00 mx mailer: to=<bulk@example.invalid> item=' . $i . ' ' . str_repeat('a', 900) . "\n";
    writeLog('archive-source', $large);
    archive('archive-source', 'mail.info.2.xz');
    $db->exec('CREATE TRIGGER mail_log_test_slow BEFORE INSERT ON mail_log_events FOR EACH ROW SET @mail_log_test_sleep=SLEEP(0.003)');
    $paused = $import->run($directory, 1);
    check($paused['ok'] && $paused['paused'], 'Time limit yields resumable partial import');
    $offset = (int)$db->query("SELECT byte_offset FROM mail_log_cursors WHERE filename='mail.info.2.xz'")->fetchColumn();
    check($offset > 0 && $offset < strlen($large), 'Archive checkpoint persisted');
    $db->exec('DROP TRIGGER mail_log_test_slow');
    check($import->run($directory)['ok'], 'Archive import resumed');
    check((int)$db->query("SELECT COUNT(*) FROM mail_log_addresses WHERE email='bulk@example.invalid'")->fetchColumn() === 1200, 'No lost or duplicate lines on resume');
    $bulk = memberMailLogsFromDb($db, 'bulk@example.invalid');
    check(count($bulk['entries']) === 300 && $bulk['warnings'] !== [], 'Exact display cap and truncation notice');
    check($import->run($directory)['processed'] === 0, 'Archive complete; subsequent import skips it');

    // Reused queue names outside the seven-day correlation window must not match.
    $old = '2020-01-01T00:00:00+00:00 mx postfix/qmgr[1]: ABC123: removed ancient';
    writeLog('mail.err', $old . "\n", true);
    $import->run($directory);
    check(!in_array($old, array_column(memberMailLogsFromDb($db, 'member@example.invalid')['entries'], 'line'), true), 'Historical queue reuse excluded');
    check(memberMailLogsFromDb($db, 'unknown@example.invalid')['entries'] === [], 'No-match database result');
    writeLog('mail.err', "Oct 20 04:08:00 mx mailer: to=<invalid-bytes@example.invalid> raw=\xff\n", true);
    $import->run($directory);
    $invalidBytes = memberMailLogsFromDb($db, 'invalid-bytes@example.invalid');
    check(count($invalidBytes['entries']) === 1, 'Non-UTF8 raw log preserved in BLOB');
    check(json_encode($invalidBytes, JSON_INVALID_UTF8_SUBSTITUTE) !== false, 'Raw invalid UTF8 safely serializable for backend');
    // Exercise the actual CLI entry point with an isolated config, never application .env.
    mkdir($directory . '/cli', 0700);
    mkdir($directory . '/cli/lib', 0700);
    mkdir($directory . '/empty', 0700);
    foreach (['mail_logs_import.php', 'mail_logs_schema.sql', 'lib/mail_log_import.php', 'lib/member_mail_logs.php'] as $file) {
        copy(__DIR__ . '/../../' . $file, $directory . '/cli/' . $file);
        $created['cli/' . $file] = true;
    }
    writeLog('cli/config.php', <<<'PHP'
<?php
function getDb(): PDO {
    return new PDO(getenv('MAIL_LOG_TEST_DSN'), getenv('MAIL_LOG_TEST_USER') ?: 'root', getenv('MAIL_LOG_TEST_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
PHP);
    foreach ([[$directory, 0], [$directory . '/empty', 1]] as [$inputDirectory, $expectedExit]) {
        $process = proc_open([PHP_BINARY, $directory . '/cli/mail_logs_import.php', '--init', '--log-dir=' . $inputDirectory], [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        check(is_resource($process), 'CLI process started');
        $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        check(proc_close($process) === $expectedExit && $error === '', 'Actual CLI exit code and stderr: ' . $error);
        $json = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        check($json['ok'] === ($expectedExit === 0), 'Actual CLI JSON success/failure contract');
    }
    $import->run($directory);
    $db->exec('UPDATE mail_log_import_state SET finished_at=1');
    check((bool)array_filter(memberMailLogsFromDb($db, 'member@example.invalid')['warnings'], static fn(string $text): bool => str_contains($text, '15 Minuten')), 'Stale cron visible');
    check(memberMailLogTime('Dec 31 23:59:59 mx postfix/qmgr[1]: TEST12: removed', strtotime('2027-01-01')) === strtotime('2026-12-31 23:59:59'), 'Syslog year rollover');
    echo "PASS: real MariaDB schema, incremental ingest, deduplication, addresses/queues/statuses, DB-only UI response, append/partial lines, rename/copytruncate rotation, XZ resume, corruption, DB rollback/retry, lock exclusion, limits, staleness and year rollover. No application credentials or mail used.\n";
} finally {
    foreach (['mail_log_test_failure', 'mail_log_test_slow'] as $trigger) $db->exec('DROP TRIGGER IF EXISTS ' . $trigger);
    foreach (['mail_log_addresses', 'mail_log_sources', 'mail_log_events', 'mail_log_cursors', 'mail_log_import_state'] as $table) $db->exec('DROP TABLE IF EXISTS ' . $table);
    foreach (array_keys($created) as $name) {
        if (file_exists($directory . '/' . $name)) unlink($directory . '/' . $name);
    }
    if (is_dir($directory . '/cli/lib')) rmdir($directory . '/cli/lib');
    if (is_dir($directory . '/cli')) rmdir($directory . '/cli');
    if (is_dir($directory . '/empty')) rmdir($directory . '/empty');
    rmdir($directory);
}
