<?php
require_once __DIR__ . '/config.php';
if (!isAdmin()) { header('Location: index.php'); exit; }

const LB_TABLE = 'logbook';
const LB_BATCH = 50;

$action = $_GET['action'] ?? 'list';
if ($action === 'more') { handleLogbookMore(); exit; }

require_once __DIR__ . '/layout.php';
handleLogbook();

// ============================================================
// HANDLERS
// ============================================================

function handleLogbook(): void
{
    $q   = trim($_GET['q']   ?? '');
    $job = trim($_GET['job'] ?? '');

    try {
        $db = getDb();
    } catch (Throwable $e) {
        renderLbError('Datenbankverbindung fehlgeschlagen: ' . $e->getMessage());
        return;
    }

    $jobs = [];
    try {
        $jobs = $db->query(
            "SELECT DISTINCT `job` FROM `" . LB_TABLE . "` WHERE `job` IS NOT NULL ORDER BY `job`"
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable) {}

    [$where, $params] = lbBuildWhere($q, $job);

    try {
        $cstmt = $db->prepare("SELECT COUNT(*) FROM `" . LB_TABLE . "` {$where}");
        $cstmt->execute($params);
        $total = (int)$cstmt->fetchColumn();

        // Fetch one extra to detect whether more rows exist
        $stmt = $db->prepare(
            "SELECT `timestamp`, `job`, `message`, `full`, `color`
             FROM `" . LB_TABLE . "` {$where}
             ORDER BY `timestamp` DESC
             LIMIT " . (LB_BATCH + 1)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        renderLbError('Datenbankfehler: ' . $e->getMessage());
        return;
    }

    $hasMore = count($rows) > LB_BATCH;
    if ($hasMore) array_pop($rows);

    renderLogbook($rows, $jobs, $total, $hasMore, $q, $job);
}

function handleLogbookMore(): void
{
    header('Content-Type: application/json');

    $q      = trim($_GET['q']      ?? '');
    $job    = trim($_GET['job']    ?? '');
    $offset = max(0, (int)($_GET['offset'] ?? LB_BATCH));

    try {
        $db = getDb();
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'html' => '', 'has_more' => false]);
        exit;
    }

    [$where, $params] = lbBuildWhere($q, $job);

    try {
        $stmt = $db->prepare(
            "SELECT `timestamp`, `job`, `message`, `full`, `color`
             FROM `" . LB_TABLE . "` {$where}
             ORDER BY `timestamp` DESC
             LIMIT " . (LB_BATCH + 1) . " OFFSET {$offset}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'html' => '', 'has_more' => false]);
        exit;
    }

    $hasMore = count($rows) > LB_BATCH;
    if ($hasMore) array_pop($rows);

    ob_start();
    foreach ($rows as $row) {
        lbRenderRow($row, $q);
    }
    $html = ob_get_clean();

    echo json_encode(['ok' => true, 'html' => $html, 'has_more' => $hasMore]);
}

// ============================================================
// SQL HELPER
// ============================================================

function lbBuildWhere(string $q, string $job): array
{
    $parts  = [];
    $params = [];

    if ($job !== '') {
        $parts[]        = '`job` = :job';
        $params[':job'] = $job;
    }
    if ($q !== '') {
        $parts[]      = 'LOWER(`message`) LIKE :q';
        $params[':q'] = '%' . strtolower($q) . '%';
    }

    return $parts
        ? ['WHERE ' . implode(' AND ', $parts), $params]
        : ['', []];
}

// ============================================================
// COLOR HELPERS
// ============================================================

function lbColorStyle(?string $color): string
{
    if ($color === null || $color === '') return '';
    return 'border-left: 3px solid ' . e($color) . ';';
}

function lbBadgeStyle(?string $color): string
{
    if ($color === null || $color === '') {
        return 'background:#e2e8f0;color:#475569;';
    }
    $known = [
        'red'     => ['#fef2f2', '#dc2626'],
        'danger'  => ['#fef2f2', '#dc2626'],
        'error'   => ['#fef2f2', '#dc2626'],
        'green'   => ['#f0fdf4', '#16a34a'],
        'success' => ['#f0fdf4', '#16a34a'],
        'ok'      => ['#f0fdf4', '#16a34a'],
        'yellow'  => ['#fefce8', '#ca8a04'],
        'warning' => ['#fefce8', '#ca8a04'],
        'warn'    => ['#fefce8', '#ca8a04'],
        'orange'  => ['#fff7ed', '#ea580c'],
        'blue'    => ['#eff6ff', '#2563eb'],
        'info'    => ['#eff6ff', '#2563eb'],
        'gray'    => ['#f8fafc', '#64748b'],
        'grey'    => ['#f8fafc', '#64748b'],
    ];
    $key = strtolower(trim($color));
    if (isset($known[$key])) {
        [$bg, $fg] = $known[$key];
        return "background:{$bg};color:{$fg};";
    }
    return 'background:' . e($color) . ';color:#fff;';
}

// ============================================================
// ROW RENDERER (shared between initial load and load-more)
// ============================================================

function lbRenderRow(array $row, string $q = ''): void
{
    ?>
    <tr style="<?= lbColorStyle($row['color']) ?>">
        <td class="ps-3 text-muted text-nowrap">
            <?= $row['timestamp'] ? e(date('d.m.Y H:i:s', strtotime($row['timestamp']))) : '—' ?>
        </td>
        <td>
            <?php if (!empty($row['job'])): ?>
            <a href="logbook.php?job=<?= urlencode($row['job']) ?>&q=<?= urlencode($q) ?>"
               class="text-decoration-none">
                <span class="badge" style="<?= lbBadgeStyle($row['color']) ?>font-size:.72rem;">
                    <?= e($row['job']) ?>
                </span>
            </a>
            <?php else: ?>
            <span class="text-muted">—</span>
            <?php endif; ?>
        </td>
        <td style="max-width:480px;word-break:break-word;">
            <?= $row['message'] !== null ? e($row['message']) : '<em class="text-muted">—</em>' ?>
        </td>
        <td class="pe-3 text-end text-nowrap">
            <?php if (!empty($row['full'])): ?>
            <button type="button"
                    class="btn btn-outline-secondary btn-sm py-0 px-2"
                    style="font-size:.72rem;"
                    onclick="lbToggle(this)">▼ anzeigen</button>
            <pre class="d-none mt-1 mb-0 p-2 rounded text-start"
                 style="font-size:.72rem;background:#f8fafc;max-height:300px;overflow:auto;white-space:pre-wrap;word-break:break-all;"><?= e($row['full']) ?></pre>
            <?php else: ?>
            <span class="text-muted">—</span>
            <?php endif; ?>
        </td>
    </tr>
    <?php
}

// ============================================================
// ERROR PAGE
// ============================================================

function renderLbError(string $msg): void
{
    layoutStart('Logbook', 'logbook');
    ?>
    <div class="alert alert-danger d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-triangle-fill"></i><?= e($msg) ?>
    </div>
    <?php
    layoutEnd();
}

// ============================================================
// LIST VIEW
// ============================================================

function renderLogbook(array $rows, array $jobs, int $total, bool $hasMore, string $q, string $job): void
{
    layoutStart('Logbook', 'logbook');
    ?>

    <!-- Filter-Leiste -->
    <form method="get" action="logbook.php" class="d-flex flex-wrap gap-2 align-items-center mb-3">
        <select name="job" class="form-select form-select-sm" style="max-width:200px;">
            <option value="">Alle Jobs</option>
            <?php foreach ($jobs as $j): ?>
            <option value="<?= e($j) ?>" <?= $job === $j ? 'selected' : '' ?>><?= e($j) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="q" value="<?= e($q) ?>"
               class="form-control form-control-sm" style="max-width:320px;"
               placeholder="Meldung durchsuchen…" autocomplete="off">
        <button class="btn btn-primary btn-sm" type="submit">
            <i class="bi bi-search"></i>
        </button>
        <?php if ($q !== '' || $job !== ''): ?>
        <a href="logbook.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-x-lg"></i>
        </a>
        <?php endif; ?>
        <span class="text-muted ms-auto" style="font-size:.83rem;">
            <?= number_format($total, 0, ',', '.') ?> Einträge
        </span>
    </form>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-sm mb-0" style="font-size:.83rem;">
                <thead>
                    <tr>
                        <th class="ps-3" style="white-space:nowrap;">Zeitstempel</th>
                        <th>Job</th>
                        <th>Meldung</th>
                        <th class="pe-3 text-end">Volltext</th>
                    </tr>
                </thead>
                <tbody id="lb-tbody">
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="4" class="text-center text-muted py-4">
                            Keine Einträge gefunden.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rows as $row) { lbRenderRow($row, $q); } ?>
                <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <?php if ($hasMore): ?>
    <div class="text-center mt-3" id="lb-more-wrap">
        <button id="lb-more-btn" class="btn btn-outline-secondary"
                onclick="lbLoadMore()">
            Weitere <?= LB_BATCH ?> laden
        </button>
    </div>
    <?php endif; ?>

    <script>
    var lbOffset  = <?= LB_BATCH ?>;
    var lbQ       = <?= json_encode($q) ?>;
    var lbJob     = <?= json_encode($job) ?>;
    var lbBusy    = false;

    function lbToggle(btn) {
        var pre    = btn.nextElementSibling;
        var hidden = pre.classList.toggle('d-none');
        btn.textContent = hidden ? '▼ anzeigen' : '▲ ausblenden';
    }

    function lbLoadMore() {
        if (lbBusy) return;
        lbBusy = true;
        var btn = document.getElementById('lb-more-btn');
        btn.disabled    = true;
        btn.textContent = 'Laden…';

        var url = 'logbook.php?action=more'
                + '&offset=' + lbOffset
                + '&q='      + encodeURIComponent(lbQ)
                + '&job='    + encodeURIComponent(lbJob);

        fetch(url)
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.ok && data.html) {
                    document.getElementById('lb-tbody').insertAdjacentHTML('beforeend', data.html);
                    lbOffset += <?= LB_BATCH ?>;
                }
                if (!data.has_more) {
                    document.getElementById('lb-more-wrap').remove();
                } else {
                    btn.disabled    = false;
                    btn.textContent = 'Weitere <?= LB_BATCH ?> laden';
                    lbBusy = false;
                }
            })
            .catch(function() {
                btn.disabled    = false;
                btn.textContent = 'Weitere <?= LB_BATCH ?> laden';
                lbBusy = false;
            });
    }
    </script>
    <?php
    layoutEnd();
}
