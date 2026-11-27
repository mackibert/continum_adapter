<?php
require_once __DIR__ . '/config.php';
requireLogin();
requireModule('doubletten');
require_once __DIR__ . '/layout.php';

function duplStatusBadge(string $status): string {
    $isOk = strtolower(trim($status)) === 'ok';
    $cls  = $isOk ? 'bg-success bg-opacity-10 text-success' : 'bg-danger bg-opacity-10 text-danger';
    return '<span class="badge ' . $cls . '">' . e($status) . '</span>';
}

function duplPagination(int $current, int $total, string $baseUrl): void {
    if ($total <= 1) return;
    $sep = strpos($baseUrl, '?') !== false ? '&' : '?';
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
    handleDuplDelete();
    exit;
}
if ($action === 'bulk_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    handleDuplBulkDelete();
    exit;
}
handleDuplList();

// ════════════════════════════════════════════════════════════════════════════
// DELETE
// ════════════════════════════════════════════════════════════════════════════
function handleDuplDelete(): void
{
    if (!verifyCsrf() || !canDelete()) {
        setFlash('danger', 'Keine Berechtigung oder ungültiges CSRF-Token.');
        header('Location: doublettenbereinigung.php');
        exit;
    }
    $uid     = (int)($_POST['uid'] ?? 0);
    $back    = $_POST['back'] ?? 'doublettenbereinigung.php';
    $safeBack = (strpos($back, 'doublettenbereinigung.php') === 0) ? $back : 'doublettenbereinigung.php';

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
function handleDuplBulkDelete(): void
{
    if (!verifyCsrf() || !canDelete()) {
        setFlash('danger', 'Keine Berechtigung oder ungültiges CSRF-Token.');
        header('Location: doublettenbereinigung.php');
        exit;
    }
    $uids = array_filter(array_map('intval', (array)($_POST['uids'] ?? [])), fn($u) => $u > 0);
    if (empty($uids)) {
        setFlash('warning', 'Keine UIDs übergeben.');
        header('Location: doublettenbereinigung.php');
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
    $back = $_POST['back'] ?? 'doublettenbereinigung.php';
    header('Location: ' . ((strpos($back, 'doublettenbereinigung.php') === 0) ? $back : 'doublettenbereinigung.php'));
    exit;
}

// ════════════════════════════════════════════════════════════════════════════
// LIST
// ════════════════════════════════════════════════════════════════════════════
function handleDuplList(): void
{
    $db      = getDb();
    $dupType = in_array($_GET['duptype'] ?? '', ['id']) ? 'id' : 'email';
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 15;
    $offset  = ($page - 1) * $perPage;

    $nameCmp = "
        (LOWER(TRIM(COALESCE(u1.firstname,''))) = LOWER(TRIM(COALESCE(u2.firstname,'')))
         AND LOWER(TRIM(COALESCE(u1.lastname,'')))  = LOWER(TRIM(COALESCE(u2.lastname,''))))
    ";

    if ($dupType === 'id') {
        $countSql = "
            SELECT COUNT(*) FROM user u1
            INNER JOIN user u2
                ON  u1.id = u2.id COLLATE utf8mb4_unicode_ci
                AND u1.uid < u2.uid
            WHERE u1.id IS NOT NULL AND u1.id != '' AND u1.id != '0'
        ";
        $dataSql = "
            SELECT
                u1.uid,        u1.id,        u1.firstname,  u1.lastname,
                u1.email,      u1.street,    u1.streetno,   u1.zipcode,
                u1.city,       u1.status,    u1.timestamp,  u1.protected_user,
                u2.uid AS uid2, u2.id AS id2, u2.firstname AS firstname2,
                u2.lastname AS lastname2,     u2.email AS email2,
                u2.street AS street2,         u2.streetno AS streetno2,
                u2.zipcode AS zipcode2,       u2.city AS city2,
                u2.status AS status2,         u2.timestamp AS timestamp2,
                u2.protected_user AS protected_user2,
                IF($nameCmp, 1, 0) AS name_match
            FROM user u1
            INNER JOIN user u2
                ON  u1.id = u2.id COLLATE utf8mb4_unicode_ci
                AND u1.uid < u2.uid
            WHERE u1.id IS NOT NULL AND u1.id != '' AND u1.id != '0'
            ORDER BY name_match DESC, u1.id, u1.uid
            LIMIT :lim OFFSET :off
        ";
    } else {
        $countSql = "
            SELECT COUNT(*) FROM user u1
            INNER JOIN user u2
                ON  u1.email = u2.email COLLATE utf8mb4_unicode_ci
                AND u1.uid < u2.uid
            WHERE u1.email IS NOT NULL AND u1.email != ''
        ";
        $dataSql = "
            SELECT
                u1.uid,        u1.id,        u1.firstname,  u1.lastname,
                u1.email,      u1.street,    u1.streetno,   u1.zipcode,
                u1.city,       u1.status,    u1.timestamp,  u1.protected_user,
                u2.uid AS uid2, u2.id AS id2, u2.firstname AS firstname2,
                u2.lastname AS lastname2,     u2.email AS email2,
                u2.street AS street2,         u2.streetno AS streetno2,
                u2.zipcode AS zipcode2,       u2.city AS city2,
                u2.status AS status2,         u2.timestamp AS timestamp2,
                u2.protected_user AS protected_user2,
                IF($nameCmp, 1, 0) AS name_match
            FROM user u1
            INNER JOIN user u2
                ON  u1.email = u2.email COLLATE utf8mb4_unicode_ci
                AND u1.uid < u2.uid
            WHERE u1.email IS NOT NULL AND u1.email != ''
            ORDER BY name_match DESC, u1.email, u1.uid
            LIMIT :lim OFFSET :off
        ";
    }

    $total      = (int)$db->query($countSql)->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));

    $stmt = $db->prepare($dataSql);
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', $offset,  PDO::PARAM_INT);
    $stmt->execute();
    $pairs = $stmt->fetchAll();

    // KIS lookup per pair (external DB, try/catch)
    $kisCache = [];
    if (hasModule('kis')) {
        foreach ($pairs as &$pair) {
            $cacheKey = ($dupType === 'id') ? $pair['id'] : $pair['email'];
            if (!array_key_exists($cacheKey, $kisCache)) {
                $kisCache[$cacheKey] = ($dupType === 'id')
                    ? duplKisById($cacheKey)
                    : duplKisByEmail($cacheKey);
            }
            $pair['_kis'] = $kisCache[$cacheKey];
        }
        unset($pair);
    }

    renderDuplList($pairs, $dupType, $page, $totalPages, $total);
}

function duplKisByEmail(string $email): ?array
{
    if ($email === '') return null;
    try {
        $db   = getKisDb();
        $stmt = $db->prepare(
            "SELECT `No_`, `First Name`, `Surname`, `E-Mail`, `Address`, `Address 2`, `Post Code`, `City`
             FROM `mitgliederliste` WHERE `E-Mail` = :e LIMIT 1"
        );
        $stmt->execute([':e' => $email]);
        return $stmt->fetch() ?: null;
    } catch (Throwable) {
        return null;
    }
}

function duplKisById(string $no): ?array
{
    if ($no === '' || $no === '0') return null;
    try {
        $db   = getKisDb();
        $stmt = $db->prepare(
            "SELECT `No_`, `First Name`, `Surname`, `E-Mail`, `Address`, `Address 2`, `Post Code`, `City`
             FROM `mitgliederliste` WHERE `No_` = :n LIMIT 1"
        );
        $stmt->execute([':n' => $no]);
        return $stmt->fetch() ?: null;
    } catch (Throwable) {
        return null;
    }
}

/** Score how closely a user record matches a KIS record (higher = better match). */
function duplKisScore(string $email, string $firstname, string $lastname, string $zipcode, string $city, ?array $kis): int
{
    if (!$kis) return 0;
    $score = 0;
    $kEmail = strtolower(trim($kis['E-Mail']     ?? ''));
    $kFirst = strtolower(trim($kis['First Name'] ?? ''));
    $kLast  = strtolower(trim($kis['Surname']    ?? ''));
    $kZip   = trim($kis['Post Code'] ?? '');
    $kCity  = strtolower(trim($kis['City']       ?? ''));
    if ($kEmail !== '' && strtolower(trim($email))     === $kEmail) $score += 3;
    if ($kFirst !== '' && strtolower(trim($firstname)) === $kFirst) $score += 2;
    if ($kLast  !== '' && strtolower(trim($lastname))  === $kLast)  $score += 2;
    if ($kZip   !== '' && trim($zipcode)               === $kZip)   $score += 1;
    if ($kCity  !== '' && strtolower(trim($city))      === $kCity)  $score += 1;
    return $score;
}

// ════════════════════════════════════════════════════════════════════════════
// RENDER
// ════════════════════════════════════════════════════════════════════════════
function renderDuplList(array $pairs, string $dupType, int $page, int $totalPages, int $total): void
{
    $backUrl = 'doublettenbereinigung.php?duptype=' . urlencode($dupType) . '&page=' . $page;
    layoutStart('Doublettenbereinigung', 'doublettenbereinigung', 'doubletten');
    ?>
    <style>
        .dupl-card {
            border: 1.5px solid #dee2e6;
            border-radius: 10px;
            padding: 1rem 1.1rem;
            background: #fff;
            height: 100%;
            position: relative;
            transition: border-color .15s, box-shadow .15s;
        }
        .dupl-card.selected {
            border-color: #0d6efd !important;
            background: rgba(13,110,253,.06);
        }
        .dupl-cb-wrap {
            position: absolute;
            top: .45rem;
            right: .5rem;
            z-index: 5;
            cursor: pointer;
        }
        .dupl-cb-wrap input { width: 1.1rem; height: 1.1rem; cursor: pointer; }
        #dupl-bulk-bar {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            z-index: 1050;
            background: #212529;
            color: #fff;
            padding: .65rem 1.5rem;
            display: none;
            align-items: center;
            gap: .75rem;
            box-shadow: 0 -2px 10px rgba(0,0,0,.25);
        }
        .dupl-card.clickable { cursor: pointer; }
        .dupl-card.clickable:hover {
            border-color: #dc3545;
            box-shadow: 0 4px 14px rgba(220,53,69,.13);
        }
        .dupl-card.clickable:hover .dupl-delete-hint { opacity: 1; }
        .dupl-card.protected { border-color: #adb5bd; background: #f8f9fa; cursor: not-allowed; }
        .dupl-card .dupl-uid { font-size:.74rem; color:#6c757d; font-family:monospace; }
        .dupl-card .dupl-name { font-size:1rem; font-weight:700; margin:.25rem 0 .1rem; }
        .dupl-card .dupl-email { font-size:.82rem; color:#495057; word-break:break-all; }
        .dupl-card .dupl-addr { font-size:.8rem; color:#6c757d; margin-top:.3rem; }
        .dupl-card .dupl-id  { font-size:.78rem; margin-top:.35rem; }
        .dupl-delete-hint {
            opacity: 0;
            transition: opacity .15s;
            font-size:.75rem;
            color: #dc3545;
            margin-top:.5rem;
        }
        .dupl-card.best-match {
            border-color: #0d6efd;
            border-width: 2.5px;
            box-shadow: 0 0 0 3px rgba(13,110,253,.10);
        }
        .dupl-card.best-match .dupl-match-label {
            display: inline-block;
            font-size: .68rem;
            color: #0d6efd;
            font-weight: 700;
            margin-bottom: .3rem;
        }
        .dupl-match-label { display: none; }
        .dupl-diff-val {
            background: rgba(255,193,7,.15);
            border-left: 2.5px solid #ffc107;
            padding-left: 4px;
            border-radius: 0 3px 3px 0;
            margin-left: -4px;
        }
        .dupl-card.kis-card { border-color: #d63384; background: #fff5fa; cursor: default; }
        .dupl-card.kis-card:hover { border-color: #d63384; box-shadow: none; }
        .dupl-card.kis-empty { background: #f8f9fa; border-style: dashed; cursor: default; }
        .dupl-separator {
            border-top: 2px solid #e9ecef;
            margin: 1.2rem 0;
        }
        .dupl-match-badge {
            font-size:.7rem;
            vertical-align: middle;
        }
    </style>

    <div class="d-flex align-items-center gap-3 mb-3 flex-wrap">
        <h5 class="mb-0 fw-bold">
            <i class="bi bi-copy me-2 text-danger"></i>Doublettenbereinigung
        </h5>
        <span class="text-muted small"><?= number_format($total, 0, ',', '.') ?> Doubletten-Paare</span>
    </div>

    <!-- Typ-Tabs -->
    <ul class="nav nav-tabs mb-4">
        <li class="nav-item">
            <a class="nav-link <?= $dupType === 'email' ? 'active' : '' ?>"
               href="doublettenbereinigung.php?duptype=email">
                <i class="bi bi-envelope me-1"></i>E-Mail-Doubletten
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $dupType === 'id' ? 'active' : '' ?>"
               href="doublettenbereinigung.php?duptype=id">
                <i class="bi bi-123 me-1"></i>ID-Doubletten
            </a>
        </li>
    </ul>

    <!-- ── Bulk-Aktionsleiste ─────────────────────────────────────────────── -->
    <div id="dupl-bulk-bar">
        <i class="bi bi-check2-square"></i>
        <span id="dupl-bulk-count" class="fw-semibold">0 ausgewählt</span>
        <button type="button" class="btn btn-sm btn-outline-light" onclick="duplClearAll()">
            <i class="bi bi-x-circle me-1"></i>Abwählen
        </button>
        <button type="button" class="btn btn-sm btn-danger ms-auto" onclick="duplOpenBulkModal()">
            <i class="bi bi-trash3 me-1"></i>Markierte löschen
        </button>
    </div>

    <?php if (empty($pairs)): ?>
    <div class="alert alert-success">
        <i class="bi bi-check-circle me-2"></i>
        Keine <?= $dupType === 'id' ? 'ID-' : 'E-Mail-' ?>Doubletten gefunden.
    </div>
    <?php else: ?>

    <?php $prevNameMatch = null; foreach ($pairs as $idx => $p): ?>
    <?php
        $nameMatch = (int)($p['name_match'] ?? 0);
        if ($prevNameMatch === null || $prevNameMatch !== $nameMatch): ?>
    <div class="d-flex align-items-center gap-2 my-3">
        <?php if ($nameMatch === 1): ?>
        <span class="badge bg-success"><i class="bi bi-check2 me-1"></i>Gleiche Namen</span>
        <?php else: ?>
        <span class="badge bg-secondary"><i class="bi bi-shuffle me-1"></i>Abweichende Namen</span>
        <?php endif; ?>
        <hr class="flex-grow-1 m-0">
    </div>
    <?php endif; $prevNameMatch = $nameMatch; ?>
    <?php
        $u1prot  = !empty($p['protected_user']);
        $u2prot  = !empty($p['protected_user2']);
        $kis     = $p['_kis'] ?? null;
        $name1   = trim(($p['firstname'] ?? '') . ' ' . ($p['lastname'] ?? ''));
        $name2   = trim(($p['firstname2'] ?? '') . ' ' . ($p['lastname2'] ?? ''));
        $street1 = trim(($p['street'] ?? '') . ' ' . ($p['streetno'] ?? ''));
        $place1  = trim(($p['zipcode'] ?? '') . ' ' . ($p['city'] ?? ''));
        $street2 = trim(($p['street2'] ?? '') . ' ' . ($p['streetno2'] ?? ''));
        $place2  = trim(($p['zipcode2'] ?? '') . ' ' . ($p['city2'] ?? ''));
        // KIS match scoring
        $score1  = duplKisScore($p['email'] ?? '', $p['firstname'] ?? '', $p['lastname'] ?? '', $p['zipcode'] ?? '', $p['city'] ?? '', $kis);
        $score2  = duplKisScore($p['email2'] ?? '', $p['firstname2'] ?? '', $p['lastname2'] ?? '', $p['zipcode2'] ?? '', $p['city2'] ?? '', $kis);
        $u1best  = $kis && $score1 > $score2;
        $u2best  = $kis && $score2 > $score1;
        // Diff flags vs KIS (only meaningful when KIS record exists)
        $cmp = fn($a,$b) => strtolower(trim($a)) !== strtolower(trim($b)) && trim($b) !== '';
        $d1_name    = $kis && ($cmp($p['firstname'] ?? '', $kis['First Name'] ?? '') || $cmp($p['lastname'] ?? '', $kis['Surname'] ?? ''));
        $d1_email   = $kis && $cmp($p['email'] ?? '',    $kis['E-Mail']     ?? '');
        $d1_street  = $kis && $cmp($street1,              $kis['Address']    ?? '');
        $d1_zipcode = $kis && $cmp($p['zipcode'] ?? '',   $kis['Post Code']  ?? '');
        $d1_city    = $kis && $cmp($p['city'] ?? '',      $kis['City']       ?? '');
        $d2_name    = $kis && ($cmp($p['firstname2'] ?? '', $kis['First Name'] ?? '') || $cmp($p['lastname2'] ?? '', $kis['Surname'] ?? ''));
        $d2_email   = $kis && $cmp($p['email2'] ?? '',    $kis['E-Mail']     ?? '');
        $d2_street  = $kis && $cmp($street2,               $kis['Address']    ?? '');
        $d2_zipcode = $kis && $cmp($p['zipcode2'] ?? '',   $kis['Post Code']  ?? '');
        $d2_city    = $kis && $cmp($p['city2'] ?? '',      $kis['City']       ?? '');
    ?>
    <div class="row g-3 mb-2 align-items-stretch">

        <!-- ── Datensatz 1 ── -->
        <div class="col-12 col-md-4">
            <?php if ($u1prot): ?>
            <div class="dupl-card protected h-100">
                <span class="badge bg-secondary mb-2"><i class="bi bi-lock me-1"></i>Geschützt</span>
            <?php else: ?>
            <div class="dupl-card clickable h-100 <?= $u1best ? 'best-match' : '' ?>"
                 onclick="openDeleteModal(<?= (int)$p['uid'] ?>, <?= htmlspecialchars(json_encode($name1), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($p['email'] ?? ''), ENT_QUOTES) ?>)">
                <label class="dupl-cb-wrap" onclick="event.stopPropagation()">
                    <input type="checkbox" class="form-check-input dupl-cb"
                           data-uid="<?= (int)$p['uid'] ?>"
                           data-name="<?= e($name1) ?>"
                           data-email="<?= e($p['email'] ?? '') ?>"
                           onchange="duplCbChange(this)">
                </label>
            <?php endif; ?>
                <?php if ($u1best): ?>
                <span class="dupl-match-label"><i class="bi bi-check-circle me-1"></i>Näher am KIS-Datensatz</span>
                <?php endif; ?>
                <div class="dupl-uid">
                    UID #<?= (int)$p['uid'] ?>
                    <?php if (($p['id'] ?? '') !== ''): ?>&nbsp;·&nbsp;ID: <?= e($p['id']) ?><?php endif; ?>
                    <?php if (!$u1prot): ?><span class="float-end text-danger"><i class="bi bi-trash3"></i></span><?php endif; ?>
                </div>
                <div class="dupl-name <?= $d1_name ? 'dupl-diff-val' : '' ?>"><?= e($name1 ?: '–') ?></div>
                <div class="dupl-email <?= $d1_email ? 'dupl-diff-val' : '' ?>"><i class="bi bi-envelope me-1"></i><?= e($p['email'] ?? '–') ?></div>
                <?php if ($street1 !== ''): ?>
                <div class="dupl-addr <?= $d1_street ? 'dupl-diff-val' : '' ?>"><i class="bi bi-geo-alt me-1"></i><?= e($street1) ?></div>
                <?php endif; ?>
                <?php if ($place1 !== ''): ?>
                <div class="dupl-addr <?= ($d1_zipcode || $d1_city) ? 'dupl-diff-val' : '' ?>" style="padding-left:1.1rem;"><?= e($place1) ?></div>
                <?php endif; ?>
                <div class="mt-2">
                    <?= duplStatusBadge($p['status'] ?? '') ?>
                    <span class="text-muted small ms-2"><?= e($p['timestamp'] ? date('d.m.Y', strtotime($p['timestamp'])) : '') ?></span>
                </div>
                <?php if (!$u1prot): ?>
                <div class="dupl-delete-hint"><i class="bi bi-trash3 me-1"></i>Klicken zum Löschen</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── Datensatz 2 (Doublette) ── -->
        <div class="col-12 col-md-4">
            <?php if ($u2prot): ?>
            <div class="dupl-card protected h-100">
                <span class="badge bg-secondary mb-2"><i class="bi bi-lock me-1"></i>Geschützt</span>
            <?php else: ?>
            <div class="dupl-card clickable h-100 <?= $u2best ? 'best-match' : '' ?>"
                 onclick="openDeleteModal(<?= (int)$p['uid2'] ?>, <?= htmlspecialchars(json_encode($name2), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($p['email2'] ?? ''), ENT_QUOTES) ?>)">
                <label class="dupl-cb-wrap" onclick="event.stopPropagation()">
                    <input type="checkbox" class="form-check-input dupl-cb"
                           data-uid="<?= (int)$p['uid2'] ?>"
                           data-name="<?= e($name2) ?>"
                           data-email="<?= e($p['email2'] ?? '') ?>"
                           onchange="duplCbChange(this)">
                </label>
            <?php endif; ?>
                <?php if ($u2best): ?>
                <span class="dupl-match-label"><i class="bi bi-check-circle me-1"></i>Näher am KIS-Datensatz</span>
                <?php endif; ?>
                <div class="dupl-uid">
                    UID #<?= (int)$p['uid2'] ?>
                    <?php if (($p['id2'] ?? '') !== ''): ?>&nbsp;·&nbsp;ID: <?= e($p['id2']) ?><?php endif; ?>
                    <?php if (!$u2prot): ?><span class="float-end text-danger"><i class="bi bi-trash3"></i></span><?php endif; ?>
                    <span class="badge bg-warning text-dark dupl-match-badge ms-1">
                        <?= $dupType === 'id' ? 'gleiche ID' : 'gleiche E-Mail' ?>
                    </span>
                </div>
                <div class="dupl-name <?= $d2_name ? 'dupl-diff-val' : '' ?>"><?= e($name2 ?: '–') ?></div>
                <div class="dupl-email <?= $d2_email ? 'dupl-diff-val' : '' ?>"><i class="bi bi-envelope me-1"></i><?= e($p['email2'] ?? '–') ?></div>
                <?php if ($street2 !== ''): ?>
                <div class="dupl-addr <?= $d2_street ? 'dupl-diff-val' : '' ?>"><i class="bi bi-geo-alt me-1"></i><?= e($street2) ?></div>
                <?php endif; ?>
                <?php if ($place2 !== ''): ?>
                <div class="dupl-addr <?= ($d2_zipcode || $d2_city) ? 'dupl-diff-val' : '' ?>" style="padding-left:1.1rem;"><?= e($place2) ?></div>
                <?php endif; ?>
                <div class="mt-2">
                    <?= duplStatusBadge($p['status2'] ?? '') ?>
                    <span class="text-muted small ms-2"><?= e($p['timestamp2'] ? date('d.m.Y', strtotime($p['timestamp2'])) : '') ?></span>
                </div>
                <?php if (!$u2prot): ?>
                <div class="dupl-delete-hint"><i class="bi bi-trash3 me-1"></i>Klicken zum Löschen</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── KIS-Datensatz ── -->
        <div class="col-12 col-md-4">
            <?php if ($kis): ?>
            <div class="dupl-card kis-card h-100">
                <div class="dupl-uid">
                    <span class="badge bg-danger" style="font-size:.68rem;">KIS</span>
                    &nbsp;No_: <code><?= e($kis['No_'] ?? '') ?></code>
                </div>
                <div class="dupl-name">
                    <?= e(trim(($kis['First Name'] ?? '') . ' ' . ($kis['Surname'] ?? '')) ?: '–') ?>
                </div>
                <div class="dupl-email"><i class="bi bi-envelope me-1"></i><?= e($kis['E-Mail'] ?? '–') ?></div>
                <?php
                    $kisStreet = trim(($kis['Address']   ?? '') . (($kis['Address 2'] ?? '') !== '' ? ' · ' . $kis['Address 2'] : ''));
                    $kisPlace  = trim(($kis['Post Code'] ?? '') . ' ' . ($kis['City'] ?? ''));
                ?>
                <?php if ($kisStreet !== '' || $kisPlace !== ''): ?>
                <div class="dupl-addr">
                    <i class="bi bi-geo-alt me-1"></i><?php
                    if ($kisStreet !== '' && $kisPlace !== '') {
                        echo e($kisStreet) . ', ' . e($kisPlace);
                    } elseif ($kisStreet !== '') {
                        echo e($kisStreet);
                    } else {
                        echo e($kisPlace);
                    }
                    ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($kis['No_'])): ?>
                <div class="mt-2">
                    <a href="kis.php?action=view&no=<?= urlencode($kis['No_']) ?>"
                       class="btn btn-outline-danger btn-sm py-0 px-2" style="font-size:.75rem;"
                       onclick="event.stopPropagation()">
                        <i class="bi bi-box-arrow-up-right me-1"></i>In KIS öffnen
                    </a>
                </div>
                <?php endif; ?>
            </div>
            <?php elseif (hasModule('kis')): ?>
            <div class="dupl-card kis-empty h-100 d-flex align-items-center justify-content-center text-center">
                <div class="text-muted small">
                    <i class="bi bi-database-x d-block mb-1" style="font-size:1.4rem;"></i>
                    Kein KIS-Eintrag gefunden
                </div>
            </div>
            <?php else: ?>
            <div class="dupl-card kis-empty h-100 d-flex align-items-center justify-content-center text-center">
                <div class="text-muted small">
                    <i class="bi bi-database-slash d-block mb-1" style="font-size:1.4rem;"></i>
                    KIS nicht verfügbar
                </div>
            </div>
            <?php endif; ?>
        </div>

    </div><!-- /row -->

    <?php if ($idx < count($pairs) - 1): ?>
    <div class="dupl-separator"></div>
    <?php endif; ?>
    <?php endforeach; ?>

    <!-- Paginierung -->
    <?php duplPagination($page, $totalPages, "doublettenbereinigung.php?duptype={$dupType}"); ?>

    <?php endif; /* empty pairs */ ?>

    <!-- ── Lösch-Modal ─────────────────────────────────────────────────── -->
    <div class="modal fade" id="duplDeleteModal" tabindex="-1">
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
                        <div class="fw-semibold" id="del-name">—</div>
                        <div class="small text-muted" id="del-email">—</div>
                        <div class="small text-muted mt-1">UID: <code id="del-uid">—</code></div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="doublettenbereinigung.php?action=delete" class="d-inline" id="duplDeleteForm">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="uid"        id="del-uid-input" value="">
                        <input type="hidden" name="back"       value="<?= e($backUrl) ?>">
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-trash3 me-1"></i>Endgültig löschen
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Bulk-Lösch-Modal ───────────────────────────────────────────────── -->
    <div class="modal fade" id="duplBulkDeleteModal" tabindex="-1">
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
                    <div id="dupl-bulk-list" class="rounded"
                         style="background:#f8f9fa;border:1px solid #dee2e6;max-height:260px;overflow-y:auto;font-size:.85rem;">
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="doublettenbereinigung.php?action=bulk_delete" id="duplBulkForm" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="back" value="<?= e($backUrl) ?>">
                        <div id="dupl-bulk-uid-inputs"></div>
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-trash3 me-1"></i>Alle löschen
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script>
    function openDeleteModal(uid, name, email) {
        document.getElementById('del-uid').textContent   = uid;
        document.getElementById('del-name').textContent  = name || '(kein Name)';
        document.getElementById('del-email').textContent = email || '(keine E-Mail)';
        document.getElementById('del-uid-input').value   = uid;
        new bootstrap.Modal(document.getElementById('duplDeleteModal')).show();
    }

    const _duplSel = new Map(); // uid → {name, email}

    function duplCbChange(cb) {
        const uid  = cb.dataset.uid;
        const card = cb.closest('.dupl-card');
        if (cb.checked) {
            _duplSel.set(uid, {name: cb.dataset.name, email: cb.dataset.email});
            card.classList.add('selected');
        } else {
            _duplSel.delete(uid);
            card.classList.remove('selected');
        }
        _duplUpdateBar();
    }

    function duplClearAll() {
        _duplSel.clear();
        document.querySelectorAll('.dupl-cb').forEach(cb => {
            cb.checked = false;
            cb.closest('.dupl-card')?.classList.remove('selected');
        });
        _duplUpdateBar();
    }

    function _duplUpdateBar() {
        const n   = _duplSel.size;
        const bar = document.getElementById('dupl-bulk-bar');
        document.getElementById('dupl-bulk-count').textContent = n + ' ausgewählt';
        bar.style.display = n > 0 ? 'flex' : 'none';
    }

    function duplOpenBulkModal() {
        const list   = document.getElementById('dupl-bulk-list');
        const inputs = document.getElementById('dupl-bulk-uid-inputs');
        list.innerHTML = '';
        inputs.innerHTML = '';
        _duplSel.forEach(({name, email}, uid) => {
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
        new bootstrap.Modal(document.getElementById('duplBulkDeleteModal')).show();
    }
    </script>
    <?php
    layoutEnd();
}
