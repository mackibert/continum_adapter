<?php
/**
 * drupal_version.php — Versions-Endpunkt für den DRUPAL-Server (herzstiftung.de).
 *
 * ⚠ Diese Datei gehört auf den DRUPAL-Server (in ein web-erreichbares Verzeichnis
 *    des Drupal-Git-Checkouts), NICHT ins Adapter-Backend. Sie liefert Branch +
 *    Commit des dortigen Git-Standes als JSON, das die Start-Seite des Adapters
 *    über DRUPAL_VERSION_URL abruft.
 *
 * Antwortformat: {"ok":true,"branch":"main","commit":"a1b2c3d","ts":"2026-07-19T12:00:00+00:00"}
 *
 * Optionaler Schutz: setze unten $TOKEN. Dann muss der Aufruf ?token=… mitgeben
 * (im Adapter die URL inkl. ?token=… als DRUPAL_VERSION_URL hinterlegen).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$TOKEN = '';   // leer = offen; sonst Geheimnis setzen und in der DRUPAL_VERSION_URL als ?token=… anhängen
if ($TOKEN !== '' && !hash_equals($TOKEN, (string)($_GET['token'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden']);
    exit;
}

/** Git-Stand des Checkouts, in dem diese Datei liegt. */
function dvGit(): array {
    $root = __DIR__;

    if (function_exists('shell_exec')) {
        $cd = 'cd ' . escapeshellarg($root) . ' && ';
        $b  = @shell_exec($cd . 'git rev-parse --abbrev-ref HEAD 2>/dev/null');
        $c  = @shell_exec($cd . 'git rev-parse --short HEAD 2>/dev/null');
        if ($b && $c) return ['branch' => trim($b), 'commit' => trim($c)];
    }

    // Fallback: .git-Dateien direkt lesen (auch nach oben suchen, falls Docroot ein Unterordner ist)
    $dir = $root;
    for ($i = 0; $i < 6; $i++) {
        $head = @file_get_contents($dir . '/.git/HEAD');
        if ($head !== false) {
            $head = trim($head);
            if (str_starts_with($head, 'ref:')) {
                $ref    = trim(substr($head, 4));
                $branch = preg_replace('#^refs/heads/#', '', $ref);
                $commit = @file_get_contents($dir . '/.git/' . $ref);
                if ($commit === false) {
                    $packed = @file_get_contents($dir . '/.git/packed-refs');
                    if ($packed && preg_match('/^([0-9a-f]{40})\s+' . preg_quote($ref, '/') . '$/m', $packed, $mm)) {
                        $commit = $mm[1];
                    }
                }
                if ($commit) return ['branch' => $branch, 'commit' => substr(trim($commit), 0, 7)];
            } elseif (preg_match('/^[0-9a-f]{40}$/', $head)) {
                return ['branch' => '(detached)', 'commit' => substr($head, 0, 7)];
            }
        }
        $dir = dirname($dir);
        if ($dir === '/' || $dir === '.') break;
    }
    return ['branch' => null, 'commit' => null];
}

$g = dvGit();
echo json_encode([
    'ok'     => $g['commit'] !== null,
    'branch' => $g['branch'],
    'commit' => $g['commit'],
    'ts'     => date('c'),
], JSON_UNESCAPED_SLASHES);
