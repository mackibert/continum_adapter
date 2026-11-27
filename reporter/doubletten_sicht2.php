<?php
require_once __DIR__ . '/config.php';
requireLogin();
requireModule('doubletten');
require_once __DIR__ . '/layout.php';

function s2StatusBadge(string $status): string
{
    $isOk = strtolower(trim($status)) === 'ok';
    $cls  = $isOk ? 'bg-success bg-opacity-10 text-success' : 'bg-danger bg-opacity-10 text-danger';
    return '<span class="badge ' . $cls . '">' . e($status) . '</span>';
}

function s2Pagination(int $current, int $total, string $baseUrl): void
{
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

$action = $_GET['action'] ?? 'list';
if ($action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    handleS2Delete();
    exit;
}
if ($action === 'bulk_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    handleS2BulkDelete();
    exit;
}
if ($action === 'merge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    handleS2Merge();
    exit;
}
handleS2List();

// ════════════════════════════════════════════════════════════════════════════
// DELETE
// ════════════════════════════════════════════════════════════════════════════
function handleS2Delete(): void
{
    if (!verifyCsrf() || !canDelete()) {
        setFlash('danger', 'Keine Berechtigung oder ungültiges CSRF-Token.');
        header('Location: doubletten_sicht2.php');
        exit;
    }
    $uid      = (int)($_POST['uid'] ?? 0);
    $back     = $_POST['back'] ?? 'doubletten_sicht2.php';
    $safeBack = (strpos($back, 'doubletten_sicht2.php') === 0) ? $back : 'doubletten_sicht2.php';

    if ($uid <= 0) {
        setFlash('danger', 'Ungültige UID.');
        header('Location: ' . $safeBack);
        exit;
    }
    $db   = getDb();
    $stmt = $db->prepare("SELECT uid, firstname, lastname, email, protected_user FROM user WHERE uid = :uid LIMIT 1");
    $stmt->execute([':uid' => $uid]);
    $row  = $stmt->fetch();

    if (!$row) {
        setFlash('danger', 'Datensatz nicht gefunden (UID ' . $uid . ').');
        header('Location: ' . $safeBack);
        exit;
    }
    if (!empty($row['protected_user'])) {
        setFlash('danger', 'Geschützter Datensatz kann nicht gelöscht werden.');
        header('Location: ' . $safeBack);
        exit;
    }
    $db->prepare("DELETE FROM user WHERE uid = :uid")->execute([':uid' => $uid]);
    $name = trim(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? ''));
    setFlash('success', "Datensatz UID #{$uid} ({$name}, " . e($row['email']) . ') gelöscht.');
    header('Location: ' . $safeBack);
    exit;
}

// ════════════════════════════════════════════════════════════════════════════
// BULK DELETE
// ════════════════════════════════════════════════════════════════════════════
function handleS2BulkDelete(): void
{
    if (!verifyCsrf() || !canDelete()) {
        setFlash('danger', 'Keine Berechtigung oder ungültiges CSRF-Token.');
        header('Location: doubletten_sicht2.php');
        exit;
    }
    $uids = array_filter(array_map('intval', (array)($_POST['uids'] ?? [])), fn($u) => $u > 0);
    if (empty($uids)) {
        setFlash('warning', 'Keine UIDs übergeben.');
        header('Location: doubletten_sicht2.php');
        exit;
    }
    $db      = getDb();
    $deleted = 0;
    $skipped = 0;
    foreach ($uids as $uid) {
        $stmt = $db->prepare("SELECT uid, protected_user FROM user WHERE uid = :uid LIMIT 1");
        $stmt->execute([':uid' => $uid]);
        $row = $stmt->fetch();
        if (!$row || !empty($row['protected_user'])) { $skipped++; continue; }
        $db->prepare("DELETE FROM user WHERE uid = :uid")->execute([':uid' => $uid]);
        $deleted++;
    }
    $msg = "{$deleted} Datensatz" . ($deleted !== 1 ? 'ätze' : '') . " gelöscht.";
    if ($skipped) $msg .= " {$skipped} übersprungen (geschützt oder nicht gefunden).";
    setFlash($skipped && !$deleted ? 'danger' : ($skipped ? 'warning' : 'success'), $msg);
    $back = $_POST['back'] ?? 'doubletten_sicht2.php';
    header('Location: ' . ((strpos($back, 'doubletten_sicht2.php') === 0) ? $back : 'doubletten_sicht2.php'));
    exit;
}

// ════════════════════════════════════════════════════════════════════════════
// MERGE
// ════════════════════════════════════════════════════════════════════════════
function handleS2Merge(): void
{
    if (!verifyCsrf() || !canDelete()) {
        setFlash('danger', 'Keine Berechtigung oder ungültiges CSRF-Token.');
        header('Location: doubletten_sicht2.php');
        exit;
    }
    $uid      = (int)($_POST['uid']    ?? 0);
    $newId    = trim($_POST['new_id']  ?? '');
    $delUids  = array_filter(array_map('intval', (array)($_POST['del_uids'] ?? [])), fn($u) => $u > 0);
    $back     = $_POST['back'] ?? 'doubletten_sicht2.php';
    $safeBack = (strpos($back, 'doubletten_sicht2.php') === 0) ? $back : 'doubletten_sicht2.php';

    if ($uid <= 0 || $newId === '') {
        setFlash('danger', 'Ungültige Merge-Parameter.');
        header('Location: ' . $safeBack);
        exit;
    }
    $db = getDb();

    // Update: ID des neueren Datensatzes auf KIS-No_ setzen
    $db->prepare("UPDATE user SET id = :new_id WHERE uid = :uid")
       ->execute([':new_id' => $newId, ':uid' => $uid]);

    // Alle anderen Datensätze löschen
    $deleted = 0;
    $skipped = 0;
    foreach ($delUids as $delUid) {
        $stmt = $db->prepare("SELECT uid, protected_user FROM user WHERE uid = :uid LIMIT 1");
        $stmt->execute([':uid' => $delUid]);
        $row = $stmt->fetch();
        if (!$row || !empty($row['protected_user'])) { $skipped++; continue; }
        $db->prepare("DELETE FROM user WHERE uid = :uid")->execute([':uid' => $delUid]);
        $deleted++;
    }
    $msg = "Merge: ID → {$newId} gesetzt, {$deleted} Datensatz" . ($deleted !== 1 ? 'ätze' : '') . " gelöscht.";
    if ($skipped) $msg .= " {$skipped} übersprungen (geschützt).";
    setFlash($deleted > 0 ? 'success' : 'warning', $msg);
    header('Location: ' . $safeBack);
    exit;
}

// ════════════════════════════════════════════════════════════════════════════
// KIS
// ════════════════════════════════════════════════════════════════════════════
/** Gibt alle No_-Werte aus der Mitgliederliste für eine E-Mail zurück. */
function s2KisByEmail(string $email): array
{
    if ($email === '') return [];
    try {
        $db   = getKisDb();
        $stmt = $db->prepare("SELECT `No_` FROM `mitgliederliste` WHERE `E-Mail` = :e ORDER BY `No_`");
        $stmt->execute([':e' => $email]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
        return array_values(array_filter($rows, fn($v) => trim((string)$v) !== ''));
    } catch (Throwable) {
        return [];
    }
}

// ════════════════════════════════════════════════════════════════════════════
// LIST
// ════════════════════════════════════════════════════════════════════════════
function handleS2List(): void
{
    $db      = getDb();
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 10;
    $offset  = ($page - 1) * $perPage;

    $total = (int)$db->query("
        SELECT COUNT(*) FROM (
            SELECT 1
            FROM user
            WHERE email IS NOT NULL AND email <> ''
            GROUP BY LOWER(TRIM(email))
            HAVING COUNT(*) > 1
        ) AS t
    ")->fetchColumn();

    $totalPages = max(1, (int)ceil($total / $perPage));

    $emailStmt = $db->prepare("
        SELECT grp.email_norm, MIN(u.email) AS email, COUNT(*) AS cnt
        FROM user u
        JOIN (
            SELECT LOWER(TRIM(email)) AS email_norm
            FROM user
            WHERE email IS NOT NULL AND email <> ''
            GROUP BY LOWER(TRIM(email))
            HAVING COUNT(*) > 1
        ) grp ON LOWER(TRIM(u.email)) = grp.email_norm
        GROUP BY grp.email_norm
        ORDER BY cnt DESC, grp.email_norm
        LIMIT :lim OFFSET :off
    ");
    $emailStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $emailStmt->bindValue(':off', $offset,  PDO::PARAM_INT);
    $emailStmt->execute();
    $emailGroups = $emailStmt->fetchAll();

    $groups = [];
    foreach ($emailGroups as $eg) {
        $rowStmt = $db->prepare("
            SELECT u.uid, u.id, u.firstname, u.lastname, u.email, u.city, u.source,
                   u.status, u.timestamp, u.protected_user
            FROM user u
            WHERE LOWER(TRIM(u.email)) = :email_norm
            ORDER BY u.uid
        ");
        $rowStmt->execute([':email_norm' => $eg['email_norm']]);
        $rows = $rowStmt->fetchAll();

        // Per-field divergence: true wenn mind. 2 verschiedene Werte in der Gruppe
        $diff = [];
        foreach (['id', 'firstname', 'lastname', 'city', 'source', 'status'] as $f) {
            $vals = array_unique(array_map(
                fn($r) => strtolower(trim((string)($r[$f] ?? ''))),
                $rows
            ));
            $diff[$f] = count($vals) > 1;
        }
        $diff['name'] = $diff['firstname'] || $diff['lastname'];

        $kisNos = hasModule('kis') ? s2KisByEmail($eg['email']) : [];

        // Merge-Vorschlag nur bei genau einer KIS-No_ (eindeutiger Zuordnung)
        $merge = null;
        if (count($kisNos) === 1 && count($rows) >= 2) {
            $newer = $rows[array_key_last($rows)]; // ORDER BY uid → letzter = neuester
            $curId = trim((string)($newer['id'] ?? ''));
            if ($curId !== trim($kisNos[0])) {
                $merge = [
                    'newer'    => $newer,
                    'new_id'   => $kisNos[0],
                    'del_uids' => array_column(
                        array_filter($rows, fn($r) => (int)$r['uid'] !== (int)$newer['uid']),
                        'uid'
                    ),
                ];
            }
        }

        $groups[] = [
            'email'   => $eg['email'],
            'cnt'     => (int)$eg['cnt'],
            'rows'    => $rows,
            'diff'    => $diff,
            'kis_nos' => $kisNos,
            'merge'   => $merge,
        ];
    }

    renderS2List($groups, $page, $totalPages, $total);
}

// ════════════════════════════════════════════════════════════════════════════
// RENDER
// ════════════════════════════════════════════════════════════════════════════
function renderS2List(array $groups, int $page, int $totalPages, int $total): void
{
    $backUrl = 'doubletten_sicht2.php?page=' . $page;
    layoutStart('Doubletten – Sicht 2', 'doubletten_sicht2', 'doubletten');
    ?>
    <style>
        .s2-card {
            border: 1.5px solid #dee2e6;
            border-radius: 10px;
            padding: 1rem 1.1rem;
            background: #fff;
            height: 100%;
            position: relative;
            transition: border-color .15s, box-shadow .15s;
        }
        .s2-card.clickable { cursor: pointer; }
        .s2-card.clickable:hover {
            border-color: #dc3545;
            box-shadow: 0 4px 14px rgba(220,53,69,.13);
        }
        .s2-card.clickable:hover .s2-delete-hint { opacity: 1; }
        .s2-card.protected { border-color: #adb5bd; background: #f8f9fa; cursor: not-allowed; }
        .s2-card.selected  { border-color: #0d6efd !important; background: rgba(13,110,253,.06); }
        .s2-cb-wrap {
            position: absolute;
            top: .45rem;
            right: .5rem;
            z-index: 5;
            cursor: pointer;
        }
        .s2-cb-wrap input { width: 1.1rem; height: 1.1rem; cursor: pointer; }
        .s2-card .s2-uid   { font-size:.74rem; color:#6c757d; font-family:monospace; }
        .s2-card .s2-name  { font-size:1rem; font-weight:700; margin:.25rem 0 .1rem; }
        .s2-card .s2-email { font-size:.82rem; color:#495057; word-break:break-all; }
        .s2-card .s2-meta  { font-size:.8rem; color:#6c757d; margin-top:.3rem; }
        .s2-delete-hint {
            opacity: 0;
            transition: opacity .15s;
            font-size:.75rem;
            color: #dc3545;
            margin-top:.5rem;
        }
        .s2-group-header {
            display: flex;
            align-items: center;
            gap: .6rem;
            margin-bottom: .6rem;
        }
        .s2-separator { border-top: 2px solid #e9ecef; margin: 1.4rem 0; }
        .s2-diff {
            background: rgba(255,193,7,.15);
            border-left: 2.5px solid #ffc107;
            padding-left: 4px;
            border-radius: 0 3px 3px 0;
            margin-left: -4px;
        }
        .s2-kis-badge {
            background: #d63384;
            color: #fff;
            font-size: .72rem;
            white-space: nowrap;
        }
        .s2-card.merge-proposal {
            border-color: #0d6efd;
            border-width: 2px;
            background: rgba(13,110,253,.04);
            cursor: default;
        }
        .s2-card.merge-proposal:hover {
            border-color: #0d6efd;
            box-shadow: 0 4px 14px rgba(13,110,253,.15);
        }
        .s2-merge-id {
            color: #0d6efd;
            font-weight: 700;
        }
        #s2-bulk-bar {
            position: fixed;
            bottom: 0; left: 0; right: 0;
            z-index: 1050;
            background: #212529;
            color: #fff;
            padding: .65rem 1.5rem;
            display: none;
            align-items: center;
            gap: .75rem;
            box-shadow: 0 -2px 10px rgba(0,0,0,.25);
        }
    </style>

    <div class="d-flex align-items-center gap-3 mb-3 flex-wrap">
        <h5 class="mb-0 fw-bold">
            <i class="bi bi-table me-2 text-danger"></i>Doubletten – Sicht 2
        </h5>
        <span class="text-muted small"><?= number_format($total, 0, ',', '.') ?> doppelte E-Mail-Adressen</span>
    </div>

    <!-- Bulk-Aktionsleiste -->
    <div id="s2-bulk-bar">
        <i class="bi bi-check2-square"></i>
        <span id="s2-bulk-count" class="fw-semibold">0 ausgewählt</span>
        <button type="button" class="btn btn-sm btn-outline-light" onclick="s2ClearAll()">
            <i class="bi bi-x-circle me-1"></i>Abwählen
        </button>
        <button type="button" class="btn btn-sm btn-danger ms-auto" onclick="s2OpenBulkModal()">
            <i class="bi bi-trash3 me-1"></i>Markierte löschen
        </button>
    </div>

    <?php if (empty($groups)): ?>
    <div class="alert alert-success">
        <i class="bi bi-check-circle me-2"></i>
        Keine E-Mail-Doubletten gefunden.
    </div>
    <?php else: ?>

    <?php foreach ($groups as $gi => $group): ?>

    <div class="s2-group-header">
        <i class="bi bi-envelope-fill text-danger"></i>
        <span class="fw-semibold"><?= e($group['email']) ?></span>
        <span class="badge bg-danger"><?= $group['cnt'] ?> Einträge</span>
        <?php if (!empty($group['kis_nos'])): ?>
            <?php foreach ($group['kis_nos'] as $kn): ?>
            <span class="badge s2-kis-badge"><i class="bi bi-person-badge me-1"></i>KIS No_: <?= e($kn) ?></span>
            <?php endforeach; ?>
        <?php elseif (hasModule('kis')): ?>
        <span class="badge bg-secondary"><i class="bi bi-database-x me-1"></i>Kein KIS-Eintrag</span>
        <?php endif; ?>
        <hr class="flex-grow-1 m-0">
    </div>

    <div class="row g-3 mb-2 align-items-stretch">
    <?php
        $df = $group['diff'];
        foreach ($group['rows'] as $r):
            $prot = !empty($r['protected_user']);
            $name = trim(($r['firstname'] ?? '') . ' ' . ($r['lastname'] ?? ''));
    ?>
        <div class="col-12 col-sm-6 col-lg-4">
        <?php if ($prot): ?>
            <div class="s2-card protected h-100">
                <span class="badge bg-secondary mb-2"><i class="bi bi-lock me-1"></i>Geschützt</span>
                <div class="s2-uid">UID #<?= (int)$r['uid'] ?><?php if (($r['id'] ?? '') !== ''): ?> · ID: <span class="<?= $df['id'] ? 'text-warning fw-bold' : '' ?>"><?= e($r['id']) ?></span><?php endif; ?></div>
                <?php if (!empty($group['kis_nos'])): ?>
                <div class="s2-uid mt-1"><?php foreach ($group['kis_nos'] as $kn): ?><span class="badge s2-kis-badge me-1"><i class="bi bi-person-badge me-1"></i>KIS No_: <?= e($kn) ?></span><?php endforeach; ?></div>
                <?php endif; ?>
                <div class="s2-name <?= $df['name'] ? 's2-diff' : '' ?>"><?= e($name ?: '–') ?></div>
                <div class="s2-email"><i class="bi bi-envelope me-1"></i><?= e($r['email'] ?? '–') ?></div>
                <?php if (($r['city'] ?? '') !== ''): ?>
                <div class="s2-meta <?= $df['city'] ? 's2-diff' : '' ?>"><i class="bi bi-geo-alt me-1"></i><?= e($r['city']) ?></div>
                <?php endif; ?>
                <?php if (($r['source'] ?? '') !== ''): ?>
                <div class="s2-meta <?= $df['source'] ? 's2-diff' : '' ?>"><i class="bi bi-tag me-1"></i><?= e($r['source']) ?></div>
                <?php endif; ?>
                <div class="mt-2 <?= $df['status'] ? 's2-diff' : '' ?>"><?= s2StatusBadge($r['status'] ?? '') ?></div>
            </div>
        <?php else: ?>
            <div class="s2-card clickable h-100"
                 onclick="s2OpenDeleteModal(<?= (int)$r['uid'] ?>, <?= htmlspecialchars(json_encode($name), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($r['email'] ?? ''), ENT_QUOTES) ?>)">
                <label class="s2-cb-wrap" onclick="event.stopPropagation()">
                    <input type="checkbox" class="form-check-input s2-cb"
                           data-uid="<?= (int)$r['uid'] ?>"
                           data-name="<?= e($name) ?>"
                           data-email="<?= e($r['email'] ?? '') ?>"
                           onchange="s2CbChange(this)">
                </label>
                <div class="s2-uid">
                    UID #<?= (int)$r['uid'] ?>
                    <?php if (($r['id'] ?? '') !== ''): ?>&nbsp;·&nbsp;ID: <span class="<?= $df['id'] ? 'text-warning fw-bold' : '' ?>"><?= e($r['id']) ?></span><?php endif; ?>
                    <span class="float-end text-danger"><i class="bi bi-trash3"></i></span>
                </div>
                <?php if (!empty($group['kis_nos'])): ?>
                <div class="s2-uid mt-1"><?php foreach ($group['kis_nos'] as $kn): ?><span class="badge s2-kis-badge me-1"><i class="bi bi-person-badge me-1"></i>KIS No_: <?= e($kn) ?></span><?php endforeach; ?></div>
                <?php endif; ?>
                <div class="s2-name <?= $df['name'] ? 's2-diff' : '' ?>"><?= e($name ?: '–') ?></div>
                <div class="s2-email"><i class="bi bi-envelope me-1"></i><?= e($r['email'] ?? '–') ?></div>
                <?php if (($r['city'] ?? '') !== ''): ?>
                <div class="s2-meta <?= $df['city'] ? 's2-diff' : '' ?>"><i class="bi bi-geo-alt me-1"></i><?= e($r['city']) ?></div>
                <?php endif; ?>
                <?php if (($r['source'] ?? '') !== ''): ?>
                <div class="s2-meta <?= $df['source'] ? 's2-diff' : '' ?>"><i class="bi bi-tag me-1"></i><?= e($r['source']) ?></div>
                <?php endif; ?>
                <div class="mt-2 <?= $df['status'] ? 's2-diff' : '' ?>">
                    <?= s2StatusBadge($r['status'] ?? '') ?>
                    <span class="text-muted small ms-2"><?= e($r['timestamp'] ? date('d.m.Y', strtotime($r['timestamp'])) : '') ?></span>
                </div>
                <div class="s2-delete-hint"><i class="bi bi-trash3 me-1"></i>Klicken zum Löschen</div>
            </div>
        <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>

    <?php if ($group['merge'] !== null):
        $mp   = $group['merge'];
        $nr   = $mp['newer'];
        $mName = trim(($nr['firstname'] ?? '') . ' ' . ($nr['lastname'] ?? ''));
    ?>
    <div class="row g-3 mt-1 mb-1">
        <div class="col-12 col-sm-6 col-lg-4">
            <div class="s2-card merge-proposal h-100">
                <div class="mb-2 d-flex align-items-center gap-2">
                    <span class="badge bg-primary"><i class="bi bi-arrow-left-right me-1"></i>Merge-Vorschlag</span>
                    <span class="text-muted" style="font-size:.73rem;">Neuester Datensatz mit KIS-ID</span>
                </div>
                <div class="s2-uid">
                    UID #<?= (int)$nr['uid'] ?>&nbsp;·&nbsp;ID: <span class="s2-merge-id"><?= e($mp['new_id']) ?></span>
                    <span class="float-end text-muted small" style="font-size:.68rem;">bisher: <?= e(trim((string)($nr['id'] ?? '')) ?: '–') ?></span>
                </div>
                <div class="s2-name"><?= e($mName ?: '–') ?></div>
                <div class="s2-email"><i class="bi bi-envelope me-1"></i><?= e($nr['email'] ?? '–') ?></div>
                <?php if (($nr['city'] ?? '') !== ''): ?>
                <div class="s2-meta"><i class="bi bi-geo-alt me-1"></i><?= e($nr['city']) ?></div>
                <?php endif; ?>
                <?php if (($nr['source'] ?? '') !== ''): ?>
                <div class="s2-meta"><i class="bi bi-tag me-1"></i><?= e($nr['source']) ?></div>
                <?php endif; ?>
                <div class="mt-2"><?= s2StatusBadge($nr['status'] ?? '') ?></div>
                <div class="mt-3">
                    <button type="button" class="btn btn-sm btn-primary w-100"
                            onclick="s2OpenMergeModal(
                                <?= (int)$nr['uid'] ?>,
                                <?= htmlspecialchars(json_encode($mp['new_id']), ENT_QUOTES) ?>,
                                <?= htmlspecialchars(json_encode($mp['del_uids']), ENT_QUOTES) ?>,
                                <?= htmlspecialchars(json_encode($mName), ENT_QUOTES) ?>
                            )">
                        <i class="bi bi-arrow-left-right me-1"></i>Jetzt mergen
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($gi < count($groups) - 1): ?>
    <div class="s2-separator"></div>
    <?php endif; ?>

    <?php endforeach; ?>

    <?php s2Pagination($page, $totalPages, 'doubletten_sicht2.php'); ?>

    <?php endif; /* empty groups */ ?>

    <!-- Lösch-Modal -->
    <div class="modal fade" id="s2DeleteModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title text-danger">
                        <i class="bi bi-exclamation-triangle me-2"></i>Datensatz löschen
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-2">Folgenden Datensatz unwiderruflich löschen?</p>
                    <div class="p-3 rounded" style="background:#f8f9fa;border:1px solid #dee2e6;">
                        <div class="fw-semibold" id="s2-del-name">—</div>
                        <div class="small text-muted" id="s2-del-email">—</div>
                        <div class="small text-muted mt-1">UID: <code id="s2-del-uid-display">—</code></div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="doubletten_sicht2.php?action=delete" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="uid"        id="s2-del-uid-input" value="">
                        <input type="hidden" name="back"       value="<?= e($backUrl) ?>">
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-trash3 me-1"></i>Endgültig löschen
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Merge-Modal -->
    <div class="modal fade" id="s2MergeModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title text-primary">
                        <i class="bi bi-arrow-left-right me-2"></i>Merge bestätigen
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3">Folgender Datensatz wird aktualisiert und die anderen werden gelöscht:</p>
                    <div class="p-3 rounded mb-3" style="background:#f0f4ff;border:1px solid #b6c8f5;">
                        <div class="fw-semibold" id="s2-merge-name">—</div>
                        <div class="small mt-1">Neue ID: <code class="text-primary fw-bold" id="s2-merge-new-id">—</code></div>
                        <div class="small text-muted mt-1">UID: <code id="s2-merge-uid-display">—</code></div>
                    </div>
                    <div class="text-danger small" id="s2-merge-del-info"></div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="doubletten_sicht2.php?action=merge" class="d-inline" id="s2MergeForm">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="uid"    id="s2-merge-uid-input" value="">
                        <input type="hidden" name="new_id" id="s2-merge-new-id-input" value="">
                        <input type="hidden" name="back"   value="<?= e($backUrl) ?>">
                        <div id="s2-merge-del-inputs"></div>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-arrow-left-right me-1"></i>Merge ausführen
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Bulk-Lösch-Modal -->
    <div class="modal fade" id="s2BulkDeleteModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title text-danger">
                        <i class="bi bi-exclamation-triangle me-2"></i>Mehrere Datensätze löschen
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-2">Folgende Datensätze unwiderruflich löschen?</p>
                    <div id="s2-bulk-list" class="rounded"
                         style="background:#f8f9fa;border:1px solid #dee2e6;max-height:260px;overflow-y:auto;font-size:.85rem;">
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="doubletten_sicht2.php?action=bulk_delete" id="s2BulkForm" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="back" value="<?= e($backUrl) ?>">
                        <div id="s2-bulk-uid-inputs"></div>
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-trash3 me-1"></i>Alle löschen
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script>
    function s2OpenDeleteModal(uid, name, email) {
        document.getElementById('s2-del-uid-display').textContent = uid;
        document.getElementById('s2-del-name').textContent        = name  || '(kein Name)';
        document.getElementById('s2-del-email').textContent       = email || '(keine E-Mail)';
        document.getElementById('s2-del-uid-input').value         = uid;
        new bootstrap.Modal(document.getElementById('s2DeleteModal')).show();
    }

    const _s2Sel = new Map();

    function s2CbChange(cb) {
        const uid  = cb.dataset.uid;
        const card = cb.closest('.s2-card');
        if (cb.checked) {
            _s2Sel.set(uid, {name: cb.dataset.name, email: cb.dataset.email});
            card.classList.add('selected');
        } else {
            _s2Sel.delete(uid);
            card.classList.remove('selected');
        }
        _s2UpdateBar();
    }

    function s2ClearAll() {
        _s2Sel.clear();
        document.querySelectorAll('.s2-cb').forEach(cb => {
            cb.checked = false;
            cb.closest('.s2-card')?.classList.remove('selected');
        });
        _s2UpdateBar();
    }

    function _s2UpdateBar() {
        const n   = _s2Sel.size;
        const bar = document.getElementById('s2-bulk-bar');
        document.getElementById('s2-bulk-count').textContent = n + ' ausgewählt';
        bar.style.display = n > 0 ? 'flex' : 'none';
    }

    function s2OpenBulkModal() {
        const list   = document.getElementById('s2-bulk-list');
        const inputs = document.getElementById('s2-bulk-uid-inputs');
        list.innerHTML   = '';
        inputs.innerHTML = '';
        _s2Sel.forEach(({name, email}, uid) => {
            const div = document.createElement('div');
            div.className = 'px-3 py-2 border-bottom';
            div.innerHTML = '<span class="fw-semibold">' + (name || '(kein Name)') + '</span>'
                + ' <span class="text-muted">&lt;' + email + '&gt;</span>'
                + ' <code class="ms-1 small text-secondary">UID&nbsp;#' + uid + '</code>';
            list.appendChild(div);
            const inp = document.createElement('input');
            inp.type  = 'hidden';
            inp.name  = 'uids[]';
            inp.value = uid;
            inputs.appendChild(inp);
        });
        new bootstrap.Modal(document.getElementById('s2BulkDeleteModal')).show();
    }

    function s2OpenMergeModal(uid, newId, delUids, name) {
        document.getElementById('s2-merge-uid-display').textContent = uid;
        document.getElementById('s2-merge-name').textContent        = name || '(kein Name)';
        document.getElementById('s2-merge-new-id').textContent      = newId;
        document.getElementById('s2-merge-uid-input').value         = uid;
        document.getElementById('s2-merge-new-id-input').value      = newId;
        const inputs = document.getElementById('s2-merge-del-inputs');
        inputs.innerHTML = '';
        delUids.forEach(duid => {
            const inp = document.createElement('input');
            inp.type  = 'hidden';
            inp.name  = 'del_uids[]';
            inp.value = duid;
            inputs.appendChild(inp);
        });
        document.getElementById('s2-merge-del-info').textContent =
            delUids.length + ' Datensatz' + (delUids.length !== 1 ? 'ätze' : '') +
            ' wird gelöscht (UID: ' + delUids.join(', ') + ').';
        new bootstrap.Modal(document.getElementById('s2MergeModal')).show();
    }
    </script>
    <?php
    layoutEnd();
}
