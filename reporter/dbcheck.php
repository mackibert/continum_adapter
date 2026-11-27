<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

// ── AJAX: Table-Viewer ────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'table_data') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isLoggedIn() || !isAdmin()) {
        http_response_code(403);
        echo '{"error":"Forbidden"}';
        exit;
    }
    $pdo    = getDb();
    $db     = $pdo->query("SELECT DATABASE()")->fetchColumn();
    $tbl    = (string)($_GET['table']  ?? '');
    $page   = max(1, (int)($_GET['page']   ?? 1));
    $search = trim((string)($_GET['search'] ?? ''));
    $limit  = 100;

    // Validate: table must exist in current schema
    $chk = $pdo->prepare(
        "SELECT ENGINE, TABLE_ROWS FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? LIMIT 1"
    );
    $chk->execute([$db, $tbl]);
    $info = $chk->fetch();
    if (!$info) { http_response_code(404); echo '{"error":"Table not found"}'; exit; }

    $safe = str_replace('`', '', $tbl);

    // Column metadata
    $desc     = $pdo->query("DESCRIBE `$safe`")->fetchAll(PDO::FETCH_ASSOC);
    $columns  = array_column($desc, 'Field');
    $textCols = array_values(array_column(
        array_filter($desc, fn($c) => (bool)preg_match('/char|text|varchar|enum|set/i', $c['Type'])),
        'Field'
    ));

    // WHERE clause (search only in string-like columns)
    if ($search !== '' && $textCols) {
        $conds  = array_map(fn($c) => '`' . str_replace('`', '', $c) . '` LIKE ?', $textCols);
        $where  = 'WHERE (' . implode(' OR ', $conds) . ')';
        $params = array_fill(0, count($textCols), '%' . $search . '%');
    } else {
        $where  = '';
        $params = [];
    }

    $offset = ($page - 1) * $limit;
    $stmt   = $pdo->prepare("SELECT * FROM `$safe` $where LIMIT $limit OFFSET $offset");
    $stmt->execute($params);
    $rows   = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Truncate very long values server-side
    $rows = array_map(fn($row) => array_map(
        fn($v) => ($v !== null && mb_strlen((string)$v) > 400)
            ? mb_substr((string)$v, 0, 400) . '…'
            : $v,
        $row
    ), $rows);

    echo json_encode([
        'table'     => $tbl,
        'engine'    => $info['ENGINE'],
        'estimated' => (int)$info['TABLE_ROWS'],
        'columns'   => $columns,
        'rows'      => $rows,
        'page'      => $page,
        'per_page'  => $limit,
        'has_more'  => count($rows) === $limit,
    ], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

if (!isLoggedIn()) { header('Location: index.php'); exit; }
if (!isAdmin())    { header('Location: index.php?action=dashboard'); exit; }

// ── Helpers ──────────────────────────────────────────────────────────────────

function classifyTable(string $name): string {
    static $core = [
        'user','z2','frbobject','consultation','consultation_diagnose',
        'consultation_file','consultation_history','consultation_medication',
        'consultation_reply','mailer','ap','ba','newsletter','newsletter_sends',
        'useraction','ordernumber','backend_user','logbook','cronruns',
    ];
    static $referenz = [
        'landkreise','lksk','plz','mitgliederliste','nav','navsingles',
        'local_nav','event',
    ];
    static $system = [
        'login_attempts','login_lockouts','backend_autologin_tokens',
        'smoke_test_results','login_test_results','monitor_heartbeats',
        'monitor_snapshots','frb_monitor_events','outbox_events',
        'user_sync_diff','user_sync_duplicates','user_sync_report',
        'deep_dive_analysis','geocache','statistik','stats','serverstability',
        'uptime','user_access_log','user_history','user_import_errors',
        'tasks','tokenlink','token','passwordhistory',
    ];
    static $legacy = [
        'Beauftragte','aktionspartner_adressen','aktionspartner_aktionsmaterial',
        'aktionspartner_bestellung','icrmcontacts','baaction','baactions',
        'baaddress','babaskets','bamaterial','baorder','basket','basket_item',
        'basketto','ba_shop_item','ba_shop_items','cart','countex','frbto',
        'hibernate_sequence','item','item_ap','itemba','mails','order_itemto',
        'order_status','orderstatus','php_adapter_basket_items',
        'php_adapter_sessions','properties','reporter_persons',
        'reporter_transactions','shopping_item','shoppingsession',
        'special_users','userbase',
    ];
    static $temp = [
        'Z2_temp','ap_test','user_copy','user_copy_2026_05_09','user_20251203',
        'user_final','user_from_mitglieder','tempuser','user_nav',
    ];

    $lc = strtolower($name);

    if (in_array($name, $core,    true) || in_array($lc, $core,    true)) return 'core';
    if (in_array($name, $referenz,true) || in_array($lc, $referenz,true)) return 'referenz';
    if (in_array($name, $system,  true) || in_array($lc, $system,  true)) return 'system';
    if (in_array($name, $legacy,  true) || in_array($lc, $legacy,  true)) return 'legacy';
    if (in_array($name, $temp,    true) || in_array($lc, $temp,    true)) return 'temp';

    // Pattern-based backup detection
    if (preg_match('/backup|pre_dedup|_del_\d/i', $name)) return 'backup';
    // Date-suffix temp tables
    if (preg_match('/_\d{6,8}$/', $name)) return 'temp';

    return 'sonstige';
}

function freshnessInfo(?string $updateTime): array {
    if ($updateTime === null || $updateTime === '0000-00-00 00:00:00') {
        return ['label' => 'Unbekannt', 'class' => 'secondary', 'days' => null];
    }
    $ts   = strtotime($updateTime);
    $days = (int) floor((time() - $ts) / 86400);
    if ($days <= 7)  return ['label' => 'Aktiv',     'class' => 'success',   'days' => $days];
    if ($days <= 30) return ['label' => 'Kürzlich',  'class' => 'info',      'days' => $days];
    if ($days <= 90) return ['label' => 'Veraltet',  'class' => 'warning',   'days' => $days];
    return              ['label' => 'Alt',        'class' => 'danger',    'days' => $days];
}

function categoryMeta(string $cat): array {
    return match($cat) {
        'core'    => ['label' => 'Core',       'color' => '#0ea5e9', 'bg' => 'rgba(14,165,233,.12)',  'icon' => 'bi-database-fill'],
        'referenz'=> ['label' => 'Referenz',   'color' => '#8b5cf6', 'bg' => 'rgba(139,92,246,.12)', 'icon' => 'bi-book-fill'],
        'system'  => ['label' => 'System',     'color' => '#f59e0b', 'bg' => 'rgba(245,158,11,.12)', 'icon' => 'bi-gear-fill'],
        'backup'  => ['label' => 'Backup',     'color' => '#6b7280', 'bg' => 'rgba(107,114,128,.12)','icon' => 'bi-archive-fill'],
        'temp'    => ['label' => 'Temp/Archiv','color' => '#ec4899', 'bg' => 'rgba(236,72,153,.12)', 'icon' => 'bi-clock-history'],
        'legacy'  => ['label' => 'Legacy',     'color' => '#ef4444', 'bg' => 'rgba(239,68,68,.12)',  'icon' => 'bi-exclamation-triangle-fill'],
        default   => ['label' => 'Sonstige',   'color' => '#9ca3af', 'bg' => 'rgba(156,163,175,.12)','icon' => 'bi-question-circle'],
    };
}

function fmtBytes(int $bytes): string {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576)    return number_format($bytes / 1048576,    2) . ' MB';
    if ($bytes >= 1024)       return number_format($bytes / 1024,       1) . ' KB';
    return $bytes . ' B';
}

// ── Query ────────────────────────────────────────────────────────────────────

$pdo  = getDb();
$dbName = $pdo->query("SELECT DATABASE()")->fetchColumn();

$rows = $pdo->query("
    SELECT
        TABLE_NAME,
        COALESCE(TABLE_ROWS, 0)                   AS row_count,
        AUTO_INCREMENT,
        COALESCE(DATA_LENGTH + INDEX_LENGTH, 0)   AS total_bytes,
        CREATE_TIME,
        UPDATE_TIME,
        ENGINE,
        TABLE_COLLATION
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = " . $pdo->quote($dbName) . "
    ORDER BY TABLE_NAME ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Enrich rows
$tables = [];
$catCounts = [];
$freshCounts = ['Aktiv'=>0,'Kürzlich'=>0,'Veraltet'=>0,'Alt'=>0,'Unbekannt'=>0];

foreach ($rows as $r) {
    $cat   = classifyTable($r['TABLE_NAME']);
    $fresh = freshnessInfo($r['UPDATE_TIME'] ?? null);
    $catMeta = categoryMeta($cat);

    $catCounts[$cat] = ($catCounts[$cat] ?? 0) + 1;
    $freshCounts[$fresh['label']] = ($freshCounts[$fresh['label']] ?? 0) + 1;

    $tables[] = $r + [
        'category'    => $cat,
        'cat_meta'    => $catMeta,
        'freshness'   => $fresh,
        'total_bytes' => (int)$r['total_bytes'],
    ];
}

$totalRows  = array_sum(array_column($tables, 'row_count'));
$totalBytes = array_sum(array_column($tables, 'total_bytes'));

// Sort: active sort from GET param
$sortCol = in_array($_GET['sort'] ?? '', ['TABLE_NAME','row_count','total_bytes','UPDATE_TIME','category'], true)
    ? $_GET['sort'] : 'TABLE_NAME';
$sortDir = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

usort($tables, function($a, $b) use ($sortCol, $sortDir) {
    $av = $a[$sortCol] ?? '';
    $bv = $b[$sortCol] ?? '';
    $cmp = is_numeric($av) && is_numeric($bv)
        ? $av <=> $bv
        : strcmp((string)$av, (string)$bv);
    return $sortDir === 'desc' ? -$cmp : $cmp;
});

$filterCat = $_GET['cat'] ?? 'all';

require_once __DIR__ . '/layout.php';
layoutStart('Datenbank-Check', 'dbcheck', 'dbcheck');
?>

<style>
.sql-tip { max-width: 480px !important; }
.sql-tip .popover-body { font-size: .78rem; }
.sql-tip pre { font-family: 'SFMono-Regular', Consolas, monospace; font-size: .71rem; background: #f5f6f7; border: 1px solid #e2e4e7; padding: .3rem .5rem; border-radius: 4px; margin: .3rem 0 0; white-space: pre; overflow-x: auto; }
</style>

<div class="container-fluid py-4">
<div class="d-flex align-items-center justify-content-between mb-4">
    <h1 class="h3 mb-0"><i class="bi bi-database-check me-2 text-warning"></i>Datenbank-Check</h1>
    <span class="text-muted small"><?= e($dbName) ?> &mdash; <?= count($tables) ?> Tabellen</span>
</div>

<!-- ── Summary Cards ──────────────────────────────────────────────────────── -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background:rgba(14,165,233,.08)">
            <div class="card-body">
                <div class="small text-muted mb-1">Tabellen gesamt</div>
                <div class="fs-4 fw-bold" style="color:#0ea5e9"><?= count($tables) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background:rgba(16,185,129,.08)">
            <div class="card-body">
                <div class="small text-muted mb-1">Zeilen gesamt</div>
                <div class="fs-4 fw-bold" style="color:#10b981"><?= number_format($totalRows, 0, ',', '.') ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background:rgba(245,158,11,.08)">
            <div class="card-body">
                <div class="small text-muted mb-1">Speicher gesamt</div>
                <div class="fs-4 fw-bold" style="color:#f59e0b"><?= fmtBytes($totalBytes) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background:rgba(16,185,129,.08)">
            <div class="card-body">
                <div class="small text-muted mb-1">Aktiv (&le;7 Tage)</div>
                <div class="fs-4 fw-bold" style="color:#10b981"><?= $freshCounts['Aktiv'] ?></div>
            </div>
        </div>
    </div>
</div>

<!-- ── Freshness Overview ─────────────────────────────────────────────────── -->
<div class="row g-3 mb-4">
    <?php foreach (['Aktiv'=>'success','Kürzlich'=>'info','Veraltet'=>'warning','Alt'=>'danger','Unbekannt'=>'secondary'] as $fl => $fc): ?>
    <div class="col">
        <div class="card border-0 shadow-sm text-center py-2">
            <div class="small text-muted"><?= e($fl) ?></div>
            <div class="fw-bold fs-5"><span class="badge bg-<?= $fc ?>"><?= $freshCounts[$fl] ?></span></div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- ── Category Filter Pills ──────────────────────────────────────────────── -->
<div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
    <span class="text-muted small me-1">Kategorie:</span>
    <?php
    $allCats = ['all'=>'Alle'] + array_map(fn($c)=>categoryMeta($c)['label'],
        array_fill_keys(['core','referenz','system','backup','temp','legacy','sonstige'], ''));
    $allCats = ['all' => 'Alle &nbsp;<span class="badge bg-secondary">'.count($tables).'</span>'];
    foreach (['core','referenz','system','backup','temp','legacy','sonstige'] as $c):
        $m = categoryMeta($c);
        $allCats[$c] = e($m['label']).' &nbsp;<span class="badge" style="background:'.e($m['color']).'">'.($catCounts[$c] ?? 0).'</span>';
    endforeach;
    foreach ($allCats as $cKey => $cLabel):
        $active = $filterCat === $cKey ? 'active' : '';
        $params = http_build_query(array_filter(['sort'=>$sortCol,'dir'=>$sortDir,'cat'=>$cKey === 'all' ? null : $cKey]));
    ?>
    <a href="?<?= $params ?>" class="btn btn-sm <?= $active ? 'btn-secondary' : 'btn-outline-secondary' ?>"><?= $cLabel ?></a>
    <?php endforeach; ?>
</div>

<!-- ── Table ─────────────────────────────────────────────────────────────── -->
<?php
function sortLink(string $col, string $label, string $currentCol, string $currentDir, string $cat): string {
    $newDir = ($currentCol === $col && $currentDir === 'asc') ? 'desc' : 'asc';
    $icon   = $currentCol === $col
        ? ($currentDir === 'asc' ? ' <i class="bi bi-sort-up"></i>' : ' <i class="bi bi-sort-down"></i>')
        : ' <i class="bi bi-arrow-down-up text-muted opacity-50"></i>';
    $params = http_build_query(array_filter(['sort'=>$col,'dir'=>$newDir,'cat'=>$cat === 'all' ? null : $cat]));
    return '<a href="?' . $params . '" class="text-decoration-none text-reset">' . $label . $icon . '</a>';
}
?>

<!-- Search bar -->
<div class="d-flex align-items-center gap-2 mb-2">
    <div class="input-group input-group-sm" style="max-width:320px">
        <span class="input-group-text"><i class="bi bi-search"></i></span>
        <input type="text" id="tableNameSearch" class="form-control" placeholder="Tabellenname filtern…" autocomplete="off">
        <button class="btn btn-outline-secondary" type="button" id="tableNameClear" title="Löschen"><i class="bi bi-x-lg"></i></button>
    </div>
    <span class="text-muted small" id="tableNameCount"><?= $shown ?? 0 ?> Tabellen</span>
</div>

<div class="card border-0 shadow-sm">
<div class="table-responsive" style="max-height:600px;overflow-y:auto">
<table class="table table-hover table-sm align-middle mb-0" id="dbCheckTable">
<thead class="table-light" style="position:sticky;top:0;z-index:1">
<tr>
    <th><?= sortLink('TABLE_NAME',  'Tabellenname', $sortCol, $sortDir, $filterCat) ?></th>
    <th><?= sortLink('category',    'Kategorie',    $sortCol, $sortDir, $filterCat) ?></th>
    <th class="text-end"><?= sortLink('row_count',  'Zeilen',   $sortCol, $sortDir, $filterCat) ?></th>
    <th class="text-end"><?= sortLink('total_bytes','Größe',    $sortCol, $sortDir, $filterCat) ?></th>
    <th><?= sortLink('UPDATE_TIME', 'Aktualität',   $sortCol, $sortDir, $filterCat) ?></th>
    <th>Engine</th>
    <th>Collation</th>
</tr>
</thead>
<tbody>
<?php
$shown = 0;
foreach ($tables as $t):
    if ($filterCat !== 'all' && $t['category'] !== $filterCat) continue;
    $shown++;
    $fresh   = $t['freshness'];
    $catMeta = $t['cat_meta'];
    $daysStr = $fresh['days'] !== null ? ' (' . $fresh['days'] . 'd)' : '';
    $sizeStr = (int)$t['total_bytes'] > 0 ? fmtBytes((int)$t['total_bytes']) : '<span class="text-muted">—</span>';
    $dbN  = htmlspecialchars($dbName,          ENT_NOQUOTES, 'UTF-8');
    $tblN = htmlspecialchars($t['TABLE_NAME'], ENT_NOQUOTES, 'UTF-8');
    $sqlDisplay = "SELECT TABLE_NAME, COALESCE(TABLE_ROWS,0)                 AS row_count,\n"
                . "       COALESCE(DATA_LENGTH+INDEX_LENGTH,0) AS total_bytes,\n"
                . "       UPDATE_TIME, ENGINE, TABLE_COLLATION\n"
                . "FROM   information_schema.TABLES\n"
                . "WHERE  TABLE_SCHEMA = '$dbN'\n"
                . "  AND  TABLE_NAME   = '$tblN'";
    $popoverHtml = '<small>'
        . '<b>Schema:</b> <code>information_schema</code> &mdash; <b>DB:</b> <code>' . $dbN . '</code>'
        . '<hr style="margin:.4rem 0"><b>Abfrage:</b><pre>' . $sqlDisplay . '</pre>'
        . '<hr style="margin:.4rem 0"><span class="text-muted" style="font-size:.75em">'
        . 'Kategorie &amp; Aktualit&auml;t: PHP-Hilfsfunktionen &mdash; kein DB-Zugriff</span></small>';
    $popoverAttr = htmlspecialchars($popoverHtml, ENT_QUOTES, 'UTF-8');
?>
<tr data-name="<?= e(strtolower($t['TABLE_NAME'])) ?>">
    <td class="font-monospace fw-semibold" style="font-size:.85rem">
        <a href="#" class="table-viewer-link text-reset text-decoration-none" data-table="<?= e($t['TABLE_NAME']) ?>"><?= e($t['TABLE_NAME']) ?></a>
        <i class="bi bi-info-circle text-muted ms-1"
           style="font-size:.78rem;cursor:help;vertical-align:middle"
           tabindex="0"
           data-bs-toggle="popover"
           data-bs-trigger="hover focus"
           data-bs-placement="right"
           data-bs-html="true"
           data-bs-custom-class="sql-tip"
           data-bs-title="SQL-Quelle"
           data-bs-delay='{"show":200,"hide":100}'
           data-bs-content="<?= $popoverAttr ?>"></i>
    </td>
    <td>
        <span class="badge" style="background:<?= e($catMeta['bg']) ?>;color:<?= e($catMeta['color']) ?>;border:1px solid <?= e($catMeta['color']) ?>30">
            <i class="bi <?= e($catMeta['icon']) ?> me-1"></i><?= e($catMeta['label']) ?>
        </span>
    </td>
    <td class="text-end font-monospace"><?= number_format((int)$t['row_count'], 0, ',', '.') ?></td>
    <td class="text-end font-monospace"><?= $sizeStr ?></td>
    <td>
        <span class="badge bg-<?= $fresh['class'] ?>"><?= e($fresh['label']) ?><?= e($daysStr) ?></span>
        <?php if ($t['UPDATE_TIME'] && $t['UPDATE_TIME'] !== '0000-00-00 00:00:00'): ?>
        <span class="text-muted small ms-1"><?= e(substr($t['UPDATE_TIME'], 0, 10)) ?></span>
        <?php endif; ?>
    </td>
    <td><span class="text-muted small"><?= e($t['ENGINE'] ?? '—') ?></span></td>
    <td><span class="text-muted small" style="font-size:.78rem"><?= e($t['TABLE_COLLATION'] ?? '—') ?></span></td>
</tr>
<?php endforeach; ?>
<?php if ($shown === 0): ?>
<tr id="noResults"><td colspan="7" class="text-center text-muted py-4">Keine Tabellen in dieser Kategorie.</td></tr>
<?php endif; ?>
<tr id="jsNoResults" style="display:none"><td colspan="7" class="text-center text-muted py-4">Kein Treffer für diesen Suchbegriff.</td></tr>
</tbody>
<tfoot class="table-light" style="position:sticky;bottom:0">
<tr>
    <td colspan="2" class="fw-semibold"><span id="tableNameCount2"><?= $shown ?></span> Tabellen angezeigt</td>
    <td class="text-end fw-semibold font-monospace"><?= number_format(array_sum(
        array_map(fn($t) => ($filterCat === 'all' || $t['category'] === $filterCat) ? (int)$t['row_count'] : 0, $tables)
    ), 0, ',', '.') ?></td>
    <td class="text-end fw-semibold font-monospace"><?= fmtBytes(array_sum(
        array_map(fn($t) => ($filterCat === 'all' || $t['category'] === $filterCat) ? (int)$t['total_bytes'] : 0, $tables)
    )) ?></td>
    <td colspan="3"></td>
</tr>
</tfoot>
</table>
</div>
</div>

<script>
(function () {
    var input   = document.getElementById('tableNameSearch');
    var clear   = document.getElementById('tableNameClear');
    var count1  = document.getElementById('tableNameCount');
    var count2  = document.getElementById('tableNameCount2');
    var noJs    = document.getElementById('jsNoResults');
    var tbody   = document.querySelector('#dbCheckTable tbody');

    function filterRows() {
        var q    = input.value.trim().toLowerCase();
        var rows = tbody.querySelectorAll('tr[data-name]');
        var vis  = 0;
        rows.forEach(function (tr) {
            var match = !q || tr.dataset.name.indexOf(q) !== -1;
            tr.style.display = match ? '' : 'none';
            if (match) vis++;
        });
        noJs.style.display = (vis === 0) ? '' : 'none';
        var label = vis + ' Tabelle' + (vis !== 1 ? 'n' : '');
        if (q) label += ' gefunden';
        count1.textContent = label;
        count2.textContent = vis;
    }

    input.addEventListener('input', filterRows);
    clear.addEventListener('click', function () { input.value = ''; filterRows(); input.focus(); });
    filterRows();
})();
</script>

<!-- ── Legend ─────────────────────────────────────────────────────────────── -->
<div class="card border-0 shadow-sm mt-4">
<div class="card-body py-3">
<div class="row g-2">
    <div class="col-12 col-md-6">
        <div class="small fw-semibold text-muted mb-2">Kategorien</div>
        <div class="d-flex flex-wrap gap-2">
        <?php foreach (['core','referenz','system','backup','temp','legacy','sonstige'] as $c):
            $m = categoryMeta($c); ?>
        <span class="badge" style="background:<?= $m['bg'] ?>;color:<?= $m['color'] ?>;border:1px solid <?= $m['color'] ?>30;font-size:.8rem">
            <i class="bi <?= $m['icon'] ?> me-1"></i><?= $m['label'] ?>
        </span>
        <?php endforeach; ?>
        </div>
    </div>
    <div class="col-12 col-md-6">
        <div class="small fw-semibold text-muted mb-2">Aktualität</div>
        <div class="d-flex flex-wrap gap-2">
            <span class="badge bg-success">Aktiv &le;7 Tage</span>
            <span class="badge bg-info">Kürzlich &le;30 Tage</span>
            <span class="badge bg-warning text-dark">Veraltet &le;90 Tage</span>
            <span class="badge bg-danger">Alt &gt;90 Tage</span>
            <span class="badge bg-secondary">Unbekannt</span>
        </div>
        <div class="small text-muted mt-1">
            Hinweis: InnoDB-Zeilenzähler sind Schätzwerte. UPDATE_TIME kann bei InnoDB auf manchen Systemen leer sein.
        </div>
    </div>
</div>
</div>
</div>

</div>

<!-- ── Table Viewer Modal ───────────────────────────────────────────────────── -->
<div class="modal fade" id="tableViewerModal" tabindex="-1">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">

      <!-- Title row -->
      <div class="modal-header py-2">
        <h5 class="modal-title font-monospace me-2" id="tvTitle" style="font-size:1rem"></h5>
        <span class="badge bg-secondary fw-normal" id="tvEstimate" style="font-size:.75rem"></span>
        <button type="button" class="btn-close ms-auto" data-bs-dismiss="modal"></button>
      </div>

      <!-- Search row -->
      <div class="modal-header py-2 border-top-0">
        <div class="input-group input-group-sm" style="max-width:380px">
          <span class="input-group-text"><i class="bi bi-search"></i></span>
          <input type="text" id="tvSearch" class="form-control" placeholder="In Text-Spalten suchen…" autocomplete="off">
          <button class="btn btn-outline-secondary" id="tvSearchClear" type="button" title="Löschen"><i class="bi bi-x-lg"></i></button>
        </div>
        <span class="ms-3 small text-muted" id="tvSearchHint"></span>
      </div>

      <!-- Body -->
      <div class="modal-body p-0" style="min-height:200px">
        <div id="tvLoading" class="text-center py-5">
          <div class="spinner-border text-secondary" role="status"><span class="visually-hidden">Laden…</span></div>
          <div class="text-muted small mt-2">Lade Daten…</div>
        </div>
        <div id="tvError" class="alert alert-danger m-3" style="display:none"></div>
        <div id="tvTableWrap" class="table-responsive" style="display:none">
          <table class="table table-hover table-sm table-bordered align-top mb-0" style="font-size:.8rem">
            <thead class="table-dark" id="tvThead" style="position:sticky;top:0"></thead>
            <tbody id="tvTbody"></tbody>
          </table>
        </div>
      </div>

      <!-- Footer / Pagination -->
      <div class="modal-footer py-2 justify-content-between">
        <span class="small text-muted" id="tvPageInfo"></span>
        <div class="d-flex gap-2 align-items-center">
          <button class="btn btn-sm btn-outline-secondary" id="tvPrev" disabled>
            <i class="bi bi-chevron-left"></i> Zurück
          </button>
          <span class="small" id="tvPageLabel"></span>
          <button class="btn btn-sm btn-outline-secondary" id="tvNext" disabled>
            Weiter <i class="bi bi-chevron-right"></i>
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
    'use strict';

    var state   = { table: '', page: 1, search: '', hasMore: false };
    var timer   = null;
    var bsModal = null;

    function getModal() {
        if (!bsModal) bsModal = new bootstrap.Modal(document.getElementById('tableViewerModal'));
        return bsModal;
    }

    var el = function (id) { return document.getElementById(id); };
    var tvTitle      = el('tvTitle');
    var tvEstimate   = el('tvEstimate');
    var tvSearch     = el('tvSearch');
    var tvSearchClear= el('tvSearchClear');
    var tvSearchHint = el('tvSearchHint');
    var tvLoading    = el('tvLoading');
    var tvError      = el('tvError');
    var tvTableWrap  = el('tvTableWrap');
    var tvThead      = el('tvThead');
    var tvTbody      = el('tvTbody');
    var tvPageInfo   = el('tvPageInfo');
    var tvPageLabel  = el('tvPageLabel');
    var tvPrev       = el('tvPrev');
    var tvNext       = el('tvNext');

    function esc(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function open(tableName) {
        state.table  = tableName;
        state.page   = 1;
        state.search = '';
        tvSearch.value = '';
        tvSearchHint.textContent = '';
        tvTitle.textContent    = tableName;
        tvEstimate.textContent = '';
        tvTableWrap.style.display = 'none';
        tvLoading.style.display   = '';
        tvError.style.display     = 'none';
        getModal().show();
        load();
    }

    function load() {
        tvLoading.style.display   = '';
        tvTableWrap.style.display = 'none';
        tvError.style.display     = 'none';

        var url = 'dbcheck.php?action=table_data'
            + '&table='  + encodeURIComponent(state.table)
            + '&page='   + state.page
            + '&search=' + encodeURIComponent(state.search);

        fetch(url)
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(render)
            .catch(function (e) {
                tvLoading.style.display = 'none';
                tvError.style.display   = '';
                tvError.textContent     = 'Fehler: ' + e.message;
            });
    }

    function render(d) {
        tvLoading.style.display = 'none';
        if (d.error) {
            tvError.style.display = '';
            tvError.textContent   = 'Fehler: ' + d.error;
            return;
        }

        // Estimated row count
        var approx = d.engine === 'InnoDB' ? '~' : '';
        tvEstimate.textContent = approx + d.estimated.toLocaleString('de-DE') + ' Zeilen';

        // Search hint
        if (state.search) {
            tvSearchHint.textContent = d.rows.length + (d.has_more ? '+' : '') + ' Treffer';
        } else {
            tvSearchHint.textContent = '';
        }

        // Table head
        tvThead.innerHTML = '<tr>'
            + d.columns.map(function (c) {
                return '<th class="text-nowrap px-2 py-1">' + esc(c) + '</th>';
            }).join('')
            + '</tr>';

        // Table body
        if (d.rows.length === 0) {
            tvTbody.innerHTML = '<tr><td colspan="' + d.columns.length
                + '" class="text-center text-muted py-4">Keine Daten.</td></tr>';
        } else {
            tvTbody.innerHTML = d.rows.map(function (row) {
                return '<tr>' + d.columns.map(function (c) {
                    var v = row[c];
                    if (v === null || v === undefined) {
                        return '<td class="text-muted fst-italic px-2 py-1" style="opacity:.5">NULL</td>';
                    }
                    var s    = String(v);
                    var disp = s.length > 90 ? s.substring(0, 90) + '…' : s;
                    var attr = s !== disp ? ' title="' + esc(s) + '"' : '';
                    return '<td class="px-2 py-1"' + attr + '>' + esc(disp) + '</td>';
                }).join('') + '</tr>';
            }).join('');
        }

        tvTableWrap.style.display = '';
        state.hasMore = d.has_more;

        // Pagination
        var start = (d.page - 1) * d.per_page + 1;
        var end   = (d.page - 1) * d.per_page + d.rows.length;
        tvPageInfo.textContent  = 'Zeilen ' + start.toLocaleString('de-DE') + '–' + end.toLocaleString('de-DE');
        tvPageLabel.textContent = 'Seite ' + d.page;
        tvPrev.disabled = d.page <= 1;
        tvNext.disabled = !d.has_more;
    }

    // Open on table-name click
    document.addEventListener('click', function (e) {
        var link = e.target.closest('.table-viewer-link');
        if (link) { e.preventDefault(); open(link.dataset.table); }
    });

    // Search with debounce
    tvSearch.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () {
            state.search = tvSearch.value.trim();
            state.page   = 1;
            load();
        }, 350);
    });
    tvSearchClear.addEventListener('click', function () {
        tvSearch.value = '';
        state.search   = '';
        state.page     = 1;
        load();
        tvSearch.focus();
    });

    tvPrev.addEventListener('click', function () { if (state.page > 1)  { state.page--; load(); } });
    tvNext.addEventListener('click', function () { if (state.hasMore)   { state.page++; load(); } });

    // Reset on close
    el('tableViewerModal').addEventListener('hidden.bs.modal', function () {
        tvThead.innerHTML = '';
        tvTbody.innerHTML = '';
    });
})();
</script>

<script>
document.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) {
    new bootstrap.Popover(el);
});
</script>

<?php layoutEnd(); ?>
