<?php
require_once __DIR__ . '/../db.php';
header('Content-Type: application/json; charset=utf-8');

$data = db()->query("
    SELECT id, userid, `timestamp`
    FROM Consultation
    ORDER BY `timestamp` DESC
")->fetchAll();

echo json_encode($data, JSON_UNESCAPED_UNICODE);
