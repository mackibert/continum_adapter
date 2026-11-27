<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
requireModule('sync_report');

function syncReportDb(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            env('DB_HOST_' . $origin, 'localhost'),
            env('DB_PORT_' . $origin, '3306'),
            env('DB_NAME_' . $origin)
        ),
        env('DB_USER_' . $origin),
        env('DB_PASS_' . $origin),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    return $pdo;
}

function parseSyncDt(string $raw, string $default): string {
    $ts = strtotime(str_replace('T', ' ', trim($raw)));
    return $ts !== false ? date('Y-m-d H:i:s', $ts) : $default;
}

// ── Filter-Parameter ──────────────────────────────────────────────────────────
$diffFrom   = isset($_GET['diff_from']) ? parseSyncDt($_GET['diff_from'], date('Y-m-d H:i:s', strtotime('-24 hours'))) : date('Y-m-d H:i:s', strtotime('-24 hours'));
$diffTo     = isset($_GET['diff_to'])   ? parseSyncDt($_GET['diff_to'],   date('Y-m-d H:i:s'))                         : date('Y-m-d H:i:s');
$changeType = in_array($_GET['change_type'] ?? '', ['NEW', 'MODIFIED', 'DELETED']) ? $_GET['change_type'] : '';

// ── Letzter Sync-Report ───────────────────────────────────────────────────────
$lastRunId        = null;
$lastRunAt        = null;
$reportByCategory = [];
$reportError      = null;

try {
    $db        = syncReportDb();
    $lastRunId = $db->query("SELECT run_id FROM user_sync_report ORDER BY run_at DESC LIMIT 1")->fetchColumn() ?: null;
    if ($lastRunId) {
        $stmt = $db->prepare("SELECT * FROM user_sync_report WHERE run_id = ? ORDER BY category, metric");
        $stmt->execute([$lastRunId]);
        foreach ($stmt->fetchAll() as $r) {
            $lastRunAt ??= $r['run_at'];
            $reportByCategory[$r['category']][] = $r;
        }
    }
} catch (PDOException $e) {
    $reportError = $e->getMessage();
}

// ── Diff-Änderungen ───────────────────────────────────────────────────────────
$diffRows    = [];
$diffStats   = ['NEW' => 0, 'MODIFIED' => 0, 'DELETED' => 0];
$diffTotal   = 0;
$diffError   = null;
$emailUidMap = [];

try {
    $db     = syncReportDb();
    $binds  = [$diffFrom, $diffTo];
    $wc     = 'WHERE run_at >= ? AND run_at <= ?';

    if ($changeType) {
        $wc     .= ' AND change_type = ?';
        $binds[] = $changeType;
    }

    // Statistik pro Änderungsart (immer ohne change_type-Filter für Übersicht)
    $sStmt = $db->prepare("SELECT change_type, COUNT(*) AS cnt FROM user_sync_diff WHERE run_at >= ? AND run_at <= ? GROUP BY change_type");
    $sStmt->execute([$diffFrom, $diffTo]);
    foreach ($sStmt->fetchAll() as $r) {
        $diffStats[$r['change_type']] = (int)$r['cnt'];
        $diffTotal += (int)$r['cnt'];
    }

    // Zeilen (max. 500)
    $stmt = $db->prepare("SELECT * FROM user_sync_diff $wc ORDER BY run_at DESC, id DESC LIMIT 500");
    $stmt->execute($binds);
    $diffRows = $stmt->fetchAll();

    // E-Mail → UID (neuester User-Eintrag)
    $emails = array_unique(array_filter(array_column($diffRows, 'email')));
    if ($emails) {
        $ph = implode(',', array_fill(0, count($emails), '?'));
        $u  = $db->prepare("SELECT email, uid FROM user WHERE email COLLATE utf8mb4_unicode_ci IN ($ph) ORDER BY timestamp DESC");
        $u->execute(array_values($emails));
        foreach ($u->fetchAll() as $r) {
            $emailUidMap[$r['email']] ??= $r['uid'];
        }
    }
} catch (PDOException $e) {
    $diffError = $e->getMessage();
}

// ── Helpers ───────────────────────────────────────────────────────────────────
$trunc = fn(string $v, int $n = 60): string => mb_strlen($v) > $n ? mb_substr($v, 0, $n - 1) . '…' : $v;

layoutStart('Sync-Report', 'sync_report', 'mitglieder');
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h5 class="mb-0 fw-bold"><i class="bi bi-arrow-repeat me-2"></i>Sync-Report</h5>
</div>

<!-- ── Letzter Sync ───────────────────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center py-2">
        <span><i class="bi bi-clipboard-data-fill me-2"></i>Letzter Sync</span>
        <?php if ($lastRunId): ?>
        <div class="d-flex gap-3 align-items-center">
            <?php if ($lastRunAt): ?>
            <span class="text-muted small"><i class="bi bi-clock me-1"></i><?= e(substr($lastRunAt, 0, 16)) ?></span>
            <?php endif; ?>
            <span class="badge bg-secondary font-monospace">Run <?= e($lastRunId) ?></span>
        </div>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if ($reportError): ?>
        <div class="alert alert-danger mb-0">
            <i class="bi bi-exclamation-triangle me-2"></i><?= e($reportError) ?>
        </div>
        <?php elseif (empty($reportByCategory)): ?>
        <div class="text-muted small py-2">
            <i class="bi bi-inbox me-2"></i>Keine Sync-Report-Daten vorhanden.
        </div>
        <?php else: ?>
        <div class="row g-3">
        <?php foreach ($reportByCategory as $category => $rows): ?>
        <div class="col-md-6 col-xl-4">
            <div class="rounded border p-3 h-100" style="background:#f8f9fb;">
                <div class="text-uppercase fw-semibold small text-muted border-bottom pb-2 mb-2">
                    <i class="bi bi-tag-fill me-1"></i><?= e($category) ?>
                </div>
                <table class="table table-sm mb-0" style="font-size:12.5px;">
                <tbody>
                <?php foreach ($rows as $r):
                    $valFull = (string)($r['value'] ?? '');
                    $valDisplay = $trunc($valFull);
                ?>
                <tr>
                    <td class="text-muted py-1 border-0 pe-3" style="width:55%"><?= e($r['metric']) ?></td>
                    <td class="fw-semibold py-1 border-0" <?= $valFull !== $valDisplay ? 'title="' . e($valFull) . '"' : '' ?>>
                        <?= e($valDisplay) ?: '<span class="text-muted">–</span>' ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                </table>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ── Diff-Änderungen ───────────────────────────────────────────────────── -->
<div class="card">
    <div class="card-header py-2">
        <i class="bi bi-list-columns-reverse me-2"></i>Änderungen
    </div>
    <div class="card-body">

        <!-- Filter-Formular -->
        <form method="GET" class="row g-2 align-items-end mb-3">
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1">Von</label>
                <input type="datetime-local" name="diff_from" class="form-control form-control-sm"
                       value="<?= e(date('Y-m-d\TH:i', strtotime($diffFrom))) ?>">
            </div>
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1">Bis</label>
                <input type="datetime-local" name="diff_to" class="form-control form-control-sm"
                       value="<?= e(date('Y-m-d\TH:i', strtotime($diffTo))) ?>">
            </div>
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1">Änderungsart</label>
                <select name="change_type" class="form-select form-select-sm">
                    <option value="">Alle Arten</option>
                    <option value="NEW"      <?= $changeType === 'NEW'      ? 'selected' : '' ?>>Neu</option>
                    <option value="MODIFIED" <?= $changeType === 'MODIFIED' ? 'selected' : '' ?>>Geändert</option>
                    <option value="DELETED"  <?= $changeType === 'DELETED'  ? 'selected' : '' ?>>Gelöscht</option>
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="bi bi-funnel me-1"></i>Filtern
                </button>
                <a href="sync_report.php" class="btn btn-outline-secondary btn-sm ms-1"
                   title="Zurück auf letzte 24 Stunden">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>24h
                </a>
            </div>
        </form>

        <?php if ($diffError): ?>
        <div class="alert alert-danger mb-0">
            <i class="bi bi-exclamation-triangle me-2"></i><?= e($diffError) ?>
        </div>

        <?php elseif ($diffTotal === 0): ?>
        <div class="alert alert-success mb-0">
            <i class="bi bi-check-circle me-2"></i>Keine Änderungen in diesem Zeitraum.
        </div>

        <?php else: ?>
        <!-- Statistik-Badges -->
        <div class="d-flex gap-2 mb-3 flex-wrap align-items-center">
            <?php if ($diffStats['NEW'] > 0): ?>
            <span class="badge bg-success px-3 py-2">
                <i class="bi bi-plus-circle-fill me-1"></i><?= number_format($diffStats['NEW'], 0, ',', '.') ?> Neu
            </span>
            <?php endif; ?>
            <?php if ($diffStats['MODIFIED'] > 0): ?>
            <span class="badge bg-warning text-dark px-3 py-2">
                <i class="bi bi-pencil-fill me-1"></i><?= number_format($diffStats['MODIFIED'], 0, ',', '.') ?> Geändert
            </span>
            <?php endif; ?>
            <?php if ($diffStats['DELETED'] > 0): ?>
            <span class="badge bg-danger px-3 py-2">
                <i class="bi bi-dash-circle-fill me-1"></i><?= number_format($diffStats['DELETED'], 0, ',', '.') ?> Gelöscht
            </span>
            <?php endif; ?>
            <?php if ($diffTotal > 500): ?>
            <span class="badge bg-secondary px-3 py-2">
                <i class="bi bi-exclamation-circle me-1"></i>Anzeige auf 500 Einträge begrenzt
            </span>
            <?php endif; ?>
        </div>

        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle" style="font-size:12.5px;">
                <thead class="table-light">
                    <tr>
                        <th style="width:130px">Zeitpunkt</th>
                        <th style="width:95px">Run-ID</th>
                        <th style="width:105px">Art</th>
                        <th>E-Mail</th>
                        <th style="width:145px">Feld</th>
                        <th style="width:190px">Alter Wert</th>
                        <th style="width:190px">Neuer Wert</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($diffRows as $r):
                    $email = $r['email'] ?? '';
                    $uid   = $emailUidMap[$email] ?? null;
                    [$changeClass, $changeIcon, $changeLabel] = match($r['change_type']) {
                        'NEW'      => ['text-success',             'bi-plus-circle-fill text-success', 'Neu'],
                        'DELETED'  => ['text-danger',              'bi-dash-circle-fill text-danger',  'Gelöscht'],
                        'MODIFIED' => ['text-warning fw-semibold', 'bi-pencil-fill text-warning',      'Geändert'],
                        default    => ['text-muted',               'bi-question-circle text-muted',    e($r['change_type'])],
                    };
                    $oldFull = (string)($r['old_value'] ?? '');
                    $newFull = (string)($r['new_value'] ?? '');
                    $oldDisp = $trunc($oldFull);
                    $newDisp = $trunc($newFull);
                ?>
                <tr>
                    <td class="text-nowrap text-muted small"><?= e(substr((string)($r['run_at'] ?? ''), 0, 16)) ?></td>
                    <td class="font-monospace text-muted" style="font-size:11px;"><?= e($r['run_id'] ?? '') ?></td>
                    <td class="text-nowrap">
                        <i class="bi <?= $changeIcon ?> me-1"></i>
                        <span class="<?= $changeClass ?>"><?= $changeLabel ?></span>
                    </td>
                    <td>
                        <?php if ($email): ?>
                            <?php if ($uid): ?>
                            <a href="index.php?action=view&uid=<?= urlencode($uid) ?>"
                               class="text-decoration-none small" title="Mitglied anzeigen">
                                <?= e($email) ?>
                            </a>
                            <?php else: ?>
                            <a href="index.php?action=search&q=<?= urlencode($email) ?>&field=email"
                               class="text-decoration-none small text-muted" title="Suche öffnen">
                                <?= e($email) ?>
                            </a>
                            <?php endif; ?>
                        <?php else: ?>
                        <span class="text-muted">–</span>
                        <?php endif; ?>
                    </td>
                    <td class="small font-monospace text-muted">
                        <?= e($r['field_name'] ?? '') ?: '<span class="text-muted">–</span>' ?>
                    </td>
                    <td class="small text-muted"
                        <?= $oldFull !== $oldDisp ? 'title="' . e($oldFull) . '"' : '' ?>
                        style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:190px;">
                        <?= e($oldDisp) ?: '<span class="text-muted">–</span>' ?>
                    </td>
                    <td class="small"
                        <?= $newFull !== $newDisp ? 'title="' . e($newFull) . '"' : '' ?>
                        style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:190px;">
                        <?= e($newDisp) ?: '<span class="text-muted">–</span>' ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

    </div>
</div>

<?php layoutEnd(); ?>
