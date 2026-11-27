<?php
declare(strict_types=1);
// Keep AJAX responses JSON even when an include, PHP warning or fatal error occurs.
$ajaxAction=is_string($_GET['action']??null)?$_GET['action']:'';
$isShoppingAjax=in_array($ajaxAction,['start','step','reconcile_step','reconcile_status','recover_preview','recover_create','recover_status','recover_launch','cart_preview','cart_create','cart_status'],true);
if ($isShoppingAjax) {
    ini_set('display_errors','0');
    $requestId=bin2hex(random_bytes(8));
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Shopping-Request-ID: '.$requestId);
    $bufferLevel=ob_get_level();ob_start();
    $emergencyMemory=str_repeat('x',65536);
    $jsonFailure=static function(string $type,string $file,int $line) use($requestId,$bufferLevel): void {
        while(ob_get_level()>$bufferLevel) ob_end_clean();
        error_log('Shopping request '.$requestId.' failed: '.$type.' at '.basename($file).':'.$line);
        if (!headers_sent()) {http_response_code(500);header('Content-Type: application/json; charset=utf-8');}
        echo json_encode(['error'=>'PHP-Serverfehler im Prüfschritt. Referenz '.$requestId.'. Bitte zugehörigen Eintrag im PHP-Fehlerprotokoll prüfen.','request_id'=>$requestId]);
    };
    set_exception_handler(static function(Throwable $e) use($jsonFailure): void {$jsonFailure(get_class($e),$e->getFile(),$e->getLine());});
    register_shutdown_function(static function() use(&$emergencyMemory,$jsonFailure): void {
        $emergencyMemory=null;$last=error_get_last();
        if ($last && in_array($last['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true)) $jsonFailure('fatal '.$last['type'],$last['file'],$last['line']);
    });
}
require_once __DIR__ . '/config.php';
if ($isShoppingAjax && (!isLoggedIn() || !hasModule('bestellungen') || (($_SESSION['admin_role']??'')==='besteller'))) {
    http_response_code(isLoggedIn()?403:401);
    echo json_encode(['error'=>isLoggedIn()?'Keine Berechtigung für Bestellungen.':'Anmeldung abgelaufen. Bitte in einem zweiten Tab neu anmelden und anschließend fortsetzen.']);exit;
}
requireModule('bestellungen');
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/shopping_audit.php';
require_once __DIR__ . '/lib/shopping_audit_view.php';
require_once __DIR__ . '/lib/shopping_audit_job.php';
require_once __DIR__ . '/lib/shopping_recovery.php';
require_once __DIR__ . '/lib/shopping_recovery_view.php';
require_once __DIR__ . '/lib/shopping_reconcile.php';

header('Cache-Control: no-store');
$csrf=csrfToken();
$owner=hash('sha256',session_id());
$action=is_string($_GET['action']??null)?$_GET['action']:'';
if (in_array($action,['reconcile_step','reconcile_status'],true)) {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !is_string($_POST['csrf_token']??null) || !verifyCsrf()) {
        http_response_code(403);echo json_encode(['error'=>'Formular oder Anmeldung abgelaufen.']);exit;
    }
    session_write_close();
    try {
        $job=ShoppingAuditJob::open((string)($_POST['job']??''),$owner);
        if ($action==='reconcile_status') $result=$job->reconcileStatus();
        else {
            $db=getDb();ShoppingAuditJob::limitQueries($db);$db->exec('SET SESSION innodb_lock_wait_timeout=5');
            $result=$job->reconcileStep(static fn($record)=>shoppingReconcileRecord($db,$record));
        }
        echo json_encode($result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(503);error_log('Shopping reconcile request: '.get_class($e));
        echo json_encode(['error'=>'Abgleich konnte nicht fortgesetzt werden. Gespeicherten Stand prüfen oder Zeitraumprüfung neu starten.']);
    }
    exit;
}
if (in_array($action,['recover_preview','recover_create','recover_status','recover_launch','cart_preview','cart_create','cart_status'],true)) {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !is_string($_POST['csrf_token']??null) || !verifyCsrf()) {
        http_response_code(403); echo json_encode(['error'=>'Anmeldung oder Formular abgelaufen.']); exit;
    }
    $cartMode=str_starts_with($action,'cart_');
    if ($cartMode) $action='recover_'.substr($action,5);
    $actor=(string)($_SESSION['admin_user']??'admin');
    session_write_close();
    try {
        $job=ShoppingAuditJob::open((string)($_POST['job']??''),$owner);
        $state=$job->state();
        if (!$state['done'] || !isset($state['counts']['since'])) throw new RuntimeException('Bitte zuerst eine aktuelle Zeitraumprüfung abschließen.');
        $id=(int)($_POST['id']??0); $cached=$job->detail('session',$id);
        if (!$cached || $cached['state']!==($cartMode?'open':'missing_order')) throw new RuntimeException('Diese Bestellung wurde nicht als vollständig fehlend ermittelt.');
        $db=getDb(); ShoppingAuditJob::limitQueries($db); $db->exec('SET SESSION innodb_lock_wait_timeout=5');
        $service=new ShoppingRecovery($db);
        if ($action==='recover_status') {
            try { $existing=$service->existing($cached); }
            catch (PDOException $e) { if (($e->errorInfo[1]??0)!==1146) throw $e; $existing=null; }
            echo json_encode(['workflow'=>$existing?ShoppingRecovery::publicStatus($existing):null],JSON_THROW_ON_ERROR); exit;
        }
        $service->ensureSchema();
        $existing=$service->existing($cached);
        if ($action==='recover_launch') throw new RuntimeException('Übertragungen bitte im Bereich BC-Übertragung starten.');
        if ($existing) { echo json_encode(['workflow'=>ShoppingRecovery::publicStatus($existing)],JSON_THROW_ON_ERROR); exit; }
        $target='Keine Übertragung';
        if ($action==='recover_preview') {
            $db->exec('SET TRANSACTION READ ONLY'); $db->beginTransaction();
            $plan=$service->plan($cached,false,false,$cartMode); $db->rollBack();
            $at=time(); $proof=$job->id.':'.$id.':'.$at.':'.$plan['fingerprint'];
            echo json_encode(['preview'=>$plan['preview'],'target'=>$target,'fingerprint'=>$plan['fingerprint'],'at'=>$at,
                'proof'=>hash_hmac('sha256',$proof,$csrf)],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        } else {
            $fingerprint=(string)($_POST['fingerprint']??''); $at=(int)($_POST['at']??0);
            $proof=hash_hmac('sha256',$job->id.':'.$id.':'.$at.':'.$fingerprint,$csrf);
            if ($at<time()-600 || $at>time() || !hash_equals($proof,(string)($_POST['proof']??''))) throw new RuntimeException('Vorschau abgelaufen. Bitte erneut laden und prüfen.');
            $row=$cartMode?$service->createCart($cached,$fingerprint,$actor):$service->create($cached,$fingerprint,$actor);
            echo json_encode(['workflow'=>ShoppingRecovery::publicStatus($row)],JSON_THROW_ON_ERROR);
        }
    } catch (Throwable $ex) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        $diagnostic=$ex instanceof PDOException?ShoppingRecovery::databaseError($ex):get_class($ex).' code='.$ex->getCode();
        error_log('Shopping recovery request '.$requestId.' action='.$action.' source_id='.(int)($_POST['id']??0)
            .' failed: '.$diagnostic.' at '.basename($ex->getFile()).':'.$ex->getLine());
        http_response_code($ex instanceof PDOException?503:409);
        echo json_encode(['error'=>$ex instanceof PDOException?$diagnostic.' Referenz '.$requestId
            .'. Bitte Status prüfen; eine offene Transaktion wird zurückgerollt.':$ex->getMessage(),
            'request_id'=>$requestId],JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}
if (in_array($action,['start','step'],true)) {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !verifyCsrf()) {
        http_response_code(403); echo json_encode(['error'=>'Anmeldung oder Formular abgelaufen. Bitte Seite neu laden.']); exit;
    }
    session_write_close(); // Do not hold the login session lock during the database work.
    try {
        if ($action==='step') {
            $job=ShoppingAuditJob::open((string)($_POST['job']??''),$owner);
            $s=$job->state();
            if (!isset($s['counts']['since'])) throw new RuntimeException('Dieser alte Lauf hat keinen definierten Zeitraum. Bitte eine neue Prüfung starten.');
            if ($s['done']) { echo json_encode(['job'=>$job->id,'done'=>true]); exit; }
        }
        if ($action==='start') {
            $from=$_POST['from']??''; $to=$_POST['to']??'';
            if (!is_string($from) || !is_string($to)) throw new InvalidArgumentException('Ungültiger Zeitraum.');
            ShoppingAudit::dateRange($from,$to);
        }
        $db=getDb();
        ShoppingAuditJob::limitQueries($db);
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('SET TRANSACTION READ ONLY');
        $db->beginTransaction();
        if ($action==='start') {
            $counts=ShoppingAudit::recentCounts($db,$from,$to,($_POST['include_orphans']??'')==='1');
            $job=ShoppingAuditJob::create($owner,$counts); $s=$job->state();
        } else {
            $s=$job->advance(new ShoppingAudit($db));
        }
        $db->rollBack();
        echo json_encode(['job'=>$job->id,'done'=>$s['done'],'scanned'=>$s['scanned'],
            'total'=>(int)$s['counts']['sessions']+(int)($s['counts']['scan_items']??(isset($s['counts']['since'])?0:$s['counts']['items'])),
            'entities'=>$s['entities'],'phase'=>$s['phase']],JSON_THROW_ON_ERROR);
    } catch (Throwable $ex) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        error_log('Shopping batch failed: '.get_class($ex).' code='.$ex->getCode());
        http_response_code(503);
        $message=$ex instanceof PDOException ? 'Datenbankabfrage fehlgeschlagen oder Zeitlimit von 3 Sekunden überschritten. Der letzte abgeschlossene Schritt bleibt gespeichert.' : $ex->getMessage();
        echo json_encode(['error'=>$message],JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

// One exact source session uses the same assessment, private cache and repair actions.
if (isset($_GET['session'])) {
    try {
        if (!is_string($_GET['session'])) throw new InvalidArgumentException('Ungültige Session.');
        $db=getDb(); ShoppingAuditJob::limitQueries($db);
        $db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
        $record=(new ShoppingAudit($db))->session($_GET['session']);
        $db->rollBack();
        $job=ShoppingAuditJob::forSession($owner,$record);
        header('Location: shopping_abgleich.php?'.http_build_query(['job'=>$job->id,'kind'=>'session','id'=>$record['id']]));exit;
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        http_response_code(503);
        layoutStart('Prüfung & Reparatur','shopping_abgleich','bestellungen');
        echo '<div class="alert alert-danger">'.e($e instanceof PDOException?'Session konnte nicht geladen werden. Bitte erneut versuchen.':$e->getMessage()).'</div>';
        layoutEnd();exit;
    }
}

$q=mb_substr(trim(is_string($_GET['q']??null)?$_GET['q']:''),0,255);
$state=is_string($_GET['state']??null)?$_GET['state']:'';
if (!isset(ShoppingAudit::STATES[$state]) && $state!=='issues') $state='';
$page=max(1,(int)($_GET['page']??1));
$kind=($_GET['kind']??'')==='item'?'item':'session';
$detailId=max(0,(int)($_GET['id']??0));
$shoppingAuditJob=is_string($_GET['job']??null)?$_GET['job']:'';
$report=null; $detail=null; $failed=false; $pending=false; $error='';
try {
    if ($shoppingAuditJob!=='') {
        $job=ShoppingAuditJob::open($shoppingAuditJob,$owner);
        $s=$job->state(); $pending=!$s['done'];
        if ($pending && !isset($s['counts']['since'])) {
            $pending=false;
            throw new RuntimeException('Alter unbeschränkter Prüflauf. Bitte eine neue Zeitraumprüfung starten.');
        }
        if (!$pending) {
            $report=$job->report($q,$state,$page);
            if ($detailId) $detail=$job->detail($kind,$detailId);
        }
    }
} catch (Throwable $ex) {
    $failed=true; $error=$ex instanceof PDOException?'Ergebniscache konnte nicht gelesen werden.':$ex->getMessage();
    http_response_code(503);
}
layoutStart('Shopping → z2 Abgleich','shopping_abgleich','bestellungen');
shoppingAuditRender($report,$detail,['q'=>$q,'state'=>$state,'page'=>$page,'id'=>$detailId,'failed'=>$failed,'csrf'=>$csrf,
    'from'=>is_string($_GET['from']??null)?$_GET['from']:substr((string)($s['counts']['since']??''),0,10),
    'to'=>is_string($_GET['to']??null)?$_GET['to']:substr((string)($s['counts']['until']??''),0,10)]);
if ($report && !$pending && !$failed && isset($report['counts']['since'])) shoppingReconcileView($csrf,$shoppingAuditJob);
if ($detail && isset($job) && ($reconciled=$job->reconcileDetail($kind,$detailId))) {
    echo '<div class="alert alert-info"><strong>z2-/BC-Kontrolle:</strong> '.e($reconciled['message']).' <span class="small">'.e($reconciled['checked_at']).'</span></div>';
}
if ($detail && in_array($detail['state'],['missing_order','open'],true) && $detail['kind']==='session') shoppingRecoveryRender($detail,$shoppingAuditJob,$csrf);
if ($error!=='') echo '<div class="alert alert-danger">'.e($error).'</div>';
shoppingAuditProgress($csrf,$shoppingAuditJob,$pending,!$failed && $shoppingAuditJob==='' && (($_GET['run']??'')==='1' || ($_GET['new']??'')==='1'));
layoutEnd();
