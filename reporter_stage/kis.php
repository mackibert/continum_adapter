<?php
require_once __DIR__ . '/config.php';
requireModule('kis');
require_once __DIR__ . '/layout.php';

const KIS_TABLE    = 'mitgliederliste';
const KIS_PER_PAGE = 50;

$action = $_GET['action'] ?? 'list';
if ($action === 'view') { handleKisView(); exit; }
handleKisList();

// ============================================================
// COLUMN HELPERS
// ============================================================

function kisGetCols(PDO $db): array
{
    static $cols = null;
    if ($cols === null) {
        $cols = $db->query("SHOW COLUMNS FROM `" . KIS_TABLE . "`")
                   ->fetchAll(PDO::FETCH_COLUMN);
    }
    return $cols;
}

function kisListCols(array $allCols): array
{
    $hasFull = in_array('First Name', $allCols, true) || in_array('Surname', $allCols, true);
    $preferred = $hasFull
        ? ['No_', 'First Name', 'Surname', 'E-Mail', 'Post Code', 'City', 'Country_Region Code']
        : ['No_', 'Name', 'E-Mail', 'Post Code', 'City', 'Country_Region Code'];
    $result = [];
    foreach ($preferred as $c) {
        if (in_array($c, $allCols, true)) $result[] = $c;
    }
    return $result ?: array_slice($allCols, 0, 7);
}

function kisColLabel(string $col): string
{
    static $map = [
        'No_'                 => 'Mitglieds-Nr.',
        'Name'                => 'Name',
        'Name 2'              => 'Name 2',
        'First Name'          => 'Vorname',
        'Middle Name'         => 'Zweiter Vorname',
        'Surname'             => 'Nachname',
        'Salutation Code'     => 'Anrede',
        'Job Title'           => 'Berufsbezeichnung',
        'Address'             => 'Straße',
        'Address 2'           => 'Straße 2',
        'Post Code'           => 'PLZ',
        'City'                => 'Stadt',
        'Country_Region Code' => 'Land',
        'Phone No_'           => 'Telefon',
        'E-Mail'              => 'E-Mail',
        'Address Status Code' => 'Adress-Status',
    ];
    return $map[$col] ?? $col;
}

function kisQ(string $col): string
{
    return '`' . str_replace('`', '', $col) . '`';
}

function kisValDisplay(?string $v): string
{
    if ($v === null || $v === '') return '<em class="text-muted">—</em>';
    return e($v);
}

// ============================================================
// HANDLERS
// ============================================================

function handleKisList(): void
{
    $q    = trim($_GET['q'] ?? '');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $sort = $_GET['sort'] ?? 'No_';
    $dir  = strtoupper($_GET['dir'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

    try {
        $db      = getKisDb();
        $allCols = kisGetCols($db);
    } catch (Throwable $e) {
        renderKisError('KIS-Datenbankverbindung fehlgeschlagen: ' . $e->getMessage());
        return;
    }

    if (!in_array($sort, $allCols, true)) {
        $sort = in_array('No_', $allCols, true) ? 'No_' : $allCols[0];
    }

    $searchCols = array_values(array_intersect(
        ['No_', 'Name', 'First Name', 'Surname', 'E-Mail', 'City', 'Post Code'],
        $allCols
    ));

    $where  = '';
    $params = [];
    if ($q !== '' && !empty($searchCols)) {
        $parts = [];
        foreach ($searchCols as $i => $col) {
            $parts[]          = 'LOWER(' . kisQ($col) . ') LIKE :q' . $i;
            $params[':q' . $i] = '%' . strtolower($q) . '%';
        }
        $where = 'WHERE ' . implode(' OR ', $parts);
    }

    try {
        $countStmt = $db->prepare("SELECT COUNT(*) FROM `" . KIS_TABLE . "` {$where}");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $totalPages = max(1, (int)ceil($total / KIS_PER_PAGE));
        $page       = min($page, $totalPages);
        $offset     = ($page - 1) * KIS_PER_PAGE;

        $stmt = $db->prepare(
            "SELECT * FROM `" . KIS_TABLE . "` {$where}
             ORDER BY " . kisQ($sort) . " {$dir}
             LIMIT " . KIS_PER_PAGE . " OFFSET {$offset}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        renderKisError('Datenbankfehler: ' . $e->getMessage());
        return;
    }

    renderKisList($rows, $allCols, $total, $page, $totalPages, $q, $sort, $dir);
}

function handleKisView(): void
{
    $no = trim($_GET['no'] ?? '');
    if ($no === '') { header('Location: kis.php'); exit; }

    try {
        $db      = getKisDb();
        $allCols = kisGetCols($db);
        $noCol   = in_array('No_', $allCols, true) ? 'No_' : $allCols[0];
        $stmt    = $db->prepare(
            "SELECT * FROM `" . KIS_TABLE . "` WHERE " . kisQ($noCol) . " = :no LIMIT 1"
        );
        $stmt->execute([':no' => $no]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        renderKisError('Datenbankfehler: ' . $e->getMessage());
        return;
    }

    if (!$row) { renderKisError('Mitglied nicht gefunden.'); return; }

    renderKisView($row, $allCols);
}

// ============================================================
// URL HELPERS
// ============================================================

function kisSortUrl(string $col, string $currentSort, string $currentDir, string $q): string
{
    $dir = ($col === $currentSort && $currentDir === 'ASC') ? 'DESC' : 'ASC';
    return 'kis.php?q=' . urlencode($q) . '&sort=' . urlencode($col) . '&dir=' . $dir;
}

function kisSortIcon(string $col, string $currentSort, string $currentDir): string
{
    if ($col !== $currentSort) return '';
    return ' <i class="bi ' . ($currentDir === 'ASC' ? 'bi-sort-up' : 'bi-sort-down') . '"></i>';
}

// ============================================================
// ERROR PAGE
// ============================================================

function renderKisError(string $msg): void
{
    layoutStart('KIS-Mitgliederliste', 'kis', 'kis');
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

function renderKisList(array $rows, array $allCols, int $total, int $page, int $totalPages, string $q, string $sort, string $dir): void
{
    $listCols = kisListCols($allCols);
    layoutStart('KIS-Mitgliederliste', 'kis', 'kis');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <span class="text-muted"><?= number_format($total, 0, ',', '.') ?> Mitglieder</span>
        <form method="get" action="kis.php" class="d-flex gap-2">
            <input type="text" name="q" value="<?= e($q) ?>"
                   class="form-control form-control-sm" style="min-width:260px;"
                   placeholder="Suche nach Nr., Name, E-Mail, Stadt…" autocomplete="off">
            <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-search"></i></button>
            <?php if ($q !== ''): ?>
            <a href="kis.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-x-lg"></i></a>
            <?php endif; ?>
        </form>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <?php foreach ($listCols as $col): ?>
                        <th<?= $col === array_key_first(array_flip($listCols)) ? ' class="ps-3"' : '' ?>>
                            <a href="<?= kisSortUrl($col, $sort, $dir, $q) ?>" class="text-decoration-none text-muted">
                                <?= e(kisColLabel($col)) ?><?= kisSortIcon($col, $sort, $dir) ?>
                            </a>
                        </th>
                        <?php endforeach; ?>
                        <th class="text-end pe-3"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="<?= count($listCols) + 1 ?>" class="text-center text-muted py-4">Keine Einträge gefunden.</td></tr>
                <?php else: ?>
                    <?php foreach ($rows as $row):
                        $no = $row['No_'] ?? reset($row);
                        $href = 'kis.php?action=view&no=' . urlencode((string)$no);
                    ?>
                    <tr class="list-row" style="cursor:pointer;" data-href="<?= e($href) ?>">
                        <?php foreach ($listCols as $i => $col):
                            $val = (string)($row[$col] ?? '');
                        ?>
                        <td<?= $i === 0 ? ' class="ps-3 fw-semibold"' : '' ?>>
                            <?php if ($col === 'E-Mail' && $val !== ''): ?>
                                <span data-email="<?= e($val) ?>"><?= e($val) ?></span>
                            <?php else: ?>
                                <?= $val !== '' ? e($val) : '<span class="text-muted">—</span>' ?>
                            <?php endif; ?>
                        </td>
                        <?php endforeach; ?>
                        <td class="text-end pe-3">
                            <a href="<?= e($href) ?>" class="btn btn-outline-primary btn-action">Details</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <?php kisRenderPagination($page, $totalPages, $q, $sort, $dir); ?>

    <script>
    document.querySelectorAll('tr.list-row').forEach(function(row) {
        row.addEventListener('click', function(e) {
            if (e.target.closest('a,button')) return;
            window.location.href = row.dataset.href;
        });
    });
    </script>
    <?php
    layoutEnd();
}

// ============================================================
// DETAIL VIEW
// ============================================================

function renderKisView(array $row, array $allCols): void
{
    $no = (string)($row['No_'] ?? reset($row));
    layoutStart('KIS-Mitglied' . ($no !== '' ? ' #' . $no : ''), 'kis', 'kis');
    ?>
    <div class="mb-3">
        <a href="javascript:history.back()" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Zurück zur Liste
        </a>
    </div>

    <div class="form-section">
        <h6><i class="bi bi-person-fill me-2"></i>Mitgliedsdaten</h6>
        <div class="row g-3">
        <?php foreach ($row as $col => $val): ?>
            <div class="col-md-4 col-6">
                <div class="small text-muted fw-semibold mb-1"
                     style="font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;">
                    <?= e(kisColLabel($col)) ?>
                </div>
                <div style="font-size:.88rem;word-break:break-all;">
                    <?php if ($col === 'E-Mail' && (string)$val !== ''): ?>
                        <a href="mailto:<?= e($val) ?>" data-email="<?= e($val) ?>"><?= e($val) ?></a>
                    <?php else: ?>
                        <?= kisValDisplay((string)$val !== '' ? (string)$val : null) ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
    </div>
    <?php
    layoutEnd();
}

// ============================================================
// PAGINATION
// ============================================================

function kisRenderPagination(int $page, int $totalPages, string $q, string $sort, string $dir): void
{
    if ($totalPages <= 1) return;
    $base = 'kis.php?q=' . urlencode($q) . '&sort=' . urlencode($sort) . '&dir=' . $dir . '&page=';
    ?>
    <nav class="mt-3 d-flex justify-content-center">
        <ul class="pagination pagination-sm">
            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= $base . ($page - 1) ?>">‹</a>
            </li>
            <?php
            $start = max(1, $page - 2);
            $end   = min($totalPages, $page + 2);
            if ($start > 1) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
            for ($i = $start; $i <= $end; $i++):
            ?>
            <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= $base . $i ?>"><?= $i ?></a>
            </li>
            <?php endfor;
            if ($end < $totalPages) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
            ?>
            <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= $base . ($page + 1) ?>">›</a>
            </li>
        </ul>
    </nav>
    <?php
}
