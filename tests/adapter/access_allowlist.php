<?php
require_once __DIR__.'/../../adapter_services/src/Http.php';
require_once __DIR__.'/../../adapter_services/src/Store.php';
require_once __DIR__.'/../../adapter_services/src/Jwt.php';
require_once __DIR__.'/../../adapter_services/src/Auth.php';
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
function check($ok) { if (!$ok) throw new RuntimeException('Check failed'); }
check(!adapterAccessAllowed($db,'thevis@herzstiftung.de'));
$db->exec('CREATE TABLE adapter_access_allowlist (email TEXT PRIMARY KEY, enabled INTEGER)');
$db->exec("INSERT INTO adapter_access_allowlist VALUES ('thevis@herzstiftung.de',1)");
check(adapterAccessAllowed($db,' THEVIS@herzstiftung.de '));
check(!adapterAccessAllowed($db,'other@herzstiftung.de'));
check(!adapterAccessAllowed($db,"' OR 1=1 --"));
$called=0;
$auth=new Dhs\Rest\Auth(new Dhs\Rest\Store($db),new Dhs\Rest\Jwt(str_repeat('x',64)),function() use (&$called) { $called++; return ['ok'=>true,'allowed'=>false]; });
$auth->eligible(['email'=>'thevis@herzstiftung.de','status'=>'kein Mitglied']);
check($called===0);
foreach (['blocked','inactive','gesperrt','deleted'] as $status) {
    try { $auth->eligible(['email'=>'thevis@herzstiftung.de','status'=>$status]); throw new RuntimeException('Blocked account allowed'); }
    catch (Dhs\Rest\ApiError $e) { check($e->status===403); }
}
$db->exec('UPDATE adapter_access_allowlist SET enabled=0');
check(!adapterAccessAllowed($db,'thevis@herzstiftung.de'));
try { $auth->eligible(['email'=>'thevis@herzstiftung.de','status'=>'Mitglied']); throw new RuntimeException('Revoked exception allowed'); }
catch (Dhs\Rest\ApiError $e) { check($e->status===403 && $called===1); }
echo "Access allowlist checks passed: normalization, missing schema, exact match, blocked users, membership bypass and revocation.\n";
