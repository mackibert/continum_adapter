<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
requireModule('bestellungen');
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/order_number_check.php';
require_once __DIR__ . '/lib/order_mail_recovery.php';
header('Cache-Control: no-store');
$input = '';
$error = null;
$result = null;
$preview = null;
$success = null;
$sourceFiles = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    try {
        if (!is_string($_POST['numbers'] ?? null)) throw new InvalidArgumentException('Bestellnummernliste fehlt.');
        $input = $_POST['numbers'];
        $action = $_POST['action'] ?? '';
        if (!in_array($action, ['check', 'missing', 'preview', 'recover'], true)) throw new InvalidArgumentException('Ungültige Aktion.');
        $db = getDb();
        $numbers = orderNumberCheckParse($input);
        $sourceFiles = orderNumberCheckFiles($input);
        if (in_array($action, ['preview', 'recover'], true)) {
            $number = $_POST['number'] ?? '';
            if (!is_string($number) || !in_array($number, $numbers, true)) throw new RuntimeException('Bestellnummer ist nicht in der Eingabeliste.');
            $service = new OrderMailRecovery($db);
            $files = $sourceFiles[$number] ?? [];
            $plan = $service->plan($number, $files);
            if ($action === 'preview') {
                $token = bin2hex(random_bytes(24));
                // Only the latest preview may authorize a write.
                $_SESSION['order_number_recovery'] = ['token' => $token, 'number' => $number,
                    'fingerprint' => $plan['fingerprint'], 'files' => $files, 'expires' => time() + 1800];
                $preview = [...$plan, 'token' => $token];
            } else {
                $approval = $_SESSION['order_number_recovery'] ?? [];
                if (!is_string($_POST['approval'] ?? null) || !hash_equals($approval['token'] ?? '', $_POST['approval'])
                    || ($approval['number'] ?? '') !== $number || ($approval['expires'] ?? 0) < time()
                    || ($approval['files'] ?? []) !== $files
                    || !hash_equals($approval['fingerprint'] ?? '', $plan['fingerprint'])) {
                    throw new RuntimeException('Vorschau abgelaufen oder Quelldaten geändert. Bitte Vorschau erneut laden.');
                }
                $service->create($number, $approval['fingerprint'], (string)($_SESSION['admin_user'] ?? 'Admin'), $files);
                unset($_SESSION['order_number_recovery']);
                $success = 'Bestellung ' . $number . ' ist in z2 angelegt. Keine Mail und keine BC-Übertragung durch diese Aktion.';
            }
        }
        $result = orderNumberCheck($db, $numbers);
        if ($action === 'missing') {
            $input = orderNumberCheckInput(array_column(array_filter($result, static fn(array $row): bool => $row['positions'] === 0), 'number'), $sourceFiles);
        }
    } catch (InvalidArgumentException $exception) {
        http_response_code(400); $error = $exception->getMessage();
    } catch (PDOException $exception) {
        error_log('Bestellnummernabgleich: ' . $exception->getMessage());
        http_response_code(503);
        $error = 'Datenbankaktion fehlgeschlagen. Die Eingabeliste wurde nicht verändert. Vor erneutem Anlegen den z2-Status prüfen.';
    } catch (RuntimeException $exception) {
        http_response_code(409); $error = $exception->getMessage();
    }
}
layoutStart('Bestellnummern-Abgleich', 'bestellnummern_abgleich', 'bestellungen');
?>
<h1 class="h4">Bestellnummern gegen z2 abgleichen</h1>
<p>Liste einfügen oder Nummern aus lokalen Maildateien übernehmen. Geprüft wird die vollständige
    Identifikation inklusive Präfix: B2020-123 ist nicht V2020-123. Führende Nullen im Nummernteil werden ignoriert.
    Eine vorhandene Position genügt als „in z2 vorhanden“; die Vollständigkeit der Bestellung wird nicht geprüft.
    Der Abgleich selbst ist lesend. Fehlende Bestellungen können nach Vorschau und ausdrücklicher Bestätigung
    aus gespeicherten Bestellmails in z2 angelegt werden: mit UUID-Dateizuordnung aus
    <code>/data/app/vhosts/adapter/mailservice/correspondence</code>, sonst aus <code>mailer.content</code>.
    Unvollständige Mails werden abgelehnt; keine Ergänzung aus Shopping-Daten. Kein Mailversand und keine BC-Übertragung durch diese Aktion.</p>
<p>Die Zuordnungsliste kann vollständig eingefügt werden:
    <code>B2020-377151 | 33dfd2ff-87d4-44c5-b0cb-4f5f2c737a4e.html | Eindeutig</code>.
    Zuordnungen bleiben beim Filtern erhalten. Mehrere Dateien für eine Nummer sperren die automatische Rekonstruktion.</p>
<?php if ($error !== null): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($success !== null): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>
<form method="post" id="number-check-form">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
    <label class="form-label" for="numbers">Bestellnummern oder Zuordnungsliste (Bestellnummer | UUID-Dateiname)</label>
    <textarea class="form-control font-monospace mb-3" id="numbers" name="numbers" rows="12" placeholder="B2020-377465&#10;V2020-377466"><?= e($input) ?></textarea>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <button class="btn btn-primary" name="action" value="check">Mit z2 abgleichen</button>
        <button class="btn btn-outline-danger" name="action" value="missing">Nur fehlende Nummern behalten</button>
    </div>
    <div class="card card-body mb-3">
        <div class="row g-3">
            <div class="col-md-6"><label for="mail-files" class="form-label">Mail-/Textdateien auswählen</label>
                <input type="file" id="mail-files" class="form-control" multiple accept=".html,.htm,.txt,.csv,.eml"></div>
            <div class="col-md-6"><label for="mail-folder" class="form-label">Lokalen Ordner auswählen (z. B. Dropbox/mails)</label>
                <input type="file" id="mail-folder" class="form-control" webkitdirectory multiple></div>
        </div>
        <small class="text-muted mt-2">Die Dateien werden nur lokal im Browser als Text gelesen, nicht angezeigt oder hochgeladen.
            Gefundene Bestellnummern und UUID-HTML-Dateinamen werden der Liste hinzugefügt und beim Abgleich an den Server gesendet.
            Doppelte Nummern werden zusammengefasst.</small>
        <div id="file-status" class="small mt-2" role="status"></div>
    </div>
</form>
<?php if ($preview !== null): ?>
<section class="card card-body mb-4 border-warning">
    <h2 class="h5">Rekonstruktionsvorschau: <?= e($preview['identifikation']) ?></h2>
    <p><?= count($preview['rows']) ?> Positionen · Gesamtbetrag <?= e(number_format($preview['preview']['sum'], 2, ',', '.')) ?> €
        · Quelle: <?= $preview['source_files'] ? 'Server-Maildatei ' . e(implode(', ', $preview['source_files'])) : 'gespeicherte Mail-IDs ' . e(implode(', ', $preview['source_ids'])) ?>.
        Ausschließlich ausdrücklich belegte Mailangaben; keine Schätzung fehlender Werte.</p>
    <?php foreach ($preview['rows'] as $position): ?>
    <details class="mb-2"><summary><?= e($position['mediumcodierung'] . ' – ' . $position['medium']) ?> · Menge <?= (int)$position['anzahlprivate'] ?> · <?= e((string)$position['betrag']) ?> €</summary>
        <dl class="row"><?php foreach ($position as $field => $value): ?><dt class="col-sm-4"><?= e($field) ?></dt><dd class="col-sm-8"><?= e((string)$value) ?></dd><?php endforeach; ?></dl>
    </details>
    <?php endforeach; ?>
    <p class="small text-muted">Der z2-Zeitstempel wird beim Anlegen gesetzt. Andere bereits konfigurierte Prozesse können neu angelegte z2-Bestellungen später verarbeiten.</p>
    <form method="post" onsubmit="if (!confirm('Diese Bestellung verbindlich in z2 anlegen? Keine Mail und keine BC-Übertragung durch diese Aktion.')) return false; this.querySelector('button').disabled = true;">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <input type="hidden" name="numbers" value="<?= e($input) ?>">
        <input type="hidden" name="number" value="<?= e($preview['identifikation']) ?>">
        <input type="hidden" name="approval" value="<?= e($preview['token']) ?>">
        <input type="hidden" name="action" value="recover">
        <button type="submit" class="btn btn-warning">Bestätigen: Bestellung in z2 anlegen</button>
    </form>
</section>
<?php endif; ?>
<?php if ($result !== null):
    $missing = array_values(array_filter($result, static fn(array $row): bool => $row['positions'] === 0));
?>
<div class="alert alert-info"><?= count($result) ?> Nummern geprüft · <?= count($result) - count($missing) ?> in z2 vorhanden ·
    <strong><?= count($missing) ?> nicht in z2</strong>.
    <?php if (!$missing): ?>Keine fehlenden Nummern.<?php endif; ?>
</div>
<div class="table-responsive"><table class="table table-sm">
    <thead><tr><th>Bestellnummer / Quelldatei</th><th>Ergebnis</th><th>z2-Positionen</th><th>Rekonstruktion</th></tr></thead><tbody>
    <?php foreach ($result as $row):
        if (($_POST['action'] ?? '') === 'missing' && $row['positions'] > 0) continue;
    ?>
    <tr><td><?= e($row['number']) ?>
        <?php foreach ($sourceFiles[$row['number']] ?? [] as $file): ?><div class="small text-muted"><?= e($file) ?></div><?php endforeach; ?>
    </td><td><?= $row['positions'] > 0 ? 'In z2 vorhanden' : '<strong class="text-danger">Nicht in z2</strong>' ?></td><td><?= $row['positions'] ?></td>
    <td><?php if (count($sourceFiles[$row['number']] ?? []) > 1): ?>
        <strong class="text-danger">Konflikt: mehrere Maildateien – Rekonstruktion gesperrt</strong>
    <?php elseif ($row['positions'] === 0): ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="numbers" value="<?= e($input) ?>">
            <input type="hidden" name="number" value="<?= e($row['number']) ?>">
            <button class="btn btn-sm btn-outline-primary" name="action" value="preview">Rekonstruktion prüfen</button>
        </form>
    <?php endif; ?></td></tr>
    <?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<script>
(() => {
    const textarea = document.getElementById('numbers');
    const status = document.getElementById('file-status');
    const form = document.getElementById('number-check-form');
    async function readFiles(event) {
        const files = Array.from(event.target.files);
        const numbers = new Set();
        const mappings = new Map();
        for (const line of textarea.value.split(/\r?\n/)) {
            const match = line.match(/^\s*([A-Z]+2020-[0-9]+)\s*\|(.+)$/i);
            if (match) mappings.set(match[1].toUpperCase().replace(/-0+([0-9])/, '-$1'),
                [...(mappings.get(match[1].toUpperCase().replace(/-0+([0-9])/, '-$1')) || []), match[2]]);
        }
        const extract = text => {
            for (const match of text.matchAll(/(?<![A-Z0-9])([A-Z]+2020-([0-9]+))(?![A-Z0-9])/gi)) {
                const number = match[1].toUpperCase().replace(/-0+([0-9])/, '-$1');
                numbers.add(number);
            }
        };
        extract(textarea.value);
        let read = 0, skipped = 0;
        const controls = form.querySelectorAll('button, input[type="file"]');
        controls.forEach(control => { control.disabled = true; });
        try {
            for (const file of files) {
                if (!/\.(html?|txt|csv|eml)$/i.test(file.name)) { skipped++; continue; }
                if (file.size > 10000000) throw new Error('Datei zu groß (max. 10 MB): ' + file.name);
                const text = await file.text();
                extract(text);
                if (/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\.html$/i.test(file.name)) {
                    const doc = new DOMParser().parseFromString(text.replace(/<[^>]*>/g, ' '), 'text/html');
                    const found = new Set(Array.from(doc.body.textContent.matchAll(/(?<![A-Z0-9])([A-Z]+2020-([0-9]+))(?![A-Z0-9])/gi),
                        match => match[1].toUpperCase().replace(/-0+([0-9])/, '-$1')));
                    for (const number of found) {
                        mappings.set(number, [...(mappings.get(number) || []), file.name]);
                    }
                }
                if (numbers.size > 10000) throw new Error('Mehr als 10.000 verschiedene Bestellnummern gefunden.');
                status.textContent = (++read) + ' Dateien gelesen · ' + numbers.size + ' Nummern';
            }
            textarea.value = Array.from(numbers, number => number + (mappings.has(number)
                ? ' | ' + [...new Set(mappings.get(number).flatMap(value => value.split('|')[0].split(';').map(s => s.trim())))].join('; ')
                : '')).join('\n');
            status.textContent = read + ' Dateien gelesen · ' + skipped + ' andere Dateien übersprungen · '
                + numbers.size + ' Nummern. Jetzt mit z2 abgleichen.';
        } catch (error) {
            status.textContent = 'Fehler: ' + error.message + '. Die Eingabeliste wurde nicht verändert.';
        } finally {
            controls.forEach(control => { control.disabled = false; });
            event.target.value = '';
        }
    }
    document.getElementById('mail-files').addEventListener('change', readFiles);
    document.getElementById('mail-folder').addEventListener('change', readFiles);
})();
</script>
<?php layoutEnd(); ?>
