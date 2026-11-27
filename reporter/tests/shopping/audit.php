<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/shopping_audit.php';
$checks=0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function sessionRow(int $id=1, ?string $sid='session-a', ?int $number=42): array {
    return ['id'=>$id,'sessionid'=>$sid,'ordernumber'=>$number,'status'=>'completed','firstname'=>'Erika','lastname'=>'Muster',
        'email'=>'erika@example.invalid','timestamp'=>'2026-10-15 12:00:00','iban'=>'DE00-TEST-PRIVATE-1234','bic'=>'TESTBANK123'];
}
function itemRow(int $id=1, ?string $sid='session-a', ?string $code='A', int $amount=2): array {
    return ['id'=>$id,'session_identifier'=>$sid,'item_id'=>$code,'amount'=>$amount,'price'=>3.5,'shipping'=>2.8,'itemuid'=>'uid-'.$id,'row_id'=>'row-'.$id,'imagebase'=>''];
}
function orderRow(int $id=1, string $ident='B2020-42', string $medium='A', int $amount=2): array {
    return ['id'=>$id,'identifikation'=>$ident,'medium'=>$medium,'mediumcodierung'=>$medium,'anzahlprivate'=>$amount,'betrag'=>0];
}
$s=sessionRow(); $i=itemRow(); $z=orderRow();
$r=ShoppingAudit::assess([$s],[$i],[$z]);
check($r['state']==='ok' && $r['covered']===1,'Exact match');
check(count(ShoppingAudit::candidates([$s,$s]))===4,'All prefixes, deduplicated');
foreach (['B','E','V'] as $p) check(in_array($p.'2020-42',ShoppingAudit::candidates([$s]),true),'Prefix '.$p);
check(ShoppingAudit::assess([$s],[$i],[])['state']==='missing_order','Missing entire order');
$r=ShoppingAudit::assess([$s],[$i,itemRow(2,'session-a','B')],[$z]);
check($r['state']==='positions' && $r['covered']===1,'Partial transfer');
check(ShoppingAudit::assess([$s],[$i],[orderRow(1,'B2020-42','A',1)])['state']==='positions','Wrong quantity');
check(ShoppingAudit::assess([$s],[$i],[$z,orderRow(2)])['state']==='positions','Duplicate z2 row');
check(ShoppingAudit::assess([$s],[$i,itemRow(2)],[$z])['covered']===1,'Cannot reuse one z2 row for two source rows');
check(ShoppingAudit::assess([$s],[$i,itemRow(2)],[$z,orderRow(2)])['state']==='ok','Equivalent duplicate rows accounted once each');
check(ShoppingAudit::assess([$s],[itemRow(1,'session-a','A',1),itemRow(2,'session-a','A',3)],[$z,orderRow(2)])['state']==='positions','Equal aggregate total hides wrong line quantities');
check(ShoppingAudit::assess([$s],[$i],[$z,orderRow(2,'B2020-42','extra')])['state']==='positions','Unexpected z2 article');
check(ShoppingAudit::assess([$s],[],[$z])['state']==='no_items','Order without source items');
$open=sessionRow(1,'session-a',null); $open['status']='new';
check(ShoppingAudit::assess([$open],[$i],[])['state']==='open','Open basket');
check(ShoppingAudit::assess([$open],[],[])['state']==='empty','Empty basket');
$open['status']='completed';
check(ShoppingAudit::assess([$open],[$i],[])['state']==='invalid','Completed without order number');
check(ShoppingAudit::assess([],[$i],[])['state']==='orphan','Orphan item');
check(ShoppingAudit::assess([sessionRow(1,null)],[],[$z])['state']==='invalid','Null head session');
check(ShoppingAudit::assess([$s,sessionRow(2,'session-a',null)],[$i],[$z])['state']==='ok','Older head preserves order number');
check(ShoppingAudit::assess([$s,sessionRow(2,'session-a',43)],[$i],[$z])['state']==='ambiguous','Conflicting order numbers');
check(ShoppingAudit::assess([$s],[$i],[$z,orderRow(2,'E2020-42')])['state']==='ambiguous','Multiple prefixes');
check(ShoppingAudit::assess([$s],[$i],[$z],[],true)['covered']===0,'Shared order does not prove source coverage');
$catalog=['A'=>['Broschüre'=>true],'B'=>['Broschüre'=>true]];
check(ShoppingAudit::assess([$s],[$i],[orderRow(1,'B2020-42','Broschüre')],$catalog)['state']==='ok','Legacy name mapping');
check(ShoppingAudit::assess([$s],[$i,itemRow(2,'session-a','B')],[orderRow(1,'B2020-42','Broschüre')],$catalog)['state']==='ambiguous','Catalog name collision');
check(ShoppingAudit::assess([$s],[$i],[orderRow(1,'B2020-42','Old name')])['state']==='positions','Missing catalog does not turn unknown names green');
check(ShoppingAudit::assess([$s],[itemRow(1,'session-a','',0)],[orderRow(1,'B2020-42','',0)])['state']!=='ok','Invalid empty item');
echo "$checks assessment checks passed\n";

// Optional isolated MySQL/MariaDB integration. Only TEMPORARY fixture tables are written.
if ($dsn=getenv('SHOPPING_AUDIT_TEST_DSN')) {
    $db=new PDO($dsn,getenv('SHOPPING_AUDIT_TEST_USER')?:'root',getenv('SHOPPING_AUDIT_TEST_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->exec('CREATE TEMPORARY TABLE shoppingsession (id INT PRIMARY KEY, sessionid VARCHAR(255), ordernumber INT, status VARCHAR(255), firstname VARCHAR(255), lastname VARCHAR(255), email VARCHAR(255), timestamp DATETIME, iban VARCHAR(255), bic VARCHAR(255), INDEX(sessionid), INDEX(ordernumber))');
    $db->exec('CREATE TEMPORARY TABLE shopping_item (id INT PRIMARY KEY, session_identifier VARCHAR(255), item_id VARCHAR(255), amount INT, price FLOAT, shipping FLOAT, itemuid VARCHAR(255), row_id VARCHAR(255), imagebase VARCHAR(256), INDEX(session_identifier))');
    $db->exec('CREATE TEMPORARY TABLE z2 (id INT PRIMARY KEY, identifikation VARCHAR(255), medium VARCHAR(255), mediumcodierung VARCHAR(255), anzahlprivate INT, betrag FLOAT, timestamp DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX(identifikation))');
    $db->exec('CREATE TEMPORARY TABLE item (id INT PRIMARY KEY, item_id VARCHAR(255), name VARCHAR(255))');
    $db->exec('CREATE TEMPORARY TABLE item_ap LIKE item');
    $insert=static function(string $table,array $row) use($db):void {
        $cols=implode(',',array_map(static fn($k)=>'`'.$k.'`',array_keys($row)));
        $db->prepare("INSERT INTO `$table` ($cols) VALUES (".implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
    };
    $insert('shoppingsession',$s); $insert('shoppingsession',sessionRow(2,'session-a',null));
    $insert('shopping_item',$i); $insert('z2',$z);
    $insert('shoppingsession',sessionRow(3,'other',43)); $insert('shopping_item',itemRow(2,'other','B'));
    $insert('z2',orderRow(2,'E2020-43','Broschüre')); $insert('item',['id'=>3,'item_id'=>'B','name'=>'Broschüre']);
    $insert('shoppingsession',sessionRow(4,'prefix-collision',44)); $insert('shopping_item',itemRow(3,'prefix-collision'));
    $insert('z2',orderRow(3,'B2020-44')); $insert('z2',orderRow(4,'V2020-44'));
    $insert('shoppingsession',sessionRow(5,'missing',45)); $insert('shopping_item',itemRow(4,'missing'));
    $insert('shopping_item',itemRow(5,'orphan')); $insert('shopping_item',itemRow(6,'orphan'));
    $insert('shopping_item',itemRow(7,null)); $insert('shopping_item',itemRow(8,''));
    $insert('shoppingsession',sessionRow(6,null,null)); $insert('shoppingsession',sessionRow(7,'',null));
    // Case-distinct keys must not disappear under a case-insensitive database collation.
    $insert('shoppingsession',sessionRow(8,'CASE',46)); $insert('shopping_item',itemRow(9,'CASE'));
    $insert('shoppingsession',sessionRow(9,'case',47)); $insert('shopping_item',itemRow(10,'case'));
    $insert('shoppingsession',sessionRow(10,'shared',42));
    $insert('shoppingsession',sessionRow(11,'numeric',48)); $insert('shopping_item',itemRow(11,'numeric'));
    $insert('z2',orderRow(5,'48'));
    // Cross batch boundaries (>250 heads and orphan groups).
    for($n=100;$n<360;$n++) { $insert('shoppingsession',sessionRow($n,'batch-'.$n,null)); $insert('shopping_item',itemRow($n,'orphan-'.$n)); }
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); $db->exec('SET TRANSACTION READ ONLY'); $db->beginTransaction();
    $audit=new ShoppingAudit($db); $records=iterator_to_array($audit->records(),false); $bySid=[];
    $ns=0;$ni=0;
    foreach($records as $r){ $bySid[$r['sid']]=$r;$ns+=count($r['sessions']);$ni+=count($r['items']); }
    check($ns===271,'Every source head read exactly once across batches');
    check($ni===271,'Every source item read exactly once including orphan batches');
    check($bySid['session-a']['state']==='ambiguous','SQL shared-number ownership');
    check($bySid['other']['state']==='ok','SQL prefixed name lookup');
    check($bySid['prefix-collision']['state']==='ambiguous','SQL multiple prefixes');
    check($bySid['missing']['state']==='missing_order','SQL missing order');
    check(count($bySid['orphan']['items'])===2,'SQL orphan grouping');
    check(isset($bySid['CASE'],$bySid['case']),'SQL case distinction');
    check($bySid['numeric']['state']==='ok','SQL exact numeric legacy identifier');
    // Resume the web job through a fresh cache connection after every source batch.
    require_once __DIR__.'/../../lib/shopping_audit_job.php';
    ShoppingAuditJob::limitQueries($db);
    $job=ShoppingAuditJob::create('test-owner',['sessions'=>271,'items'=>271,'z2'=>5,'max_session'=>359,'max_item'=>359]);
    $denied=false;
    try { ShoppingAuditJob::open($job->id,'another-login'); } catch (RuntimeException) { $denied=true; }
    check($denied,'Cache is bound to login session');
    $unfinished=false;
    try { $job->report('','',1); } catch (RuntimeException) { $unfinished=true; }
    check($unfinished,'Partial scan is not published as complete');
    $steps=0;
    do {
        $job=ShoppingAuditJob::open($job->id,'test-owner');
        $before=$job->state();
        $progress=$job->advance($audit); $steps++;
        check($progress['scanned']-$before['scanned']<=100,'Each step scans at most 100 source IDs');
    } while (!$progress['done'] && $steps<20);
    check($progress['done'] && $progress['coverage'],'Resumed job finished with complete source coverage');
    check($progress['sessions']===271 && $progress['items']===271,'Resumed source counts unchanged');
    check($job->advance($audit)===$progress,'Retry after completion is idempotent');
    $result=$job->report('','',1);
    check(count($result['rows'])===50,'Cached pagination');
    check($job->report('','ok',1)['matched']===2,'Cached status filter');
    check($job->report('MUSTER','',1)['matched']>0,'Cached case-insensitive search');
    check($job->report('%','',1)['matched']===0,'Search treats wildcard characters literally');
    check($job->detail('session',3)['state']==='ok','Cached detail');
    check(!str_contains(json_encode($job->detail('session',3)),'DE00-TEST-PRIVATE-1234'),'Raw IBAN is not cached');
    $plan=$db->query("EXPLAIN SELECT * FROM shoppingsession WHERE sessionid IN ('other') AND BINARY sessionid IN ('other') ORDER BY id")->fetch(PDO::FETCH_ASSOC);
    check($plan['key']==='sessionid','Exact string lookup still uses sessionid index');
    $plan=$db->query('EXPLAIN SELECT * FROM shopping_item WHERE id < 200 ORDER BY id DESC LIMIT 100')->fetch(PDO::FETCH_ASSOC);
    check($plan['key']==='PRIMARY','Batch walk uses primary key');
    $db->rollBack();
    $db->exec("UPDATE shoppingsession SET timestamp='2020-01-01 00:00:00'");
    $window=$db->query('SELECT NOW() AS until_time, DATE_SUB(NOW(), INTERVAL 168 HOUR) AS since_time')->fetch(PDO::FETCH_ASSOC);
    $until=$window['until_time']; $since=$window['since_time'];
    foreach ([
        [1001,'recent',$until], [1010,'recent',date('Y-m-d H:i:s',strtotime($until)-60)],
        [1002,'too-old',date('Y-m-d H:i:s',strtotime($since)-1)],
        [1003,'boundary',$since], [1004,'future',date('Y-m-d H:i:s',strtotime($until)+3600)],
        [1005,'tie-a',$until], [1006,'tie-b',$until],
    ] as [$id,$sid,$when]) {
        $head=sessionRow($id,$sid,$sid==='recent'?1001:$id); $head['timestamp']=$when; $insert('shoppingsession',$head);
    }
    $insert('shopping_item',itemRow(1001,'recent'));
    $insert('shopping_item',itemRow(1002,'undated-orphan'));
    $oldOrder=orderRow(1001,'B2020-1001'); $oldOrder['timestamp']='2020-01-01 00:00:00'; $insert('z2',$oldOrder);
    $recentCounts=ShoppingAudit::recentCounts($db,'','',true);
    check($recentCounts['items']===1+$recentCounts['orphan_items'],'Initial counts include selected session items; orphans counted during scan');
    // Use the captured fixed boundary for deterministic inclusion checks.
    $recent=[]; $cursor=PHP_INT_MAX; $time=$until; $seen=0;
    do {
        $batch=$audit->recentBatch($since,$until,$time,$cursor,1);
        foreach($batch['rows'] as $r) $recent[]=$r;
        $seen+=$batch['scanned']; $cursor=$batch['cursor']; $time=$batch['cursor_time'];
    } while (!$batch['end']);
    check(array_column($recent,'id')===[1006,1005,1001,1003],'Timestamp descending with ID tie-break, not ID order alone');
    check($seen===5,'Includes cutoff boundary, excludes older and future heads');
    check(count($recent[2]['sessions'])===2 && $recent[2]['head']['id']===1001,'Newest timestamp selects group head even with smaller ID');
    check($recent[2]['state']==='ok','Related z2 outside time window still matches');
    $recentCounts['since']=$since; $recentCounts['until']=$until; $recentCounts['sessions']=5;
    $recentJob=ShoppingAuditJob::create('recent-test',$recentCounts);
    do {$progress=$recentJob->advance($audit);} while (!$progress['done']);
    check($progress['done'] && $progress['coverage'],'Recent job includes undated orphan scan');
    check(array_slice(array_column($recentJob->report('','',1)['rows'],'id'),0,4)===[1006,1005,1001,1003],'Cache preserves newest-first order');
    check($recentJob->detail('session',1001)['head']['id']===1001,'Cache retains timestamp-selected head');
    echo "MySQL integration passed ($ns heads, $ni items), $checks total checks\n";
}
