<?php
declare(strict_types=1);
require_once __DIR__ . '/../restful_lksk_data.php';
function lkskCheck(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$row = ['BLKR' => '07111', 'KREIS' => "O'Brien", 'SITZ' => 'Ort', 'B_NR' => '001', 'B_NAME' => 'Name', 'UMGEBUNG' => null];
$columns = ['blkr', 'kreis', 'sitz', 'b_nr', 'b_name', 'umgebung', 'memberid'];
$rows = rfNormalizeLkskBatch([$row], $columns);
lkskCheck($rows[0]['blkr'] === '07111' && $rows[0]['b_nr'] === '001', 'leading zeros retained');
lkskCheck(!array_key_exists('memberid', $rows[0]), 'memberid not invented');
lkskCheck($rows[0]['umgebung'] === null, 'NULL retained');
lkskCheck(rfNormalizeLkskBatch([$row], rfLandkreiseFields())[0]['BLKR'] === '07111', 'uppercase schema supported');
foreach ([[], [$row, $row], [array_merge($row, ['BLKR' => ''])], [array_diff_key($row, ['B_NR' => true])],
    [array_merge($row, ['B_NAME' => ['nested']])], [array_merge($row, ['memberid' => 'invented'])]] as $invalid) {
    try { rfNormalizeLkskBatch($invalid, $columns); throw new RuntimeException('Invalid snapshot accepted'); }
    catch (InvalidArgumentException) {}
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE lksk (blkr TEXT PRIMARY KEY, kreis TEXT, sitz TEXT, b_nr TEXT, b_name TEXT, umgebung TEXT, memberid TEXT DEFAULT NULL)');
rfReplaceLkskSnapshot($db, $rows);
lkskCheck($db->query('SELECT kreis FROM lksk')->fetchColumn() === "O'Brien", 'prepared insert retains text');
try { rfReplaceLkskSnapshot($db, [$rows[0], $rows[0]]); throw new RuntimeException('Duplicate expected'); }
catch (PDOException) {}
lkskCheck((int)$db->query('SELECT COUNT(*) FROM lksk')->fetchColumn() === 1, 'rollback preserves old snapshot');
echo "LKSK contract checks passed.\n";