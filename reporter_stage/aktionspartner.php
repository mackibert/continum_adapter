<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

requireLogin();

$action = $_GET['action'] ?? 'list';
$db     = getDb();

// ── CSRF guard ───────────────────────────────────────────────────────────────
function apVerifyCsrf(): void {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiger Sicherheits-Token. Bitte Seite neu laden.');
        header('Location: aktionspartner.php');
        exit;
    }
}

// ── Online/Kennzeichen badge ─────────────────────────────────────────────────
function apOnlineBadge(string $v): string {
    if ($v === '') return '<span class="text-muted">–</span>';
    $lc = strtolower($v);
    if (in_array($lc, ['1', 'ja', 'yes', 'true', 'aktiv', 'active'], true))
        return '<span class="badge bg-success">Aktiv</span>';
    if (in_array($lc, ['0', 'nein', 'no', 'false', 'inaktiv', 'inactive'], true))
        return '<span class="badge bg-secondary">Inaktiv</span>';
    return '<span class="badge bg-warning text-dark">' . e($v) . '</span>';
}

function apKennzeichenBadge(?string $value): string {
    $text = trim((string)($value ?? ''));
    if ($text === '') return '<span class="text-muted">–</span>';

        return '<span class="text-break">' . e($text) . '</span>';
}

// ── POST data extractor ──────────────────────────────────────────────────────
function apExtractPost(): array {
    $fields = [
        // EN canonical
        'memberid','kdnr','salutation','salutation2','title','firstname','lastname',
        'nameaddition','company1','company2','street','streetno','zipcode','city','country',
        'telephone','phone','fax','mobile','email','email_present','website',
        'passwort','salt','optincode','code',
        // activities
        'kennzeichen','seminar','vortrag','gesundheitstag','schulungskurs',
        'telefonaktion','hlw','fortbildung','materialauslage','bemerkung','online',
        // newsletter / opt-in
        'aerztenl','aktionspartnernl','aufforderungennlmail','aufforderungennlpost',
        'anschreiben2','blkr',
        // social
        'podcast','socialmedia','sonstiges',
    ];
    $d = [];
    foreach ($fields as $f) { $d[$f] = trim($_POST[$f] ?? ''); }
    return $d;
}

// Builds the full param array including DE mirrors
function apBuildParams(array $d): array {
    return [
        ':memberid'            => $d['memberid'],
        ':kdnr'                => $d['kdnr']        !== '' ? $d['kdnr'] : null,
        ':passwort'            => $d['passwort'],
        ':password'            => $d['passwort'],   // DE mirror
        ':anrede'              => $d['salutation'],  // DE mirror
        ':salutation'          => $d['salutation'],
        ':briefanrede'         => $d['salutation2'], // DE mirror
        ':salutation2'         => $d['salutation2'],
        ':titel'               => $d['title'],       // DE mirror
        ':title'               => $d['title'],
        ':vorname'             => $d['firstname'],   // DE mirror
        ':firstname'           => $d['firstname'],
        ':nachname'            => $d['lastname'],    // DE mirror
        ':lastname'            => $d['lastname'],
        ':name_zusatz'         => $d['nameaddition'],// DE mirror
        ':nameaddition'        => $d['nameaddition'],
        ':firma1'              => $d['company1'],    // DE mirror
        ':company1'            => $d['company1'],
        ':firma2'              => $d['company2'],    // DE mirror
        ':company2'            => $d['company2'],
        ':strasse'             => $d['street'],      // DE mirror
        ':street'              => $d['street'],
        ':streetno'            => $d['streetno'],
        ':plz'                 => $d['zipcode'],     // DE mirror
        ':zipcode'             => $d['zipcode'],
        ':ort'                 => $d['city'],        // DE mirror
        ':city'                => $d['city'],
        ':country'             => $d['country'],
        ':telefon'             => $d['telephone'],   // DE mirror
        ':telephone'           => $d['telephone'],
        ':phone'               => $d['phone'],
        ':fax'                 => $d['fax'],
        ':mobile'              => $d['mobile'],
        ':email_vorhanden'     => $d['email_present'],// DE mirror
        ':email_present'       => $d['email_present'],
        ':email'               => $d['email'],
        ':website'             => $d['website'],
        ':salt'                => $d['salt'],
        ':optincode'           => $d['optincode'],
        ':code'                => $d['code'],
        ':kennzeichen'         => $d['kennzeichen'],
        ':seminar'             => $d['seminar'],
        ':vortrag'             => $d['vortrag'],
        ':gesundheitstag'      => $d['gesundheitstag'],
        ':schulungskurs'       => $d['schulungskurs'],
        ':telefonaktion'       => $d['telefonaktion'],
        ':hlw'                 => $d['hlw'],
        ':fortbildung'         => $d['fortbildung'],
        ':materialauslage'     => $d['materialauslage'],
        ':bemerkung'           => $d['bemerkung'],
        ':online'              => $d['online'],
        ':aerztenl'            => $d['aerztenl'],
        ':aktionspartnernl'    => $d['aktionspartnernl'],
        ':aufforderungennlmail'=> $d['aufforderungennlmail'],
        ':aufforderungennlpost'=> $d['aufforderungennlpost'],
        ':anschreiben2'        => $d['anschreiben2'],
        ':blkr'                => $d['blkr'],
        ':podcast'             => $d['podcast'],
        ':socialmedia'         => $d['socialmedia'],
        ':sonstiges'           => $d['sonstiges'],
    ];
}

switch ($action) {
    case 'create': handleApCreate($db); break;
    case 'edit':   handleApEdit($db);   break;
    case 'delete': handleApDelete($db); break;
    case 'view':   handleApView($db);   break;
    default:       handleApList($db);
}

// ════════════════════════════════════════════════════════════════════════════
// LIST
// ════════════════════════════════════════════════════════════════════════════
function handleApList(PDO $db): void
{
    $q       = trim($_GET['q'] ?? '');
    $field   = $_GET['field'] ?? 'all';
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 50;
    $offset  = ($page - 1) * $perPage;

    $allowedFields = ['ID','memberid','kdnr','firstname','lastname','email','city','company1','kennzeichen'];
    $where  = '1=1';
    $params = [];

    if ($q !== '') {
        if ($field !== 'all' && in_array($field, $allowedFields, true)) {
            $col    = $field === 'firstname' ? 'firstname' : ($field === 'lastname' ? 'lastname' : $field);
            $where .= " AND `{$col}` LIKE :q";
            $params[':q'] = '%' . $q . '%';
        } else {
            $where .= " AND (ID LIKE :q OR kdnr LIKE :q2 OR memberid LIKE :q3
                          OR firstname LIKE :q4 OR lastname LIKE :q5
                          OR vorname LIKE :q6 OR nachname LIKE :q7
                          OR email LIKE :q8 OR city LIKE :q9 OR ort LIKE :q10
                          OR company1 LIKE :q11 OR firma1 LIKE :q12)";
            for ($i = 1; $i <= 12; $i++) { $params[':q' . ($i > 1 ? $i : '')] = '%' . $q . '%'; }
        }
    }

    $cs = $db->prepare("SELECT COUNT(*) FROM ap WHERE {$where}");
    $cs->execute($params);
    $total      = (int)$cs->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));

    $stmt = $db->prepare(
        "SELECT ID, kdnr, memberid,
                COALESCE(NULLIF(firstname,''), vorname) AS firstname,
                COALESCE(NULLIF(lastname,''),  nachname) AS lastname,
                COALESCE(NULLIF(company1,''),  firma1)  AS company1,
                COALESCE(NULLIF(city,''),      ort)     AS city,
                email, telephone, phone, kennzeichen, online
         FROM ap WHERE {$where}
         ORDER BY lastname, firstname
         LIMIT :lim OFFSET :off"
    );
    foreach ($params as $k => $v) { $stmt->bindValue($k, $v); }
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', $offset,  PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $baseUrl = 'aktionspartner.php?action=list&q=' . urlencode($q) . '&field=' . urlencode($field);

    layoutStart('Aktionspartner', 'aktionspartner', 'aktionspartner');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="mb-0"><i class="bi bi-people-fill me-2 text-danger"></i>Aktionspartner</h5>
            <small class="text-muted"><?= number_format($total, 0, ',', '.') ?> Einträge insgesamt</small>
        </div>
        <?php if (isAdmin()): ?>
        <a href="aktionspartner.php?action=create" class="btn btn-primary btn-sm">
            <i class="bi bi-person-plus me-1"></i>Neuer Aktionspartner
        </a>
        <?php endif; ?>
    </div>

    <!-- Search bar -->
    <div class="card mb-3">
        <div class="card-body py-2">
            <form method="GET" action="aktionspartner.php" class="row g-2 align-items-end">
                <input type="hidden" name="action" value="list">
                <div class="col-md-6">
                    <input type="text" name="q" class="form-control form-control-sm"
                           placeholder="Suchen…" value="<?= e($q) ?>" autofocus>
                </div>
                <div class="col-md-3">
                    <select name="field" class="form-select form-select-sm">
                        <option value="all">Alle Felder</option>
                        <?php foreach ([
                            'ID'         => 'ID',
                            'kdnr'       => 'Kdnr',
                            'memberid'   => 'Mitglieds-ID',
                            'firstname'  => 'Vorname',
                            'lastname'   => 'Nachname',
                            'email'      => 'E-Mail',
                            'city'       => 'Stadt',
                            'company1'   => 'Firma',
                            'kennzeichen'=> 'Kennzeichen',
                        ] as $v => $l): ?>
                        <option value="<?= $v ?>" <?= $field === $v ? 'selected' : '' ?>><?= $l ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button class="btn btn-primary btn-sm"><i class="bi bi-search me-1"></i>Suchen</button>
                    <?php if ($q !== ''): ?>
                    <a href="aktionspartner.php" class="btn btn-outline-secondary btn-sm">Zurücksetzen</a>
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
                        <th class="ps-3">ID</th>
                        <th>Kdnr</th>
                        <th>Mitgl.-ID</th>
                        <th>Name</th>
                        <th>Firma</th>
                        <th>Stadt</th>
                        <th>E-Mail</th>
                        <th>Telefon</th>
                        <th>Kennzeichen</th>
                        <th>Online</th>
                        <th class="text-end pe-3">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="11" class="text-center text-muted py-4">Keine Einträge gefunden.</td></tr>
                <?php else: ?>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="ps-3"><code><?= e($r['ID']) ?></code></td>
                        <td><small class="text-muted"><?= e($r['kdnr']) ?: '–' ?></small></td>
                        <td>
                            <?php if ($r['memberid'] !== ''): ?>
                            <a href="index.php?action=search&q=<?= urlencode($r['memberid']) ?>&field=id"
                               class="text-decoration-none small"><?= e($r['memberid']) ?></a>
                            <?php else: ?><span class="text-muted">–</span><?php endif; ?>
                        </td>
                        <td><?= e(trim($r['firstname'] . ' ' . $r['lastname'])) ?: '<span class="text-muted">–</span>' ?></td>
                        <td><small class="text-muted"><?= e($r['company1']) ?></small></td>
                        <td><?= e($r['city']) ?></td>
                        <td><small data-email="<?= e($r['email']) ?>"><?= e($r['email']) ?></small></td>
                        <td><small class="text-muted"><?= e($r['telephone'] ?: $r['phone']) ?></small></td>
                        <td><?= apKennzeichenBadge($r['kennzeichen'] ?? '') ?></td>
                        <td><?= apOnlineBadge($r['online'] ?? '') ?></td>
                        <td class="text-end pe-3">
                            <a href="aktionspartner.php?action=view&id=<?= (int)$r['ID'] ?>"
                               class="btn btn-outline-primary btn-action">Details</a>
                            <?php if (isAdmin()): ?>
                            <a href="aktionspartner.php?action=edit&id=<?= (int)$r['ID'] ?>"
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
            if ($start > 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif;
            for ($p = $start; $p <= $end; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= $baseUrl ?>&page=<?= $p ?>"><?= $p ?></a>
            </li>
            <?php endfor;
            if ($end < $totalPages): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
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
function handleApView(PDO $db): void
{
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare("SELECT * FROM ap WHERE ID = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch();
    if (!$r) {
        setFlash('danger', 'Aktionspartner nicht gefunden.');
        header('Location: aktionspartner.php');
        exit;
    }

    $fn       = $r['firstname'] ?: $r['vorname']  ?: '';
    $ln       = $r['lastname']  ?: $r['nachname'] ?: '';
    $co1      = $r['company1']  ?: $r['firma1']   ?: '';
    $cityDisp = $r['city']      ?: $r['ort']      ?: '';
    $fullName = trim($fn . ' ' . $ln);

    layoutStart('Aktionspartner: ' . ($fullName ?: $co1 ?: 'ID ' . $r['ID']), 'aktionspartner', 'aktionspartner');

    function apDl(string $label, ?string $val): void {
        $v = trim($val ?? '');
        echo '<dt class="col-5 text-muted">' . e($label) . '</dt>';
        echo '<dd class="col-7">' . ($v !== '' ? e($v) : '<span class="text-muted">–</span>') . '</dd>';
    }
    ?>
    <div class="mb-3 d-flex gap-2 flex-wrap">
        <a href="aktionspartner.php" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Zurück
        </a>
        <?php if (isAdmin()): ?>
        <a href="aktionspartner.php?action=edit&id=<?= $r['ID'] ?>"
           class="btn btn-sm btn-warning"><i class="bi bi-pencil me-1"></i>Bearbeiten</a>
        <button class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#deleteModal">
            <i class="bi bi-trash me-1"></i>Löschen
        </button>
        <?php endif; ?>
        <?php if ($r['memberid'] !== '' && $r['memberid'] !== null): ?>
        <a href="index.php?action=search&q=<?= urlencode($r['memberid']) ?>&field=id"
           class="btn btn-sm btn-outline-info">
            <i class="bi bi-person me-1"></i>Mitglied anzeigen
        </a>
        <?php endif; ?>
        <?php if ($r['email'] !== '' && $r['email'] !== null): ?>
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
                    <?php
                    apDl('ID',           (string)$r['ID']);
                    apDl('Kdnr',         $r['kdnr']);
                    apDl('Mitglieds-ID', $r['memberid']);
                    apDl('Anrede',       $r['salutation'] ?: $r['anrede']);
                    apDl('Briefanrede',  $r['salutation2'] ?: $r['briefanrede']);
                    apDl('Titel',        $r['title'] ?: $r['titel']);
                    apDl('Vorname',      $fn);
                    apDl('Nachname',     $ln);
                    apDl('Namenszusatz', $r['nameaddition'] ?: $r['name_zusatz']);
                    ?>
                </dl>
            </div>
        </div>

        <!-- Firma & Adresse -->
        <div class="col-md-6">
            <div class="form-section h-100">
                <h6><i class="bi bi-building me-2"></i>Firma / Adresse</h6>
                <dl class="row mb-0" style="font-size:.9rem;">
                    <?php
                    apDl('Firma 1', $co1);
                    apDl('Firma 2', $r['company2'] ?: $r['firma2']);
                    apDl('Straße / Nr.', trim(($r['street'] ?: $r['strasse'] ?: '') . ' ' . ($r['streetno'] ?? '')));
                    apDl('PLZ / Stadt',  trim(($r['zipcode'] ?: $r['plz'] ?: '') . ' ' . $cityDisp));
                    apDl('Land',         $r['country']);
                    ?>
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
                        <?php $em = trim($r['email'] ?? ''); ?>
                        <?= $em !== '' ? '<a href="mailto:' . e($em) . '" data-email="' . e($em) . '">' . e($em) . '</a>' : '<span class="text-muted">–</span>' ?>
                    </dd>
                    <?php
                    apDl('Telefon', $r['telephone'] ?: $r['telefon']);
                    apDl('Phone',   $r['phone']);
                    apDl('Fax',     $r['fax']);
                    apDl('Mobil',   $r['mobile']);
                    apDl('Website', $r['website']);
                    apDl('E-Mail vorhanden', $r['email_present'] ?: $r['email_vorhanden']);
                    ?>
                </dl>
            </div>
        </div>

        <!-- Aktivitäten -->
        <div class="col-md-6">
            <div class="form-section h-100">
                <h6><i class="bi bi-activity me-2"></i>Aktivitäten</h6>
                <dl class="row mb-0" style="font-size:.9rem;">
                    <?php
                    echo '<dt class="col-5 text-muted">Kennzeichen</dt>';
                    echo '<dd class="col-7">' . apKennzeichenBadge($r['kennzeichen'] ?? '') . '</dd>';
                    apDl('Online',         $r['online']);
                    apDl('Seminar',        $r['seminar']);
                    apDl('Gesundheitstag', $r['gesundheitstag']);
                    apDl('Schulungskurs',  $r['schulungskurs']);
                    apDl('Telefonaktion',  $r['telefonaktion']);
                    apDl('Fortbildung',    $r['fortbildung']);
                    apDl('Materialauslage',$r['materialauslage']);
                    apDl('Bemerkung',      $r['bemerkung']);
                    ?>
                </dl>
            </div>
        </div>

        <!-- Vortrag / HLW -->
        <?php if (trim($r['vortrag'] ?? '') !== '' || trim($r['hlw'] ?? '') !== ''): ?>
        <div class="col-12">
            <div class="form-section">
                <h6><i class="bi bi-chat-quote me-2"></i>Texte</h6>
                <?php if (trim($r['vortrag'] ?? '') !== ''): ?>
                <p class="mb-1 fw-semibold small text-muted">Vortrag</p>
                <p class="mb-3" style="white-space:pre-wrap;font-size:.9rem;"><?= e($r['vortrag']) ?></p>
                <?php endif; ?>
                <?php if (trim($r['hlw'] ?? '') !== ''): ?>
                <p class="mb-1 fw-semibold small text-muted">HLW</p>
                <p class="mb-0" style="white-space:pre-wrap;font-size:.9rem;"><?= e($r['hlw']) ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Newsletter / Opt-in -->
        <div class="col-md-6">
            <div class="form-section h-100">
                <h6><i class="bi bi-envelope-open me-2"></i>Newsletter / Opt-in</h6>
                <dl class="row mb-0" style="font-size:.9rem;">
                    <?php
                    apDl('Ärzte-NL',             $r['aerztenl']);
                    apDl('Aktionspartner-NL',     $r['aktionspartnernl']);
                    apDl('Aufforderung NL Mail',  $r['aufforderungennlmail']);
                    apDl('Aufforderung NL Post',  $r['aufforderungennlpost']);
                    apDl('Anschreiben 2',         $r['anschreiben2']);
                    apDl('BLKR',                  $r['blkr']);
                    apDl('Optin-Code',            $r['optincode']);
                    ?>
                </dl>
            </div>
        </div>

        <!-- Social / Sonstiges / System -->
        <div class="col-md-6">
            <div class="form-section h-100">
                <h6><i class="bi bi-gear me-2"></i>System / Sonstiges</h6>
                <dl class="row mb-0" style="font-size:.9rem;">
                    <?php
                    apDl('Podcast',          $r['podcast']);
                    apDl('Social Media',     $r['socialmedia']);
                    apDl('Sonstiges',        $r['sonstiges']);
                    apDl('Code',             $r['code']);
                    apDl('Salt',             $r['salt']);
                    apDl('Loginversuche',    $r['loginversuche']);
                    apDl('Session CTS',      $r['session_cts']);
                    apDl('Update CTS',       $r['update_cts']);
                    apDl('Update Name',      $r['update_name']);
                    apDl('Update Zeit',      $r['update_zeit']);
                    ?>
                    <dt class="col-5 text-muted">Passwort gesetzt</dt>
                    <dd class="col-7"><?= ($r['passwort'] ?? '') !== '' ? '<span class="badge bg-success">Ja</span>' : '<span class="badge bg-secondary">Nein</span>' ?></dd>
                </dl>
            </div>
        </div>

    </div>

    <?php if (isAdmin()): ?>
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
                    Aktionspartner <strong><?= e($fullName ?: $co1 ?: 'ID ' . $r['ID']) ?></strong>
                    (ID: <code><?= (int)$r['ID'] ?></code>) wirklich löschen?
                    Diese Aktion kann nicht rückgängig gemacht werden.
                </div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="aktionspartner.php?action=delete">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="id" value="<?= (int)$r['ID'] ?>">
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
function renderApForm(array $d, bool $isEdit): void
{
    $id = (int)($d['ID'] ?? 0);

    function apField(string $label, string $name, array $d, int $maxlen = 255, string $type = 'text', bool $required = false): void {
        $req = $required ? ' <span class="text-danger">*</span>' : '';
        echo '<div class="col-md-6">';
        echo '<label class="form-label fw-semibold">' . $label . $req . '</label>';
        echo '<input type="' . $type . '" name="' . $name . '" class="form-control"'
             . ' value="' . e($d[$name] ?? '') . '"'
             . ' maxlength="' . $maxlen . '"'
             . ($required ? ' required' : '') . '>';
        echo '</div>';
    }
    ?>
    <form method="POST"
          action="aktionspartner.php?action=<?= $isEdit ? 'edit' : 'create' ?>"
          novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <?php if ($isEdit): ?>
        <input type="hidden" name="id_original" value="<?= $id ?>">
        <?php endif; ?>

        <!-- Identifikation -->
        <div class="form-section">
            <h6><i class="bi bi-fingerprint me-2"></i>Identifikation</h6>
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Kdnr <small class="text-muted fw-normal">(eindeutig)</small></label>
                    <input type="text" name="kdnr" class="form-control"
                           value="<?= e($d['kdnr'] ?? '') ?>" maxlength="10">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Mitglieds-ID</label>
                    <input type="text" name="memberid" class="form-control"
                           value="<?= e($d['memberid'] ?? '') ?>" maxlength="10">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Kennzeichen</label>
                    <input type="text" name="kennzeichen" class="form-control"
                           value="<?= e($d['kennzeichen'] ?? '') ?>" maxlength="64">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Online</label>
                    <input type="text" name="online" class="form-control"
                           value="<?= e($d['online'] ?? '') ?>" maxlength="64">
                </div>
            </div>
        </div>

        <!-- Person -->
        <div class="form-section">
            <h6><i class="bi bi-person me-2"></i>Person</h6>
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Anrede</label>
                    <input type="text" name="salutation" class="form-control"
                           value="<?= e($d['salutation'] ?? $d['anrede'] ?? '') ?>" maxlength="10">
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-semibold">Briefanrede</label>
                    <input type="text" name="salutation2" class="form-control"
                           value="<?= e($d['salutation2'] ?? $d['briefanrede'] ?? '') ?>" maxlength="64">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Titel</label>
                    <input type="text" name="title" class="form-control"
                           value="<?= e($d['title'] ?? $d['titel'] ?? '') ?>" maxlength="64">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Vorname</label>
                    <input type="text" name="firstname" class="form-control"
                           value="<?= e($d['firstname'] ?? $d['vorname'] ?? '') ?>" maxlength="128">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Nachname</label>
                    <input type="text" name="lastname" class="form-control"
                           value="<?= e($d['lastname'] ?? $d['nachname'] ?? '') ?>" maxlength="128">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Namenszusatz</label>
                    <input type="text" name="nameaddition" class="form-control"
                           value="<?= e($d['nameaddition'] ?? $d['name_zusatz'] ?? '') ?>" maxlength="128">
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
                           value="<?= e($d['company1'] ?? $d['firma1'] ?? '') ?>" maxlength="128">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Firma 2</label>
                    <input type="text" name="company2" class="form-control"
                           value="<?= e($d['company2'] ?? $d['firma2'] ?? '') ?>" maxlength="128">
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
                           value="<?= e($d['street'] ?? $d['strasse'] ?? '') ?>" maxlength="128">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Hausnr.</label>
                    <input type="text" name="streetno" class="form-control"
                           value="<?= e($d['streetno'] ?? '') ?>" maxlength="64">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">PLZ</label>
                    <input type="text" name="zipcode" class="form-control"
                           value="<?= e($d['zipcode'] ?? $d['plz'] ?? '') ?>" maxlength="32">
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-semibold">Stadt</label>
                    <input type="text" name="city" class="form-control"
                           value="<?= e($d['city'] ?? $d['ort'] ?? '') ?>" maxlength="128">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Land</label>
                    <input type="text" name="country" class="form-control"
                           value="<?= e($d['country'] ?? '') ?>" maxlength="64">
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
                           value="<?= e($d['email'] ?? '') ?>" maxlength="200">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">E-Mail vorhanden</label>
                    <input type="text" name="email_present" class="form-control"
                           value="<?= e($d['email_present'] ?? $d['email_vorhanden'] ?? '') ?>" maxlength="132">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Telefon</label>
                    <input type="text" name="telephone" class="form-control"
                           value="<?= e($d['telephone'] ?? $d['telefon'] ?? '') ?>" maxlength="64">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Phone</label>
                    <input type="text" name="phone" class="form-control"
                           value="<?= e($d['phone'] ?? '') ?>" maxlength="64">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Fax</label>
                    <input type="text" name="fax" class="form-control"
                           value="<?= e($d['fax'] ?? '') ?>" maxlength="64">
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Mobil</label>
                    <input type="text" name="mobile" class="form-control"
                           value="<?= e($d['mobile'] ?? '') ?>" maxlength="64">
                </div>
                <div class="col-md-8">
                    <label class="form-label fw-semibold">Website</label>
                    <input type="text" name="website" class="form-control"
                           value="<?= e($d['website'] ?? '') ?>" maxlength="64">
                </div>
            </div>
        </div>

        <!-- Aktivitäten -->
        <div class="form-section">
            <h6><i class="bi bi-activity me-2"></i>Aktivitäten</h6>
            <div class="row g-3">
                <?php foreach ([
                    'seminar'        => ['Seminar', 20],
                    'gesundheitstag' => ['Gesundheitstag', 20],
                    'schulungskurs'  => ['Schulungskurs', 20],
                    'telefonaktion'  => ['Telefonaktion', 20],
                    'fortbildung'    => ['Fortbildung', 20],
                    'materialauslage'=> ['Materialauslage', 20],
                    'bemerkung'      => ['Bemerkung', 64],
                ] as $fname => [$flabel, $fmax]): ?>
                <div class="col-md-4">
                    <label class="form-label fw-semibold"><?= $flabel ?></label>
                    <input type="text" name="<?= $fname ?>" class="form-control"
                           value="<?= e($d[$fname] ?? '') ?>" maxlength="<?= $fmax ?>">
                </div>
                <?php endforeach; ?>
                <div class="col-12">
                    <label class="form-label fw-semibold">Vortrag</label>
                    <textarea name="vortrag" class="form-control" rows="3"
                              maxlength="1000"><?= e($d['vortrag'] ?? '') ?></textarea>
                </div>
                <div class="col-12">
                    <label class="form-label fw-semibold">HLW</label>
                    <textarea name="hlw" class="form-control" rows="4"
                              maxlength="2048"><?= e($d['hlw'] ?? '') ?></textarea>
                </div>
            </div>
        </div>

        <!-- Newsletter / Opt-in -->
        <div class="form-section">
            <h6><i class="bi bi-envelope-open me-2"></i>Newsletter / Opt-in</h6>
            <div class="row g-3">
                <?php foreach ([
                    'aerztenl'            => ['Ärzte-NL', 256],
                    'aktionspartnernl'    => ['Aktionspartner-NL', 20],
                    'aufforderungennlmail'=> ['Aufforderung NL Mail', 20],
                    'aufforderungennlpost'=> ['Aufforderung NL Post', 64],
                    'anschreiben2'        => ['Anschreiben 2', 128],
                    'blkr'               => ['BLKR', 256],
                    'optincode'          => ['Optin-Code', 20],
                ] as $fname => [$flabel, $fmax]): ?>
                <div class="col-md-<?= in_array($fname, ['aerztenl','blkr'], true) ? '12' : '6' ?>">
                    <label class="form-label fw-semibold"><?= $flabel ?></label>
                    <input type="text" name="<?= $fname ?>" class="form-control"
                           value="<?= e($d[$fname] ?? '') ?>" maxlength="<?= $fmax ?>">
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Social / System -->
        <div class="form-section">
            <h6><i class="bi bi-gear me-2"></i>Social / System</h6>
            <div class="row g-3">
                <?php foreach ([
                    'podcast'    => ['Podcast', 64],
                    'socialmedia'=> ['Social Media', 64],
                    'sonstiges'  => ['Sonstiges', 64],
                    'code'       => ['Code', 20],
                    'salt'       => ['Salt', 20],
                ] as $fname => [$flabel, $fmax]): ?>
                <div class="col-md-4">
                    <label class="form-label fw-semibold"><?= $flabel ?></label>
                    <input type="text" name="<?= $fname ?>" class="form-control"
                           value="<?= e($d[$fname] ?? '') ?>" maxlength="<?= $fmax ?>">
                </div>
                <?php endforeach; ?>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Passwort</label>
                    <input type="password" name="passwort" class="form-control"
                           value="" maxlength="10" autocomplete="new-password"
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
            <a href="aktionspartner.php<?= $isEdit ? '?action=view&id=' . $id : '' ?>"
               class="btn btn-outline-secondary">Abbrechen</a>
        </div>
    </form>
    <?php
}

// ════════════════════════════════════════════════════════════════════════════
// CREATE
// ════════════════════════════════════════════════════════════════════════════
function handleApCreate(PDO $db): void
{
    if (!isAdmin()) {
        setFlash('danger', 'Keine Berechtigung.');
        header('Location: aktionspartner.php');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        apVerifyCsrf();
        $d = apExtractPost();

        try {
            $params = apBuildParams($d);
            $db->prepare(
                "INSERT INTO ap
                    (memberid,kdnr,passwort,password,anrede,salutation,briefanrede,salutation2,
                     titel,title,vorname,firstname,nachname,lastname,name_zusatz,nameaddition,
                     firma1,company1,firma2,company2,strasse,street,streetno,plz,zipcode,ort,city,
                     country,telefon,telephone,phone,fax,mobile,email_vorhanden,email_present,
                     email,website,salt,optincode,code,kennzeichen,seminar,vortrag,gesundheitstag,
                     schulungskurs,telefonaktion,hlw,fortbildung,materialauslage,bemerkung,online,
                     aerztenl,aktionspartnernl,aufforderungennlmail,aufforderungennlpost,
                     anschreiben2,blkr,podcast,socialmedia,sonstiges)
                 VALUES
                    (:memberid,:kdnr,:passwort,:password,:anrede,:salutation,:briefanrede,:salutation2,
                     :titel,:title,:vorname,:firstname,:nachname,:lastname,:name_zusatz,:nameaddition,
                     :firma1,:company1,:firma2,:company2,:strasse,:street,:streetno,:plz,:zipcode,:ort,:city,
                     :country,:telefon,:telephone,:phone,:fax,:mobile,:email_vorhanden,:email_present,
                     :email,:website,:salt,:optincode,:code,:kennzeichen,:seminar,:vortrag,:gesundheitstag,
                     :schulungskurs,:telefonaktion,:hlw,:fortbildung,:materialauslage,:bemerkung,:online,
                     :aerztenl,:aktionspartnernl,:aufforderungennlmail,:aufforderungennlpost,
                     :anschreiben2,:blkr,:podcast,:socialmedia,:sonstiges)"
            )->execute($params);
            $newId = (int)$db->lastInsertId();
            setFlash('success', 'Aktionspartner erfolgreich angelegt.');
            header('Location: aktionspartner.php?action=view&id=' . $newId);
            exit;
        } catch (PDOException $ex) {
            if (str_contains($ex->getMessage(), 'Duplicate')) {
                setFlash('danger', 'Kdnr bereits vergeben — bitte anderen Wert wählen.');
            } else {
                setFlash('danger', 'Datenbankfehler: ' . $ex->getMessage());
            }
        }
        layoutStart('Neuer Aktionspartner', 'aktionspartner', 'aktionspartner');
        renderApForm($d, false);
        layoutEnd();
        return;
    }

    $prefill = [];
    if (isset($_GET['memberid'])) { $prefill['memberid'] = trim($_GET['memberid']); }

    layoutStart('Neuer Aktionspartner', 'aktionspartner', 'aktionspartner');
    renderApForm($prefill, false);
    layoutEnd();
}

// ════════════════════════════════════════════════════════════════════════════
// EDIT
// ════════════════════════════════════════════════════════════════════════════
function handleApEdit(PDO $db): void
{
    if (!isAdmin()) {
        setFlash('danger', 'Keine Berechtigung.');
        header('Location: aktionspartner.php');
        exit;
    }

    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare("SELECT * FROM ap WHERE ID = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    if (!$row) {
        setFlash('danger', 'Aktionspartner nicht gefunden.');
        header('Location: aktionspartner.php');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        apVerifyCsrf();
        $idOrig = (int)($_POST['id_original'] ?? 0);
        $d      = apExtractPost();

        // Keep existing password if field is blank
        if ($d['passwort'] === '') {
            $d['passwort'] = $row['passwort'] ?? '';
        }

        try {
            $params = apBuildParams($d);
            $params[':id'] = $idOrig;
            $db->prepare(
                "UPDATE ap SET
                    memberid=:memberid, kdnr=:kdnr, passwort=:passwort, password=:password,
                    anrede=:anrede, salutation=:salutation, briefanrede=:briefanrede, salutation2=:salutation2,
                    titel=:titel, title=:title, vorname=:vorname, firstname=:firstname,
                    nachname=:nachname, lastname=:lastname, name_zusatz=:name_zusatz, nameaddition=:nameaddition,
                    firma1=:firma1, company1=:company1, firma2=:firma2, company2=:company2,
                    strasse=:strasse, street=:street, streetno=:streetno,
                    plz=:plz, zipcode=:zipcode, ort=:ort, city=:city, country=:country,
                    telefon=:telefon, telephone=:telephone, phone=:phone, fax=:fax, mobile=:mobile,
                    email_vorhanden=:email_vorhanden, email_present=:email_present,
                    email=:email, website=:website,
                    salt=:salt, optincode=:optincode, code=:code,
                    kennzeichen=:kennzeichen, seminar=:seminar, vortrag=:vortrag,
                    gesundheitstag=:gesundheitstag, schulungskurs=:schulungskurs, telefonaktion=:telefonaktion,
                    hlw=:hlw, fortbildung=:fortbildung, materialauslage=:materialauslage,
                    bemerkung=:bemerkung, online=:online,
                    aerztenl=:aerztenl, aktionspartnernl=:aktionspartnernl,
                    aufforderungennlmail=:aufforderungennlmail, aufforderungennlpost=:aufforderungennlpost,
                    anschreiben2=:anschreiben2, blkr=:blkr,
                    podcast=:podcast, socialmedia=:socialmedia, sonstiges=:sonstiges
                 WHERE ID = :id"
            )->execute($params);

            setFlash('success', 'Aktionspartner erfolgreich gespeichert.');
            header('Location: aktionspartner.php?action=view&id=' . $idOrig);
            exit;
        } catch (PDOException $ex) {
            if (str_contains($ex->getMessage(), 'Duplicate')) {
                setFlash('danger', 'Kdnr bereits vergeben — bitte anderen Wert wählen.');
            } else {
                setFlash('danger', 'Datenbankfehler: ' . $ex->getMessage());
            }
        }
        $d['ID'] = $idOrig;
        layoutStart('Aktionspartner bearbeiten', 'aktionspartner', 'aktionspartner');
        renderApForm($d, true);
        layoutEnd();
        return;
    }

    layoutStart('Aktionspartner bearbeiten', 'aktionspartner', 'aktionspartner');
    renderApForm($row, true);
    layoutEnd();
}

// ════════════════════════════════════════════════════════════════════════════
// DELETE
// ════════════════════════════════════════════════════════════════════════════
function handleApDelete(PDO $db): void
{
    if (!isAdmin()) {
        setFlash('danger', 'Keine Berechtigung.');
        header('Location: aktionspartner.php');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: aktionspartner.php');
        exit;
    }
    apVerifyCsrf();
    $id = (int)($_POST['id'] ?? 0);
    $db->prepare("DELETE FROM ap WHERE ID = :id")->execute([':id' => $id]);
    setFlash('success', 'Aktionspartner gelöscht.');
    header('Location: aktionspartner.php');
    exit;
}
