<?php
require_once __DIR__ . '/config.php';
requireModule('logs');

// ── Quell-Registry ────────────────────────────────────────────────────────────
// type 'file' → Logdatei-Tail   |   type 'db' → DB-Tabellen-Query
// public: false → nur Admins    |   public: true → alle eingeloggten Benutzer
// Neue Quellen hier eintragen. Der Key darf nur a-z0-9_ enthalten.
$logSources = [
    'frb_mailer' => [
        'type'   => 'file',
        'label'  => 'FRB Mailer Log',
        'path'   => '/data/app/vhosts/adapter/frb_helper/frb_mailer.log',
        'icon'   => 'bi-file-text',
        'public' => false,
    ],
    'mailer_db' => [
        'type'   => 'db',
        'label'  => 'Versendete Mails',
        'icon'   => 'bi-envelope-check',
        'public' => false,
    ],
    'api_log' => [
        'type'   => 'file',
        'label'  => 'API Log',
        'path'   => '/data/app/vhosts/adapter/php-adapter/logs/api.log',
        'icon'   => 'bi-braces',
        'public' => false,
    ],
    'transactions' => [
        'type'   => 'file',
        'label'  => 'Newsletter Transactions',
        'path'   => '/data/app/vhosts/adapter/newsletter_proxy/transactions.log',
        'icon'   => 'bi-envelope-arrow-up',
        'public' => false,
    ],
];

function canSeeLogSource(array $src): bool {
    return isAdmin() || ($src['public'] ?? false);
}

$visibleSources = array_filter($logSources, 'canSeeLogSource');

// ── DB-Verbindung (Adapter-DB, selbe wie fundraisingbox_api.php) ──────────────
function logsGetAdapterDb(): ?PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $dsn    = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST_' . $origin, 'localhost'),
        env('DB_PORT_' . $origin, '3306'),
        env('DB_NAME_' . $origin)
    );
    try {
        $pdo = new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException) {
        return null;
    }
    return $pdo;
}

// ── AJAX: Datei-Tail ──────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'tail') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $key    = preg_replace('/[^a-z0-9_]/', '', (string)($_GET['key'] ?? ''));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $src    = $visibleSources[$key] ?? null;

    if (!$src || ($src['type'] ?? '') !== 'file') {
        echo json_encode(['ok' => false, 'error' => 'Unbekannte Quelle']);
        exit;
    }

    $path = $src['path'];
    clearstatcache(true, $path);

    if (!is_readable($path)) {
        echo json_encode(['ok' => true, 'lines' => [], 'offset' => 0, 'size' => 0, 'mtime' => null, 'exists' => false]);
        exit;
    }

    $size  = filesize($path);
    $mtime = filemtime($path);
    if ($offset > $size) $offset = 0;

    $lines = [];
    if ($size > 0) {
        $fp = fopen($path, 'rb');
        if ($fp) {
            if ($offset === 0 && $size > 16384) {
                fseek($fp, -16384, SEEK_END);
                fgets($fp);
            } elseif ($offset > 0) {
                fseek($fp, $offset);
            }
            $raw = stream_get_contents($fp);
            fclose($fp);
            if ($raw !== false && $raw !== '') {
                $parts = explode("\n", $raw);
                if (end($parts) === '') array_pop($parts);
                $lines = $parts;
            }
        }
    }

    echo json_encode([
        'ok'     => true,
        'lines'  => $lines,
        'offset' => $size,
        'size'   => $size,
        'mtime'  => $mtime ? date('d.m. H:i:s', $mtime) : null,
        'exists' => true,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── AJAX: DB-Tail (Mailer-Tabelle) ────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'db_tail') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $key    = preg_replace('/[^a-z0-9_]/', '', (string)($_GET['key'] ?? ''));
    $lastId = max(0, (int)($_GET['last_id'] ?? 0));
    $src    = $visibleSources[$key] ?? null;

    if (!$src || ($src['type'] ?? '') !== 'db') {
        echo json_encode(['ok' => false, 'error' => 'Unbekannte DB-Quelle']);
        exit;
    }

    $db = logsGetAdapterDb();
    if (!$db) {
        echo json_encode(['ok' => false, 'error' => 'Datenbankverbindung fehlgeschlagen']);
        exit;
    }

    try {
        $total = (int)$db->query("SELECT COUNT(*) FROM `mailer`")->fetchColumn();

        if ($lastId === 0) {
            // Initialer Load: letzte 200 Einträge, zeitlich aufsteigend für Tail-Gefühl
            $stmt = $db->query(
                "SELECT `id`, `timestamp`, `address`, `subject`
                 FROM `mailer`
                 ORDER BY `id` DESC LIMIT 200"
            );
            $rows = array_reverse($stmt->fetchAll());
        } else {
            $stmt = $db->prepare(
                "SELECT `id`, `timestamp`, `address`, `subject`
                 FROM `mailer`
                 WHERE `id` > :last_id
                 ORDER BY `id` ASC LIMIT 200"
            );
            $stmt->execute([':last_id' => $lastId]);
            $rows = $stmt->fetchAll();
        }

        $maxId = $lastId;
        foreach ($rows as $r) {
            if ((int)$r['id'] > $maxId) $maxId = (int)$r['id'];
        }

        echo json_encode([
            'ok'      => true,
            'rows'    => $rows,
            'last_id' => $maxId,
            'total'   => $total,
        ], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        echo json_encode(['ok' => false, 'error' => 'DB-Fehler: ' . $e->getMessage()]);
    }
    exit;
}

require_once __DIR__ . '/layout.php';
layoutStart('Logs', 'logs');

$firstKey = array_key_first($visibleSources) ?? '';
?>
<style>
.log-wrap {
    display: flex;
    gap: 1rem;
    height: calc(100vh - 175px);
    min-height: 420px;
}
/* Sidebar */
.log-sidebar {
    width: 210px;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    gap: 5px;
}
.log-sidebar-label {
    font-size: .69rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .7px;
    color: #94a3b8;
    padding: 0 4px 8px;
}
.log-file-btn {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 9px 13px;
    border-radius: 8px;
    border: 1px solid #e2e8f0;
    background: #fff;
    cursor: pointer;
    text-align: left;
    width: 100%;
    transition: background .12s, border-color .12s;
}
.log-file-btn:hover              { background: #f8fafc; border-color: #cbd5e1; }
.log-file-btn.active             { background: #eff6ff; border-color: #3b82f6; }
.log-file-btn .lf-name           { font-size: .81rem; font-weight: 600; color: #1e293b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.log-file-btn .lf-meta           { font-size: .7rem; color: #94a3b8; margin-top: 1px; }
.lf-dot                          { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }
.lf-dot.ok                       { background: #22c55e; box-shadow: 0 0 0 2px rgba(34,197,94,.2); }
.lf-dot.missing                  { background: #e2e8f0; }

/* Main viewer */
.log-main   { flex: 1; display: flex; flex-direction: column; min-width: 0; }
.log-toolbar {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 12px;
    background: #1e293b;
    border-radius: 8px 8px 0 0;
    flex-wrap: wrap;
    flex-shrink: 0;
}
.lt-title   { font-size: .8rem; font-weight: 600; color: #e2e8f0; }
.lt-badge   { font-size: .68rem; padding: 2px 8px; border-radius: 10px; font-weight: 700; }
.lt-live    { background: rgba(34,197,94,.15);  color: #4ade80; border: 1px solid rgba(34,197,94,.3); }
.lt-paused  { background: rgba(250,204,21,.12); color: #fde047; border: 1px solid rgba(250,204,21,.25); }
.lt-missing { background: rgba(148,163,184,.1); color: #94a3b8; border: 1px solid rgba(148,163,184,.2); }
.lt-error   { background: rgba(248,81,73,.12);  color: #f85149; border: 1px solid rgba(248,81,73,.25); }
.lt-mtime   { font-size: .7rem; color: #64748b; }
.lt-btn {
    padding: 3px 10px;
    font-size: .71rem;
    border-radius: 5px;
    border: 1px solid #334155;
    background: transparent;
    color: #94a3b8;
    cursor: pointer;
    transition: background .1s, color .1s;
    white-space: nowrap;
}
.lt-btn:hover     { background: #334155; color: #e2e8f0; }
.lt-btn.lt-active { background: #475569; color: #e2e8f0; border-color: #64748b; }

/* Log content — gemeinsam für File und DB */
.log-content {
    flex: 1;
    background: #0d1117;
    overflow-y: auto;
    padding: 10px 14px;
    font-family: 'JetBrains Mono', 'Fira Code', 'Cascadia Code', 'Consolas', ui-monospace, monospace;
    font-size: .75rem;
    line-height: 1.6;
    color: #c9d1d9;
    scroll-behavior: auto;
}

/* ── File-Log-Zeilen ── */
.log-content .ll {
    display: block;
    white-space: pre-wrap;
    word-break: break-all;
    padding: 1px 0;
    border-radius: 2px;
}
.log-content .ll:hover { background: rgba(255,255,255,.04); }
.ll-error              { color: #f85149; }
.ll-warn               { color: #f0c343; }
.ll-success            { color: #3fb950; }
.ll-info               { color: #79c0ff; }
.ll-debug              { color: #6e7681; }
.ll-empty              { color: #484f58; font-style: italic; }
.ll-rotated            { color: #f0c343; font-style: italic; }
.ll-sep { border: none; border-top: 1px dashed #21262d; margin: 6px 0; }

/* ── DB-Tabellen-Zeilen ── */
.db-header {
    display: grid;
    grid-template-columns: 155px 220px 1fr;
    gap: 0 14px;
    padding: 4px 4px 7px;
    border-bottom: 1px solid #21262d;
    margin-bottom: 3px;
    font-size: .67rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: #484f58;
    position: sticky;
    top: 0;
    background: #0d1117;
    z-index: 1;
}
.db-row {
    display: grid;
    grid-template-columns: 155px 220px 1fr;
    gap: 0 14px;
    padding: 2px 4px;
    border-radius: 3px;
}
.db-row:hover       { background: rgba(255,255,255,.04); }
.db-row.db-new      { animation: db-flash .9s ease; }
@keyframes db-flash { 0% { background: rgba(59,130,246,.14); } 100% { background: transparent; } }
.db-ts   { color: #6e7681; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.db-addr { color: #79c0ff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.db-subj { color: #c9d1d9; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

/* Status bar */
.log-statusbar {
    display: flex;
    gap: 18px;
    padding: 5px 2px 0;
    font-size: .71rem;
    color: #64748b;
    flex-shrink: 0;
}
.log-statusbar span { display: flex; align-items: center; gap: 4px; }
</style>

<div class="log-wrap">

  <!-- ── Sidebar ── -->
  <div class="log-sidebar">
    <div class="log-sidebar-label">Quellen</div>
    <?php if (empty($visibleSources)): ?>
    <p class="px-2 text-muted" style="font-size:.8rem;">Keine Protokollquellen verfügbar.</p>
    <?php endif; ?>
    <?php foreach ($visibleSources as $key => $src): ?>
    <button class="log-file-btn <?= $key === $firstKey ? 'active' : '' ?>"
            id="lfbtn-<?= e($key) ?>"
            onclick="selectSource(<?= e(json_encode($key)) ?>)">
      <span class="lf-dot missing" id="lfdot-<?= e($key) ?>"></span>
      <span style="min-width:0;">
        <div class="lf-name"><i class="bi <?= e($src['icon']) ?>"></i> <?= e($src['label']) ?></div>
        <div class="lf-meta" id="lfmeta-<?= e($key) ?>">—</div>
      </span>
    </button>
    <?php endforeach; ?>
  </div>

  <!-- ── Viewer ── -->
  <div class="log-main">

    <div class="log-toolbar">
      <span class="lt-title" id="lt-title">—</span>
      <span class="lt-badge lt-missing" id="lt-badge">● —</span>
      <span class="lt-mtime" id="lt-mtime"></span>
      <span style="margin-left:auto;display:flex;gap:6px;align-items:center;">
        <button class="lt-btn lt-active" id="btn-scroll" onclick="toggleScroll()" title="Auto-Scroll an/aus">↓ Auto-Scroll</button>
        <button class="lt-btn"           id="btn-pause"  onclick="togglePause()">⏸ Pause</button>
        <button class="lt-btn"           onclick="clearDisplay()">⌫ Leeren</button>
      </span>
    </div>

    <div class="log-content" id="log-content">
      <span class="ll ll-empty">Quelle wird geladen…</span>
    </div>

    <div class="log-statusbar">
      <span><i class="bi bi-list-ul"></i> <span id="sb-lines">—</span></span>
      <span><i class="bi bi-hdd"></i>     <span id="sb-size">—</span></span>
      <span><i class="bi bi-arrow-clockwise"></i> <span id="sb-poll">—</span></span>
    </div>

  </div>
</div>

<script>
// ── Konfiguration ─────────────────────────────────────────────────────────────
const LOG_SOURCES = <?= json_encode(
    array_map(
        fn($k, $v) => ['key' => $k, 'label' => $v['label'], 'type' => $v['type']],
        array_keys($visibleSources),
        array_values($visibleSources)
    )
) ?>;
const MAX_ROWS = 4000;
const POLL_MS  = 2000;

// ── State ─────────────────────────────────────────────────────────────────────
let currentKey = <?= json_encode($firstKey) ?>;
let logOffset  = 0;       // file tail: byte offset
let lastDbId   = 0;       // db tail: last seen row id
let lineCount  = 0;       // visible rows/lines
let paused     = false;
let autoScroll = true;
let pollTimer  = null;
let lastSize   = 0;

// ── DOM-Refs ──────────────────────────────────────────────────────────────────
const elContent   = document.getElementById('log-content');
const elBadge     = document.getElementById('lt-badge');
const elTitle     = document.getElementById('lt-title');
const elMtime     = document.getElementById('lt-mtime');
const elLines     = document.getElementById('sb-lines');
const elSize      = document.getElementById('sb-size');
const elPoll      = document.getElementById('sb-poll');
const elBtnPause  = document.getElementById('btn-pause');
const elBtnScroll = document.getElementById('btn-scroll');

// ── Quelle wählen ─────────────────────────────────────────────────────────────
function selectSource(key) {
  currentKey = key;
  logOffset  = 0;
  lastDbId   = 0;
  lineCount  = 0;
  lastSize   = 0;
  elContent.innerHTML = '<span class="ll ll-empty">Lade…</span>';
  elMtime.textContent = '';
  elLines.textContent = '—';
  elSize.textContent  = '—';

  document.querySelectorAll('.log-file-btn').forEach(b => b.classList.remove('active'));
  document.getElementById('lfbtn-' + key)?.classList.add('active');

  const src = LOG_SOURCES.find(s => s.key === key);
  elTitle.textContent = src ? src.label : key;

  setBadge('missing', '● Verbinde…');
  clearTimeout(pollTimer);
  poll();
}

// ── Polling ───────────────────────────────────────────────────────────────────
async function poll() {
  if (paused) return;
  const src = LOG_SOURCES.find(s => s.key === currentKey);
  try {
    if (src?.type === 'db') {
      const res = await fetch(
        `logs.php?action=db_tail&key=${encodeURIComponent(currentKey)}&last_id=${lastDbId}&_=${Date.now()}`,
        { cache: 'no-store' }
      );
      if (!res.ok) throw new Error('HTTP ' + res.status);
      handleDbData(await res.json());
    } else {
      const res = await fetch(
        `logs.php?action=tail&key=${encodeURIComponent(currentKey)}&offset=${logOffset}&_=${Date.now()}`,
        { cache: 'no-store' }
      );
      if (!res.ok) throw new Error('HTTP ' + res.status);
      handleFileData(await res.json());
    }
  } catch (err) {
    setBadge('error', '● Fehler');
    elPoll.textContent = 'Fehler: ' + err.message;
  }
  pollTimer = setTimeout(poll, POLL_MS);
}

// ── File-Handler ──────────────────────────────────────────────────────────────
function handleFileData(d) {
  elPoll.textContent = new Date().toLocaleTimeString('de-DE');
  if (!d.ok) { setBadge('error', '● Fehler'); return; }
  if (!d.exists) {
    setBadge('missing', '⬤ Nicht vorhanden');
    if (logOffset === 0)
      elContent.innerHTML = '<span class="ll ll-empty">Datei nicht gefunden oder nicht lesbar.</span>';
    return;
  }

  if (d.size < logOffset && logOffset > 0) {
    const sep = document.createElement('hr');
    sep.className = 'll-sep';
    elContent.appendChild(sep);
    appendLine('⟳ Log rotiert — Datei neu eingelesen', 'll-rotated');
    lineCount = 0; logOffset = 0; lastSize = 0;
  }

  logOffset = d.offset;

  if (d.lines?.length > 0) {
    elContent.querySelector('.ll-empty')?.remove();
    const frag = document.createDocumentFragment();
    for (const line of d.lines) { frag.appendChild(makeLine(line)); lineCount++; }
    elContent.appendChild(frag);
    while (elContent.children.length > MAX_ROWS) elContent.removeChild(elContent.firstChild);
  }

  const changed = d.size !== lastSize;
  lastSize = d.size;
  setBadge('live', changed ? '● Live' : '● Verbunden');
  elMtime.textContent = d.mtime ? 'Geändert: ' + d.mtime : '';
  elLines.textContent = lineCount.toLocaleString('de-DE') + ' Zeilen';
  elSize.textContent  = fmtBytes(d.size);
  updateSidebar(currentKey, 'ok', fmtBytes(d.size));

  if (autoScroll) elContent.scrollTop = elContent.scrollHeight;
}

// ── DB-Handler ────────────────────────────────────────────────────────────────
function handleDbData(d) {
  elPoll.textContent = new Date().toLocaleTimeString('de-DE');
  if (!d.ok) {
    setBadge('error', '● Fehler');
    elContent.innerHTML = `<span class="ll ll-error">${escHtml(d.error ?? 'Unbekannter Fehler')}</span>`;
    return;
  }

  lastDbId = d.last_id;

  if (d.rows?.length > 0) {
    elContent.querySelector('.ll-empty')?.remove();

    // Spaltenheader einmalig einfügen
    if (!elContent.querySelector('.db-header')) {
      const hdr = document.createElement('div');
      hdr.className = 'db-header';
      hdr.innerHTML = '<span>Zeitstempel</span><span>Empfänger</span><span>Betreff</span>';
      elContent.insertBefore(hdr, elContent.firstChild);
    }

    const isNew = lineCount > 0;
    const frag  = document.createDocumentFragment();
    for (const row of d.rows) { frag.appendChild(makeDbRow(row, isNew)); lineCount++; }
    elContent.appendChild(frag);

    // DOM-Cap: Header (index 0) behalten, älteste Datenzeilen entfernen
    while (elContent.children.length > MAX_ROWS + 1) {
      const second = elContent.children[1];
      if (second) elContent.removeChild(second);
    }
  }

  const hasNew = (d.rows?.length ?? 0) > 0;
  setBadge('live', hasNew ? '● Live' : '● Verbunden');
  elMtime.textContent = '';
  elLines.textContent = lineCount.toLocaleString('de-DE') + ' geladen';
  elSize.textContent  = d.total.toLocaleString('de-DE') + ' gesamt';
  updateSidebar(currentKey, 'ok', d.total.toLocaleString('de-DE') + ' Einträge');

  if (autoScroll) elContent.scrollTop = elContent.scrollHeight;
}

// ── Renderer ──────────────────────────────────────────────────────────────────
function makeLine(text) {
  const el = document.createElement('span');
  el.className = 'll ' + classForLine(text);
  el.textContent = text || ' ';
  return el;
}

function appendLine(text, cls) {
  const el = document.createElement('span');
  el.className = 'll ' + cls;
  el.textContent = text;
  elContent.appendChild(el);
}

function makeDbRow(row, isNew = false) {
  const el = document.createElement('div');
  el.className = 'db-row' + (isNew ? ' db-new' : '');
  el.innerHTML =
    `<span class="db-ts">${escHtml(row.timestamp)}</span>` +
    `<span class="db-addr" title="${escHtml(row.address)}">${escHtml(row.address)}</span>` +
    `<span class="db-subj" title="${escHtml(row.subject)}">${escHtml(row.subject)}</span>`;
  return el;
}

function classForLine(t) {
  const u = t.toUpperCase();
  if (/\b(FATAL|CRITICAL|EXCEPTION|ERROR)\b/.test(u)) return 'll-error';
  if (/\b(WARN(?:ING)?)\b/.test(u))                   return 'll-warn';
  if (/\b(SUCCESS|SENT|OK|DONE|COMPLETED)\b/.test(u)) return 'll-success';
  if (/\b(INFO)\b/.test(u))                           return 'll-info';
  if (/\b(DEBUG|TRACE|VERBOSE)\b/.test(u))            return 'll-debug';
  return '';
}

// ── Steuerelemente ────────────────────────────────────────────────────────────
function togglePause() {
  paused = !paused;
  elBtnPause.textContent = paused ? '▶ Weiter' : '⏸ Pause';
  setBadge(paused ? 'paused' : 'live', paused ? '⏸ Pausiert' : '● Live');
  if (!paused) { clearTimeout(pollTimer); poll(); }
}

function toggleScroll() {
  autoScroll = !autoScroll;
  elBtnScroll.classList.toggle('lt-active', autoScroll);
  elBtnScroll.textContent = autoScroll ? '↓ Auto-Scroll' : '↓ Manuell';
  if (autoScroll) elContent.scrollTop = elContent.scrollHeight;
}

function clearDisplay() {
  elContent.innerHTML = '<span class="ll ll-empty">Anzeige geleert — neue Einträge werden weiter empfangen.</span>';
  lineCount = 0;
  elLines.textContent = '—';
}

// ── Hilfsfunktionen ───────────────────────────────────────────────────────────
function setBadge(state, label) {
  elBadge.className   = 'lt-badge lt-' + state;
  elBadge.textContent = label;
}

function updateSidebar(key, dotState, metaText) {
  const dot  = document.getElementById('lfdot-'  + key);
  const meta = document.getElementById('lfmeta-' + key);
  if (dot)  dot.className    = 'lf-dot ' + dotState;
  if (meta) meta.textContent = metaText;
}

function fmtBytes(b) {
  b = parseInt(b) || 0;
  if (b < 1024)    return b + ' B';
  if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
  return (b / 1048576).toFixed(2) + ' MB';
}

function escHtml(str) {
  if (str == null) return '—';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

// Auto-Scroll deaktivieren wenn Nutzer nach oben scrollt
elContent.addEventListener('scroll', () => {
  const atBottom = elContent.scrollHeight - elContent.scrollTop - elContent.clientHeight < 40;
  if (!atBottom && autoScroll) {
    autoScroll = false;
    elBtnScroll.classList.remove('lt-active');
    elBtnScroll.textContent = '↓ Manuell';
  }
});

// ── Start ─────────────────────────────────────────────────────────────────────
selectSource(currentKey);
</script>
<?php
layoutEnd();
