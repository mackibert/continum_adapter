<?php
declare(strict_types=1);
define('DHS_API_REQUEST',true);
require_once __DIR__.'/config.php';require_once __DIR__.'/events/Store.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);header('Allow: GET');echo '{"error":"GET erforderlich."}';exit;}
try{
 $store=new \Dhs\Events\Store(getDb());
 if(isset($_GET['id'])){$result=$store->get((int)$_GET['id'],true);if(!$result){http_response_code(404);echo '{"error":"Veranstaltung nicht gefunden."}';exit;}
 // Public fields only: internal reporter and leadership fields never leave the backend.
 unset($result['reporter'],$result['lead_name']);
 }else{$result=$store->listing($_GET);}
 $dates=static function(array $row): array { foreach(['starts_at','ends_at'] as $field) if(!empty($row[$field])) $row[$field]=(new DateTimeImmutable($row[$field],new DateTimeZone('Europe/Berlin')))->format(DATE_ATOM);return $row; };
 if(isset($result['items'])) $result['items']=array_map($dates,$result['items']); else $result=$dates($result);
 echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(InvalidArgumentException $e){http_response_code(400);echo json_encode(['error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('Events API: '.get_class($e));http_response_code(503);echo '{"error":"Veranstaltungen derzeit nicht verfügbar."}';}
