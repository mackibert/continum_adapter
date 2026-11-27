<?php
// Local integration fixture only; never uses the application .env or production DB.
if (PHP_SAPI!=='cli-server' || getenv('DHS_ADAPTER_HTTP_TEST')!=='1') { http_response_code(404); exit; }
require __DIR__.'/fixtures.php';
use Dhs\Rest\{Store,Jwt,Auth,Application,Kernel,Request};
$file=getenv('DHS_ADAPTER_HTTP_DB');
if (!$file || !str_starts_with($file,'/tmp/dhs-adapter-')) { http_response_code(500); exit; }
if (!file_exists($file)) fixture('sqlite:'.$file);
$s=new Store(new PDO('sqlite:'.$file));
$s->db->exec('CREATE TABLE IF NOT EXISTS consultation_file (id INTEGER PRIMARY KEY,consultationfileid TEXT,consultationid TEXT,filename TEXT,filesize INTEGER,filepath TEXT)');
$uploads=dirname($file).'/uploads';
if (!is_dir($uploads)) mkdir($uploads,0700);
$auth=new Auth($s,new Jwt(str_repeat('K',64)),static fn($u)=>['ok'=>true,'allowed'=>true],['legacy_password_login'=>true,'callback_origins'=>['https://example.test']]);
$app=new Application($s,$auth,['change_recipient'=>'office@example.test','upload_dir'=>$uploads]);
require_once __DIR__.'/../../adapter_services/src/Monitoring.php';
$kernel=new Kernel(fn()=>$app,['enabled'=>true,'service_key'=>'fixture-service-key'],new \Dhs\Rest\Monitoring(dirname($file).'/monitor'));
$headers=getallheaders();
$body=file_get_contents('php://input');
$r=new Request($_SERVER['REQUEST_METHOD'],parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH),$headers,$body,$_GET,'127.0.0.1',$_FILES);
$kernel->handle($r)->send();
