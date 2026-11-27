<?php
require_once __DIR__ . '/config.php';
requireLogin();
if (!isAdmin() && !hasModule('mitglieder')) {
    setFlash('danger', 'Kein Zugriff.');
    header('Location: index.php?action=home');
    exit;
}

// ── AJAX: KIS → user Import ───────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'kis_import' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) {
        echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']);
        exit;
    }
    $emails  = array_filter(array_map('trim', (array)($_POST['emails'] ?? [])));
    $tableNm = trim($_POST['kis_table'] ?? '');
    if (empty($emails)) {
        echo json_encode(['ok' => false, 'error' => 'Keine E-Mail-Adressen übermittelt.']);
        exit;
    }

    $db  = getDb();
    $kis = getKisDb();

    // Resolve KIS table name
    if ($tableNm === '') {
        try {
            $allT = $kis->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            $filt = array_values(array_filter($allT, fn($t) => stripos($t, 'mitgliederliste') === 0));
            usort($filt, function ($a, $b) {
                return (int)preg_replace('/\D/', '', substr($b, 15)) <=> (int)preg_replace('/\D/', '', substr($a, 15));
            });
            $tableNm = $filt[0] ?? '';
        } catch (Throwable) {}
    }
    if ($tableNm === '') {
        echo json_encode(['ok' => false, 'error' => 'KIS-Tabelle nicht gefunden.']);
        exit;
    }
    $qtImp = '`' . str_replace('`', '', $tableNm) . '`';

    $imported = [];
    $skipped  = [];
    $errors   = [];

    foreach ($emails as $rawEmail) {
        $email = strtolower(trim($rawEmail));
        if ($email === '') continue;

        // Already in user?
        $chk = $db->prepare("SELECT uid FROM user WHERE LOWER(TRIM(email)) = :em LIMIT 1");
        $chk->execute([':em' => $email]);
        if ($chk->fetchColumn()) {
            $skipped[] = $email;
            continue;
        }

        // Fetch KIS record
        try {
            $st = $kis->prepare("SELECT * FROM $qtImp WHERE LOWER(TRIM(`E-Mail`)) = :em LIMIT 1");
            $st->execute([':em' => $email]);
            $kisRec = $st->fetch();
        } catch (Throwable $e) {
            $errors[] = ['email' => $email, 'msg' => $e->getMessage()];
            continue;
        }
        if (!$kisRec) {
            $errors[] = ['email' => $email, 'msg' => 'Nicht in KIS-Tabelle gefunden.'];
            continue;
        }

        // Next free UID
        $newUid = (int)($db->query(
            "SELECT MIN(uid) FROM (SELECT 1 AS uid UNION SELECT uid+1 FROM user) AS c WHERE uid NOT IN (SELECT uid FROM user)"
        )->fetchColumn() ?? 1);

        $em   = trim($kisRec['E-Mail'] ?? $rawEmail);
        $fn   = trim($kisRec['First Name'] ?? '');
        $ln   = trim($kisRec['Surname'] ?? '');
        $defaultCredential = defaultMemberCredential();
        $data = [
            'uid'          => $newUid,
            'id'           => trim($kisRec['No_'] ?? ''),
            'firstname'    => $fn,
            'lastname'     => $ln,
            'name'         => trim("$fn $ln"),
            'salutation'   => trim($kisRec['Salutation Code'] ?? ''),
            'email'        => $em,
            'userid'       => $em,
            'username'     => $em,
            'street'       => trim($kisRec['Address'] ?? '') !== '' ? trim($kisRec['Address']) : trim($kisRec['Address 2'] ?? ''),
            'zipcode'      => trim($kisRec['Post Code'] ?? ''),
            'city'         => trim($kisRec['City'] ?? ''),
            'country'      => trim($kisRec['Country_Region Code'] ?? ''),
            'status'       => 'ok',
            'source'       => 'KIS Import',
            'password'     => $defaultCredential,
            'access_token' => $defaultCredential,
            'onetimetoken' => $defaultCredential,
            'timestamp'    => date('Y-m-d H:i:s'),
        ];

        $fields = array_keys($data);
        $phs    = array_map(fn($f) => ":$f", $fields);
        $sql    = 'INSERT INTO user (' . implode(',', $fields) . ') VALUES (' . implode(',', $phs) . ')';

        try {
            $ins = $db->prepare($sql);
            foreach ($data as $k => $v) {
                $ins->bindValue(":$k", $v === '' ? null : $v);
            }
            $ins->execute();
            $imported[] = ['uid' => $newUid, 'email' => $em, 'name' => $data['name'], 'id' => $data['id']];
        } catch (Throwable $e) {
            $errors[] = ['email' => $email, 'msg' => $e->getMessage()];
        }
    }

    echo json_encode(compact('imported', 'skipped', 'errors') + ['ok' => true]);
    exit;
}

require_once __DIR__ . '/layout.php';

// ── KIS queries ───────────────────────────────────────────────────────────────
$kisError     = null;
$kisTable     = null;
$kisAllTables = [];
$kisTotal     = null;
$kisOk        = null;
$kisNoEmail   = null;
$okEmailSet   = []; // lowercase KIS-OK-emails for cross-DB comparison
$kisStatusCol = null;

try {
    $kis = getKisDb();

    // Find all Mitgliederliste tables via SHOW TABLES (avoids information_schema issues)
    $allKisTables = $kis->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $filtered = array_filter($allKisTables, fn($t) => stripos($t, 'mitgliederliste') === 0);

    // Sort by numeric suffix (highest x first)
    usort($filtered, function ($a, $b) {
        $numA = (int)preg_replace('/\D/', '', substr($a, 15));
        $numB = (int)preg_replace('/\D/', '', substr($b, 15));
        return $numB <=> $numA;
    });

    $kisAllTables = array_values($filtered);

    if (empty($kisAllTables)) {
        $kisError = 'Keine Tabelle „mitgliederliste*" in der KIS-Datenbank gefunden. '
                  . 'Vorhandene Tabellen: ' . implode(', ', array_slice($allKisTables, 0, 10));
    } else {
        $kisTable = $kisAllTables[0];
        $qt = '`' . str_replace('`', '', $kisTable) . '`';

        // Detect Status column name + store all columns
        $kisAllCols = [];
        try {
            $kisAllCols = $kis->query("SHOW COLUMNS FROM $qt")->fetchAll(PDO::FETCH_COLUMN);
            foreach (['Address Status Code', 'Status', 'status', 'Mitgliedsstatus', 'Membership Status'] as $c) {
                if (in_array($c, $kisAllCols, true)) { $kisStatusCol = $c; break; }
            }
        } catch (Throwable) {}

        // 1. Total members
        $kisTotal = (int)$kis->query("SELECT COUNT(*) FROM $qt")->fetchColumn();

        // 2. Status OK
        if ($kisStatusCol !== null) {
            try {
                $kisOk = (int)$kis->query(
                    "SELECT COUNT(*) FROM $qt WHERE `" . str_replace('`', '', $kisStatusCol) . "` = 'OK'"
                )->fetchColumn();
            } catch (Throwable $e) {
                $kisOk = null;
            }
        }

        // 3. Without email
        try {
            $kisNoEmail = (int)$kis->query(
                "SELECT COUNT(*) FROM $qt WHERE TRIM(COALESCE(`E-Mail`, '')) = ''"
            )->fetchColumn();
        } catch (Throwable) {
            $kisNoEmail = null;
        }

        // 4. Load OK-member emails for cross-DB comparison
        if ($kisOk !== null && $kisOk > 0) {
            try {
                $scSafe = str_replace('`', '', $kisStatusCol);
                $st = $kis->query(
                    "SELECT LOWER(TRIM(`E-Mail`)) AS em FROM $qt
                     WHERE `$scSafe` = 'OK' AND TRIM(COALESCE(`E-Mail`, '')) != ''"
                );
                while ($em = $st->fetchColumn()) {
                    if ($em !== '') $okEmailSet[$em] = true;
                }
            } catch (Throwable) {}
        }
    }
} catch (Throwable $e) {
    $kisError = $e->getMessage();
}

// ── Main DB queries ───────────────────────────────────────────────────────────
$dbError        = null;
$kisInUser      = null;
$userEmailCache = [];
$frbTotal    = null;
$frb3weeks   = null;
$frbForm     = null;
$frbInUser   = null;
$frbSources  = [];

try {
    $db = getDb();

    // Load user email set (kept for detail list below)
    try {
        $st = $db->query(
            "SELECT LOWER(TRIM(email)) FROM user
             WHERE email IS NOT NULL AND TRIM(email) != '' AND TRIM(email) != '0'"
        );
        while ($em = $st->fetchColumn()) {
            if ($em !== '') $userEmailCache[$em] = true;
        }
    } catch (Throwable) {}

    // Cross-DB intersection: KIS OK members → user
    if (!empty($okEmailSet)) {
        try {
            $kisInUser = 0;
            foreach (array_keys($okEmailSet) as $em) {
                if (isset($userEmailCache[$em])) $kisInUser++;
            }
        } catch (Throwable) {
            $kisInUser = null;
        }
    } elseif ($kisOk === 0) {
        $kisInUser = 0;
    }

    // frbobject: total
    try {
        $frbTotal = (int)$db->query("SELECT COUNT(*) FROM frbobject")->fetchColumn();
    } catch (Throwable) {}

    // frbobject: last 3 weeks
    try {
        $frb3weeks = (int)$db->query(
            "SELECT COUNT(*) FROM frbobject WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 3 WEEK)"
        )->fetchColumn();
    } catch (Throwable) {}

    // frbobject: via Mitgliedsformular (source_name)
    try {
        $frbForm = (int)$db->query(
            "SELECT COUNT(*) FROM frbobject WHERE LOWER(source_name) LIKE '%mitglied%'"
        )->fetchColumn();
    } catch (Throwable) {}

    // frbobject: source_name breakdown (top 12, for reference)
    try {
        $frbSources = $db->query(
            "SELECT COALESCE(source_name, '(leer)') AS source_name, COUNT(*) AS cnt
             FROM frbobject
             GROUP BY source_name
             ORDER BY cnt DESC
             LIMIT 12"
        )->fetchAll();
    } catch (Throwable) {}

    // frbobject: how many records have an email that exists in user
    try {
        $frbInUser = (int)$db->query(
            "SELECT COUNT(*) FROM frbobject f
             WHERE f.email IS NOT NULL AND TRIM(f.email) != ''
             AND EXISTS (
                 SELECT 1 FROM user u
                 WHERE LOWER(TRIM(u.email)) = LOWER(TRIM(f.email))
             )"
        )->fetchColumn();
    } catch (Throwable) {}

} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

// ── KIS: Mitglieder nicht in user (Detailliste) ───────────────────────────────
$mouNotInUser    = [];
$mouNotInUserErr = null;
$mouDisplayCols  = [];
$mouStatusValues = [];

if (!$kisError && $kisTable !== null && !empty($kisAllCols)) {
    try {
        // Pick display columns in preferred order
        $preferred = [
            'Mitgliedsnummer', 'MitgliedsNr', 'Nummer', 'Nr', 'ID', 'MitgliedsID',
            'Vorname', 'Nachname', 'Name',
            'E-Mail',
            $kisStatusCol ?? 'Status',
            'PLZ', 'Ort', 'Stadt',
        ];
        foreach ($preferred as $c) {
            if ($c !== null && in_array($c, $kisAllCols, true) && !in_array($c, $mouDisplayCols, true)) {
                $mouDisplayCols[] = $c;
            }
        }
        if (empty($mouDisplayCols)) {
            $mouDisplayCols = array_slice($kisAllCols, 0, 7);
        }

        $colSql  = implode(', ', array_map(fn($c) => '`' . str_replace('`', '', $c) . '`', $mouDisplayCols));
        $scSafe  = $kisStatusCol ? str_replace('`', '', $kisStatusCol) : null;
        $orderBy = $scSafe ? "ORDER BY `$scSafe`" : '';
        $st = $kis->query("SELECT $colSql FROM $qt $orderBy");

        while ($row = $st->fetch()) {
            $em = strtolower(trim($row['E-Mail'] ?? ''));
            if ($em === '' || !isset($userEmailCache[$em])) {
                $mouNotInUser[] = $row;
                if ($scSafe && isset($row[$kisStatusCol])) {
                    $mouStatusValues[$row[$kisStatusCol]] = true;
                }
            }
        }
        ksort($mouStatusValues);
    } catch (Throwable $e) {
        $mouNotInUserErr = $e->getMessage();
    }
}

// ── Render ────────────────────────────────────────────────────────────────────
layoutStart('Mitglieder-Übersicht', 'mitglieder_uebersicht', 'mitglieder');

function mouPct(mixed $part, mixed $total): string {
    if ($part === null || $total === null || (int)$total === 0) return '';
    return round((int)$part / (int)$total * 100, 1) . '%';
}
function mouFmt(mixed $v): string {
    if ($v === null) return '—';
    return number_format((int)$v, 0, ',', '.');
}
function mouCard(string $icon, string $label, mixed $value, string $color, string $sub = ''): void {
    echo '<div class="col">';
    echo '<div class="card border-0 shadow-sm h-100"><div class="card-body py-3">';
    echo '<div class="d-flex align-items-center gap-2 mb-1">';
    echo '<i class="bi ' . $icon . ' text-' . $color . '"></i>';
    echo '<span class="text-muted small fw-semibold">' . e($label) . '</span>';
    echo '</div>';
    $cls = $value === null ? 'text-muted' : 'text-' . $color;
    echo '<div class="fw-bold fs-4 ' . $cls . '">' . mouFmt($value) . '</div>';
    if ($sub !== '') echo '<div style="font-size:.72rem;color:#6c757d;margin-top:.1rem">' . $sub . '</div>';
    echo '</div></div></div>';
}
?>
<style>
.mou-sep {
    font-size:.7rem; font-weight:700; text-transform:uppercase;
    letter-spacing:.07em; color:#6c757d;
    margin:1.75rem 0 .65rem;
    display:flex; align-items:center; gap:.5rem;
}
.mou-sep::after { content:''; flex:1; height:1px; background:#dee2e6; }
</style>

<div class="container-fluid py-3" style="max-width:1120px">

<!-- Header -->
<div class="d-flex align-items-center gap-3 mb-2 flex-wrap">
    <h5 class="mb-0 fw-bold">
        <i class="bi bi-bar-chart-steps me-2 text-primary"></i>Mitglieder-Übersicht
    </h5>
    <?php if ($kisTable): ?>
    <span class="badge bg-light text-secondary border fw-normal" style="font-size:.72rem">
        <i class="bi bi-table me-1"></i><?= e($kisTable) ?>
    </span>
    <?php endif; ?>
    <?php if (count($kisAllTables) > 1): ?>
    <span class="text-muted small">
        <i class="bi bi-info-circle me-1"></i><?= count($kisAllTables) ?> Tabellen gefunden &middot; aktuellste gewählt
    </span>
    <?php endif; ?>
    <span class="ms-auto text-muted small"><?= e(date('d.m.Y H:i')) ?></span>
</div>

<?php if ($kisError): ?>
<div class="alert alert-danger mt-2">
    <i class="bi bi-exclamation-triangle me-2"></i><strong>KIS-Datenbankfehler:</strong> <?= e($kisError) ?>
</div>
<?php endif; ?>
<?php if ($dbError): ?>
<div class="alert alert-danger mt-2">
    <i class="bi bi-exclamation-triangle me-2"></i><strong>Datenbankfehler:</strong> <?= e($dbError) ?>
</div>
<?php endif; ?>

<!-- ── 1: KIS Mitgliederliste ─────────────────────────────────────────────── -->
<div class="mou-sep">
    <i class="bi bi-database-fill-check text-primary"></i>KIS · <?= e($kisTable ?? 'Mitgliederliste') ?>
    <?php if ($kisStatusCol === null && !$kisError): ?>
    <span class="badge bg-warning text-dark fw-normal ms-1" style="font-size:.65rem">
        <i class="bi bi-exclamation-triangle me-1"></i>Status-Spalte nicht erkannt
    </span>
    <?php endif; ?>
</div>
<div class="row row-cols-1 row-cols-md-3 g-3">
<?php
mouCard('bi-people-fill',      'Mitglieder gesamt',   $kisTotal,   'primary');
mouCard('bi-check-circle-fill','Status „OK"',          $kisOk,      'success',
    ($kisStatusCol ? mouPct($kisOk, $kisTotal) . ' aller Mitglieder' : 'Spalte „' . ($kisStatusCol ?? 'Status') . '" nicht gefunden'));
mouCard('bi-envelope-slash',   'Ohne E-Mail-Adresse', $kisNoEmail, 'warning',
    mouPct($kisNoEmail, $kisTotal) . ($kisNoEmail !== null ? ' ohne E-Mail' : ''));
?>
</div>

<!-- ── 2: KIS ↔ user ─────────────────────────────────────────────────────── -->
<div class="mou-sep">
    <i class="bi bi-arrow-left-right text-info"></i>Abgleich KIS ↔ user-Tabelle
</div>
<div class="row row-cols-1 row-cols-md-3 g-3">
<?php
$pctKisInUser = mouPct($kisInUser, $kisOk);
mouCard('bi-person-check-fill',
    'OK-Mitglieder (KIS) auch in user',
    $kisInUser,
    'info',
    ($pctKisInUser ? $pctKisInUser . ' der ' . mouFmt($kisOk) . ' OK-Mitglieder' : ''));
?>
</div>

<!-- ── 3: frbobject ──────────────────────────────────────────────────────── -->
<div class="mou-sep">
    <i class="bi bi-collection-fill text-danger"></i>frbobject
</div>
<div class="row row-cols-1 row-cols-md-4 g-3">
<?php
mouCard('bi-collection',       'Datensätze gesamt',     $frbTotal,  'primary');
mouCard('bi-calendar2-week',   'Letzten 3 Wochen',      $frb3weeks, 'success',
    mouPct($frb3weeks, $frbTotal) . ($frb3weeks !== null ? ' aller Einträge' : ''));
mouCard('bi-ui-checks-grid',   'Via Mitgliedsformular', $frbForm,   'warning',
    mouPct($frbForm, $frbTotal) . ($frbForm !== null ? ' · source_name LIKE %mitglied%' : ''));
mouCard('bi-person-check-fill','Einträge in user',       $frbInUser, 'info',
    mouPct($frbInUser, $frbTotal) . ($frbInUser !== null ? ' aller frbobject-Einträge' : ''));
?>
</div>

<!-- source_name Aufschlüsselung -->
<?php if (!empty($frbSources)): ?>
<div class="mt-4">
    <div class="d-flex align-items-center gap-2 mb-2">
        <h6 class="fw-semibold mb-0 small">
            <i class="bi bi-diagram-3 me-1 text-muted"></i>frbobject &mdash; source_name
        </h6>
        <span class="text-muted small">Top <?= count($frbSources) ?></span>
    </div>
    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0" style="font-size:.82rem">
                <thead class="table-light">
                    <tr>
                        <th>source_name</th>
                        <th class="text-end">Anzahl</th>
                        <th class="text-end" style="min-width:120px">Anteil</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($frbSources as $src):
                    $cnt    = (int)$src['cnt'];
                    $pct    = ($frbTotal && $frbTotal > 0) ? round($cnt / $frbTotal * 100, 1) : 0;
                    $isForm = stripos($src['source_name'] ?? '', 'mitglied') !== false;
                ?>
                <tr <?= $isForm ? 'class="table-warning"' : '' ?>>
                    <td>
                        <?= e($src['source_name']) ?>
                        <?php if ($isForm): ?>
                        <span class="badge bg-warning text-dark ms-1" style="font-size:.6rem">Mitgliedsformular</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold"><?= number_format($cnt, 0, ',', '.') ?></td>
                    <td class="text-end">
                        <div class="d-flex align-items-center justify-content-end gap-2">
                            <div class="progress flex-grow-1" style="height:5px;min-width:60px;max-width:120px">
                                <div class="progress-bar <?= $isForm ? 'bg-warning' : 'bg-secondary bg-opacity-50' ?>"
                                     style="width:<?= min(100, $pct * 2) ?>%"></div>
                            </div>
                            <span class="text-muted" style="min-width:38px;text-align:right"><?= $pct ?>%</span>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ── 4: KIS-Mitglieder nicht in user ───────────────────────────────────── -->
<div class="mou-sep">
    <i class="bi bi-person-x-fill text-danger"></i>
    KIS-Mitglieder <strong>nicht</strong> in user-Tabelle
    <?php if (!empty($mouNotInUser)): ?>
    <span class="badge bg-danger ms-1"><?= number_format(count($mouNotInUser), 0, ',', '.') ?></span>
    <?php endif; ?>
</div>

<?php if ($mouNotInUserErr): ?>
<div class="alert alert-warning py-2">
    <i class="bi bi-exclamation-triangle me-1"></i><?= e($mouNotInUserErr) ?>
</div>
<?php elseif (empty($mouNotInUser) && !$kisError): ?>
<div class="alert alert-success py-2">
    <i class="bi bi-check-circle me-1"></i>Alle KIS-Mitglieder mit E-Mail-Adresse sind in der user-Tabelle vorhanden.
</div>
<?php elseif (!empty($mouNotInUser)): ?>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-transparent border-bottom py-2 d-flex flex-wrap align-items-center gap-2">
        <!-- Suchfeld -->
        <input type="search" id="mouSearch" class="form-control form-control-sm" placeholder="Suchen…"
               style="max-width:240px">
        <!-- Status-Filter -->
        <?php if (!empty($mouStatusValues)): ?>
        <div class="d-flex flex-wrap gap-1" id="mouStatusFilter">
            <button class="btn btn-sm btn-secondary active" data-status="">Alle</button>
            <?php foreach (array_keys($mouStatusValues) as $sv): ?>
            <button class="btn btn-sm btn-outline-secondary" data-status="<?= e($sv) ?>"><?= e($sv) ?></button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <!-- Ohne E-Mail ausblenden -->
        <button class="btn btn-sm btn-outline-warning" id="mouHideNoEmail" title="Einträge ohne E-Mail-Adresse ausblenden">
            <i class="bi bi-envelope-slash me-1"></i>Ohne E-Mail ausblenden
        </button>
        <!-- Import-Button -->
        <button class="btn btn-sm btn-success disabled" id="mouImportBtn" disabled title="Auswahl in user-Tabelle übernehmen">
            <i class="bi bi-person-plus-fill me-1"></i>Übernehmen
            <span class="badge bg-white text-success ms-1" id="mouSelCount">0</span>
        </button>
        <!-- Zähler -->
        <span class="ms-auto text-muted small">
            <span id="mouCount"><?= count($mouNotInUser) ?></span> Einträge
        </span>
        <!-- CSV-Export -->
        <button class="btn btn-sm btn-outline-secondary" id="mouExportBtn" title="CSV-Export">
            <i class="bi bi-download me-1"></i>CSV
        </button>
    </div>
    <div class="table-responsive" style="max-height:520px;overflow-y:auto">
        <table class="table table-sm table-hover mb-0" id="mouTable" style="font-size:.80rem">
            <thead class="table-light" style="position:sticky;top:0;z-index:1">
                <tr>
                    <th style="width:2rem">
                        <input type="checkbox" id="mouSelectAll" title="Alle sichtbaren auswählen">
                    </th>
                    <?php foreach ($mouDisplayCols as $col): ?>
                    <th class="text-nowrap"><?= e($col) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php
            $statusColIdx = $kisStatusCol ? array_search($kisStatusCol, $mouDisplayCols) : false;
            foreach ($mouNotInUser as $row):
                $statusVal = $kisStatusCol ? ($row[$kisStatusCol] ?? '') : '';
                $rowEm     = strtolower(trim($row['E-Mail'] ?? ''));
                $noEmail   = $rowEm === '';
            ?>
            <tr class="mou-row" data-status="<?= e($statusVal) ?>"
                data-noemail="<?= $noEmail ? '1' : '0' ?>"
                data-email="<?= e(strtolower(trim($row['E-Mail'] ?? ''))) ?>"
                data-search="<?= e(strtolower(implode(' ', $row))) ?>">
                <td>
                    <?php if (!$noEmail): ?>
                    <input type="checkbox" class="mou-check"
                           value="<?= e(strtolower(trim($row['E-Mail']))) ?>">
                    <?php endif; ?>
                </td>
                <?php foreach ($mouDisplayCols as $col):
                    $val = $row[$col] ?? '';
                    $isEmail  = $col === 'E-Mail';
                    $isStat   = $col === $kisStatusCol;
                ?>
                <td class="<?= $isEmail && $noEmail ? 'text-muted fst-italic' : '' ?>">
                    <?php if ($isEmail && $noEmail): ?>
                    <span class="badge bg-warning text-dark" style="font-size:.6rem">Keine E-Mail</span>
                    <?php elseif ($isStat && $val !== ''): ?>
                    <span class="badge <?= $val === 'OK' ? 'bg-success' : 'bg-secondary' ?> bg-opacity-75"
                          style="font-size:.68rem"><?= e($val) ?></span>
                    <?php else: ?>
                    <?= e($val) ?>
                    <?php endif; ?>
                </td>
                <?php endforeach; ?>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer text-muted small py-1 px-3 d-none" id="mouNoResults">
        Keine Einträge für diesen Filter.
    </div>
</div>

<script>
(function () {
    const rows      = document.querySelectorAll('#mouTable tbody .mou-row');
    const searchEl  = document.getElementById('mouSearch');
    const countEl   = document.getElementById('mouCount');
    const noRes     = document.getElementById('mouNoResults');
    const statusBtns     = document.querySelectorAll('#mouStatusFilter button');
    const hideNoEmailBtn = document.getElementById('mouHideNoEmail');
    const importBtn      = document.getElementById('mouImportBtn');
    const selCountEl     = document.getElementById('mouSelCount');
    const selectAllEl    = document.getElementById('mouSelectAll');
    let activeStatus  = '';
    let hideNoEmail   = false;

    function getChecks() {
        return document.querySelectorAll('#mouTable tbody .mou-check');
    }
    function updateSelCount() {
        const n = document.querySelectorAll('#mouTable tbody .mou-check:checked').length;
        if (selCountEl) selCountEl.textContent = n;
        if (importBtn) {
            importBtn.disabled = n === 0;
            importBtn.classList.toggle('disabled', n === 0);
        }
        if (selectAllEl) {
            const visible = Array.from(getChecks()).filter(function (c) {
                return c.closest('tr').style.display !== 'none';
            });
            selectAllEl.indeterminate = false;
            if (n === 0) selectAllEl.checked = false;
            else if (visible.every(function (c) { return c.checked; })) selectAllEl.checked = true;
            else { selectAllEl.checked = false; selectAllEl.indeterminate = true; }
        }
    }

    function applyFilter() {
        const q = searchEl ? searchEl.value.toLowerCase() : '';
        let visible = 0;
        rows.forEach(function (r) {
            const matchStatus  = activeStatus === '' || r.dataset.status === activeStatus;
            const matchSearch  = q === '' || r.dataset.search.includes(q);
            const matchNoEmail = !hideNoEmail || r.dataset.noemail !== '1';
            const show = matchStatus && matchSearch && matchNoEmail;
            r.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        if (countEl) countEl.textContent = visible;
        if (noRes) noRes.classList.toggle('d-none', visible > 0);
        updateSelCount();
    }

    if (searchEl) searchEl.addEventListener('input', applyFilter);

    statusBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            statusBtns.forEach(function (b) {
                b.classList.remove('active', 'btn-secondary');
                b.classList.add('btn-outline-secondary');
            });
            btn.classList.add('active', 'btn-secondary');
            btn.classList.remove('btn-outline-secondary');
            activeStatus = btn.dataset.status;
            applyFilter();
        });
    });

    if (hideNoEmailBtn) {
        hideNoEmailBtn.addEventListener('click', function () {
            hideNoEmail = !hideNoEmail;
            hideNoEmailBtn.classList.toggle('btn-outline-warning', !hideNoEmail);
            hideNoEmailBtn.classList.toggle('btn-warning', hideNoEmail);
            applyFilter();
        });
    }

    // Checkboxen: Einzel-Änderung
    document.querySelector('#mouTable tbody').addEventListener('change', function (e) {
        if (e.target.classList.contains('mou-check')) updateSelCount();
    });

    // Select-All: nur sichtbare Zeilen mit Checkbox
    if (selectAllEl) {
        selectAllEl.addEventListener('change', function () {
            const visible = Array.from(getChecks()).filter(function (c) {
                return c.closest('tr').style.display !== 'none';
            });
            visible.forEach(function (c) { c.checked = selectAllEl.checked; });
            updateSelCount();
        });
    }

    // Import
    if (importBtn) {
        importBtn.addEventListener('click', function () {
            const emails = Array.from(document.querySelectorAll('#mouTable tbody .mou-check:checked'))
                               .map(function (c) { return c.value; });
            if (emails.length === 0) return;

            importBtn.disabled = true;
            importBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importiere…';

            const fd = new FormData();
            fd.append('csrf_token', '<?= e(csrfToken()) ?>');
            fd.append('kis_table',  '<?= e($kisTable ?? '') ?>');
            emails.forEach(function (em) { fd.append('emails[]', em); });

            fetch('mitglieder_uebersicht.php?action=kis_import', {method: 'POST', body: fd})
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    importBtn.innerHTML = '<i class="bi bi-person-plus-fill me-1"></i>Übernehmen <span class="badge bg-white text-success ms-1" id="mouSelCount">0</span>';
                    importBtn.disabled = true;
                    importBtn.classList.add('disabled');

                    if (!data.ok) {
                        showMouAlert('danger', '<i class="bi bi-x-circle me-1"></i>' + (data.error || 'Unbekannter Fehler.'));
                        return;
                    }

                    // Importierte Zeilen aus der Tabelle entfernen
                    const importedEmails = (data.imported || []).map(function (r) { return r.email.toLowerCase(); });
                    importedEmails.forEach(function (em) {
                        const row = document.querySelector('#mouTable tbody tr[data-email="' + CSS.escape(em) + '"]');
                        if (row) row.remove();
                    });
                    // Gesamtzähler aktualisieren
                    const remaining = document.querySelectorAll('#mouTable tbody .mou-row').length;
                    if (countEl) countEl.textContent = remaining;
                    // Erfolgsmeldung
                    const parts = [];
                    if (data.imported && data.imported.length) parts.push('<strong>' + data.imported.length + '</strong> importiert');
                    if (data.skipped  && data.skipped.length)  parts.push(data.skipped.length + ' bereits vorhanden (übersprungen)');
                    if (data.errors   && data.errors.length)   parts.push(data.errors.length + ' Fehler');
                    showMouAlert(data.errors && data.errors.length ? 'warning' : 'success',
                        '<i class="bi bi-check-circle me-1"></i>' + (parts.join(' · ') || 'Keine Änderungen.'));
                    updateSelCount();
                })
                .catch(function (err) {
                    importBtn.innerHTML = '<i class="bi bi-person-plus-fill me-1"></i>Übernehmen <span class="badge bg-white text-success ms-1" id="mouSelCount">0</span>';
                    importBtn.disabled = false;
                    importBtn.classList.remove('disabled');
                    showMouAlert('danger', 'Netzwerkfehler: ' + err.message);
                });
        });
    }

    function showMouAlert(type, html) {
        let el = document.getElementById('mouImportAlert');
        if (!el) {
            el = document.createElement('div');
            el.id = 'mouImportAlert';
            el.className = 'alert alert-' + type + ' py-2 mt-2 mb-0 mx-3';
            el.style.fontSize = '.82rem';
            const footer = document.getElementById('mouNoResults');
            footer.parentNode.insertBefore(el, footer);
        }
        el.className = 'alert alert-' + type + ' py-2 mt-2 mb-0 mx-3';
        el.innerHTML = html;
    }

    // CSV-Export
    const exportBtn = document.getElementById('mouExportBtn');
    if (exportBtn) {
        exportBtn.addEventListener('click', function () {
            const headers = Array.from(document.querySelectorAll('#mouTable thead th'))
                                 .map(function (th) { return '"' + th.textContent.trim().replace(/"/g, '""') + '"'; });
            const csvRows = [headers.join(',')];
            rows.forEach(function (r) {
                if (r.style.display === 'none') return;
                const cells = Array.from(r.querySelectorAll('td')).map(function (td) {
                    return '"' + td.textContent.trim().replace(/"/g, '""') + '"';
                });
                csvRows.push(cells.join(','));
            });
            const blob = new Blob(['﻿' + csvRows.join('\r\n')], {type: 'text/csv;charset=utf-8'});
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = 'kis_nicht_in_user_<?= date('Ymd') ?>.csv';
            a.click();
        });
    }
})();
</script>

<?php endif; ?>

</div><!-- /container -->
<?php layoutEnd(); ?>
