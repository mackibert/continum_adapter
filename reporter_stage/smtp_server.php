<?php
/**
 * smtp_server.php — Verwaltung beliebig vieler SMTP-Server-Zugangsdaten inkl.
 * Testversand (Testmail an test@objectix.de) und Export als .smtp_env.
 *
 * Speicherung: data/smtp_servers.json. Der Button „Konfiguriere SMTP-Server"
 * schreibt .smtp_env mit je einem Block pro Server:
 *   {SMTP-Name}_HOST / _PORT / _SECURE / _USER / _PASS / _FROM / _FROM_NAME
 *
 * Der Test nutzt SmtpMailer mit Config-Override (siehe mailer.php) — dieselbe
 * robuste Sendelogik wie im Produktivversand, nur mit den Server-Zugangsdaten.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';

requireModule('mailer');

const SMTP_SERVERS_FILE = __DIR__ . '/data/smtp_servers.json';
const SMTP_ENV_FILE     = __DIR__ . '/.smtp_env';
const SMTP_TEST_TO      = 'test@objectix.de';

// ── Persistenz ────────────────────────────────────────────────────────────────

function smtpLoadServers(): array
{
    if (!is_readable(SMTP_SERVERS_FILE)) return [];
    $j = json_decode((string)@file_get_contents(SMTP_SERVERS_FILE), true);
    return is_array($j) ? array_values(array_filter($j, 'is_array')) : [];
}

function smtpSaveServers(array $servers): bool
{
    $dir = dirname(SMTP_SERVERS_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return (bool)@file_put_contents(
        SMTP_SERVERS_FILE,
        json_encode(array_values($servers), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

/** Name → gültiger ENV-Schlüssel-Präfix (Großbuchstaben, A–Z0–9, Unterstrich). */
function smtpEnvKey(string $name): string
{
    $k = strtoupper(trim($name));
    $k = preg_replace('/[^A-Z0-9]+/', '_', $k) ?? '';
    return trim($k, '_');
}

function smtpFindServer(array $servers, string $id): ?array
{
    foreach ($servers as $s) if ((string)($s['id'] ?? '') === $id) return $s;
    return null;
}

/** Schreibt .smtp_env aus allen Servern. @return array{ok:bool,count:int,path:string,error?:string} */
function smtpWriteEnv(array $servers): array
{
    $lines = [
        '# .smtp_env — generiert am ' . date('Y-m-d H:i:s'),
        '# Pro SMTP-Server ein Block. Präfix = Name (Großbuchstaben).',
        '',
    ];
    $count = 0;
    foreach ($servers as $s) {
        $p = smtpEnvKey((string)($s['name'] ?? ''));
        if ($p === '') continue;
        $lines[] = $p . '_HOST=' . (string)($s['host'] ?? '');
        $lines[] = $p . '_PORT=' . (string)($s['port'] ?? '');
        $lines[] = $p . '_SECURE=' . (string)($s['secure'] ?? '');
        $lines[] = $p . '_USER=' . (string)($s['user'] ?? '');
        $lines[] = $p . '_PASS=' . (string)($s['pass'] ?? '');
        $lines[] = $p . '_FROM=' . (string)($s['from'] ?? '');
        $lines[] = $p . '_FROM_NAME=' . (string)($s['from_name'] ?? '');
        $lines[] = '';
        $count++;
    }
    $ok = @file_put_contents(SMTP_ENV_FILE, implode("\n", $lines)) !== false;
    return ['ok' => $ok, 'count' => $count, 'path' => SMTP_ENV_FILE, 'error' => $ok ? '' : 'Datei nicht schreibbar (Rechte prüfen).'];
}

// ── AJAX: Testmail über einen Server senden ──────────────────────────────────
if (($_GET['action'] ?? '') === 'test') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!verifyCsrf()) throw new RuntimeException('Ungültiges CSRF-Token — bitte Seite neu laden.');
        $srv = smtpFindServer(smtpLoadServers(), (string)($_POST['id'] ?? ''));
        if ($srv === null) throw new RuntimeException('Server nicht gefunden.');
        $to = trim((string)($_POST['to'] ?? '')) ?: SMTP_TEST_TO;
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Ungültige Zieladresse.');

        $mailer = new SmtpMailer([
            'host' => $srv['host'] ?? '', 'port' => $srv['port'] ?? '', 'secure' => $srv['secure'] ?? '',
            'user' => $srv['user'] ?? '', 'pass' => $srv['pass'] ?? '',
            'from' => $srv['from'] ?? '', 'from_name' => $srv['from_name'] ?? '',
        ]);
        $name    = (string)($srv['name'] ?? '');
        $subject = 'SMTP-Test: ' . $name . ' — ' . date('d.m.Y H:i:s');
        $html    = '<html><body style="font-family:Arial,sans-serif">'
                 . '<h3>SMTP-Testmail</h3>'
                 . '<p>Diese Testmail wurde über den Server <strong>' . e($name) . '</strong> versendet.</p>'
                 . '<table style="border-collapse:collapse;font-size:14px">'
                 . '<tr><td style="color:#666;padding:2px 10px 2px 0">Host</td><td>' . e((string)($srv['host'] ?? '')) . ':' . e((string)($srv['port'] ?? '')) . '</td></tr>'
                 . '<tr><td style="color:#666;padding:2px 10px 2px 0">Secure</td><td>' . e((string)($srv['secure'] ?? '')) . '</td></tr>'
                 . '<tr><td style="color:#666;padding:2px 10px 2px 0">From</td><td>' . e((string)($srv['from'] ?? '')) . '</td></tr>'
                 . '<tr><td style="color:#666;padding:2px 10px 2px 0">Zeitpunkt</td><td>' . date('d.m.Y H:i:s') . '</td></tr>'
                 . '</table></body></html>';

        $ok = $mailer->send($to, $subject, $html);
        echo json_encode([
            'ok'     => $ok,
            'to'     => $to,
            'errors' => $mailer->getErrors(),
            'log'    => $mailer->getSmtpLogText(),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"ok":false,"errors":["encode"]}';
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'errors' => [$e->getMessage()]], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ── POST: Server speichern / löschen / .smtp_env schreiben ───────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiges CSRF-Token — bitte erneut versuchen.');
        header('Location: smtp_server.php');
        exit;
    }

    $servers = smtpLoadServers();

    if ($action === 'save') {
        $name = trim((string)($_POST['name'] ?? ''));
        $id   = smtpEnvKey($name);
        if ($id === '') {
            setFlash('danger', 'Name fehlt oder enthält keine gültigen Zeichen (A–Z, 0–9).');
            header('Location: smtp_server.php'); exit;
        }
        $origId = (string)($_POST['orig_id'] ?? '');
        // Passwort beim Bearbeiten leer lassen → bestehendes behalten
        $pass = (string)($_POST['pass'] ?? '');
        if ($pass === '' && $origId !== '') {
            $old = smtpFindServer($servers, $origId);
            if ($old) $pass = (string)($old['pass'] ?? '');
        }
        $entry = [
            'id'        => $id,
            'name'      => $name,
            'host'      => trim((string)($_POST['host'] ?? '')),
            'port'      => (int)($_POST['port'] ?? 587),
            'secure'    => in_array($_POST['secure'] ?? '', ['tls', 'ssl', 'none'], true) ? $_POST['secure'] : 'tls',
            'user'      => trim((string)($_POST['user'] ?? '')),
            'pass'      => $pass,
            'from'      => trim((string)($_POST['from'] ?? '')),
            'from_name' => trim((string)($_POST['from_name'] ?? '')),
        ];
        // Alten Eintrag (auch bei Umbenennung) entfernen, neuen anhängen
        $servers = array_values(array_filter($servers, fn($s) => (string)($s['id'] ?? '') !== $id && (string)($s['id'] ?? '') !== $origId));
        $servers[] = $entry;
        $saved = smtpSaveServers($servers);
        setFlash($saved ? 'success' : 'danger', $saved ? 'Server „' . $name . '" gespeichert.' : 'Speichern fehlgeschlagen.');
        header('Location: smtp_server.php'); exit;
    }

    if ($action === 'delete') {
        $id = (string)($_POST['id'] ?? '');
        $servers = array_values(array_filter($servers, fn($s) => (string)($s['id'] ?? '') !== $id));
        smtpSaveServers($servers);
        setFlash('success', 'Server gelöscht.');
        header('Location: smtp_server.php'); exit;
    }

    if ($action === 'write_env') {
        $res = smtpWriteEnv($servers);
        setFlash($res['ok'] ? 'success' : 'danger',
            $res['ok'] ? ('.smtp_env geschrieben — ' . $res['count'] . ' Server-Block(s) in ' . e($res['path']) . '.')
                       : ('.smtp_env konnte nicht geschrieben werden: ' . e($res['error'])));
        header('Location: smtp_server.php'); exit;
    }
}

// ── Ansicht ──────────────────────────────────────────────────────────────────
$servers  = smtpLoadServers();
$editId   = (string)($_GET['edit'] ?? '');
$edit     = $editId !== '' ? smtpFindServer($servers, $editId) : null;
$csrf     = csrfToken();
$envMtime = is_file(SMTP_ENV_FILE) ? date('d.m.Y H:i:s', (int)@filemtime(SMTP_ENV_FILE)) : null;

layoutStart('SMTP-Server', 'smtp_server', 'mitglieder');
?>
<div class="d-flex align-items-center gap-3 mb-3 flex-wrap">
    <h5 class="mb-0 fw-bold"><i class="bi bi-hdd-network me-2 text-primary"></i>SMTP-Server verwalten &amp; testen</h5>
    <span class="badge bg-secondary bg-opacity-10 text-secondary"><?= count($servers) ?> Server</span>
    <form method="post" action="smtp_server.php" class="ms-auto m-0"
          onsubmit="return confirm('.smtp_env jetzt aus allen Servern schreiben (überschreibt die Datei)?');">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="write_env">
        <button class="btn btn-success btn-sm" type="submit"><i class="bi bi-gear-fill me-1"></i>Konfiguriere SMTP-Server</button>
    </form>
</div>

<div class="alert alert-light border small d-flex gap-2 align-items-start mb-3">
    <i class="bi bi-info-circle text-primary mt-1"></i>
    <div>
        Testmails gehen an <code><?= e(SMTP_TEST_TO) ?></code>. „Konfiguriere SMTP-Server" schreibt
        <code>.smtp_env</code> mit je einem Block <code>{NAME}_HOST/_PORT/_SECURE/_USER/_PASS/_FROM/_FROM_NAME</code>.
        <?php if ($envMtime): ?><span class="text-muted">Zuletzt geschrieben: <?= e($envMtime) ?>.</span><?php endif; ?>
    </div>
</div>

<div class="row g-3">
    <!-- Formular -->
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header bg-white fw-semibold">
                <i class="bi bi-<?= $edit ? 'pencil' : 'plus-lg' ?> me-1"></i><?= $edit ? 'Server bearbeiten' : 'Server hinzufügen' ?>
            </div>
            <div class="card-body">
                <form method="post" action="smtp_server.php" class="row g-2">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="orig_id" value="<?= e((string)($edit['id'] ?? '')) ?>">

                    <div class="col-12">
                        <label class="form-label small mb-1">Name <span class="text-muted">(→ ENV-Präfix)</span></label>
                        <input type="text" name="name" class="form-control form-control-sm" required
                               value="<?= e((string)($edit['name'] ?? '')) ?>" placeholder="z. B. MAILOUT" id="smtpName">
                        <div class="form-text">Präfix in .smtp_env: <code id="smtpPrefix">—</code></div>
                    </div>
                    <div class="col-8">
                        <label class="form-label small mb-1">Host</label>
                        <input type="text" name="host" class="form-control form-control-sm" required value="<?= e((string)($edit['host'] ?? '')) ?>">
                    </div>
                    <div class="col-4">
                        <label class="form-label small mb-1">Port</label>
                        <input type="number" name="port" class="form-control form-control-sm" value="<?= e((string)($edit['port'] ?? '587')) ?>">
                    </div>
                    <div class="col-4">
                        <label class="form-label small mb-1">Secure</label>
                        <select name="secure" class="form-select form-select-sm">
                            <?php foreach (['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL', 'none' => 'Keine'] as $v => $lbl): ?>
                            <option value="<?= $v ?>" <?= ($edit['secure'] ?? 'tls') === $v ? 'selected' : '' ?>><?= e($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-8">
                        <label class="form-label small mb-1">Username</label>
                        <input type="text" name="user" class="form-control form-control-sm" autocomplete="off" value="<?= e((string)($edit['user'] ?? '')) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label small mb-1">Passwort <?php if ($edit): ?><span class="text-muted">(leer = unverändert)</span><?php endif; ?></label>
                        <input type="password" name="pass" class="form-control form-control-sm" autocomplete="new-password" placeholder="<?= $edit ? '••••••••' : '' ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-1">From (Absender)</label>
                        <input type="email" name="from" class="form-control form-control-sm" value="<?= e((string)($edit['from'] ?? '')) ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small mb-1">From-Name</label>
                        <input type="text" name="from_name" class="form-control form-control-sm" value="<?= e((string)($edit['from_name'] ?? '')) ?>">
                    </div>
                    <div class="col-12 d-flex gap-2 mt-2">
                        <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-save me-1"></i><?= $edit ? 'Speichern' : 'Hinzufügen' ?></button>
                        <?php if ($edit): ?><a href="smtp_server.php" class="btn btn-outline-secondary btn-sm">Abbrechen</a><?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Liste -->
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header bg-white fw-semibold d-flex align-items-center justify-content-between">
                <span><i class="bi bi-list-ul me-1"></i>Hinterlegte Server</span>
                <div class="input-group input-group-sm" style="max-width:280px;">
                    <span class="input-group-text">Test an</span>
                    <input type="email" class="form-control" id="smtpTestTo" value="<?= e(SMTP_TEST_TO) ?>">
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (empty($servers)): ?>
                    <div class="text-muted text-center py-4"><i class="bi bi-inbox me-2"></i>Noch keine Server angelegt.</div>
                <?php else: ?>
                <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0" style="font-size:.83rem;">
                    <thead class="table-light"><tr>
                        <th>Name</th><th>Host:Port</th><th>Secure</th><th>From</th><th class="text-end">Aktion</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($servers as $s): $id = (string)($s['id'] ?? ''); ?>
                        <tr>
                            <td><code><?= e($id) ?></code></td>
                            <td class="text-nowrap"><?= e((string)($s['host'] ?? '')) ?>:<?= e((string)($s['port'] ?? '')) ?></td>
                            <td><span class="badge text-bg-light border"><?= e((string)($s['secure'] ?? '')) ?></span></td>
                            <td class="text-truncate" style="max-width:160px;"><?= e((string)($s['from'] ?? '')) ?></td>
                            <td class="text-end text-nowrap">
                                <button class="btn btn-outline-success btn-sm py-0 px-2 smtp-test" data-id="<?= e($id) ?>" title="Testmail senden"><i class="bi bi-send"></i></button>
                                <a href="smtp_server.php?edit=<?= urlencode($id) ?>" class="btn btn-outline-secondary btn-sm py-0 px-2" title="Bearbeiten"><i class="bi bi-pencil"></i></a>
                                <form method="post" action="smtp_server.php" class="d-inline" onsubmit="return confirm('Server „<?= e($id) ?>" löschen?');">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= e($id) ?>">
                                    <button class="btn btn-outline-danger btn-sm py-0 px-2" type="submit" title="Löschen"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                        <tr class="smtp-result d-none" data-for="<?= e($id) ?>"><td colspan="5" class="small"></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php
layoutEnd(<<<JS
    // Live-Vorschau des ENV-Präfix
    (function(){
        var n=document.getElementById('smtpName'), p=document.getElementById('smtpPrefix');
        if(n&&p){ var upd=function(){ p.textContent=(n.value||'').toUpperCase().replace(/[^A-Z0-9]+/g,'_').replace(/^_+|_+$/g,'')||'—'; };
            n.addEventListener('input',upd); upd(); }
    })();

    // Testmail-Versand pro Server
    var CSRF = document.querySelector('input[name="csrf_token"]').value;
    function esc(s){var d=document.createElement('div');d.textContent=(s==null?'':String(s));return d.innerHTML;}
    document.querySelectorAll('.smtp-test').forEach(function(btn){
        btn.addEventListener('click', function(){
            var id=btn.getAttribute('data-id');
            var to=(document.getElementById('smtpTestTo')||{}).value||'';
            var row=document.querySelector('.smtp-result[data-for="'+CSS.escape(id)+'"]');
            var cell=row?row.querySelector('td'):null;
            btn.disabled=true; var old=btn.innerHTML; btn.innerHTML='<span class="spinner-border spinner-border-sm"></span>';
            if(row){ row.classList.remove('d-none'); cell.innerHTML='<span class="text-muted">Sende Testmail an '+esc(to)+' …</span>'; }
            var body=new URLSearchParams(); body.set('csrf_token',CSRF); body.set('id',id); body.set('to',to);
            fetch('smtp_server.php?action=test',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body})
                .then(function(r){return r.json();})
                .then(function(d){
                    var html;
                    if(d.ok){ html='<span class="text-success"><i class="bi bi-check-circle-fill me-1"></i>Testmail an '+esc(d.to)+' versendet.</span>'; }
                    else { html='<span class="text-danger"><i class="bi bi-x-circle-fill me-1"></i>Fehlgeschlagen: '+esc((d.errors||[]).join('; ')||'unbekannt')+'</span>'; }
                    if(d.log){ html+='<pre class="mb-0 mt-1 p-2 rounded" style="background:#1e1e1e;color:#d4d4d4;font-size:.72rem;white-space:pre-wrap;max-height:220px;overflow:auto">'+esc(d.log)+'</pre>'; }
                    if(cell) cell.innerHTML=html;
                })
                .catch(function(e){ if(cell) cell.innerHTML='<span class="text-danger">'+esc(String(e))+'</span>'; })
                .finally(function(){ btn.disabled=false; btn.innerHTML=old; });
        });
    });
JS);
