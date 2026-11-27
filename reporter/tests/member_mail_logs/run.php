<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/member_mail_logs.php';

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
set_error_handler(static function(int $level, string $message): never {
    throw new RuntimeException($message);
});
$directory = sys_get_temp_dir() . '/dhs-mail-logs-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
try {
    $email = 'member@example.invalid';
    check(memberMailLogMatches('to=<MEMBER@example.invalid>', $email), 'Case-insensitive address match');
    check(!memberMailLogMatches('to=<othermember@example.invalid>', $email), 'No local-part suffix match');
    check(!memberMailLogMatches('to=<member@example.invalid.evil>', $email), 'No domain prefix match');
    check(memberMailLogMatches('to=<a+b@example.invalid>', 'a+b@example.invalid'), 'Literal regex characters');
    check(memberMailLogQueue('Oct 20 04:01:00 mx postfix/smtp[12]: ABC123: status=sent') === 'mx:ABC123', 'Host-qualified queue');
    check(memberMailLogQueue('Oct 20 04:01:00 mx postfix/smtpd[12]: NOQUEUE: reject:') === null, 'NOQUEUE excluded');
    check(memberMailLogQueue('Oct 20 04:01:00 mx postfix/smtpd[12]: warning: recipient') === null, 'Warnings are not queue IDs');
    check(memberMailLogStatus('status=sent (250 OK)') === 'sent', 'Sent');
    check(memberMailLogStatus('status=deferred (connection timed out)') === 'deferred', 'Deferred');
    check(memberMailLogStatus('status=bounced (550 unknown user)') === 'failed', 'Bounced');
    check(memberMailLogStatus('NOQUEUE: reject: RCPT') === 'failed', 'Rejected');
    $sent = 'Oct 20 04:01:00 mx postfix/smtp[12]: ABC123: to=<MEMBER@example.invalid>, status=sent (250 OK)';
    $other = 'Oct 20 04:01:00 mx postfix/smtp[12]: ABC123: to=<other@example.invalid>, status=sent (250 OK)';
    $removed = 'Oct 20 04:02:00 mx postfix/qmgr[12]: ABC123: removed';
    $sender = 'Oct 20 04:00:00 mx postfix/qmgr[12]: ABC123: from=<sender@example.invalid>, size=512, nrcpt=2';
    file_put_contents($directory . '/mail.log', $sent . "\n" . $other . "\n" . $removed . "\n"
        . 'Oct 20 04:00:00 mx postfix/smtp[12]: XYZ111: from=<member@example.invalid>, to=<other@example.invalid>, status=sent' . "\n");
    file_put_contents($directory . '/mail.info', $sent . "\n");
    file_put_contents($directory . '/mail.log.1', $sender . "\n"
        . 'Oct 20 04:00:00 another-host postfix/qmgr[12]: ABC123: unrelated-host' . "\n"
        . 'Oct 20 04:00:00 mx postfix/smtp[12]: XYZ999: to=<othermember@example.invalid>, status=sent' . "\n");
    file_put_contents($directory . '/mail.err', 'Oct 20 04:03:00 mx postfix/smtpd[12]: NOQUEUE: reject: RCPT to=<member@example.invalid>' . "\n");
    $result = memberMailLogs($email, $directory);
    check(count($result['entries']) === 4, 'Only recipient and associated queue lines');
    check($result['warnings'] === [], 'No warnings for valid files');
    check($result['entries'][0]['status'] === 'failed', 'Newest first');
    $sentEntries = array_values(array_filter($result['entries'], static fn(array $entry): bool => $entry['line'] === $sent));
    check(count($sentEntries) === 1 && count($sentEntries[0]['files']) === 2, 'Duplicate logs merged with sources');
    check(in_array($sender, array_column($result['entries'], 'line'), true), 'Sender linked across rotation');
    check(in_array($removed, array_column($result['entries'], 'line'), true), 'Removal without email linked');
    $unknown = memberMailLogs('unknown@example.invalid', $directory);
    check($unknown['entries'] === [] && $unknown['warnings'] === [], 'Clean no-match result');
    $missing = memberMailLogs($email, $directory . '/missing');
    check($missing['entries'] === [] && $missing['warnings'] !== [], 'Missing logs are explicitly reported');
    $invalid = false;
    try { memberMailLogs('not an email', $directory); } catch (InvalidArgumentException) { $invalid = true; }
    check($invalid, 'Invalid input rejected');

    $archiveLine = 'Oct 19 04:00:00 mx postfix/smtp[13]: OLD123: to=<member@example.invalid>, status=deferred';
    $archiveSource = $directory . '/archive-source';
    file_put_contents($archiveSource, $archiveLine . "\n");
    $archive = $directory . '/mail.log.2.xz';
    $process = proc_open(['xz', '-c', '--', $archiveSource], [
        0 => ['file', '/dev/null', 'r'], 1 => ['file', $archive, 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    check(is_resource($process), 'XZ test process started');
    $xzError = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    check(proc_close($process) === 0, 'XZ fixture created: ' . $xzError);
    $result = memberMailLogs($email, $directory);
    check(count($result['entries']) === 5 && $result['warnings'] === [], 'XZ archive searched');
    check($result['entries'][4]['status'] === 'deferred', 'Archived deferred event');
    file_put_contents($directory . '/mail.log.3.xz', 'invalid archive');
    $result = memberMailLogs($email, $directory);
    check((bool)array_filter($result['warnings'], static fn(string $text): bool => str_contains($text, 'XZ-Dekomprimierung fehlgeschlagen')), 'Corrupt archive explicitly reported');
    $remaining = 100;
    $warnings = [];
    $expired = false;
    try {
        foreach (memberMailLogLines($directory . '/mail.log', microtime(true) - 1, $remaining, $warnings) as $line) {}
    } catch (MemberMailLogLimit) { $expired = true; }
    check($expired, 'Deadline enforced');
    $remaining = 0;
    $limited = false;
    try {
        foreach (memberMailLogLines($directory . '/mail.log', microtime(true) + 1, $remaining, $warnings) as $line) {}
    } catch (MemberMailLogLimit) { $limited = true; }
    check($limited, 'Read budget enforced');

    $many = '';
    for ($i = 0; $i < 305; $i++) {
        $many .= '2026-10-20T04:00:00+02:00 mx mailer: to=<' . $email . '> message=' . $i . "\n";
    }
    file_put_contents($directory . '/mail.warn', $many);
    $result = memberMailLogs($email, $directory);
    check(count($result['entries']) === 300, 'Exact display limit');
    check(in_array('Anzeige auf die neuesten 300 gefundenen Einträge begrenzt.', $result['warnings'], true), 'Display truncation explicit');
    echo "PASS: exact recipient, Postfix queue correlation, rotation, deduplication, sorting, statuses, XZ, corruption, invalid input, deadline, byte and row limits. No emails sent.\n";
} finally {
    foreach (['mail.log', 'mail.info', 'mail.log.1', 'mail.err', 'archive-source', 'mail.log.2.xz', 'mail.log.3.xz', 'mail.warn'] as $name) {
        if (file_exists($directory . '/' . $name)) unlink($directory . '/' . $name);
    }
    rmdir($directory);
}
