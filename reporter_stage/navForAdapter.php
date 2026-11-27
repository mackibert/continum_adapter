<?php
declare(strict_types=1);
// Deploy beside the Backend config.php and adapter_access.php.
define('DHS_API_REQUEST', true);
require_once __DIR__.'/config.php';
require_once __DIR__.'/adapter_access.php';
require_once __DIR__.'/login_trace.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD']??'GET', ['GET', 'POST'], true)) {
    header('Allow: GET, POST'); http_response_code(405); echo json_encode(['error'=>'HTTP-Methode nicht erlaubt.']); exit;
}
$name=trim((string)($_GET['name']??''));
\Drupal\dhs_adapter\LoginTrace::begin($name, env('USER_LOG_DIR'), 'nav-lookup');
\Drupal\dhs_adapter\LoginTrace::event('lookup.received');
if ($name==='') { echo 'null'; exit; }
try {
    $db=getDb();
    $allowed=adapterAccessAllowed($db,$name);
    \Drupal\dhs_adapter\LoginTrace::event('allowlist.checked',['allowed'=>$allowed]);
    // Exceptions work even where NAV is not installed or populated.
    if ($allowed) {
        require_once __DIR__.'/bc_member_lookup.php';
        echo json_encode(adapterAccessProfile($db, $name, 'bcmlLookup', 'bcMapContactToUser'), JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    $q=$db->prepare('SELECT City, EMail, Address, Postcode, Status, Firstname, No, Surname FROM nav WHERE EMail = ? LIMIT 1');
    $q->execute([$name]); $row=$q->fetch(PDO::FETCH_ASSOC);
    \Drupal\dhs_adapter\LoginTrace::event('nav.result',['found'=>(bool)$row]);
    if (!$row) { echo 'null'; exit; }
    echo json_encode(['city'=>$row['City'],'email'=>$row['EMail'],'address'=>$row['Address'],'zipcode'=>$row['Postcode'],'status'=>$row['Status'],'firstname'=>$row['Firstname'],'EMail'=>$row['EMail'],'mitgliedsnummer'=>$row['No'],'lastname'=>$row['Surname'],'cnt'=>1]);
} catch (Throwable $e) {
    \Drupal\dhs_adapter\LoginTrace::event('lookup.failed',['exception'=>get_class($e)]);
    error_log('navForAdapter lookup failed: '.get_class($e));
    http_response_code(503); echo json_encode(['error'=>'Mitgliedsprüfung derzeit nicht verfügbar.']);
}
