<?php
declare(strict_types=1);
require_once __DIR__ . '/../management_events.php';
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE event (id INTEGER,event_id INTEGER,date_intern TEXT,date_extern TEXT,time TEXT,thema TEXT,topic TEXT,city TEXT,location TEXT)');
$insert = $db->prepare('INSERT INTO event VALUES (?,?,?,?,?,?,?,?,?)');
foreach ([[1,'2026-10-09','12:00'],[2,'2026-10-15','18:00'],[3,'2026-10-15','10:00'],[4,null,'']] as [$id,$date,$time]) {
    $insert->execute([$id,$id,$date,'',$time,'Thema','','Ort','Lokalitaet']);
}
$result = managementEventData($db, '2026-10-10');
if ($result['count'] !== 4 || $result['next']['id'] !== 3) throw new RuntimeException('Count or next event incorrect');
$db->exec('ALTER TABLE event RENAME COLUMN topic TO missing_topic');
$result = managementEventData($db, '2026-10-10');
if ($result['count'] !== 4 || $result['count_error'] || !$result['next_error']) throw new RuntimeException('Next-event failure hides count');
echo "Management event checks passed.\n";