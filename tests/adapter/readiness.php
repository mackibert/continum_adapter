<?php
declare(strict_types=1);
require __DIR__.'/fixtures.php';
require __DIR__.'/../../adapter_services/src/Readiness.php';
use Dhs\Rest\Readiness;
[$s]=fixture();
$result=Readiness::schema($s);
check($result['schema']===true,'both native migrations present');
check($result['business_tables']===false,'missing business tables reported independently');
check(!in_array('adapter_uploads',$result['missing_or_unreadable_tables'],true),'existing workflows readable');
$s->db->exec('DROP TABLE adapter_uploads');
$result=Readiness::schema($s);
check($result['schema']===false && in_array('adapter_uploads',$result['missing_or_unreadable_tables'],true),'missing upload migration blocks readiness');
foreach (Readiness::BUSINESS_TABLES as $table) {
    if (in_array($table,$result['missing_or_unreadable_tables'],true)) $s->db->exec("CREATE TABLE `$table` (id INTEGER PRIMARY KEY)");
}
$result=Readiness::schema($s);
check($result['business_tables']===true && $result['schema']===false,'business schema does not mask missing native migration');
echo "OK: $checks readiness checks\n";
