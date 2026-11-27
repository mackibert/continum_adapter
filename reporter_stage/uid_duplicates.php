<?php
/**
 * Overview and targeted repair of duplicated user.uid values. Only administrators.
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

header('Cache-Control: no-store, private');
$db = getDb();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiges CSRF-Token. Keine Änderungen durchgeführt.');
    } else {
        try {
            $uid = ($_POST['uid'] ?? '') === 'NULL'
                ? null
                : filter_var($_POST['uid'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $expectedCount = filter_var($_POST['row_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
            if ($uid === false || $expectedCount === false) {
                throw new RuntimeException('Ungültige UID-Gruppe.');
            }
            $assigned = uidDedupeGroup($db, $uid, $expectedCount);
            $outcome = $uid !== null && $uid > 0
                ? 'Ein Datensatz behält die UID.'
                : 'Alle Datensätze haben eine neue, eindeutige UID erhalten.';
            setFlash('success', 'UID-Gruppe ' . ($uid === null ? 'NULL' : $uid) . ' bereinigt: ' . $outcome . ' Neue UIDs: ' . implode(', ', $assigned) . '.');
        } catch (Throwable $e) {
            error_log('UID group repair: ' . $e->getMessage());
            setFlash('danger', $e instanceof PDOException
                ? 'Datenbankfehler bei der UID-Bereinigung. Keine Änderungen übernommen; Details im Serverprotokoll.'
                : $e->getMessage());
        }
    }
    header('Location: uid_duplicates.php', true, 303);
    exit;
}
$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));

$summary = $db->query(
    'SELECT COUNT(*) AS duplicate_groups, COALESCE(SUM(row_count), 0) AS affected_rows
     FROM (
         SELECT COUNT(*) AS row_count
         FROM `user`
         GROUP BY uid
         HAVING COUNT(*) > 1
     ) duplicates'
)->fetch();
$groupCount = (int)$summary['duplicate_groups'];
$rowCount = (int)$summary['affected_rows'];
$pageCount = max(1, (int)ceil($groupCount / $perPage));
$page = min($page, $pageCount);
$offset = ($page - 1) * $perPage;

$stmt = $db->prepare(
    'SELECT u.uid, u.id, u.firstname, u.lastname, u.name, u.email, u.password, u.status, u.protected_user,
            duplicates.row_count
     FROM `user` u
     INNER JOIN (
         SELECT uid, COUNT(*) AS row_count
         FROM `user`
         GROUP BY uid
         HAVING COUNT(*) > 1
         ORDER BY uid IS NULL, uid
         LIMIT :limit OFFSET :offset
     ) duplicates ON u.uid <=> duplicates.uid
     ORDER BY u.uid IS NULL, u.uid, u.id, u.email'
);
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

$groups = [];
foreach ($rows as $row) {
    $key = $row['uid'] === null ? 'NULL' : (string)$row['uid'];
    $groups[$key]['uid'] = $row['uid'];
    $groups[$key]['row_count'] = (int)$row['row_count'];
    $groups[$key]['rows'][] = $row;
}

layoutStart('UID-Dubletten', 'uid_duplicates', 'admin');
?>

<div class="d-flex align-items-center gap-3 mb-4">
    <div>
        <h5 class="mb-0"><i class="bi bi-files me-2 text-danger"></i>Doppelte UIDs in <code>user</code></h5>
        <small class="text-muted">Alle UID-Werte, die mehr als einem Datensatz zugeordnet sind, mit gezielter Bereinigung pro Gruppe.</small>
    </div>
    <a href="uid_resequence.php" class="btn btn-outline-secondary btn-sm ms-auto">
        <i class="bi bi-tools me-1"></i>UID-Neuvergabe
    </a>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-6">
        <div class="card border-0 shadow-sm text-center py-3">
            <div class="fs-2 fw-bold text-danger"><?= $groupCount ?></div>
            <div class="text-muted small">UID-Werte mit Dubletten</div>
        </div>
    </div>
    <div class="col-sm-6">
        <div class="card border-0 shadow-sm text-center py-3">
            <div class="fs-2 fw-bold"><?= $rowCount ?></div>
            <div class="text-muted small">betroffene Datensätze insgesamt</div>
        </div>
    </div>
</div>

<?php if ($groupCount === 0): ?>
    <div class="alert alert-success">
        <i class="bi bi-check-circle me-2"></i>Keine mehrfach vergebenen UID-Werte gefunden.
    </div>
<?php else: ?>
    <div class="alert alert-info">
        Bei einer Gruppenbereinigung behält ein automatisch bestimmter Datensatz die bisherige UID, alle übrigen erhalten neue, eindeutige UIDs.
        Es wird ausschließlich <code>user.uid</code> geändert. Verknüpfungen in anderen Tabellen werden nicht migriert und müssen separat geprüft werden.
        Ausnahme: Bei <code>NULL</code> und <code>0</code> erhalten alle Datensätze der gewählten Gruppe neue, eindeutige UIDs.
        <br>Die Kennwortspalte zeigt den gespeicherten Wert aus <code>user.password</code>. Bei gehashten Kennwörtern
        wird nur der Hash angezeigt; das ursprüngliche Kennwort kann daraus nicht zurückgewonnen werden.
    </div>

    <?php foreach ($groups as $group): ?>
        <section class="card border-0 shadow-sm mb-3">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="bi bi-fingerprint text-danger"></i>
                <strong>UID <?= $group['uid'] === null ? '<span class="text-muted">NULL</span>' : '<code>' . e((string)$group['uid']) . '</code>' ?></strong>
                <span class="badge bg-danger ms-auto"><?= $group['row_count'] ?> Datensätze</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Mitgliedsnummer (id)</th>
                            <th>Name</th>
                            <th>E-Mail</th>
                            <th>Kennwort (gespeicherter Wert)</th>
                            <th>Status</th>
                            <th>Geschützt</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($group['rows'] as $row): ?>
                        <?php $displayName = trim((string)($row['firstname'] ?? '') . ' ' . (string)($row['lastname'] ?? '')); ?>
                        <tr>
                            <td class="ps-3 font-monospace"><?= e((string)($row['id'] ?? '')) ?: '<span class="text-muted">–</span>' ?></td>
                            <td><?= e($displayName !== '' ? $displayName : (string)($row['name'] ?? '')) ?: '<span class="text-muted">–</span>' ?></td>
                            <td><?= e((string)($row['email'] ?? '')) ?: '<span class="text-muted">–</span>' ?></td>
                            <td class="text-break">
                                <?php if ($row['password'] === null || $row['password'] === ''): ?>
                                    <span class="text-muted">Nicht gesetzt</span>
                                <?php else: ?>
                                    <code class="user-select-all"><?= e((string)$row['password']) ?></code>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string)($row['status'] ?? '')) ?: '<span class="text-muted">–</span>' ?></td>
                            <td><?= !empty($row['protected_user']) ? '<span class="badge text-bg-warning">Ja</span>' : 'Nein' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($group['uid'] === null || (int)$group['uid'] >= 0): ?>
                <?php
                $missingUid = $group['uid'] === null || (int)$group['uid'] === 0;
                $confirmation = $missingUid
                    ? 'Alle Datensätze dieser Gruppe erhalten neue, eindeutige UIDs.'
                    : 'Ein automatisch bestimmter Datensatz behält die UID. Alle übrigen Datensätze dieser Gruppe erhalten neue UIDs.';
                $confirmation .= ' Verknüpfungen in anderen Tabellen werden nicht migriert. Jetzt ausführen?';
                ?>
                <div class="card-footer">
                    <form method="post" action="uid_duplicates.php"
                          onsubmit="return confirm(<?= e(json_encode($confirmation, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>);">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="uid" value="<?= $group['uid'] === null ? 'NULL' : e((string)$group['uid']) ?>">
                        <input type="hidden" name="row_count" value="<?= $group['row_count'] ?>">
                        <button class="btn btn-warning btn-sm" type="submit">
                            <i class="bi bi-fingerprint me-1"></i>Gruppe bereinigen (<?= $group['row_count'] - ($missingUid ? 0 : 1) ?> neue UIDs)
                        </button>
                    </form>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>

    <?php if ($pageCount > 1): ?>
        <nav aria-label="Seiten der UID-Dubletten">
            <ul class="pagination pagination-sm justify-content-center">
                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link" href="?page=<?= max(1, $page - 1) ?>" aria-label="Vorherige Seite">&laquo;</a>
                </li>
                <?php for ($number = max(1, $page - 3); $number <= min($pageCount, $page + 3); $number++): ?>
                    <li class="page-item <?= $number === $page ? 'active' : '' ?>">
                        <a class="page-link" href="?page=<?= $number ?>"><?= $number ?></a>
                    </li>
                <?php endfor; ?>
                <li class="page-item <?= $page >= $pageCount ? 'disabled' : '' ?>">
                    <a class="page-link" href="?page=<?= min($pageCount, $page + 1) ?>" aria-label="Nächste Seite">&raquo;</a>
                </li>
            </ul>
        </nav>
        <p class="text-center text-muted small">Seite <?= $page ?> von <?= $pageCount ?> · <?= $perPage ?> UID-Gruppen pro Seite</p>
    <?php endif; ?>
<?php endif; ?>

<?php layoutEnd(); ?>
