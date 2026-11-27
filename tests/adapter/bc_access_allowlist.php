<?php
require __DIR__.'/../../adapter_access.php';
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$calls=0;
$fallback=function($email,$id) use (&$calls) { $calls++; return ['ok'=>true,'found'=>true,'allowed'=>false,'email'=>$email,'id'=>$id]; };
function verify($ok) { if (!$ok) throw new RuntimeException('BC allowlist assertion failed'); }
$r=adapterAccessMemberLookup($db,'thevis@herzstiftung.de','',$fallback);
verify(!$r['allowed'] && $calls===1);
$db->exec('CREATE TABLE adapter_access_allowlist (email TEXT PRIMARY KEY, enabled INTEGER)');
$db->exec("INSERT INTO adapter_access_allowlist VALUES ('thevis@herzstiftung.de',1)");
$r=adapterAccessMemberLookup($db,' THEVIS@herzstiftung.de ','',$fallback);
verify($r['ok'] && $r['found'] && $r['allowed'] && $r['status']==='OK' && $calls===1);
$r=adapterAccessMemberLookup($db,'other@example.test','123',$fallback);
verify(!$r['allowed'] && $r['id']==='123' && $calls===2);
$db->exec('UPDATE adapter_access_allowlist SET enabled=0');
$r=adapterAccessMemberLookup($db,'thevis@herzstiftung.de','',$fallback);
verify(!$r['allowed'] && $calls===3);
$r=adapterAccessMemberLookup($db,'','123',$fallback);
verify(!$r['allowed'] && $calls===4);
echo "BC allowlist checks passed: active override, Java status, normal lookup, revocation, absent schema and ID-only lookup.\n";
