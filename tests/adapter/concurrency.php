<?php
declare(strict_types=1);
require __DIR__.'/fixtures.php';
use Dhs\Rest\{Store,Jwt,Auth,Application,Request,ApiError};
$dsn=getenv('DHS_TEST_MYSQL_DSN');
if (!$dsn || !preg_match('/^mysql:unix_socket=\/tmp\/dhs-adapter-[^;]+;dbname=adapter_fixture_[a-z0-9]+$/D',$dsn)) throw new RuntimeException('Isolated test database required');
if (($argv[1]??'')==='child') {
    $s=new Store(new PDO($dsn,'root'));
    $auth=new Auth($s,new Jwt(str_repeat('K',64)),static fn($u)=>['ok'=>true,'allowed'=>true]);
    $app=new Application($s,$auth);
    $start=(float)$argv[4];
    while (microtime(true)<$start) usleep(1000);
    try {
        if ($argv[2]==='reset') $result=$app->handle(request('POST','/users/password/token',['password'=>'Parallel2!'],'',['OTT'=>$argv[3]]));
        else $result=$app->handle(new Request('POST','/shoppingsession/startsession',[],$argv[3]));
        echo $result->status;
    } catch (ApiError $e) { echo $e->status; }
    exit;
}
[$s,$jwt,$auth,$app]=fixture();
login($app);
$s->db->exec('CREATE TABLE shoppingsession (id INTEGER PRIMARY KEY,sessionid VARCHAR(128),status VARCHAR(50))');
function race(string $mode,string $value): array {
    $children=[]; $start=(string)(microtime(true)+1);
    for ($i=0;$i<2;$i++) {
        $pipes=[];
        $process=proc_open([PHP_BINARY,__FILE__,'child',$mode,$value,$start],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        fclose($pipes[0]); $children[]=[$process,$pipes];
    }
    $statuses=[];
    foreach ($children as [$process,$pipes]) {
        $status=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
        if ($exit!==0) throw new RuntimeException('Child failed: '.$error);
        $statuses[]=(int)$status;
    }
    sort($statuses);return $statuses;
}
$token=$s->token('user:1','password_reset',300);
$statuses=race('reset',$token);
if ($statuses!==[200,404] && $statuses!==[200,409]) throw new RuntimeException('Reset race: '.json_encode($statuses));
if ((int)$s->one('SELECT COUNT(*) AS n FROM adapter_outbox')['n']!==1) throw new RuntimeException('Reset sent multiple notifications');
$sid=str_repeat('c',32);
if (race('session',$sid)!==[200,200]) throw new RuntimeException('Session race failed');
if ((int)$s->one('SELECT COUNT(*) AS n FROM shoppingsession')['n']!==1) throw new RuntimeException('Duplicate shop session');
echo "4 concurrency checks passed: one token consumer, one notification, two successful starts, one session.\n";
