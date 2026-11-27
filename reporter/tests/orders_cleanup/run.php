<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/order_transfer.php';
require_once __DIR__.'/../../lib/orders_legacy.php';
require_once __DIR__.'/../../lib/orders_navigation.php';
function e($v): string {return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function isAdmin(): bool {return $GLOBALS['admin']??false;}
$checks=0;
function check(bool $value,string $label): void {global $checks;if(!$value)throw new RuntimeException($label);$checks++;}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE z2(id INTEGER PRIMARY KEY,identifikation TEXT); CREATE TABLE orderstatus(id INTEGER PRIMARY KEY,order_id INTEGER,http_code INTEGER,status TEXT,updated_at TEXT)');
$db->exec("INSERT INTO z2 VALUES(1,'A'),(2,'A'),(3,'B'),(4,'C'),(5,'D'),(6,'E'),(7,NULL),(8,'');
INSERT INTO orderstatus VALUES(1,1,200,'sent','2026-10-19'),(2,3,200,'sent','2026-10-18'),(3,3,500,'error','2026-10-19'),(4,4,NULL,'sent','2026-10-19'),(5,5,100,'continue','2026-10-19'),(6,6,201,'sent','2026-10-19')");
$s=orderTransferStates($db,['A','B','C','D','E',null,'']);
check($s['A']['status']==='partial' && $s['A']['sent']===1 && $s['A']['total']===2,'Missing position is partial, never sent');
check($s['B']['status']==='error','Latest failure replaces old successful attempt');
check($s['C']['status']==='unknown' && $s['D']['status']==='unknown','No success without HTTP 2xx');
check($s['E']['status']==='sent','All positions confirmed');
check($s['__null__']['status']==='pending' && $s['']['status']==='pending','Missing identifiers remain visible');
check(str_contains(orderTransferBadge($s['A']),'1/2'),'Partial progress visible');
$r=orderTransferExecute($db,'E',static function(){});
check(!$r['ok'],'Old receipt does not prove the requested forced attempt');
$r=orderTransferExecute($db,'A',static function()use($db){$db->exec("INSERT INTO orderstatus VALUES(7,1,201,'sent','2026-10-20'),(8,2,201,'sent','2026-10-20')");});
check($r['ok'] && $r['count']===2,'New receipts for every position confirm attempt');
$r=orderTransferExecute($db,'A',static function()use($db){$db->exec("INSERT INTO orderstatus VALUES(9,1,201,'sent','2026-10-21')");});
check(!$r['ok'],'Partial retry with historical sibling receipt is not complete');
check(ordersLegacyTarget('base_data',['session'=>'a&b'])==='shopping_abgleich.php?session=a%26b','Exact source bookmarks preserved');
check(ordersLegacyTarget('base_data',['email'=>'a@example.invalid'])==='bestellungen.php?q=a%40example.invalid','Email bookmark searches orders');
check(str_contains(ordersLegacyTarget('base_data',['view'=>'problems']),'state=issues'),'Old issues route goes to shared assessment');
check(ordersLegacyTarget('deepdive',['q'=>'42'])==='bestellungen.php?action=view&id=42','Numeric deep links preserve position detail');
check(ordersLegacyTarget('deepdive',['q'=>'B2020-42'])==='bestellungen.php?q=B2020-42','Old deep dive goes to one order view');
ob_start();ordersNavigation('manuelle_bestellung');check(ob_get_clean()==='','Manual page gets no new controls');
ob_start();ordersNavigation('orderstatus');$html=ob_get_clean();check(!str_contains($html,'ordersync.php') && str_contains($html,'BC-Übertragung'),'Non-admin navigation omits operational controls');
$GLOBALS['admin']=true;ob_start();ordersNavigation('orderstatus');$html=ob_get_clean();check(str_contains($html,'ordersync.php') && str_contains($html,'order_metrics.php'),'Admin retains runtime tools within transfer area');
foreach(json_decode(file_get_contents(__DIR__.'/protected.json'),true,512,JSON_THROW_ON_ERROR) as $path=>$hash)check(hash_file('sha256',__DIR__.'/../../'.$path)===$hash,'Manual dependency unchanged: '.$path);
file_put_contents('/tmp/orders-cleanup-nav.html','<!doctype html><html lang="de"><body>'.$html.'</body></html>');
echo "$checks cleanup checks passed; synthetic SQL/transfer only.\n";
