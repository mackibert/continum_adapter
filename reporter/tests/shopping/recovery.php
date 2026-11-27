<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/shopping_audit.php';
require_once __DIR__.'/../../lib/shopping_recovery.php';
require_once __DIR__.'/../../lib/shopping_recovery_runtime.php';
function env(string $key,string $default=''): string { return $GLOBALS['testEnv'][$key]??$default; }
function e($value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$dsn=getenv('SHOPPING_RECOVERY_TEST_DSN');
if (!$dsn) { fwrite(STDERR,"Requires isolated SHOPPING_RECOVERY_TEST_DSN\n"); exit(2); }
$db=new PDO($dsn,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='shopping_recovery_test') throw new RuntimeException('Only shopping_recovery_test is allowed');
$service=new ShoppingRecovery($db);
function cached(int $n): array { return ['kind'=>'session','state'=>'missing_order','sid'=>'session-'.$n,'numbers'=>[(string)$n]]; }
if (($argv[1]??'')==='race') {
    try { $service->create(cached((int)$argv[2]),$argv[3],'race-test'); echo 'created-or-existing'; }
    catch(RuntimeException $e) { echo 'busy-or-existing'; }
    exit;
}
$checks=0;
function check(bool $ok,string $label): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($label); }
function rejected(callable $fn,string $label): void { try { $fn(); } catch (Throwable) { check(true,$label); return; } check(false,$label); }
function insertRow(string $table,array $row): void { global $db; $db->prepare('INSERT INTO '.$table.' (`'.implode('`,`',array_keys($row)).'`) VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row)); }
function fixture(int $n,int $positions=1): void {
    insertRow('shoppingsession',['id'=>$n,'sessionid'=>'session-'.$n,'ordernumber'=>$n,'timestamp'=>'2026-10-16 12:00:00',
        'firstname'=>'Erika','lastname'=>'Muster','email'=>'erika@example.invalid','street'=>'Teststraße','streetno'=>'1','zipcode'=>'12345','city'=>'Teststadt','country'=>'DE','paymentmode'=>'Vorkasse']);
    for($i=1;$i<=$positions;$i++) insertRow('shopping_item',['id'=>$n*10+$i,'session_identifier'=>'session-'.$n,'item_id'=>'A','amount'=>2,'price'=>3.5,'shipping'=>2.8]);
}
$db->exec("CREATE TABLE shoppingsession (id INT PRIMARY KEY, sessionid VARCHAR(255), ordernumber INT, timestamp DATETIME,
    firstname VARCHAR(255), lastname VARCHAR(255), email VARCHAR(255), street VARCHAR(255), streetno VARCHAR(255), zipcode VARCHAR(255), city VARCHAR(255), country VARCHAR(255), paymentmode VARCHAR(255),
    salutation VARCHAR(255), title VARCHAR(255), department VARCHAR(255), company VARCHAR(255), iban VARCHAR(255), holder VARCHAR(255), bic VARCHAR(255),
    streetneu VARCHAR(64), housenumberneu VARCHAR(64), zipcodeneu VARCHAR(64), cityneu VARCHAR(64), countryneu VARCHAR(64), INDEX(sessionid), INDEX(ordernumber)) ENGINE=InnoDB");
$db->exec('CREATE TABLE shopping_item (id INT PRIMARY KEY, session_identifier VARCHAR(255), item_id VARCHAR(255), amount INT, price FLOAT, shipping FLOAT, INDEX(session_identifier)) ENGINE=InnoDB');
$db->exec('CREATE TABLE item (id INT PRIMARY KEY, item_id VARCHAR(255), name VARCHAR(255)) ENGINE=InnoDB');
$db->exec('CREATE TABLE item_ap LIKE item');
$fields=explode(' ','identifikation medium mediumcodierung anrede titel vorname nachname adresszusatz firmaprivat strasse plz ort land street_alt plz_alt ort_alt land_alt email zahlungsmethode konto kontoinhaber bank blz mnr weitere_bestellungen bearbeitet institution');
$db->exec('CREATE TABLE z2 (id INT AUTO_INCREMENT PRIMARY KEY, timestamp DATETIME, betrag FLOAT NOT NULL, anzahlprivate INT NOT NULL, '.implode(',',array_map(static fn($f)=>$f.' VARCHAR(255)',$fields)).', INDEX(identifikation)) ENGINE=InnoDB');
$db->exec('CREATE TABLE orderstatus (id INT AUTO_INCREMENT PRIMARY KEY, order_id INT, http_code INT, status VARCHAR(50), INDEX(order_id)) ENGINE=InnoDB');
insertRow('item',['id'=>1,'item_id'=>'A','name'=>'Herz-Ratgeber']);
$service->ensureSchema();
fixture(1,2); $plan=$service->plan(cached(1));
check($plan['identifikation']==='V2020-1','Preserve number and prefix');
check($plan['rows'][0]['betrag']===7.0 && $plan['rows'][0]['medium']==='Herz-Ratgeber','Manual-order amount/name convention');
check((int)$db->query('SELECT COUNT(*) FROM z2')->fetchColumn()===0,'Preview does not create orders');
$row=$service->create(cached(1),$plan['fingerprint'],'synthetic-admin');
check(count(json_decode($row['z2_ids'],true))===2,'Whole order created');
check($service->create(cached(1),$plan['fingerprint'],'synthetic-admin')['id']===$row['id'],'Double click reuses durable receipt');
check((int)$db->query('SELECT COUNT(*) FROM z2')->fetchColumn()===2,'Double click inserts no duplicate');
fixture(2); $plan=$service->plan(cached(2)); $db->exec('UPDATE shopping_item SET amount=3 WHERE id=21');
rejected(fn()=>$service->create(cached(2),$plan['fingerprint'],'tester'),'Stale preview rejected');
check($service->existing(cached(2))===null,'No receipt for failed transaction');
check((int)$db->query("SELECT COUNT(*) FROM z2 WHERE identifikation='V2020-2'")->fetchColumn()===0,'No rows from stale preview');
fixture(3); $db->exec("INSERT INTO z2(identifikation,medium,anzahlprivate,betrag) VALUES('E2020-3','partial',1,0)");
rejected(fn()=>$service->plan(cached(3)),'Any prefix already present blocks reconstruction');
fixture(4); insertRow('shoppingsession',['id'=>400,'sessionid'=>'conflict','ordernumber'=>4]);
rejected(fn()=>$service->plan(cached(4)),'Shared number rejected');
fixture(5); $db->exec("UPDATE shopping_item SET item_id='UNKNOWN' WHERE id=51");
rejected(fn()=>$service->plan(cached(5)),'Unknown catalog item rejected');
fixture(6); $db->exec("UPDATE shoppingsession SET paymentmode='Lastschrift' WHERE id=6");
rejected(fn()=>$service->plan(cached(6)),'Missing debit details rejected');
$db->exec("UPDATE shoppingsession SET iban='DE00SYNTHETIC1234',holder='Erika Muster' WHERE id=6");
check($service->plan(cached(6))['identifikation']==='E2020-6','Debit uses E prefix');
fixture(7); $db->exec("UPDATE shoppingsession SET streetneu='Andere Straße' WHERE id=7");
rejected(fn()=>$service->plan(cached(7)),'Incomplete alternative address rejected');
$db->exec("UPDATE shoppingsession SET housenumberneu='2',zipcodeneu='54321',cityneu='Andere Stadt',countryneu='DE' WHERE id=7");
$p=$service->plan(cached(7)); check($p['rows'][0]['strasse']==='Andere Straße 2' && $p['rows'][0]['street_alt']==='Teststraße 1','Alternate delivery address with original retained');
fixture(8,2); $db->exec("CREATE TRIGGER fail_second BEFORE INSERT ON z2 FOR EACH ROW BEGIN IF NEW.identifikation='V2020-8' AND (SELECT COUNT(*) FROM z2 WHERE identifikation='V2020-8')>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'; END IF; END");
$p=$service->plan(cached(8)); rejected(fn()=>$service->create(cached(8),$p['fingerprint'],'tester'),'Second-line failure');
check((int)$db->query("SELECT COUNT(*) FROM z2 WHERE identifikation='V2020-8'")->fetchColumn()===0 && $service->existing(cached(8))===null,'All positions and receipt roll back together');
$db->exec('DROP TRIGGER fail_second');
fixture(9); $p=$service->plan(cached(9)); $procs=[];
for($i=0;$i<2;$i++) { $pipes=[]; $proc=proc_open([PHP_BINARY,__FILE__,'race','9',$p['fingerprint']],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes); $procs[]=[$proc,$pipes]; }
foreach($procs as [$proc,$pipes]) { stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[1]);fclose($pipes[2]); check(proc_close($proc)===0,'Concurrent request completes safely: '.$err); }
check((int)$db->query("SELECT COUNT(*) FROM z2 WHERE identifikation='V2020-9'")->fetchColumn()===1,'Concurrent submissions create only one order');

foreach ([null,'','   ','kostenfrei'] as $offset=>$mode) {
    $n=20+$offset; fixture($n);
    $db->prepare('UPDATE shoppingsession SET paymentmode=? WHERE id=?')->execute([$mode,$n]);
    $p=$service->plan(cached($n));
    check($p['preview']['payment']==='kostenfrei' && $p['identifikation']==='B2020-'.$n,'Missing or free payment uses kostenfrei and B prefix');
    $service->create(cached($n),$p['fingerprint'],'tester');
    check($db->query("SELECT zahlungsmethode FROM z2 WHERE identifikation='B2020-$n'")->fetchColumn()==='kostenfrei','Kostenfrei persisted in z2');
}
$bc=0;
$sendBc=function($r)use($db,&$bc){$bc++;foreach(json_decode($r['z2_ids'],true) as $id) insertRow('orderstatus',['order_id'=>$id,'http_code'=>201,'status'=>'sent']);};
$out=$service->process((int)$row['id'],$sendBc);
check($out['bc_state']==='manual' && $bc===0,'New repairs never start BC automatically');
$db->exec("UPDATE shopping_order_recovery SET bc_state='queued' WHERE id=".(int)$row['id']);
$out=$service->process((int)$row['id'],$sendBc);
check($out['bc_state']==='sent' && $out['mail_state']==='skipped','BC succeeds without mail');
$service->process((int)$row['id'],$sendBc);
check($bc===1,'Worker retry does not duplicate effects');
fixture(10);$p=$service->plan(cached(10));$r=$service->create(cached(10),$p['fingerprint'],'tester');
$db->exec("UPDATE shopping_order_recovery SET bc_state='queued' WHERE id=".(int)$r['id']);
$out=$service->process((int)$r['id'],static function(){});
check($out['bc_state']==='review','Exit without BC evidence is not success and sends no mail');
fixture(11);$p=$service->plan(cached(11));$r=$service->create(cached(11),$p['fingerprint'],'tester');
$db->exec("UPDATE shopping_order_recovery SET bc_state='queued' WHERE id=".(int)$r['id']);
$out=$service->process((int)$r['id'],static function(){throw new RuntimeException('synthetic ambiguous response');});
check($out['bc_state']==='unknown','Unknown BC result blocks mail');
$service->process((int)$r['id'],$sendBc);check($bc===1,'Unknown BC result is not automatically retried');
// Old queued mail from a previous deployment must remain inert, even after BC succeeded.
$db->exec("UPDATE shopping_order_recovery SET mail_state='waiting' WHERE id=".(int)$row['id']);
$out=$service->process((int)$row['id'],$sendBc);
check($out['bc_state']==='sent' && $out['mail_state']==='waiting' && $bc===1,'Legacy pending mail does not trigger any effect');
check(!method_exists(ShoppingRecoveryRuntime::class,'sendMail'),'Recovery runtime has no mail sender');
echo "$checks recovery checks passed; no external BC or SMTP calls made.\n";
