<?php
declare(strict_types=1);
// Exercise the actual controller file with isolated config/auth boundaries, never application .env.
$fixtureDir=sys_get_temp_dir().'/dhs-manual-controller-'.bin2hex(random_bytes(8));
mkdir($fixtureDir,0700); mkdir($fixtureDir.'/lib',0700);
copy(__DIR__.'/../../manuelle_bestellung.php',$fixtureDir.'/manuelle_bestellung.php');
copy(__DIR__.'/../../lib/order_number_allocator.php',$fixtureDir.'/lib/order_number_allocator.php');
file_put_contents($fixtureDir.'/config.php', <<<'CONFIG'
<?php
function requireLogin(): void {}
function isAdmin(): bool {return true;}
function verifyCsrf(): bool {return true;}
function getDb(): PDO {
 $db=new PDO(getenv('DHS_ORDER_TEST_DSN'),'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 if($db->query('SELECT DATABASE()')->fetchColumn()!=='dhs_order_numbers_test') throw new RuntimeException('Wrong database');
 return $db;
}
CONFIG);
foreach(['mailer.php','address_validate.php','bc_member_lookup.php'] as $file) file_put_contents($fixtureDir.'/'.$file,"<?php\n");
file_put_contents($fixtureDir.'/request.php', <<<'REQUEST'
<?php
$_GET=['action'=>'submit_order']; $_SERVER['REQUEST_METHOD']='POST';
$_SESSION=['admin_user'=>'controller-fixture'];
$_POST=json_decode($argv[1],true,512,JSON_THROW_ON_ERROR);
require __DIR__.'/manuelle_bestellung.php';
REQUEST);
function controllerStart(array $input): array {
    global $fixtureDir;
    $p=proc_open([PHP_BINARY,$fixtureDir.'/request.php',json_encode($input,JSON_THROW_ON_ERROR)],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    return [$p,$pipes];
}
function controllerResult(array $child): array {
    [$p,$pipes]=$child;
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    check(proc_close($p)===0 && $err==='','Actual manual controller executed without PHP errors: '.$err);
    return json_decode($out,true,512,JSON_THROW_ON_ERROR);
}
foreach (['street_alt','plz_alt','ort_alt','land_alt'] as $col) $db->exec("ALTER TABLE z2 ADD `$col` VARCHAR(255)");
$input=['order_request_key'=>str_repeat('a',32),'zahlungsmethode'=>'VORKASSE',
    'cart'=>json_encode([['name'=>'Fixture A','item_id'=>'A','qty'=>2,'price'=>3],['name'=>'Fixture B','item_id'=>'B','qty'=>1,'price'=>0]]),
    'anrede'=>'Frau','vorname'=>'Erika','nachname'=>'Test','strasse'=>'Teststrasse 1','plz'=>'12345','ort'=>'Test','land'=>'DE','email'=>'fixture@example.invalid','send_confirmation'=>'0'];
// Two requests of the same canonical manual order execute simultaneously.
$c1=controllerStart($input);$c2=controllerStart($input);
$r1=controllerResult($c1);$r2=controllerResult($c2);
check($r1['ok'] && $r2['ok'] && $r1['identifikation']===$r2['identifikation'],'Concurrent real manual submissions share identifier');
check($r1['replayed']!==$r2['replayed'],'Exactly one controller invocation materializes order');
$q=$db->prepare('SELECT COUNT(*) FROM z2 WHERE identifikation=?');$q->execute([$r1['identifikation']]);
check((int)$q->fetchColumn()===2,'Actual controller writes exactly two positions');
$r3=controllerResult(controllerStart($input));
check($r3['replayed'] && $r3['identifikation']===$r1['identifikation'],'Controller retry after response loss reuses saved order');
$input['nachname']='Changed';
$r4=controllerResult(controllerStart($input));check(!$r4['ok'],'Controller rejects changed payload for reserved request');
$input['order_request_key']=str_repeat('b',32);
$db->exec("CREATE TRIGGER reject_second_manual BEFORE INSERT ON z2 FOR EACH ROW BEGIN IF NEW.medium='Fixture B' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture second row failure'; END IF; END");
$r5=controllerResult(controllerStart($input)); check(!$r5['ok'],'Controller reports second-position failure');
$q=$db->prepare('SELECT * FROM manual_order_requests WHERE request_key=?');$q->execute([hash('sha256','controller-fixture:'.$input['order_request_key'])]);$head=$q->fetch(PDO::FETCH_ASSOC);
check($head && $head['state']==='reserved','Failed controller order keeps durable reservation');
$q=$db->prepare('SELECT COUNT(*) FROM z2 WHERE identifikation=?');$q->execute([$head['identifikation']]);
check((int)$q->fetchColumn()===0,'Actual controller transaction rolls back all positions');
$db->exec('DROP TRIGGER reject_second_manual');
$r6=controllerResult(controllerStart($input));check($r6['ok'] && $r6['identifikation']===$head['identifikation'],'Retry after position failure keeps original reserved number');
$input['order_request_key']=str_repeat('c',32);
$input['zahlungsmethode']='kostenfrei';
$input['iban']='old-bank-value';$input['kontoinhaber']='old-holder';
$r7=controllerResult(controllerStart($input));check($r7['ok'],'Manual kostenfrei order accepted');
$q=$db->prepare('SELECT zahlungsmethode,konto,kontoinhaber,betrag FROM z2 WHERE identifikation=? ORDER BY id');$q->execute([$r7['identifikation']]);$freeRows=$q->fetchAll(PDO::FETCH_ASSOC);
check(count($freeRows)===2 && $freeRows[0]['zahlungsmethode']==='kostenfrei' && $freeRows[1]['zahlungsmethode']==='kostenfrei','kostenfrei persisted on every position');
check($freeRows[0]['konto']==='' && $freeRows[0]['kontoinhaber']==='','kostenfrei does not retain bank details');
check((float)$freeRows[0]['betrag']===6.0,'Payment selection does not silently change article prices');
// Remove only the known fixture files this test created.
foreach (['manuelle_bestellung.php','lib/order_number_allocator.php','config.php','mailer.php','address_validate.php','bc_member_lookup.php','request.php'] as $file) unlink($fixtureDir.'/'.$file);
rmdir($fixtureDir.'/lib');rmdir($fixtureDir);
