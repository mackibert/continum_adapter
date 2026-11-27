<?php
require_once __DIR__ . '/config.php';

if (!isLoggedIn()) { header('Location: index.php'); exit; }
if (!isAdmin())    { http_response_code(403); die('Kein Zugriff.'); }

$scriptPath = env('ORDER_SYNC_SCRIPT', '');
$runLogPath = env('ORDER_SYNC_LOG_FILE', '');
$scriptOk   = $scriptPath !== '' && is_readable($scriptPath);

// ── Helper: Datum / Resync-Vorbereitung ─────────────────────────────────────
function parseDateYmd(string $s): ?DateTimeImmutable {
    $s = trim($s);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return null;
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $dt instanceof DateTimeImmutable && $dt->format('Y-m-d') === $s ? $dt : null;
}

function prepareRangeResync(PDO $db, DateTimeImmutable $from, DateTimeImmutable $to): array {
    $fromTs = $from->format('Y-m-d 00:00:00');
    $toExclusive = $to->modify('+1 day')->format('Y-m-d 00:00:00');
    $sqlUpdate = "
        UPDATE orderstatus os
        INNER JOIN z2 z ON z.id = os.order_id
        LEFT JOIN (
            SELECT DISTINCT s.identifikation
            FROM orderstatus s
            INNER JOIN z2 zz ON zz.id = s.order_id
            WHERE s.status = 'sent'
              AND s.identifikation IS NOT NULL
              AND zz.`timestamp` >= :from_ts2 AND zz.`timestamp` < :to_exclusive2
        ) sent ON sent.identifikation = os.identifikation
        SET os.status = 'error retry_range',
            os.http_code = NULL,
            os.error_message = CONCAT('[manueller Datumsbereich-Resync ', NOW(), '] ', COALESCE(os.error_message, '')),
            os.updated_at = NOW()
        WHERE z.`timestamp` >= :from_ts AND z.`timestamp` < :to_exclusive
          AND os.status <> 'sent'
          AND sent.identifikation IS NULL
    ";
    $st = $db->prepare($sqlUpdate);
    $st->execute([
        ':from_ts' => $fromTs, ':to_exclusive' => $toExclusive,
        ':from_ts2' => $fromTs, ':to_exclusive2' => $toExclusive,
    ]);
    $updated = $st->rowCount();

    $skipSt = $db->prepare("SELECT COUNT(DISTINCT os.identifikation) FROM orderstatus os INNER JOIN z2 z ON z.id = os.order_id WHERE z.`timestamp` >= :from_ts AND z.`timestamp` < :to_exclusive AND os.status = 'sent'");
    $skipSt->execute([':from_ts' => $fromTs, ':to_exclusive' => $toExclusive]);
    $skippedSent = (int)$skipSt->fetchColumn();

    $countSt = $db->prepare("SELECT COUNT(*) FROM z2 WHERE `timestamp` >= :from_ts AND `timestamp` < :to_exclusive");
    $countSt->execute([':from_ts' => $fromTs, ':to_exclusive' => $toExclusive]);
    $totalRows = (int)$countSt->fetchColumn();

    $newSt = $db->prepare("SELECT COUNT(*) FROM z2 z LEFT JOIN orderstatus os ON os.order_id = z.id WHERE z.`timestamp` >= :from_ts AND z.`timestamp` < :to_exclusive AND os.id IS NULL");
    $newSt->execute([':from_ts' => $fromTs, ':to_exclusive' => $toExclusive]);
    $withoutStatus = (int)$newSt->fetchColumn();

    return [
        'updated' => $updated,
        'skippedSent' => $skippedSent,
        'totalRows' => $totalRows,
        'withoutStatus' => $withoutStatus,
        'from' => $from->format('Y-m-d'),
        'to' => $to->format('Y-m-d'),
    ];
}

// ── SSE: Lauf ────────────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'run') {
    if (!isset($_GET['csrf']) || !hash_equals(csrfToken(), (string)$_GET['csrf'])) {
        http_response_code(403); exit;
    }

    @set_time_limit(300);
    while (ob_get_level()) { ob_end_clean(); }
    ob_implicit_flush(true);

    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');

    if (!$scriptOk) {
        sse('error', ['message' => 'ORDER_SYNC_SCRIPT nicht konfiguriert oder nicht lesbar: ' . ($scriptPath ?: '(leer)')]);
        flush(); exit;
    }

    $start  = microtime(true);
    $phpBin = resolvePhpBin();

    $rangeFrom = parseDateYmd((string)($_GET['from'] ?? ''));
    $rangeTo   = parseDateYmd((string)($_GET['to'] ?? ''));
    $useRange  = ($rangeFrom !== null && $rangeTo !== null);

    if (($rangeFrom === null) xor ($rangeTo === null)) {
        sse('error', ['message' => 'Bitte sowohl Von- als auch Bis-Datum angeben.']);
        flush(); exit;
    }
    if ($useRange && $rangeFrom > $rangeTo) {
        sse('error', ['message' => 'Ungültiger Zeitraum: Von liegt nach Bis.']);
        flush(); exit;
    }
    $forceRange = $useRange && ($_GET['force'] ?? '') === '1';

    $childEnv = getenv();
    if (!is_array($childEnv)) $childEnv=[];
    foreach (array_keys($childEnv) as $key) if (str_starts_with($key,'ORDER_SYNC_')) unset($childEnv[$key]);
    unset($childEnv['LOCK_FILE']);
    if (env('LOCK_FILE','')!=='') $childEnv['LOCK_FILE']=env('LOCK_FILE');

    // Order-Sync gegen die Produktions-Schnittstelle (DHS_PRD) richten.
    // Wird explizit an den Kindprozess (order.php) übergeben und überschreibt dort
    // eine evtl. abweichende BC_API_URL aus dessen eigener .env. Umstellbar per
    // .env-Schlüssel ORDER_SYNC_BC_API_URL (z. B. zurück auf TEST).
    $childEnv['BC_API_URL'] = env(
        'ORDER_SYNC_BC_API_URL',
        'https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)/orders'
    );
    $sharedOrderEnvFile = env('ORDER_SYNC_ENV_FILE', '');
    if ($sharedOrderEnvFile !== '') {
        $childEnv['ORDER_SYNC_ENV_FILE'] = $sharedOrderEnvFile;
    }
    if (env('ORDER_CT_EVENT_URL') !== '') $childEnv['ORDER_CT_EVENT_URL'] = env('ORDER_CT_EVENT_URL');
    if (env('ORDER_CT_EVENT_TOKEN') !== '') $childEnv['ORDER_CT_EVENT_TOKEN'] = env('ORDER_CT_EVENT_TOKEN');
    sse('line', ['text' => '[INFO] Ziel-Schnittstelle (BC_API_URL): ' . $childEnv['BC_API_URL']]);
    flush();

    if ($useRange) {
        try {
            $prep = prepareRangeResync(getDb(), $rangeFrom, $rangeTo);
            sse('line', ['text' => sprintf(
                '[INFO] Datumsbereich-Resync vorbereitet: %s bis %s | Zeilen: %d | Status zurückgesetzt: %d | bereits gesendet (übersprungen): %d | ohne Status: %d',
                $prep['from'],
                $prep['to'],
                $prep['totalRows'],
                $prep['updated'],
                $prep['skippedSent'],
                $prep['withoutStatus']
            )]);
            flush();

            $exclusiveTo = $rangeTo->modify('+1 day');
            sse('line', ['text' => '[INFO] Kandidatenfilter: timestamp >= ' . $rangeFrom->format('Y-m-d')
                . ' 00:00:00 und < ' . $exclusiveTo->format('Y-m-d') . ' 00:00:00 (Bis-Datum inklusive).']);
            if ($forceRange) {
                sse('line', ['text' => '[WARN] Force aktiv: bereits erfolgreich gesendete Bestellungen im Zeitraum werden erneut übertragen.']);
            }
            flush();
        } catch (Throwable $e) {
            sse('error', ['message' => 'Resync-Vorbereitung fehlgeschlagen: ' . $e->getMessage()]);
            flush(); exit;
        }
    }

    $desc   = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $command = [$phpBin, $scriptPath];
    if ($useRange) {
        $command[] = '--date-from=' . $rangeFrom->format('Y-m-d');
        $command[] = '--date-to=' . $rangeTo->modify('+1 day')->format('Y-m-d');
        if ($forceRange) $command[] = '--force-range';
    }
    $proc = proc_open($command, $desc, $pipes, dirname($scriptPath), $childEnv);

    if (!is_resource($proc)) {
        sse('error', ['message' => 'Prozess konnte nicht gestartet werden.']);
        flush(); exit;
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    sse('start', ['ts' => date('Y-m-d H:i:s')]);
    flush();

    $bufOut = '';
    $bufErr = '';

    while (true) {
        $status = proc_get_status($proc);
        $o = fread($pipes[1], 8192);
        $e = fread($pipes[2], 8192);

        if ($o !== false && $o !== '') {
            $bufOut .= $o;
            while (($p = strpos($bufOut, "\n")) !== false) {
                $line   = substr($bufOut, 0, $p);
                $bufOut = substr($bufOut, $p + 1);
                if (trim($line) !== '') { sse('line', ['text' => $line]); flush(); }
            }
        }

        if ($e !== false && $e !== '') {
            $bufErr .= $e;
            while (($p = strpos($bufErr, "\n")) !== false) {
                $line   = substr($bufErr, 0, $p);
                $bufErr = substr($bufErr, $p + 1);
                if (trim($line) !== '') { sse('line', ['text' => '[STDERR] ' . $line]); flush(); }
            }
        }

        if (!$status['running']) { break; }
        usleep(40000);
    }

    foreach ([[$bufOut, ''], [$bufErr, '[STDERR] ']] as [$buf, $pfx]) {
        $t = rtrim($buf);
        if ($t !== '') { sse('line', ['text' => $pfx . $t]); flush(); }
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit     = proc_close($proc);
    $duration = round(microtime(true) - $start, 2);

    sse('done', ['exitCode' => $exit, 'duration' => $duration, 'ts' => date('Y-m-d H:i:s')]);
    flush();
    exit;
}

// ── AJAX: Letzter Lauf-Log ────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'lastlog') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if ($runLogPath === '' || !is_readable($runLogPath)) {
        echo json_encode(['ok' => false]); exit;
    }

    $raw   = file_get_contents($runLogPath);
    $lines = $raw !== false ? array_values(array_filter(explode("\n", $raw), fn($l) => trim($l) !== '')) : [];
    echo json_encode([
        'ok'    => true,
        'lines' => $lines,
        'mtime' => date('d.m.Y H:i:s', (int)filemtime($runLogPath)),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function resolvePhpBin(): string {
    // Explizit konfiguriert hat Vorrang
    $configured = env('ORDER_SYNC_PHP_BIN', '');
    if ($configured !== '' && is_executable($configured)) {
        return $configured;
    }
    // Häufige CLI-Pfade auf Debian/Ubuntu — FPM-Binary wird übersprungen
    $candidates = [
        '/usr/bin/php8.4', '/usr/bin/php8.3', '/usr/bin/php8.2',
        '/usr/bin/php8.1', '/usr/bin/php8.0', '/usr/bin/php',
        '/usr/local/bin/php',
    ];
    foreach ($candidates as $path) {
        if (is_executable($path)) {
            return $path;
        }
    }
    return 'php'; // PATH-Fallback
}

function sse(string $event, array $data): void {
    echo "event: {$event}\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
}

// ── Seite ─────────────────────────────────────────────────────────────────────
require_once __DIR__ . '/layout.php';
$prefillFrom = parseDateYmd((string)($_GET['from'] ?? ''))?->format('Y-m-d') ?? '';
$prefillTo = parseDateYmd((string)($_GET['to'] ?? ''))?->format('Y-m-d') ?? '';
layoutStart('Order Sync', 'ordersync', 'bestellungen');
$csrf = csrfToken();
?>
<style>
.sync-wrap {
    display: flex;
    flex-direction: column;
    height: calc(100vh - 155px);
    min-height: 480px;
    gap: 0;
}
.sync-toolbar {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 14px;
    background: #1e293b;
    border-radius: 10px 10px 0 0;
    flex-shrink: 0;
    flex-wrap: wrap;
}
.st-range {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-left: 8px;
    padding-left: 10px;
    border-left: 1px solid #334155;
}
.st-range label {
    color: #94a3b8;
    font-size: .7rem;
    margin-right: 2px;
}
.st-range input[type="date"] {
    background: #0f172a;
    color: #cbd5e1;
    border: 1px solid #334155;
    border-radius: 6px;
    padding: 3px 7px;
    font-size: .73rem;
}
.st-range input[type="date"]:focus {
    outline: none;
    border-color: #64748b;
}
.st-force-range { display:flex; align-items:center; gap:4px; color:#fbbf24; font-size:.72rem; cursor:pointer; }
.st-force-range input { accent-color:#f59e0b; }
.st-title  { font-size: .85rem; font-weight: 700; color: #e2e8f0; }
.st-badge  { font-size: .7rem; padding: 3px 10px; border-radius: 12px; font-weight: 700; }
.st-ready  { background: rgba(148,163,184,.1);  color: #94a3b8;  border: 1px solid rgba(148,163,184,.2); }
.st-running{ background: rgba(251,191,36,.12);  color: #fbbf24;  border: 1px solid rgba(251,191,36,.3); animation: pulse-badge 1s ease infinite; }
.st-ok     { background: rgba(34,197,94,.12);   color: #4ade80;  border: 1px solid rgba(34,197,94,.3); }
.st-warn   { background: rgba(251,191,36,.12);  color: #fbbf24;  border: 1px solid rgba(251,191,36,.3); }
.st-err    { background: rgba(248,113,113,.12); color: #f87171;  border: 1px solid rgba(248,113,113,.3); }
@keyframes pulse-badge { 0%,100%{opacity:1} 50%{opacity:.55} }

.st-btn {
    padding: 5px 14px; font-size: .78rem; border-radius: 6px; border: none;
    font-weight: 600; cursor: pointer; transition: background .12s, opacity .12s;
    display: flex; align-items: center; gap: 6px;
}
.st-btn-run  { background: #C8001A; color: #fff; }
.st-btn-run:hover:not(:disabled) { background: #a50016; }
.st-btn-run:disabled { opacity: .45; cursor: not-allowed; }
.st-btn-clear { background: transparent; color: #64748b; border: 1px solid #334155; }
.st-btn-clear:hover { background: #334155; color: #e2e8f0; }
.st-stats  { font-size: .72rem; color: #64748b; margin-left: auto; display: flex; gap: 16px; }
.st-stats span { display: flex; align-items: center; gap: 4px; }

.sync-terminal {
    flex: 1;
    background: #0d1117;
    overflow-y: auto;
    padding: 12px 16px;
    font-family: 'JetBrains Mono', 'Fira Code', 'Cascadia Code', 'Consolas', ui-monospace, monospace;
    font-size: .76rem;
    line-height: 1.65;
    color: #c9d1d9;
    scroll-behavior: auto;
    border-radius: 0 0 10px 10px;
}
.ll { display: block; white-space: pre-wrap; word-break: break-all; padding: 1px 0; border-radius: 2px; }
.ll:hover      { background: rgba(255,255,255,.04); }
.ll-error      { color: #f85149; }
.ll-warn       { color: #f0c343; }
.ll-success    { color: #3fb950; }
.ll-info       { color: #79c0ff; }
.ll-debug      { color: #6e7681; }
.ll-empty      { color: #484f58; font-style: italic; }
.ll-sep        { border: none; border-top: 1px dashed #21262d; margin: 8px 0; }
.ll-summary    {
    display: block; margin-top: 10px; padding: 8px 12px;
    border-radius: 6px; background: rgba(255,255,255,.04);
    border-left: 3px solid #334155;
}
.ll-summary.ok  { border-left-color: #3fb950; }
.ll-summary.err { border-left-color: #f85149; }

/* Config-Hinweis */
.sync-config-hint {
    padding: 12px 16px;
    background: #fff3cd;
    border: 1px solid #ffc107;
    border-radius: 8px;
    font-size: .82rem;
    margin-bottom: 1rem;
}
</style>

<?php if (!$scriptOk): ?>
<div class="sync-config-hint">
    <strong><i class="bi bi-exclamation-triangle-fill me-1"></i>Konfiguration fehlt.</strong>
    Bitte <code>ORDER_SYNC_SCRIPT</code> in der <code>.env</code> setzen:
    <code>ORDER_SYNC_SCRIPT=/pfad/zu/order.php</code>
    <?php if ($scriptPath !== ''): ?>
    <br>Aktueller Wert: <code><?= e($scriptPath) ?></code> — Datei nicht lesbar.
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="sync-wrap">

  <!-- Toolbar -->
  <div class="sync-toolbar">
    <span class="st-title"><i class="bi bi-arrow-repeat me-1"></i>Order Sync</span>
    <span class="st-badge st-ready" id="st-badge">● Bereit</span>

    <button class="st-btn st-btn-run" id="btn-run"
            <?= $scriptOk ? '' : 'disabled' ?> onclick="startRun()">
      <i class="bi bi-play-fill"></i> Jetzt ausführen
    </button>

        <div class="st-range" title="Optional: nur diesen Datumsbereich erneut synchronisieren">
            <label for="sync-from">Von</label>
            <input type="date" id="sync-from" value="<?= e($prefillFrom) ?>">
            <label for="sync-to">Bis</label>
            <input type="date" id="sync-to" value="<?= e($prefillTo) ?>">
            <button class="st-btn st-btn-run" id="btn-run-range"
                            <?= $scriptOk ? '' : 'disabled' ?> onclick="startRunRange()">
                <i class="bi bi-calendar-range"></i> Bereich erneut syncen
            </button>
            <label class="st-force-range" title="Erfolgreich gesendete Bestellungen im Zeitraum erneut übertragen">
                <input type="checkbox" id="sync-force-range">
                Force erneut senden
            </label>
        </div>
        <span class="small text-secondary" id="sync-range-hint">Bis-Datum inklusive. Bereits erfolgreich gesendete Bestellungen werden übersprungen.</span>

    <button class="st-btn st-btn-clear" onclick="clearTerminal()">
      <i class="bi bi-trash3"></i>
    </button>
    <?php if ($scriptOk): ?>
    <span style="font-size:.72rem;color:#475569;margin-left:4px;" title="<?= e($scriptPath) ?>">
      <i class="bi bi-file-earmark-code me-1"></i><?= e(basename($scriptPath)) ?>
    </span>
    <?php endif; ?>

    <span class="st-stats" id="st-stats">
      <span><i class="bi bi-list-ul"></i> <span id="sb-lines">—</span></span>
      <span><i class="bi bi-stopwatch"></i> <span id="sb-dur">—</span></span>
      <span><i class="bi bi-terminal"></i> Exit <span id="sb-exit">—</span></span>
    </span>
  </div>

  <!-- Terminal -->
  <div class="sync-terminal" id="terminal">
    <span class="ll ll-empty"><?= $scriptOk
        ? 'Bereit. Klicke "Jetzt ausführen" um den Sync zu starten.'
        : 'ORDER_SYNC_SCRIPT nicht konfiguriert — Ausführung nicht möglich.' ?></span>
  </div>

</div>

<script>
const CSRF = <?= json_encode($csrf) ?>;
let evtSrc  = null;
let lines   = 0;
let autoScroll = true;
let runErrors = [];
let runStats = { success: 0, error: 0, skipped: 0 };

const term    = document.getElementById('terminal');
const badge   = document.getElementById('st-badge');
const btnRun  = document.getElementById('btn-run');
const btnRunRange = document.getElementById('btn-run-range');
const sbLines = document.getElementById('sb-lines');
const sbDur   = document.getElementById('sb-dur');
const sbExit  = document.getElementById('sb-exit');

// ── Auto-Scroll deaktivieren beim manuellen Scrollen nach oben ─────────────
term.addEventListener('scroll', () => {
    const atBottom = term.scrollHeight - term.scrollTop - term.clientHeight < 50;
    autoScroll = atBottom;
});

function setBadge(cls, label) {
    badge.className = 'st-badge ' + cls;
    badge.textContent = label;
}

function addLine(text) {
    term.querySelector('.ll-empty')?.remove();
    const el = document.createElement('span');
    el.className = 'll ' + classFor(text);
    el.textContent = text || '​';
    term.appendChild(el);

    const t = String(text || '');
    const tl = t.toLowerCase();

    if (tl.includes('erfolgreich übertragen') || tl.includes('[sent]')) {
        runStats.success++;
    }
    if (tl.includes('[error]')) {
        runStats.error++;
    }
    if (tl.includes('übersprungen') || tl.includes('uebersprungen') || tl.includes('bereits erfolgreich')) {
        runStats.skipped++;
    }

    if (t.includes('[ERROR]')) {
        runErrors.push(t.replace(/^\s*\[ERROR\]\s*/i, '').trim() || t.trim());
    }

    lines++;
    sbLines.textContent = lines.toLocaleString('de-DE') + ' Zeilen';
    if (autoScroll) term.scrollTop = term.scrollHeight;
}

function addSummary(exitCode, duration) {
    const ok   = exitCode === 0;
    const el   = document.createElement('span');
    el.className = 'll ll-summary ' + (ok ? 'ok' : 'err');
    el.textContent = ok
        ? `✓ Sync abgeschlossen — Exit 0, Laufzeit ${duration}s`
        : `✗ Sync mit Fehler beendet — Exit ${exitCode}, Laufzeit ${duration}s`;
    term.appendChild(el);
    if (autoScroll) term.scrollTop = term.scrollHeight;
}

function addErrorListSummary() {
    if (!runErrors.length) return;

    const unique = [];
    const seen = new Set();
    for (const msg of runErrors) {
        const key = String(msg || '').trim().toLowerCase();
        if (!key || seen.has(key)) continue;
        seen.add(key);
        unique.push(msg);
    }

    const head = document.createElement('span');
    head.className = 'll ll-summary err';
    head.textContent = `Fehlerliste (${unique.length})`; 
    term.appendChild(head);

    unique.forEach((msg, idx) => {
        const row = document.createElement('span');
        row.className = 'll ll-error';
        row.textContent = `${idx + 1}. ${msg}`;
        term.appendChild(row);
    });

    if (autoScroll) term.scrollTop = term.scrollHeight;
}

function addRunStatsSummary() {
    const total = runStats.success + runStats.error + runStats.skipped;
    if (total === 0) return;

    const row = document.createElement('span');
    row.className = 'll ll-summary ' + (runStats.error > 0 ? 'err' : 'ok');
    row.textContent = `Statistik: Erfolgreich ${runStats.success} | Fehler ${runStats.error} | Übersprungen ${runStats.skipped}`;
    term.appendChild(row);
    if (autoScroll) term.scrollTop = term.scrollHeight;
}

function classFor(t) {
    const u = t.toUpperCase();
    if (/\[ERROR\]|\bFATAL\b|\bEXCEPTION\b|\bSTDERR\b/.test(u)) return 'll-error';
    if (/\[WARN\]|\bWARNING\b/.test(u))                          return 'll-warn';
    if (/\[SENT\]|\bERFOLG\b|\bDONE\b/.test(u) || t === 'done') return 'll-success';
    if (/\[INFO\]/.test(u))                                      return 'll-info';
    if (/\[DEBUG\]/.test(u))                                     return 'll-debug';
    return '';
}

function clearTerminal() {
    if (evtSrc) return; // laufenden Sync nicht abbrechen
    term.innerHTML = '<span class="ll ll-empty">Terminal geleert.</span>';
    lines = 0;
    runErrors = [];
    runStats = { success: 0, error: 0, skipped: 0 };
    sbLines.textContent = '—';
    sbDur.textContent   = '—';
    sbExit.textContent  = '—';
    setBadge('st-ready', '● Bereit');
}

function startRunRange() {
    const from = (document.getElementById('sync-from')?.value || '').trim();
    const to   = (document.getElementById('sync-to')?.value || '').trim();
    const force = document.getElementById('sync-force-range')?.checked === true;
    if (!from || !to) {
        alert('Bitte Von- und Bis-Datum setzen.');
        return;
    }
    if (from > to) {
        alert('Ungültiger Zeitraum: Von liegt nach Bis.');
        return;
    }
    if (force && !confirm(`Force-Sync für ${from} bis ${to}: bereits erfolgreich gesendete Bestellungen werden erneut an Business Central übertragen. Fortfahren?`)) {
        return;
    }
    startRun(from, to, force);
}

function startRun(fromDate = '', toDate = '', forceRange = false) {
    if (evtSrc) return;

    // Terminal leeren, Separator wenn vorheriger Lauf
    if (lines > 0) {
        const sep = document.createElement('hr');
        sep.className = 'll-sep';
        term.appendChild(sep);
    } else {
        term.innerHTML = '';
    }
    lines = 0;
    runErrors = [];
    runStats = { success: 0, error: 0, skipped: 0 };
    autoScroll = true;

    btnRun.disabled = true;
    if (btnRunRange) btnRunRange.disabled = true;
    setBadge('st-running', '● Läuft…');
    sbDur.textContent  = '—';
    sbExit.textContent = '—';

    let url = `ordersync.php?action=run&csrf=${encodeURIComponent(CSRF)}&_=${Date.now()}`;
    if (fromDate && toDate) {
        url += `&from=${encodeURIComponent(fromDate)}&to=${encodeURIComponent(toDate)}`;
        if (forceRange) url += '&force=1';
        addLine(`[INFO] Starte Datumsbereich-Resync: ${fromDate} bis ${toDate}`);
        if (forceRange) addLine('[WARN] Force aktiviert: bereits erfolgreiche Bestellungen werden erneut übertragen.');
    }
    evtSrc = new EventSource(url);

    evtSrc.addEventListener('start', (e) => {
        const d = JSON.parse(e.data);
        addLine(`[${d.ts}][START] Skript gestartet.`);
    });

    evtSrc.addEventListener('line', (e) => {
        const d = JSON.parse(e.data);
        addLine(d.text);
    });

    evtSrc.addEventListener('done', (e) => {
        const d = JSON.parse(e.data);
        addSummary(d.exitCode, d.duration);
        addRunStatsSummary();
        addErrorListSummary();

        sbDur.textContent  = d.duration + 's';
        sbExit.textContent = d.exitCode;

        if (d.exitCode === 0 && runErrors.length > 0) {
            setBadge('st-warn', '● Abgeschlossen mit Fehlern');
        } else {
            setBadge(d.exitCode === 0 ? 'st-ok' : 'st-err',
                     d.exitCode === 0 ? '● Abgeschlossen' : '● Fehler (Exit ' + d.exitCode + ')');
        }

        evtSrc.close(); evtSrc = null;
        btnRun.disabled = false;
        if (btnRunRange) btnRunRange.disabled = false;
    });

    evtSrc.addEventListener('error', (e) => {
        let msg = 'Verbindungsfehler.';
        try { msg = JSON.parse(e.data ?? '{}').message ?? msg; } catch (_) {}
        addLine('[ERROR] ' + msg);
        setBadge('st-err', '● Fehler');
        evtSrc.close(); evtSrc = null;
        btnRun.disabled = false;
        if (btnRunRange) btnRunRange.disabled = false;
    });

    evtSrc.onerror = () => {
        if (!evtSrc) return;
        // SSE-Stream zu Ende (normales Ende nach done-Event bereits handled)
        evtSrc.close(); evtSrc = null;
        btnRun.disabled = false;
        if (btnRunRange) btnRunRange.disabled = false;
        if (badge.classList.contains('st-running')) {
            setBadge('st-err', '● Stream unterbrochen');
        }
    };
}

// ── Letzten Lauf-Log beim Start laden (falls konfiguriert) ─────────────────
(async () => {
    try {
        const r = await fetch('ordersync.php?action=lastlog&_=' + Date.now(), { cache: 'no-store' });
        const d = await r.json();
        if (!d.ok || !d.lines?.length) return;

        term.innerHTML = '';
        const frag = document.createDocumentFragment();

        // Header
        const hdr = document.createElement('span');
        hdr.className = 'll ll-debug';
        hdr.textContent = `── Letzter Lauf: ${d.mtime} ──`;
        frag.appendChild(hdr);

        for (const line of d.lines) {
            const el = document.createElement('span');
            el.className = 'll ' + classFor(line);
            el.textContent = line;
            frag.appendChild(el);
            lines++;
        }

        term.appendChild(frag);
        sbLines.textContent = lines.toLocaleString('de-DE') + ' Zeilen';

        // Zum Ende scrollen
        term.scrollTop = term.scrollHeight;
    } catch (_) { /* lastlog optional */ }
})();
</script>
<?php
layoutEnd();
