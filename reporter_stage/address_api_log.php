<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/address_api_log.php';

$action = (string)($_GET['action'] ?? '');
header('Cache-Control: no-store');
if ($action !== '') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isLoggedIn() || !isAdmin()) {
        http_response_code(isLoggedIn() ? 403 : 401);
        echo json_encode(['error' => 'Admin-Anmeldung erforderlich.']);
        exit;
    }
    session_write_close();
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            $data = ['error' => 'Nur GET ist erlaubt.'];
        } elseif ($action === 'feed') {
            $data = ['rows' => addrApiLogRows(getDb(), ($_GET['filter'] ?? '') === 'zero')];
        } elseif ($action === 'detail' && preg_match('/^[1-9][0-9]{0,19}$/D', (string)($_GET['id'] ?? ''))) {
            $record = addrApiLogRecord(getDb(), (string)$_GET['id']);
            if ($record === null) http_response_code(404);
            $data = $record === null ? ['error' => 'Datensatz nicht gefunden.'] : ['record' => $record];
        } else {
            http_response_code(400);
            $data = ['error' => 'Ungültige Anfrage.'];
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        error_log('Adressdaten API-Log: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'API-Log konnte nicht geladen werden. Bitte Serverprotokoll und Datenbankschema prüfen.']);
    }
    exit;
}
requireLogin();
if (!isAdmin()) {
    http_response_code(403);
    layoutStart('API-Log', 'address_api_log', 'address_api_log');
    echo '<div class="alert alert-danger">Das API-Log ist nur für Administratoren zugänglich.</div>';
    layoutEnd();
    exit;
}
layoutStart('API-Log', 'address_api_log', 'address_api_log');
?>
<style>
.api-log-zero > td { border-top: 2px solid var(--bs-danger); border-bottom: 2px solid var(--bs-danger); }
.api-log-zero > td:first-child { border-left: 2px solid var(--bs-danger); }
.api-log-zero > td:last-child { border-right: 2px solid var(--bs-danger); }
</style>
<h5><i class="bi bi-journal-text me-2 text-danger"></i>API-Log</h5>
<p class="small text-muted">Die letzten 50 Adressdatenabfragen, neueste zuerst. Automatische Aktualisierung alle 5 Sekunden.
    Zeitpunkt in UTC. Treffer = zurückgegebene Listeneinträge (bei kombinierten API-Antworten Orte + Straßen).
    Technische Fehler ohne Ergebnis werden mit „—“ angezeigt, nicht als 0 Treffer.</p>
<div class="d-flex flex-wrap align-items-center gap-3 mb-3">
    <div class="btn-group" role="group" aria-label="Abfragen filtern">
        <input class="btn-check" type="radio" name="logFilter" id="logAll" value="all" checked>
        <label class="btn btn-outline-primary" for="logAll">Alle Datensätze</label>
        <input class="btn-check" type="radio" name="logFilter" id="logZero" value="zero">
        <label class="btn btn-outline-primary" for="logZero">Nur 0 Ergebnisse</label>
    </div>
    <span id="apiLogStatus" class="small text-muted" role="status"></span>
</div>
<div id="apiLogError" class="alert alert-danger d-none" role="alert"></div>
<div class="card"><div class="table-responsive">
    <table class="table table-hover mb-0">
        <thead><tr><th>Zeitpunkt (UTC)</th><th>Anfrage PLZ</th><th>Anzahl der Treffer</th></tr></thead>
        <tbody id="apiLogRows"><tr><td colspan="3">Abfragen werden geladen …</td></tr></tbody>
    </table>
</div></div>
<div class="modal fade" id="apiLogDetail" tabindex="-1" aria-labelledby="apiLogDetailTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><h5 class="modal-title" id="apiLogDetailTitle">Vollständiger Datensatz</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button></div>
        <div class="modal-body"><pre id="apiLogRecord" class="small text-wrap mb-0"></pre></div>
    </div></div>
</div>
<script>
(() => {
    const body = document.getElementById('apiLogRows');
    const error = document.getElementById('apiLogError');
    const status = document.getElementById('apiLogStatus');
    const record = document.getElementById('apiLogRecord');
    let controller;
    let detailController;
    let timer;
    async function request(params, signal) {
        const response = await fetch(`address_api_log.php?${new URLSearchParams(params)}`, {
            headers: {'Accept': 'application/json'}, cache: 'no-store', signal
        });
        if (response.redirected) throw new Error('Sitzung abgelaufen. Bitte erneut anmelden.');
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || `HTTP ${response.status}`);
        return data;
    }
    async function detail(id) {
        detailController?.abort();
        const current = detailController = new AbortController();
        record.textContent = 'Datensatz wird geladen …';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('apiLogDetail')).show();
        try {
            const data = await request({action: 'detail', id}, current.signal);
            record.textContent = JSON.stringify(data.record, null, 2);
        } catch (e) {
            if (e.name !== 'AbortError') record.textContent = `Fehler: ${e.message}`;
        }
    }
    async function refresh() {
        clearTimeout(timer);
        controller?.abort();
        const current = controller = new AbortController();
        const filter = document.querySelector('input[name="logFilter"]:checked').value;
        try {
            const data = await request({action: 'feed', filter}, current.signal);
            body.replaceChildren();
            for (const row of data.rows) {
                const tr = document.createElement('tr');
                if (row.hit_count === 0) tr.classList.add('api-log-zero');
                const time = tr.insertCell();
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-link p-0 text-start';
                button.textContent = row.created_at;
                button.setAttribute('aria-label', `Datensatz ${row.id} vom ${row.created_at} öffnen`);
                button.addEventListener('click', () => detail(row.id));
                time.append(button);
                tr.insertCell().textContent = row.postal || '—';
                tr.insertCell().textContent = row.hit_count === null ? `— (${row.status})` : row.hit_count;
                tr.addEventListener('click', event => { if (!event.target.closest('button')) detail(row.id); });
                body.append(tr);
            }
            if (!data.rows.length) {
                const cell = body.insertRow().insertCell();
                cell.colSpan = 3;
                cell.textContent = 'Keine Abfragen für diesen Filter vorhanden.';
            }
            error.classList.add('d-none');
            status.textContent = `${data.rows.length} Abfragen · aktualisiert ${new Date().toLocaleTimeString('de-DE')}`;
        } catch (e) {
            if (e.name === 'AbortError') return;
            error.textContent = `Aktualisierung fehlgeschlagen: ${e.message}`;
            error.classList.remove('d-none');
            status.textContent = 'Anzeige nicht aktuell.';
        } finally {
            if (controller === current) timer = setTimeout(refresh, 5000);
        }
    }
    document.querySelectorAll('input[name="logFilter"]').forEach(input => {
        input.addEventListener('change', () => {
            body.replaceChildren();
            status.textContent = 'Abfragen werden geladen …';
            refresh();
        });
    });
    refresh();
})();
</script>
<?php layoutEnd(); ?>
