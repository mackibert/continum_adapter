<?php
declare(strict_types=1);
require_once __DIR__.'/config.php';
$json=($_GET['action']??'')==='page';
if ($json && (!isLoggedIn() || !hasModule('bestellungen'))) {http_response_code(401);header('Content-Type: application/json');echo json_encode(['error'=>'Anmeldung oder Berechtigung fehlt.']);exit;}
requireModule('bestellungen');
require_once __DIR__.'/lib/shopping_links.php';
header('Cache-Control: no-store');
if ($json) {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !verifyCsrf()) {http_response_code(403);echo json_encode(['error'=>'Formular abgelaufen.']);exit;}
    session_write_close();
    try {
        foreach (['from','to','side','cursor_time'] as $key) if (!is_string($_POST[$key]??null)) throw new InvalidArgumentException('Ungültige Anfrage.');
        [$since,$until]=shoppingLinksRange($_POST['from'],$_POST['to']);
        $cursor=$_POST['cursor_time']?:$until;
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$cursor)) throw new InvalidArgumentException('Ungültiger Cursor.');
        $id=isset($_POST['cursor_id'])?(int)$_POST['cursor_id']:PHP_INT_MAX;
        $db=getDb();
        if (stripos((string)$db->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB')!==false) $db->exec('SET SESSION max_statement_time=5');
        else $db->exec('SET SESSION MAX_EXECUTION_TIME=5000');
        echo json_encode(shoppingLinksPage($db,$_POST['side'],$since,$until,$cursor,$id),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        error_log('Shopping connections: '.get_class($e).' code='.$e->getCode());
        http_response_code(503);echo json_encode(['error'=>$e instanceof InvalidArgumentException?$e->getMessage():'Datenbankabfrage fehlgeschlagen oder Zeitlimit erreicht. Der geladene Stand bleibt erhalten; bitte fortsetzen.']);
    }
    exit;
}
require_once __DIR__.'/layout.php';
$now=new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin'));
layoutStart('Shopping ↔ z2 Verbindungen','shopping_verbindungen','bestellungen');
?>
<link rel="stylesheet" href="assets/shopping_links.css">
<div class="d-flex justify-content-between flex-wrap gap-2 mb-3"><div><h1 class="h4">Shopping ↔ z2 · Verbindungen</h1><p class="text-muted">Sessions und Artikel links · Zuordnung in der Mitte · z2-Bestellungen rechts</p></div><a href="shopping_abgleich.php" class="btn btn-outline-secondary align-self-start">Zum Prüf- und Reparaturlauf</a></div>
<form id="sl-form" class="d-flex gap-2 flex-wrap align-items-end mb-3">
<div><label class="form-label" for="sl-from">Von</label><input id="sl-from" type="datetime-local" class="form-control" required value="<?= e($now->modify('-6 days')->format('Y-m-d\TH:i')) ?>"></div>
<div><label class="form-label" for="sl-to">Bis</label><input id="sl-to" type="datetime-local" class="form-control" required value="<?= e($now->format('Y-m-d\TH:i')) ?>"></div>
<button class="btn btn-primary" id="sl-load">Zeitraum laden</button><button type="button" class="btn btn-outline-secondary" id="sl-pause">Pausieren</button><button type="button" class="btn btn-outline-primary" id="sl-resume" hidden>Fortsetzen</button>
</form>
<p class="small text-muted">Start: letzte sechs Tage. Zeitangaben in Datenbankzeit. Alle Sessions und alle z2-Bestellungen im Zeitraum werden unabhängig voneinander geladen, auch ohne Gegenstück. Passende z2-Bestellungen außerhalb des Zeitraums werden zusätzlich gekennzeichnet. Artikel ohne Session sind ohne eigenen Zeitstempel nicht zeitlich zuordenbar und werden hier nicht erfasst. Diese Ansicht verändert keine Bestellungen.</p>
<div class="alert alert-light border" id="sl-status" role="status" aria-live="polite"></div>
<div class="d-flex flex-wrap gap-3 mb-3 align-items-end"><div><label for="sl-search" class="form-label">E-Mail, Session oder Bestellnummer</label><input id="sl-search" class="form-control" type="search"></div><label><input type="checkbox" id="sl-gaps"> Nur Shopping-Sessions ohne z2-Verbindung</label><span class="small text-muted">Linien zeigen die Bestellnummern-Zuordnung, keinen Nachweis vollständiger Artikel oder Mengen.</span></div>
<div class="sl-scroll"><div class="sl-head"><h2>Shopping-Sessions <span id="sl-left-count"></span></h2><h2>Verbindung</h2><h2>z2-Bestellungen <span id="sl-right-count"></span></h2></div>
<div class="sl-board" id="sl-board"><div id="sl-left"></div><div id="sl-lines"><svg aria-label="Verbindungen zwischen Shopping und z2" role="img"></svg></div><div id="sl-right"></div></div></div>
<div class="sl-pages"><div><button id="sl-left-prev" class="btn btn-sm btn-outline-secondary">Zurück</button> <span id="sl-left-page"></span> <button id="sl-left-next" class="btn btn-sm btn-outline-secondary">Weiter</button></div><div><button id="sl-right-prev" class="btn btn-sm btn-outline-secondary">Zurück</button> <span id="sl-right-page"></span> <button id="sl-right-next" class="btn btn-sm btn-outline-secondary">Weiter</button></div></div>
<script>window.shoppingLinksConfig=<?= json_encode(['csrf'=>csrfToken()],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;</script>
<script src="assets/shopping_links.js"></script>
<?php layoutEnd(); ?>
