<?php
declare(strict_types=1);
/**
 * adressdaten.php — Bereich „Adressdaten".
 *
 * Prüft die Anschriften aller Mitglieder (Tabelle `user`) ausschließlich gegen
 * address_database_records und listet nicht bestätigte Verzeichniseinträge.
 *
 * Die Prüfung läuft chunk-weise: Der Client ruft `?action=batch` wiederholt mit
 * offset/limit auf, damit auch große Mitgliederbestände ohne Timeout verarbeitet
 * werden. Es werden keine Adressdaten an externe Dienste geschickt.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/address_directory.php';

// ── Zugriff: Admin oder Modul 'adressdaten' ──────────────────────────────────
requireLogin();
if (!isAdmin() && !hasModule('adressdaten')) {
    if (($_GET['action'] ?? '') !== '') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Kein Zugang.']);
        exit;
    }
    setFlash('danger', 'Sie haben keinen Zugang zu diesem Bereich.');
    header('Location: index.php?action=home');
    exit;
}

const ADDRESS_BATCH_MAX = 100;

/** Nur Datensätze mit irgendeiner Adressangabe sind prüfbar. */
function adWhereHasAddress(): string {
    return "(COALESCE(street,'') <> '' OR COALESCE(city,'') <> '' OR COALESCE(zipcode,'') <> '')";
}

// ============================================================
// AJAX-Endpunkte
// ============================================================

// ── Gesamtzahl prüfbarer Adressen ────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'count') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $db  = getDb();
        $sql = "SELECT COUNT(*) FROM user WHERE " . adWhereHasAddress();
        $total = (int)$db->query($sql)->fetchColumn();
        echo json_encode(['ok' => true, 'total' => $total]);
    } catch (\Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── Einen Chunk prüfen ───────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'batch') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) {
        echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']);
        exit;
    }
    try {
        $offset = max(0, (int)($_POST['offset'] ?? 0));
        $limit  = (int)($_POST['limit'] ?? ADDRESS_BATCH_MAX);
        if ($limit < 1)                 $limit = ADDRESS_BATCH_MAX;
        if ($limit > ADDRESS_BATCH_MAX) $limit = ADDRESS_BATCH_MAX;

        $db  = getDb();
        $sql = "SELECT uid, id, email, firstname, lastname, name,
                       street, streetno, zipcode, city, country
                FROM user
                WHERE " . adWhereHasAddress() . "
                ORDER BY uid
                LIMIT :limit OFFSET :offset";
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':limit',  $limit,  PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$rows) {
            echo json_encode(['ok' => true, 'processed' => 0, 'problems' => []]);
            exit;
        }

        // Payload + parallele Metadaten aufbauen
        $payload = [];
        $meta    = [];
        foreach ($rows as $r) {
            $name = trim(($r['firstname'] ?? '') . ' ' . ($r['lastname'] ?? ''));
            if ($name === '') $name = trim((string)($r['name'] ?? ''));
            if ($name === '') { // Fallback, damit die AV nicht fälschlich 'no_name' meldet
                $email = trim((string)($r['email'] ?? ''));
                $name  = $email !== '' ? $email : ('Mitglied ' . (int)$r['uid']);
            }
            $rec = array_filter([
                '_member_uid' => (int)$r['uid'],
                '_member_id'  => (string)$r['id'],
                'name'        => $name,
                'address'     => trim((string)($r['street']   ?? '')),
                'houseNumber' => trim((string)($r['streetno'] ?? '')),
                'postCode'    => trim((string)($r['zipcode']  ?? '')),
                'city'        => trim((string)($r['city']     ?? '')),
                'regionCode'  => trim((string)($r['country']  ?? '')),
            ], static fn($v) => $v !== '');
            $payload[] = $rec;
            $meta[] = [
                'uid'    => (int)($r['uid'] ?? 0),
                'id'     => (string)($r['id'] ?? ''),
                'email'  => (string)($r['email'] ?? ''),
                'name'   => $name,
                'street' => trim(trim((string)($r['street'] ?? '')) . ' ' . trim((string)($r['streetno'] ?? ''))),
                'zip'    => (string)($r['zipcode'] ?? ''),
                'city'   => (string)($r['city'] ?? ''),
            ];
        }

        $results = array_map(static fn(array $address): array => addrDirectoryValidateIntern($db, $address), $payload);
        $problems = [];
        foreach ($meta as $i => $m) {
            $r = $results[$i];
            $status = (string)($r['status'] ?? 'ok');
            if ($status === 'ok') continue; // nur Beanstandungen

            $messages = [];
            foreach (($r['protocol'] ?? []) as $p) {
                $lvl = (string)($p['level'] ?? 'info');
                if ($lvl === 'info') continue; // info = automatisch übernommen, kein Handlungsbedarf
                $messages[] = ['level' => $lvl, 'text' => (string)($p['message'] ?? ($p['code'] ?? ''))];
            }
            $corrected = is_array($r['corrected'] ?? null) ? $r['corrected'] : [];
            $problems[] = [
                'uid'       => $m['uid'],
                'id'        => $m['id'],
                'email'     => $m['email'],
                'name'      => $m['name'],
                'street'    => $m['street'],
                'zip'       => $m['zip'],
                'city'      => $m['city'],
                'status'    => $status,
                'messages'  => $messages,
                'formatted' => (string)($corrected['formatted'] ?? ''),
            ];
        }

        echo json_encode([
            'ok'        => true,
            'processed' => count($rows),
            'problems'  => $problems,
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ============================================================
// Seite
// ============================================================
require_once __DIR__ . '/layout.php';
layoutStart('Adressprüfung', 'adressdaten', 'adressdaten');
?>

<div class="top-bar">
    <div>
        <h4 class="mb-1"><i class="bi bi-mailbox2 me-2"></i>Adressprüfung</h4>
        <div class="text-muted small">Mitglieder-Anschriften gegen die Adressdatenbank abgleichen. Nicht gefunden bedeutet nicht ungültig. Hausnummern werden nicht auf Existenz geprüft.</div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <button id="btnCheckAll" class="btn btn-primary">
                <i class="bi bi-check2-all me-1"></i>Checke alle Adressen
            </button>
            <button id="btnCancel" class="btn btn-outline-secondary d-none">
                <i class="bi bi-stop-circle me-1"></i>Abbrechen
            </button>
            <div class="form-check form-switch mb-0 ms-2">
                <input class="form-check-input" type="checkbox" id="onlyErrors">
                <label class="form-check-label small" for="onlyErrors">Nur Fehler anzeigen</label>
            </div>
            <div id="statLine" class="text-muted small ms-auto"></div>
        </div>

        <div id="progressWrap" class="mt-3 d-none">
            <div class="progress" style="height: 8px;">
                <div id="progressBar" class="progress-bar" role="progressbar" style="width: 0%"></div>
            </div>
        </div>

        <div id="errorBox" class="alert alert-danger mt-3 mb-0 d-none"></div>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-exclamation-triangle me-2"></i>Beanstandete Adressen (<span id="problemCount">0</span>)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th style="width:70px;">UID</th>
                    <th>Name</th>
                    <th>Adresse (Ist)</th>
                    <th style="width:110px;">Status</th>
                    <th>Beanstandung</th>
                    <th>Vorschlag</th>
                    <th style="width:90px;"></th>
                </tr>
            </thead>
            <tbody id="resultBody">
                <tr id="emptyRow"><td colspan="7" class="text-center text-muted py-4">Noch keine Prüfung gestartet.</td></tr>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    const CSRF  = <?= json_encode(csrfToken()) ?>;
    const LIMIT = <?= ADDRESS_BATCH_MAX ?>;
    const esc = s => { const d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; };

    const btnCheck   = document.getElementById('btnCheckAll');
    const btnCancel  = document.getElementById('btnCancel');
    const onlyErrors = document.getElementById('onlyErrors');
    const progWrap   = document.getElementById('progressWrap');
    const progBar    = document.getElementById('progressBar');
    const statLine   = document.getElementById('statLine');
    const errorBox   = document.getElementById('errorBox');
    const tbody      = document.getElementById('resultBody');
    const emptyRow   = document.getElementById('emptyRow');
    const pCount     = document.getElementById('problemCount');

    let cancelled = false;
    let problems  = 0;

    function statusBadge(st) {
        if (st === 'error')   return '<span class="badge bg-danger">Fehler</span>';
        if (st === 'warning') return '<span class="badge bg-warning text-dark">Hinweis</span>';
        return '<span class="badge bg-secondary">' + esc(st) + '</span>';
    }

    function applyFilter() {
        const only = onlyErrors.checked;
        tbody.querySelectorAll('tr[data-status]').forEach(tr => {
            tr.classList.toggle('d-none', only && tr.dataset.status !== 'error');
        });
    }
    onlyErrors.addEventListener('change', applyFilter);

    function addRow(p) {
        if (emptyRow) emptyRow.remove();
        const url = 'index.php?action=view&uid=' + encodeURIComponent(p.uid)
                  + '&id=' + encodeURIComponent(p.id || '')
                  + '&email=' + encodeURIComponent(p.email || '');
        const msgs = (p.messages || []).map(m => {
            const cls = m.level === 'error' ? 'text-danger' : 'text-warning';
            return '<div class="' + cls + '"><i class="bi bi-dot"></i>' + esc(m.text) + '</div>';
        }).join('') || '<span class="text-muted">—</span>';
        const addr = [esc(p.street || ''), esc(((p.zip || '') + ' ' + (p.city || '')).trim())]
            .filter(Boolean).join('<br>') || '<span class="text-muted">—</span>';
        const suggestion = p.formatted
            ? esc(p.formatted).replace(/\n/g, '<br>')
            : '<span class="text-muted">—</span>';

        const tr = document.createElement('tr');
        tr.dataset.status = p.status;
        tr.innerHTML =
            '<td class="text-muted">' + esc(p.uid) + '</td>' +
            '<td>' + esc(p.name || '') + (p.email ? '<div class="small text-muted">' + esc(p.email) + '</div>' : '') + '</td>' +
            '<td class="small">' + addr + '</td>' +
            '<td>' + statusBadge(p.status) + '</td>' +
            '<td class="small">' + msgs + '</td>' +
            '<td class="small">' + suggestion + '</td>' +
            '<td><a href="' + url + '" class="btn btn-sm btn-outline-primary btn-action" target="_blank">Details</a></td>';
        tbody.appendChild(tr);
        problems++;
        pCount.textContent = problems;
        applyFilter();
    }

    async function fetchJson(url, opts) {
        const r = await fetch(url, opts);
        const text = await r.text();
        try { return JSON.parse(text); }
        catch (e) { throw new Error('Unerwartete Server-Antwort: ' + text.slice(0, 200)); }
    }

    async function runCheck() {
        cancelled = false;
        problems  = 0;
        pCount.textContent = '0';
        errorBox.classList.add('d-none');
        errorBox.textContent = '';
        tbody.innerHTML = '';
        progWrap.classList.remove('d-none');
        progBar.style.width = '0%';
        btnCheck.disabled = true;
        btnCheck.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Prüfe …';
        btnCancel.classList.remove('d-none');

        try {
            const c = await fetchJson('adressdaten.php?action=count');
            if (!c.ok) throw new Error(c.error || 'Zählung fehlgeschlagen.');
            const total = c.total || 0;
            if (total === 0) { statLine.textContent = 'Keine prüfbaren Adressen gefunden.'; return; }

            let done = 0;
            for (let offset = 0; offset < total; offset += LIMIT) {
                if (cancelled) { statLine.textContent = 'Abgebrochen bei ' + done + ' / ' + total + '.'; break; }
                const body = new URLSearchParams({ csrf_token: CSRF, offset: String(offset), limit: String(LIMIT) });
                const d = await fetchJson('adressdaten.php?action=batch', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body
                });
                if (!d.ok) throw new Error(d.error || 'Batch-Fehler.');
                (d.problems || []).forEach(addRow);
                done += (d.processed || 0);
                const pct = Math.min(100, Math.round(done / total * 100));
                progBar.style.width = pct + '%';
                statLine.textContent = 'Geprüft ' + done + ' / ' + total + ' — ' + problems + ' unbestätigt';
                if ((d.processed || 0) === 0) break;
            }
            if (!cancelled) statLine.textContent = 'Fertig: ' + total + ' geprüft, ' + problems + ' unbestätigt.';
            if (problems === 0 && !cancelled) {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center text-success py-4"><i class="bi bi-check-circle me-1"></i>Keine Beanstandungen gefunden.</td></tr>';
            }
        } catch (err) {
            errorBox.textContent = String(err.message || err);
            errorBox.classList.remove('d-none');
        } finally {
            btnCheck.disabled = false;
            btnCheck.innerHTML = '<i class="bi bi-check2-all me-1"></i>Checke alle Adressen';
            btnCancel.classList.add('d-none');
        }
    }

    btnCheck.addEventListener('click', runCheck);
    btnCancel.addEventListener('click', () => { cancelled = true; });
})();
</script>

<?php layoutEnd(); ?>
