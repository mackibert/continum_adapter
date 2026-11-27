<?php
/**
 * pw_diag.php — Diagnose für Playwright/Chromium auf dem Linux-Server.
 *
 * Zweck: Zeigt, warum `browserType.launch: … has been closed` auftritt.
 * Findet die heruntergeladene Chromium-Binary und listet via `ldd`
 * exakt die fehlenden System-Bibliotheken auf ("=> not found").
 *
 * Nutzung: Datei per SFTP hochladen, als Admin aufrufen: /pw_diag.php
 * Danach wieder löschen.
 */
require __DIR__ . '/config.php';
requireLogin();
if (!isAdmin()) { http_response_code(403); exit('Nur Admin.'); }

header('Content-Type: text/plain; charset=utf-8');

function sh(string $cmd): string {
    if (!function_exists('shell_exec')) return '(shell_exec deaktiviert)';
    return trim((string)@shell_exec($cmd . ' 2>&1'));
}

$dir = __DIR__;

echo "=== Umgebung ===\n";
echo "whoami:        " . sh('whoami') . "\n";
echo "uname -a:      " . sh('uname -a') . "\n";
echo "node:          " . sh('export NVM_DIR="$HOME/.nvm"; [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"; export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"; node -v') . "\n";
echo "exec erlaubt:  " . (function_exists('exec') ? 'ja' : 'NEIN') . "\n";
echo "ini disable_functions: " . (ini_get('disable_functions') ?: '(leer)') . "\n\n";

echo "=== Chromium-Binary suchen ===\n";
// Beide möglichen Orte: projekt-lokal (tests.php) und HOME-Cache (index.php)
$candidates = array_filter(array_merge(
    glob($dir . '/playwright-browsers/chromium-*/chrome-linux/chrome') ?: [],
    glob($dir . '/playwright-browsers/chromium_headless_shell-*/chrome-linux/headless_shell') ?: [],
    glob(getenv('HOME') . '/.cache/ms-playwright/chromium-*/chrome-linux/chrome') ?: [],
    glob(getenv('HOME') . '/.cache/ms-playwright/chromium_headless_shell-*/chrome-linux/headless_shell') ?: []
));

if (!$candidates) {
    echo "KEINE Chromium-Binary gefunden.\n";
    echo "Inhalt playwright-browsers/:\n" . sh('ls -la ' . escapeshellarg($dir . '/playwright-browsers')) . "\n";
    echo "Inhalt ~/.cache/ms-playwright/:\n" . sh('ls -la "$HOME/.cache/ms-playwright"') . "\n";
    exit;
}

foreach ($candidates as $bin) {
    echo "\n--- $bin ---\n";
    echo "existiert: " . (is_file($bin) ? 'ja' : 'nein') . ", ausführbar: " . (is_executable($bin) ? 'ja' : 'nein') . "\n";
    $ldd = sh('ldd ' . escapeshellarg($bin));
    $missing = array_values(array_filter(
        explode("\n", $ldd),
        fn($l) => stripos($l, 'not found') !== false
    ));
    if ($missing) {
        echo "FEHLENDE Bibliotheken (" . count($missing) . "):\n";
        echo implode("\n", $missing) . "\n";
    } else {
        echo "ldd meldet KEINE fehlenden Libs — Problem liegt woanders (z.B. Sandbox/GPU/OOM).\n";
        echo "Direkter Startversuch:\n";
        echo sh(escapeshellarg($bin) . ' --headless=new --no-sandbox --disable-gpu --dump-dom about:blank') . "\n";
    }
}

echo "\n=== System-Chromium/Chrome vorhanden? (Alternative via channel) ===\n";
foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'] as $b) {
    $p = sh('command -v ' . $b);
    if ($p) echo "$b: $p\n";
}
