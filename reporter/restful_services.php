<?php
require_once __DIR__ . '/config.php';
requireModule('restful_services');
require_once __DIR__ . '/restful_services_data.php';
require_once __DIR__ . '/layout.php';

function rfAdminDashboard(PDO $db): array
{
    $tables = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('rf_event_runs','rf_landkreise_runs','rf_aktionspartner_runs','rf_ba_runs','rf_ba_bestellungen_runs','rf_lksk_runs','rf_status_log')")
        ->fetchAll(PDO::FETCH_COLUMN);
    $tableSet = array_fill_keys($tables, true);
    if (!isset($tableSet['rf_status_log']) || (!isset($tableSet['rf_event_runs']) && !isset($tableSet['rf_landkreise_runs']) && !isset($tableSet['rf_aktionspartner_runs']) && !isset($tableSet['rf_ba_runs']) && !isset($tableSet['rf_ba_bestellungen_runs']) && !isset($tableSet['rf_lksk_runs']))) {
        return ['ok' => true, 'runs' => [], 'statuses' => [], 'active' => 0,
            'summary' => ['total' => 0, 'succeeded' => 0, 'failed' => 0, 'processing' => 0]];
    }
    $runs = [];
    foreach (['rf_event_runs' => 'Events', 'rf_landkreise_runs' => 'Landkreise', 'rf_aktionspartner_runs' => 'Aktionspartner', 'rf_ba_runs' => 'Beauftragte', 'rf_ba_bestellungen_runs' => 'BA-Bestellungen', 'rf_lksk_runs' => 'LKSK'] as $table => $label) {
        if (!isset($tableSet[$table])) continue;
        foreach ($db->query("SELECT run_id, source, state, received_count, result_http, description, started_at, finished_at FROM {$table} ORDER BY started_at DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC) as $run) {
            $run['kind'] = $label;
            $runs[] = $run;
        }
    }
    usort($runs, static fn(array $a, array $b): int => strcmp((string)$b['started_at'], (string)$a['started_at']));
    $runs = array_slice($runs, 0, 30);
    $statuses = $db->query("SELECT id, run_id, timestamp, used_endpoint, status, description, received_at
        FROM rf_status_log ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $summary = ['total' => 0, 'succeeded' => 0, 'failed' => 0, 'processing' => 0, 'last_started' => null];
    $active = 0;
    foreach (['rf_event_runs', 'rf_landkreise_runs', 'rf_aktionspartner_runs', 'rf_ba_runs', 'rf_ba_bestellungen_runs', 'rf_lksk_runs'] as $table) {
        if (!isset($tableSet[$table])) continue;
        $counts = $db->query("SELECT COUNT(*) AS total, SUM(state='succeeded') AS succeeded,
            SUM(state='failed') AS failed, SUM(state='processing') AS processing,
            MAX(started_at) AS last_started FROM {$table}")->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['total', 'succeeded', 'failed', 'processing'] as $field) {
            $summary[$field] += (int)($counts[$field] ?? 0);
        }
        $last = $counts['last_started'] ?? null;
        if ($last !== null && ($summary['last_started'] === null || $last > $summary['last_started'])) $summary['last_started'] = $last;
        $active += (int)($counts['processing'] ?? 0);
    }
    return ['ok' => true, 'runs' => $runs, 'statuses' => $statuses,
        'active' => $active, 'summary' => $summary];
}

if (($_GET['ajax'] ?? '') === 'dashboard') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        echo json_encode(rfAdminDashboard(getDb()), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $error) {
        error_log('RESTful services dashboard: ' . get_class($error));
        http_response_code(503);
        echo '{"ok":false,"error":"Dashboard derzeit nicht verfügbar."}';
    }
    exit;
}

$dashboard = ['ok' => true, 'runs' => [], 'statuses' => [], 'active' => 0, 'summary' => []];
$loadError = null;
try {
    $dashboard = rfAdminDashboard(getDb());
} catch (Throwable $error) {
    error_log('RESTful services dashboard: ' . get_class($error));
    $loadError = 'Protokolltabellen konnten nicht geladen werden.';
}
layoutStart('RESTful Services', 'restful_services', 'restful_services');
?>
<style>
.rf-page { max-width:1440px; }
.rf-live-dot { display:inline-block; width:9px; height:9px; border-radius:50%; background:#89939a; margin-right:.4rem; }
.rf-live-dot.active { background:#14804a; box-shadow:0 0 0 4px #14804a22; animation:rfPulse 1.8s infinite; }
@keyframes rfPulse { 50% { box-shadow:0 0 0 7px #14804a10; } }
.rf-metric { border-left:3px solid #24714e; }
.rf-table td { vertical-align:top; }
.rf-description { min-width:260px; max-width:620px; white-space:pre-wrap; overflow-wrap:anywhere; }
</style>
<div class="container-fluid py-3 rf-page">
    <div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-3">
        <div>
            <h1 class="h4 mb-1">RESTful Services</h1>
            <p class="text-muted small mb-0">Events, Landkreise, LKSK, Aktionspartner, Beauftragte und BA-Bestellungen</p>
        </div>
        <div class="small text-muted"><span class="rf-live-dot" id="rfLiveDot"></span><span id="rfLiveLabel">Live-Verbindung wird aufgebaut</span></div>
    </div>

    <?php if ($loadError): ?><div class="alert alert-danger"><?= e($loadError) ?></div><?php endif; ?>
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3"><div class="card rf-metric h-100"><div class="card-body"><div class="small text-muted">Empfangsläufe</div><div class="fs-4 fw-semibold" id="rfTotal">—</div></div></div></div>
        <div class="col-6 col-lg-3"><div class="card rf-metric h-100"><div class="card-body"><div class="small text-muted">Erfolgreich</div><div class="fs-4 fw-semibold text-success" id="rfSucceeded">—</div></div></div></div>
        <div class="col-6 col-lg-3"><div class="card rf-metric h-100"><div class="card-body"><div class="small text-muted">Fehlgeschlagen</div><div class="fs-4 fw-semibold text-danger" id="rfFailed">—</div></div></div></div>
        <div class="col-6 col-lg-3"><div class="card rf-metric h-100"><div class="card-body"><div class="small text-muted">Gerade aktiv</div><div class="fs-4 fw-semibold" id="rfActive">—</div></div></div></div>
    </div>

    <section class="mb-4">
        <div class="d-flex align-items-center justify-content-between mb-2"><h2 class="h6 mb-0">Empfangsläufe</h2><span class="small text-muted">Aktualisierung alle 3 Sekunden</span></div>
        <div class="table-responsive"><table class="table table-sm table-striped rf-table"><thead><tr><th>Zustand</th><th>Start</th><th>Ende</th><th>Datentyp</th><th>Quelle</th><th>Datensätze</th><th>HTTP</th><th>Ergebnis</th><th>Run-ID</th></tr></thead><tbody id="rfRuns"></tbody></table></div>
    </section>

    <section>
        <div class="d-flex align-items-center justify-content-between mb-2"><h2 class="h6 mb-0">Status-Übermittlungen</h2><span class="small text-muted">Letzte 100 Meldungen</span></div>
        <div class="table-responsive"><table class="table table-sm table-striped rf-table"><thead><tr><th>Empfangen</th><th>Zeitpunkt</th><th>Endpoint</th><th>HTTP-Status</th><th>Beschreibung</th><th>Run-ID</th></tr></thead><tbody id="rfStatuses"></tbody></table></div>
    </section>
</div>
<script>
(() => {
    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    const badge = (state) => {
        const style = state === 'succeeded' ? 'success' : state === 'failed' ? 'danger' : 'warning text-dark';
        const label = state === 'succeeded' ? 'Erfolgreich' : state === 'failed' ? 'Fehler' : state === 'processing' ? 'Verarbeitung läuft' : state;
        return `<span class="badge text-bg-${style}">${label}</span>`;
    };
    async function refresh() {
        try {
            const response = await fetch('restful_services.php?ajax=dashboard', {headers:{Accept:'application/json'}, cache:'no-store'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error('Dashboard nicht verfügbar');
            document.getElementById('rfTotal').textContent = data.summary.total ?? 0;
            document.getElementById('rfSucceeded').textContent = data.summary.succeeded ?? 0;
            document.getElementById('rfFailed').textContent = data.summary.failed ?? 0;
            document.getElementById('rfActive').textContent = data.active ?? 0;
            const dot = document.getElementById('rfLiveDot');
            dot.classList.toggle('active', Number(data.active) > 0);
            document.getElementById('rfLiveLabel').textContent = Number(data.active) > 0 ? `${data.active} Empfang aktiv` : 'Live · keine aktive Übertragung';
            document.getElementById('rfRuns').innerHTML = data.runs.length ? data.runs.map(run => `<tr><td>${badge(run.state)}</td><td>${esc(run.started_at)}</td><td>${esc(run.finished_at || 'läuft')}</td><td>${esc(run.kind || 'Events')}</td><td>${esc(run.source)}</td><td>${esc(run.received_count)}</td><td>${esc(run.result_http ?? '—')}</td><td class="rf-description">${esc(run.description)}</td><td><code>${esc(run.run_id)}</code></td></tr>`).join('') : '<tr><td colspan="9" class="text-muted">Noch keine Empfangsläufe.</td></tr>';
            document.getElementById('rfStatuses').innerHTML = data.statuses.length ? data.statuses.map(item => `<tr><td>${esc(item.received_at)}</td><td>${esc(item.timestamp)}</td><td><code>${esc(item.used_endpoint)}</code></td><td><span class="badge text-bg-${Number(item.status) < 400 ? 'success' : 'danger'}">${esc(item.status)}</span></td><td class="rf-description">${esc(item.description)}</td><td><code>${esc(item.run_id || '—')}</code></td></tr>`).join('') : '<tr><td colspan="6" class="text-muted">Noch keine Statusmeldungen.</td></tr>';
        } catch (error) {
            document.getElementById('rfLiveLabel').textContent = 'Live-Verbindung unterbrochen';
            document.getElementById('rfLiveDot').classList.remove('active');
        }
    }
    refresh();
    window.setInterval(refresh, 3000);
})();
</script>
<?php layoutEnd(); ?>
