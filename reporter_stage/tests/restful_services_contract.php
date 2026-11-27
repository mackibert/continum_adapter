<?php
declare(strict_types=1);

require_once __DIR__ . '/../restful_services_data.php';
require_once __DIR__ . '/../restful_services_notifications.php';

function rfCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$event = array_fill_keys(rfEventFields(), '');
$event['id'] = 1;
$event['event_id'] = 27157;
$event['thema'] = 'Herzgesundheit';
$rows = rfNormalizeEventBatch([$event]);
rfCheck(count($rows) === 1, 'one event accepted');
rfCheck(count($rows[0]) === 48, 'all 48 event columns are included');
rfCheck($rows[0]['id'] === 1 && $rows[0]['event_id'] === 27157, 'integer identifiers normalized');

$temporary = $event;
$temporary['thema'] = " \t";
$temporary['topic'] = ' ärztlicher Vortrag ';
$rows = rfNormalizeEventBatch([$event, $temporary], $temporaryTitles);
rfCheck($rows[0]['thema'] === 'Herzgesundheit', 'existing title retained');
rfCheck($rows[1]['thema'] === 'Ärztlicher Vortrag', 'missing title uses category with uppercase first character');
rfCheck($rows[1]['topic'] === $temporary['topic'], 'source category unchanged');
rfCheck($temporaryTitles === [['event_id' => 27157, 'title' => 'Ärztlicher Vortrag']], 'temporary titles reported');
$temporary['thema'] = null;
rfCheck(rfNormalizeEventBatch([$temporary])[0]['thema'] === 'Ärztlicher Vortrag', 'null title replaced');
unset($temporary['thema']);
rfCheck(rfNormalizeEventBatch([$temporary])[0]['thema'] === 'Ärztlicher Vortrag', 'absent title replaced');
$temporary['topic'] = '';
try {
    rfNormalizeEventBatch([$temporary]);
    throw new RuntimeException('missing title and category must be rejected');
} catch (InvalidArgumentException $error) {
    rfCheck(str_contains($error->getMessage(), '27157'), 'missing category error identifies event');
}

$notifications = [];
$sender = static function (...$arguments) use (&$notifications): bool {
    $notifications[] = $arguments;
    return true;
};
$affected = [['event_id' => 27080, 'title' => '<Vortrag>'], ['event_id' => 27431, 'title' => 'Seminar']];
$midnight = $event;
$midnight['time'] = '18:00-24:00';
$rows = rfNormalizeEventBatch([$midnight], $titles, $corrections);
rfCheck($rows[0]['time'] === '18:00-23:59', 'midnight end corrected');
rfCheck($corrections[0]['before'] === '18:00-24:00' && $corrections[0]['after'] === '18:00-23:59', 'time correction recorded');
foreach (['24:00-01:00', '18:00-23:59', '16:00', '18:00-24:01'] as $unchangedTime) {
    $midnight['time'] = $unchangedTime;
    rfCheck(rfNormalizeEventBatch([$midnight])[0]['time'] === $unchangedTime, 'other times unchanged');
}
rfCheck(rfNotifyTemporaryEventTitles('schramm@objectix.de', 'test-run', 'event_dump.php', 'succeeded', 4, $affected, $sender) === 'sent', 'notification sent');
rfCheck(count($notifications) === 1, 'one summary mail for multiple titles');
rfCheck($notifications[0][0] === 'schramm@objectix.de', 'configured recipient used');
rfCheck(str_contains($notifications[0][2], '&lt;Vortrag&gt;'), 'mail HTML escaped');
rfCheck(str_contains($notifications[0][3], '27080') && str_contains($notifications[0][3], '27431'), 'affected events included');
rfCheck(str_contains($notifications[0][4][0]['content'], 'Erfolgreich') && str_contains($notifications[0][4][0]['content'], 'test-run'), 'status and run attached');
rfCheck(rfNotifyTemporaryEventTitles('other@example.org', 'test-run', 'event_dump.php', 'failed', 4, $affected, $sender) === 'sent', 'failure notification sent');
rfCheck($notifications[1][0] === 'other@example.org' && str_contains($notifications[1][3], 'Fehlgeschlagen'), 'custom recipient and failure status used');
rfCheck(rfNotifyTemporaryEventTitles('invalid', 'test-run', 'source', 'succeeded', 4, $affected, $sender) === 'invalid_recipient', 'invalid recipient rejected');
rfCheck(rfNotifyTemporaryEventTitles('schramm@objectix.de', 'test-run', 'source', 'succeeded', 4, [], $sender) === 'not_needed', 'no mail without replacements');
rfCheck(count($notifications) === 2, 'unneeded or invalid notifications not sent');
rfCheck(rfNotifyTemporaryEventTitles('schramm@objectix.de', 'time-run', 'event_dump.php', 'succeeded', 1, [], $sender, $corrections) === 'sent', 'time-only corrections trigger mail');
rfCheck(str_contains($notifications[2][2], 'Deutsche Herzstiftung') && str_contains($notifications[2][2], '#c0392b'), 'branded HTML mail');
rfCheck(str_contains($notifications[2][2], '18:00-23:59') && str_contains($notifications[2][4][0]['content'], '18:00-24:00 -> 18:00-23:59'), 'time correction in HTML and attachment');
rfCheck(rfNotifyTemporaryEventTitles('schramm@objectix.de', 'test-run', 'source', 'succeeded', 4, $affected, static fn(): bool => false) === 'failed', 'SMTP failure reported');
rfCheck(rfNotifyTemporaryEventTitles('schramm@objectix.de', 'test-run', 'source', 'succeeded', 4, $affected, static function (): never { throw new RuntimeException('SMTP unavailable'); }) === 'failed', 'notification exceptions contained');

try {
    rfNormalizeEventBatch([]);
    throw new RuntimeException('empty snapshot must be rejected');
} catch (InvalidArgumentException) {
}

$bad = $event;
$bad['speaker_1'] = ['unexpected' => 'nested'];
try {
    rfNormalizeEventBatch([$bad]);
    throw new RuntimeException('nested event values must be rejected');
} catch (InvalidArgumentException) {
}

try {
    rfNormalizeEventBatch([array_diff_key($event, ['event_id' => true])]);
    throw new RuntimeException('missing event_id must be rejected');
} catch (InvalidArgumentException) {
}

$utc = rfParseTimestamp('2026-10-06T12:30:15+02:00');
rfCheck($utc === '2026-10-06 10:30:15.000', 'timestamp normalized to UTC DATETIME(3)');

$landkreis = [
    'BLKR' => '07111',
    'KREIS' => 'Beispielkreis',
    'SITZ' => 'Beispielstadt',
    'B_NR' => '001',
    'B_NAME' => 'Beispielperson',
    'UMGEBUNG' => 'Beispielregion',
];
$districts = rfNormalizeLandkreiseBatch([$landkreis]);
rfCheck(count(rfLandkreiseFields()) === 6, 'six landkreise columns defined');
rfCheck($districts[0] === $landkreis, 'landkreis fields retained and string-normalized');

try {
    rfNormalizeLandkreiseBatch([]);
    throw new RuntimeException('empty landkreise snapshot must be rejected');
} catch (InvalidArgumentException) {
}

$missingDistrictKey = $landkreis;
$missingDistrictKey['BLKR'] = '';
try {
    rfNormalizeLandkreiseBatch([$missingDistrictKey]);
    throw new RuntimeException('landkreis without BLKR must be rejected');
} catch (InvalidArgumentException) {
}

try {
    rfNormalizeLandkreiseBatch([['BLKR' => ['nested']]]);
    throw new RuntimeException('nested landkreis values must be rejected');
} catch (InvalidArgumentException) {
}

echo "RESTful Services contract checks passed.\n";