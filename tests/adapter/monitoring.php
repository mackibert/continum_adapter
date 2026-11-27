<?php
declare(strict_types=1);
require __DIR__.'/fixtures.php';
require __DIR__.'/../../adapter_services/src/Monitoring.php';
use Dhs\Rest\{Monitoring,Kernel,Request,Response,Application};
$dir=sys_get_temp_dir().'/dhs-adapter-monitor-test-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    [$store,$jwt,$auth,$app]=fixture();
    $monitor=new Monitoring($dir);
    $kernel=new Kernel(fn()=>$app,['enabled'=>true],$monitor);
    $health=$kernel->handle(new Request('GET','/rest/health'));
    check($health->status===200,'health remains available');
    check($monitor->snapshot()['summary']['requests']===0,'health excluded from business metrics');
    check($monitor->snapshot()['last_health_at']!==null,'health timestamp retained');
    $bad=$kernel->handle(new Request('POST','/rest/users/login',[],json_encode(['email'=>'private@example.test','password'=>'SensitivePassword1!'])));
    check($bad->status===401,'failed login status retained');
    $login=$kernel->handle(new Request('POST','/rest/users/login',[],json_encode(['email'=>'user1@example.test','password'=>'OldPass1!'])));
    check($login->status===200,'successful login monitored');
    $token=$login->body['token'];
    $kernel->handle(new Request('POST','/rest/users/logout',['Authorization'=>'Bearer '.$token]));
    $kernel->handle(new Request('GET','/rest/users/login',[],'',['email'=>'user1@example.test','password'=>'Wrong1!','callback'=>'https://example.test/ok','callback_fail'=>'https://example.test/failure']));
    $kernel->handle(new Request('GET','/rest/basket/PrivateSessionIdentifier12345/push/99', ['Authorization'=>'Bearer secret']));
    $kernel->handle(new Request('GET','/rest/unknown-secret-token'));
    $d=$monitor->snapshot();
    check($d['summary']['requests']===6,'all requests except health counted');
    check($d['activities']['login']['success']===1 && $d['activities']['login']['failure']===2,'redirect failures classified correctly');
    check($d['activities']['logout']['success']===1,'logout event');
    check($d['summary']['p95_ms']!==null && $d['summary']['p99_ms']!==null,'latency percentiles');
    check(count($d['series'])===30 && array_sum(array_column($d['series'],'requests'))===6,'timeline counts consistent');
    check($monitor->snapshot(3600,'login','failure')['summary']['requests']===2,'activity and outcome filters');
    check($monitor->snapshot(3600,'','','POST /users/logout')['summary']['requests']===1,'exact route filter');
    $raw=file_get_contents($dir.'/events.jsonl');
    foreach (['private@example.test','SensitivePassword','PrivateSessionIdentifier','unknown-secret-token','Bearer','OldPass1!',$token] as $secret) check(!str_contains($raw,$secret),'sensitive data omitted: '.substr($secret,0,10));
    check(str_contains($raw,'{basketid}'),'parameterized route stored');
    check(str_contains($raw,'UNMAPPED'),'unknown route collapsed');
    $state=Monitoring::state($store->db);
    check($state['values']['valid_sessions']===0,'revoked tokens excluded from state');
    check($state['values']['shop_sessions_total']===null && in_array('shop_sessions_total',$state['unavailable'],true),'missing business table is unavailable rather than zero');
    check($state['values']['mail_pending']===0,'available empty queue reports zero');
    $manifest=require __DIR__.'/../../adapter_services/manifest.php';
    check($manifest===Application::routes()+['GET /health'=>'REST-Prozessstatus'],'data-only admin manifest matches implementation');
    // Failure of telemetry cannot change an otherwise successful response.
    $badMonitor=new Monitoring($dir.'/events.jsonl/not-a-directory');
    $safe=new Kernel(fn()=>$app,['enabled'=>true],$badMonitor);
    check($safe->handle(new Request('GET','/rest/health'))->status===200,'telemetry fails open');
    $disabled=new Kernel(fn()=>$app,['enabled'=>false],$monitor);
    $disabled->handle(new Request('POST','/rest/users/login'));
    check($monitor->snapshot()['summary']['server_errors']>=1,'disabled services captured as unavailable');
    // Retention, percentile and event-feed boundaries using sanitized synthetic rows.
    $template=['at'=>microtime(true),'id'=>'0000000000000000','route'=>'POST /shoppingsession/startsession','kind'=>'shop','status'=>200,'outcome'=>'success','ms'=>1];
    $data='';for($i=1;$i<=120;$i++) { $event=$template; $event['ms']=$i;$data.=json_encode($event)."\n"; }
    $expired=$template;$expired['at']=time()-90000;$data.=json_encode($expired)."\n";
    file_put_contents($dir.'/events.jsonl',$data);touch($dir.'/cleaned',time()-4000);clearstatcache();
    $d=$monitor->snapshot();
    check($d['summary']['requests']===120 && count($d['events'])===100,'retention and feed cap');
    check($d['summary']['p50_ms']===60.0 && $d['summary']['p95_ms']===114.0 && $d['summary']['p99_ms']===119.0,'nearest-rank percentiles exact');
    check(count(explode("\n",trim(file_get_contents($dir.'/events.jsonl'))))===120,'expired events removed from disk');
    check($monitor->snapshot(999)['window']===3600,'window bounded');
    check($monitor->snapshot(3600,'login')['summary']['p95_ms']===null,'no latency data is null');
    // Roll-over is bounded and visibly marked as potentially incomplete.
    file_put_contents($dir.'/events.jsonl',str_repeat(" ",8388608));
    $monitor->record(new Request('GET','/rest/health'),new Response(200),1);
    check(is_file($dir.'/previous.jsonl') && filesize($dir.'/events.jsonl')<1000,'journal rotates at 8 MiB');
    check($monitor->snapshot()['capacity_limited']===true,'capacity warning exposed');
    $line=json_encode($template)."\n";
    $perFile=(int)floor(8388608/strlen($line));
    file_put_contents($dir.'/events.jsonl',str_repeat($line,$perFile));
    file_put_contents($dir.'/previous.jsonl',str_repeat($line,$perFile));
    $full=$monitor->snapshot(86400);
    check($full['summary']['requests']===$perFile*2 && count($full['events'])===100,'full journal aggregates all events with bounded feed');
    check(memory_get_peak_usage(true)<128*1024*1024,'full journal stays within a 128 MiB PHP memory limit');
    echo "OK: $checks monitoring checks; peak ".round(memory_get_peak_usage(true)/1048576)." MiB\n";
} finally {
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
