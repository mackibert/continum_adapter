<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once dirname(__DIR__).'/adapter_services/src/Http.php';
require_once dirname(__DIR__).'/adapter_services/src/Monitoring.php';
$started=hrtime(true);
use Dhs\Rest\{Request,Response,Kernel,Monitoring};
try {
    require_once dirname(__DIR__).'/adapter_services/bootstrap.php';
    $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
    $headers=function_exists('getallheaders')?getallheaders():[];
    $headers=array_change_key_case($headers,CASE_LOWER);
    $headers['authorization']=$headers['authorization']??$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    $multipart=str_starts_with(strtolower((string)($headers['content-type']??'')),'multipart/form-data');
    $body=$multipart?'':file_get_contents('php://input',false,null,0,1048577);
    $r=new Request($_SERVER['REQUEST_METHOD']??'GET',is_string($path)?$path:'',$headers,$body===false?'':$body,$_GET,(string)($_SERVER['REMOTE_ADDR']??''),$_FILES);
    $kernel=new Kernel(static fn()=>adapterApplication(),['base_path'=>env('REST_BASE_PATH','/rest'),'enabled'=>env('REST_ENABLED','0')==='1','service_key'=>env('REST_SERVICE_KEY')],new Monitoring(Monitoring::directory()));
    $kernel->handle($r)->send();
} catch (Throwable $e) {
    $id=bin2hex(random_bytes(8));
    error_log('DHS REST bootstrap failure '.$id.' ['.get_class($e).']');
    $response=new Response(503,['error'=>'REST-Service derzeit nicht verfügbar.','reference'=>$id]);
    $failedRequest=$r??new Request($_SERVER['REQUEST_METHOD']??'GET',(string)(parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)??''));
    (new Monitoring(Monitoring::directory()))->record($failedRequest,$response,(hrtime(true)-$started)/1e6);
    $response->send();
}
