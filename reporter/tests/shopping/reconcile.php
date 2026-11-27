<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/shopping_audit.php';
require_once __DIR__.'/../../lib/shopping_audit_job.php';
require_once __DIR__.'/../../lib/shopping_reconcile.php';
function env(string $key,string $default=''): string {return $default;}
$checks=0;
function verify(bool $ok,string $message): void {global $checks;$checks++;if(!$ok)throw new RuntimeException($message);}
function refuses(callable $f,string $message): void {try{$f();}catch(RuntimeException $e){verify(true,$message);return;}verify(false,$message);}
$a=['medium'=>'Ratgeber','mediumcodierung'=>'A','anzahlprivate'=>2,'betrag'=>7];
$b=['medium'=>'Broschüre','mediumcodierung'=>'B','anzahlprivate'=>1,'betrag'=>3];
verify(ShoppingRecovery::missingRows([$a,$b],[$a])===[$b],'Missing second article');
verify(count(ShoppingRecovery::missingRows([$a,$a],[$a]))===1,'Duplicate quantity matched once');
verify(ShoppingRecovery::missingRows([$a,$a],[$a,$a])===[],'No duplicate insertion');
refuses(fn()=>ShoppingRecovery::missingRows([$a],[$a,$a]),'Excess rows');
refuses(fn()=>ShoppingRecovery::missingRows([$a],[array_replace($a,['anzahlprivate'=>1])]),'Wrong quantity');
refuses(fn()=>ShoppingRecovery::missingRows([$a],[array_replace($a,['betrag'=>4])]),'Wrong amount');
refuses(fn()=>ShoppingRecovery::missingRows([$a],[array_replace($a,['mediumcodierung'=>'B'])]),'Conflicting article code');
$order=['id'=>10,'identifikation'=>'B2020-42',...$a];
verify(shoppingBcPresence([$order],fn()=>['value'=>[$order]])['status']==='found','Live BC row matches');
verify(shoppingBcPresence([$order],fn()=>['value'=>[]])['status']==='missing','Successful empty BC response means missing');
verify(shoppingBcPresence([$order],fn()=>[])['status']==='unknown','Missing value is not absence');
verify(shoppingBcPresence([$order],fn()=>['value'=>[],'@odata.nextLink'=>'next'])['status']==='unknown','Truncated response not absence');
verify(shoppingBcPresence([$order],fn()=>throw new RuntimeException('HTTP 401'))['status']==='unknown','Unauthorized not absent');
verify(shoppingBcPresence([$order],fn()=>['value'=>[array_replace($order,['id'=>'uuid'])]])['status']==='unknown','Unsupported BC keys not absent');
verify(shoppingBcPresence([$order],fn()=>['value'=>[array_replace($order,['anzahlprivate'=>1])]])['status']==='review','BC quantity mismatch');
verify(shoppingBcPresence([$order],fn()=>['value'=>[array_replace($order,['betrag'=>99])]])['status']==='review','BC amount mismatch');
verify(shoppingBcPresence([$order],fn()=>['value'=>[$order,array_replace($order,['id'=>11])]])['status']==='review','Unexpected BC row');

// SQLite exercises the repair SQL and atomic rollback. MySQL lock syntax is adapted;
// this does NOT establish actual MariaDB locking/concurrency behavior.
final class RepairDatabase extends PDO {
    public function __construct(){parent::__construct('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$this->sqliteCreateFunction('NOW',fn()=>date('Y-m-d H:i:s'));$this->sqliteCreateFunction('CONCAT',fn(...$parts)=>implode('',$parts));}
    private function adapt(string $sql): string {
        if(str_contains($sql,'information_schema.TABLES'))return "SELECT 'shoppingsession' TABLE_NAME,'InnoDB' ENGINE UNION SELECT 'shopping_item','InnoDB' UNION SELECT 'z2','InnoDB'";
        if(str_contains($sql,'SELECT DATABASE()'))return "SELECT 'isolated-repair-test'";
        if(str_contains($sql,'GET_LOCK(') || str_contains($sql,'RELEASE_LOCK('))return 'SELECT 1 WHERE ? IS NOT NULL';
        return str_replace([' FOR UPDATE','BINARY '],['',''],$sql);
    }
    public function prepare(string $query,array $options=[]): PDOStatement|false{return parent::prepare($this->adapt($query),$options);}
    public function query(string $query,?int $fetchMode=null,mixed ...$args): PDOStatement|false{return parent::query($this->adapt($query));}
    public function exec(string $statement): int|false {return str_starts_with($statement,'SET TRANSACTION')?0:parent::exec($statement);}
}
$db=new RepairDatabase();
$db->exec("CREATE TABLE shoppingsession(id INTEGER PRIMARY KEY,sessionid TEXT,ordernumber INTEGER,timestamp TEXT,firstname TEXT,lastname TEXT,email TEXT,street TEXT,streetno TEXT,zipcode TEXT,city TEXT,country TEXT,paymentmode TEXT);
INSERT INTO shoppingsession VALUES(1,'session-1',42,'2026-10-20 12:00:00','Erika','Muster','erika@example.invalid','Teststraße','1','12345','Test','DE','vorkasse');
CREATE TABLE shopping_item(id INTEGER PRIMARY KEY,session_identifier TEXT,item_id TEXT,amount INTEGER,price REAL);
INSERT INTO shopping_item VALUES(1,'session-1','A',2,3.5),(2,'session-1','B',1,3);
CREATE TABLE item(id INTEGER,item_id TEXT,name TEXT);
INSERT INTO item VALUES(1,'A','Ratgeber'),(2,'B','Broschüre');
CREATE TABLE item_ap(id INTEGER,item_id TEXT,name TEXT);");
$fields=explode(' ','identifikation medium mediumcodierung anrede titel vorname nachname adresszusatz firmaprivat strasse plz ort land street_alt plz_alt ort_alt land_alt email zahlungsmethode konto kontoinhaber bank blz mnr weitere_bestellungen bearbeitet institution');
$db->exec('CREATE TABLE z2(id INTEGER PRIMARY KEY AUTOINCREMENT,timestamp TEXT,betrag REAL,anzahlprivate INTEGER,'.implode(',',array_map(fn($f)=>$f.' TEXT',$fields)).')');
$service=new ShoppingRecovery($db);$record=['kind'=>'session','state'=>'missing_order','sid'=>'session-1','numbers'=>['42']];
$result=$service->repairMissing($record);verify($result['created']===2,'Whole missing order reconstructed');
verify($service->repairMissing($record)['created']===0,'Replay creates no rows');
$db->exec("DELETE FROM z2 WHERE mediumcodierung='B'");
$record['state']='positions';verify($service->repairMissing($record)['created']===1,'Partial order repaired');
$db->exec("UPDATE z2 SET anzahlprivate=1 WHERE mediumcodierung='A'");
refuses(fn()=>$service->repairMissing($record),'Quantity mismatch blocks repair');
verify((int)$db->query('SELECT COUNT(*) FROM z2')->fetchColumn()===2,'No extra rows on mismatch');
$db->exec('DELETE FROM z2');
$db->exec("CREATE TRIGGER fail_second BEFORE INSERT ON z2 WHEN NEW.mediumcodierung='B' BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
refuses(fn()=>$service->repairMissing($record),'Second row failure');
verify((int)$db->query('SELECT COUNT(*) FROM z2')->fetchColumn()===0,'Whole transaction rolled back');
$db->exec('DROP TRIGGER fail_second');
$record['state']='open';refuses(fn()=>$service->repairMissing($record),'Open basket not converted');

// Explicit, reviewed open-cart preview is separate from automatic repair.
$db->exec('UPDATE shoppingsession SET ordernumber=NULL');
$open=array_replace($record,['state'=>'open','numbers'=>[]]);
$plan=$service->plan($open,false,false,true);
verify(count($plan['rows'])===2 && $plan['preview']['identifikation']==='V2020-NEU','Open cart preview resolves all positions without allocating');
verify($db->query('SELECT ordernumber FROM shoppingsession')->fetchColumn()===null,'Preview does not reserve a number');
refuses(fn()=>$service->plan($open),'Normal recovery refuses open cart');
$db->exec("UPDATE shoppingsession SET email='invalid'");
refuses(fn()=>$service->plan($open,false,false,true),'Open cart requires valid recipient');
$db->exec("UPDATE shoppingsession SET email='erika@example.invalid',ordernumber=42");
refuses(fn()=>$service->plan($open,false,false,true),'Number allocated since preview blocks open cart conversion');

// Actual batch queries through both phases: dated sessions and all undated orphans.
$db->exec("ALTER TABLE shoppingsession ADD COLUMN status TEXT DEFAULT 'completed'");
$record['state']='missing_order';$service->repairMissing($record);
$direct=(new ShoppingAudit($db))->session('session-1');
verify($direct['sid']==='session-1' && count($direct['items'])===2,'Direct session uses complete source group');
for($id=3;$id<=104;$id++)$db->prepare('INSERT INTO shopping_item VALUES(?,?,?,?,?)')->execute([$id,'orphan-'.$id,'A',1,0]);
$auditJob=ShoppingAuditJob::create('audit-reconcile-test',['since'=>'2026-10-13 00:00:00','until'=>'2026-10-20 23:59:59','sessions'=>1,'items'=>2,'z2'=>2,'max_session'=>PHP_INT_MAX-1,'max_item'=>104,'scan_items'=>104,'orphan_items'=>0,'count_orphans_during_scan'=>true]);
$steps=0;
do {$auditState=$auditJob->advance(new ShoppingAudit($db));$steps++;} while(!$auditState['done'] && $steps<10);
verify($auditState['done'] && $auditState['coverage'],'Both source phases complete');
verify($auditState['items']===104 && $auditState['counts']['orphan_items']===102,'Every orphan and linked item counted');
verify($auditState['states']['orphan']===102 && $auditState['states']['ok']===1,'Orphans stay review cases; repaired order matches');

// A normal seven-day run finishes after the session phase despite a large historic item table.
$shortJob=ShoppingAuditJob::create('short-audit-test',['since'=>'2026-10-13 00:00:00','until'=>'2026-10-20 23:59:59','sessions'=>1,'items'=>2,'z2'=>2,'max_session'=>PHP_INT_MAX-1,'max_item'=>0,'scan_items'=>0,'include_orphans'=>false]);
$shortState=$shortJob->advance(new ShoppingAudit($db));
verify($shortState['done'] && $shortState['items']===2 && $shortState['coverage'],'Default ends without scanning 102 historical orphans');

// All groups, not only the currently visible page, and durable resume.
$job=ShoppingAuditJob::create('reconcile-test',['since'=>'2026-10-13 00:00:00','until'=>'2026-10-20 00:00:00','sessions'=>60,'items'=>60,'z2'=>0,'max_session'=>60,'max_item'=>0]);
$commit=new ReflectionMethod($job,'commit');$state=$job->state();$state['done']=true;
$rows=[];for($id=1;$id<=60;$id++)$rows[]=['record'=>['id'=>$id,'kind'=>'session','sid'=>'session-'.$id,'state'=>'missing_order'],'search'=>''];
$commit->invoke($job,$state,$rows);$calls=0;
$process=function($r)use(&$calls){$calls++;return ['status'=>'found','created'=>1,'message'=>'synthetic'];};
for($i=0;$i<60;$i++)$job->reconcileStep($process);
$job=ShoppingAuditJob::open($job->id,'reconcile-test');$status=$job->reconcileStep($process);
verify($status['done'] && $status['processed']===60 && $calls===60,'Every group processed exactly once');
verify(count($status['results'])===50 && $job->reconcileDetail('session',1)!==null,'Old results still available in detail');
$job->reconcileStep($process);verify($calls===60,'Completed run does not replay');
echo "$checks reconciliation checks passed; synthetic DB/BC only. MySQL locks and live BC not tested.\n";
