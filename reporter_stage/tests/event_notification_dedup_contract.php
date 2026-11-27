<?php
declare(strict_types=1);
require_once __DIR__ . '/../restful_services_notifications.php';
$stateFile = tempnam(sys_get_temp_dir(), 'rf-notify-');
$calls = 0;
$sender = static function (...$arguments) use (&$calls): bool { $calls++; return true; };
$titles = [['event_id' => 2, 'title' => 'Vortrag'], ['event_id' => 1, 'title' => 'Seminar']];
function notifyCheck(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
try {
    $notify = static fn(string $run, array $items, string $status = 'succeeded', ?callable $send = null): string =>
        rfNotifyTemporaryEventTitles('test@example.org', $run, 'event_dump.php', $status, 100, $items, $send ?? $sender, [], $stateFile);
    notifyCheck($notify('run-1', $titles) === 'sent', 'first mail sent');
    notifyCheck($notify('run-2', array_reverse($titles)) === 'unchanged', 'run and ordering ignored');
    notifyCheck($calls === 1, 'duplicate not sent');
    $titles[0]['title'] = 'Geaendert';
    notifyCheck($notify('run-3', $titles) === 'sent', 'changed title sent');
    notifyCheck($notify('run-4', $titles, 'failed') === 'sent', 'changed import state sent');
    $titles[0]['title'] = 'Retry';
    notifyCheck($notify('run-5', $titles, 'failed', static fn(): bool => false) === 'failed', 'SMTP failure retained');
    notifyCheck($notify('run-6', $titles, 'failed') === 'sent', 'failed mail retried');
    $times = [['event_id' => 3, 'title' => 'Zeit', 'before' => '18:00-24:00', 'after' => '18:00-23:59']];
    notifyCheck(rfNotifyTemporaryEventTitles('test@example.org', 'run-7', 'event_dump.php', 'succeeded', 100, [], $sender, $times, $stateFile) === 'sent', 'time corrections tracked');
    notifyCheck(rfNotifyTemporaryEventTitles('test@example.org', 'run-8', 'event_dump.php', 'succeeded', 100, [], $sender, $times, $stateFile) === 'unchanged', 'time duplicates suppressed');
    notifyCheck(!str_contains(file_get_contents($stateFile), 'test@example.org'), 'recipient not persisted in plaintext');
    echo "Event notification dedup checks passed.\n";
} finally {
    unlink($stateFile);
}