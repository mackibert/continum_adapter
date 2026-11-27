<?php
require_once __DIR__ . '/config.php';
requireModule('bestellungen');
require_once __DIR__.'/lib/order_transfer_status.php';

const OS_TABLE    = 'z2';
const OS_STATUS   = 'orderstatus';
const OS_PER_PAGE = 100;

// ── Helper: Datumsparsing / Defaults ────────────────────────────────────────
function osParseDate(string $s, string $fallback): string
{
    $s = trim($s);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : $fallback;
}

function osFmtDate(?string $v): string
{
    if ($v === null || $v === '' || str_starts_with($v, '0000')) return '—';
    $ts = strtotime($v);
    return $ts ? date('d.m.Y H:i', $ts) : e($v);
}

function osHasColumn(PDO $db, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    try {
        $st = $db->prepare("SHOW COLUMNS FROM `{$table}` LIKE :c");
        $st->execute([':c' => $column]);
        return $cache[$key] = ($st->fetch() !== false);
    } catch (Throwable $e) {
        return $cache[$key] = false;
    }
}

function osPrettyJson(string $raw): string
{
    $decoded = json_decode($raw, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        return (string)json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return $raw; // kein gültiges JSON → roh anzeigen
}

function osFetchRows(PDO $db, string $fromTs, string $toTs, string $q, int $offset, ?int $limit, bool $withDetails = false): array
{
    $params = [':from' => $fromTs, ':to' => $toTs];
    $search = '';
    if ($q !== '') {
        $search = ($_GET['exact']??'')==='1' ? ' AND z.identifikation = :q ' : ' AND z.identifikation LIKE :q ';
        $params[':q'] = ($_GET['exact']??'')==='1' ? $q : '%'.$q.'%';
    }

    $calc   = $limit !== null ? 'SQL_CALC_FOUND_ROWS' : '';
    $limitSql = $limit !== null ? ('LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset) : '';

    if (($_GET['exact']??'')==='1' && $q!=='') { $fromTs='1970-01-01 00:00:00';$toTs='9999-12-31 23:59:59';$params[':from']=$fromTs;$params[':to']=$toTs; }

    // 1) Identifikationen + Bestelldatum (gruppiert) im Zeitraum
    $sql = "SELECT {$calc}
                z.identifikation,
                MIN(z.`timestamp`) AS order_date
            FROM `" . OS_TABLE . "` z
            WHERE z.`timestamp` BETWEEN :from AND :to
              AND z.identifikation IS NOT NULL AND z.identifikation <> ''
              {$search}
            GROUP BY z.identifikation
            ORDER BY order_date DESC
            {$limitSql}";
    $st = $db->prepare($sql);
    $st->execute($params);
    $groups = $st->fetchAll(PDO::FETCH_ASSOC);

    $total = $limit !== null ? (int)$db->query("SELECT FOUND_ROWS()")->fetchColumn() : count($groups);

    if (empty($groups)) return ['rows' => [], 'total' => $total];

    $idfs=array_column($groups,'identifikation');
    $ph=implode(',',array_fill(0,count($idfs),'?'));
    $statusByIdf=orderTransferStates($db,$idfs);

    // 3) Letzter orderstatus-Eintrag je Identifikation (BC-Antwort/Fehler) — nur für die
    //    paginierte Anzeige (nicht für CSV). Verknüpfung über order_id (zuverlässig),
    //    jüngster Eintrag via MAX(id). response_body/error_message gekappt.
    $latestByIdf = [];
    if ($withDetails) {
        // request_body nur einbeziehen, wenn die Spalte existiert (von order.php angelegt).
        $hasReq    = osHasColumn($db, OS_STATUS, 'request_body');
        $reqSelect = $hasReq ? "LEFT(os.request_body, 20000) AS request_body," : "NULL AS request_body,";
        $lst = $db->prepare(
            "SELECT t.identifikation, os.http_code, os.status,
                    {$reqSelect}
                    LEFT(os.response_body, 20000) AS response_body,
                    LEFT(os.error_message, 4000)  AS error_message
             FROM (
                    SELECT z.identifikation AS identifikation, MAX(os2.id) AS max_id
                    FROM `" . OS_TABLE . "` z
                    INNER JOIN `" . OS_STATUS . "` os2 ON os2.order_id = z.id
                    WHERE z.identifikation IN ({$ph})
                    GROUP BY z.identifikation
                  ) t
             INNER JOIN `" . OS_STATUS . "` os ON os.id = t.max_id"
        );
        $lst->execute($idfs);
        foreach ($lst->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $latestByIdf[$r['identifikation']] = $r;
        }
    }

    $rows = [];
    foreach ($groups as $g) {
        $idf    = $g['identifikation'];
        $stat   = $statusByIdf[$idf] ?? ['is_sent' => 0, 'error_count' => 0, 'itemid_count' => 0, 'aborted_count' => 0, 'transmit_date' => null];
        $latest = $latestByIdf[$idf] ?? null;
        $rows[] = [
            'identifikation' => $idf,
            'order_date'     => $g['order_date'],
            'transmit_date'  => $stat['transmit_date'] ?? null,
            'status'         => $stat['status'] ?? 'unknown',
            'transfer'       => $stat,
            'http_code'      => $latest['http_code'] ?? null,
            'request_body'   => $latest['request_body'] ?? null,
            'response_body'  => $latest['response_body'] ?? null,
            'error_message'  => $latest['error_message'] ?? null,
        ];
    }
    return ['rows' => $rows, 'total' => $total];
}

// ── Eingaben ─────────────────────────────────────────────────────────────────
$from = osParseDate((string)($_GET['from'] ?? ''), date('Y-m-d', strtotime('-7 days')));
$to   = osParseDate((string)($_GET['to']   ?? ''), date('Y-m-d'));
if ($from > $to) { [$from, $to] = [$to, $from]; }
$fromTs = $from . ' 00:00:00';
$toTs   = $to   . ' 23:59:59';
$q      = trim((string)($_GET['q'] ?? ''));
$page   = max(1, (int)($_GET['page'] ?? 1));

// ── CSV-Export ─────────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'csv') {
    $db   = getDb();
    $data = osFetchRows($db, $fromTs, $toTs, $q, 0, 100000); // Sicherheits-Cap
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="orderstatus_' . $from . '_bis_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, "\xEF\xBB\xBF"); // UTF-8 BOM für Excel
    fputcsv($out, ['Identifikation', 'Datum der Bestellung', 'Datum der Übermittlung', 'Status'], ';');
    foreach ($data['rows'] as $r) {
        fputcsv($out, [
            $r['identifikation'],
            $r['order_date'] ? date('d.m.Y H:i', strtotime($r['order_date'])) : '',
            $r['transmit_date'] ? date('d.m.Y H:i', strtotime($r['transmit_date'])) : '',
            $r['status'],
        ], ';');
    }
    fclose($out);
    exit;
}

// The only interactive transfer endpoint. The browser processes selection sequentially.
if (($_GET['action']??'')==='force_sync') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isAdmin() || $_SERVER['REQUEST_METHOD']!=='POST' || !verifyCsrf()) {
        http_response_code(403);echo json_encode(['error'=>'Keine Berechtigung oder Formular abgelaufen.']);exit;
    }
    session_write_close();
    try {
        $ids=$_POST['identifikations']??[];
        if (!is_array($ids) || count($ids)!==1 || !is_string(reset($ids))) throw new RuntimeException('Bitte genau eine Bestellung je Verarbeitungsschritt übergeben.');
        require_once __DIR__.'/lib/order_transfer.php';
        @set_time_limit(330);
        echo json_encode(orderTransferExecute(getDb(),reset($ids)),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        error_log('Order transfer failed: '.get_class($e).' code='.$e->getCode());
        http_response_code(409);echo json_encode(['error'=>$e instanceof PDOException?'Datenbankprüfung fehlgeschlagen. Verlauf prüfen.':$e->getMessage()]);
    }
    exit;
}

// ── Daten für die Seite laden ─────────────────────────────────────────────────
require_once __DIR__ . '/layout.php';

$error = null;
$rows  = [];
$total = 0;
$totalPages = 1;
try {
    $db   = getDb();
    $data = osFetchRows($db, $fromTs, $toTs, $q, ($page - 1) * OS_PER_PAGE, OS_PER_PAGE, true);
    $rows = $data['rows'];
    $total = $data['total'];
    $totalPages = max(1, (int)ceil($total / OS_PER_PAGE));
    $page = min($page, $totalPages);
} catch (Throwable $e) {
    $error = 'Datenbankfehler: ' . $e->getMessage();
}

layoutStart('BC-Übertragung', 'orderstatus', 'bestellungen');

// URL-Builder für Pagination (Filter beibehalten)
$baseQ    = http_build_query(['from' => $from, 'to' => $to, 'q' => $q, 'exact' => ($_GET['exact']??'')==='1'?'1':'']);
$osIsAdmin = isAdmin();
$osCsrf    = csrfToken();
$colCount  = $osIsAdmin ? 5 : 4;
?>
<style>
.os-filter {
    background: #fff; border: 1px solid #e5e7eb; border-radius: 10px;
    padding: 14px 16px; margin-bottom: 1rem;
}
.os-filter label { font-size: .72rem; color: #64748b; font-weight: 600; margin-bottom: 2px; }
.os-table { font-size: .82rem; }
.os-table th { white-space: nowrap; font-size: .72rem; text-transform: uppercase; letter-spacing: .03em; color: #64748b; }
.os-table td.idf { font-family: ui-monospace, monospace; font-size: .78rem; }
.os-empty { color: #94a3b8; font-style: italic; }
.os-toggle { color:#64748b; line-height:1; }
.os-toggle .bi { transition: transform .15s; }
.os-toggle[aria-expanded="true"] .bi { transform: rotate(90deg); }
.os-detail-cell { background:#f8fafc; }
.os-detail-cell.err { background:#fff5f5; }
.os-json {
    margin:0; padding:10px 12px; font-family: ui-monospace,monospace; font-size:.72rem;
    line-height:1.45; white-space:pre-wrap; word-break:break-word; max-height:340px; overflow:auto;
    background:#0d1117; color:#c9d1d9; border-radius:6px;
}
.os-err-msg { color:#b91c1c; font-weight:600; }
.os-detail-label { font-size:.68rem; text-transform:uppercase; letter-spacing:.04em; color:#64748b; font-weight:700; padding:0 2px 3px; }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h5 class="mb-0"><i class="bi bi-list-check me-2"></i>BC-Übertragung</h5>
    <span class="text-muted"><?= number_format($total, 0, ',', '.') ?> Bestellungen im Zeitraum</span>
</div>

<form method="get" action="orderstatus.php" class="os-filter">
    <div class="row g-3 align-items-end">
        <div class="col-auto">
            <label for="from" class="d-block">Von (Bestelldatum)</label>
            <input type="date" id="from" name="from" value="<?= e($from) ?>" class="form-control form-control-sm">
        </div>
        <div class="col-auto">
            <label for="to" class="d-block">Bis (Bestelldatum)</label>
            <input type="date" id="to" name="to" value="<?= e($to) ?>" class="form-control form-control-sm">
        </div>
        <div class="col-auto">
            <label for="q" class="d-block">Identifikation (optional)</label>
            <input type="text" id="q" name="q" value="<?= e($q) ?>" placeholder="enthält…" class="form-control form-control-sm" style="min-width:200px;">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Filtern</button>
        </div>
        <div class="col-auto ms-auto d-flex gap-2">
            <?php if ($osIsAdmin): ?>
            <button type="button" id="os-force-btn" class="btn btn-sm btn-danger" disabled
                    title="Markierte Zeilen erneut an Business Central übertragen — unabhängig vom aktuellen Status">
                <i class="bi bi-arrow-repeat me-1"></i>Erneut übertragen (<span id="os-sel-count">0</span>)
            </button>
            <?php endif; ?>
            <a href="orderstatus.php?action=csv&<?= e($baseQ) ?>" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-download me-1"></i>CSV-Export
            </a>
        </div>
    </div>
</form>

<?php if ($error !== null): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-triangle-fill"></i><?= e($error) ?>
    </div>
<?php else: ?>
<div class="table-responsive">
    <table class="table table-sm table-hover align-middle os-table">
        <thead>
            <tr>
                <?php if ($osIsAdmin): ?>
                <th style="width:32px;"><input type="checkbox" id="os-check-all" class="form-check-input" title="Alle auf dieser Seite auswählen"></th>
                <?php endif; ?>
                <th>Identifikation</th>
                <th>Datum der Bestellung</th>
                <th>Datum der Übermittlung</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($rows)): ?>
                <tr><td colspan="<?= $colCount ?>" class="text-center py-4 os-empty">Keine Bestellungen im gewählten Zeitraum.</td></tr>
            <?php else: foreach ($rows as $i => $r):
                $req     = trim((string)($r['request_body'] ?? ''));
                $resp    = trim((string)($r['response_body'] ?? ''));
                $errMsg  = trim((string)($r['error_message'] ?? ''));
                $http    = $r['http_code'] !== null ? (int)$r['http_code'] : null;
                $isError = (stripos((string)$r['status'], 'error') === 0)
                         || ($http !== null && $http >= 400)
                         || $errMsg !== '';
                $hasReq    = $req !== '';
                $hasResp   = $resp !== '';
                $hasDetail = $hasReq || $hasResp;
                $collId    = 'osd-' . $i;

                // Detail-Body (Request + Antwort) einmal bauen, in beiden Zweigen genutzt
                ob_start();
                if ($hasReq): ?>
                    <div class="os-detail-label"><i class="bi bi-box-arrow-up-right me-1"></i>Request an BC</div>
                    <pre class="os-json"><?= e(osPrettyJson($req)) ?></pre>
                <?php endif;
                if ($hasResp): ?>
                    <div class="os-detail-label <?= $hasReq ? 'mt-2' : '' ?>"><i class="bi bi-box-arrow-in-down-left me-1"></i>Antwort von BC</div>
                    <pre class="os-json"><?= e(osPrettyJson($resp)) ?></pre>
                <?php endif;
                $detailBody = ob_get_clean();
            ?>
                <tr>
                    <?php if ($osIsAdmin): ?>
                    <td><input type="checkbox" class="form-check-input os-row-check" value="<?= e((string)$r['identifikation']) ?>"></td>
                    <?php endif; ?>
                    <td class="idf">
                        <?php if (!$isError && $hasDetail): ?>
                        <button class="btn btn-sm btn-link p-0 me-1 os-toggle" type="button"
                                data-bs-toggle="collapse" data-bs-target="#<?= $collId ?>"
                                aria-expanded="false" title="Request &amp; Antwort anzeigen"><i class="bi bi-chevron-right"></i></button>
                        <?php endif; ?>
                        <a href="bestellungen.php?q=<?= urlencode((string)$r['identifikation']) ?>" class="text-decoration-none">
                            <?= e((string)$r['identifikation']) ?>
                        </a>
                    </td>
                    <td><?= osFmtDate($r['order_date']) ?></td>
                    <td><?= osFmtDate($r['transmit_date']) ?></td>
                    <td><?= orderTransferBadge($r['transfer']) ?></td>
                </tr>
                <?php if ($isError): ?>
                <!-- Fehlerfall: direkt sichtbare zweite Zeile in rot, inkl. Request & Antwort -->
                <tr>
                    <td colspan="<?= $colCount ?>" class="os-detail-cell err py-2">
                        <div class="os-err-msg">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>
                            <?php if ($http !== null): ?>HTTP <?= $http ?> — <?php endif; ?>
                            <?= e($errMsg !== '' ? $errMsg : 'Übertragung fehlgeschlagen') ?>
                        </div>
                        <?php if ($detailBody !== ''): ?>
                        <div class="mt-2"><?= $detailBody ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php elseif ($hasDetail): ?>
                <!-- Erfolg: aufklappbare zweite Zeile mit Request & strukturierter BC-Antwort -->
                <tr>
                    <td colspan="<?= $colCount ?>" class="p-0 border-0">
                        <div class="collapse os-detail-cell" id="<?= $collId ?>"><?= $detailBody ?></div>
                    </td>
                </tr>
                <?php endif; ?>
            <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php if ($totalPages > 1): ?>
<nav class="d-flex justify-content-center mt-3">
    <ul class="pagination pagination-sm mb-0">
        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="orderstatus.php?<?= e($baseQ) ?>&page=<?= $page - 1 ?>">&laquo;</a>
        </li>
        <li class="page-item disabled"><span class="page-link">Seite <?= $page ?> / <?= $totalPages ?></span></li>
        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
            <a class="page-link" href="orderstatus.php?<?= e($baseQ) ?>&page=<?= $page + 1 ?>">&raquo;</a>
        </li>
    </ul>
</nav>
<?php endif; ?>
<?php endif; ?>

<?php if ($osIsAdmin): ?>
<!-- Force-Sync: Ergebnis-Overlay -->
<div class="modal fade" id="forceSyncModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title" style="font-size:1rem;"><i class="bi bi-arrow-repeat me-2"></i>BC-Übertragung</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
            </div>
            <div class="modal-body">
                <div id="fs-status" class="mb-2"></div>
                <pre id="fs-output" class="mb-0 p-2 rounded" style="font-size:.72rem;background:#0d1117;color:#c9d1d9;max-height:380px;overflow:auto;white-space:pre-wrap;word-break:break-all;display:none;"></pre>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Schließen</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var CSRF     = <?= json_encode($osCsrf) ?>;
    var checkAll = document.getElementById('os-check-all');
    var rowChecks= function(){ return Array.prototype.slice.call(document.querySelectorAll('.os-row-check')); };
    var btn      = document.getElementById('os-force-btn');
    var countEl  = document.getElementById('os-sel-count');
    var modalEl  = document.getElementById('forceSyncModal');
    if (!btn || !modalEl) return;

    function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}

    function selected(){ return rowChecks().filter(function(c){return c.checked;}).map(function(c){return c.value;}); }

    function refresh(){
        var n = selected().length;
        countEl.textContent = n;
        btn.disabled = (n === 0);
        if (checkAll) {
            var all = rowChecks();
            checkAll.checked = all.length > 0 && n === all.length;
            checkAll.indeterminate = n > 0 && n < all.length;
        }
    }

    if (checkAll) {
        checkAll.addEventListener('change', function(){
            rowChecks().forEach(function(c){ c.checked = checkAll.checked; });
            refresh();
        });
    }
    rowChecks().forEach(function(c){ c.addEventListener('change', refresh); });

    let busy=false;
    btn.addEventListener('click', async function(){
        if (busy) return;
        const idfs=selected();
        if (!idfs.length || !confirm(idfs.length+' Bestellungen erneut an BC übertragen? Auch bereits bestätigte Positionen werden erneut gesendet.')) return;
        busy=true;btn.disabled=true;rowChecks().forEach(c=>c.disabled=true);if(checkAll)checkAll.disabled=true;
        const statusBox=document.getElementById('fs-status'),outBox=document.getElementById('fs-output');
        outBox.style.display='';outBox.textContent='';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        let completed=0;
        try {
            for (const ident of idfs) {
                statusBox.textContent=(completed+1)+'/'+idfs.length+' wird übertragen: '+ident;
                const fd=new FormData();fd.append('csrf_token',CSRF);fd.append('identifikations[]',ident);
                const response=await fetch('orderstatus.php?action=force_sync',{method:'POST',body:fd});
                let data;try { data=await response.json(); } catch { throw new Error('Antwort unklar (HTTP '+response.status+'). Verlauf prüfen.'); }
                if (!response.ok || !data.ok) throw new Error(data.error||data.output||'Ergebnis unklar.');
                completed++;outBox.textContent+=ident+': '+data.output+'\n';
                rowChecks().filter(c=>c.value===ident).forEach(c=>c.checked=false);
            }
            statusBox.textContent=completed+' Bestellungen bestätigt. Liste zur Aktualisierung neu laden.';
        } catch(error) { statusBox.textContent='Gestoppt nach '+completed+' Bestellungen: '+error.message+' Offene Auswahl bleibt erhalten.'; }
        finally {busy=false;rowChecks().forEach(c=>c.disabled=false);if(checkAll)checkAll.disabled=false;refresh();}
    });
    window.addEventListener('beforeunload',event=>{if(busy){event.preventDefault();event.returnValue='';}});

    refresh();
})();
</script>
<?php endif; ?>

<?php
layoutEnd();
