<?php
declare(strict_types=1);
require_once __DIR__ . '/../management_orders.php';
$periods = managementOrderPeriods('2026-10-10');
if ($periods[7]['from'] !== '2026-10-04' || $periods[30]['from'] !== '2026-09-11'
    || $periods[7]['previous_from'] !== '2025-10-04' || $periods[7]['until'] !== '2026-10-11') throw new RuntimeException('Wrong period');
if (managementOrderPeriods('2024-02-29')[7]['previous_to'] !== '2023-02-28') throw new RuntimeException('Leap-day comparison failed');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE z2 (identifikation TEXT, timestamp TEXT)');
$insert = $db->prepare('INSERT INTO z2 VALUES (?,?)');
foreach ([['one','2026-10-04'],['one','2026-10-05'],['two','2026-10-10 23:59:59'],['outside','2026-10-11'],
    ['month','2026-09-11'],['prior','2025-10-04'],['','2026-10-06']] as $row) $insert->execute($row);
$result = managementOrderHistory($db, '2026-10-10');
if ($result[7]['count'] !== 2 || $result[7]['previous_count'] !== 1 || $result[30]['count'] !== 3) throw new RuntimeException('Wrong distinct counts or bounds');
echo "Management order history checks passed.\n";