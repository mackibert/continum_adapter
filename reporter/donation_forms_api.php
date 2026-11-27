<?php
declare(strict_types=1);define('DHS_API_REQUEST',true);require_once __DIR__.'/config.php';require_once __DIR__.'/donation_forms/Store.php';
use Dhs\DonationForms\Store;
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: public, max-age=60');header('X-Content-Type-Options: nosniff');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);header('Allow: GET');echo '{"error":"GET erforderlich."}';exit;}
try{$slug=isset($_GET['slug'])?trim((string)$_GET['slug']):null;$path=isset($_GET['path'])?trim((string)$_GET['path']):null;if($slug===null&&$path===null){http_response_code(400);echo '{"error":"slug oder path erforderlich."}';exit;}$rows=(new Store(getDb()))->published($slug,$path);if(!$rows){http_response_code(404);echo '{"error":"Kein veröffentlichtes Formular gefunden."}';exit;}echo json_encode(count($rows)===1?$rows[0]:$rows,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);}catch(Throwable $e){error_log('Donation forms API: '.get_class($e));http_response_code(503);echo '{"error":"Spendenformulare derzeit nicht verfügbar."}';}
