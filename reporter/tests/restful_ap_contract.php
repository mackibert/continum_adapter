<?php
declare(strict_types=1);
require_once __DIR__ . '/../restful_ap_data.php';
function apCheck(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$row = ['ID' => '1', 'online' => '1'];
foreach (rfApMirrors() as $target => $source) $row[$source] = 'Original ' . $source;
$row['plz'] = '07747';
$row['email_vorhanden'] = "name+test@example.org";
$row['passwort'] = 'opaque-value';
$columns = array_unique([...array_keys($row), ...array_keys(rfApMirrors())]);
$rows = rfNormalizeApBatch([$row], $columns);
foreach (rfApMirrors() as $target => $source) apCheck($rows[0][$target] === $row[$source], 'mirror ' . $target);
apCheck($rows[0]['zipcode'] === '07747', 'leading zero retained');
foreach ([[], [$row, $row], [array_merge($row, ['unexpected' => 'x'])], [array_merge($row, ['ID' => '0'])],
    [array_merge($row, ['ID' => ['nested']])], [array_merge($row, ['ort' => ['nested']])],
    [array_diff_key($row, ['ort' => true])],
    [$row, array_merge(array_diff_key($row, ['online' => true]), ['ID' => '2'])]] as $invalid) {
    try { rfNormalizeApBatch($invalid, $columns); throw new RuntimeException('Invalid snapshot accepted'); }
    catch (InvalidArgumentException) {}
}
$nullable = $row;
$nullable['telefon'] = null;
$nullable['firma1'] = "O'Brien & Partner";
$nullableRows = rfNormalizeApBatch([$nullable], $columns);
apCheck($nullableRows[0]['phone'] === null, 'NULL retained in mirrors');
apCheck($nullableRows[0]['company1'] === "O'Brien & Partner", 'apostrophes retained');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$definitions = array_map(static fn(string $column): string => '`' . $column . '` TEXT', $columns);
$db->exec('CREATE TABLE ap (' . implode(',', $definitions) . ', UNIQUE(ID))');
rfReplaceApSnapshot($db, $rows);
apCheck($db->query('SELECT zipcode FROM ap')->fetchColumn() === '07747', 'snapshot imported');
try { rfReplaceApSnapshot($db, [$rows[0], $rows[0]]); throw new RuntimeException('Insert failure expected'); }
catch (PDOException) {}
apCheck((int)$db->query('SELECT COUNT(*) FROM ap')->fetchColumn() === 1, 'old snapshot preserved on failure');
echo "AP contract checks passed.\n";