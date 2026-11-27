<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/adapter_activation.php';
function check(bool $value,string $label): void {if (!$value) throw new RuntimeException($label);}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE user(uid INTEGER PRIMARY KEY,email TEXT,password TEXT,status TEXT);
CREATE TABLE adapter_access_allowlist(email TEXT PRIMARY KEY,enabled INTEGER,reason TEXT,updated_by TEXT,updated_at TEXT);
INSERT INTO user VALUES(1,'test@example.invalid','old','blocked');");
$generated=[];
for ($i=0;$i<200;$i++) {
    $p=adapterActivationPassword();
    check((bool)preg_match('/^[A-Za-z0-9]{8}$/D',$p),'Password alphabet/length');
    check((bool)preg_match('/[A-Za-z]/',$p) && (bool)preg_match('/[0-9]/',$p),'Letters and digits');
    $generated[$p]=true;
}
check(count($generated)===200,'Fresh random values');unset($generated,$p);
$db->beginTransaction();
$password=adapterActivationPrepare($db,' TEST@example.invalid ','test','test-admin');
$db->commit();
check($db->query('SELECT password FROM user')->fetchColumn()===$password,'Legacy password saved');
check($db->query('SELECT status FROM user')->fetchColumn()==='blocked','Blocked account unchanged');
check(adapterAccessAllowed($db,'test@example.invalid'),'Grant saved');
$calls=0;
check(adapterActivationSend('TEST@example.invalid',$password, function($to,$subject,$html,$text) use($password,&$calls) {
    $calls++;
    check($to==='test@example.invalid','Correct recipient');
    check(str_contains($text,'Passwort: '.$password) && str_contains($html,$password),'Mail matches saved password');
    return true;
}), 'Successful mail reported');
check($calls===1,'One message');
check(!adapterActivationSend('test@example.invalid',$password,fn()=>false),'SMTP failure reported');
$db->exec("CREATE TABLE adapter_credentials(subject TEXT PRIMARY KEY,principal TEXT,password_hash TEXT,version INTEGER,updated_at INTEGER);
CREATE TABLE adapter_sessions(subject TEXT,revoked_at INTEGER);
CREATE TABLE adapter_tokens(subject TEXT,consumed_at INTEGER);
INSERT INTO adapter_sessions VALUES('user:1',NULL);
INSERT INTO adapter_tokens VALUES('user:1',NULL);");
$db->beginTransaction();$new=adapterActivationPrepare($db,'test@example.invalid','test','admin');$db->commit();
$credential=$db->query('SELECT * FROM adapter_credentials')->fetch(PDO::FETCH_ASSOC);
check(password_verify($new,$credential['password_hash']),'PHP login credential matches');
check(!password_verify($password,$credential['password_hash']),'Old password replaced');
check($db->query('SELECT revoked_at FROM adapter_sessions')->fetchColumn()!==null,'Sessions revoked');
check($db->query('SELECT consumed_at FROM adapter_tokens')->fetchColumn()!==null,'Tokens invalidated');
$db->beginTransaction();adapterActivationPrepare($db,'test@example.invalid','test','admin');$db->rollBack();
check($db->query('SELECT password FROM user')->fetchColumn()===$new,'Rollback retains password');
$db->beginTransaction();adapterActivationPrepare($db,'test@example.invalid','test','admin');$db->commit();
check((int)$db->query('SELECT version FROM adapter_credentials')->fetchColumn()===2,'Existing PHP credentials updated');
$db->exec("INSERT INTO user VALUES(2,'test@example.invalid','other','ok')");
$db->beginTransaction();$rejected=false;
try {adapterActivationPrepare($db,'test@example.invalid','test','admin');} catch(RuntimeException $e) {$rejected=true;}
$db->rollBack();check($rejected,'Ambiguous email refused');
echo "PASS: password format/randomness, saved credential/mail matching, recipient, SMTP failure, legacy/PHP credentials, blocked status, rollback and ambiguity. No emails sent.\n";
$detail=adapterActivationMailFailure(['[AUTH] SMTP-Fehler: Erwartet 235, erhalten: 535 private-server-content']);
check(str_contains($detail,'SMTP-Anmeldung') && str_contains($detail,'535'),'SMTP stage/code retained');
check(!str_contains($detail,'private-server-content'),'Raw SMTP response excluded');
$detail=adapterActivationMailFailure(['[QUIT] SMTP-Fehler: Erwartet 221, erhalten:']);
check(str_contains($detail,'bereits angenommen'),'Accepted mail warning retained');
$failure='';
check(!adapterActivationSend('test@example.invalid','Demo1234',fn()=>false,$failure) && $failure!=='','Failure detail propagated');
echo "PASS: safe SMTP diagnostics and failure propagation.\n";
