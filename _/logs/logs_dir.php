<?php
/**
 * logs_dir.php — Log-Verzeichnis: alle Logdateien aus einem Verzeichnis (Default /_/logs)
 * ansehen, chronologisch zusammengeführt betrachten und Probleme hervorheben.
 *
 * Verzeichnis konfigurierbar über LOGS_DIR (config/registry.php → Konfigurationsoberfläche).
 * Reine Leseansicht, serverseitig gerendert. Pfad-Traversal ist ausgeschlossen: es sind
 * ausschließlich die im Verzeichnis gefundenen Dateien wählbar (basename-Abgleich).
 */

require_once __DIR__ . '/config.php';
requireModule('logs');

const LOGD_MAX_LINES_PER_FILE = 5000;
const LOGD_MERGED_CAP         = 6000;
// Erweiterungen, die NICHT als Textlog gelesen werden (komprimiert/binär).
const LOGD_SKIP_EXT = ['gz','bz2','xz','zst','zip','7z','tar','tgz','sqlite','db','png','jpg','jpeg','gif','pdf','ico','woff','woff2','bin','so','o'];

function logdDir(): string
{
    return rtrim(env('LOGS_DIR', '/data/app/vhosts/adapter/_/logs'), '/');
}

/** Scannt das Verzeichnis nach lesbaren Textdateien. @return array<int,array{name,path,size,mtime}> */
function logdScan(string $dir): array
{
    if ($dir === '' || !is_dir($dir)) return [];
    $out = [];
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = $dir . '/' . $name;
        if (!is_file($path)) continue;
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, LOGD_SKIP_EXT, true)) continue;
        $out[] = [
            'name'  => $name,
            'path'  => $path,
            'size'  => @filesize($path) ?: 0,
            'mtime' => @filemtime($path) ?: 0,
            'read'  => is_readable($path),
        ];
    }
    // neueste zuerst in der Dateiliste
    usort($out, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $out;
}

/** Liest die letzten $max Zeilen einer Datei (tail; Fallback fseek). @return string[] */
function logdTail(string $path, int $max): array
{
    if (!is_readable($path)) return [];
    $max = max(1, min(LOGD_MAX_LINES_PER_FILE, $max));
    if (function_exists('shell_exec')) {
        $out = @shell_exec('tail -n ' . $max . ' ' . escapeshellarg($path) . ' 2>/dev/null');
        if ($out !== null && $out !== '') {
            return array_values(array_filter(explode("\n", rtrim($out, "\n")), fn($l) => $l !== ''));
        }
    }
    $fh = @fopen($path, 'rb');
    if (!$fh) return [];
    fseek($fh, 0, SEEK_END);
    $size  = ftell($fh);
    $chunk = (int)min($size, $max * 300);
    $lines = [];
    if ($chunk > 0) {
        fseek($fh, $size - $chunk);
        $content = fread($fh, $chunk);
        if ($size > $chunk) { $nl = strpos($content, "\n"); if ($nl !== false) $content = substr($content, $nl + 1); }
        $lines = array_values(array_filter(explode("\n", $content), fn($l) => $l !== ''));
        $lines = array_slice($lines, -$max);
    }
    fclose($fh);
    return $lines;
}

/** Generisches Timestamp-Parsing über mehrere gängige Log-Formate. @return int|null Unix-ts */
function logdParseTs(string $line): ?int
{
    $s = ltrim($line);
    // ISO: 2026-07-13[ T]12:45:43  (optional in Klammern, ms/tz ignoriert)
    if (preg_match('/(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $s, $m)) {
        $ts = mktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
        return $ts ?: null;
    }
    // Deutsch: 13.07.2026 12:45:43
    if (preg_match('/(\d{2})\.(\d{2})\.(\d{4})[ T](\d{2}):(\d{2}):(\d{2})/', $s, $m)) {
        $ts = mktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[1], (int)$m[3]);
        return $ts ?: null;
    }
    // Apache access: [13/Jul/2026:12:45:43 +0000]
    if (preg_match('#\[(\d{1,2})/(\w{3})/(\d{4}):(\d{2}):(\d{2}):(\d{2})#', $s, $m)) {
        $dt = DateTime::createFromFormat('j/M/Y:H:i:s', "{$m[1]}/{$m[2]}/{$m[3]}:{$m[4]}:{$m[5]}:{$m[6]}");
        return $dt ? $dt->getTimestamp() : null;
    }
    // Syslog / Apache error: "[Sun ]Jul 13 12:45:43[.123][ 2026]"
    if (preg_match('/(?:^|\[)(?:\w{3}\s+)?(\w{3})\s+(\d{1,2})\s+(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:\s+(\d{4}))?/', $s, $m)) {
        $year = (isset($m[6]) && $m[6] !== '') ? (int)$m[6] : (int)date('Y');
        $ts   = strtotime("{$m[2]} {$m[1]} {$year} {$m[3]}:{$m[4]}:{$m[5]}");
        if ($ts !== false && (!isset($m[6]) || $m[6] === '') && $ts > time() + 86400) {
            $ts = strtotime("{$m[2]} {$m[1]} " . ($year - 1) . " {$m[3]}:{$m[4]}:{$m[5]}");
        }
        return ($ts !== false && $ts > 0) ? $ts : null;
    }
    // Führender Unix-Timestamp (10 Ziffern)
    if (preg_match('/^\[?(\d{10})(?:\.\d+)?\]?/', $s, $m)) {
        return (int)$m[1];
    }
    return null;
}

/** Problem-/Level-Erkennung. Rückgabe: error|warn|notice|debug|ok|info */
function logdLevel(string $line): string
{
    $u = strtoupper($line);
    if (preg_match('/\b(FATAL|CRITICAL|CRIT|EMERG|ALERT|EXCEPTION|ERROR|FEHLER|SEGFAULT|PANIC|TRACEBACK|STACKTRACE)\b/', $u)
        || preg_match('/"\s*5\d\d\s/', $line)) {
        return 'error';
    }
    if (preg_match('/\b(WARN|WARNING|DEPRECATED|FAILED|FAILURE|TIMEOUT|RETRY)\b/', $u)
        || preg_match('/"\s*4\d\d\s/', $line)) {
        return 'warn';
    }
    if (preg_match('/\bNOTICE\b/', $u))                    return 'notice';
    if (preg_match('/\b(DEBUG|TRACE|VERBOSE)\b/', $u))     return 'debug';
    if (preg_match('/\b(SUCCESS|COMPLETED|DONE|SENT|OK)\b/', $u)) return 'ok';
    return 'info';
}

function logdLevelCls(string $lvl): string
{
    return match ($lvl) {
        'error'  => 'er',
        'warn'   => 'wa',
        'notice' => 'no',
        'debug'  => 'de',
        'ok'     => 'okk',
        default  => '',
    };
}

function logdFmtBytes(int $b): string
{
    if ($b >= 1073741824) return number_format($b / 1073741824, 1, ',', '.') . ' GB';
    if ($b >= 1048576)    return number_format($b / 1048576, 1, ',', '.') . ' MB';
    if ($b >= 1024)       return number_format($b / 1024, 0, ',', '.') . ' KB';
    return $b . ' B';
}

// ── Parameter ───────────────────────────────────────────────────────────────────
$dir          = logdDir();
$files        = logdScan($dir);
$fileByName   = [];
foreach ($files as $f) $fileByName[$f['name']] = $f;

$linesPerFile = (int)($_GET['lines'] ?? 800);
if ($linesPerFile < 50)   $linesPerFile = 50;
if ($linesPerFile > LOGD_MAX_LINES_PER_FILE) $linesPerFile = LOGD_MAX_LINES_PER_FILE;
$onlyProblems = ($_GET['problems'] ?? '') === '1';
$q            = trim((string)($_GET['q'] ?? ''));
$selName      = basename((string)($_GET['file'] ?? ''));   // basename → kein Traversal
$selected     = $fileByName[$selName] ?? null;
$view         = $selected ? 'file' : 'merged';

// ── Einträge aufbauen (Einzeldatei ODER Merge) ──────────────────────────────────
$entries = [];               // ['ts','src','line','lvl']
$counts  = ['error' => 0, 'warn' => 0, 'total' => 0];
$perFile = [];               // name => ['error','warn']

$sources = $selected ? [$selected] : $files;
foreach ($sources as $f) {
    if (empty($f['read'])) continue;
    $lines  = logdTail($f['path'], $linesPerFile);
    $lastTs = null;
    $pf     = ['error' => 0, 'warn' => 0];
    foreach ($lines as $ln) {
        $ts = logdParseTs($ln);
        if ($ts === null) $ts = $lastTs; else $lastTs = $ts;
        $lvl = logdLevel($ln);
        if ($lvl === 'error') { $counts['error']++; $pf['error']++; }
        elseif ($lvl === 'warn') { $counts['warn']++; $pf['warn']++; }
        if ($onlyProblems && $lvl !== 'error' && $lvl !== 'warn') continue;
        if ($q !== '' && stripos($ln, $q) === false) continue;
        $entries[] = ['ts' => $ts ?? 0, 'src' => $f['name'], 'line' => $ln, 'lvl' => $lvl];
    }
    $perFile[$f['name']] = $pf;
}

// Chronologisch sortieren (PHP-8-sort ist stabil → gleiche ts behalten Datei-/Lesereihenfolge)
usort($entries, fn($a, $b) => $a['ts'] <=> $b['ts']);
$counts['total'] = count($entries);
if (count($entries) > LOGD_MERGED_CAP) $entries = array_slice($entries, -LOGD_MERGED_CAP);

// URL-Helfer, der Filter erhält
$baseParams = array_filter([
    'lines'    => $linesPerFile !== 800 ? $linesPerFile : null,
    'problems' => $onlyProblems ? '1' : null,
    'q'        => $q !== '' ? $q : null,
], fn($v) => $v !== null);
$mkUrl = function (array $ov) use ($baseParams) {
    $p = array_filter(array_merge($baseParams, $ov), fn($v) => $v !== null && $v !== '');
    return 'logs_dir.php' . ($p ? '?' . http_build_query($p) : '');
};

require_once __DIR__ . '/layout.php';
layoutStart('Log-Verzeichnis', 'logs_dir', 'logs_dir');
?>
<style>
    .ld-toolbar { display:flex; flex-wrap:wrap; gap:.6rem; align-items:end; margin-bottom:1rem; }
    .ld-toolbar label { font-size:.7rem; text-transform:uppercase; letter-spacing:.04em; color:#8a9099; display:block; margin-bottom:.15rem; }
    .ld-files { display:flex; flex-wrap:wrap; gap:.4rem; margin-bottom:1rem; }
    .ld-chip { display:inline-flex; align-items:center; gap:.4rem; padding:.35rem .6rem; border:1px solid #d7dbe0;
        border-radius:8px; background:#fff; text-decoration:none; color:#333; font-size:.82rem; }
    .ld-chip:hover { border-color:#8a9099; color:#111; }
    .ld-chip.active { border-color:#0d6efd; background:#eef4ff; color:#0d47a1; font-weight:600; }
    .ld-chip .sz { color:#9aa0a8; font-size:.72rem; }
    .ld-chip .pill { font-size:.66rem; font-weight:700; border-radius:10px; padding:0 .4rem; }
    .ld-chip .pe { background:#f8d7da; color:#842029; }
    .ld-chip .pw { background:#fff3cd; color:#664d03; }
    .ld-kpi { display:inline-flex; gap:1rem; align-items:center; font-size:.85rem; margin-left:auto; }
    .ld-kpi b.er { color:#dc3545; } .ld-kpi b.wa { color:#b8860b; }

    .ld-view { background:#1e1f23; border-radius:10px; padding:.4rem 0; max-height:72vh; overflow:auto;
        font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:.76rem; line-height:1.5; }
    .ld-row { display:grid; grid-template-columns:118px 150px 1fr; gap:.6rem; padding:.05rem .8rem; white-space:pre-wrap;
        word-break:break-word; color:#c8ccd2; border-left:3px solid transparent; }
    .ld-row .ts  { color:#7d828c; }
    .ld-row .src { color:#6ea8fe; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .ld-row.er { background:rgba(220,53,69,.14); border-left-color:#dc3545; color:#ffb3ba; }
    .ld-row.wa { background:rgba(255,193,7,.10); border-left-color:#ffc107; color:#ffe08a; }
    .ld-row.no { color:#9fd3ff; }
    .ld-row.de { color:#8a8f98; }
    .ld-row.okk { color:#9be7a8; }
    .ld-empty { color:#9aa0a8; padding:1.2rem .8rem; }
    .ld-single .ld-row { grid-template-columns:118px 1fr; }
</style>

<div class="ld-toolbar">
    <form method="GET" action="logs_dir.php" class="d-flex flex-wrap gap-2 align-items-end">
        <?php if ($selected): ?><input type="hidden" name="file" value="<?= e($selected['name']) ?>"><?php endif; ?>
        <div>
            <label>Zeilen/Datei</label>
            <input type="number" name="lines" min="50" max="<?= LOGD_MAX_LINES_PER_FILE ?>" step="50"
                   value="<?= (int)$linesPerFile ?>" class="form-control form-control-sm" style="width:110px">
        </div>
        <div>
            <label>Suche</label>
            <input type="text" name="q" value="<?= e($q) ?>" placeholder="Text filtern…"
                   class="form-control form-control-sm" style="width:220px">
        </div>
        <div class="form-check align-self-center mt-3" style="margin-top:1.1rem">
            <input class="form-check-input" type="checkbox" name="problems" value="1" id="pchk" <?= $onlyProblems ? 'checked' : '' ?>>
            <label class="form-check-label small" for="pchk">nur Probleme</label>
        </div>
        <button class="btn btn-primary btn-sm"><i class="bi bi-funnel me-1"></i>Anwenden</button>
    </form>
    <div class="ld-kpi">
        <span title="Fehler"><i class="bi bi-x-octagon-fill text-danger"></i> <b class="er"><?= (int)$counts['error'] ?></b></span>
        <span title="Warnungen"><i class="bi bi-exclamation-triangle-fill text-warning"></i> <b class="wa"><?= (int)$counts['warn'] ?></b></span>
        <span class="text-muted">Zeilen: <?= number_format($counts['total'], 0, ',', '.') ?><?= $counts['total'] > LOGD_MERGED_CAP ? ' (jüngste ' . number_format(LOGD_MERGED_CAP, 0, ',', '.') . ')' : '' ?></span>
    </div>
</div>

<div class="text-muted small mb-2">
    <i class="bi bi-folder2-open me-1"></i>Verzeichnis: <code><?= e($dir) ?></code>
    <?php if (!is_dir($dir)): ?><span class="text-danger ms-2">— nicht gefunden. Pfad in der <a href="konfiguration.php">Konfiguration</a> (<code>LOGS_DIR</code>) setzen.</span><?php endif; ?>
    · <?= count($files) ?> Datei(en)
</div>

<div class="ld-files">
    <a class="ld-chip <?= !$selected ? 'active' : '' ?>" href="<?= e($mkUrl(['file' => null])) ?>">
        <i class="bi bi-layers-half"></i> Zusammengeführt (chronologisch)
    </a>
    <?php foreach ($files as $f): $pf = $perFile[$f['name']] ?? ['error'=>0,'warn'=>0]; ?>
        <a class="ld-chip <?= ($selected && $selected['name'] === $f['name']) ? 'active' : '' ?>"
           href="<?= e($mkUrl(['file' => $f['name']])) ?>" title="<?= e($f['name']) ?> · <?= $f['mtime'] ? date('d.m.Y H:i', $f['mtime']) : '—' ?>">
            <?php if (empty($f['read'])): ?><i class="bi bi-lock text-muted"></i><?php else: ?><i class="bi bi-file-text"></i><?php endif; ?>
            <?= e($f['name']) ?>
            <span class="sz"><?= logdFmtBytes((int)$f['size']) ?></span>
            <?php if (!empty($pf['error'])): ?><span class="pill pe"><?= (int)$pf['error'] ?></span><?php endif; ?>
            <?php if (!empty($pf['warn'])): ?><span class="pill pw"><?= (int)$pf['warn'] ?></span><?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>

<?php if (!$files): ?>
    <div class="alert alert-warning">Keine lesbaren Logdateien in <code><?= e($dir) ?></code> gefunden.</div>
<?php else: ?>
    <div class="ld-view <?= $selected ? 'ld-single' : '' ?>" id="ldView">
        <?php if (!$entries): ?>
            <div class="ld-empty">Keine <?= $onlyProblems ? 'Probleme' : 'Einträge' ?><?= $q !== '' ? ' für „' . e($q) . '"' : '' ?> gefunden.</div>
        <?php else: ?>
            <?php foreach ($entries as $en):
                $cls = logdLevelCls($en['lvl']);
                $tsD = $en['ts'] > 0 ? date('d.m. H:i:s', $en['ts']) : '—'; ?>
                <div class="ld-row <?= $cls ?>"><span class="ts"><?= e($tsD) ?></span><?php if (!$selected): ?><span class="src" title="<?= e($en['src']) ?>"><?= e($en['src']) ?></span><?php endif; ?><span class="msg"><?= e($en['line']) ?></span></div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <div class="text-muted small mt-2">
        <?= $selected ? 'Einzeldatei: ' . e($selected['name']) : 'Alle Dateien chronologisch zusammengeführt.' ?>
        Rote Zeilen = Fehler, gelbe = Warnungen.
    </div>
<?php endif; ?>

<?php layoutEnd(<<<'JS'
// beim Laden ans Ende (jüngste Einträge) scrollen
(function(){ var v=document.getElementById('ldView'); if(v) v.scrollTop=v.scrollHeight; })();
JS); ?>
