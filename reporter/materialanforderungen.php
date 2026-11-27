<?php
require_once __DIR__ . '/config.php';
requireLogin();
require_once __DIR__ . '/layout.php';

const MAT_TABLE   = 'aktionspartner_bestellung';
const MAT_PER_PAGE = 30;

$action = $_GET['action'] ?? 'list';
if ($action === 'view') { handleMatView(); exit; }
handleMatList();

// ════════════════════════════════════════════════════════════════════════════
// HELPERS
// ════════════════════════════════════════════════════════════════════════════

/** Returns column name that best represents the date/time, or null. */
function matDateCol(array $cols): ?string {
    foreach (['timestamp','created_at','bestelldatum','datum','date','orderdate','ts'] as $c) {
        if (in_array($c, $cols, true)) return $c;
    }
    return null;
}

/** Returns column name for status, or null. */
function matStatusCol(array $cols): ?string {
    foreach (['status','bestellstatus','state','zustand'] as $c) {
        if (in_array($c, $cols, true)) return $c;
    }
    return null;
}

/** Returns first column that looks like an article/item name. */
function matItemCol(array $cols): ?string {
    foreach (['artikel','bezeichnung','name','produkt','bestellung','item','title','betreff'] as $c) {
        if (in_array($c, $cols, true)) return $c;
    }
    return null;
}

function matStatusBadge(string $v): string {
    if ($v === '') return '<span class="text-muted">—</span>';
    $lc  = strtolower($v);
    $cls = match(true) {
        in_array($lc, ['ok','done','erledigt','abgeschlossen','versendet','sent'], true) => 'bg-success',
        in_array($lc, ['offen','new','neu','pending','eingegangen'], true)               => 'bg-primary',
        in_array($lc, ['fehler','error','storniert','cancelled','abgebrochen'], true)    => 'bg-danger',
        in_array($lc, ['in_bearbeitung','in bearbeitung','processing'], true)            => 'bg-warning text-dark',
        default                                                                           => 'bg-secondary',
    };
    return '<span class="badge ' . $cls . '">' . e($v) . '</span>';
}

function matPagination(int $current, int $total, string $baseUrl): void {
    if ($total <= 1) return;
    $sep   = strpos($baseUrl, '?') !== false ? '&' : '?';
    $range = 3;
    $start = max(1, $current - $range);
    $end   = min($total, $current + $range);
    echo '<nav class="mt-4 d-flex justify-content-center"><ul class="pagination pagination-sm">';
    echo '<li class="page-item ' . ($current <= 1 ? 'disabled' : '') . '">'
       . '<a class="page-link" href="' . $baseUrl . $sep . 'page=' . ($current - 1) . '"><i class="bi bi-chevron-left"></i></a></li>';
    if ($start > 1) {
        echo '<li class="page-item"><a class="page-link" href="' . $baseUrl . $sep . 'page=1">1</a></li>';
        if ($start > 2) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
    }
    for ($i = $start; $i <= $end; $i++) {
        echo '<li class="page-item ' . ($i === $current ? 'active' : '') . '">'
           . '<a class="page-link" href="' . $baseUrl . $sep . 'page=' . $i . '">' . $i . '</a></li>';
    }
    if ($end < $total) {
        if ($end < $total - 1) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
        echo '<li class="page-item"><a class="page-link" href="' . $baseUrl . $sep . 'page=' . $total . '">' . $total . '</a></li>';
    }
    echo '<li class="page-item ' . ($current >= $total ? 'disabled' : '') . '">'
       . '<a class="page-link" href="' . $baseUrl . $sep . 'page=' . ($current + 1) . '"><i class="bi bi-chevron-right"></i></a></li>';
    echo '</ul></nav>';
    echo '<div class="text-center text-muted small mt-1">Seite ' . $current . ' von ' . $total . '</div>';
}

// ════════════════════════════════════════════════════════════════════════════
// LIST
// ════════════════════════════════════════════════════════════════════════════
function handleMatList(): void
{
    $db      = getDb();
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $email   = trim($_GET['email'] ?? '');   // optional filter
    $search  = trim($_GET['q'] ?? '');

    // Build WHERE
    $where  = '1=1';
    $params = [];
    if ($email !== '') {
        $where .= ' AND email = :email';
        $params[':email'] = $email;
    }
    if ($search !== '') {
        $where .= ' AND (email LIKE :q OR id LIKE :q)';
        $params[':q'] = '%' . $search . '%';
    }

    $total = 0;
    $rows  = [];
    $cols  = [];
    try {
        $total = (int)$db->query("SELECT COUNT(*) FROM `" . MAT_TABLE . "` WHERE $where",
                                  PDO::FETCH_COLUMN, 0)
                         ->fetchColumn();
    } catch (Throwable) {
        $total = 0;
    }

    if ($total > 0) {
        $perPage    = MAT_PER_PAGE;
        $totalPages = max(1, (int)ceil($total / $perPage));
        $offset     = ($page - 1) * $perPage;

        try {
            $stmt = $db->prepare(
                "SELECT * FROM `" . MAT_TABLE . "` WHERE $where ORDER BY id DESC LIMIT :lim OFFSET :off"
            );
            foreach ($params as $k => $v) $stmt->bindValue($k, $v);
            $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
            $stmt->bindValue(':off', $offset,  PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll();
            $cols = $rows ? array_keys($rows[0]) : [];
        } catch (Throwable) {}
    } else {
        $totalPages = 1;
    }

    $dateCol   = matDateCol($cols);
    $statusCol = matStatusCol($cols);
    $itemCol   = matItemCol($cols);
    $baseUrl   = 'materialanforderungen.php' . ($email !== '' ? '?email=' . urlencode($email) : '') . ($search !== '' ? '?q=' . urlencode($search) : '');

    renderMatList($rows, $cols, $dateCol, $statusCol, $itemCol, $page, $totalPages, $total, $email, $search, $baseUrl);
}

// ════════════════════════════════════════════════════════════════════════════
// DETAIL
// ════════════════════════════════════════════════════════════════════════════
function handleMatView(): void
{
    $db  = getDb();
    $id  = (int)($_GET['id'] ?? 0);
    $row = null;
    if ($id > 0) {
        try {
            $stmt = $db->prepare("SELECT * FROM `" . MAT_TABLE . "` WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch() ?: null;
        } catch (Throwable) {}
    }

    $back = $_GET['back'] ?? 'materialanforderungen.php';
    $safeBack = (strpos($back, 'materialanforderungen.php') !== false
              || strpos($back, 'beauftragte.php') !== false
              || strpos($back, 'index.php') !== false)
        ? $back : 'materialanforderungen.php';

    renderMatView($row, $id, $safeBack);
}

// ════════════════════════════════════════════════════════════════════════════
// RENDER LIST
// ════════════════════════════════════════════════════════════════════════════
function renderMatList(array $rows, array $cols, ?string $dateCol, ?string $statusCol, ?string $itemCol, int $page, int $totalPages, int $total, string $emailFilter, string $search, string $baseUrl): void
{
    $title = $emailFilter !== '' ? 'Materialanforderungen — ' . e($emailFilter) : 'Materialanforderungen';
    layoutStart($title, 'materialanforderungen', 'aktionspartner');
    ?>
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2">
            <?php if ($emailFilter !== ''): ?>
            <a href="materialanforderungen.php" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>Alle
            </a>
            <?php endif; ?>
            <h5 class="mb-0 fw-bold">
                <i class="bi bi-box-seam me-2 text-danger"></i>Materialanforderungen
            </h5>
            <span class="text-muted small"><?= number_format($total, 0, ',', '.') ?> Einträge</span>
            <?php if ($emailFilter !== ''): ?>
            <span class="badge bg-info text-dark"><i class="bi bi-funnel me-1"></i><?= e($emailFilter) ?></span>
            <?php endif; ?>
        </div>
        <form method="GET" action="materialanforderungen.php" class="d-flex gap-2">
            <input type="text" name="q" class="form-control form-control-sm" placeholder="ID oder E-Mail suchen…"
                   value="<?= e($search) ?>" style="width:220px;">
            <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-search"></i></button>
            <?php if ($search !== ''): ?>
            <a href="materialanforderungen.php" class="btn btn-sm btn-outline-danger"><i class="bi bi-x"></i></a>
            <?php endif; ?>
        </form>
    </div>

    <?php if (empty($rows)): ?>
    <div class="card">
        <div class="card-body text-center text-muted py-5">
            <i class="bi bi-inbox d-block mb-2" style="font-size:2rem;"></i>
            Keine Materialanforderungen gefunden.
        </div>
    </div>
    <?php else: ?>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3" style="width:60px;">ID</th>
                        <?php if ($dateCol): ?>
                        <th style="width:130px;">Datum</th>
                        <?php endif; ?>
                        <th>E-Mail</th>
                        <?php if ($itemCol): ?>
                        <th>Artikel / Bestellung</th>
                        <?php endif; ?>
                        <?php if ($statusCol): ?>
                        <th style="width:120px;">Status</th>
                        <?php endif; ?>
                        <th class="text-end pe-3" style="width:80px;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $rowId   = (int)($row['id'] ?? 0);
                    $viewUrl = 'materialanforderungen.php?action=view&id=' . $rowId
                             . ($emailFilter !== '' ? '&back=' . urlencode('materialanforderungen.php?email=' . urlencode($emailFilter)) : '');
                ?>
                <tr style="cursor:pointer"
                    onclick="window.location.href='<?= $viewUrl ?>'">
                    <td class="ps-3"><code><?= $rowId ?></code></td>
                    <?php if ($dateCol): ?>
                    <td class="text-muted small text-nowrap"><?= e($row[$dateCol] ? date('d.m.Y', strtotime((string)$row[$dateCol])) : '–') ?></td>
                    <?php endif; ?>
                    <td>
                        <?php $em = e($row['email'] ?? '–'); ?>
                        <small><?= $em ?></small>
                        <?php if (isAdmin() || hasModule('mitglieder')): ?>
                        <a href="index.php?action=search&q=<?= urlencode($row['email'] ?? '') ?>&field=email"
                           class="ms-1 text-muted" style="font-size:.72rem;" onclick="event.stopPropagation()" title="Mitglied suchen">
                            <i class="bi bi-person-fill"></i>
                        </a>
                        <?php endif; ?>
                    </td>
                    <?php if ($itemCol): ?>
                    <td class="small"><?= e(mb_strimwidth((string)($row[$itemCol] ?? ''), 0, 80, '…')) ?></td>
                    <?php endif; ?>
                    <?php if ($statusCol): ?>
                    <td><?= matStatusBadge((string)($row[$statusCol] ?? '')) ?></td>
                    <?php endif; ?>
                    <td class="text-end pe-3">
                        <a href="<?= $viewUrl ?>" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:.75rem;"
                           onclick="event.stopPropagation()">
                            <i class="bi bi-eye me-1"></i>Detail
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <?php matPagination($page, $totalPages, $baseUrl); ?>
    <?php endif; ?>
    <?php
    layoutEnd();
}

// ════════════════════════════════════════════════════════════════════════════
// RENDER DETAIL
// ════════════════════════════════════════════════════════════════════════════
function renderMatView(?array $row, int $id, string $back): void
{
    $title = $row ? 'Materialanforderung #' . (int)($row['id'] ?? $id) : 'Materialanforderung nicht gefunden';
    layoutStart($title, 'materialanforderungen', 'aktionspartner');
    ?>
    <div class="mb-3 d-flex gap-2 flex-wrap align-items-center">
        <a href="<?= e($back) ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Zurück
        </a>
        <h5 class="mb-0 fw-bold">
            <i class="bi bi-box-seam me-2 text-danger"></i><?= e($title) ?>
        </h5>
    </div>

    <?php if (!$row): ?>
    <div class="alert alert-danger">
        <i class="bi bi-exclamation-triangle me-2"></i>
        Materialanforderung mit ID <?= $id ?> nicht gefunden.
    </div>
    <?php else: ?>
    <?php
        $cols      = array_keys($row);
        $dateCol   = matDateCol($cols);
        $statusCol = matStatusCol($cols);
        $email     = $row['email'] ?? null;
    ?>

    <div class="row g-3">
        <!-- Meta-Karte -->
        <div class="col-12 col-md-4">
            <div class="form-section h-100">
                <h6><i class="bi bi-info-circle me-2"></i>Übersicht</h6>
                <dl class="row mb-0" style="font-size:.88rem;">
                    <dt class="col-5 text-muted">ID</dt>
                    <dd class="col-7"><code><?= (int)($row['id'] ?? 0) ?></code></dd>
                    <?php if ($dateCol): ?>
                    <dt class="col-5 text-muted">Datum</dt>
                    <dd class="col-7"><?= e($row[$dateCol] ? date('d.m.Y H:i', strtotime((string)$row[$dateCol])) : '–') ?></dd>
                    <?php endif; ?>
                    <?php if ($statusCol): ?>
                    <dt class="col-5 text-muted">Status</dt>
                    <dd class="col-7"><?= matStatusBadge((string)($row[$statusCol] ?? '')) ?></dd>
                    <?php endif; ?>
                    <?php if ($email): ?>
                    <dt class="col-5 text-muted">E-Mail</dt>
                    <dd class="col-7">
                        <a href="mailto:<?= e($email) ?>" style="font-size:.82rem;"><?= e($email) ?></a>
                        <?php if (isAdmin() || hasModule('mitglieder')): ?>
                        <a href="index.php?action=search&q=<?= urlencode($email) ?>&field=email"
                           class="btn btn-outline-secondary btn-sm py-0 px-1 ms-1" style="font-size:.72rem;" title="Mitglied suchen">
                            <i class="bi bi-person-fill"></i>
                        </a>
                        <?php endif; ?>
                        <a href="materialanforderungen.php?email=<?= urlencode($email) ?>"
                           class="btn btn-outline-info btn-sm py-0 px-1 ms-1" style="font-size:.72rem;" title="Alle Anforderungen dieser E-Mail">
                            <i class="bi bi-filter"></i>
                        </a>
                    </dd>
                    <?php endif; ?>
                </dl>
            </div>
        </div>

        <!-- Alle Felder -->
        <div class="col-12 col-md-8">
            <div class="form-section">
                <h6><i class="bi bi-list-ul me-2"></i>Alle Felder</h6>
                <div class="row g-2" style="font-size:.85rem;">
                <?php foreach ($cols as $col):
                    $skip = in_array($col, ['id', $dateCol, $statusCol], true) && $col !== 'id';
                    $val  = (string)($row[$col] ?? '');
                    $isLong = mb_strlen($val) > 80;
                ?>
                    <div class="col-12 col-sm-6">
                        <div class="text-muted small fw-semibold"><?= e($col) ?></div>
                        <?php if ($isLong): ?>
                        <div class="border rounded p-2 bg-light" style="white-space:pre-wrap;font-size:.78rem;max-height:120px;overflow-y:auto;"><?= e($val) ?></div>
                        <?php elseif ($val !== ''): ?>
                        <div><?= e($val) ?></div>
                        <?php else: ?>
                        <div class="text-muted">—</div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php
    layoutEnd();
}
