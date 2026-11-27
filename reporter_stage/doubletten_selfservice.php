<?php
require_once __DIR__ . '/config.php';
requireLogin();
requireModule('doubletten');

$action = $_GET['action'] ?? '';

// ── AJAX: User-Lookup ──────────────────────────────────────────────────────
if ($action === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    if ($q === '') { echo '[]'; exit; }
    $db   = getDb();
    $cols = 'uid, id, firstname, lastname, name, salutation, title, email,
             username, userid, street, streetno, zipcode, city, country,
             streetneu, housenumberneu, zipcodeneu, cityneu, countryneu,
             status, role, newsletter, source, protected_user, timestamp';
    if (ctype_digit($q)) {
        $stmt = $db->prepare("SELECT $cols FROM user WHERE uid = :uid OR id = :id ORDER BY uid LIMIT 20");
        $stmt->execute([':uid' => (int)$q, ':id' => $q]);
    } else {
        $stmt = $db->prepare("SELECT $cols FROM user WHERE id = :id OR email = :email ORDER BY uid LIMIT 20");
        $stmt->execute([':id' => $q, ':email' => $q]);
    }
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// ── AJAX: Hard-Delete ─────────────────────────────────────────────────────
if ($action === 'hard_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf() || !canDelete()) {
        echo json_encode(['ok' => false, 'msg' => 'Keine Berechtigung.']);
        exit;
    }
    $uid = (int)($_POST['uid'] ?? 0);
    $id  = trim($_POST['id'] ?? '');
    $ts  = trim($_POST['timestamp'] ?? '');
    if (!$uid || $id === '' || $ts === '') {
        echo json_encode(['ok' => false, 'msg' => 'Ungültige Parameter.']);
        exit;
    }
    $db  = getDb();
    $chk = $db->prepare("SELECT protected_user FROM user WHERE uid = :uid AND id = :id AND timestamp = :ts LIMIT 1");
    $chk->execute([':uid' => $uid, ':id' => $id, ':ts' => $ts]);
    $row = $chk->fetch();
    if (!$row) {
        echo json_encode(['ok' => false, 'msg' => 'Datensatz nicht gefunden.']);
        exit;
    }
    if (!empty($row['protected_user'])) {
        echo json_encode(['ok' => false, 'msg' => 'Datensatz ist geschützt.']);
        exit;
    }
    $db->prepare("DELETE FROM user WHERE uid = :uid AND id = :id AND timestamp = :ts LIMIT 1")
       ->execute([':uid' => $uid, ':id' => $id, ':ts' => $ts]);
    echo json_encode(['ok' => true]);
    exit;
}

require_once __DIR__ . '/layout.php';

// ── POST: Merge ────────────────────────────────────────────────────────────
if ($action === 'merge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    handleSsMerge();
    exit;
}

// ── Field definitions ──────────────────────────────────────────────────────
$SS_FIELDS = [
    ['key' => 'uid',            'label' => 'UID',           'ro' => true],
    ['key' => 'id',             'label' => 'Mitgliedsnr.'],
    ['key' => 'firstname',      'label' => 'Vorname'],
    ['key' => 'lastname',       'label' => 'Nachname'],
    ['key' => 'name',           'label' => 'Name'],
    ['key' => 'salutation',     'label' => 'Anrede'],
    ['key' => 'title',          'label' => 'Titel'],
    ['key' => 'email',          'label' => 'E-Mail'],
    ['key' => 'username',       'label' => 'Benutzername'],
    ['key' => 'userid',         'label' => 'User-ID'],
    ['key' => 'street',         'label' => 'Straße'],
    ['key' => 'streetno',       'label' => 'Hausnr.'],
    ['key' => 'zipcode',        'label' => 'PLZ'],
    ['key' => 'city',           'label' => 'Stadt'],
    ['key' => 'country',        'label' => 'Land'],
    ['key' => 'streetneu',      'label' => 'Straße (neu)'],
    ['key' => 'housenumberneu', 'label' => 'Hausnr. (neu)'],
    ['key' => 'zipcodeneu',     'label' => 'PLZ (neu)'],
    ['key' => 'cityneu',        'label' => 'Stadt (neu)'],
    ['key' => 'countryneu',     'label' => 'Land (neu)'],
    ['key' => 'status',         'label' => 'Status'],
    ['key' => 'role',           'label' => 'Rolle'],
    ['key' => 'newsletter',     'label' => 'Newsletter'],
    ['key' => 'source',         'label' => 'Quelle'],
    ['key' => 'protected_user', 'label' => 'Geschützt'],
    ['key' => 'timestamp',      'label' => 'Angelegt',      'ro' => true],
];

renderSsPage($SS_FIELDS);

// ════════════════════════════════════════════════════════════════════════════
// MERGE HANDLER
// ════════════════════════════════════════════════════════════════════════════
function handleSsMerge(): void
{
    if (!verifyCsrf() || !canDelete()) {
        setFlash('danger', 'Keine Berechtigung oder ungültiges CSRF-Token.');
        header('Location: doubletten_selfservice.php');
        exit;
    }
    $sourceUids = array_values(array_unique(
        array_filter(array_map('intval', (array)($_POST['source_uids'] ?? [])), fn($u) => $u > 0)
    ));
    if (count($sourceUids) < 2) {
        setFlash('warning', 'Mindestens 2 verschiedene Datensätze erforderlich.');
        header('Location: doubletten_selfservice.php');
        exit;
    }

    $sys    = ['uid', 'timestamp', 'password', 'access_token', 'onetimetoken', 'history'];
    $fields = (array)($_POST['fields'] ?? []);
    $insert = [];
    foreach ($fields as $col => $val) {
        if (!in_array($col, $sys, true) && preg_match('/^\w+$/', $col)) {
            $insert[$col] = ($val === '') ? null : $val;
        }
    }
    if (empty($insert['email'])) {
        setFlash('danger', 'E-Mail ist ein Pflichtfeld.');
        header('Location: doubletten_selfservice.php');
        exit;
    }

    $db  = getDb();
    $ph  = implode(',', array_fill(0, count($sourceUids), '?'));
    $chk = $db->prepare("SELECT uid, protected_user FROM user WHERE uid IN ($ph)");
    $chk->execute(array_values($sourceUids));
    foreach ($chk->fetchAll() as $r) {
        if (!empty($r['protected_user'])) {
            setFlash('danger', "UID #{$r['uid']} ist geschützt und kann nicht zusammengeführt werden.");
            header('Location: doubletten_selfservice.php');
            exit;
        }
    }

    $cols    = array_keys($insert);
    $phCols  = implode(', ', $cols);
    $phVals  = implode(', ', array_map(fn($c) => ':' . $c, $cols));
    $params  = [];
    foreach ($insert as $c => $v) { $params[':' . $c] = $v; }
    $db->prepare("INSERT INTO user ($phCols) VALUES ($phVals)")->execute($params);
    $newUid = (int)$db->lastInsertId();

    $del = $db->prepare("DELETE FROM user WHERE uid = :uid");
    foreach ($sourceUids as $uid) { $del->execute([':uid' => $uid]); }

    setFlash('success', count($sourceUids) . ' Datensätze zusammengeführt — neuer Datensatz UID #' . $newUid . '.');
    header('Location: index.php?action=view&uid=' . $newUid);
    exit;
}

// ════════════════════════════════════════════════════════════════════════════
// RENDER
// ════════════════════════════════════════════════════════════════════════════
function renderSsPage(array $fields): void
{
    layoutStart('Self-Service Merge', 'doubletten_selfservice', 'doubletten');
    $fieldsJson = json_encode($fields, JSON_UNESCAPED_UNICODE);
    $csrf       = e(csrfToken());
    ?>
    <style>
        .ss-wrap { overflow-x: auto; padding-bottom: 80px; }
        #ss-tbl  { border-collapse: separate; border-spacing: 0; table-layout: fixed; }
        #ss-tbl th, #ss-tbl td { padding: .3rem .55rem; white-space: nowrap; font-size: .8rem; }

        /* Sticky label column */
        .ss-lbl { width: 128px; min-width: 128px; position: sticky; left: 0; z-index: 6;
                  background: #f1f3f5; font-weight: 600; color: #495057;
                  border-right: 2px solid #dee2e6; vertical-align: middle; }
        #ss-tbl thead .ss-lbl { z-index: 7; }
        #ss-tbl tbody tr:nth-child(even) .ss-lbl { background: #e9ecef; }

        /* Data columns */
        .ss-dcol { width: 200px; min-width: 200px; }

        /* Header: input + button */
        .ss-hdr  { vertical-align: top; padding: .4rem .5rem !important; background: #fff; border-bottom: 2px solid #dee2e6; }
        .ss-inp  { width: 100%; font-size: .78rem; padding: .22rem .4rem; border: 1px solid #ced4da; border-radius: 5px; }
        .ss-lbtn { width: 100%; margin-top: .22rem; font-size: .74rem; padding: .18rem 0; }
        .ss-uid-badge { font-size: .68rem; background: #e9ecef; border-radius: 4px;
                        padding: .1rem .35rem; font-family: monospace; display: block;
                        margin-top: .2rem; color: #495057; text-align: center; }

        /* Cells */
        .ss-cell { vertical-align: middle; border-bottom: 1px solid #f0f0f0; cursor: pointer;
                   transition: background .1s; }
        .ss-cell:hover:not(.ss-ro):not(.ss-void) { background: rgba(13,110,253,.08); }
        .ss-cell.ss-selected { background: rgba(13,110,253,.15) !important;
                                border-left: 3px solid #0d6efd; font-weight: 600; }
        .ss-cell.ss-void     { color: #ced4da; cursor: default; font-style: italic; }
        .ss-cell.ss-ro       { cursor: default; background: #f8f9fa; color: #6c757d; }

        /* Add column button */
        .ss-addcol { width: 40px; min-width: 40px; text-align: center; vertical-align: middle; }

        /* Merge bar */
        #ss-bar { position: fixed; bottom: 0; left: 0; right: 0; z-index: 1050;
                  background: #1a1d21; color: #fff; padding: .6rem 1.4rem;
                  display: none; align-items: center; gap: 1rem;
                  box-shadow: 0 -3px 12px rgba(0,0,0,.3); }
    </style>

    <div class="d-flex align-items-center gap-3 mb-3">
        <h5 class="mb-0 fw-bold">
            <i class="bi bi-layout-three-columns me-2 text-primary"></i>Self-Service Merge
        </h5>
        <span class="text-muted small">Datensätze vergleichen · Werte auswählen · Zusammenführen</span>
    </div>
    <div class="alert alert-info py-2 small mb-3">
        <i class="bi bi-info-circle me-1"></i>
        ID oder UID in das Eingabefeld einer Spalte eintragen und <strong>Aufrufen</strong> drücken.
        Gibt es mehrere Treffer, werden sie in die folgenden Spalten eingetragen.
        Blaue Zellen werden in den zusammengeführten Datensatz übernommen.
    </div>

    <div class="ss-wrap">
        <table id="ss-tbl" class="table table-bordered mb-0">
            <thead id="ss-head"></thead>
            <tbody id="ss-body"></tbody>
        </table>
    </div>

    <!-- Merge bar -->
    <div id="ss-bar">
        <i class="bi bi-arrow-left-right"></i>
        <span id="ss-bar-info" class="small fw-semibold"></span>
        <button class="btn btn-success btn-sm ms-auto px-4" onclick="ssMerge()">
            <i class="bi bi-check2-circle me-1"></i>Zusammenführen
        </button>
    </div>

    <!-- Merge confirm modal -->
    <div class="modal fade" id="ssMergeModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title text-primary"><i class="bi bi-arrow-left-right me-2"></i>Zusammenführen bestätigen</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-2 text-danger small"><i class="bi bi-exclamation-triangle me-1"></i>Die Quell-Datensätze werden <strong>unwiderruflich gelöscht</strong>. Ein neuer Datensatz entsteht ohne Passwort.</p>
                    <div id="ss-modal-uids" class="mb-3 small"></div>
                    <div class="table-responsive" style="max-height:380px;overflow-y:auto;">
                        <table class="table table-sm table-bordered" id="ss-modal-preview" style="font-size:.78rem;"></table>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="doubletten_selfservice.php?action=merge" id="ss-merge-form" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <div id="ss-merge-inputs"></div>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check2-circle me-1"></i>Jetzt zusammenführen
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script>
    const FIELDS = <?= $fieldsJson ?>;
    const CSRF   = '<?= $csrf ?>';

    // ── State ────────────────────────────────────────────────────────────────
    let numSlots = 3;
    const slotData = {};   // slotIdx → user object (or undefined)
    const sel = {};        // fieldKey → slotIdx (or null = nothing selected)
    FIELDS.forEach(f => { sel[f.key] = null; });

    // ── Init ─────────────────────────────────────────────────────────────────
    buildTable();

    // ── Build ────────────────────────────────────────────────────────────────
    function buildTable() {
        buildHead();
        buildBody();
    }

    function buildHead() {
        const head = document.getElementById('ss-head');
        let row = '<tr>';
        row += '<th class="ss-lbl ss-hdr">Attribut</th>';
        for (let i = 0; i < numSlots; i++) row += headerCell(i);
        row += '<th class="ss-addcol ss-hdr"><button class="btn btn-outline-secondary btn-sm px-2" onclick="ssAddCol()" title="+"><i class="bi bi-plus-lg"></i></button></th>';
        row += '</tr>';
        head.innerHTML = row;
    }

    function headerCell(i) {
        return `<th class="ss-hdr ss-dcol" id="hdr-${i}">
            <input class="ss-inp" id="inp-${i}" placeholder="ID oder UID"
                   onkeydown="if(event.key==='Enter')ssLoad(${i})">
            <button class="btn btn-outline-primary ss-lbtn" id="btn-${i}" onclick="ssLoad(${i})">
                <i class="bi bi-search me-1"></i>Aufrufen
            </button>
            <span class="ss-uid-badge" id="uid-badge-${i}" style="display:none;"></span>
        </th>`;
    }

    function buildBody() {
        const body = document.getElementById('ss-body');
        body.innerHTML = FIELDS.map(f => `
            <tr data-field="${f.key}">
                <td class="ss-lbl">${esc(f.label)}</td>
                ${Array.from({length: numSlots}, (_, i) => dataTd(f, i)).join('')}
                <td class="ss-addcol"></td>
            </tr>`).join('');
    }

    function dataTd(f, i) {
        const user  = slotData[i];
        const hasData = user !== undefined;
        const val   = hasData ? (user[f.key] ?? null) : undefined;
        const isSel = sel[f.key] === i;
        const isRo  = !!f.ro;

        let cls = 'ss-cell';
        if (isRo)    cls += ' ss-ro';
        if (!hasData) cls += ' ss-void';
        if (isSel)   cls += ' ss-selected';

        const click = (!isRo && hasData) ? ` onclick="ssSel('${f.key}',${i})"` : '';
        let text    = !hasData ? '—'
                    : val === null ? '<em class="text-muted">null</em>'
                    : val === ''   ? '<em class="text-muted">leer</em>'
                    : esc(String(val));
        if (f.key === 'timestamp' && hasData) {
            text += ` <button class="btn btn-danger btn-sm py-0 px-1 ms-1" style="font-size:.7rem"
                              title="Hart löschen" onclick="event.stopPropagation();ssHardDelete(${i})">
                          <i class="bi bi-trash"></i>
                      </button>`;
        }

        return `<td class="${cls}" id="td-${f.key}-${i}"${click}>${text}</td>`;
    }

    // ── Load ─────────────────────────────────────────────────────────────────
    async function ssLoad(startSlot) {
        const inp = document.getElementById(`inp-${startSlot}`);
        const q   = inp?.value.trim();
        if (!q) return;

        const btn = document.getElementById(`btn-${startSlot}`);
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

        try {
            const res   = await fetch(`doubletten_selfservice.php?action=lookup&q=${encodeURIComponent(q)}`);
            const users = await res.json();
            if (!users.length) { alert('Kein Datensatz gefunden für: ' + q); return; }

            const wasEmpty = !Object.values(slotData).some(Boolean);

            users.forEach((user, offset) => {
                const slot = startSlot + offset;
                while (slot >= numSlots) ssAddCol();
                slotData[slot] = user;
                // Show UID badge in header
                const badge = document.getElementById(`uid-badge-${slot}`);
                if (badge) { badge.textContent = 'UID #' + user.uid; badge.style.display = 'block'; }
                // Set input to searched value
                const i2 = document.getElementById(`inp-${slot}`);
                if (i2 && offset > 0) i2.value = q;
            });

            // Auto-select all cells of first slot if nothing was loaded before
            if (wasEmpty) {
                FIELDS.forEach(f => { if (!f.ro) sel[f.key] = startSlot; });
            }

            refreshAll();
            updateBar();
        } catch (err) {
            alert('Fehler: ' + err.message);
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-search me-1"></i>Aufrufen';
        }
    }

    // ── Select ───────────────────────────────────────────────────────────────
    function ssSel(fieldKey, slotIdx) {
        if (!slotData[slotIdx]) return;
        const f = FIELDS.find(f => f.key === fieldKey);
        if (!f || f.ro) return;
        sel[fieldKey] = slotIdx;
        // Update only this row
        for (let i = 0; i < numSlots; i++) {
            const td = document.getElementById(`td-${fieldKey}-${i}`);
            if (td) td.classList.toggle('ss-selected', i === slotIdx);
        }
        updateBar();
    }

    // ── Add Column ───────────────────────────────────────────────────────────
    function ssAddCol() {
        const newIdx = numSlots++;

        // Add header cell
        const headRow = document.querySelector('#ss-head tr');
        const addTh   = headRow.querySelector('.ss-addcol');
        const th = document.createElement('th');
        th.className = 'ss-hdr ss-dcol';
        th.id = `hdr-${newIdx}`;
        th.innerHTML = `
            <input class="ss-inp" id="inp-${newIdx}" placeholder="ID oder UID"
                   onkeydown="if(event.key==='Enter')ssLoad(${newIdx})">
            <button class="btn btn-outline-primary ss-lbtn" id="btn-${newIdx}" onclick="ssLoad(${newIdx})">
                <i class="bi bi-search me-1"></i>Aufrufen
            </button>
            <span class="ss-uid-badge" id="uid-badge-${newIdx}" style="display:none;"></span>`;
        headRow.insertBefore(th, addTh);

        // Add body cells
        document.querySelectorAll('#ss-body tr').forEach(row => {
            const fkey = row.dataset.field;
            const f    = FIELDS.find(f => f.key === fkey);
            const addTd = row.querySelector('.ss-addcol');
            const td   = document.createElement('td');
            td.id        = `td-${fkey}-${newIdx}`;
            td.className = 'ss-cell ss-void' + (f?.ro ? ' ss-ro' : '');
            td.innerHTML = '—';
            row.insertBefore(td, addTd);
        });
    }

    // ── Refresh all cells ────────────────────────────────────────────────────
    function shouldShowRow(f) {
        if (f.key === 'uid' || f.key === 'id' || f.key === 'timestamp') return true;
        const loaded = [];
        for (let i = 0; i < numSlots; i++) {
            if (slotData[i] !== undefined) loaded.push(i);
        }
        if (loaded.length < 2) return true;
        const vals = loaded.map(i => slotData[i][f.key] ?? null);
        return vals.some(v => String(v ?? '') !== String(vals[0] ?? ''));
    }

    function refreshAll() {
        FIELDS.forEach(f => {
            const row = document.querySelector(`#ss-body tr[data-field="${f.key}"]`);
            if (row) row.style.display = shouldShowRow(f) ? '' : 'none';

            for (let i = 0; i < numSlots; i++) {
                const td   = document.getElementById(`td-${f.key}-${i}`);
                if (!td) continue;
                const user = slotData[i];
                const has  = user !== undefined;
                const val  = has ? (user[f.key] ?? null) : undefined;
                const isSel = sel[f.key] === i;
                const isRo  = !!f.ro;

                td.className = 'ss-cell' + (isRo ? ' ss-ro' : '') + (!has ? ' ss-void' : '') + (isSel ? ' ss-selected' : '');
                td.innerHTML = !has ? '—'
                             : val === null ? '<em class="text-muted">null</em>'
                             : val === ''   ? '<em class="text-muted">leer</em>'
                             : esc(String(val));
                if (f.key === 'timestamp' && has) {
                    const btn = document.createElement('button');
                    btn.className   = 'btn btn-danger btn-sm py-0 px-1 ms-1';
                    btn.style.fontSize = '.7rem';
                    btn.title       = 'Hart löschen';
                    btn.innerHTML   = '<i class="bi bi-trash"></i>';
                    btn.onclick     = (e) => { e.stopPropagation(); ssHardDelete(i); };
                    td.appendChild(btn);
                }
                td.onclick = (!isRo && has) ? () => ssSel(f.key, i) : null;
            }
        });
    }

    // ── Merge bar ────────────────────────────────────────────────────────────
    function updateBar() {
        const loaded = Object.keys(slotData).filter(i => slotData[i]).length;
        const bar    = document.getElementById('ss-bar');
        document.getElementById('ss-bar-info').textContent =
            loaded + ' Datensätze geladen — alle Quell-Datensätze werden nach dem Merge gelöscht';
        bar.style.display = loaded >= 2 ? 'flex' : 'none';
    }

    // ── Merge ────────────────────────────────────────────────────────────────
    function ssMerge() {
        const loadedSlots = Object.keys(slotData).filter(i => slotData[i]).map(Number);
        if (loadedSlots.length < 2) { alert('Mindestens 2 geladene Datensätze erforderlich.'); return; }

        const uids = [...new Set(loadedSlots.map(i => slotData[i].uid).filter(Boolean))];

        // Build hidden form inputs
        const inp = document.getElementById('ss-merge-inputs');
        inp.innerHTML = '';
        uids.forEach(uid => addHidden(inp, 'source_uids[]', uid));
        FIELDS.forEach(f => {
            if (f.ro) return;
            const slot = sel[f.key];
            if (slot !== null && slotData[slot] !== undefined) {
                addHidden(inp, `fields[${f.key}]`, slotData[slot][f.key] ?? '');
            }
        });

        // UIDs info
        document.getElementById('ss-modal-uids').innerHTML =
            '<strong>Wird gelöscht:</strong> ' + uids.map(u => `<code>UID #${u}</code>`).join(' · ');

        // Preview table of selected values
        const preview = document.getElementById('ss-modal-preview');
        preview.innerHTML = '<thead><tr><th>Feld</th><th>Wert</th></tr></thead><tbody>' +
            FIELDS.filter(f => !f.ro && sel[f.key] !== null).map(f => {
                const v = slotData[sel[f.key]]?.[f.key] ?? '';
                return `<tr><td class="text-muted">${esc(f.label)}</td><td>${v !== '' ? esc(String(v)) : '<em class="text-muted">leer</em>'}</td></tr>`;
            }).join('') + '</tbody>';

        new bootstrap.Modal(document.getElementById('ssMergeModal')).show();
    }

    // ── Hard Delete ──────────────────────────────────────────────────────────
    async function ssHardDelete(slotIdx) {
        const user = slotData[slotIdx];
        if (!user) return;
        if (!confirm(`UID #${user.uid} (ID: ${user.id ?? '–'}) wirklich unwiderruflich löschen?\n\nDieser Vorgang kann nicht rückgängig gemacht werden.`)) return;

        const fd = new FormData();
        fd.append('csrf_token', CSRF);
        fd.append('uid',        user.uid        ?? '');
        fd.append('id',         user.id         ?? '');
        fd.append('timestamp',  user.timestamp  ?? '');

        try {
            const res  = await fetch('doubletten_selfservice.php?action=hard_delete', { method: 'POST', body: fd });
            const data = await res.json();
            if (data.ok) {
                delete slotData[slotIdx];
                FIELDS.forEach(f => { if (sel[f.key] === slotIdx) sel[f.key] = null; });
                const badge = document.getElementById(`uid-badge-${slotIdx}`);
                if (badge) badge.style.display = 'none';
                const inp = document.getElementById(`inp-${slotIdx}`);
                if (inp) inp.value = '';
                refreshAll();
                updateBar();
            } else {
                alert('Fehler: ' + (data.msg || 'Unbekannter Fehler'));
            }
        } catch (err) {
            alert('Fehler: ' + err.message);
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────
    function addHidden(parent, name, value) {
        const el = document.createElement('input');
        el.type  = 'hidden';
        el.name  = name;
        el.value = value ?? '';
        parent.appendChild(el);
    }

    function esc(str) {
        const d = document.createElement('span');
        d.textContent = str;
        return d.innerHTML;
    }
    </script>
    <?php
    layoutEnd();
}
