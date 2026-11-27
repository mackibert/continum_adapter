<?php
declare(strict_types=1);
namespace Dhs\Rest;

/** Read-only schema checks, with independent results for migrations and legacy tables. */
final class Readiness {
    public const NATIVE_TABLES = ['adapter_credentials','adapter_sessions','adapter_tokens','adapter_outbox','adapter_rate_limits','adapter_workflow_locks','adapter_order_receipts','adapter_uploads','adapter_submissions'];
    public const BUSINESS_TABLES = ['user','ba','lksk','mailer','z2','item','item_ap','shoppingsession','shopping_item','ordernumber','consultation','consultation_file','consultation_diagnose','consultation_medication'];
    public static function schema(Store $store): array {
        $missing=[]; $nonTransactional=[];
        foreach (array_merge(self::NATIVE_TABLES,self::BUSINESS_TABLES) as $table) {
            try {
                $store->one("SELECT * FROM `$table` LIMIT 0");
                if ($store->db->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql') {
                    $row=$store->one('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',[$table]);
                    if (strtolower((string)($row['ENGINE']??''))!=='innodb') $nonTransactional[]=$table;
                }
            } catch (\Throwable $error) { $missing[]=$table; }
        }
        return ['schema'=>!array_intersect(self::NATIVE_TABLES,$missing),
            'business_tables'=>!array_intersect(self::BUSINESS_TABLES,$missing),
            'transactional_tables'=>!$missing && !$nonTransactional,
            'missing_or_unreadable_tables'=>$missing,'non_transactional_tables'=>$nonTransactional];
    }
}
