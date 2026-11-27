<?php
require_once __DIR__.'/../../lib/order_transfer_status.php';
// Isolated synthetic database only; no application configuration or credentials.
$dsn = getenv('DHS_ORDERS_TEST_DSN');
if (!$dsn || !str_contains($dsn, 'dbname=dhs_orders_performance_test')) exit("Test DSN required\n");
$db = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
function getDb(): PDO { return $GLOBALS['db']; }
function renderOrdList(...$args): void { $GLOBALS['result'] = $args; }
function renderOrdError(string $message): void { throw new RuntimeException($message); }
$source = file_get_contents(__DIR__ . '/../../bestellungen.php');
$constants = substr($source, strpos($source, 'const ORD_TABLE'), strpos($source, '$action =') - strpos($source, 'const ORD_TABLE'));
$functions = substr($source, strpos($source, 'function ordColLabel'), strpos($source, 'function renderOrdError') - strpos($source, 'function ordColLabel'));
eval($constants . $functions);
$db->exec('CREATE TABLE z2 (id INT PRIMARY KEY, identifikation VARCHAR(80), vorname VARCHAR(80), nachname VARCHAR(80), email VARCHAR(80), mnr VARCHAR(80), ort VARCHAR(80), plz VARCHAR(20), betrag DECIMAL(10,2), zahlungsmethode VARCHAR(40), medium VARCHAR(100), timestamp DATETIME)');
$db->exec('CREATE TABLE orderstatus (id INT PRIMARY KEY, order_id INT, status VARCHAR(80), http_code INT,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
$db->exec(file_get_contents(__DIR__ . '/../../docs/sql/bestellungen-indexes.sql'));
$insert = $db->prepare('INSERT INTO z2 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$today = date('Y-m-d 12:00:00');
foreach (range(1, 65) as $id) {
    $insert->execute([$id, 'B-' . $id, 'Test', 'Example', 'test@example.invalid', '', '', '', 2, 'VORKASSE', 'Gratis', $today]);
}
foreach ([[100, 'B-1', '2000-01-01 00:00:00'], [101, null, $today], [102, '', $today], [103, '0', $today]] as [$id, $idf, $ts]) {
    $insert->execute([$id, $idf, 'Test', 'Example', 'test@example.invalid', '', '', '', 3, 'VORKASSE', 'Kochen fürs Herz', $ts]);
}
$db->exec("INSERT INTO orderstatus(id,order_id,status,http_code) VALUES (1,1,'error',500),(2,100,'sent',200),(3,101,'pending',NULL),(4,102,'sent',200),(5,103,'error',400)");
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; }
$_GET = [];
handleOrderList();
[$groups, $lines, $nav, $total] = $GLOBALS['result'];
check($total === 68 && count($groups) === 50, 'First page and exact grouped total');
check($nav['0']['status'] === 'error' && $nav['']['status'] === 'sent' && $nav['__null__']['status'] === 'pending', 'Null, empty and zero identifiers retain statuses');
check(count($lines['0']) === 1 && count($lines['']) === 1, 'Empty and zero identifiers retain positions');
check(orderTransferStates($db,['B-1'])['B-1']['status']==='partial','Older successful sibling must not hide failed position');
$_GET = ['paid' => '1']; handleOrderList();
check($GLOBALS['result'][3] === 4, 'Paid filter preserved');
$_GET = ['q' => 'B-1']; handleOrderList();
check($GLOBALS['result'][3] === 11, 'Search grouped total preserved');
$_GET = ['page' => '2']; handleOrderList();
check(count($GLOBALS['result'][0]) === 18, 'Second page preserved');
echo "All order query checks passed.\n";
