<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/address_database_data.php';

requireLogin();
if (!hasModule('address_database') && !hasModule('address_streets')) requireModule('address_database');

$action = (string)($_GET['action'] ?? '');
if ($action === 'sync' || $action === 'sync_log') {
    requireModule('address_database');
    header('Content-Type: application/json; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['ok' => false, 'error' => 'Nur POST ist erlaubt.']);
        exit;
    }
    if (!verifyCsrf()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Ungültiger Sicherheits-Token. Bitte Seite neu laden.']);
        exit;
    }
    session_write_close();
    if ($action === 'sync_log') {
        $message = str_replace(["\r", "\n"], ' ', mb_substr((string)($_POST['error'] ?? ''), 0, 2000));
        error_log('Adressdatenbank-Sync (Browser): ' . $message);
        echo json_encode(['ok' => true]);
        exit;
    }
    set_time_limit(60);
    try {
        echo json_encode(addrDbSyncStep(getDb(), (string)($_POST['mode'] ?? 'auto'), null, null,
            isset($_POST['run_id']) ? (string)$_POST['run_id'] : null),
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        error_log('Adressdatenbank-Sync: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

$db = getDb();
$schemaRows = $db->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME IN ('address_database_records', 'address_database_sync', 'address_directory_log')")->fetchAll(PDO::FETCH_ASSOC);
$schemaColumns = [];
foreach ($schemaRows as $row) $schemaColumns[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
if (!isset($schemaColumns['address_database_sync'], $schemaColumns['address_directory_log'])
    || array_diff(['system_id', 'country_code', 'directory_version'], $schemaColumns['address_database_records'] ?? [])) {
    error_log('address_database: schema migration required before rendering directory');
    http_response_code(503);
    layoutStart('Adressdatenbank', 'address_database', 'address_database');
    echo '<div class="alert alert-warning">Das Datenbankschema muss zuerst per CLI aktualisiert werden: '
        . '<code>php scripts/address_database_sync.php migrate</code>. '
        . 'Wiederholen, bis <code>done:true</code> erscheint. Die Seite führt keine Migration im Webrequest aus.</div>';
    layoutEnd();
    exit;
}
$state = addrDbState($db);
$errorRun = trim((string)($_GET['error_run'] ?? $state['run_id'] ?? ''));
$errorBefore = max(0, (int)($_GET['error_before'] ?? 0));
$importErrors = [];
$importErrorCount = 0;
$hasErrorTable = $db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
    AND table_name='address_database_errors'")->fetchColumn() !== false;
if ($hasErrorTable && preg_match('/^[0-9a-f]{32}$/D', $errorRun)) {
    $errorCountStmt = $db->prepare('SELECT COUNT(*) FROM address_database_errors WHERE run_id=?');
    $errorCountStmt->execute([$errorRun]);
    $importErrorCount = (int)$errorCountStmt->fetchColumn();
    $errorStmt = $db->prepare('SELECT * FROM address_database_errors WHERE run_id=?'
        . ($errorBefore > 0 ? ' AND id < ?' : '') . ' ORDER BY id DESC LIMIT 100');
    $errorStmt->execute($errorBefore > 0 ? [$errorRun, $errorBefore] : [$errorRun]);
    $importErrors = $errorStmt->fetchAll(PDO::FETCH_ASSOC);
}
$errorRuns = $hasErrorTable ? $db->query('SELECT run_id, MAX(id) AS latest FROM address_database_errors
    GROUP BY run_id ORDER BY latest DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC) : [];
$pendingDirectory = $db->query('SELECT 1 FROM address_database_records WHERE directory_version < 2 LIMIT 1')->fetchColumn() !== false;
$unknownCountry = $db->query('SELECT 1 FROM address_database_records WHERE country_code IS NULL AND directory_version >= 1 LIMIT 1')->fetchColumn() !== false;
$lookupPostal = addrDirectoryNormalize((string)($_GET['lookup_postal'] ?? ''));
$lookupCity = addrDirectoryNormalize((string)($_GET['lookup_city'] ?? ''));
$lookupCountry = addrDirectoryCountry((string)($_GET['lookup_country'] ?? 'DE'));
$lookupCities = $lookupPostal !== '' ? addrDirectoryCities($db, $lookupPostal, $lookupCountry) : [];
$lookupStreets = $lookupPostal !== '' ? addrDirectoryStreets($db, $lookupPostal, $lookupCity, $lookupCountry) : [];
$auditRows = [];
if (isAdmin()) {
    // The log table is deployed by the CLI migration, never created during page rendering.
    $auditMember = trim((string)($_GET['log_member'] ?? ''));
    $auditBefore = max(0, (int)($_GET['log_before'] ?? 0));
    $auditParams = [];
    $auditWhere = [];
    if ($auditMember !== '') {
        $auditWhere[] = '(CAST(member_uid AS CHAR) = ? OR member_id = ?)';
        $auditParams = [$auditMember, $auditMember];
    }
    if ($auditBefore > 0) {
        $auditWhere[] = 'id < ?';
        $auditParams[] = $auditBefore;
    }
    $auditStmt = $db->prepare('SELECT * FROM address_directory_log'
        . ($auditWhere ? ' WHERE ' . implode(' AND ', $auditWhere) : '')
        . ' ORDER BY id DESC LIMIT 100');
    $auditStmt->execute($auditParams);
    $auditRows = $auditStmt->fetchAll(PDO::FETCH_ASSOC);
}
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$params = [];
$where = '';
if ($q !== '') {
    $where = ' WHERE postal_code LIKE ? OR city LIKE ? OR street LIKE ?';
    $params = array_fill(0, 3, '%' . $q . '%');
}
$total = (int)$db->query('SELECT COUNT(*) FROM address_database_records')->fetchColumn();
$offset = ($page - 1) * 50;
$stmt = $db->prepare('SELECT * FROM address_database_records FORCE INDEX (idx_address_db_postal)' . $where
    . " ORDER BY postal_code, city, system_id LIMIT 51 OFFSET {$offset}");
$stmt->execute($params);
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);
$hasNext = count($records) > 50;
if ($hasNext) array_pop($records);
$formatTime = static fn(?string $time): string => $time ? $time . ' UTC' : 'Noch nicht ausgeführt';
$cronCommand = '* * * * * /usr/bin/php ' . escapeshellarg(__DIR__ . '/scripts/address_database_sync.php') . ' auto';

layoutStart('Adressdatenbank', 'address_database', 'address_database');
?>
<div class="d-flex justify-content-between align-items-start mb-3">
    <div>
        <h5><i class="bi bi-database me-2 text-danger"></i>Adressdatenbank</h5>
        <div class="text-muted small">BC Street Directories → address_database_records · Einzige Referenz für PLZ, Ort und Straße</div>
    </div>
    <span class="badge bg-secondary">BC → lokal · nur lesend in BC</span>
</div>
<div class="row g-3 mb-3">
    <div class="col-md-4"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tatsächlich gespeicherte Datensätze</div>
        <div class="fs-4 fw-bold"><?= number_format($total, 0, ',', '.') ?></div>
        <div class="small text-muted">Exakte Anzahl aller Zeilen in <code>address_database_records</code>,
            unabhängig von Suchfiltern. Stand: letzter Seitenaufruf.</div>
        <small class="text-muted">Schema: <?= e((string)$db->query('SELECT DATABASE()')->fetchColumn()) ?>.
            Laufende Vollimporte im Staging sind noch nicht enthalten.</small>
    </div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Letzter Vollabgleich (inkl. Löschungen)</div>
        <div><?= e($formatTime($state['last_full_sync_at'])) ?></div>
        <small class="text-muted">Automatisch alle 24 Stunden</small>
    </div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Letzter Delta-Abgleich</div>
        <div><?= e($formatTime($state['last_delta_sync_at'])) ?></div>
        <small class="text-muted">Stündlich · seit <?= e($state['watermark'] ?? 'erstem Vollimport') ?></small>
    </div></div></div>
</div>
<div class="alert alert-info small">Lookups lesen ausschließlich bestätigte Transaktionen dieser Adressdatenbank.
    Vollimporte werden atomar veröffentlicht; bei Deltas ist jede abgeschlossene Seite sofort sichtbar, auch wenn der
    restliche Lauf pausiert oder fehlschlägt. Unbekannte Adressen sind nicht ungültig. Hausnummern werden nicht geprüft.</div>
<?php if ($pendingDirectory || $unknownCountry): ?>
<div class="alert alert-warning small">
    <?php if ($pendingDirectory): ?>Es sind noch nicht normalisierte Datensätze vorhanden.<?php endif; ?>
    <?php if ($unknownCountry): ?>Es sind Datensätze mit ungültigem BC-Land vorhanden (nicht im länderspezifischen Lookup).<?php endif; ?>
    Fortsetzbare Migration: <code>php scripts/address_database_sync.php migrate</code>.</div>
<?php endif; ?>
<div class="card mb-3"><div class="card-body">
    <h6>PLZ-/Straßenverzeichnis</h6>
    <form method="get" class="row g-2">
        <div class="col-md-2"><label class="form-label" for="lookupCountry">Land (ISO)</label><input id="lookupCountry" name="lookup_country" class="form-control" value="<?= e($lookupCountry) ?>" maxlength="2"></div>
        <div class="col-md-3"><label class="form-label" for="lookupPostal">PLZ</label><input id="lookupPostal" name="lookup_postal" class="form-control" value="<?= e($lookupPostal) ?>" required></div>
        <div class="col-md-5"><label class="form-label" for="lookupCity">Ort (optional)</label><input id="lookupCity" name="lookup_city" class="form-control" value="<?= e($lookupCity) ?>"></div>
        <div class="col-md-2 d-flex align-items-end"><button class="btn btn-outline-primary">Nachschlagen</button></div>
    </form>
    <?php if ($lookupPostal !== ''): ?>
    <div class="row mt-2"><div class="col-md-4"><strong>Orte</strong><ul><?php foreach ($lookupCities as $value): ?><li><?= e($value) ?></li><?php endforeach; ?></ul></div>
        <div class="col-md-8"><strong>Straßen</strong><div style="max-height:20rem;overflow:auto"><ul><?php foreach ($lookupStreets as $value): ?><li><?= e($value) ?></li><?php endforeach; ?></ul></div></div></div>
    <?php if (!$lookupCities && !$lookupStreets): ?><p class="text-muted mb-0">Keine Referenzdaten gefunden — keine Aussage über die Gültigkeit der Adresse.</p><?php endif; ?>
    <?php endif; ?>
</div></div>
<?php if ($state['last_error']): ?>
<div class="alert alert-danger">Letzter Sync-Fehler: <?= e($state['last_error']) ?>. Der gespeicherte Fortschritt kann fortgesetzt werden.</div>
<?php endif; ?>
<?php if (!$state['last_success_at'] || strtotime($state['last_success_at'] . ' UTC') < time() - 7200): ?>
<div class="alert alert-warning">Noch kein erfolgreicher oder seit über zwei Stunden kein abgeschlossener Abgleich. Bitte Importfortschritt und Cron-Einrichtung prüfen.</div>
<?php endif; ?>
<?php if (hasModule('address_database')): ?>
<div class="card mb-3"><div class="card-body">
    <h6>Synchronisierung</h6>
    <?php if ($state['mode']): ?>
    <p class="text-warning">Unterbrochener/laufender <?= $state['mode'] === 'full' ? 'Vollimport' : 'Delta-Abgleich' ?> seit <?= e($formatTime($state['started_at'])) ?>.
        <?= number_format((int)$state['fetched'], 0, ',', '.') ?> Datensätze abgerufen. „Fortsetzen“ übernimmt den gespeicherten Cursor.</p>
    <?php endif; ?>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-danger" data-sync-mode="<?= e($state['mode'] ?: 'full') ?>">
            <i class="bi bi-cloud-download me-1"></i><?= $state['mode'] ? 'Import fortsetzen' : 'Vollimport aus BC' ?>
        </button>
        <button type="button" class="btn btn-outline-primary" data-sync-mode="delta" <?= !$state['last_full_sync_at'] || $state['mode'] ? 'disabled' : '' ?>>Delta jetzt abgleichen</button>
        <button type="button" class="btn btn-outline-danger" data-sync-mode="restart_full">Vollimport hart neu starten</button>
        <button type="button" class="btn btn-outline-secondary" id="syncPause" disabled>Nach dieser Seite pausieren</button>
    </div>
    <p class="small text-muted mt-2 mb-1">Vollimporte werden zunächst separat geladen und erst nach der letzten Seite atomar veröffentlicht.
        Dann werden auch in BC gelöschte Einträge lokal entfernt. Deltas übernehmen neue/geänderte Datensätze.</p>
    <div class="small text-muted" id="syncProgress" role="status" aria-live="polite">
        Letzter/aktueller Lauf: <?= (int)$state['fetched'] ?> abgerufen · <?= (int)$state['inserted'] ?> neu · <?= (int)$state['updated'] ?> geändert · <?= (int)$state['deleted'] ?> gelöscht
    </div>
    <div class="alert alert-danger mt-2 d-none" id="syncError" role="alert"></div>
</div></div>
<details class="card mb-3"><summary class="card-header">Automatisierung einrichten: stündliches Delta, täglicher Vollabgleich</summary>
    <div class="card-body small">
        <p>Der Server benötigt folgenden Cron-Eintrag (PHP-Pfad ggf. anpassen). Der Worker prüft minütlich die Fälligkeit,
            verarbeitet maximal ca. 45 Sekunden pro Aufruf und setzt längere Importe beim nächsten Aufruf fort.
            Ohne Cron-Eintrag finden keine automatischen Abrufe statt.</p>
        <pre class="bg-light p-2 text-wrap"><?= e($cronCommand) ?></pre>
        <p class="mb-0">Verwendet die bestehende BC-OAuth-Konfiguration und die Datenbank aus <code>DB_ORIGIN</code>.
            Cron unter demselben Betriebssystembenutzer wie das Backend ausführen, mit Zugriff auf dessen Konfiguration.
            Fehler erscheinen hier und im Cron-Fehlerlog.</p>
    </div>
</details>
<?php endif; ?>
<form method="get" class="d-flex gap-2 mb-3">
    <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="PLZ, Ort oder Straße suchen" aria-label="PLZ, Ort oder Straße">
    <button class="btn btn-outline-primary">Suchen</button>
    <?php if ($q !== ''): ?><a class="btn btn-outline-secondary" href="address_database.php">Zurücksetzen</a><?php endif; ?>
</form>
<div class="card"><div class="table-responsive"><table class="table table-hover mb-0">
    <thead><tr><th>Land / PLZ</th><th>Ort</th><th>Straße</th><th>BC geändert am</th><th>BC-Datensatz</th></tr></thead>
    <tbody>
    <?php foreach ($records as $record): ?>
    <tr>
        <td><?= e($record['country_code'] ?? '?') ?> / <?= e($record['postal_code']) ?></td><td><?= e($record['city']) ?></td><td><?= e($record['street']) ?></td>
        <td class="small"><?= e($record['system_modified_at']) ?></td>
        <td><details><summary class="small"><?= e($record['system_id']) ?></summary>
            <pre class="small mt-2"><?= e(json_encode(json_decode($record['raw_json'], true, 512, JSON_THROW_ON_ERROR), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?></pre>
        </details></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$records): ?><tr><td colspan="5" class="text-center text-muted p-4"><?= $q !== '' ? 'Keine Treffer.' : 'Noch keine Daten. Bitte den ersten Vollimport starten.' ?></td></tr><?php endif; ?>
    </tbody>
</table></div></div>
<nav class="d-flex justify-content-between align-items-center mt-3" aria-label="Adressdaten-Seiten">
    <span class="small text-muted">Seite <?= $page ?> · <?= count($records) ?> Einträge · sortiert nach PLZ, Ort und BC-ID</span>
    <div class="btn-group">
        <?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(['q' => $q, 'page' => $page - 1])) ?>">Zurück</a><?php endif; ?>
        <?php if ($hasNext): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(['q' => $q, 'page' => $page + 1])) ?>">Weiter</a><?php endif; ?>
    </div>
</nav>
<div class="card my-3"><div class="card-body">
    <h6>Fehlerhafte Importdatensätze</h6>
    <p class="small text-muted">Fehlerhafte Zeilen werden übersprungen. Gültige Zeilen werden übernommen.
        Bei bekannter BC-ID bleibt ein zuvor veröffentlichter Datensatz erhalten, falls seine neue Version fehlerhaft ist.</p>
    <form method="get" class="d-flex gap-2 mb-2">
        <select name="error_run" class="form-select form-select-sm" aria-label="Importlauf">
            <?php foreach ($errorRuns as $run): ?><option value="<?= e($run['run_id']) ?>" <?= $errorRun === $run['run_id'] ? 'selected' : '' ?>><?= e($run['run_id']) ?></option><?php endforeach; ?>
        </select><button class="btn btn-sm btn-outline-secondary">Fehler abrufen</button>
    </form>
    <div class="small mb-2"><?= $importErrorCount ?> Fehler im ausgewählten Lauf.</div>
    <?php foreach ($importErrors as $item): ?>
    <details class="border-bottom py-2"><summary><?= e($item['created_at']) ?> UTC · <?= e($item['system_id'] ?? 'ohne gültige BC-ID') ?> · <?= e($item['reason']) ?></summary>
        <pre class="small text-wrap"><?= e($item['raw_json']) ?></pre></details>
    <?php endforeach; ?>
    <?php if (count($importErrors) === 100): ?><a href="?<?= e(http_build_query(['error_run' => $errorRun, 'error_before' => $importErrors[99]['id']])) ?>">Ältere Fehler</a><?php endif; ?>
</div></div>
<script>
(() => {
    const csrf = <?= json_encode(csrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const buttons = [...document.querySelectorAll('[data-sync-mode]')];
    if (!buttons.length) return;
    const pause = document.getElementById('syncPause');
    const progress = document.getElementById('syncProgress');
    const error = document.getElementById('syncError');
    let paused = false;
    let wake = null;
    const wait = ms => new Promise(resolve => {
        const finish = () => { clearTimeout(timer); wake = null; resolve(); };
        const timer = setTimeout(finish, ms);
        wake = finish;
    });
    const logError = async message => {
        console.error('Adressdatenbank-Sync:', message);
        try {
            const response = await fetch('address_database.php?action=sync_log', {
                method: 'POST',
                body: new URLSearchParams({csrf_token: csrf, error: message}),
                headers: {'Accept': 'application/json'},
                signal: AbortSignal.timeout(5000)
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
        } catch (e) {
            console.error('Adressdatenbank-Sync: Server-Protokollierung fehlgeschlagen:', e);
        }
    };
    pause.addEventListener('click', () => { paused = true; pause.disabled = true; if (wake) wake(); });
    buttons.forEach(button => button.addEventListener('click', async () => {
        let mode = button.dataset.syncMode;
        let runId = mode === 'restart_full'
            ? Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
            : null;
        let failures = 0;
        if (mode === 'restart_full' && !confirm('Gespeicherten Importfortschritt verwerfen und alle BC-Adressdaten neu laden? Der veröffentlichte Bestand bleibt bis zum Abschluss erhalten.')) return;
        const disabled = buttons.map(btn => btn.disabled);
        buttons.forEach(btn => { btn.disabled = true; });
        paused = false;
        pause.disabled = false;
        error.classList.add('d-none');
        progress.textContent = 'BC-Seite wird abgerufen …';
        try {
            do {
                let data;
                let fatal = false;
                try {
                    const response = await fetch('address_database.php?action=sync', {
                        method: 'POST',
                        body: new URLSearchParams({csrf_token: csrf, mode, ...(runId ? {run_id: runId} : {})}),
                        headers: {'Accept': 'application/json'}
                    });
                    fatal = response.status >= 400 && response.status < 500 && ![408, 429].includes(response.status);
                    if (response.redirected) {
                        fatal = true;
                        throw new Error('Sitzung abgelaufen. Bitte erneut anmelden.');
                    }
                    data = await response.json();
                    if (!response.ok || !data.ok) throw new Error(data.error || `HTTP ${response.status}`);
                } catch (e) {
                    if (fatal) throw e;
                    failures++;
                    const seconds = Math.min(30, 2 ** Math.min(failures, 5));
                    error.textContent = `Importfehler (${failures}): ${e.message} — erneuter Versuch in ${seconds} Sekunden. Fortschritt bleibt erhalten.`;
                    error.classList.remove('d-none');
                    progress.textContent = 'Warte auf automatische Wiederholung derselben gespeicherten BC-Seite …';
                    await logError(e.message);
                    if (!paused) await wait(seconds * 1000);
                    continue;
                }
                if (failures > 0) error.textContent = 'Importfehler protokolliert. Import automatisch fortgesetzt.';
                failures = 0;
                if (data.busy) {
                    progress.textContent = 'Ein anderer Import verarbeitet gerade eine Seite. Warte …';
                    if (!paused) await wait(2000);
                    continue;
                }
                const state = data.state;
                runId = state.run_id;
                progress.textContent = `${state.fetched} abgerufen · ${state.inserted} neu · ${state.updated} geändert · ${state.deleted} gelöscht · ${data.errors || 0} fehlerhaft (separat gespeichert)`;
                if (data.done) { location.reload(); return; }
                // Einen Neustart nur einmal senden; alle weiteren Seiten setzen denselben Lauf fort.
                if (mode === 'restart_full') mode = 'full';
            } while (!paused);
            progress.textContent += ' · Pausiert. Fortschritt gespeichert; Seite neu laden zum Fortsetzen.';
        } catch (e) {
            await logError(e.message);
            error.textContent = `Import angehalten: ${e.message}. Fortschritt bleibt erhalten; erneut versuchen oder Seite neu laden.`;
            error.classList.remove('d-none');
        } finally {
            buttons.forEach((btn, index) => { btn.disabled = disabled[index]; });
            pause.disabled = true;
        }
    }));
})();
</script>
<?php if (isAdmin()): ?>
<div class="card my-3"><div class="card-body">
    <h6>Adress-Prüfprotokoll</h6>
    <p class="small text-muted">Letzte 100 Vorgänge, Zeit in UTC. Dauerhafte Speicherung ohne automatische Löschung.
        Mitgliederbezüge stammen aus dem jeweiligen Formular; Mitgliedsnummern sind keine eindeutigen UIDs.</p>
    <form method="get" class="d-flex gap-2 mb-3">
        <input name="log_member" class="form-control form-control-sm" aria-label="Mitglieder-UID oder Mitgliedsnummer"
            placeholder="Mitglieder-UID oder Mitgliedsnummer" value="<?= e($auditMember) ?>">
        <button class="btn btn-sm btn-outline-secondary">Filtern</button>
    </form>
    <div class="table-responsive"><table class="table table-sm">
        <thead><tr><th>UTC / Quelle</th><th>Vorgang / Ergebnis</th><th>Backend-Benutzer</th><th>Mitglied</th><th>Details</th></tr></thead>
        <tbody><?php foreach ($auditRows as $row): ?>
        <tr><td><?= e($row['created_at']) ?><br><?= e($row['source']) ?></td>
            <td><?= e($row['operation']) ?><br><?= e($row['status']) ?></td>
            <td><?= e($row['actor_name'] ?? 'API / unbekannt') ?> (ID <?= e((string)($row['actor_id'] ?? '—')) ?>)</td>
            <td>UID <?= e((string)($row['member_uid'] ?? '—')) ?><br>Nr. <?= e($row['member_id'] ?? '—') ?></td>
            <td><details><summary>Eingabe / Ergebnis</summary><pre class="small text-wrap"><?= e($row['input_json']) ?></pre><pre class="small text-wrap"><?= e($row['result_json']) ?></pre></details></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php if (count($auditRows) === 100): ?>
    <a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(['log_member' => $auditMember,
        'log_before' => $auditRows[99]['id']])) ?>">Ältere Vorgänge</a>
    <?php endif; ?>
</div></div>
<?php endif; ?>
<?php layoutEnd(); ?>
