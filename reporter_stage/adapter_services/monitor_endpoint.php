<?php
// Included only after requireModule('adapter_services') in the admin entry point.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
session_write_close();
try {
    require_once __DIR__.'/src/Monitoring.php';
    if ($_GET['monitor']==='state') {
        $result=\Dhs\Rest\Monitoring::state(getDb());
    } else {
        $monitor=new \Dhs\Rest\Monitoring(\Dhs\Rest\Monitoring::directory());
        $result=$monitor->snapshot((int)($_GET['window']??3600), (string)($_GET['kind']??''),(string)($_GET['outcome']??''),(string)($_GET['route']??''));
        $result['enabled']=env('REST_ENABLED','0')==='1';
        $result['source']='DHS-Admin REST';
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    $reference=bin2hex(random_bytes(8));
    error_log('DHS adapter monitoring '.$reference.' ['.get_class($e).'] '.$e->getFile().':'.$e->getLine());
    http_response_code(503);
    echo json_encode(['error'=>$_GET['monitor']==='state'?'Datenbankbestand nicht verfügbar. Verbindung und Migrationen prüfen.':'Ereignisspeicher nicht verfügbar. REST_MONITOR_DIR und Schreibrechte prüfen.','reference'=>$reference]);
}
exit;
