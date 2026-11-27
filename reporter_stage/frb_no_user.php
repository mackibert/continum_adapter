<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/mailer.php';
requireModule('mitglieder');

function frbNoUserDb(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST_' . $origin, 'localhost'),
        env('DB_PORT_' . $origin, '3306'),
        env('DB_NAME_' . $origin)
    );
    $pdo = new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $pdo;
}

// ── Mail-Typ-Hilfsfunktionen ──────────────────────────────────────────────────

function mailTypeFromSource(string $source): string {
    if (str_contains($source, 'Mitglied') || $source === 'mitgliedsregistrierung') return 'mitglied';
    if (str_contains($source, 'dshf'))                                              return 'dshf';
    return 'spender';
}

function mailTypeLabel(string $type): string {
    return match($type) {
        'mitglied' => 'Mitglieds-Mail',
        'dshf'     => 'DSHF-Spender-Mail',
        default    => 'Spender-Mail',
    };
}

function mailTypeRecipients(string $email, bool $debug): array {
    if ($debug) return ['dhs@objectix.de'];
    return [$email, 'dhs@objectix.de'];
}

function salutationDe2(string $v): string {
    return match($v) { 'Mr.' => 'Herr', 'Mrs.', 'Ms.' => 'Frau', default => '' };
}

// ── POST: Mail senden ─────────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_mail') {
    $isAjax = !empty($_POST['ajax']);

    $respond = static function (bool $ok, string $flashType, string $msg) use ($isAjax): never {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => $ok, 'message' => $msg]);
            exit;
        }
        setFlash($flashType, $msg);
        header('Location: frb_no_user.php');
        exit;
    };

    if (!verifyCsrf()) {
        $respond(false, 'danger', 'Ungültiger CSRF-Token.');
    }

    $tid       = trim($_POST['transaction_id'] ?? '');
    $mailType  = trim($_POST['mail_type'] ?? '');
    $debugMode = (int)($_POST['debug'] ?? 0);

    if (!$tid || !in_array($mailType, ['spender', 'mitglied', 'dshf'], true)) {
        $respond(false, 'danger', 'Ungültige Parameter für den Mail-Versand.');
    }

    try {
        $db  = frbNoUserDb();
        $row = $db->prepare("SELECT * FROM frbobject WHERE transaction_id = :tid LIMIT 1");
        $row->execute([':tid' => $tid]);
        $frb = $row->fetch();

        if (!$frb) {
            setFlash('danger', "Transaktion \"{$tid}\" nicht gefunden.");
            header('Location: frb_no_user.php');
            exit;
        }

        $label      = mailTypeLabel($mailType);
        $recipients = mailTypeRecipients($frb['email'] ?? '', $debugMode === 1);
        $subject    = match($mailType) {
            'mitglied' => 'Ihre Mitgliedschaft bei der Deutschen Herzstiftung e.V.',
            default    => 'Vielen Dank für Ihre Spende',
        };

        $anrede    = salutationDe2($frb['salutation'] ?? '');
        $amount    = number_format((float)($frb['amount'] ?? 0), 2, ',', '.');

        $lieber = match(trim($anrede)) {
            'Herr'  => 'Sehr geehrter Herr',
            'Frau'  => 'Sehr geehrte Frau',
            default => 'Sehr geehrte/r',
        };

        $intervallMap = [
            'monthly'     => 'monatliche',
            'yearly'      => 'jährliche',
            'annually'    => 'jährliche',
            'quarterly'   => 'vierteljährliche',
            'once'        => 'einmalige',
            'one-time'    => 'einmalige',
            '-'           => 'einmalige',
        ];
        $intervall = $intervallMap[strtolower(trim($frb['rhythm'] ?? ''))]
            ?? ($frb['rhythm'] !== '' ? $frb['rhythm'] : 'einmalige');

        $tplFile  = $mailType === 'mitglied'
            ? __DIR__ . '/mail_templates/mitglied.html'
            : __DIR__ . '/mail_templates/spende.html';
        $bodyHtml = file_get_contents($tplFile);
        $bodyHtml = str_replace(
            ['{{LIEBER}}',   '{{NACHNAME}}',              '{{INTERVALL}}', '{{BETRAG}}', '{{MAIL}}',              '{{PASSWORD}}'],
            [$lieber,        $frb['last_name'] ?? '',      $intervall,      $amount,      $frb['email'] ?? '',     ''],
            $bodyHtml
        );

        $mailer = new SmtpMailer();
        $failed = $mailer->sendToMany($recipients, $subject, $bodyHtml);

        foreach ($mailer->getSmtpLog() as $recipient => $dialog) {
            logMailerEntry($db, $recipient, $subject, $bodyHtml, "=== {$recipient} ===\n" . $dialog,
                'frb_no_user | ' . ($_SESSION['admin_user'] ?? 'admin'));
        }

        if (empty($failed)) {
            $toList = implode(', ', $recipients);
            $respond(true, 'success', "{$label} gesendet an: {$toList}");
        } else {
            $smtpErrors = $mailer->getErrors();
            $errDetail  = !empty($smtpErrors) ? ' – ' . implode('; ', $smtpErrors) : '';
            if (count($failed) === count($recipients)) {
                $respond(false, 'danger', "Mail-Versand fehlgeschlagen{$errDetail}");
            } else {
                $failList = implode(', ', $failed);
                $respond(false, 'warning', "{$label} teilweise gesendet. Fehlgeschlagen: {$failList}{$errDetail}");
            }
        }

    } catch (\Exception $e) {
        $respond(false, 'danger', 'Mail-Fehler: ' . $e->getMessage());
    }
}

// ── JSON-Endpoint (asynchrones Laden) ─────────────────────────────────────────

if (isset($_GET['json'])) {
    $from    = trim($_GET['from']  ?? date('Y-m-d', strtotime('-1 day')));
    $to      = trim($_GET['to']    ?? date('Y-m-d'));
    $email   = trim($_GET['email'] ?? '');
    $page    = max(0, (int)($_GET['p'] ?? 0));
    $perPage = 50;

    try {
        $db = frbNoUserDb();

        $join     = 'LEFT JOIN user u ON u.email COLLATE utf8mb4_unicode_ci = f.email COLLATE utf8mb4_unicode_ci AND u.timestamp >= f.timestamp AND u.timestamp < DATE_ADD(f.timestamp, INTERVAL 1 DAY)';
        $noMailer = 'NOT EXISTS (SELECT 1 FROM mailer m WHERE m.address COLLATE utf8mb4_unicode_ci = f.email COLLATE utf8mb4_unicode_ci AND m.timestamp >= f.timestamp AND m.timestamp < DATE_ADD(f.timestamp, INTERVAL 1 DAY))';
        $where    = ["(u.email IS NULL OR {$noMailer})"];
        $binds    = [];

        if ($from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $where[] = 'f.timestamp >= ?'; $binds[] = $from; }
        if ($to   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $where[] = 'f.timestamp <= ?'; $binds[] = $to;   }
        if ($email) { $where[] = 'f.email COLLATE utf8mb4_unicode_ci LIKE ?'; $binds[] = '%' . $email . '%'; }

        $wc = 'WHERE ' . implode(' AND ', $where);

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM frbobject f {$join} {$wc}");
        $cntStmt->execute($binds);
        $total = (int)$cntStmt->fetchColumn();

        $dataStmt = $db->prepare(
            "SELECT f.transaction_id, f.email, f.first_name, f.last_name,
                    f.amount, f.source_name, f.fb_type_id, f.mitglied, f.timestamp,
                    (SELECT COUNT(*) FROM mailer m
                     WHERE m.address COLLATE utf8mb4_unicode_ci = f.email COLLATE utf8mb4_unicode_ci
                     AND m.timestamp >= f.timestamp AND m.timestamp < DATE_ADD(f.timestamp, INTERVAL 1 DAY)) AS mailer_count,
                    (SELECT u2.uid FROM user u2
                     WHERE u2.email COLLATE utf8mb4_unicode_ci = f.email COLLATE utf8mb4_unicode_ci
                     ORDER BY u2.timestamp DESC LIMIT 1) AS user_uid,
                    (SELECT m2.timestamp FROM mailer m2
                     WHERE m2.address COLLATE utf8mb4_unicode_ci = f.email COLLATE utf8mb4_unicode_ci
                     ORDER BY m2.timestamp DESC LIMIT 1) AS last_mail_ts,
                    (SELECT m2.subject FROM mailer m2
                     WHERE m2.address COLLATE utf8mb4_unicode_ci = f.email COLLATE utf8mb4_unicode_ci
                     ORDER BY m2.timestamp DESC LIMIT 1) AS last_mail_subject,
                    (SELECT m2.smtp_response FROM mailer m2
                     WHERE m2.address COLLATE utf8mb4_unicode_ci = f.email COLLATE utf8mb4_unicode_ci
                     ORDER BY m2.timestamp DESC LIMIT 1) AS last_mail_smtp
             FROM frbobject f {$join} {$wc}
             ORDER BY f.timestamp DESC
             LIMIT ? OFFSET ?"
        );
        $dataStmt->execute([...$binds, $perPage, $page * $perPage]);
        $rows = $dataStmt->fetchAll();

        $totalPages = $total > 0 ? (int)ceil($total / $perPage) : 0;

        header('Content-Type: application/json');
        echo json_encode(['rows' => $rows, 'total' => $total, 'pages' => $totalPages, 'page' => $page]);
    } catch (PDOException $e) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

// ── GET: Filter-Parameter für initiales Rendering ────────────────────────────

$from      = trim($_GET['from']  ?? date('Y-m-d', strtotime('-1 day')));
$to        = trim($_GET['to']    ?? date('Y-m-d'));
$email     = trim($_GET['email'] ?? '');
$csrfToken = csrfToken();

layoutStart('Fundraisingbox nachbearbeiten', 'frb_no_user', 'mitglieder');
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0 fw-bold">Fundraisingbox nachbearbeiten</h5>
</div>

<div class="card mb-4">
    <div class="card-body">
        <p class="text-muted small mb-3">
            Zeigt <strong>frbobject</strong>-Einträge, für die am selben Datum
            kein <strong>user</strong>-Eintrag mit gleicher E-Mail-Adresse
            <em>und/oder</em> kein <strong>mailer</strong>-Eintrag vorhanden ist.
        </p>
        <form id="filter-form" method="GET" class="row g-2 align-items-end">
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1">Von</label>
                <input type="date" name="from" id="frb-from" class="form-control form-control-sm"
                       value="<?= e($from) ?>">
            </div>
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1">Bis</label>
                <input type="date" name="to" id="frb-to" class="form-control form-control-sm"
                       value="<?= e($to) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1">E-Mail</label>
                <input type="email" name="email" id="frb-email" class="form-control form-control-sm"
                       placeholder="optional" value="<?= e($email) ?>">
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-primary btn-sm" id="btn-load">
                    <i class="bi bi-search me-1"></i>Laden
                </button>
                <button type="button" class="btn btn-outline-secondary btn-sm ms-1" id="btn-refresh"
                        title="Zwischenspeicher leeren und neu laden">
                    <i class="bi bi-arrow-clockwise me-1"></i>Refresh
                </button>
            </div>
        </form>
        <div id="cache-info" class="text-muted small mt-2" style="display:none">
            <i class="bi bi-clock me-1"></i>Zuletzt geladen: <span id="cache-time">–</span>
        </div>
    </div>
</div>

<div id="list-loading" class="text-center py-4" style="display:none">
    <div class="spinner-border spinner-border-sm text-secondary me-2" role="status" aria-hidden="true"></div>
    <span class="text-muted small">Daten werden geladen…</span>
</div>

<div id="list-result"></div>

<!-- ── CSRF für AJAX ─────────────────────────────────────────────────────── -->
<input type="hidden" id="csrf-token" value="<?= e($csrfToken) ?>">

<!-- ── Toast-Container ───────────────────────────────────────────────────── -->
<div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index:1100">
    <div id="mailToast" class="toast align-items-center border-0" role="status" aria-live="polite" aria-atomic="true">
        <div class="d-flex">
            <div class="toast-body fw-semibold" id="mailToastBody"></div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Schließen"></button>
        </div>
    </div>
</div>

<?php layoutEnd(<<<'JS'
// ─── Cache ─────────────────────────────────────────────────────────────────────
const CACHE_TTL = 5 * 60 * 1000;

function cacheKey(from, to, email, page) {
    return `frb_nbu:${from}:${to}:${email}:${page}`;
}

function readCache(key) {
    try {
        const raw = sessionStorage.getItem(key);
        if (!raw) return null;
        const {ts, data} = JSON.parse(raw);
        if (Date.now() - ts > CACHE_TTL) { sessionStorage.removeItem(key); return null; }
        return {ts, data};
    } catch { return null; }
}

function writeCache(key, data) {
    try { sessionStorage.setItem(key, JSON.stringify({ts: Date.now(), data})); } catch {}
}

// ─── Filter ────────────────────────────────────────────────────────────────────
function getFilters() {
    return {
        from:  document.getElementById('frb-from').value,
        to:    document.getElementById('frb-to').value,
        email: document.getElementById('frb-email').value.trim(),
    };
}

function updateUrl(from, to, email, page) {
    const p = new URLSearchParams();
    p.set('from', from);
    p.set('to', to);
    if (email) p.set('email', email);
    if (page > 0) p.set('p', page);
    history.replaceState(null, '', 'frb_no_user.php?' + p.toString());
}

// ─── Laden ─────────────────────────────────────────────────────────────────────
async function loadList(page, forceRefresh) {
    page         = page         || 0;
    forceRefresh = forceRefresh || false;

    const f   = getFilters();
    const key = cacheKey(f.from, f.to, f.email, page);

    updateUrl(f.from, f.to, f.email, page);

    if (!forceRefresh) {
        const cached = readCache(key);
        if (cached) {
            renderList(cached.data);
            showCacheInfo(cached.ts);
            fetchList(f, page, key, true); // stilles Hintergrund-Update
            return;
        }
    }

    document.getElementById('list-loading').style.display = 'block';
    document.getElementById('list-result').innerHTML = '';
    await fetchList(f, page, key, false);
}

async function fetchList(f, page, key, isBackground) {
    try {
        const url = new URL('frb_no_user.php', location.href);
        url.searchParams.set('json', '1');
        url.searchParams.set('from',  f.from);
        url.searchParams.set('to',    f.to);
        if (f.email) url.searchParams.set('email', f.email);
        if (page > 0) url.searchParams.set('p', String(page));

        const resp = await fetch(url.toString());
        if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
        const data = await resp.json();
        if (data.error) throw new Error(data.error);

        writeCache(key, data);
        renderList(data);
        showCacheInfo(Date.now());
    } catch (err) {
        if (!isBackground) {
            document.getElementById('list-result').innerHTML =
                `<div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i>Fehler: ${escH(err.message)}</div>`;
        }
    } finally {
        if (!isBackground) document.getElementById('list-loading').style.display = 'none';
    }
}

function showCacheInfo(ts) {
    const diff  = Math.round((Date.now() - ts) / 1000);
    const label = diff < 10 ? 'gerade eben'
                : diff < 60 ? `vor ${diff}s`
                : `vor ${Math.round(diff / 60)} Min.`;
    document.getElementById('cache-time').textContent = label;
    document.getElementById('cache-info').style.display = 'block';
}

// ─── Render ────────────────────────────────────────────────────────────────────
function escH(str) {
    if (str == null) return '–';
    return String(str)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function attrJson(v) { return escH(JSON.stringify(v)); }

function frbMailTypeFromSource(source) {
    const s = (source || '').toLowerCase();
    if (s.includes('mitglied') || s === 'mitgliedsregistrierung') return 'mitglied';
    if (s.includes('dshf'))                                        return 'dshf';
    return 'spender';
}

function frbSmtpBadge(resp) {
    if (!resp) return '<span style="color:#bbb;font-size:11px;">–</span>';
    const errM = resp.match(/erhalten[:\s]+(\d{3})/i);
    const m    = errM || resp.match(/\b([2-5]\d{2})\b/);
    const code = m ? parseInt(m[1]) : null;
    if (!code) return '<span style="color:#bbb;font-size:11px;">–</span>';
    const ok  = code >= 200 && code < 300;
    const col = ok ? '#198754' : '#dc3545';
    const bg  = ok ? '#d1e7dd' : '#f8d7da';
    return `<span style="display:inline-block;padding:1px 6px;border-radius:8px;font-size:10px;font-weight:700;background:${bg};color:${col};">${code}</span>`;
}

function frbMailTypeLabel(type) {
    if (type === 'mitglied') return 'Mitglieds-Mail';
    if (type === 'dshf')     return 'DSHF-Spender-Mail';
    return 'Spender-Mail';
}

function renderList(data) {
    const {rows, total, pages, page} = data;
    let html = '';

    if (total > 0) {
        const label = total === 1 ? 'nachzubearbeitender Eintrag' : 'nachzubearbeitende Einträge';
        html += `<div class="d-flex align-items-center gap-3 mb-3">
            <span class="badge bg-danger fs-6 px-3 py-2">
                <i class="bi bi-exclamation-circle-fill me-1"></i>${Number(total).toLocaleString('de')} ${label}
            </span>`;
        if (pages > 1) html += `<span class="text-muted small">Seite ${page + 1} von ${pages}</span>`;
        html += '</div>';
    }

    if (!rows || rows.length === 0) {
        html += '<div class="alert alert-success"><i class="bi bi-check-circle me-2"></i>Keine nachzubearbeitenden Einträge für diesen Zeitraum gefunden.</div>';
        document.getElementById('list-result').innerHTML = html;
        return;
    }

    html += `<div class="card"><div class="table-responsive">
        <table class="table table-hover table-sm mb-0">
        <thead class="table-light"><tr>
            <th>Datum</th><th>Trans-ID</th><th>Name</th><th>E-Mail</th>
            <th class="text-end">Betrag</th><th>Quelle</th>
            <th title="fb_type_id">Typ</th>
            <th title="E-Mail in Mailer-Tabelle am selben Tag vorhanden">Mailer</th>
            <th>Letzte Mail</th>
            <th>Aktion</th>
        </tr></thead><tbody>`;

    for (const r of rows) {
        const autoType   = frbMailTypeFromSource(r.source_name || '');
        const autoLabel  = frbMailTypeLabel(autoType);
        const isMitglied = autoType === 'mitglied';
        const isDshf     = autoType === 'dshf';
        const btnClass   = isDshf ? 'btn-secondary' : 'btn-danger';
        const btnStyle   = isDshf ? 'background:#6f42c1;border-color:#6f42c1;'
                         : isMitglied ? '' : 'background:#fd7e14;border-color:#fd7e14;';

        const mailerCell = r.mailer_count > 0
            ? `<span class="badge bg-success" title="${r.mailer_count} E-Mail(s) am ${escH(r.timestamp)}"><i class="bi bi-envelope-check-fill me-1"></i>${r.mailer_count}</span>`
            : '<span class="text-muted">–</span>';

        const emailCell = r.user_uid
            ? `<a href="index.php?action=view&uid=${encodeURIComponent(r.user_uid)}" class="text-decoration-none small" title="Mitgliedsdetails öffnen">${escH(r.email)}</a>`
            : `<a href="index.php?action=search&q=${encodeURIComponent(r.email)}&field=email" class="text-decoration-none small text-muted" title="Kein Mitglied – Suche öffnen">${escH(r.email)}</a>`;

        const jTid   = attrJson(r.transaction_id);
        const jType  = attrJson(autoType);
        const jLabel = attrJson(autoLabel);
        const jMail  = attrJson(r.email);

        let dropItems = '';
        if (autoType !== 'spender')  dropItems += `<li><a class="dropdown-item" href="#" onclick="sendMailDirect(this,${jTid},'spender','Spender-Mail',${jMail});return false;"><i class="bi bi-heart-fill me-2 text-danger"></i>Spender-Mail</a></li>`;
        if (autoType !== 'mitglied') dropItems += `<li><a class="dropdown-item" href="#" onclick="sendMailDirect(this,${jTid},'mitglied','Mitglieds-Mail',${jMail});return false;"><i class="bi bi-person-check-fill me-2 text-success"></i>Mitglieds-Mail</a></li>`;
        if (autoType !== 'dshf')     dropItems += `<li><a class="dropdown-item" href="#" onclick="sendMailDirect(this,${jTid},'dshf','DSHF-Spender-Mail',${jMail});return false;"><i class="bi bi-envelope-fill me-2" style="color:#6f42c1"></i>DSHF-Spender-Mail</a></li>`;

        const lastMailCell = r.last_mail_ts
            ? `<div class="text-nowrap small">${escH(r.last_mail_ts.substring(0,10))} <span class="text-muted">${escH(r.last_mail_ts.substring(11,16))}</span> ${frbSmtpBadge(r.last_mail_smtp)}</div>
               <div class="small text-muted text-truncate" style="max-width:180px;" title="${escH(r.last_mail_subject)}">${escH(r.last_mail_subject)}</div>`
            : '<span class="text-muted small">–</span>';

        const typeCell = r.fb_type_id
            ? `<span style="background:#fee2e2;color:#991b1b;border-radius:4px;padding:.1rem .4rem;font-size:.72rem;font-weight:700;white-space:nowrap">${escH(r.fb_type_id)}</span>`
            : '<span class="text-muted small">–</span>';

        html += `<tr data-tid="${escH(r.transaction_id)}">
            <td class="text-nowrap">${escH(r.timestamp)}</td>
            <td class="font-monospace small text-muted">${escH(r.transaction_id)}</td>
            <td>${escH(r.first_name)} ${escH(r.last_name)}</td>
            <td>${emailCell}</td>
            <td class="text-end fw-semibold">${escH(r.amount)} €</td>
            <td class="small">${escH(r.source_name)}</td>
            <td class="small">${typeCell}</td>
            <td class="small">${mailerCell}</td>
            <td class="small">${lastMailCell}</td>
            <td class="text-nowrap">
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn ${btnClass} btn-sm" style="${btnStyle}"
                            onclick="sendMailDirect(this,${jTid},${jType},${jLabel},${jMail})"
                            title="${escH(autoLabel)} senden">
                        <i class="bi bi-envelope-fill me-1"></i>${escH(autoLabel)}
                    </button>
                    <button type="button"
                            class="btn ${btnClass} btn-sm dropdown-toggle dropdown-toggle-split"
                            style="${btnStyle}" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="visually-hidden">Auswahl</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">${dropItems}</ul>
                </div>
            </td>
        </tr>`;
    }

    html += '</tbody></table></div></div>';

    if (pages > 1) {
        html += '<nav class="mt-3"><ul class="pagination pagination-sm justify-content-center mb-0">';
        if (page > 0) html += `<li class="page-item"><a class="page-link" href="#" onclick="loadList(${page-1});return false;"><i class="bi bi-chevron-left"></i></a></li>`;

        const start = Math.max(0, page - 3);
        const end   = Math.min(pages - 1, page + 3);

        if (start > 0) {
            html += `<li class="page-item"><a class="page-link" href="#" onclick="loadList(0);return false;">1</a></li>`;
            if (start > 1) html += '<li class="page-item disabled"><span class="page-link">…</span></li>';
        }
        for (let i = start; i <= end; i++) {
            html += `<li class="page-item ${i === page ? 'active' : ''}"><a class="page-link" href="#" onclick="loadList(${i});return false;">${i + 1}</a></li>`;
        }
        if (end < pages - 1) {
            if (end < pages - 2) html += '<li class="page-item disabled"><span class="page-link">…</span></li>';
            html += `<li class="page-item"><a class="page-link" href="#" onclick="loadList(${pages-1});return false;">${pages}</a></li>`;
        }
        if (page < pages - 1) html += `<li class="page-item"><a class="page-link" href="#" onclick="loadList(${page+1});return false;"><i class="bi bi-chevron-right"></i></a></li>`;

        html += '</ul></nav>';
    }

    document.getElementById('list-result').innerHTML = html;
}

// ─── Events & Init ─────────────────────────────────────────────────────────────
document.getElementById('filter-form').addEventListener('submit', e => {
    e.preventDefault();
    loadList(0, false);
});

document.getElementById('btn-refresh').addEventListener('click', () => {
    loadList(0, true);
});

// Datumswechsel löst sofortiges Nachladen aus
document.getElementById('frb-from').addEventListener('change', () => loadList(0, false));
document.getElementById('frb-to').addEventListener('change',   () => loadList(0, false));

loadList(0, false);

// ─── Mail senden ───────────────────────────────────────────────────────────────
async function sendMailDirect(btn, tid, type, label, email) {
    const csrf = document.getElementById('csrf-token').value;

    const origHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sende…';

    showMailToast('secondary', `<i class="bi bi-send me-2"></i>Sende ${label} an ${email}…`, 0);

    try {
        const fd = new FormData();
        fd.append('action',         'send_mail');
        fd.append('csrf_token',     csrf);
        fd.append('transaction_id', tid);
        fd.append('mail_type',      type);
        fd.append('debug',          '0');
        fd.append('ajax',           '1');

        const resp = await fetch('frb_no_user.php', { method: 'POST', body: fd });
        const data = await resp.json();

        if (data.ok) {
            showMailToast('success', `<i class="bi bi-check-circle-fill me-2"></i>${data.message}`, 5000);
            updateMailerBadge(tid);
            btn.innerHTML = '<i class="bi bi-check-fill me-1"></i>Gesendet';
        } else {
            showMailToast('danger', `<i class="bi bi-x-circle-fill me-2"></i>${data.message}`, 7000);
            btn.disabled  = false;
            btn.innerHTML = origHtml;
        }
    } catch (err) {
        showMailToast('danger', `<i class="bi bi-x-circle-fill me-2"></i>Netzwerkfehler: ${err.message}`, 7000);
        btn.disabled  = false;
        btn.innerHTML = origHtml;
    }
}

function showMailToast(color, html, delay) {
    const el   = document.getElementById('mailToast');
    const body = document.getElementById('mailToastBody');
    el.className = `toast align-items-center text-bg-${color} border-0`;
    body.innerHTML = html;
    const t = bootstrap.Toast.getOrCreateInstance(el, { autohide: delay > 0, delay });
    t.show();
}

function updateMailerBadge(tid) {
    const row = document.querySelector(`tr[data-tid="${CSS.escape(tid)}"]`);
    if (!row) return;
    const cell = row.querySelectorAll('td')[7];
    if (!cell) return;
    const cur = parseInt(cell.querySelector('.badge')?.textContent ?? '0', 10) || 0;
    cell.innerHTML = `<span class="badge bg-success"><i class="bi bi-envelope-check-fill me-1"></i>${cur + 1}</span>`;
}
JS); ?>
