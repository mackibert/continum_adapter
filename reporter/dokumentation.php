<?php
/**
 * Dokumentation — zentrale Übersicht technischer Dokumente aus docs/ (Markdown + YAML).
 * Anzeige als gerendertes HTML; Export als PDF über den Browser-Druckdialog
 * (kein Composer/PDF-Lib noetig — @media print blendet Sidebar/Topbar aus).
 * Nur whitelisted Dateien aus docs/ sind erreichbar (kein pfadgesteuerter Zugriff via GET).
 *
 * Zugriff: normalerweise Login + Modul 'dokumentation'. Alternativ per nicht erratbarem
 * Deeplink (?share=<token>) ohne Anmeldung — Token wird in data/dokumentation_share.json
 * verwaltet und ist nur über die Admin-UI dieser Seite erzeug-/widerrufbar.
 */
require_once __DIR__ . '/config.php';

const DOKU_DIR    = __DIR__ . '/docs';
const DOKU_PINNED = ['bc-integrations-overview.md', 'openapi-bc.yaml', 'openapi-bc-remote.yaml'];

function dokuShareFile(): string { return __DIR__ . '/data/dokumentation_share.json'; }

/** Aktuelle Deeplink-Konfiguration (Token + aktiv/inaktiv). */
function dokuShareConfig(): array {
    $cfg = ['token' => '', 'enabled' => false, 'created_at' => null, 'created_by' => null];
    $f   = dokuShareFile();
    if (is_readable($f)) {
        $j = json_decode((string)@file_get_contents($f), true);
        if (is_array($j)) $cfg = array_merge($cfg, $j);
    }
    return $cfg;
}

function dokuShareSave(array $cfg): void {
    $dir = dirname(dokuShareFile());
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    @file_put_contents(dokuShareFile(), json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/** 64 Hex-Zeichen (256 Bit) — praktisch nicht erratbar/brute-forcebar. */
function dokuShareGenerateToken(): string { return bin2hex(random_bytes(32)); }

/** Absolute URL dieser Seite (fuer die Anzeige des Deeplinks). */
function dokuBaseUrl(): string {
    $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
            ? 'https' : 'http';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/dokumentation.php'))), '/');
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/dokumentation.php';
}

/** Query-String-Link auf diese Seite; im Deeplink-Modus wird der Share-Token automatisch mitgefuehrt. */
function dokuUrl(array $params, bool $isSharedView, string $shareToken): string {
    if ($isSharedView) $params['share'] = $shareToken;
    return 'dokumentation.php?' . http_build_query($params);
}

/** Gemeinsames CSS fuer die Admin- und die Deeplink-Ansicht. */
function dokuStyles(): void {
    ?>
    <style>
    .doku-layout { display: flex; gap: 1.25rem; align-items: flex-start; }
    .doku-list { flex: 0 0 260px; }
    .doku-list .list-group-item { font-size: .85rem; cursor: pointer; }
    .doku-list .list-group-item.active { background: #C8001A; border-color: #C8001A; }
    .doku-content { flex: 1; min-width: 0; }
    .doc-body { background: #fff; border: 1px solid #e2e4e8; border-radius: 10px; padding: 1.75rem 2rem; }
    .doc-body h1 { font-size: 1.6rem; margin-top: 0; }
    .doc-body h2 { font-size: 1.3rem; margin-top: 1.75rem; border-bottom: 1px solid #eee; padding-bottom: .3rem; }
    .doc-body h3 { font-size: 1.1rem; margin-top: 1.25rem; }
    .doc-body p, .doc-body li { font-size: .92rem; line-height: 1.55; }
    .doc-body pre { background: #f5f6f8; border: 1px solid #e2e4e8; border-radius: 8px; padding: .85rem 1rem; overflow-x: auto; font-size: .8rem; }
    .doc-body code { background: #f0f1f3; padding: .1rem .35rem; border-radius: 4px; font-size: .85em; }
    .doc-body pre code { background: none; padding: 0; }
    .doc-table th, .doc-table td { font-size: .82rem; vertical-align: top; }
    @media print {
        .sidebar, .top-bar, .doku-list, .no-print { display: none !important; }
        .main-content { margin-left: 0 !important; }
        .doku-layout { display: block; }
        .doc-body { border: none; padding: 0; }
        body { background: #fff; }
    }
    </style>
    <?php
}

$dokuShareCfg = dokuShareConfig();
$shareToken   = trim((string)($_GET['share'] ?? ''));
$isSharedView = $shareToken !== '' && !empty($dokuShareCfg['enabled']) && $dokuShareCfg['token'] !== ''
             && hash_equals($dokuShareCfg['token'], $shareToken);

if (!$isSharedView) {
    requireLogin();
    requireModule('dokumentation');
}

// Deeplink verwalten (erzeugen/aktivieren/deaktivieren) — nur eingeloggt, nie im Deeplink-Modus selbst.
if (!$isSharedView && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['doku_share_action'] ?? '') !== '') {
    if (!verifyCsrf()) { http_response_code(403); exit('Ungültiges CSRF-Token.'); }
    $act = (string)$_POST['doku_share_action'];
    if ($act === 'generate') {
        $dokuShareCfg = ['token' => dokuShareGenerateToken(), 'enabled' => true,
                         'created_at' => date('c'), 'created_by' => $_SESSION['admin_user'] ?? 'Admin'];
        dokuShareSave($dokuShareCfg);
    } elseif ($act === 'disable') {
        $dokuShareCfg['enabled'] = false;
        dokuShareSave($dokuShareCfg);
    } elseif ($act === 'enable' && $dokuShareCfg['token'] !== '') {
        $dokuShareCfg['enabled'] = true;
        dokuShareSave($dokuShareCfg);
    }
    header('Location: dokumentation.php');
    exit;
}

/** Alle Markdown-/YAML-Dokumente aus docs/ einsammeln; gepinnte Dateien zuerst. */
function dokuRegistry(): array {
    $files = array_merge(glob(DOKU_DIR . '/*.md') ?: [], glob(DOKU_DIR . '/*.yaml') ?: [], glob(DOKU_DIR . '/*.yml') ?: []);
    $items = [];
    foreach ($files as $path) {
        $name = basename($path);
        $ext  = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
        $title = $name;
        if ($ext === 'md' && ($fh = @fopen($path, 'r'))) {
            $first = fgets($fh);
            fclose($fh);
            if ($first !== false && preg_match('/^#+\s*(.+)/', trim($first), $m)) $title = trim($m[1]);
        }
        $items[] = ['key' => $name, 'title' => $title, 'path' => $path, 'type' => $ext === 'md' ? 'markdown' : 'yaml'];
    }
    usort($items, static function ($a, $b) {
        $pa = array_search($a['key'], DOKU_PINNED, true);
        $pb = array_search($b['key'], DOKU_PINNED, true);
        $pa = $pa === false ? 99 : $pa;
        $pb = $pb === false ? 99 : $pb;
        return $pa !== $pb ? $pa <=> $pb : strcasecmp($a['title'], $b['title']);
    });
    return $items;
}

/** Inline-Formatierung: escaped Text, dann `code`, **bold**, [text](url). */
function dokuNormalizeAssetPath(string $path): string {
    $path = str_replace('\\', '/', trim($path));
    while (strpos($path, '../') === 0) {
        $path = substr($path, 3);
    }
    while (strpos($path, './') === 0) {
        $path = substr($path, 2);
    }
    $path = ltrim($path, '/');
    return $path;
}

function dokuMdInline(string $text): string {
    $text = e($text);
    $text = preg_replace('/!\[([^\]]*)\]\(([^)]+)\)/', static function ($m) {
        $alt = $m[1];
        $src = dokuNormalizeAssetPath($m[2]);
        return '<img src="' . e($src) . '" alt="' . e($alt) . '" class="img-fluid rounded border shadow-sm my-3" style="max-width:720px; height:auto;">';
    }, $text);
    $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);
    $text = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text);
    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)]+)\)/', static fn($m) =>
        '<a href="' . e($m[2]) . '" target="_blank" rel="noopener">' . $m[1] . '</a>', $text);
    return $text;
}

/** GFM-Pipe-Tabelle (Header, Trennzeile, Body) in HTML. */
function dokuMdTable(array $rows): string {
    if (count($rows) < 2) return '';
    $parse  = static fn($r) => array_map('trim', explode('|', trim($r, "| \t")));
    $header = $parse($rows[0]);
    $body   = array_slice($rows, 2);
    $html   = '<div class="table-responsive"><table class="table table-sm table-bordered doc-table"><thead><tr>';
    foreach ($header as $h) $html .= '<th>' . dokuMdInline($h) . '</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($body as $r) {
        $html .= '<tr>';
        foreach ($parse($r) as $c) $html .= '<td>' . dokuMdInline($c) . '</td>';
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

/** Sehr kompakter Markdown-zu-HTML-Renderer (Ueberschriften, Listen, Tabellen, Codebloecke, Absaetze). */
function dokuMdToHtml(string $md): string {
    $lines  = preg_split('/\r\n|\r|\n/', $md);
    $html   = '';
    $inCode = false; $codeBuf = [];
    $inList = false;
    $inTable = false; $tableRows = [];
    $paraBuf = [];

    $flushPara  = function () use (&$paraBuf, &$html) {
        if ($paraBuf) { $html .= '<p>' . dokuMdInline(implode(' ', $paraBuf)) . '</p>'; $paraBuf = []; }
    };
    $flushList  = function () use (&$inList, &$html) {
        if ($inList) { $html .= '</ul>'; $inList = false; }
    };
    $flushTable = function () use (&$inTable, &$tableRows, &$html) {
        if ($inTable) { $html .= dokuMdTable($tableRows); $tableRows = []; $inTable = false; }
    };

    foreach ($lines as $line) {
        $t = rtrim($line);
        if (preg_match('/^```/', $t)) {
            if ($inCode) {
                $html .= '<pre><code>' . e(implode("\n", $codeBuf)) . '</code></pre>';
                $codeBuf = []; $inCode = false;
            } else {
                $flushPara(); $flushList(); $flushTable();
                $inCode = true;
            }
            continue;
        }
        if ($inCode) { $codeBuf[] = $line; continue; }

        if (trim($t) === '') { $flushPara(); $flushList(); $flushTable(); continue; }

        if (preg_match('/^(#{1,6})\s+(.*)$/', $t, $m)) {
            $flushPara(); $flushList(); $flushTable();
            $lvl = strlen($m[1]);
            $html .= "<h{$lvl}>" . dokuMdInline($m[2]) . "</h{$lvl}>";
            continue;
        }
        if (preg_match('/^-{3,}$/', $t)) {
            $flushPara(); $flushList(); $flushTable();
            $html .= '<hr>';
            continue;
        }
        if (preg_match('/^\|(.+)\|$/', $t)) {
            $flushPara(); $flushList();
            $inTable = true;
            $tableRows[] = $t;
            continue;
        }
        if (preg_match('/^-\s+(.*)$/', $t, $m)) {
            $flushPara(); $flushTable();
            if (!$inList) { $html .= '<ul>'; $inList = true; }
            $html .= '<li>' . dokuMdInline($m[1]) . '</li>';
            continue;
        }
        $flushTable(); $flushList();
        $paraBuf[] = trim($t);
    }
    $flushPara(); $flushList(); $flushTable();
    if ($inCode) $html .= '<pre><code>' . e(implode("\n", $codeBuf)) . '</code></pre>';
    return $html;
}

$registry = dokuRegistry();
$byKey    = array_column($registry, null, 'key');
$activeKey = (string)($_GET['doc'] ?? '');
if (!isset($byKey[$activeKey])) $activeKey = $registry[0]['key'] ?? '';
$active = $byKey[$activeKey] ?? null;

if ($active !== null && ($_GET['download'] ?? '') === '1') {
    $mime = $active['type'] === 'markdown' ? 'text/markdown' : 'application/x-yaml';
    header('Content-Type: ' . $mime . '; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $active['key'] . '"');
    header('Cache-Control: no-store');
    readfile($active['path']);
    exit;
}

$activeContent = $active !== null ? (string)@file_get_contents($active['path']) : '';
$activeHtml    = $active !== null
    ? ($active['type'] === 'markdown' ? dokuMdToHtml($activeContent) : '<pre><code>' . e($activeContent) . '</code></pre>')
    : '<p class="text-muted">Keine Dokumente gefunden.</p>';

if ($isSharedView) {
    // Deeplink-Ansicht: eigenes schlankes Layout ohne Sidebar/Login-Chrome.
    header('X-Robots-Tag: noindex, nofollow');
    ?>
    <!DOCTYPE html><html lang="de"><head><meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($active['title'] ?? 'Dokumentation') ?> — Dokumentation</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <?php dokuStyles(); ?>
    </head><body style="background:#f5f6fa;">
    <div class="container-fluid py-4" style="max-width:1200px;">
    <div class="d-flex justify-content-between align-items-center mb-3 no-print">
        <h5 class="mb-0 fw-bold"><i class="bi bi-journal-richtext me-2" style="color:#C8001A;"></i>Dokumentation</h5>
        <?php if ($active !== null): ?>
        <button type="button" class="btn btn-sm btn-primary" onclick="window.print()"><i class="bi bi-file-earmark-pdf me-1"></i>Als PDF exportieren</button>
        <?php endif; ?>
    </div>
    <div class="doku-layout">
        <div class="doku-list no-print">
            <div class="list-group">
                <?php foreach ($registry as $item): ?>
                <a class="list-group-item list-group-item-action <?= $item['key'] === $activeKey ? 'active' : '' ?>"
                   href="<?= e(dokuUrl(['doc' => $item['key']], true, $shareToken)) ?>">
                    <i class="bi <?= $item['type'] === 'markdown' ? 'bi-markdown' : 'bi-filetype-yml' ?> me-1"></i><?= e($item['title']) ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="doku-content"><div class="doc-body"><?= $activeHtml ?></div></div>
    </div>
    </div>
    </body></html>
    <?php
    exit;
}

require_once __DIR__ . '/layout.php';
layoutStart('Dokumentation', 'dokumentation', 'dokumentation');
?>
<?php dokuStyles(); ?>
<style>
.doku-share-box { background: #fff; border: 1px solid #e2e4e8; border-radius: 10px; padding: 1rem 1.25rem; margin-bottom: 1rem; }
.doku-share-box input[readonly] { background: #f5f6f8; font-size: .8rem; }
</style>

<div class="doku-share-box no-print">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <strong><i class="bi bi-link-45deg me-1"></i>Deeplink ohne Anmeldung</strong>
            <div class="text-muted small">Nicht erratbarer Link (256 Bit Zufallstoken) für externe Nutzer — solange aktiv, ohne Login abrufbar.</div>
        </div>
        <form method="post" class="d-flex gap-2">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <?php if (!empty($dokuShareCfg['token'])): ?>
                <?php if (!empty($dokuShareCfg['enabled'])): ?>
                <button type="submit" name="doku_share_action" value="disable" class="btn btn-sm btn-outline-danger"><i class="bi bi-slash-circle me-1"></i>Deaktivieren</button>
                <?php else: ?>
                <button type="submit" name="doku_share_action" value="enable" class="btn btn-sm btn-outline-success"><i class="bi bi-play-circle me-1"></i>Aktivieren</button>
                <?php endif; ?>
            <?php endif; ?>
            <button type="submit" name="doku_share_action" value="generate" class="btn btn-sm btn-outline-secondary"
                    onclick="return <?= !empty($dokuShareCfg['token']) ? "confirm('Neuen Link erzeugen? Der bisherige Deeplink funktioniert danach nicht mehr.')" : 'true' ?>">
                <i class="bi bi-arrow-repeat me-1"></i><?= !empty($dokuShareCfg['token']) ? 'Neu erzeugen' : 'Deeplink erzeugen' ?>
            </button>
        </form>
    </div>
    <?php if (!empty($dokuShareCfg['token']) && !empty($dokuShareCfg['enabled'])): ?>
    <div class="input-group mt-2" style="max-width:640px;">
        <input type="text" readonly class="form-control" id="doku-share-link" value="<?= e(dokuBaseUrl() . '?share=' . $dokuShareCfg['token']) ?>">
        <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById('doku-share-link').value)"><i class="bi bi-clipboard"></i></button>
    </div>
    <?php elseif (!empty($dokuShareCfg['token'])): ?>
    <div class="text-muted small mt-2"><i class="bi bi-slash-circle me-1"></i>Deaktiviert — der bisherige Link funktioniert nicht mehr.</div>
    <?php endif; ?>
</div>

<div class="d-flex justify-content-between align-items-center mb-3 no-print">
    <div>
        <h5 class="mb-0 fw-bold"><i class="bi bi-journal-richtext me-2" style="color:#C8001A;"></i>Dokumentation</h5>
        <small class="text-muted">Technische Dokumente aus <code>docs/</code> — Ansicht im Browser, PDF-Export über den Druckdialog.</small>
    </div>
    <?php if ($active !== null): ?>
    <div class="d-flex gap-2">
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(dokuUrl(['doc' => $activeKey, 'download' => 1], false, '')) ?>">
            <i class="bi bi-download me-1"></i>Original herunterladen
        </a>
        <button type="button" class="btn btn-sm btn-primary" onclick="window.print()">
            <i class="bi bi-file-earmark-pdf me-1"></i>Als PDF exportieren
        </button>
    </div>
    <?php endif; ?>
</div>

<div class="doku-layout">
    <div class="doku-list no-print">
        <div class="list-group">
            <?php foreach ($registry as $item): ?>
            <a class="list-group-item list-group-item-action <?= $item['key'] === $activeKey ? 'active' : '' ?>"
               href="<?= e(dokuUrl(['doc' => $item['key']], false, '')) ?>">
                <i class="bi <?= $item['type'] === 'markdown' ? 'bi-markdown' : 'bi-filetype-yml' ?> me-1"></i><?= e($item['title']) ?>
            </a>
            <?php endforeach; ?>
            <?php if (!$registry): ?>
            <div class="list-group-item text-muted">Keine Dokumente in <code>docs/</code> gefunden.</div>
            <?php endif; ?>
        </div>
    </div>
    <div class="doku-content">
        <div class="doc-body"><?= $activeHtml ?></div>
    </div>
</div>

<?php layoutEnd(); ?>
