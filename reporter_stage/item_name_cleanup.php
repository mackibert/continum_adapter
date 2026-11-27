<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/item_name_cleanup.php';

requireLogin();
if (!isAdmin()) {
    http_response_code(403);
    exit('Zugang verweigert.');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrf()) {
    http_response_code(403);
    exit('Ungültiges Formular-Token.');
}

$error = null;
$catalog = [];
$snapshots = [];
try {
    $cleanup = new ItemNameCleanup(getDb());
    $cleanup->ensureSchema();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';
        if ($action === 'clean') {
            $result = $cleanup->clean((string)($_SESSION['admin_user'] ?? 'admin'));
            setFlash('success', "Snapshot #{$result['id']} erstellt; {$result['count']} Artikelnamen bereinigt.");
        } elseif ($action === 'restore') {
            $id = filter_input(INPUT_POST, 'snapshot_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || $id === null) {
                throw new InvalidArgumentException('Ungültige Snapshot-ID.');
            }
            $count = $cleanup->restore($id);
            setFlash('success', "Snapshot #$id wiederhergestellt; $count Artikelnamen zurückgesetzt.");
        } else {
            throw new InvalidArgumentException('Unbekannte Aktion.');
        }
        header('Location: item_name_cleanup.php');
        exit;
    }
    $catalog = $cleanup->catalog();
    $snapshots = $cleanup->snapshots();
} catch (Throwable $exception) {
    error_log('Artikelnamen-Bereinigung: ' . $exception->getMessage());
    $error = $exception->getMessage();
    if (isset($cleanup)) {
        try {
            $catalog = $cleanup->catalog();
            $snapshots = $cleanup->snapshots();
        } catch (Throwable $readException) {
            error_log('Artikelnamen-Bereinigung: erneutes Laden fehlgeschlagen: ' . $readException->getMessage());
            $error .= ' Daten konnten nicht erneut geladen werden: ' . $readException->getMessage();
        }
    }
}

$count = 0;
foreach ($catalog as $rows) {
    foreach ($rows as $row) {
        $count += (int)$row['needs_cleanup'];
    }
}
layoutStart('Artikelnamen bereinigen', 'item_name_cleanup', 'admin');
?>
<div class="d-flex align-items-center gap-3 mb-4">
    <div>
        <h5 class="mb-1"><i class="bi bi-eraser me-2"></i>Artikelnamen bereinigen</h5>
        <div class="text-muted small">Artikel aus item und item_ap; normale Leerzeichen am Anfang und Ende werden markiert.</div>
    </div>
</div>
<?php if ($error !== null): ?>
<div class="alert alert-danger">Fehler: <?= e($error) ?>. Falls ein Snapshot den Status „Bereinigung unterbrochen“ hat, kann er unten wiederhergestellt werden.</div>
<?php endif; ?>
<div class="alert alert-info">
    Vor jeder Bereinigung wird ein Snapshot aller Artikelnamen beider Tabellen gespeichert.
    Nur normale Leerzeichen am Rand werden entfernt; innere Leerzeichen und NULL bleiben unverändert.
    Die Tabellen werden während Sicherung und Änderung gesperrt.
</div>
<form method="post" class="mb-4" onsubmit="return confirm('Snapshot erstellen und <?= $count ?> Artikelnamen bereinigen?')">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="action" value="clean">
    <button class="btn btn-warning" type="submit" <?= $count === 0 || $error !== null ? 'disabled' : '' ?>>
        <i class="bi bi-eraser me-1"></i>Bereinigen (<?= $count ?>)
    </button>
</form>
<?php foreach ($catalog as $table => $rows): ?>
<div class="card shadow-sm mb-4">
    <div class="card-header fw-semibold"><?= e($table) ?> <span class="text-muted fw-normal">(<?= count($rows) ?> Artikel)</span></div>
    <div class="table-responsive" style="max-height: 480px">
        <table class="table table-sm table-hover mb-0">
            <thead class="table-light sticky-top"><tr><th>item_id</th><th>Name</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
            <tr class="<?= $row['needs_cleanup'] ? 'table-warning' : '' ?>">
                <td><code><?= e($row['item_id']) ?></code></td>
                <td><span style="white-space:pre-wrap"><?= $row['name'] === null ? '<span class="text-muted">NULL</span>' : e($row['name']) ?></span></td>
                <td><?= $row['needs_cleanup'] ? '<span class="badge bg-warning text-dark">Rand-Leerzeichen</span>' : '–' ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endforeach; ?>
<div class="card shadow-sm mb-4">
    <div class="card-header fw-semibold">Snapshots und Wiederherstellung</div>
    <div class="card-body">
        <p class="small text-muted">Nur durch die Bereinigung veränderte Namen werden zurückgesetzt. Zwischenzeitlich gelöschte oder anders geänderte Artikel verhindern die Wiederherstellung.</p>
        <?php if (!$snapshots): ?>
        <p class="text-muted mb-0">Noch keine Snapshots vorhanden.</p>
        <?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>ID</th><th>Erstellt</th><th>Von</th><th>Status</th><th>Änderungen</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($snapshots as $snapshot):
                $states = ['building' => 'Snapshot unvollständig', 'cleaning' => 'Bereinigung unterbrochen',
                    'completed' => 'Bereinigt', 'restoring' => 'Wiederherstellung unterbrochen', 'restored' => 'Wiederhergestellt'];
                $restorable = in_array($snapshot['state'], ['cleaning', 'completed', 'restoring'], true);
            ?>
            <tr>
                <td><?= (int)$snapshot['id'] ?></td><td><?= e($snapshot['created_at']) ?></td>
                <td><?= e($snapshot['actor']) ?></td><td><?= e($states[$snapshot['state']] ?? $snapshot['state']) ?></td>
                <td><?= $snapshot['state'] === 'cleaning' ? 'unbekannt' : (int)$snapshot['changed_count'] ?></td>
                <td>
                <?php if ($restorable): ?>
                    <form method="post" onsubmit="return confirm('Namen aus Snapshot #<?= (int)$snapshot['id'] ?> wiederherstellen?')">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="snapshot_id" value="<?= (int)$snapshot['id'] ?>">
                        <button class="btn btn-sm btn-outline-secondary" type="submit">Wiederherstellen</button>
                    </form>
                <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>
</div>
<?php layoutEnd(); ?>
