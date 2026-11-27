<?php
require_once __DIR__ . '/config.php';
requireLogin();
requireModule('mitglieder');
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/member_merge.php';

if (!canDelete()) {
    http_response_code(403);
    layoutStart('Mitglieder zusammenführen', 'search');
    echo '<div class="alert alert-danger">Keine Berechtigung zum Zusammenführen und Löschen.</div>';
    layoutEnd();
    exit;
}
$error = '';
$pair = null;
$plan = null;
$values = [];
$choices = [];
$ticket = '';
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) throw new RuntimeException('Bitte den Merge über die Mitgliedersuche starten (gültiges CSRF-Token erforderlich).');
    $merge = new MemberMerge(getDb());
    $phase = (string)($_POST['phase'] ?? 'select');
    if ($phase === 'execute') {
        $ticket = (string)($_POST['ticket'] ?? '');
        $saved = $_SESSION['member_merge'][$ticket] ?? null;
        if (!$saved || $saved['expires'] < time()) throw new RuntimeException('Vorschau abgelaufen. Bitte den Merge neu starten.');
        if (($_POST['confirm'] ?? '') !== '1') throw new RuntimeException('Bitte die endgültige Löschung des Slaves bestätigen.');
        $merge->execute($saved['master'], $saved['slave'], $saved['choices'], $saved['fingerprint'], $saved['plan'], (string)($_SESSION['admin_user'] ?? 'admin'));
        unset($_SESSION['member_merge'][$ticket]);
        setFlash('success', 'Slave UID ' . $saved['slave'] . ' wurde mit Master UID ' . $saved['master'] . ' zusammengeführt.');
        header('Location: index.php?action=view&uid=' . $saved['master']);
        exit;
    }
    $master = filter_var($_POST['master'] ?? '', FILTER_VALIDATE_INT);
    $slave = filter_var($_POST['slave'] ?? '', FILTER_VALIDATE_INT);
    $pair = $merge->pair($master === false ? 0 : $master, $slave === false ? 0 : $slave);
    $fingerprint = MemberMerge::fingerprint($pair);
    if ($phase === 'preview') {
        $selection = $_SESSION['member_merge_selection'] ?? null;
        if (!$selection || $selection['expires'] < time() || !hash_equals($selection['fingerprint'], $fingerprint)) throw new RuntimeException('Datensätze wurden geändert oder die Auswahl ist abgelaufen. Bitte neu starten.');
        if (!is_array($_POST['choices'] ?? null)) throw new RuntimeException('Feldauswahl fehlt.');
        $choices = $_POST['choices'];
        $values = $merge->values($pair, $choices);
        $plan = $merge->plan($pair, $values);
        $ticket = bin2hex(random_bytes(24));
        foreach ($_SESSION['member_merge'] ?? [] as $key => $saved) {
            if ($saved['expires'] < time()) unset($_SESSION['member_merge'][$key]);
        }
        $_SESSION['member_merge'][$ticket] = [
            'master' => $master, 'slave' => $slave, 'choices' => $choices,
            'fingerprint' => $fingerprint, 'plan' => $plan, 'expires' => time() + 900,
        ];
    } elseif ($phase === 'select') {
        $_SESSION['member_merge_selection'] = ['fingerprint' => $fingerprint, 'expires' => time() + 900];
    } else {
        throw new RuntimeException('Unbekannter Merge-Schritt.');
    }
} catch (Throwable $exception) {
    error_log('Member merge stopped: ' . $exception->getMessage());
    $error = $exception instanceof PDOException ? 'Datenbankfehler: Der Merge wurde nicht ausgeführt bzw. vollständig zurückgerollt. Bitte Server-Log prüfen (z. B. eindeutige Schlüssel/Fremdschlüssel).' : $exception->getMessage();
}
layoutStart('Mitglieder zusammenführen', 'search');
?>
<a href="index.php?action=search&amp;q=<?= urlencode((string)($pair['master']['id'] ?? '')) ?>&amp;field=id" class="btn btn-outline-secondary mb-3">Zur Mitgliedersuche</a>
<?php if ($error !== ''): ?>
<div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php elseif ($pair): ?>
<h5>Master UID <?= (int)$pair['master']['uid'] ?> (ID <?= e($pair['master']['id']) ?>) ← Slave UID <?= (int)$pair['slave']['uid'] ?> (ID <?= e($pair['slave']['id']) ?>)</h5>
<div class="alert alert-warning">
    Die Master-UID bleibt erhalten; der Slave wird endgültig gelöscht. Passwort, Rolle, Schutzstatus, Access-/Einmal-Token und Anlagedatum bleiben vom Master erhalten.
    Slave-Anmeldungen und -Tokens werden widerrufen. Freischaltungen werden nicht übertragen.
    Die Mitglieds-ID des Masters bleibt erhalten. Unterstützte lokale E-Mail-/UID-/Mitgliedsnummer-Verknüpfungen werden laut Vorschau umgestellt.
    Leere Slave-IDs und ID 0 werden nicht pauschal umgeschrieben; eine mehrfach vergebene abweichende Slave-ID blockiert den Merge.
    Externe Datenbanken und Systeme (BC/KIS/FRB), Server-Logs und historische Mail-Inhalte werden nicht verändert.
    Bei Aktionspartner-/Beauftragten-Konten wird nur eine vorhandene Mitgliedsnummer-Referenz umgestellt, nicht deren E-Mail oder Anmeldedaten.
</div>
<?php if ($plan === null): ?>
<form method="post" action="member_merge.php">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="phase" value="preview">
    <input type="hidden" name="master" value="<?= (int)$pair['master']['uid'] ?>">
    <input type="hidden" name="slave" value="<?= (int)$pair['slave']['uid'] ?>">
    <div class="table-responsive"><table class="table table-sm table-bordered bg-white">
        <thead><tr><th>Feld</th><th>Master</th><th>Slave</th><th>Übernehmen von</th></tr></thead>
        <tbody>
        <?php foreach (MemberMerge::FIELDS as $field => $label):
            if (!array_key_exists($field, $pair['master'])) continue;
            $different = (string)$pair['master'][$field] !== (string)$pair['slave'][$field];
        ?>
        <tr class="<?= $different ? 'table-warning' : '' ?>">
            <th><?= e($label) ?></th>
            <td style="white-space:pre-wrap"><?= e((string)$pair['master'][$field]) ?></td>
            <td style="white-space:pre-wrap"><?= e((string)$pair['slave'][$field]) ?></td>
            <td><select class="form-select form-select-sm" name="choices[<?= e($field) ?>]" aria-label="<?= e($label) ?> übernehmen von">
                <option value="master">Master</option><option value="slave">Slave</option>
            </select></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p>Unterschiede sind gelb markiert. Beide freien Historientexte werden angehängt. Es wird noch nichts gespeichert.</p>
    <button class="btn btn-primary">Merge-Vorschau prüfen</button>
</form>
<?php else: ?>
<h6>Ausgewählte Mitgliedsdaten</h6>
<dl class="row">
<?php foreach ($values as $field => $value): ?>
    <dt class="col-sm-3"><?= e(MemberMerge::FIELDS[$field]) ?></dt><dd class="col-sm-9"><?= e((string)$value) ?> <small class="text-muted">(<?= e($choices[$field] ?? 'master') ?>)</small></dd>
<?php endforeach; ?>
</dl>
<h6>Lokale Verknüpfungen (nur vorhandene Tabellen)</h6>
<div class="table-responsive"><table class="table table-sm">
    <thead><tr><th>Tabelle / Spalte</th><th>Von</th><th>Nach</th><th>Zeilen</th></tr></thead><tbody>
    <?php foreach ($plan as $item): ?>
    <tr><td><?= e($item['table'] . '.' . $item['column']) ?></td><td><?= e($item['from']) ?></td><td><?= e($item['to']) ?></td><td><?= (int)$item['count'] ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<p>Zusätzlich: Slave-Login widerrufen, lokale Adapter-Uploads/-Vorgänge dem Master zuordnen und Audit-Eintrag in user_history speichern. Bei eindeutigen Schlüsselkonflikten erfolgt kein automatisches Löschen verknüpfter Daten: Der gesamte Merge wird abgebrochen.</p>
<form method="post" action="member_merge.php">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="phase" value="execute">
    <input type="hidden" name="ticket" value="<?= e($ticket) ?>">
    <div class="form-check mb-3">
        <input type="checkbox" class="form-check-input" id="confirm-merge" name="confirm" value="1" required>
        <label class="form-check-label" for="confirm-merge">Ich habe die Vorschau geprüft und bestätige die endgültige Löschung des Slaves.</label>
    </div>
    <button class="btn btn-danger">Datensätze von Slave nach Master mergen</button>
</form>
<?php endif; ?>
<?php endif; ?>
<?php layoutEnd(); ?>
