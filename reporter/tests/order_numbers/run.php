<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/order_number_allocator.php';
$dsn=getenv('DHS_ORDER_TEST_DSN');
if (!$dsn) { fwrite(STDERR,"DHS_ORDER_TEST_DSN required (isolated dhs_order_numbers_test database)\n"); exit(2); }
$db=new PDO($dsn,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='dhs_order_numbers_test') throw new RuntimeException('Dedicated database required');
$a=new OrderNumberAllocator($db);
function keyFor(int $n): string { return hash('sha256','request-'.$n); }
function payload(): string { return hash('sha256','test-payload'); }
if (($argv[1]??'')==='worker') {
    $n=(int)$argv[3];
    if ($argv[2]==='session') echo $a->reserveSession($n);
    else echo $a->reserveManual(keyFor($n),payload(),'tester')['order_number'];
    exit;
}
$checks=0;
function check(bool $ok,string $why): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($why); }
function fails(callable $fn,string $why): void { try {$fn();} catch(Throwable) {check(true,$why);return;} check(false,$why); }
$db->exec('CREATE TABLE z2 (id INT AUTO_INCREMENT PRIMARY KEY, identifikation VARCHAR(255), medium VARCHAR(255), INDEX(identifikation)) ENGINE=InnoDB');
$db->exec('CREATE TABLE shoppingsession (id INT PRIMARY KEY, ordernumber INT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE ordernumber (id INT AUTO_INCREMENT PRIMARY KEY, ordernumber INT NULL) ENGINE=InnoDB');
$sql=file_get_contents(__DIR__.'/../../docs/sql/shared-order-numbers.sql');
$db->exec($sql);
$q=$db->prepare('INSERT INTO z2(identifikation) VALUES(?)');
foreach (['B2020-9',' M2020-377355 ','E2020-22','B2020-377223','V2020-100','AB2020-377354',
    'M2020-999999oops','xM2020-999998','B2020-999997-extra','B2020-','m2020-999996','2020-999995','B2020--999994'] as $ident) $q->execute([$ident]);
$r=$a->reserveManual(keyFor(1),payload(),'tester');
check($r['identifikation']==='M2020-377356','Highest valid numeric mixed-prefix suffix, ignoring malformed/case-invalid values');
check($a->reserveManual(keyFor(1),payload(),'tester')['identifikation']===$r['identifikation'],'Retry reuses reservation');
fails(fn()=>$a->reserveManual(keyFor(1),hash('sha256','changed'),'tester'),'Changed payload rejected');
fails(fn()=>$a->reserveManual(keyFor(1),payload(),'other'),'Changed actor rejected');
$db->exec('INSERT INTO shoppingsession(id,ordernumber) VALUES(1,400000),(2,NULL),(3,NULL)');
$db->exec('INSERT INTO ordernumber(ordernumber) VALUES(500000)');
check($a->reserveSession(2)===500001,'Existing legacy and session reservations considered');
check($a->reserveSession(1)===400000,'Existing session reservation reused');
check($a->reserveManual(keyFor(2),payload(),'tester')['order_number']==500002,'Committed session reservation without positions counted');
$db->exec('UPDATE order_number_counter SET last_number=600000 WHERE id=1');
$db->exec($sql);
check($db->query('SELECT last_number FROM order_number_counter')->fetchColumn()==600000,'Repeated migration never resets counter');
check($a->reserveSession(3)===600001,'Counter higher than all tables preserved');
$saved=$a->materialize(keyFor(1),function($ident)use($db) {
    $q=$db->prepare('INSERT INTO z2(identifikation,medium) VALUES(?,?)');
    $q->execute([$ident,'A']);$q->execute([$ident,'B']);return 2;
});
check($saved['inserted']===2 && !$saved['replayed'],'All positions share reserved identifier');
$saved=$a->materialize(keyFor(1),function(){throw new RuntimeException('Must not write on repeat');});
check($saved['replayed'] && $saved['inserted']===2,'Retry does not insert positions twice');
$f=$a->reserveManual(keyFor(4),payload(),'tester');
fails(fn()=>$a->materialize(keyFor(4),function($ident)use($db) {
    $db->prepare('INSERT INTO z2(identifikation) VALUES(?)')->execute([$ident]);throw new RuntimeException('Second position fails');
}),'Position failure rolls back');
$q=$db->prepare('SELECT COUNT(*) FROM z2 WHERE identifikation=?');$q->execute([$f['identifikation']]);
check((int)$q->fetchColumn()===0,'No partial positions survive');
check($a->reserveManual(keyFor(4),payload(),'tester')['order_number']===$f['order_number'],'Committed number survives position failure');
$after=$a->reserveManual(keyFor(5),payload(),'tester');
check((int)$after['order_number']==(int)$f['order_number']+1,'Failed order number never reused');
$db->exec("CREATE TRIGGER reject_manual BEFORE INSERT ON manual_order_requests FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture error'");
$before=$db->query('SELECT last_number FROM order_number_counter')->fetchColumn();
fails(fn()=>$a->reserveManual(keyFor(6),payload(),'tester'),'Reservation insert failure');
check($db->query('SELECT last_number FROM order_number_counter')->fetchColumn()===$before,'Uncommitted counter update rolls back with reservation');
$db->exec('DROP TRIGGER reject_manual');
// Independent processes/connections interleave manual and session reservations.
$children=[];
for($i=10;$i<26;$i++) {
    $kind=$i%2?'manual':'session';
    if($kind==='session') $db->exec("INSERT INTO shoppingsession(id) VALUES($i)");
    $p=proc_open([PHP_BINARY,__FILE__,'worker',$kind,(string)$i],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $children[]=[$p,$pipes];
}
$numbers=[];
foreach($children as [$p,$pipes]) {
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    check(proc_close($p)===0,'Parallel worker succeeds: '.$err);$numbers[]=(int)$out;
}
sort($numbers);
check(count(array_unique($numbers))===16,'Two writer types and independent connections never duplicate');
check($numbers===range((int)$before+1,(int)$before+16),'Shared continuous numeric sequence across writers');
$children=[];
for($i=0;$i<2;$i++) {
    $p=proc_open([PHP_BINARY,__FILE__,'worker','manual','30'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);$children[]=[$p,$pipes];
}
$numbers=[];
foreach($children as [$p,$pipes]) { $numbers[]=trim(stream_get_contents($pipes[1]));$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);check(proc_close($p)===0,'Concurrent same-order retry succeeds: '.$err); }
check($numbers[0]===$numbers[1],'Same manual order across independent instances reuses reservation');
// Run the real PHP shop completion path against the same test schema (outbox only, no delivery).
require_once __DIR__.'/../../adapter_services/src/Http.php';
require_once __DIR__.'/../../adapter_services/src/Store.php';
require_once __DIR__.'/../../adapter_services/src/Shop.php';
foreach (explode(' ','sessionid status email firstname lastname street streetno zipcode city country paymentmode datenschutz salutation title department iban holder bic company') as $col) $db->exec("ALTER TABLE shoppingsession ADD `$col` VARCHAR(255)");
foreach (explode(' ','mediumcodierung anrede titel vorname nachname adresszusatz strasse plz ort land email zahlungsmethode konto kontoinhaber bank blz mnr firmaprivat weitere_bestellungen bearbeitet institution') as $col) $db->exec("ALTER TABLE z2 ADD `$col` VARCHAR(255)");
$db->exec('ALTER TABLE z2 ADD timestamp DATETIME, ADD betrag FLOAT, ADD anzahlprivate INT');
$db->exec('CREATE TABLE shopping_item(id INT PRIMARY KEY, row_id VARCHAR(64), session_identifier VARCHAR(255), item_id VARCHAR(255), amount INT, price FLOAT, shipping FLOAT, imagebase VARCHAR(255)) ENGINE=InnoDB');
$db->exec('CREATE TABLE item(id INT PRIMARY KEY,item_id VARCHAR(255),name VARCHAR(255)) ENGINE=InnoDB');
$db->exec("INSERT INTO item VALUES(1,'A','Fixture article')");
$db->exec('CREATE TABLE adapter_workflow_locks(name VARCHAR(191) PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE adapter_order_receipts(session_hash CHAR(64) PRIMARY KEY,order_number VARCHAR(255),created_at BIGINT) ENGINE=InnoDB');
$db->exec('CREATE TABLE adapter_outbox(id VARCHAR(48) PRIMARY KEY,recipient VARCHAR(255),subject VARCHAR(255),body TEXT,created_at BIGINT) ENGINE=InnoDB');
$sid=str_repeat('a',32);
$db->prepare("INSERT INTO shoppingsession(id,sessionid,email,firstname,lastname,street,streetno,zipcode,city,country,paymentmode,datenschutz) VALUES(100,?,'test@example.invalid','Test','Person','Teststrasse','1','12345','Test','DE','vorkasse','1')")->execute([$sid]);
$db->prepare("INSERT INTO shopping_item VALUES(1,'fixture',?,'A',1,0,0,'')")->execute([$sid]);
$shop=new \Dhs\Rest\Shop(new \Dhs\Rest\Store($db));
$request=new \Dhs\Rest\Request('GET','/basket/'.$sid.'/complete');
$db->exec("CREATE TRIGGER reject_shop BEFORE INSERT ON z2 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture position error'");
fails(fn()=>$shop->handle($request,['sid'=>$sid]),'Real shop failure after reservation');
$number=(int)$db->query('SELECT ordernumber FROM shoppingsession WHERE id=100')->fetchColumn();
check($number>0,'Shop reservation committed before position transaction');
check((int)$db->query('SELECT COUNT(*) FROM adapter_outbox')->fetchColumn()===0,'Failed shop transaction has no queued mail');
$db->exec('DROP TRIGGER reject_shop');
check($shop->handle($request,['sid'=>$sid])->status===200,'Real shop completion succeeds');
check($shop->handle($request,['sid'=>$sid])->status===200,'Real shop completion retry succeeds');
check((int)$db->query('SELECT ordernumber FROM shoppingsession WHERE id=100')->fetchColumn()===$number,'Shop retries keep number');
$q=$db->prepare('SELECT COUNT(*) FROM z2 WHERE identifikation=?');$q->execute(['V2020-'.$number]);
check((int)$q->fetchColumn()===1,'Shop retry does not duplicate positions');
check((int)$db->query('SELECT COUNT(*) FROM adapter_outbox')->fetchColumn()===1,'Shop retry does not duplicate outbox');
require __DIR__.'/controller.php';
$db->exec("INSERT INTO z2(identifikation) VALUES('M2020-999999999999999999999999999999')");
$before=$db->query('SELECT last_number FROM order_number_counter')->fetchColumn();
fails(fn()=>$a->reserveManual(keyFor(40),payload(),'tester'),'Overflow fails closed');
check($db->query('SELECT last_number FROM order_number_counter')->fetchColumn()===$before,'Overflow does not advance counter');
$db->exec('DELETE FROM order_number_counter');
fails(fn()=>$a->reserveManual(keyFor(41),payload(),'tester'),'Missing singleton fails closed without fallback');
echo "$checks checks passed; isolated MariaDB, no API or mail calls.\n";
