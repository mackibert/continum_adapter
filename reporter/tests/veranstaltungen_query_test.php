<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../veranstaltungen.php');
$start = strpos($source, '$search  = trim');
$end = strpos($source, "layoutStart('Veranstaltungen'", $start);
if ($start === false || $end === false) {
    throw new RuntimeException('List query block not found.');
}
$listingCode = substr($source, $start, $end - $start);

define('EVT_TABLE', '`event`');
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE event (id INTEGER PRIMARY KEY, name TEXT, thema TEXT, city TEXT,
    frame TEXT, type TEXT, `lead` TEXT, event_id TEXT, date_intern TEXT)');
$fields = ['name', 'thema', 'city', 'frame', 'type', 'lead', 'event_id'];
foreach ($fields as $index => $field) {
    $db->prepare('INSERT INTO event (id, `' . $field . '`, date_intern) VALUES (?, ?, ?)')
        ->execute([$index + 1, '26980', '2026-11-20']);
}
$action = 'list';
foreach (['' => 7, '26980' => 7, 'missing' => 0] as $query => $expected) {
    $_GET = ['q' => (string)$query];
    eval($listingCode);
    preg_match_all('/:[a-z_]+/', $where, $matches);
    if (count($matches[0]) !== count(array_unique($matches[0]))) {
        throw new RuntimeException('Repeated named parameters are incompatible with native PDO MySQL.');
    }
    if ($total !== $expected || count($rows) !== $expected) {
        throw new RuntimeException('Unexpected count or search results for ' . $query);
    }
    if (array_diff($matches[0], array_keys($params)) || array_diff(array_keys($params), $matches[0])) {
        throw new RuntimeException('SQL parameters do not match bindings.');
    }
}
$_GET = ['q' => '26980', 'p' => 2];
eval($listingCode);
if ($total !== 7 || $rows !== []) {
    throw new RuntimeException('Pagination did not preserve the search filter.');
}
echo "PASS: search fields, unique bindings, counts and pagination\n";