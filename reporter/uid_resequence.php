<?php
/**
 * UID-Deduplizierung & Lückenfüllung — korrigiert doppelt vergebene sowie
 * fehlende (NULL/0) user.uid. Am Ende hat jeder Datensatz eine eindeutige UID.
 * Nur Administratoren. Dry-Run standardmäßig aktiv.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/uid_autofill.php';
requireLogin();
if (!isAdmin()) {
    setFlash('danger', 'Zugang verweigert.');
    header('Location: index.php?action=home');
    exit;
}

// JSON-Verifikations-Endpunkt: ?action=check
if (($_GET['action'] ?? '') === 'check') {
    header('Content-Type: application/json; charset=utf-8');
    $db    = getDb();
    $dups  = (int)$db->query(
        "SELECT COUNT(*) FROM (SELECT uid FROM user GROUP BY uid HAVING COUNT(*) > 1) t"
    )->fetchColumn();
    $nulls = (int)$db->query(
        "SELECT COUNT(*) FROM user WHERE uid IS NULL OR uid = 0"
    )->fetchColumn();
    echo json_encode(['duplicates' => $dups, 'null_uids' => $nulls, 'ok' => ($dups === 0 && $nulls === 0)]);
    exit;
}

$db      = getDb();
$execute = isset($_POST['execute']) && verifyCsrf();

// Plan ermitteln bzw. ausführen — zeilenweise per UPDATE … LIMIT 1, nur Spalte uid.
// Die `id`-Spalte ist NICHT eindeutig (mehrere Zeilen können id=0 / dieselbe id haben),
// daher werden Zeilen ausschließlich über uid + LIMIT 1 abgetragen. Details: uid_autofill.php.
$t0      = microtime(true);
$plan    = uidDedupeAndFill($db, $execute);
$elapsed = $execute ? round((microtime(true) - $t0) * 1000) : null;

$dupGroups     = $plan['dup_groups'];
$dupRows       = $plan['dup_rows'];
$nullUidCount  = $plan['missing'];
$reassignCount = $plan['reassigned'];
$ops           = $plan['ops'];

$done  = $plan['executed'];
$error = $plan['error'];

// ── Preview (max 200 Einträge) ─────────────────────────────────────────────
$preview = array_slice($ops, 0, 200);

layoutStart('UID-Deduplizierung', 'uid_resequence', 'admin');
?>

<div class="d-flex align-items-center gap-3 mb-4">
    <div>
        <h5 class="mb-0"><i class="bi bi-fingerprint me-2 text-warning"></i>UID-Deduplizierung</h5>
        <small class="text-muted">
            Behebt doppelt vergebene und fehlende <code>user.uid</code> — am Ende hat jeder Datensatz eine eindeutige UID.
        </small>
    </div>
    <a href="dbcheck.php" class="btn btn-outline-secondary btn-sm ms-auto">
        <i class="bi bi-arrow-left me-1"></i>Zurück
    </a>
</div>

<?php if ($done): ?>
<div class="alert alert-success d-flex align-items-center gap-2">
    <i class="bi bi-check-circle-fill fs-5"></i>
    <div>
        <strong>Deduplizierung abgeschlossen.</strong>
        <?= $reassignCount ?> UIDs neu vergeben · <?= $elapsed ?> ms
    </div>
</div>
<?php elseif ($error !== null): ?>
<div class="alert alert-danger">
    <strong>Fehler — Transaktion zurückgerollt:</strong><br>
    <code><?= e($error) ?></code>
</div>
<?php endif; ?>

<?php if (!$done): ?>

<!-- Statistik-Cards -->
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card border-0 shadow-sm text-center py-3">
            <div style="font-size:2rem;font-weight:700;color:#dc3545"><?= $dupRows ?></div>
            <div class="text-muted small">Dubletten-Zeilen<?= $dupGroups ? ' (' . $dupGroups . ' UID-Werte)' : '' ?></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm text-center py-3">
            <div style="font-size:2rem;font-weight:700;color:#6f42c1"><?= $nullUidCount ?></div>
            <div class="text-muted small">Fehlende UIDs (NULL / 0)</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm text-center py-3">
            <div style="font-size:2rem;font-weight:700;color:#0d6efd"><?= $reassignCount ?></div>
            <div class="text-muted small">UIDs werden neu vergeben</div>
        </div>
    </div>
</div>

<?php if (empty($ops)): ?>
<div class="alert alert-success">
    <i class="bi bi-check-circle me-2"></i>
    Keine Dubletten und keine fehlenden UIDs — jede <code>uid</code> ist bereits eindeutig.
</div>
<?php else: ?>

<!-- Hinweis -->
<div class="alert alert-info d-flex gap-2 mb-4">
    <i class="bi bi-info-circle-fill flex-shrink-0 mt-1"></i>
    <div>
        Bei Dubletten behält <strong>eine Zeile</strong> die UID, jede weitere erhält eine neue.
        Alle neuen UIDs werden so vergeben: zuerst die <strong>kleinste freie Lücke</strong> im vergebenen
        UID-Bereich, erst danach <code>MAX(uid)+1</code>.
        <br>Es wird <strong>ausschließlich die Spalte <code>uid</code></strong> geändert (zeilenweise per
        <code>UPDATE … LIMIT 1</code>) — sonst nichts. Die <code>id</code>-Spalte ist nicht eindeutig und wird
        nicht zur Zuordnung verwendet. Die Operation läuft in einer Transaktion — bei Fehler vollständiger Rollback.
    </div>
</div>

<!-- Preview-Tabelle -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header py-2 d-flex align-items-center gap-2">
        <i class="bi bi-table text-secondary"></i>
        <span class="fw-semibold small">Vorschau
            <?php if ($reassignCount > 200): ?>
                <span class="text-muted">(erste 200 von <?= $reassignCount ?>)</span>
            <?php endif; ?>
        </span>
        <span class="badge bg-warning text-dark ms-auto"><?= $reassignCount ?> Änderungen</span>
    </div>
    <div class="card-body p-0" style="max-height:420px;overflow-y:auto;">
        <table class="table table-sm table-hover mb-0" style="font-size:.8rem;">
            <thead class="table-light sticky-top">
                <tr>
                    <th class="ps-3">Bisherige UID</th>
                    <th>Neue UID</th>
                    <th class="pe-3">Grund</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($preview as $op): ?>
            <tr class="<?= $op['type'] === 'missing' ? 'table-light' : 'table-warning' ?>">
                <td class="ps-3 font-monospace text-muted">
                    <?= $op['old'] === null ? '<span class="badge bg-secondary">0 / NULL</span>' : (int)$op['old'] ?>
                </td>
                <td class="font-monospace fw-bold"><?= (int)$op['new'] ?></td>
                <td class="pe-3">
                    <?php if ($op['type'] === 'duplicate'): ?>
                        <span class="badge bg-warning text-dark" style="font-size:.65rem;">Dublette</span>
                    <?php else: ?>
                        <span class="badge bg-secondary" style="font-size:.65rem;">Fehlend</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Bestätigungsformular -->
<form method="POST" action="uid_resequence.php"
      onsubmit="return confirm('<?= $reassignCount ?> UIDs werden unwiderruflich neu vergeben. Jetzt ausführen?')">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="execute" value="1">
    <button type="submit" class="btn btn-warning">
        <i class="bi bi-fingerprint me-2"></i>
        UIDs bereinigen (<?= $reassignCount ?> Änderungen)
    </button>
    <a href="dbcheck.php" class="btn btn-outline-secondary ms-2">Abbrechen</a>
</form>

<?php endif; ?>
<?php endif; // !$done ?>

<?php layoutEnd(); ?>
