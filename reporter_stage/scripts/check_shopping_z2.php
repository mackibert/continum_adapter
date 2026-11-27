<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DHS_API_REQUEST', true);
require_once dirname(__DIR__).'/config.php';
require_once dirname(__DIR__).'/lib/shopping_audit.php';
try {
    $db = getDb();
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->exec('SET TRANSACTION READ ONLY');
    $db->beginTransaction();
    $expected = $db->query('SELECT (SELECT COUNT(*) FROM shoppingsession) AS heads, (SELECT COUNT(*) FROM shopping_item) AS items')->fetch();
    $audit = new ShoppingAudit($db);
    $report = ['complete'=>false, 'checked_at'=>date(DATE_ATOM), 'heads_checked'=>0, 'items_checked'=>0,
        'items_with_evidence'=>0, 'states'=>array_fill_keys(array_keys(ShoppingAudit::STATES),0), 'notes'=>$audit->notes];
    foreach ($audit->records() as $r) {
        $report['heads_checked'] += count($r['sessions']);
        $report['items_checked'] += count($r['items']);
        $report['items_with_evidence'] += $r['covered'];
        $report['states'][$r['state']]++;
    }
    if ($report['heads_checked'] !== (int)$expected['heads'] || $report['items_checked'] !== (int)$expected['items']) {
        throw new RuntimeException('Incomplete source coverage');
    }
    $db->rollBack();
    $report['complete'] = true;
    $report['items_without_evidence'] = $report['items_checked'] - $report['items_with_evidence'];
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $ex) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'Prüfung fehlgeschlagen; kein Vollständigkeitsnachweis. Fehlerklasse: '.get_class($ex).', Code: '.$ex->getCode().PHP_EOL);
    exit(1);
}
