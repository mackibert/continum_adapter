<?php
require __DIR__.'/../../events/Store.php';
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys=ON');
$sql=file_get_contents(__DIR__.'/../../events/schema.sql');
$sql=preg_replace('/BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY/','INTEGER PRIMARY KEY AUTOINCREMENT',$sql);
$sql=str_replace('BIGINT UNSIGNED','INTEGER',$sql);
$sql=preg_replace('/,\s*INDEX [^\n]+/','',$sql);
$sql=str_replace(' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4','',$sql);
$db->exec($sql);$store=new Dhs\Events\Store($db);
function check($ok,$label){if(!$ok)throw new RuntimeException($label);}
$input=['title'=>'Herzgesundheit','description'=>'Test','starts_at'=>'2026-11-01T10:00','ends_at'=>'2026-11-01T12:00','status'=>'draft','city'=>'Frankfurt','postcode'=>'60323','speakers'=>[]];
for($i=1;$i<=15;$i++)$input['speakers'][]=['name'=>'Referent '.$i,'topic'=>'Thema '.$i];
$id=$store->save($input);check($store->get($id,true)===null,'Draft leaked');check(count($store->get($id)['speakers'])===15,'Speakers truncated');
$input['id']=$id;$input['status']='published';$store->save($input);check($store->get($id,true)!==null,'Published missing');
check($store->listing(['place'=>'Frank'])['total']===1,'Place search');check($store->listing(['from'=>'2027-01-01'])['total']===0,'Date filter');
$input['speakers']=array_reverse($input['speakers']);$store->save($input);check($store->get($id)['speakers'][0]['name']==='Referent 15','Sort order');
$invalid=$input;$invalid['ends_at']='2025-01-01T10:00';try{$store->save($invalid);throw new RuntimeException('Invalid dates accepted');}catch(InvalidArgumentException $e){}
$invalid=$input;$invalid['website']='javascript:alert(1)';try{$store->save($invalid);throw new RuntimeException('Unsafe URL accepted');}catch(InvalidArgumentException $e){}
foreach (['RADIANS'=>fn($v)=>deg2rad($v),'SIN'=>fn($v)=>sin($v),'COS'=>fn($v)=>cos($v),'ASIN'=>fn($v)=>asin($v),'SQRT'=>fn($v)=>sqrt($v)] as $name=>$fn) (method_exists($db,'createFunction')?$db->createFunction($name,$fn,1):$db->sqliteCreateFunction($name,$fn,1));
if(method_exists($db,'createFunction'))$db->createFunction('POWER',fn($a,$b)=>pow($a,$b),2);else $db->sqliteCreateFunction('POWER',fn($a,$b)=>pow($a,$b),2);
$db->exec("INSERT INTO dhs_event_places VALUES ('60323','Frankfurt',50.12,8.66),('10115','Berlin',52.53,13.38)");
check($store->listing(['place'=>'60323','radius'=>5])['total']===1,'Near radius');
check($store->listing(['place'=>'10115','radius'=>5])['total']===0,'Far radius');
try{$store->listing(['place'=>'99999','radius'=>5]);throw new RuntimeException('Unknown origin accepted');}catch(InvalidArgumentException $e){}
$input['status']='cancelled';$store->save($input);check($store->listing()['total']===0,'Cancelled leaked');
check($store->listing([],false)['total']===1,'Admin missing');
echo "Events tests passed: 15 speakers, reorder, visibility, cancellation, dates, search, URL validation.\n";
