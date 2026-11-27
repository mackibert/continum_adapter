<?php
declare(strict_types=1);
foreach (['Http','Jwt','Store','Auth','Mime','Outbox','Shop','Consultation','Application','Kernel'] as $class) require_once __DIR__.'/../../adapter_services/src/'.$class.'.php';
use Dhs\Rest\{ApiError,Request,Jwt,Store,Auth,Application,Outbox,Mime};
set_error_handler(static function(int $level,string $message,string $file,int $line): bool {
    if (!(error_reporting() & $level)) return false;
    throw new ErrorException($message,0,$level,$file,$line);
});
$checks=0;
function check(bool $condition,string $label): void { global $checks; if (!$condition) throw new RuntimeException($label); $checks++; }
function fails(int $status,callable $fn,string $label): void {
    try { $fn(); } catch (ApiError $e) { check($e->status===$status,$label.' status '.$e->status); return; }
    throw new RuntimeException($label.' did not fail');
}
function fixture(string $dsn = 'sqlite::memory:'): array {
    $mysql=getenv('DHS_TEST_MYSQL_DSN');
    if ($mysql) {
        if (!preg_match('/^mysql:unix_socket=\/tmp\/dhs-adapter-[^;]+;dbname=adapter_fixture_[a-z0-9]+$/D',$mysql)) throw new RuntimeException('Only an isolated adapter fixture socket/database is allowed');
        $dsn=$mysql;
    }
    $db=new PDO($dsn,$mysql?'root':null);
    if ($mysql) {
        foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) $db->exec('DROP TABLE `'.str_replace('`','``',$table).'`');
    }
    $sql=preg_replace('/^--.*$/m','',file_get_contents(__DIR__.'/../../adapter_services/migrations/001_auth.sql').file_get_contents(__DIR__.'/../../adapter_services/migrations/002_workflows.sql'));
    $sql=preg_replace('/,\s*INDEX\s+\w+\s*\([^)]*\)/','',$sql);
    $sql=preg_replace('/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4/',')',$sql);
    $db->exec($sql);
    $db->exec('CREATE TABLE user (uid INTEGER PRIMARY KEY, id INTEGER, userid TEXT, email TEXT, password TEXT, access_token TEXT, firstname TEXT, lastname TEXT, status TEXT)');
    $db->exec('CREATE TABLE lksk (b_nr TEXT,memberid TEXT,kreis TEXT,sitz TEXT)');
    $db->exec('CREATE TABLE ba (id INTEGER PRIMARY KEY, memberid TEXT, email TEXT, password TEXT, status TEXT)');
    $db->exec('CREATE TABLE z2 (id INTEGER PRIMARY KEY,email TEXT,identifikation TEXT,timestamp TEXT,bearbeitet TEXT,mediumcodierung TEXT,anzahlprivate INTEGER,betrag TEXT)');
    $db->exec('CREATE TABLE mailer (id INTEGER PRIMARY KEY,address TEXT,subject TEXT,content TEXT,timestamp TEXT)');
    $db->exec('CREATE TABLE reporter_transactions (id INTEGER PRIMARY KEY,transaction_id TEXT,email TEXT,amount TEXT,rhythm TEXT,receipt_status TEXT,created_at TEXT,raw_json TEXT)');
    $s=new Store($db);
    foreach ([1,2] as $i) $s->run('INSERT INTO user (uid,id,userid,email,password,access_token,firstname,lastname,status) VALUES (?,?,?,?,?,?,?,?,?)',[$i,100+$i,'M'.$i,'user'.$i.'@example.test','OldPass1!','legacy'.$i,'Test','Member','ok']);
    $s->run('INSERT INTO ba VALUES (1,?,?,?,?)',['1234567','ba@example.test','OldPass1!','ok']);
    $jwt=new Jwt(str_repeat('K',64));
    $auth=new Auth($s,$jwt,static fn(array $u)=>['ok'=>true,'allowed'=>true],['legacy_password_login'=>true,'callback_origins'=>['https://example.test']]);
    return [$s,$jwt,$auth,new Application($s,$auth,['change_recipient'=>'office@example.test'])];
}
function request(string $method,string $path,array $data=[],string $token='',array $headers=[]): Request {
    if ($token!=='') $headers['Authorization']='Bearer '.$token;
    return new Request($method,$path,$headers,json_encode($data),[],'127.0.0.1');
}
function login(Application $app,string $email='user1@example.test',string $password='OldPass1!'): string {
    return $app->handle(request('POST','/users/login',['email'=>$email,'password'=>$password]))->body['token'];
}
