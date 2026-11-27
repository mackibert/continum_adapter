<?php
declare(strict_types=1);
define('DHS_API_REQUEST',true);
require_once __DIR__.'/../../bc_member_lookup.php';
// SQLite lacks MySQL's UPDATE LIMIT syntax; adapt only that syntax.
class IdentityTestDb extends PDO {
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        if (str_starts_with($query,'UPDATE user SET')) $query=str_replace(' LIMIT 1','',$query);
        return parent::prepare($query,$options);
    }
}
$db=new IdentityTestDb('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE user(uid INTEGER,id TEXT,email TEXT,firstname TEXT,lastname TEXT,name TEXT,salutation TEXT,street TEXT,zipcode TEXT,city TEXT,country TEXT,timestamp TEXT)');
$db->exec("INSERT INTO user(uid,id,email) VALUES(10,'8065630','old@example.invalid'),(20,'9000000','other@example.invalid')");
$checks=0;
function check(bool $ok,string $message): void {global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
function conflict(callable $f): void {try{$f();}catch(RuntimeException $e){check(str_contains($e->getMessage(),'Identitätskonflikt'),'Conflict reason');return;}throw new RuntimeException('Conflict accepted');}
check(memberIdentityFind($db,'8065630','new@example.invalid')['uid']===10,'Email change preserves UID');
check(memberIdentityFind($db,'8065630',' OLD@EXAMPLE.INVALID ')['uid']===10,'Normalized email');
check(memberIdentityFind($db,'8065630','other@example.invalid')['uid']===10,'Shared email preserves member UID');
check(memberIdentityFind($db,'9999999','other@example.invalid')===false,'Different BC member must not take over email owner');
check(memberIdentityFind($db,'777','unused@example.invalid')===false,'New identity');
$db->exec("INSERT INTO user(uid,id,email) VALUES(30,NULL,'unlinked@example.invalid')");
conflict(fn()=>memberIdentityFind($db,'123','unlinked@example.invalid'));
$db->exec("INSERT INTO user(uid,id,email) VALUES(40,'8065630','duplicate@example.invalid')");
conflict(fn()=>memberIdentityFind($db,'8065630','new@example.invalid'));
$db->exec('DELETE FROM user WHERE uid=40');
$db->exec("INSERT INTO user(uid,id,email) VALUES(40,NULL,' OLD@example.invalid ')");
check(memberIdentityFind($db,'8065630','old@example.invalid')['uid']===10,'Member number disambiguates shared email');
conflict(fn()=>memberIdentityFind($db,null,'old@example.invalid'));
$db->exec('DELETE FROM user WHERE uid=40');
// Exercise the actual BC sync, including dry-run and executed email change.
$rec=['no'=>'8065630','eMail'=>'new@example.invalid','gobMember'=>true];
$r=bcReconcileContactsToUsers($db,[$rec],false);
check($r['updated']===1 && $r['inserted']===0 && !$r['errors'],'Preview updates existing identity');
check($db->query('SELECT email FROM user WHERE uid=10')->fetchColumn()==='old@example.invalid','Preview read only');
$r=bcReconcileContactsToUsers($db,[$rec],true);
check($r['updated']===1 && !$r['errors'],'Execute email update');
check($db->query('SELECT email FROM user WHERE uid=10')->fetchColumn()==='new@example.invalid','UID kept on change');
$r=bcReconcileContactsToUsers($db,[$rec],true);
check($r['unchanged']===1 && $r['inserted']===0,'Replay idempotent');
$rec['eMail']='other@example.invalid';
$r=bcReconcileContactsToUsers($db,[$rec],true);
check(!$r['errors'] && $r['updated']===1 && $r['inserted']===0,'Shared email updates correct member');
check($db->query('SELECT id FROM user WHERE uid=20')->fetchColumn()==='9000000','Other member not overwritten');
$db->exec("INSERT INTO user(uid,id,email) VALUES(40,'8065630','third@example.invalid')");
$r=bcReconcileContactsToUsers($db,[$rec],true);
check(count($r['errors'])===1 && $r['updated']===0 && $r['inserted']===0,'Duplicate member number blocks writes');
$db->exec('DELETE FROM user WHERE uid=40');
$db->exec("INSERT INTO user(uid,id,email) VALUES(0,'111','zero@example.invalid'),(0,'222','zero@example.invalid')");
conflict(fn()=>memberIdentityFind($db,'111','zero@example.invalid'));
$db->exec('DELETE FROM user WHERE uid=0');
check((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn()===3,'No duplicate insert');
echo "$checks member identity checks passed (SQLite; no MySQL concurrency proof).\n";
