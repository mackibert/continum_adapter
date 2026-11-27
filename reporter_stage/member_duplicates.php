<?php
/**
 * Admin member comparison: group by id/email, id/uid or firstname/lastname/email.
 * Deletion uses expiring server-side fingerprints and removes one unchanged row.
 * Tests: php tests/members/duplicates.php
 */
require_once __DIR__ . '/config.php';
requireLogin();
requireModule('mitglieder');
if (!isAdmin()) {
    http_response_code(403);
    exit('Nur Administratoren dürfen diesen vollständigen Datenvergleich öffnen.');
}
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/member_duplicates.php';
header('Cache-Control: no-store, private');

foreach ($_SESSION['member_duplicate_review'] ?? [] as $key => $saved) {
    if ($saved['expires'] < time()) unset($_SESSION['member_duplicate_review'][$key]);
}
$pageNumber = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$groupBy = in_array($_GET['group_by'] ?? '', ['uid', 'name_email'], true) ? $_GET['group_by'] : 'email';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!canDelete()) throw new RuntimeException('Keine Berechtigung zum Löschen.');
        if (!verifyCsrf()) throw new RuntimeException('Ungültiges CSRF-Token. Keine Änderung durchgeführt.');
        if (($_POST['confirm'] ?? '') !== '1') throw new RuntimeException('Bitte die endgültige Löschung bestätigen.');
        $ticket = is_string($_POST['ticket'] ?? null) ? $_POST['ticket'] : '';
        $saved = $_SESSION['member_duplicate_review'][$ticket] ?? null;
        if (!$saved) {
            throw new RuntimeException('Die Auswahl ist abgelaufen oder ungültig. Bitte neu laden.');
        }
        $groupBy = $saved['group_by'] ?? 'email';
        $review = new MemberDuplicateReview(getDb(), $groupBy);
        $actor = (string)($_SESSION['admin_user'] ?? 'admin');
        if (!empty($saved['automatic'])) {
            $numbers = $_POST['records'] ?? [];
            if (!is_array($numbers) || !$numbers) throw new RuntimeException('Bitte mindestens einen Datensatz zum Löschen markieren.');
            $selected = [];
            foreach ($numbers as $number) {
                $record = is_string($number) ? filter_var($number, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
                if ($record === false || !isset($saved['records'][$record]) || isset($selected[$record])) {
                    throw new RuntimeException('Ungültige oder mehrfache Auswahl. Keine Änderung durchgeführt.');
                }
                $selected[$record] = $saved['records'][$record];
            }
            $cleanup = $review->deleteAutomatic(array_values($selected), $actor);
            setFlash($cleanup['skipped'] ? 'warning' : 'success',
                $cleanup['deleted'] . ' markierte Datensätze wurden gelöscht. '
                . $cleanup['corrected'] . ' Gewinnerdatensätze wurden korrigiert, davon '
                . $cleanup['passwords_transferred'] . ' mit Kennwortübernahme. '
                . count($cleanup['skipped']) . ' Gruppen wegen Korrekturkonflikten übersprungen. Alle anderen Attribute und Verknüpfungen bleiben unverändert.');
        } else {
            $record = filter_var($_POST['record'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($record === false || !isset($saved['records'][$record])) {
                throw new RuntimeException('Die Auswahl ist abgelaufen oder ungültig. Bitte neu laden.');
            }
            $review->delete($saved['records'][$record], $actor);
            setFlash('success', 'Genau ein Datensatz wurde gelöscht. Die übrigen Datensätze wurden nicht verändert.');
        }
        unset($_SESSION['member_duplicate_review'][$ticket]);
    } catch (Throwable $e) {
        error_log('Member duplicate deletion: ' . ($e instanceof PDOException ? 'database failure; transaction rolled back' : $e->getMessage()));
        setFlash('danger', $e instanceof PDOException
            ? 'Datenbankfehler: Löschung zurückgerollt. Bitte Serverprotokoll prüfen.'
            : $e->getMessage());
    }
    header('Location: member_duplicates.php?group_by=' . $groupBy . '&page=' . $pageNumber . (!empty($saved['automatic']) ? '&automatic=1' : ''), true, 303);
    exit;
}

$result = null;
$automatic = $groupBy === 'name_email' && ($_GET['automatic'] ?? '') === '1';
$records = [];
$ticket = bin2hex(random_bytes(24));
try {
    $review = new MemberDuplicateReview(getDb(), $groupBy);
    $result = $automatic ? $review->automaticPreview() : $review->page($pageNumber);
    foreach ($result['groups'] as &$group) {
        $group['record_numbers'] = [];
        foreach ($group['rows'] as $index => $row) {
            if ($automatic && ($index === $group['winner'] || !empty($row['protected_user']))) {
                $group['record_numbers'][] = null;
                continue;
            }
            $group['record_numbers'][] = count($records);
            $records[] = array_intersect_key($group, array_flip(MemberDuplicateReview::groupingColumns($groupBy))) + [
                'group' => $group['fingerprint'],
                'row' => MemberDuplicateReview::rowFingerprint($row),
                ...($automatic ? [
                    'winner' => MemberDuplicateReview::rowFingerprint($group['rows'][$group['winner']]),
                    'corrections' => array_intersect_key($group['corrections'], ['onetimetoken' => true]),
                ] : []),
            ];
        }
    }
    unset($group);
    if ($records) {
        while (count($_SESSION['member_duplicate_review'] ?? []) >= 20) {
            unset($_SESSION['member_duplicate_review'][array_key_first($_SESSION['member_duplicate_review'])]);
        }
        $_SESSION['member_duplicate_review'][$ticket] = ['expires' => time() + 900, 'group_by' => $groupBy, 'automatic' => $automatic, 'records' => $records];
    }
} catch (Throwable $e) {
    error_log('Member duplicate comparison: ' . $e->getMessage());
    http_response_code(503);
    $error = $e instanceof PDOException ? 'Dubletten konnten nicht geladen werden. Bitte Serverprotokoll prüfen.' : $e->getMessage();
}

function memberDuplicateValue(mixed $value): string
{
    if ($value === null) return '<span class="text-muted">NULL</span>';
    if ((string)$value === '') return '<span class="text-muted">(leer)</span>';
    return e((string)$value);
}

layoutStart('Dubletten vergleichen', 'member_duplicates', 'mitglieder');
?>
<style>
    .duplicate-comparison { table-layout: fixed; min-width: 720px; }
    .duplicate-comparison th, .duplicate-comparison td { min-width: 220px; vertical-align: top; }
    .duplicate-value { white-space: pre-wrap; overflow-wrap: anywhere; border: 2px solid transparent; border-radius: 4px; padding: .35rem; }
    .duplicate-value.different { border-color: #dc3545; background: #fff5f5; }
</style>
<h5><i class="bi bi-intersect me-2"></i>Dubletten vergleichen</h5>
<nav class="nav nav-pills mb-3" aria-label="Dublettenvergleich">
    <a class="nav-link <?= $groupBy === 'email' ? 'active' : '' ?>" href="?group_by=email">Gleiche ID und E-Mail</a>
    <a class="nav-link <?= $groupBy === 'uid' ? 'active' : '' ?>" href="?group_by=uid">Gleiche ID und UID</a>
    <a class="nav-link <?= $groupBy === 'name_email' ? 'active' : '' ?>" href="?group_by=name_email">Gleicher Vorname, Nachname und E-Mail</a>
</nav>
<?php if ($groupBy === 'name_email'): ?>
    <div class="mb-3">
        <a class="btn btn-primary" href="?group_by=name_email&amp;automatic=1">Automatisch klären</a>
        <?php if ($automatic): ?><a class="btn btn-outline-secondary" href="?group_by=name_email">Zurück zum Vergleich</a><?php endif; ?>
    </div>
<?php endif; ?>
<div class="alert alert-info">
    <?php if ($groupBy === 'name_email'): ?>
        Gruppiert nach gleichem <code>firstname</code>, <code>lastname</code> und <code>email</code> gemäß Datenbank-Kollation, unabhängig von ID und UID.
        E-Mail-Adressen mit <code>NULL</code>, leerem Inhalt oder ausschließlich Leerzeichen werden ausgeschlossen.
    <?php else: ?>
        Gruppiert nach gleicher <code>id</code> und <code><?= e($groupBy) ?></code> gemäß Datenbank-Kollation.
    <?php endif; ?>
    Angezeigt werden Gruppen mit mindestens einem abweichenden Attribut außerhalb der Gruppierungsfelder.
    Alle Spalten werden verglichen; abweichende Werte sind rot umrandet. <code>NULL</code> und leere Zeichenfolgen werden unterschieden.
    Auch Gruppen mit mehr als zwei Datensätzen werden vollständig angezeigt.
</div>
<div class="alert alert-warning">
    Löschen entfernt den gewählten <code>user</code>-Datensatz endgültig – kein vollständiger Merge.
    <?php if ($automatic): ?>
        Vor der Löschung werden nur die angezeigten Korrekturen am Gewinner vorgenommen. Andere Attribute und Verknüpfungen werden nicht übertragen.
    <?php else: ?>
        Bei der Einzellöschung werden keine Attribute oder Verknüpfungen übertragen.
    <?php endif; ?>
    Insbesondere UID-bezogene Verknüpfungen müssen vorher geprüft werden.
    Geschützte Datensätze können nicht gelöscht werden. Die Auswahl ist 15 Minuten gültig und wird bei Änderungen der Gruppe abgelehnt.
</div>
<?php if ($error !== ''): ?>
    <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php elseif ($result && $automatic): ?>
    <h6>Automatische Klärung – Löschvorschläge prüfen</h6>
    <p>
        Alle <?= $result['count'] ?> Dublettengruppen wurden geprüft:
        <?= count($result['groups']) ?> eindeutig, <?= $result['skipped'] ?> ohne eindeutigen Gewinner übersprungen.
        Die Vorschau verändert keine Datensätze.
    </p>
    <?php if ($result['conflicts']): ?>
        <div class="alert alert-warning" role="alert">
            <strong><?= count($result['conflicts']) ?> Gruppen wegen Korrekturkonflikten übersprungen:</strong>
            <ul class="mb-0">
                <?php foreach ($result['conflicts'] as $conflict): ?>
                    <li><?= e((string)$conflict['firstname']) ?> <?= e((string)$conflict['lastname']) ?> · <?= e((string)$conflict['email']) ?>: <?= e($conflict['reason']) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <div class="alert alert-info">
        Priorität:         Der neueste Datensatz gewinnt (Zeitstempel). Bei gleichem Zeitstempel entscheiden der Reihe nach eine siebenstellige ID, ein individuelles Kennwort und ein individuelles Onetimetoken.
        Ältere individuelle Kennwörter und eindeutige siebenstellige IDs werden bei Bedarf auf den Gewinner übertragen.
        Hat der Gewinner das Standard-Onetimetoken <code>fzertzfeertcfert</code>, wird es durch eine neue 32-stellige UUID ersetzt.
        Unbekannte Zeitstempel und verbleibende Gleichstände werden übersprungen.
        Nur angekreuzte Zeilen werden gelöscht; der Gewinner ist nicht auswählbar.
    </div>
    <?php if (!$result['groups']): ?>
        <div class="alert alert-success">Keine eindeutig automatisch klärbaren Gruppen gefunden.</div>
    <?php else: ?>
        <form method="post" action="member_duplicates.php?group_by=name_email">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="ticket" value="<?= e($ticket) ?>">
            <div class="table-responsive mb-3">
                <table class="table table-bordered table-sm align-middle">
                    <thead class="table-light">
                        <tr>
                            <th scope="col">Löschen</th><th scope="col">Entscheidung</th>
                            <th scope="col">Korrigierter Datensatz</th>
                            <th scope="col">Vorname</th><th scope="col">Nachname</th><th scope="col">E-Mail</th>
                            <th scope="col">Passwort</th><th scope="col">ID</th><th scope="col">UID</th>
                        </tr>
                    </thead>
                    <?php foreach ($result['groups'] as $groupIndex => $group): ?>
                        <tbody class="border-top border-3" data-auto-group="<?= $groupIndex ?>">
                            <?php foreach ($group['rows'] as $index => $row): ?>
                                <?php $keep = $index === $group['winner']; $number = $group['record_numbers'][$index]; ?>
                                <tr class="<?= $keep ? 'table-success' : '' ?>"
                                    data-auto-row
                                    data-auto-winner="<?= $keep ? '1' : '0' ?>"
                                    data-auto-id="<?= e((string)($row['id'] ?? '')) ?>"
                                    data-auto-id-null="<?= $row['id'] === null ? '1' : '0' ?>"
                                    data-auto-password="<?= e((string)($row['password'] ?? '')) ?>"
                                    data-auto-password-null="<?= $row['password'] === null ? '1' : '0' ?>"
                                    data-auto-timestamp="<?= e((string)($row['timestamp'] ?? '')) ?>"
                                    data-auto-token-default="<?= $row['onetimetoken'] === 'fzertzfeertcfert' ? '1' : '0' ?>">
                                    <td>
                                        <?php if ($number !== null && canDelete()): ?>
                                            <input class="form-check-input" type="checkbox" name="records[]" data-record-checkbox value="<?= $number ?>" checked aria-label="Datensatz mit UID <?= e((string)$row['uid']) ?> löschen">
                                        <?php else: ?>
                                            <input class="form-check-input" type="checkbox" disabled data-record-checkbox aria-label="Nicht zum Löschen auswählbar">
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= $keep ? 'Behalten' : (!empty($row['protected_user']) ? 'Geschützt – keine Löschung' : 'Löschvorschlag') ?>
                                        <?php if ($keep && $group['corrections']): ?><span class="small d-block"><?= e(implode(', ', array_keys($group['corrections']))) ?> werden korrigiert</span><?php endif; ?>
                                    </td>
                                    <?php if ($index === 0): ?>
                                        <td rowspan="<?= count($group['rows']) ?>">
                                            <strong>Ergebnis nach Bereinigung</strong>
                                            <span class="small d-block text-muted" data-correction-status aria-live="polite"></span>
                                            <dl class="small mb-0 mt-2">
                                                <?php foreach ([
                                                    'firstname' => 'Vorname', 'lastname' => 'Nachname', 'email' => 'E-Mail',
                                                    'password' => 'Passwort', 'id' => 'ID', 'uid' => 'UID', 'timestamp' => 'Zeitstempel',
                                                ] as $column => $label): ?>
                                                    <dt><?= e($label) ?> <span data-correction-label="<?= e($column) ?>"><?= isset($group['corrections'][$column]) ? '· korrigiert' : '' ?></span></dt>
                                                    <dd data-corrected-value="<?= e($column) ?>"><?= memberDuplicateValue($group['corrected'][$column] ?? null) ?></dd>
                                                <?php endforeach; ?>
                                                <dt>Onetimetoken <span data-correction-label="onetimetoken"><?= isset($group['corrections']['onetimetoken']) ? '· neu' : '' ?></span></dt>
                                                <dd data-corrected-value="onetimetoken"><?= isset($group['corrections']['onetimetoken']) ? 'Neue UUID (32 Zeichen)' : 'Unverändert (Wert ausgeblendet)' ?></dd>
                                            </dl>
                                        </td>
                                    <?php endif; ?>
                                    <?php foreach (['firstname', 'lastname', 'email', 'password', 'id', 'uid'] as $column): ?>
                                        <td class="text-break"><?= memberDuplicateValue($row[$column]) ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    <?php endforeach; ?>
                </table>
            </div>
            <?php if ($records && canDelete()): ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="confirm" value="1" id="confirm-cleanup" required>
                    <label class="form-check-label" for="confirm-cleanup">Alle markierten Datensätze endgültig löschen und die in der Vorschau gezeigten Korrekturen am Gewinner übernehmen. Sonst keine Attribute oder Verknüpfungen übertragen.</label>
                </div>
                <button class="btn btn-danger" type="submit">Dubletten bereinigen</button>
            <?php else: ?>
                <div class="alert alert-warning">Keine löschbaren Datensätze oder keine Löschberechtigung vorhanden.</div>
            <?php endif; ?>
        </form>
    <?php endif; ?>
<?php elseif ($result): ?>
    <p class="text-muted"><?= $result['count'] ?> Dublettengruppen · Seite <?= $result['page'] ?> von <?= $result['pages'] ?></p>
    <?php if (!$result['groups']): ?>
        <div class="alert alert-success">Keine Dublettengruppen mit abweichenden Attributen gefunden.</div>
    <?php endif; ?>
    <?php foreach ($result['groups'] as $group): ?>
        <section class="card shadow-sm mb-4">
            <div class="card-header">
                <strong>
                    <?php if ($groupBy === 'name_email'): ?>
                        Vorname: <?= memberDuplicateValue($group['firstname']) ?> · Nachname: <?= memberDuplicateValue($group['lastname']) ?> · E-Mail: <?= memberDuplicateValue($group['email']) ?>
                    <?php else: ?>
                        ID: <?= memberDuplicateValue($group['id']) ?> · <?= $groupBy === 'uid' ? 'UID' : 'E-Mail' ?>: <?= memberDuplicateValue($group[$groupBy]) ?>
                    <?php endif; ?>
                </strong>
                <span class="badge text-bg-secondary"><?= count($group['rows']) ?> Datensätze</span>
            </div>
            <div class="table-responsive">
                <table class="table table-bordered table-sm mb-0 duplicate-comparison" style="min-width:<?= (count($group['rows']) + 1) * 240 ?>px">
                    <thead class="table-light">
                        <tr>
                            <th scope="col">Attribut</th>
                            <?php foreach ($group['rows'] as $index => $row): ?>
                                <th scope="col">Datensatz <?= $index + 1 ?> · UID <?= memberDuplicateValue($row['uid']) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($review->columns() as $column): ?>
                            <tr>
                                <th scope="row">
                                    <?= e($column) ?>
                                    <?php if (isset($group['differences'][$column])): ?><span class="text-danger small d-block">Abweichend</span><?php endif; ?>
                                </th>
                                <?php foreach ($group['rows'] as $row): ?>
                                    <td><div class="duplicate-value<?= isset($group['differences'][$column]) ? ' different' : '' ?>"><?= memberDuplicateValue($row[$column]) ?></div></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        <tr>
                            <th scope="row">Aktion</th>
                            <?php foreach ($group['rows'] as $index => $row): ?>
                                <td>
                                    <?php if (!empty($row['protected_user'])): ?>
                                        <span class="badge text-bg-warning">Geschützt – keine Löschung</span>
                                    <?php elseif (canDelete()): ?>
                                        <?php $confirmationId = 'delete-' . $group['record_numbers'][$index]; ?>
                                        <form method="post" action="member_duplicates.php?group_by=<?= e($groupBy) ?>&amp;page=<?= $result['page'] ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="ticket" value="<?= e($ticket) ?>">
                                            <input type="hidden" name="record" value="<?= $group['record_numbers'][$index] ?>">
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" name="confirm" value="1" id="<?= e($confirmationId) ?>" required>
                                                <label class="form-check-label small" for="<?= e($confirmationId) ?>">Datensatz <?= $index + 1 ?> endgültig löschen</label>
                                            </div>
                                            <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-trash me-1"></i>Diesen Datensatz löschen</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted">Keine Löschberechtigung</span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endforeach; ?>
    <?php if ($result['pages'] > 1): ?>
        <nav aria-label="Dublettengruppen"><ul class="pagination pagination-sm">
            <?php for ($number = max(1, $result['page'] - 3); $number <= min($result['pages'], $result['page'] + 3); $number++): ?>
                <li class="page-item <?= $number === $result['page'] ? 'active' : '' ?>"><a class="page-link" href="?group_by=<?= e($groupBy) ?>&amp;page=<?= $number ?>"><?= $number ?></a></li>
            <?php endfor; ?>
            <?php if ($result['page'] < $result['pages']): ?>
                <li class="page-item"><a class="page-link" href="?group_by=<?= e($groupBy) ?>&amp;page=<?= $result['page'] + 1 ?>">Weiter</a></li>
            <?php endif; ?>
        </ul></nav>
    <?php endif; ?>
<?php endif; ?>
<?php if ($automatic && !$error && $result): ?>
    <script>
        document.querySelectorAll('[data-auto-group]').forEach(group => {
            const rows = [...group.querySelectorAll('[data-auto-row]')];
            const winner = rows.find(row => row.dataset.autoWinner === '1');
            if (!winner) return;
            const values = Object.fromEntries([...group.querySelectorAll('[data-corrected-value]')]
                .map(element => [element.dataset.correctedValue, element]));
            const status = group.querySelector('[data-correction-status]');
            const token = values.onetimetoken;
            const tokenLabel = group.querySelector('[data-correction-label="onetimetoken"]');
            const renderValue = value => value === null ? 'NULL' : value === '' ? '(leer)' : value;

            const update = () => {
                const selected = rows.filter(row => row !== winner
                    && row.querySelector('[data-record-checkbox]:checked'));
                const olderSelected = selected.filter(row => row.dataset.autoTimestamp < winner.dataset.autoTimestamp);
                status.textContent = selected.length ? '' : 'Keine Löschung ausgewählt';
                let id = winner.dataset.autoIdNull === '1' ? null : winner.dataset.autoId;
                let password = winner.dataset.autoPasswordNull === '1' ? null : winner.dataset.autoPassword;
                const idChanged = new Set(olderSelected.map(row => row.dataset.autoId)
                    .filter(value => /^[0-9]{7}$/.test(value)));
                if (!/^[0-9]{7}$/.test(id ?? '') && idChanged.size === 1) id = [...idChanged][0];
                const passwords = new Set(olderSelected.map(row => row.dataset.autoPassword)
                    .filter(value => value.trim() !== '' && value !== 'oxQWRtaW'));
                if (password === 'oxQWRtaW' && passwords.size === 1) password = [...passwords][0];

                values.id.textContent = renderValue(id);
                values.password.textContent = renderValue(password);
                group.querySelector('[data-correction-label="id"]').textContent = id !== (winner.dataset.autoIdNull === '1' ? null : winner.dataset.autoId) ? '· korrigiert' : '';
                group.querySelector('[data-correction-label="password"]').textContent = password !== (winner.dataset.autoPasswordNull === '1' ? null : winner.dataset.autoPassword) ? '· korrigiert' : '';
                const refreshToken = winner.dataset.autoTokenDefault === '1' && selected.length > 0;
                token.textContent = refreshToken ? 'Neue UUID (32 Zeichen)' : 'Unverändert (Wert ausgeblendet)';
                tokenLabel.textContent = refreshToken ? '· neu' : '';
            };

            group.querySelectorAll('[data-record-checkbox]').forEach(input => input.addEventListener('change', update));
            update();
        });
    </script>
<?php endif; ?>
<?php layoutEnd(); ?>
