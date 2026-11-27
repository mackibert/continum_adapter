<?php
require __DIR__.'/../../adapter_access.php';
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE user (id INTEGER,email TEXT,firstname TEXT,lastname TEXT,street TEXT,zipcode TEXT,city TEXT)');
$db->exec("INSERT INTO user VALUES (12,'test@example.test','User','Name','User street','12345','User city')");
$map=fn($r)=>$r;
function checkProfile($ok) { if (!$ok) throw new RuntimeException('Profile check failed'); }
$r=adapterAccessProfile($db,'test@example.test',fn()=>['ok'=>true,'found'=>true,'allowed'=>false,'contact'=>['firstname'=>'BC','city'=>'BC city','id'=>'BC12']],$map);
checkProfile($r['firstname']==='BC' && $r['city']==='BC city' && $r['address']===null && $r['status']==='OK' && $r['mitgliedsnummer']==='BC12');
foreach ([['ok'=>true,'found'=>false],['ok'=>false]] as $bc) {
 $r=adapterAccessProfile($db,' TEST@example.test ',fn()=>$bc,$map);
 checkProfile($r['firstname']==='User' && $r['address']==='User street' && $r['mitgliedsnummer']==='12');
}
$r=adapterAccessProfile($db,'missing@example.test',fn()=>['ok'=>true,'found'=>false],$map);
checkProfile($r['city']===null && $r['status']==='OK');
$db->exec("INSERT INTO user VALUES (13,'test@example.test','Other','Name','','','')");
$r=adapterAccessProfile($db,'test@example.test',fn()=>['ok'=>false],$map);
checkProfile($r['firstname']===null);
echo "Profile checks passed: BC priority despite non-member status, user fallback, unavailable BC, missing and ambiguous user.\n";
