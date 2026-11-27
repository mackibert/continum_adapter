<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/beauftragte_jahr.php';

requireLogin();
$baYear = baSelectedYear();

$action = $_GET['action'] ?? 'list';
$db     = getDb();

// ── CSRF guard ──────────────────────────────────────────────────────────────
function baVerifyCsrf(): void {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiger Sicherheits-Token. Bitte Seite neu laden.');
        header('Location: beauftragte.php');
        exit;
    }
}

// ── Status badge ─────────────────────────────────────────────────────────────
function baStatusBadge(string $s): string {
    return match (strtolower(trim($s))) {
        'ok', 'active'    => '<span class="badge bg-success">OK</span>',
        'inactive', 'off' => '<span class="badge bg-secondary">Inaktiv</span>',
        ''                => '<span class="text-muted">–</span>',
        default           => '<span class="badge bg-warning text-dark">' . e($s) . '</span>',
    };
}

// ── POST data extractor ───────────────────────────────────────────────────────
function baExtractPost(): array {
    $fields = [
        'baid','memberid','salutation','title','firstname','lastname',
        'company1','company2','zipcode','city','street','streetno',
        'phone','fax','mobile','email','country','password',
        'role','status','userid','addressaddition','maincontact','plzliste',
    ];
    $d = [];
    foreach ($fields as $f) { $d[$f] = trim($_POST[$f] ?? ''); }
    return $d;
}

switch ($action) {
    case 'create': handleBaCreate($db); break;
    case 'edit':   handleBaEdit($db);   break;
    case 'delete': handleBaDelete($db); break;
    case 'view':   handleBaView($db);   break;
    default:       handleBaList($db);
}

// ════════════════════════════════════════════════════════════════════════════
// LIST
// ════════════════════════════════════════════════════════════════════════════
function handleBaList(PDO $db): void
{
    $q       = trim($_GET['q'] ?? '');
    $field   = $_GET['field'] ?? 'all';
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 50;
    $offset  = ($page - 1) * $perPage;

    $allowedFields = ['baid','memberid','firstname','lastname','email','city'];
    $where  = '1=1';
    $params = [];

    if ($q !== '') {
        if ($field !== 'all' && in_array($field, $allowedFields, true)) {
            $where .= " AND `{$field}` LIKE :q";
            $params[':q'] = '%' . $q . '%';
        } else {
            $where .= " AND (baid LIKE :q OR memberid LIKE :q2 OR firstname LIKE :q3
                          OR lastname LIKE :q4 OR email LIKE :q5 OR city LIKE :q6)";
            $params[':q']  = '%' . $q . '%';
            $params[':q2'] = '%' . $q . '%';
            $params[':q3'] = '%' . $q . '%';
            $params[':q4'] = '%' . $q . '%';
            $params[':q5'] = '%' . $q . '%';
            $params[':q6'] = '%' . $q . '%';
        }
    }

    $cs = $db->prepare("SELECT COUNT(*) FROM ba WHERE {$where}");
    $cs->execute($params);
    $total      = (int)$cs->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));

    $stmt = $db->prepare(
        "SELECT baid, memberid, salutation, title, firstname, lastname,
                company1, city, email, phone, mobile, role, status, maincontact
         FROM ba WHERE {$where}
         ORDER BY lastname, firstname
         LIMIT :lim OFFSET :off"
    );
    foreach ($params as $k => $v) { $stmt->bindValue($k, $v); }
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', $offset,  PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $baseUrl = 'beauftragte.php?action=list&q=' . urlencode($q) . '&field=' . urlencode($field);

    layoutStart('Beauftragte', 'beauftragte', 'beauftragte');
    baYearSelect($db);
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="mb-0"><i class="bi bi-person-badge me-2 text-danger"></i>Beauftragte</h5>
            <small class="text-muted"><?= number_format($total, 0, ',', '.') ?> Einträge insgesamt</small>
        </div>
        <?php if (isAdmin()): ?>
        <a href="beauftragte_dokumentation.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-journal-text me-1"></i>Mitgliedsnummer-Dokumentation</a>
        <a href="beauftragte.php?action=create" class="btn btn-primary btn-sm">
            <i class="bi bi-person-plus me-1"></i>Neuer Beauftragter
        </a>
        <?php endif; ?>
    </div>

    <!-- Search bar -->
    <div class="card mb-3">
        <div class="card-body py-2">
            <form method="GET" action="beauftragte.php" class="row g-2 align-items-end">
                <input type="hidden" name="action" value="list">
                <div class="col-md-6">
                    <input type="text" name="q" class="form-control form-control-sm"
                           placeholder="Suchen…" value="<?= e($q) ?>" autofocus>
                </div>
                <div class="col-md-3">
                    <select name="field" class="form-select form-select-sm">
                        <option value="all">Alle Felder</option>
                        <?php foreach ([
                            'baid'      => 'BAID',
                            'memberid'  => 'Mitglieds-ID',
                            'firstname' => 'Vorname',
                            'lastname'  => 'Nachname',
                            'email'     => 'E-Mail',
                            'city'      => 'Stadt',
                        ] as $v => $l): ?>
                        <option value="<?= $v ?>" <?= $field === $v ? 'selected' : '' ?>><?= $l ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button class="btn btn-primary btn-sm"><i class="bi bi-search me-1"></i>Suchen</button>
                    <?php if ($q !== ''): ?>
                    <a href="beauftragte.php" class="btn btn-outline-secondary btn-sm">Zurücksetzen</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Table -->
    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">BAID</th>
                        <th>Mitgl.-ID</th>
                        <th>Name</th>
                        <th>Firma</th>
                        <th>Stadt</th>
                        <th>E-Mail</th>
                        <th>Telefon</th>
                        <th>Rolle</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="10" class="text-center text-muted py-4">Keine Einträge gefunden.</td></tr>
                <?php else: ?>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="ps-3"><code><?= e($r['baid']) ?></code></td>
                        <td>
                            <?php if ($r['memberid'] !== ''): ?>
                            <a href="index.php?action=search&q=<?= urlencode($r['memberid']) ?>&field=id"
                               class="text-decoration-none small"><?= e($r['memberid']) ?></a>
                            <?php else: ?><span class="text-muted">–</span><?php endif; ?>
                        </td>
                        <td><?= e(trim(
                            ($r['salutation'] !== '' ? $r['salutation'] . ' ' : '') .
                            ($r['title'] !== ''      ? $r['title'] . ' '      : '') .
                            $r['firstname'] . ' ' . $r['lastname']
                        )) ?></td>
                        <td><small class="text-muted"><?= e($r['company1']) ?></small></td>
                        <td><?= e($r['city']) ?></td>
                        <td><small data-email="<?= e($r['email']) ?>"><?= e($r['email']) ?></small></td>
                        <td><small class="text-muted"><?= e($r['phone'] !== '' ? $r['phone'] : $r['mobile']) ?></small></td>
                        <td><small class="text-muted"><?= e($r['role']) ?></small></td>
                        <td><?= baStatusBadge($r['status'] ?? '') ?></td>
                        <td class="text-end pe-3">
                            <a href="beauftragte.php?action=view&baid=<?= urlencode($r['baid']) ?>"
                               class="btn btn-outline-primary btn-action">Details</a>
                            <?php if (isAdmin()): ?>
                            <a href="beauftragte.php?action=edit&baid=<?= urlencode($r['baid']) ?>"
                               class="btn btn-outline-warning btn-action">Bearbeiten</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
    <nav class="mt-3">
        <ul class="pagination pagination-sm justify-content-center">
            <?php if ($page > 1): ?>
            <li class="page-item"><a class="page-link" href="<?= $baseUrl ?>&page=<?= $page - 1 ?>">&laquo;</a></li>
            <?php endif; ?>
            <?php
            $start = max(1, $page - 3);
            $end   = min($totalPages, $page + 3);
            if ($start > 1):  ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif;
            for ($p = $start; $p <= $end; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= $baseUrl ?>&page=<?= $p ?>"><?= $p ?></a>
            </li>
            <?php endfor;
            if ($end < $totalPages): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif;
            ?>
            <?php if ($page < $totalPages): ?>
            <li class="page-item"><a class="page-link" href="<?= $baseUrl ?>&page=<?= $page + 1 ?>">&raquo;</a></li>
            <?php endif; ?>
        </ul>
    </nav>
    <?php endif; ?>
    <?php
    layoutEnd();
}

// ════════════════════════════════════════════════════════════════════════════
// VIEW
// ════════════════════════════════════════════════════════════════════════════
function handleBaView(PDO $db): void
{
    global $baYear;

    $baid = trim($_GET['baid'] ?? '');
    $stmt = $db->prepare("SELECT * FROM ba WHERE baid = :baid LIMIT 1");
    $stmt->execute([':baid' => $baid]);
    $r = $stmt->fetch();
    if (!$r) {
        setFlash('danger', 'Beauftragter nicht gefunden.');
        header('Location: beauftragte.php');
        exit;
    }

    $baActions  = [];
    $baBaskets  = [];
    $matEntries = [];
    if ($r['memberid'] !== '') {
        try {
            $columns = $db->query('SHOW COLUMNS FROM `baaction`')->fetchAll(PDO::FETCH_COLUMN);
            $params = [':mid' => $r['memberid']];
            $yearPredicate = baYearPredicate('baaction', $columns, $baYear, $params);
            $s2 = $db->prepare("SELECT * FROM baaction WHERE memberid = :mid{$yearPredicate} ORDER BY id DESC LIMIT 100");
            $s2->execute($params);
            $baActions = $s2->fetchAll();
        } catch (Throwable $e) {}
        try {
            $columns = $db->query('SHOW COLUMNS FROM `babaskets`')->fetchAll(PDO::FETCH_COLUMN);
            $params = [':mid' => $r['memberid']];
            $yearPredicate = baYearPredicate('babaskets', $columns, $baYear, $params);
            $s3 = $db->prepare("SELECT * FROM babaskets WHERE memberid = :mid{$yearPredicate} ORDER BY id DESC LIMIT 200");
            $s3->execute($params);
            $baBaskets = $s3->fetchAll();
        } catch (Throwable $e) {}
    }
    if ($r['email'] !== '') {
        try {
            $columns = $db->query('SHOW COLUMNS FROM `aktionspartner_bestellung`')->fetchAll(PDO::FETCH_COLUMN);
            $params = [':email' => $r['email']];
            $yearPredicate = baYearPredicate('aktionspartner_bestellung', $columns, $baYear, $params);
            $s4 = $db->prepare(
                "SELECT * FROM aktionspartner_bestellung WHERE email = :email{$yearPredicate} ORDER BY id DESC LIMIT 50"
            );
            $s4->execute($params);
            $matEntries = $s4->fetchAll();
        } catch (Throwable $e) {}
    }

    $fullName = trim(
        ($r['salutation'] !== '' ? $r['salutation'] . ' ' : '') .
        ($r['title'] !== ''      ? $r['title'] . ' '      : '') .
        $r['firstname'] . ' ' . $r['lastname']
    );

    layoutStart('Beauftragter: ' . $fullName, 'beauftragte', 'beauftragte');
    baYearSelect($db);
    ?>
    <div class="mb-3 d-flex gap-2 flex-wrap">
        <a href="beauftragte.php" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Zurück
        </a>
        <?php if (isAdmin()): ?>
        <a href="beauftragte.php?action=edit&baid=<?= urlencode($r['baid']) ?>"
           class="btn btn-sm btn-warning"><i class="bi bi-pencil me-1"></i>Bearbeiten</a>
        <button class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#deleteModal">
            <i class="bi bi-trash me-1"></i>Löschen
        </button>
        <?php endif; ?>
        <?php if ($r['memberid'] !== ''): ?>
        <?php if (isAdmin()): ?><a href="beauftragte_dokumentation.php?memberid=<?= urlencode($r['memberid']) ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-journal-text me-1"></i>Dokumentation</a><?php endif; ?>
        <a href="index.php?action=search&q=<?= urlencode($r['memberid']) ?>&field=id"
           class="btn btn-sm btn-outline-info">
            <i class="bi bi-person me-1"></i>Mitglied anzeigen
        </a>
        <a href="history.php?q=<?= urlencode($r['email']) ?>&field=email"
           class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-diagram-3 me-1"></i>Deep-Dive
        </a>
        <?php endif; ?>
    </div>

    <div class="row g-3">
        <!-- Person -->
        <div class="col-md-6">
            <div class="form-section h-100">
                <h6><i class="bi bi-person me-2"></i>Person</h6>
                <dl class="row mb-0" style="font-size:.9rem;">
                    <dt class="col-5 text-muted">BAID</dt>
                    <dd class="col-7"><code><?= e($r['baid']) ?></code></dd>
                    <dt class="col-5 text-muted">Mitglieds-ID</dt>
                    <dd class="col-7"><?= $r['memberid'] !== '' ? e($r['memberid']) : '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">Anrede</dt>
                    <dd class="col-7"><?= $r['salutation'] !== '' ? e($r['salutation']) : '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">Titel</dt>
                    <dd class="col-7"><?= $r['title'] !== '' ? e($r['title']) : '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">Vorname</dt>
                    <dd class="col-7"><?= e($r['firstname']) ?></dd>
                    <dt class="col-5 text-muted">Nachname</dt>
                    <dd class="col-7"><?= e($r['lastname']) ?></dd>
                    <dt class="col-5 text-muted">Hauptkontakt</dt>
                    <dd class="col-7"><?= $r['maincontact'] !== '' ? e($r['maincontact']) : '<span class="text-muted">–</span>' ?></dd>
                </dl>
            </div>
        </div>

        <!-- Firma -->
        <div class="col-md-6">
            <div class="form-section h-100">
                <h6><i class="bi bi-building me-2"></i>Firma</h6>
                <dl class="row mb-0" style="font-size:.9rem;">
                    <dt class="col-5 text-muted">Firma 1</dt>
                    <dd class="col-7"><?= $r['company1'] !== '' ? e($r['company1']) : '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">Firma 2</dt>
                    <dd class="col-7"><?= $r['company2'] !== '' ? e($r['company2']) : '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">Adresszusatz</dt>
                    <dd class="col-7"><?= $r['addressaddition'] !== '' ? e($r['addressaddition']) : '<span class="text-muted">–</span>' ?></dd>
                </dl>
            </div>
        </div>

        <!-- Adresse -->
        <div class="col-md-6">
            <div class="form-section h-100">
                <h6><i class="bi bi-geo-alt me-2"></i>Adresse</h6>
                <dl class="row mb-0" style="font-size:.9rem;">
                    <dt class="col-5 text-muted">Straße / Nr.</dt>
                    <dd class="col-7"><?= e(trim($r['street'] . ' ' . $r['streetno'])) ?: '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">PLZ / Stadt</dt>
                    <dd class="col-7"><?= e(trim($r['zipcode'] . ' ' . $r['city'])) ?: '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">Land</dt>
                    <dd class="col-7"><?= $r['country'] !== '' ? e($r['country']) : '<span class="text-muted">–</span>' ?></dd>
                    <?php if ($r['plzliste'] !== ''): ?>
                    <dt class="col-5 text-muted">PLZ-Liste</dt>
                    <dd class="col-7"><small class="text-muted"><?= e($r['plzliste']) ?></small></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </div>

        <!-- Kontakt -->
        <div class="col-md-6">
            <div class="form-section h-100">
                <h6><i class="bi bi-telephone me-2"></i>Kontakt</h6>
                <dl class="row mb-0" style="font-size:.9rem;">
                    <dt class="col-5 text-muted">E-Mail</dt>
                    <dd class="col-7">
                        <?php if ($r['email'] !== ''): ?>
                        <a href="mailto:<?= e($r['email']) ?>" data-email="<?= e($r['email']) ?>"><?= e($r['email']) ?></a>
                        <?php else: ?><span class="text-muted">–</span><?php endif; ?>
                    </dd>
                    <dt class="col-5 text-muted">Telefon</dt>
                    <dd class="col-7"><?= $r['phone'] !== '' ? e($r['phone']) : '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">Fax</dt>
                    <dd class="col-7"><?= $r['fax'] !== '' ? e($r['fax']) : '<span class="text-muted">–</span>' ?></dd>
                    <dt class="col-5 text-muted">Mobil</dt>
                    <dd class="col-7"><?= $r['mobile'] !== '' ? e($r['mobile']) : '<span class="text-muted">–</span>' ?></dd>
                </dl>
            </div>
        </div>

        <!-- System -->
        <div class="col-12">
            <div class="form-section">
                <h6><i class="bi bi-gear me-2"></i>System</h6>
                <div class="row g-3" style="font-size:.9rem;">
                    <dl class="col-md-3 mb-0">
                        <dt class="text-muted">Rolle</dt>
                        <dd><?= $r['role'] !== '' ? e($r['role']) : '<span class="text-muted">–</span>' ?></dd>
                    </dl>
                    <dl class="col-md-3 mb-0">
                        <dt class="text-muted">Status</dt>
                        <dd><?= baStatusBadge($r['status'] ?? '') ?></dd>
                    </dl>
                    <dl class="col-md-3 mb-0">
                        <dt class="text-muted">User-ID</dt>
                        <dd><?= $r['userid'] !== '' ? e($r['userid']) : '<span class="text-muted">–</span>' ?></dd>
                    </dl>
                    <dl class="col-md-3 mb-0">
                        <dt class="text-muted">Passwort gesetzt</dt>
                        <dd><?= $r['password'] !== '' ? '<span class="badge bg-success">Ja</span>' : '<span class="badge bg-secondary">Nein</span>' ?></dd>
                    </dl>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Aktionen (baaction) ───────────────────────────────────────── -->
    <?php if (!empty($baActions)): ?>
    <?php $baCols = array_keys($baActions[0]); ?>
    <div class="card mt-4">
        <div class="card-header py-2 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-baaction" aria-expanded="true">
            <span class="fw-semibold">
                <i class="bi bi-lightning me-2"></i>Aktionen
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= count($baActions) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse show" id="section-baaction">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0" style="font-size:.82rem;">
                <thead class="table-light">
                    <tr><?php foreach ($baCols as $col): ?><th><?= e($col) ?></th><?php endforeach; ?></tr>
                </thead>
                <tbody>
                <?php foreach ($baActions as $ba): ?>
                <tr>
                    <?php foreach ($baCols as $col): ?>
                    <td class="text-nowrap"><?= e((string)($ba[$col] ?? '')) ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── Bestellte Artikel (babaskets) ─────────────────────────────── -->
    <?php if (!empty($baBaskets)): ?>
    <?php
        $bbCols = array_keys($baBaskets[0]);
        $bbDateCol = null;
        foreach (['bestelldatum','datum','date','timestamp','created_at'] as $try) {
            if (in_array($try, $bbCols, true)) { $bbDateCol = $try; break; }
        }
        $bbByDate = [];
        foreach ($baBaskets as $bb) {
            $dKey = $bbDateCol ? substr((string)($bb[$bbDateCol] ?? ''), 0, 10) : 'Unbekannt';
            $bbByDate[$dKey][] = $bb;
        }
        $bbShowCols = array_values(array_filter($bbCols, fn($c) => !in_array($c, ['memberid','id'], true)));
    ?>
    <div class="card mt-3">
        <div class="card-header py-2 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-babaskets" aria-expanded="true">
            <span class="fw-semibold">
                <i class="bi bi-cart me-2"></i>Bestellte Artikel
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= count($baBaskets) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse show" id="section-babaskets">
        <div class="card-body p-0">
            <?php foreach ($bbByDate as $dKey => $bbGroup): ?>
            <div class="px-3 pt-3 pb-1">
                <small class="fw-semibold text-muted">
                    <i class="bi bi-calendar-date me-1"></i><?= e($dKey) ?>
                    <span class="badge bg-secondary bg-opacity-10 text-secondary ms-1"><?= count($bbGroup) ?> Artikel</span>
                </small>
            </div>
            <div class="table-responsive">
            <table class="table table-sm mb-2" style="font-size:.82rem;">
                <thead class="table-light">
                    <tr><?php foreach ($bbShowCols as $c): ?><th><?= e($c) ?></th><?php endforeach; ?></tr>
                </thead>
                <tbody>
                <?php foreach ($bbGroup as $bb): ?>
                <tr>
                    <?php foreach ($bbShowCols as $c): ?>
                    <td><?= e((string)($bb[$c] ?? '')) ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endforeach; ?>
        </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── Materialanforderungen ─────────────────────────────────────── -->
    <?php if (!empty($matEntries)): ?>
    <?php
        $mCols    = array_keys($matEntries[0]);
        $mDateCol = null;
        foreach (['timestamp','created_at','bestelldatum','datum','date'] as $try) {
            if (in_array($try, $mCols, true)) { $mDateCol = $try; break; }
        }
        $mStatCol = null;
        foreach (['status','bestellstatus','state'] as $try) {
            if (in_array($try, $mCols, true)) { $mStatCol = $try; break; }
        }
        $mItemCol = null;
        foreach (['artikel','bezeichnung','name','produkt','bestellung','item'] as $try) {
            if (in_array($try, $mCols, true)) { $mItemCol = $try; break; }
        }
    ?>
    <div class="card mt-3">
        <div class="card-header py-2 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-mat" aria-expanded="true">
            <span class="fw-semibold">
                <i class="bi bi-box-seam me-2"></i>Materialanforderungen
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= count($matEntries) ?></span>
            </span>
            <div class="d-flex gap-2 align-items-center" onclick="event.stopPropagation()">
                <a href="materialanforderungen.php?email=<?= urlencode($r['email']) ?>"
                   class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:.75rem;">
                    <i class="bi bi-box-arrow-up-right me-1"></i>Alle anzeigen
                </a>
                <i class="bi bi-chevron-down"></i>
            </div>
        </div>
        <div class="collapse show" id="section-mat">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0" style="font-size:.82rem;">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3" style="width:55px;">ID</th>
                        <?php if ($mDateCol): ?><th style="width:110px;">Datum</th><?php endif; ?>
                        <?php if ($mItemCol): ?><th>Artikel</th><?php endif; ?>
                        <?php if ($mStatCol): ?><th style="width:110px;">Status</th><?php endif; ?>
                        <th style="width:70px;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($matEntries as $me):
                    $meId  = (int)($me['id'] ?? 0);
                    $meUrl = 'materialanforderungen.php?action=view&id=' . $meId
                           . '&back=' . urlencode('beauftragte.php?action=view&baid=' . urlencode($r['baid']));
                ?>
                <tr style="cursor:pointer" onclick="window.location.href='<?= $meUrl ?>'">
                    <td class="ps-3"><code><?= $meId ?></code></td>
                    <?php if ($mDateCol): ?>
                    <td class="text-muted text-nowrap"><?= e($me[$mDateCol] ? date('d.m.Y', strtotime((string)$me[$mDateCol])) : '–') ?></td>
                    <?php endif; ?>
                    <?php if ($mItemCol): ?>
                    <td><?= e(mb_strimwidth((string)($me[$mItemCol] ?? ''), 0, 60, '…')) ?></td>
                    <?php endif; ?>
                    <?php if ($mStatCol): ?>
                    <td><?php
                        $sv = (string)($me[$mStatCol] ?? '');
                        $lc = strtolower($sv);
                        $bc = match(true) {
                            in_array($lc, ['ok','done','erledigt','versendet','sent'], true) => 'bg-success',
                            in_array($lc, ['offen','new','neu','pending'], true)             => 'bg-primary',
                            in_array($lc, ['fehler','error','storniert'], true)              => 'bg-danger',
                            default                                                           => 'bg-secondary',
                        };
                        echo $sv !== '' ? '<span class="badge '.$bc.'">'.e($sv).'</span>' : '<span class="text-muted">—</span>';
                    ?></td>
                    <?php endif; ?>
                    <td class="text-end pe-2">
                        <a href="<?= $meUrl ?>" class="btn btn-outline-primary btn-sm py-0 px-1"
                           style="font-size:.72rem;" onclick="event.stopPropagation()">
                            <i class="bi bi-eye"></i>
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if (isAdmin()): ?>
    <!-- Delete confirmation modal -->
    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-danger">
                        <i class="bi bi-exclamation-triangle me-2"></i>Löschen bestätigen
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    Beauftragten <strong><?= e($fullName) ?></strong>
                    (BAID: <code><?= e($r['baid']) ?></code>) wirklich löschen?
                    Diese Aktion kann nicht rückgängig gemacht werden.
                </div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="beauftragte.php?action=delete">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="baid" value="<?= e($r['baid']) ?>">
                        <button type="submit" class="btn btn-danger">Endgültig löschen</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php
    layoutEnd();
}

// ════════════════════════════════════════════════════════════════════════════
// FORM (shared by CREATE + EDIT)
// ════════════════════════════════════════════════════════════════════════════
function renderBaForm(array $d, bool $isEdit): void
{
    $baid = $d['baid'] ?? '';
    ?>
    <form method="POST"
          action="beauftragte.php?action=<?= $isEdit ? 'edit' : 'create' ?>"
          novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <?php if ($isEdit): ?>
        <input type="hidden" name="baid_original" value="<?= e($baid) ?>">
        <?php endif; ?>

        <!-- Grunddaten -->
        <div class="form-section">
            <h6><i class="bi bi-person me-2"></i>Grunddaten</h6>
            <div class="row g-3">
                <div class="col-md-2">
                    <label class="form-label fw-semibold">BAID <span class="text-danger">*</span></label>
                    <input type="text" name="baid" class="form-control"
                           value="<?= e($baid) ?>" maxlength="3" required
                           <?= $isEdit ? 'readonly' : 'placeholder="z.B. A01"' ?>>
                    <?php if (!$isEdit): ?><div class="form-text">3 Zeichen</div><?php endif; ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Mitglieds-ID</label>
                    <input type="text" name="memberid" class="form-control"
                           value="<?= e($d['memberid'] ?? '') ?>" maxlength="7">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Anrede</label>
                    <select name="salutation" class="form-select">
                        <option value="">–</option>
                        <?php foreach (['H' => 'Herr', 'F' => 'Frau', 'D' => 'Divers'] as $v => $l): ?>
                        <option value="<?= $v ?>" <?= ($d['salutation'] ?? '') === $v ? 'selected' : '' ?>>
                            <?= $l ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-semibold">Titel</label>
                    <input type="text" name="title" class="form-control"
                           value="<?= e($d['title'] ?? '') ?>" maxlength="20">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Vorname <span class="text-danger">*</span></label>
                    <input type="text" name="firstname" class="form-control"
                           value="<?= e($d['firstname'] ?? '') ?>" maxlength="30" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Nachname <span class="text-danger">*</span></label>
                    <input type="text" name="lastname" class="form-control"
                           value="<?= e($d['lastname'] ?? '') ?>" maxlength="30" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Hauptkontakt</label>
                    <input type="text" name="maincontact" class="form-control"
                           value="<?= e($d['maincontact'] ?? '') ?>" maxlength="45">
                </div>
            </div>
        </div>

        <!-- Firma -->
        <div class="form-section">
            <h6><i class="bi bi-building me-2"></i>Firma</h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Firma 1</label>
                    <input type="text" name="company1" class="form-control"
                           value="<?= e($d['company1'] ?? '') ?>" maxlength="35">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Firma 2</label>
                    <input type="text" name="company2" class="form-control"
                           value="<?= e($d['company2'] ?? '') ?>" maxlength="35">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Adresszusatz</label>
                    <input type="text" name="addressaddition" class="form-control"
                           value="<?= e($d['addressaddition'] ?? '') ?>" maxlength="45">
                </div>
            </div>
        </div>

        <!-- Adresse -->
        <div class="form-section">
            <h6><i class="bi bi-geo-alt me-2"></i>Adresse</h6>
            <div class="row g-3">
                <div class="col-md-8">
                    <label class="form-label fw-semibold">Straße</label>
                    <input type="text" name="street" class="form-control"
                           value="<?= e($d['street'] ?? '') ?>" maxlength="128">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Hausnr.</label>
                    <input type="text" name="streetno" class="form-control"
                           value="<?= e($d['streetno'] ?? '') ?>" maxlength="20">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">PLZ</label>
                    <input type="text" name="zipcode" class="form-control"
                           value="<?= e($d['zipcode'] ?? '') ?>" maxlength="5">
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-semibold">Stadt</label>
                    <input type="text" name="city" class="form-control"
                           value="<?= e($d['city'] ?? '') ?>" maxlength="30">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Land</label>
                    <input type="text" name="country" class="form-control"
                           value="<?= e($d['country'] ?? '') ?>" maxlength="255">
                </div>
                <div class="col-12">
                    <label class="form-label fw-semibold">PLZ-Liste</label>
                    <textarea name="plzliste" class="form-control" rows="2"
                              maxlength="500"
                              placeholder="Kommagetrennte PLZ-Liste, z.B. 60001,60002,60003"><?= e($d['plzliste'] ?? '') ?></textarea>
                </div>
            </div>
        </div>

        <!-- Kontakt -->
        <div class="form-section">
            <h6><i class="bi bi-telephone me-2"></i>Kontakt</h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">E-Mail</label>
                    <input type="email" name="email" class="form-control"
                           value="<?= e($d['email'] ?? '') ?>" maxlength="50">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Telefon</label>
                    <input type="text" name="phone" class="form-control"
                           value="<?= e($d['phone'] ?? '') ?>" maxlength="18">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Fax</label>
                    <input type="text" name="fax" class="form-control"
                           value="<?= e($d['fax'] ?? '') ?>" maxlength="18">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Mobil</label>
                    <input type="text" name="mobile" class="form-control"
                           value="<?= e($d['mobile'] ?? '') ?>" maxlength="18">
                </div>
            </div>
        </div>

        <!-- System -->
        <div class="form-section">
            <h6><i class="bi bi-gear me-2"></i>System</h6>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Rolle</label>
                    <input type="text" name="role" class="form-control"
                           value="<?= e($d['role'] ?? '') ?>" maxlength="255">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Status</label>
                    <input type="text" name="status" class="form-control"
                           value="<?= e($d['status'] ?? '') ?>" maxlength="255">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">User-ID</label>
                    <input type="text" name="userid" class="form-control"
                           value="<?= e($d['userid'] ?? '') ?>" maxlength="255">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Passwort</label>
                    <input type="password" name="password" class="form-control"
                           maxlength="255" autocomplete="new-password"
                           placeholder="<?= $isEdit ? 'Leer lassen = unverändert' : 'Passwort setzen…' ?>">
                    <?php if ($isEdit): ?>
                    <div class="form-text">Nur ausfüllen, wenn das Passwort geändert werden soll.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Speichern' : 'Anlegen' ?>
            </button>
            <a href="beauftragte.php<?= $isEdit ? '?action=view&baid=' . urlencode($d['baid'] ?? '') : '' ?>"
               class="btn btn-outline-secondary">Abbrechen</a>
        </div>
    </form>
    <?php
}

// ════════════════════════════════════════════════════════════════════════════
// CREATE
// ════════════════════════════════════════════════════════════════════════════
function handleBaCreate(PDO $db): void
{
    if (!isAdmin()) {
        setFlash('danger', 'Keine Berechtigung.');
        header('Location: beauftragte.php');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        baVerifyCsrf();
        $d = baExtractPost();

        if ($d['baid'] === '' || $d['firstname'] === '' || $d['lastname'] === '') {
            setFlash('danger', 'BAID, Vor- und Nachname sind Pflichtfelder.');
        } else {
            try {
                $pw = $d['password'] !== '' ? password_hash($d['password'], PASSWORD_DEFAULT) : '';
                $db->prepare(
                    "INSERT INTO ba
                        (baid,memberid,salutation,title,firstname,lastname,
                         company1,company2,zipcode,city,street,phone,fax,mobile,email,country,
                         password,role,status,streetno,userid,addressaddition,maincontact,plzliste)
                     VALUES
                        (:baid,:memberid,:salutation,:title,:firstname,:lastname,
                         :company1,:company2,:zipcode,:city,:street,:phone,:fax,:mobile,:email,:country,
                         :password,:role,:status,:streetno,:userid,:addressaddition,:maincontact,:plzliste)"
                )->execute([
                    ':baid'           => $d['baid'],
                    ':memberid'       => $d['memberid'],
                    ':salutation'     => $d['salutation'],
                    ':title'          => $d['title'],
                    ':firstname'      => $d['firstname'],
                    ':lastname'       => $d['lastname'],
                    ':company1'       => $d['company1'],
                    ':company2'       => $d['company2'],
                    ':zipcode'        => $d['zipcode'],
                    ':city'           => $d['city'],
                    ':street'         => $d['street'],
                    ':phone'          => $d['phone'],
                    ':fax'            => $d['fax'],
                    ':mobile'         => $d['mobile'],
                    ':email'          => $d['email'],
                    ':country'        => $d['country'],
                    ':password'       => $pw,
                    ':role'           => $d['role'],
                    ':status'         => $d['status'],
                    ':streetno'       => $d['streetno'],
                    ':userid'         => $d['userid'],
                    ':addressaddition'=> $d['addressaddition'],
                    ':maincontact'    => $d['maincontact'],
                    ':plzliste'       => $d['plzliste'],
                ]);
                setFlash('success', 'Beauftragter erfolgreich angelegt.');
                header('Location: beauftragte.php?action=view&baid=' . urlencode($d['baid']));
                exit;
            } catch (PDOException $ex) {
                if (str_contains($ex->getMessage(), 'Duplicate')) {
                    setFlash('danger', 'BAID bereits vergeben — bitte anderen Code wählen.');
                } else {
                    setFlash('danger', 'Datenbankfehler: ' . $ex->getMessage());
                }
            }
        }
        layoutStart('Neuer Beauftragter', 'beauftragte', 'beauftragte');
        baYearSelect($db);
        renderBaForm($d, false);
        layoutEnd();
        return;
    }

    $prefill = [];
    if (isset($_GET['memberid'])) { $prefill['memberid'] = trim($_GET['memberid']); }

    layoutStart('Neuer Beauftragter', 'beauftragte', 'beauftragte');
    baYearSelect($db);
    renderBaForm($prefill, false);
    layoutEnd();
}

// ════════════════════════════════════════════════════════════════════════════
// EDIT
// ════════════════════════════════════════════════════════════════════════════
function handleBaEdit(PDO $db): void
{
    if (!isAdmin()) {
        setFlash('danger', 'Keine Berechtigung.');
        header('Location: beauftragte.php');
        exit;
    }

    $baid = trim($_GET['baid'] ?? '');
    $stmt = $db->prepare("SELECT * FROM ba WHERE baid = :baid LIMIT 1");
    $stmt->execute([':baid' => $baid]);
    $row = $stmt->fetch();
    if (!$row) {
        setFlash('danger', 'Beauftragter nicht gefunden.');
        header('Location: beauftragte.php');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        baVerifyCsrf();
        $baidOrig = trim($_POST['baid_original'] ?? '');
        $d        = baExtractPost();

        if ($d['firstname'] === '' || $d['lastname'] === '') {
            setFlash('danger', 'Vor- und Nachname sind Pflichtfelder.');
        } else {
            $pwClause = '';
            $pwParam  = [];
            if ($d['password'] !== '') {
                $pwClause            = ', password = :password';
                $pwParam[':password'] = password_hash($d['password'], PASSWORD_DEFAULT);
            }
            $db->prepare(
                "UPDATE ba SET
                    memberid=:memberid, salutation=:salutation, title=:title,
                    firstname=:firstname, lastname=:lastname,
                    company1=:company1, company2=:company2,
                    zipcode=:zipcode, city=:city, street=:street,
                    phone=:phone, fax=:fax, mobile=:mobile, email=:email, country=:country,
                    role=:role, status=:status, streetno=:streetno,
                    userid=:userid, addressaddition=:addressaddition,
                    maincontact=:maincontact, plzliste=:plzliste
                    {$pwClause}
                 WHERE baid = :baid"
            )->execute(array_merge([
                ':memberid'        => $d['memberid'],
                ':salutation'      => $d['salutation'],
                ':title'           => $d['title'],
                ':firstname'       => $d['firstname'],
                ':lastname'        => $d['lastname'],
                ':company1'        => $d['company1'],
                ':company2'        => $d['company2'],
                ':zipcode'         => $d['zipcode'],
                ':city'            => $d['city'],
                ':street'          => $d['street'],
                ':phone'           => $d['phone'],
                ':fax'             => $d['fax'],
                ':mobile'          => $d['mobile'],
                ':email'           => $d['email'],
                ':country'         => $d['country'],
                ':role'            => $d['role'],
                ':status'          => $d['status'],
                ':streetno'        => $d['streetno'],
                ':userid'          => $d['userid'],
                ':addressaddition' => $d['addressaddition'],
                ':maincontact'     => $d['maincontact'],
                ':plzliste'        => $d['plzliste'],
                ':baid'            => $baidOrig,
            ], $pwParam));

            setFlash('success', 'Beauftragter erfolgreich gespeichert.');
            header('Location: beauftragte.php?action=view&baid=' . urlencode($baidOrig));
            exit;
        }
        $d['baid'] = $baidOrig;
        layoutStart('Beauftragten bearbeiten', 'beauftragte', 'beauftragte');
        baYearSelect($db);
        renderBaForm($d, true);
        layoutEnd();
        return;
    }

    layoutStart('Beauftragten bearbeiten', 'beauftragte', 'beauftragte');
    baYearSelect($db);
    renderBaForm($row, true);
    layoutEnd();
}

// ════════════════════════════════════════════════════════════════════════════
// DELETE
// ════════════════════════════════════════════════════════════════════════════
function handleBaDelete(PDO $db): void
{
    if (!isAdmin()) {
        setFlash('danger', 'Keine Berechtigung.');
        header('Location: beauftragte.php');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: beauftragte.php');
        exit;
    }
    baVerifyCsrf();
    $baid = trim($_POST['baid'] ?? '');
    $db->prepare("DELETE FROM ba WHERE baid = :baid")->execute([':baid' => $baid]);
    setFlash('success', 'Beauftragter gelöscht.');
    header('Location: beauftragte.php');
    exit;
}
