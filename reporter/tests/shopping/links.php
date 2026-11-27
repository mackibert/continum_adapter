<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/shopping_links.php';
class LinksDatabase extends PDO {
    public function __construct(){parent::__construct('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
    public function prepare(string $query,array $options=[]): PDOStatement|false{return parent::prepare(str_replace('BINARY ','',$query),$options);}
}
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
$db=new LinksDatabase();
$db->exec("CREATE TABLE shoppingsession(id INTEGER PRIMARY KEY,sessionid TEXT,ordernumber TEXT,email TEXT,timestamp TEXT);
CREATE TABLE shopping_item(id INTEGER PRIMARY KEY,session_identifier TEXT,item_id TEXT,amount INTEGER);
CREATE TABLE z2(id INTEGER PRIMARY KEY,identifikation TEXT,email TEXT,timestamp TEXT,medium TEXT,mediumcodierung TEXT,anzahlprivate INTEGER,betrag REAL);
INSERT INTO shoppingsession VALUES(1,'s1','42','fixture@example.invalid','2026-10-20 12:00:00'),(2,'s1','0','fixture@example.invalid','2026-10-10 12:00:00');
INSERT INTO shopping_item VALUES(1,'s1','A',2);
INSERT INTO z2 VALUES(1,'B2020-42','fixture@example.invalid','2026-10-10 12:00:00','A','A',2,3),(2,'MANUELL-1','fixture@example.invalid','2026-10-20 12:00:00','B','B',1,1);");
[$since,$until]=shoppingLinksRange('2026-10-14T12:00','2026-10-20T12:00');
$r=shoppingLinksPage($db,'sessions',$since,$until,$until,PHP_INT_MAX);
check(count($r['rows'])===1 && count($r['heads'])===2,'Selected sessions include complete history');
check(count($r['items'])===1 && count($r['linked'])===1,'Articles and cross-window orders loaded');
$r=shoppingLinksPage($db,'orders',$since,$until,$until,PHP_INT_MAX);
check(count($r['rows'])===1 && $r['rows'][0]['identifikation']==='MANUELL-1','Independent orders include unmatched orders');
for($id=3;$id<=105;$id++)$db->prepare('INSERT INTO shoppingsession VALUES(?,?,?,?,?)')->execute([$id,'s'.$id,'0','fixture@example.invalid','2026-10-20 12:00:00']);
$cursor=$until;$id=PHP_INT_MAX;$seen=[];$steps=0;
do {$r=shoppingLinksPage($db,'sessions',$since,$until,$cursor,$id);foreach($r['rows'] as $row)$seen[]=$row['id'];$cursor=$r['cursor_time'];$id=$r['cursor_id'];$steps++;}while(!$r['done'] && $steps<4);
check($r['done'] && count($seen)===104 && count(array_unique($seen))===104,'Cursor crosses equal timestamps without losses or duplicates');
check((int)$db->query('SELECT COUNT(*) FROM z2')->fetchColumn()===2,'Read-only view never creates orders');
echo "Session history, source items, cross-window matches, independent orders and pagination checks passed (isolated SQLite).\n";
