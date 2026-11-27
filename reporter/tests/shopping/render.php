<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Standalone synthetic previews, never connect to the configured application database.
define('DHS_API_REQUEST',true);
require_once __DIR__.'/../../config.php';
require_once __DIR__.'/../../layout.php';
require_once __DIR__.'/../../lib/shopping_audit_view.php';
require_once __DIR__.'/../../lib/shopping_recovery_view.php';
require_once __DIR__.'/../../lib/shopping_reconcile.php';
ob_start(); require __DIR__.'/audit.php'; ob_end_clean();
$_SESSION=['lang'=>'de','admin_role'=>'editor','admin_modules'=>['bestellungen']];
$testSession=sessionRow(); $testSession['lastname']='<script>alert("fixture")</script>';
$examples=[
    ShoppingAudit::assess([sessionRow(1)], [itemRow()], [orderRow()]),
    ShoppingAudit::assess([sessionRow(2,'missing',43)], [itemRow(2,'missing')], []),
    ShoppingAudit::assess([$testSession], [itemRow(),itemRow(2,'session-a','B')], [orderRow()]),
    ShoppingAudit::assess([], [itemRow(3,'orphan')], []),
];
$report=['counts'=>['sessions'=>3,'items'=>5,'z2'=>2], 'states'=>array_fill_keys(array_keys(ShoppingAudit::STATES),0),
    'sessions'=>3,'items'=>5,'covered'=>2,'matched'=>4,'rows'=>$examples,'notes'=>[], 'checked_at'=>'15.10.2026 12:00:00','entities'=>4];
foreach($examples as $r) $report['states'][$r['state']]++;
$dir=$argv[1]??sys_get_temp_dir().'/shopping-audit-preview';
if(!is_dir($dir)) mkdir($dir,0700,true);
foreach(['list','detail','empty','error','pending','recovery','bulk','reconcile','cart'] as $mode) {
    ob_start();
    layoutStart('Shopping-Abgleich · synthetische Testdaten','shopping_abgleich','bestellungen');
    $shown=$report;
    if ($mode==='bulk') {
        $GLOBALS['shoppingAuditJob']=str_repeat('a',32);
        $shown['counts']['since']='2026-10-13 12:00:00'; $shown['counts']['until']='2026-10-16 12:00:00';
        $shown['rows']=[$examples[1],ShoppingAudit::assess([sessionRow(3,'missing-two',44)],[itemRow(3,'missing-two')],[])];
        $shown['matched']=2;
    }
    shoppingAuditRender(in_array($mode,['empty','error','pending'],true)?null:$shown,$mode==='detail'?$examples[2]:null,
        ['csrf'=>'fixture-csrf','q'=>'','state'=>$mode==='bulk'?'missing_order':'','page'=>1,'id'=>$mode==='detail'?1:0,'failed'=>$mode==='error']);
    shoppingAuditProgress('fixture-csrf',$mode==='pending'?str_repeat('a',32):'',$mode==='pending');
    if ($mode==='cart') shoppingRecoveryRender(['id'=>2,'state'=>'open'],str_repeat('a',32),'fixture-csrf');
    if ($mode==='recovery') shoppingRecoveryRender(['id'=>2],str_repeat('a',32),'fixture-csrf');
    if ($mode==='reconcile') shoppingReconcileView('fixture-csrf',str_repeat('a',32));
    layoutEnd();
    $html=ob_get_clean();
    check(!str_contains($html,'<script>alert("fixture")</script>'),'XSS escaped');
    check(!str_contains($html,'DE00-TEST-PRIVATE-1234'),'IBAN masked');
    file_put_contents($dir.'/'.$mode.'.html',$html);
}
echo "Eight synthetic previews rendered; XSS and bank masking checks passed: $dir\n";
