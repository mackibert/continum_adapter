<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

requireModule('logs');

// ── Log-Definitionen ─────────────────────────────────────────────────────────
$LA_DEFS = [
    'syslog' => [
        'path'  => '/var/log/syslog',
        'label' => 'syslog',
        'color' => '#8395a7',
        'icon'  => 'bi-server',
        'type'  => 'syslog',
    ],
    'access' => [
        'path'  => [
            '/var/log/apache2/app01-live_access.log',
            '/var/log/apache2/access.log',
            '/var/log/httpd/access_log',
            '/var/log/nginx/access.log',
        ],
        'label' => 'access.log',
        'color' => '#54a0ff',
        'icon'  => 'bi-arrow-left-right',
        'type'  => 'access',
    ],
    'error'  => [
        'path'  => [
            '/var/log/apache2/app01-live_error.log',
            '/var/log/apache2/error.log',
            '/var/log/httpd/error_log',
            '/var/log/nginx/error.log',
        ],
        'label' => 'error.log',
        'color' => '#ff6b6b',
        'icon'  => 'bi-exclamation-triangle-fill',
        'type'  => 'error',
    ],
];

// ── Helpers ──────────────────────────────────────────────────────────────────

function laParseTs(string $line, string $type): ?int {
    switch ($type) {
        case 'syslog':
            if (preg_match('/^(\w{3}\s+\d{1,2}\s+\d{2}:\d{2}:\d{2})/', $line, $m)) {
                $year = (int)date('Y');
                $ts   = strtotime($m[1] . ' ' . $year);
                if ($ts !== false && $ts > time() + 86400) $ts = strtotime($m[1] . ' ' . ($year - 1));
                return ($ts !== false && $ts > 0) ? $ts : null;
            }
            return null;
        case 'access':
            if (preg_match('/\[(\d{1,2}\/\w{3}\/\d{4}:\d{2}:\d{2}:\d{2})(\s+[+-]\d{4})?\]/', $line, $m)) {
                $tz = isset($m[2]) ? trim($m[2]) : '+0000';
                $dt = DateTime::createFromFormat('j/M/Y:H:i:s O', $m[1] . ' ' . $tz);
                return ($dt !== false) ? $dt->getTimestamp() : null;
            }
            return null;
        case 'error':
            if (preg_match('/^\[(?:\w{3}\s+)?(\w{3}\s+\d{1,2}\s+\d{2}:\d{2}:\d{2})(?:\.\d+)?\s+(\d{4})\]/', $line, $m)) {
                $ts = strtotime($m[1] . ' ' . $m[2]);
                return ($ts !== false && $ts > 0) ? $ts : null;
            }
            return null;
    }
    return null;
}

function laLevel(string $line, string $type): string {
    switch ($type) {
        case 'syslog':
            $l = strtolower($line);
            if (str_contains($l, 'emerg'))   return 'emerg';
            if (str_contains($l, 'alert'))   return 'alert';
            if (str_contains($l, 'crit'))    return 'crit';
            if (preg_match('/\berr(or|)\b/', $l)) return 'error';
            if (str_contains($l, 'warn'))    return 'warn';
            if (str_contains($l, 'notice'))  return 'notice';
            if (str_contains($l, 'debug'))   return 'debug';
            return 'info';
        case 'access':
            if (preg_match('/" (\d{3}) /', $line, $m)) {
                $c = (int)$m[1];
                if ($c >= 500) return 'error';
                if ($c >= 400) return 'warn';
                if ($c >= 300) return 'notice';
                return 'info';
            }
            return 'info';
        case 'error':
            if (preg_match('/\]\s+\[(?:\w+:)?(\w+)\]\s+/', $line, $m)) {
                $v = strtolower($m[1]);
                if (in_array($v, ['emerg','alert','crit','error','warn','notice','info','debug'], true)) return $v;
            }
            return 'error';
    }
    return 'info';
}

function laLevelRowCls(string $level): string {
    return match($level) {
        'emerg','alert','crit','error' => 'er',
        'warn'   => 'wa',
        'notice' => 'no',
        'debug'  => 'de',
        default  => '',
    };
}

function laReadLines(string|array $path, int $max = 10000): array|string {
    $paths = is_array($path) ? $path : [$path];

    $resolved = null;
    $unreadable = null;

    foreach ($paths as $candidate) {
        if (!is_string($candidate) || $candidate === '') continue;
        if (!file_exists($candidate)) continue;
        if (is_readable($candidate)) {
            $resolved = $candidate;
            break;
        }
        $unreadable ??= $candidate;
    }

    if ($resolved === null) {
        if ($unreadable !== null) {
            return 'Keine Leseberechtigung für: ' . basename($unreadable) . ' (ggf. www-data in Gruppe adm hinzufügen)';
        }
        $searched = implode(', ', array_map('basename', array_filter($paths, fn($p) => is_string($p) && $p !== '')));
        return 'Datei nicht gefunden: ' . ($searched !== '' ? $searched : 'unbekannt');
    }

    $path = $resolved;
    if (function_exists('shell_exec')) {
        $out = @shell_exec('tail -n ' . $max . ' ' . escapeshellarg($path) . ' 2>/dev/null');
        if ($out !== null && $out !== '') {
            return array_values(array_filter(explode("\n", rtrim($out, "\n")), fn($l) => $l !== ''));
        }
    }
    $fh = @fopen($path, 'r');
    if (!$fh) return 'Datei kann nicht geöffnet werden';
    fseek($fh, 0, SEEK_END);
    $size  = ftell($fh);
    $chunk = min($size, $max * 250);
    if ($chunk > 0) {
        fseek($fh, $size - $chunk);
        $content = fread($fh, $chunk);
        fclose($fh);
        $lines = explode("\n", $content);
        if ($size > $chunk) array_shift($lines);
        return array_values(array_filter(array_slice($lines, -$max), fn($l) => $l !== ''));
    }
    fclose($fh);
    return [];
}

function laFilter(array $lines, string $type, int $from, int $to): array {
    $out = [];
    foreach ($lines as $line) {
        $ts = laParseTs($line, $type);
        if ($ts === null || $ts < $from || $ts > $to) continue;
        $out[] = ['ts' => $ts, 'line' => $line, 'type' => $type, 'level' => laLevel($line, $type)];
    }
    return $out;
}

function laSyslogParts(string $line): array {
    preg_match('/^\w{3}\s+\d{1,2}\s+(\d{2}:\d{2}:\d{2})\s+(\S+)\s+([^\[:\s][^:]*(?:\[\d+\])?):\s*(.*)$/', $line, $m);
    return ['time'=>$m[1]??'','host'=>$m[2]??'','proc'=>$m[3]??'','msg'=>$m[4]??$line];
}

function laAccessParts(string $line): array {
    preg_match('/^(\S+)\s+\S+\s+(\S+)\s+\[\S+:(\d{2}:\d{2}:\d{2})[^\]]*\]\s+"([A-Z]+)\s+(\S+)[^"]*"\s+(\d{3})\s+(\S+)(?:\s+"([^"]*)")?(?:\s+"([^"]*)")?/', $line, $m);
    return ['ip'=>$m[1]??'','time'=>$m[3]??'','method'=>$m[4]??'','path'=>$m[5]??'','status'=>$m[6]??'','size'=>$m[7]??'-','ref'=>$m[8]??'','agent'=>$m[9]??''];
}

function laErrorParts(string $line): array {
    preg_match('/^\[(?:\w{3}\s+)?(\w{3}\s+\d{1,2}\s+\d{2}:\d{2}:\d{2})(?:\.\d+)?\s+\d{4}\]\s+\[([^\]]*)\]\s+(?:\[pid\s+(\d+)\]\s+)?(?:\[client\s+([^\]]+)\]\s+)?(.*)$/', $line, $m);
    $modLvl = explode(':', $m[2] ?? '', 2);
    return ['time'=>$m[1]??'','module'=>$modLvl[0]??'','level'=>$modLvl[1]??($m[2]??''),'pid'=>$m[3]??'','client'=>$m[4]??'','msg'=>$m[5]??$line];
}

function laStatusBadgeCls(string $s): string {
    $c = (int)$s;
    if ($c >= 500) return 'badge-err';
    if ($c >= 400) return 'badge-wa';
    if ($c >= 300) return 'badge-no';
    return 'badge-ok';
}

function laMethodCls(string $m): string {
    return match(strtoupper($m)) {
        'GET'    => 'badge-get',
        'POST'   => 'badge-post',
        'PUT','PATCH' => 'badge-put',
        'DELETE' => 'badge-del',
        default  => 'badge-sec',
    };
}

function laFmtBytes(string $s): string {
    if (!is_numeric($s) || (int)$s <= 0) return '-';
    $n = (int)$s;
    if ($n >= 1048576) return number_format($n / 1048576, 1) . 'M';
    if ($n >= 1024)    return number_format($n / 1024, 1) . 'K';
    return $n . 'B';
}

// ── AJAX: KI-Analyse ─────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'ai_analyse' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { echo json_encode(['error' => 'CSRF-Fehler']); exit; }

    $fromTs = (int)($_POST['from'] ?? 0);
    $toTs   = (int)($_POST['to']   ?? time());
    if ($fromTs <= 0 || $fromTs >= $toTs) { echo json_encode(['error' => 'Ungültiger Zeitraum']); exit; }

    $apiKey = env('ANTHROPIC_API_KEY', '');
    if (!$apiKey) { echo json_encode(['error' => 'ANTHROPIC_API_KEY fehlt in .env']); exit; }

    $all = [];
    foreach ($LA_DEFS as $key => $def) {
        $raw = laReadLines($def['path'], 8000);
        if (is_string($raw)) continue;
        foreach (laFilter($raw, $key, $fromTs, $toTs) as $e) $all[] = $e;
    }
    usort($all, fn($a, $b) => $a['ts'] - $b['ts']);

    $total  = count($all);
    if ($total === 0) { echo json_encode(['error' => 'Keine Log-Einträge im gewählten Zeitraum']); exit; }

    // Tail of aggregated log, limited to ~10 000 tokens (≈ 30 000 chars)
    $charBudget = 30000;
    $charCount  = 0;
    $sample     = [];
    foreach (array_reverse($all) as $e) {
        $charCount += strlen($e['line']) + 10; // +10 for "[TYPE] " prefix + newline
        if ($charCount > $charBudget) break;
        $sample[] = $e;
    }
    $sample = array_reverse($sample);
    $sent   = count($sample);

    $fromStr = date('d.m.Y H:i:s', $fromTs);
    $toStr   = date('d.m.Y H:i:s', $toTs);
    $logText = implode("\n", array_map(fn($e) => '[' . strtoupper($e['type']) . '] ' . $e['line'], $sample));

    $prompt = "Analysiere die Server-Logs ({$fromStr} – {$toStr}, letzte {$sent} von {$total} Zeilen) auf Deutsch.\n"
            . "Nur Fakten. Keine Spekulation. Maximal 400 Wörter.\n\n"
            . "**1. ZUSAMMENFASSUNG** (2-3 Sätze)\n\n"
            . "**2. KRITISCHE FEHLER** (Auflistung mit Häufigkeit — nur wenn vorhanden)\n\n"
            . "**3. WARNUNGEN** (Top-Warnungen — nur wenn vorhanden)\n\n"
            . "**4. SICHERHEIT** (Verdächtige IPs, Auth-Fehler, Scan-Versuche — nur wenn erkennbar)\n\n"
            . "**5. PERFORMANCE** (Langsame Requests, Fehler-Cluster — nur wenn erkennbar)\n\n"
            . "**6. HANDLUNGSEMPFEHLUNGEN** (Konkret, priorisiert)\n\n"
            . "---\n" . $logText . "\n---";

    if (!function_exists('curl_init')) { echo json_encode(['error' => 'cURL nicht verfügbar']); exit; }
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['model' => 'claude-haiku-4-5-20251001', 'max_tokens' => 1500,
            'messages' => [['role' => 'user', 'content' => $prompt]]]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json',
            'x-api-key: ' . $apiKey, 'anthropic-version: 2023-06-01'],
        CURLOPT_TIMEOUT        => 55,
    ]);
    $resp = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $curlErr = curl_error($ch); curl_close($ch);
    if ($curlErr) { echo json_encode(['error' => 'cURL: ' . $curlErr]); exit; }
    $dec = json_decode($resp, true);
    if ($code !== 200) { echo json_encode(['error' => 'API ' . $code . ': ' . ($dec['error']['message'] ?? $resp)]); exit; }
    echo json_encode(['ok' => true, 'analysis' => trim($dec['content'][0]['text'] ?? ''),
        'model' => $dec['model'] ?? '', 'sent' => $sent, 'total' => $total, 'ts' => date('d.m.Y H:i')]);
    exit;
}

// ── Hauptseite ───────────────────────────────────────────────────────────────
require_once __DIR__ . '/layout.php';

// Filter
$presets  = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '48h' => 172800, '7d' => 604800];
$preset   = $_GET['preset'] ?? '1h';
$cFrom    = $_GET['from_custom'] ?? '';
$cTo      = $_GET['to_custom']   ?? '';

if ($cFrom && $cTo) {
    $fromTs = strtotime($cFrom) ?: time() - 3600;
    $toTs   = strtotime($cTo)   ?: time();
    if ($fromTs > $toTs) [$fromTs, $toTs] = [$toTs, $fromTs];
    $preset = 'custom';
} elseif (isset($presets[$preset])) {
    $toTs   = time();
    $fromTs = $toTs - $presets[$preset];
} else {
    $toTs   = time();
    $fromTs = $toTs - 3600;
    $preset = '1h';
}
$fromTs = max($fromTs, $toTs - 31 * 86400); // cap at 31 days

// Logs lesen & filtern
$logResults = [];
$merged     = [];
foreach ($LA_DEFS as $key => $def) {
    $raw      = laReadLines($def['path'], 10000);
    $isErr    = is_string($raw);
    $filtered = $isErr ? [] : laFilter($raw, $key, $fromTs, $toTs);
    usort($filtered, fn($a, $b) => $a['ts'] - $b['ts']);
    $logResults[$key] = [
        'def'      => $def,
        'lines'    => $filtered,
        'rawCount' => $isErr ? 0 : count($raw),
        'err'      => $isErr ? $raw : null,
    ];
    foreach ($filtered as $e) $merged[] = $e;
}
usort($merged, fn($a, $b) => $a['ts'] - $b['ts']);
$totalMerged   = count($merged);
$mergedDisplay = array_slice($merged, 0, 2000); // max 2000 in aggregated stream

layoutStart('Log-Analyse', 'log_analyse', 'log_analyse');
?>
<style>
/* ── Dark log container ─────────────────────────────────────────────── */
.la-container {
    background: #161b22;
    font-family: 'SF Mono','Fira Code','Consolas','Liberation Mono',monospace;
    font-size: .72rem;
    line-height: 1.55;
    color: #c9d1d9;
    border-radius: 0 0 8px 8px;
}

/* ── Aggregated stream ─────────────────────────────────────────────── */
.la-agg { height: 25vh; min-height: 140px; overflow-y: auto; padding: .25rem 0; }
.la-agg::-webkit-scrollbar { width: 4px; }
.la-agg::-webkit-scrollbar-track { background: transparent; }
.la-agg::-webkit-scrollbar-thumb { background: #30363d; border-radius: 4px; }

.la-row {
    display: flex; align-items: center; gap: .55rem;
    padding: 1px .75rem; border-left: 2px solid transparent;
}
.la-row:hover { background: rgba(255,255,255,.04); }
.la-row.er    { border-left-color: #ff6b6b; background: rgba(255,107,107,.07); color: #ff9f9f; }
.la-row.wa    { border-left-color: #feca57; background: rgba(254,202,87,.06);  color: #ffd980; }
.la-row.no    { color: #74b9ff; }
.la-row.de    { color: #3d4451; }

.la-ts  { color: #6e7681; min-width: 64px; flex-shrink: 0; }
.la-src { min-width: 68px; flex-shrink: 0; font-weight: 700; font-size: .65rem; letter-spacing: .04em; }
.la-lvl { min-width: 40px; flex-shrink: 0; font-size: .62rem; text-transform: uppercase; color: inherit; opacity: .7; }
.la-msg-cell { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

/* ── Individual log viewer ─────────────────────────────────────────── */
.lv-wrap {
    max-height: 420px; overflow-y: auto;
    scrollbar-width: thin; scrollbar-color: #30363d transparent;
}
.lv-wrap::-webkit-scrollbar { width: 4px; }
.lv-wrap::-webkit-scrollbar-track { background: transparent; }
.lv-wrap::-webkit-scrollbar-thumb { background: #30363d; border-radius: 4px; }

.lv-row {
    display: flex; align-items: baseline; gap: .45rem;
    padding: 1px .75rem; border-left: 2px solid transparent;
}
.lv-row:hover { background: rgba(255,255,255,.04); }
.lv-row.er    { border-left-color: #ff6b6b; background: rgba(255,107,107,.07); color: #ff9f9f; }
.lv-row.wa    { border-left-color: #feca57; background: rgba(254,202,87,.06);  color: #ffd980; }
.lv-row.no    { color: #74b9ff; }
.lv-row.de    { color: #3d4451; }

.lv-ln   { min-width: 38px; text-align: right; color: #3d4451; flex-shrink: 0; font-size: .63rem; user-select: none; }
.lv-ts   { color: #6e7681; min-width: 64px; flex-shrink: 0; }
.lv-host { color: #484f58; min-width: 70px; flex-shrink: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lv-proc { color: #d2a679; min-width: 90px; flex-shrink: 0; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lv-msg  { flex: 1; min-width: 0; word-break: break-all; }
.lv-ip   { min-width: 108px; flex-shrink: 0; color: #6e7681; }
.lv-path { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.lv-size { min-width: 42px; text-align: right; flex-shrink: 0; color: #6e7681; }
.lv-mod  { min-width: 60px; flex-shrink: 0; color: #484f58; }

/* ── Inline badges for log viewer ──────────────────────────────────── */
.lbadge {
    display: inline-block; font-size: .6rem; padding: 0px 5px; border-radius: 3px;
    font-weight: 700; letter-spacing: .03em; flex-shrink: 0;
}
.badge-get  { background: #1f6feb; color: #fff; }
.badge-post { background: #238636; color: #fff; }
.badge-put  { background: #9e6a03; color: #fff; }
.badge-del  { background: #b62324; color: #fff; }
.badge-sec  { background: #484f58; color: #c9d1d9; }
.badge-ok   { background: #238636; color: #fff; }
.badge-no   { background: #1f6feb; color: #fff; }
.badge-wa   { background: #9e6a03; color: #fff; }
.badge-err  { background: #b62324; color: #fff; }
.badge-lvl-err { background: rgba(255,107,107,.2); color: #ff9f9f; border: 1px solid rgba(255,107,107,.4); }
.badge-lvl-wa  { background: rgba(254,202,87,.2);  color: #ffd980; border: 1px solid rgba(254,202,87,.4); }
.badge-lvl-no  { background: rgba(116,185,255,.2); color: #74b9ff; border: 1px solid rgba(116,185,255,.4); }
.badge-lvl-de  { background: rgba(61,68,81,.3);    color: #6e7681; border: 1px solid rgba(61,68,81,.5); }
.badge-lvl-ok  { background: rgba(35,134,54,.2);   color: #56d364; border: 1px solid rgba(35,134,54,.4); }

/* ── Analysis box ──────────────────────────────────────────────────── */
.la-analysis { font-size: .82rem; line-height: 1.7; white-space: pre-wrap; }
.la-analysis-wrap { background: #f8f9fa; border-radius: 8px; padding: .75rem 1rem; border: 1px solid #e9ecef; }

/* ── Tab header ────────────────────────────────────────────────────── */
.la-tab-header {
    background: #161b22; border-radius: 0;
    padding: .3rem .75rem;
    display: flex; align-items: center; gap: .5rem;
    font-size: .7rem; color: #6e7681; border-bottom: 1px solid #30363d;
}
</style>

<div class="container-fluid py-3">

<!-- ── Filter ───────────────────────────────────────────────────────────── -->
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="GET" action="log_analyse.php" id="laForm">
            <div class="row g-2 align-items-end">
                <!-- Preset-Buttons -->
                <div class="col-12 col-md-auto">
                    <label class="form-label small fw-semibold mb-1">Zeitraum</label>
                    <div class="d-flex gap-1 flex-wrap" id="laPresets">
                        <?php foreach (['1h'=>'1 Std','6h'=>'6 Std','24h'=>'24 Std','48h'=>'48 Std','7d'=>'7 Tage'] as $k=>$lbl): ?>
                        <button type="button" class="btn btn-sm <?= $preset === $k ? 'btn-secondary' : 'btn-outline-secondary' ?>"
                                data-preset="<?= $k ?>"><?= $lbl ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <!-- Custom range -->
                <div class="col-md-3">
                    <label class="form-label small fw-semibold mb-1">Von</label>
                    <input type="datetime-local" name="from_custom" id="laFrom" class="form-control form-control-sm"
                           value="<?= e(date('Y-m-d\TH:i', $fromTs)) ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold mb-1">Bis</label>
                    <input type="datetime-local" name="to_custom" id="laTo" class="form-control form-control-sm"
                           value="<?= e(date('Y-m-d\TH:i', $toTs)) ?>">
                </div>
                <div class="col-auto d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-funnel-fill me-1"></i>Laden
                    </button>
                    <button type="button" id="btnAiAnalyse" class="btn btn-outline-success btn-sm"
                            data-csrf="<?= e(csrfToken()) ?>">
                        <i class="bi bi-cpu-fill me-1"></i>KI-Analyse
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ── Stats ─────────────────────────────────────────────────────────────── -->
<div class="row g-2 mb-3">
    <!-- Zeitraum -->
    <div class="col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background:rgba(108,117,125,.07)">
            <div class="card-body py-2">
                <div class="small text-muted">Zeitraum</div>
                <div class="fw-semibold" style="font-size:.82rem">
                    <?= e(date('d.m.Y H:i', $fromTs)) ?> –<br><?= e(date('d.m.Y H:i', $toTs)) ?>
                </div>
            </div>
        </div>
    </div>
    <?php foreach ($logResults as $key => $res): ?>
    <div class="col-md-3">
        <div class="card border-0 shadow-sm h-100" style="background:rgba(<?= $key==='syslog'?'131,149,167':''.($key==='access'?'84,160,255':'255,107,107') ?>,.08)">
            <div class="card-body py-2">
                <div class="d-flex align-items-center gap-1 mb-1">
                    <i class="bi <?= e($res['def']['icon']) ?>" style="color:<?= e($res['def']['color']) ?>"></i>
                    <span class="small fw-semibold" style="color:<?= e($res['def']['color']) ?>"><?= e($res['def']['label']) ?></span>
                </div>
                <?php if ($res['err']): ?>
                <div class="text-danger" style="font-size:.72rem"><i class="bi bi-exclamation-triangle me-1"></i><?= e($res['err']) ?></div>
                <?php else: ?>
                <div class="fw-bold fs-5" style="color:<?= e($res['def']['color']) ?>"><?= number_format(count($res['lines']), 0, ',', '.') ?></div>
                <div class="text-muted" style="font-size:.72rem">von <?= number_format($res['rawCount'], 0, ',', '.') ?> gelesenen Zeilen</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- ── Aggregierte Logs ───────────────────────────────────────────────────── -->
<div class="card mb-3 border-0 shadow-sm overflow-hidden">
    <div class="card-header d-flex align-items-center gap-2 py-2" style="background:#21262d;border-bottom:1px solid #30363d;color:#c9d1d9">
        <i class="bi bi-layers-half" style="color:#54a0ff"></i>
        <span class="fw-bold small">Aggregierter Log-Stream</span>
        <span class="text-muted ms-1" style="font-size:.72rem">alle Quellen · chronologisch</span>
        <?php if ($totalMerged > 0): ?>
        <span class="ms-auto badge" style="background:#30363d;color:#8b949e;font-size:.65rem">
            <?= $totalMerged > count($mergedDisplay) ? number_format(count($mergedDisplay),0,',','.') . ' von ' . number_format($totalMerged,0,',','.') : number_format($totalMerged,0,',','.') ?> Zeilen
        </span>
        <?php endif; ?>
    </div>
    <div class="la-container">
        <div class="la-agg" id="laAgg">
        <?php if (empty($mergedDisplay)): ?>
        <div class="la-row de" style="padding: .5rem .75rem">
            <span class="la-msg-cell">— Keine Einträge im gewählten Zeitraum —</span>
        </div>
        <?php else: ?>
        <?php foreach ($mergedDisplay as $e):
            $lv  = $e['level'];
            $cls = laLevelRowCls($lv);
            $src = $LA_DEFS[$e['type']];
            $ts  = date('H:i:s', $e['ts']);
            // Extract short message
            $msg = match($e['type']) {
                'syslog' => preg_replace('/^\w{3}\s+\d{1,2}\s+\d{2}:\d{2}:\d{2}\s+\S+\s+/', '', $e['line']),
                'access' => preg_replace('/^[^\[]+\[[^\]]+\]\s+/', '', $e['line']),
                'error'  => preg_replace('/^\[[^\]]+\]\s+(?:\[[^\]]+\]\s+)*/', '', $e['line']),
                default  => $e['line'],
            };
        ?>
        <div class="la-row <?= $cls ?>">
            <span class="la-ts"><?= $ts ?></span>
            <span class="la-src" style="color:<?= e($src['color']) ?>">[<?= e(strtoupper($e['type'])) ?>]</span>
            <span class="la-lvl"><?= e($lv) ?></span>
            <span class="la-msg-cell"><?= e(mb_substr($msg, 0, 200)) ?></span>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
        </div>
    </div>
</div>

<!-- ── KI-Analyse ────────────────────────────────────────────────────────── -->
<div class="card mb-3 border-0 shadow-sm">
    <div class="card-header d-flex align-items-center gap-2 py-2">
        <i class="bi bi-cpu-fill text-success"></i>
        <span class="fw-bold">KI-Analyse</span>
        <span class="text-muted small" id="laAiMeta"></span>
        <button type="button" id="btnAiAnalyse2" class="btn btn-sm btn-outline-success ms-auto no-print"
                data-csrf="<?= e(csrfToken()) ?>">
            <i class="bi bi-cpu-fill me-1"></i>Analysieren
        </button>
    </div>
    <div class="card-body" id="laAiBody">
        <div class="text-muted small fst-italic">
            <i class="bi bi-info-circle me-1"></i>Klick auf „Analysieren" (oben) oder „KI-Analyse" im Filter, um die Logs mit KI zu analysieren.
        </div>
        <div id="laAiSpinner" class="d-none py-3 text-center text-muted small">
            <div class="spinner-border spinner-border-sm me-2"></div>Analysiere Logs… (kann 20–40 Sek. dauern)
        </div>
        <div id="laAiError" class="d-none text-danger small mt-1"></div>
        <div id="laAiResult" class="d-none">
            <div class="la-analysis-wrap"><div class="la-analysis" id="laAiText"></div></div>
        </div>
    </div>
</div>

<!-- ── Einzelne Log-Dateien ──────────────────────────────────────────────── -->
<div class="card border-0 shadow-sm overflow-hidden">
    <div class="card-header p-0" style="background:#21262d;border-bottom:1px solid #30363d">
        <ul class="nav nav-tabs border-0" id="laTabs" role="tablist" style="padding: .3rem .5rem 0">
            <?php foreach ($logResults as $key => $res): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $key === 'syslog' ? 'active' : '' ?>"
                        id="laTab-<?= $key ?>" data-bs-toggle="tab"
                        data-bs-target="#laPane-<?= $key ?>" type="button" role="tab"
                        style="font-size:.8rem;padding:.35rem .75rem;color:<?= $res['err'] ? '#ff6b6b' : e($res['def']['color']) ?>;border-color:transparent">
                    <i class="bi <?= e($res['def']['icon']) ?> me-1"></i><?= e($res['def']['label']) ?>
                    <span class="badge ms-1" style="background:#30363d;color:#8b949e;font-size:.6rem">
                        <?= number_format(count($res['lines']), 0, ',', '.') ?>
                    </span>
                </button>
            </li>
            <?php endforeach; ?>
        </ul>
    </div>

    <div class="tab-content la-container">
    <?php foreach ($logResults as $key => $res):
        $def     = $res['def'];
        $display = array_slice($res['lines'], 0, 1000);
    ?>
    <div class="tab-pane fade <?= $key === 'syslog' ? 'show active' : '' ?>"
         id="laPane-<?= $key ?>" role="tabpanel">

        <?php if ($res['err']): ?>
        <div class="la-tab-header">
            <i class="bi bi-exclamation-triangle text-danger"></i>
            <span class="text-danger"><?= e($res['err']) ?></span>
        </div>

        <?php elseif (empty($display)): ?>
        <div class="la-tab-header">
            <span>— Keine Einträge im gewählten Zeitraum —</span>
        </div>

        <?php else: ?>

        <!-- Tab-Header mit Spalten-Labels -->
        <div class="la-tab-header">
            <?php if ($key === 'syslog'): ?>
            <span style="min-width:38px;flex-shrink:0">#</span>
            <span style="min-width:64px;flex-shrink:0">Zeit</span>
            <span style="min-width:70px;flex-shrink:0">Host</span>
            <span style="min-width:90px;flex-shrink:0">Prozess</span>
            <span>Nachricht</span>
            <?php elseif ($key === 'access'): ?>
            <span style="min-width:38px;flex-shrink:0">#</span>
            <span style="min-width:64px;flex-shrink:0">Zeit</span>
            <span style="min-width:108px;flex-shrink:0">IP</span>
            <span style="min-width:44px;flex-shrink:0">Meth.</span>
            <span style="flex:1">Pfad</span>
            <span style="min-width:34px;flex-shrink:0">Status</span>
            <span style="min-width:42px;text-align:right;flex-shrink:0">Größe</span>
            <?php else: ?>
            <span style="min-width:38px;flex-shrink:0">#</span>
            <span style="min-width:64px;flex-shrink:0">Zeit</span>
            <span style="min-width:60px;flex-shrink:0">Modul</span>
            <span style="min-width:40px;flex-shrink:0">Level</span>
            <span>Nachricht</span>
            <?php endif; ?>
            <span class="ms-auto"><?= count($res['lines']) > count($display) ? count($display).' von '.number_format(count($res['lines']),0,',','.') : number_format(count($res['lines']),0,',','.') ?> Zeilen</span>
        </div>

        <div class="lv-wrap" id="lv-<?= $key ?>">
        <?php foreach ($display as $ln => $e):
            $cls = laLevelRowCls($e['level']);
        ?>

        <?php if ($key === 'syslog'):
            $p = laSyslogParts($e['line']); ?>
        <div class="lv-row <?= $cls ?>">
            <span class="lv-ln"><?= $ln + 1 ?></span>
            <span class="lv-ts"><?= e($p['time']) ?></span>
            <span class="lv-host" title="<?= e($p['host']) ?>"><?= e(mb_substr($p['host'],0,12)) ?></span>
            <span class="lv-proc" title="<?= e($p['proc']) ?>"><?= e(mb_substr($p['proc'],0,22)) ?></span>
            <span class="lv-msg"><?= e($p['msg']) ?></span>
        </div>

        <?php elseif ($key === 'access'):
            $p = laAccessParts($e['line']);
            $sCls = laStatusBadgeCls($p['status']);
            $mCls = laMethodCls($p['method']); ?>
        <div class="lv-row <?= $cls ?>">
            <span class="lv-ln"><?= $ln + 1 ?></span>
            <span class="lv-ts"><?= e($p['time']) ?></span>
            <span class="lv-ip" title="<?= e($p['ip']) ?>"><?= e($p['ip']) ?></span>
            <span class="lbadge <?= $mCls ?>" style="min-width:34px;text-align:center"><?= e($p['method']) ?></span>
            <span class="lv-path" title="<?= e($p['path']) ?>"><?= e($p['path']) ?></span>
            <span class="lbadge <?= $sCls ?>" style="min-width:28px;text-align:center"><?= e($p['status']) ?></span>
            <span class="lv-size"><?= laFmtBytes($p['size']) ?></span>
        </div>

        <?php else:
            $p = laErrorParts($e['line']);
            $lvBadge = match(laLevelRowCls($e['level'])) { 'er'=>'badge-lvl-err','wa'=>'badge-lvl-wa','no'=>'badge-lvl-no','de'=>'badge-lvl-de',default=>'badge-lvl-ok' }; ?>
        <div class="lv-row <?= $cls ?>">
            <span class="lv-ln"><?= $ln + 1 ?></span>
            <span class="lv-ts"><?= e(preg_replace('/^\w{3}\s+/','',mb_substr($p['time'],0,18))) ?></span>
            <span class="lv-mod" title="<?= e($p['module']) ?>"><?= e(mb_substr($p['module'],0,10)) ?></span>
            <span class="lbadge <?= $lvBadge ?>" style="min-width:38px;text-align:center"><?= e($p['level']?: $e['level']) ?></span>
            <span class="lv-msg"><?= e($p['msg'] ?: $e['line']) ?></span>
        </div>

        <?php endif; ?>
        <?php endforeach; ?>
        </div><!-- lv-wrap -->
        <?php endif; ?>
    </div><!-- tab-pane -->
    <?php endforeach; ?>
    </div><!-- tab-content -->
</div><!-- card -->

</div><!-- container -->

<?php ob_start(); ?>
(function () {

    // ── Preset-Buttons ─────────────────────────────────────────────────────
    const fromEl  = document.getElementById('laFrom');
    const toEl    = document.getElementById('laTo');
    const presets = { '1h':3600,'6h':21600,'24h':86400,'48h':172800,'7d':604800 };

    document.querySelectorAll('#laPresets [data-preset]').forEach(btn => {
        btn.addEventListener('click', () => {
            const secs = presets[btn.dataset.preset];
            if (!secs) return;
            const now  = new Date();
            const from = new Date(now - secs * 1000);
            const fmt  = d => d.toISOString().slice(0,16);
            fromEl.value = fmt(from);
            toEl.value   = fmt(now);
            // Clear active state
            document.querySelectorAll('#laPresets [data-preset]').forEach(b => {
                b.className = 'btn btn-sm btn-outline-secondary';
            });
            btn.className = 'btn btn-sm btn-secondary';
            document.getElementById('laForm').submit();
        });
    });

    // ── Auto-scroll aggregated view to bottom ──────────────────────────────
    const agg = document.getElementById('laAgg');
    if (agg) agg.scrollTop = agg.scrollHeight;

    // ── Scroll individual log views to bottom ──────────────────────────────
    ['syslog','access','error'].forEach(k => {
        const el = document.getElementById('lv-' + k);
        if (el) el.scrollTop = el.scrollHeight;
    });

    // ── KI-Analyse ─────────────────────────────────────────────────────────
    async function runAnalysis(btn) {
        const csrf   = btn.dataset.csrf;
        const body   = document.getElementById('laAiBody');
        const spin   = document.getElementById('laAiSpinner');
        const errEl  = document.getElementById('laAiError');
        const resEl  = document.getElementById('laAiResult');
        const textEl = document.getElementById('laAiText');
        const metaEl = document.getElementById('laAiMeta');

        // reset
        body.querySelector('.fst-italic')?.classList.add('d-none');
        errEl.classList.add('d-none');
        resEl.classList.add('d-none');
        spin.classList.remove('d-none');
        document.querySelectorAll('#btnAiAnalyse, #btnAiAnalyse2').forEach(b => b.disabled = true);

        const fd = new FormData();
        fd.append('csrf_token', csrf);
        fd.append('from', String(Math.floor(new Date(document.getElementById('laFrom').value).getTime() / 1000)));
        fd.append('to',   String(Math.floor(new Date(document.getElementById('laTo').value).getTime()   / 1000)));

        try {
            const r = await fetch('log_analyse.php?action=ai_analyse', { method: 'POST', body: fd });
            spin.classList.add('d-none');
            const raw = await r.text();
            let data;
            try { data = JSON.parse(raw); } catch(e) {
                errEl.textContent = 'Ungültige Antwort: ' + raw.substring(0, 200);
                errEl.classList.remove('d-none'); return;
            }
            if (data.error) {
                errEl.textContent = 'Fehler: ' + data.error;
                errEl.classList.remove('d-none');
            } else {
                textEl.textContent = data.analysis;
                resEl.classList.remove('d-none');
                metaEl.textContent = data.ts + ' · ' + data.sent + ' von ' + data.total + ' Zeilen · ' + data.model;
            }
        } catch(err) {
            spin.classList.add('d-none');
            errEl.textContent = 'Netzwerkfehler: ' + err.message;
            errEl.classList.remove('d-none');
        } finally {
            document.querySelectorAll('#btnAiAnalyse, #btnAiAnalyse2').forEach(b => b.disabled = false);
        }
    }

    document.getElementById('btnAiAnalyse')?.addEventListener('click',  e => runAnalysis(e.currentTarget));
    document.getElementById('btnAiAnalyse2')?.addEventListener('click', e => runAnalysis(e.currentTarget));

    // ── Tab-active-style fix (Bootstrap nav-tabs on dark bg) ──────────────
    document.querySelectorAll('#laTabs .nav-link').forEach(tab => {
        tab.addEventListener('shown.bs.tab', () => {
            document.querySelectorAll('#laTabs .nav-link').forEach(t => {
                t.style.borderColor = t.classList.contains('active') ? '#30363d #30363d #21262d' : 'transparent';
                t.style.background  = t.classList.contains('active') ? '#161b22' : 'transparent';
            });
        });
    });
    // Init
    document.querySelectorAll('#laTabs .nav-link').forEach(t => {
        t.style.borderColor = t.classList.contains('active') ? '#30363d #30363d #21262d' : 'transparent';
        t.style.background  = t.classList.contains('active') ? '#161b22' : 'transparent';
    });

})();
<?php $js = ob_get_clean(); layoutEnd($js); ?>
