<?php
declare(strict_types=1);
require_once __DIR__ . '/../restful_ba_orders_data.php';
function baCheck(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$columns = ['ID', 'ts', 'value'];
$row = ['ID' => '1', 'update' => '2026-10-10', 'value' => "O'Brien 07747"];
$snapshots = rfNormalizeBaOrders([$row], [$row], $columns, $columns);
baCheck($snapshots['baorder'][0]['ts'] === '2026-10-10', 'update maps to ts');
baCheck(!isset($snapshots['baorder'][0]['update']), 'source update not inserted');
baCheck($snapshots['baorder'][0]['value'] === $row['value'], 'values unchanged');
baCheck(rfNormalizeBaOrders([], [$row], $columns, $columns)['baorder'] === [], 'one empty table allowed');
$nullable = ['ID' => '2', 'update' => null, 'value' => null];
$nullableSnapshot = rfNormalizeBaOrders([$nullable], [], $columns, $columns);
baCheck($nullableSnapshot['baorder'][0]['ts'] === null && $nullableSnapshot['baorder'][0]['value'] === null, 'NULL preserved');
try {
    rfNormalizeBaOrders(array_fill(0, 10001, $row), [], $columns, $columns);
    throw new RuntimeException('Oversized snapshot accepted');
} catch (InvalidArgumentException) {}
foreach ([
    [[], []], [null, [$row]], [[$row, $row], [$row]],
    [[array_merge($row, ['ID' => ['nested']])], [$row]],
    [[array_merge($row, ['value' => ['nested']])], [$row]],
    [[array_merge($row, ['unknown' => 'x'])], [$row]],
    [[array_merge($row, ['ts' => 'conflict'])], [$row]],
    [[$row, ['ID' => '2', 'value' => 'missing ts']], [$row]],
] as [$orders, $materials]) {
    try { rfNormalizeBaOrders($orders, $materials, $columns, $columns); throw new RuntimeException('Invalid snapshot accepted'); }
    catch (InvalidArgumentException) {}
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['baorder', 'bamaterial'] as $table) {
    $db->exec('CREATE TABLE ' . $table . ' (ID TEXT PRIMARY KEY, ts TEXT, value TEXT)');
}
rfReplaceBaOrders($db, $snapshots);
baCheck($db->query('SELECT value FROM baorder')->fetchColumn() === $row['value'], 'prepared insert preserves apostrophes');
$bad = $snapshots;
$bad['baorder'][0]['value'] = 'must roll back';
$bad['bamaterial'][] = $bad['bamaterial'][0];
try { rfReplaceBaOrders($db, $bad); throw new RuntimeException('Insert failure expected'); }
catch (PDOException) {}
baCheck($db->query('SELECT value FROM baorder')->fetchColumn() === $row['value'], 'first table restored on second table failure');
baCheck((int)$db->query('SELECT COUNT(*) FROM bamaterial')->fetchColumn() === 1, 'second table restored');
rfReplaceBaOrders($db, rfNormalizeBaOrders([], [$row], $columns, $columns));
baCheck((int)$db->query('SELECT COUNT(*) FROM baorder')->fetchColumn() === 0, 'explicit empty order snapshot clears table');
echo "BA orders contract checks passed.\n";