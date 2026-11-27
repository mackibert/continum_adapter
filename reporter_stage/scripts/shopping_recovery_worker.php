<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
if (!isset($argv[1]) || !ctype_digit($argv[1]) || (int)$argv[1]<1) exit(2);
define('DHS_API_REQUEST',true);
require_once dirname(__DIR__).'/config.php';
require_once dirname(__DIR__).'/lib/shopping_audit.php';
require_once dirname(__DIR__).'/lib/shopping_recovery.php';
require_once dirname(__DIR__).'/lib/shopping_recovery_runtime.php';
try {
    $db=getDb(); $db->exec('SET SESSION innodb_lock_wait_timeout=5');
    $service=new ShoppingRecovery($db);
    $service->process((int)$argv[1],[ShoppingRecoveryRuntime::class,'sendBc']);
} catch (Throwable $e) {
    error_log('Shopping recovery worker failed: '.get_class($e).' code='.$e->getCode());
    exit(1);
}
