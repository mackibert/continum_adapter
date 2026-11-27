<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/../lksk_dump.php');
$boundary = strpos($source, "\n\$started = microtime(true);");
if ($boundary === false) throw new RuntimeException('Dump definition boundary missing.');
eval(substr(substr($source, 0, $boundary), 5));
require_once __DIR__ . '/../restful_lksk_data.php';
$fields = ['BLKR', 'KREIS', 'SITZ', 'B_NR', 'B_NAME', 'UMGEBUNG'];
$blank = array_fill_keys($fields, '');
foreach ([$blank, array_fill_keys($fields, null), array_fill_keys($fields, " \t\n")] as $row) {
    if (!lkskDumpEmptyRow($row)) throw new RuntimeException('Blank placeholder not recognized.');
}
foreach ($fields as $field) {
    $row = $blank;
    $row[$field] = '0';
    if (lkskDumpEmptyRow($row)) throw new RuntimeException('Populated field would be discarded: ' . $field);
}
if (lkskDumpEmptyRow([])) throw new RuntimeException('Incomplete row must not be discarded.');
$valid = array_merge($blank, ['BLKR' => '07111', 'KREIS' => 'Beispielkreis']);
$input = [$blank, $valid];
$filtered = array_values(array_filter($input, static fn(array $row): bool => !lkskDumpEmptyRow($row)));
if (count(rfNormalizeLkskBatch($filtered, $fields)) !== 1) throw new RuntimeException('Valid row lost.');
$partial = array_merge($blank, ['KREIS' => 'Missing code']);
if (lkskDumpEmptyRow($partial)) throw new RuntimeException('Incomplete district would be discarded.');
try {
    rfNormalizeLkskBatch([$partial], $fields);
    throw new RuntimeException('Populated district without code must remain an error.');
} catch (InvalidArgumentException) {}
echo "LKSK dump placeholder checks passed.\n";