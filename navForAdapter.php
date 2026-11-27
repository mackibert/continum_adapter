<?php
declare(strict_types=1);
// Deploy beside the Backend config.php and adapter_access.php.
define('DHS_API_REQUEST', true);
require_once __DIR__.'/config.php';
require_once __DIR__.'/adapter_access.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {
    header('Allow: GET'); http_response_code(405); echo json_encode(['error'=>'HTTP-Methode nicht erlaubt.']); exit;
}
$name=trim((string)($_GET['name']??''));
if ($name==='') { echo 'null'; exit; }
try {
    $db=getDb();
    $allowed=adapterAccessAllowed($db,$name);
    // Exceptions work even where NAV is not installed or populated.
    if ($allowed) {
        echo json_encode(['city'=>'','email'=>adapterAccessEmail($name),'address'=>'','zipcode'=>'','status'=>'Mitglied','firstname'=>'','EMail'=>adapterAccessEmail($name),'mitgliedsnummer'=>'','lastname'=>'','cnt'=>1]);
        exit;
    }
    $q=$db->prepare('SELECT City, EMail, Address, Postcode, Status, Firstname, No, Surname FROM nav WHERE EMail = ? LIMIT 1');
    $q->execute([$name]); $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) { echo 'null'; exit; }
    echo json_encode(['city'=>$row['City'],'email'=>$row['EMail'],'address'=>$row['Address'],'zipcode'=>$row['Postcode'],'status'=>$row['Status'],'firstname'=>$row['Firstname'],'EMail'=>$row['EMail'],'mitgliedsnummer'=>$row['No'],'lastname'=>$row['Surname'],'cnt'=>1]);
} catch (Throwable $e) {
    error_log('navForAdapter lookup failed: '.get_class($e));
    http_response_code(503); echo json_encode(['error'=>'Mitgliedsprüfung derzeit nicht verfügbar.']);
}
