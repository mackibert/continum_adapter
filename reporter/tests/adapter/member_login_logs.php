<?php
require __DIR__.'/../../member_login_logs.php';
$root=sys_get_temp_dir().'/member-logs-'.bin2hex(random_bytes(5));
mkdir($root);mkdir($root.'/test@example.test');
$file=$root.'/test@example.test/login-2026-09-10.jsonl';
$row=['time'=>'2026-09-10T08:00:00Z','step'=>'adapter.response','data'=>['status'=>401,'password'=>'SECRET'],'token'=>'SECRET'];
file_put_contents($file,json_encode($row)."\ninvalid\n".json_encode(array_replace($row,['step'=>'login.failed']))."\n");
$r=memberLoginLogs($root,' TEST@example.test ');
if(count($r)!==2 || $r[0]['step']!=='login.failed' || str_contains(json_encode($r),'SECRET')) throw new RuntimeException('Selection or redaction failed');
if(memberLoginLogs($root,'missing@example.test')!==[] || memberLoginLogs($root,'../../test')!==[]) throw new RuntimeException('Isolation failed');
file_put_contents($file,str_repeat(json_encode($row)."\n",250));
if(count(memberLoginLogs($root,'test@example.test'))!==200) throw new RuntimeException('Limit failed');
$db=new PDO('sqlite::memory:');
$db->exec('CREATE TABLE useraction (ts TEXT, email TEXT, action TEXT)');
$db->exec("INSERT INTO useraction VALUES ('2026-09-10 09:00:00','test@example.test','(Login) erfolgreich'),('2026-09-10 09:01:00','test@example.test','(Login) fehlgeschlagen: Zugangsdaten ungültig'),('2026-09-10 09:02:00','test@example.test','Profil aktualisiert')");
$audit=memberLoginAuditEntries($db,'test@example.test___pending');
if(count($audit)!==2 || $audit[0]['component']!=='Java-Adapter' || $audit[0]['step']!=='(Login) fehlgeschlagen: Zugangsdaten ungültig') throw new RuntimeException('Adapter audit lookup failed');
unlink($file);rmdir($root.'/test@example.test');rmdir($root);
echo "Member log checks passed: matching, order, invalid lines, redaction, isolation, limit and adapter audit lookup.\n";
