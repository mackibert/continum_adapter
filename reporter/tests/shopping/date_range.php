<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/shopping_audit.php';
require_once __DIR__.'/../../lib/shopping_audit_job.php';
function verify(bool $ok,string $label): void {if (!$ok) throw new RuntimeException($label);}
verify(ShoppingAudit::dateRange('','')===null,'Default keeps rolling 168 hours');
verify(ShoppingAudit::dateRange('2024-02-29','2024-02-29')===['2024-02-29 00:00:00','2024-02-29 23:59:59'],'Same day and leap day');
foreach ([['2026-02-29','2026-03-01'],['2026-10-20','2026-10-19'],['','2026-10-19'],['2026-10-19',''],['2026-1-1','2026-10-19'],['invalid','2026-10-19']] as [$from,$to]) {
    $failed=false;try {ShoppingAudit::dateRange($from,$to);} catch (InvalidArgumentException) {$failed=true;}
    verify($failed,'Invalid range rejected');
}
class RangeStatement extends PDOStatement {
    public function __construct(private RangeDatabase $db) {}
    public function execute(?array $params=null): bool {$this->db->bounds[]=$params;return true;}
    public function fetchColumn(int $column=0): mixed {return 0;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {return ['scanned'=>0,'max_id'=>0];}
}
class RangeDatabase extends PDO {
    public array $bounds=[];
    public function __construct() {}
    public function prepare(string $query,array $options=[]): PDOStatement|false {return new RangeStatement($this);}
    public function query(string $query,?int $fetchMode=null,mixed ...$args): PDOStatement|false {if (str_contains($query,'NOW()')) throw new RuntimeException('Custom range must not query NOW');return new RangeStatement($this);}
}
$db=new RangeDatabase();$counts=ShoppingAudit::recentCounts($db,'2026-09-01','2026-09-30');
verify($counts['scan_items']===0 && $counts['include_orphans']===false,'Default does not scan historical items');
verify(count($db->bounds)===3,'All counts scoped');
foreach ($db->bounds as $bounds) verify($bounds===['2026-09-01 00:00:00','2026-09-30 23:59:59'],'Consistent bound parameters');
$job=ShoppingAuditJob::create('range-test',$counts);
$state=ShoppingAuditJob::open($job->id,'range-test')->state();
verify($state['counts']['since']==='2026-09-01 00:00:00' && $state['cursor_time']==='2026-09-30 23:59:59','Range survives resume');
echo "Date validation, whole-day bounds, count parameters and cached range checks passed.\n";
