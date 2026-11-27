<?php
/**
 * DHS Cron-Dashboard
 *
 * Professionelle Oberfläche zum manuellen Ausführen der Cron-Skripte.
 * Deployment: /data/app/vhosts/adapter/_/topics/dashboard.php
 *
 * Zugang: Nur von localhost oder internem Netz (IP-Check unten konfigurieren).
 */

declare(strict_types=1);

// ============================================================
// SICHERHEIT — IP-Whitelist
// ============================================================
$allowedIPs = [
    '127.0.0.1',
    '::1',
    // Interne Server-IPs eintragen:
    // '10.0.0.0/24',
];

function ipAllowed(array $allowed): bool {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    foreach ($allowed as $ip) {
        if (str_contains($ip, '/')) {
            [$net, $mask] = explode('/', $ip);
            if ((ip2long($remote) & ~((1 << (32 - (int)$mask)) - 1)) === ip2long($net)) {
                return true;
            }
        } elseif ($remote === $ip) {
            return true;
        }
    }
    return false;
}

// Für Entwicklung/lokale Nutzung auskommentieren:
// if (!ipAllowed($allowedIPs)) { http_response_code(403); exit('403 Forbidden'); }

// ============================================================
// AJAX-HANDLER — Script ausführen
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run') {
    header('Content-Type: application/json; charset=utf-8');

    $scriptRel = $_POST['script']  ?? '';
    $argsRaw   = $_POST['args']    ?? '';
    $debugMode = (int)($_POST['debug'] ?? 0);

    // Sicherheit: nur PHP-Dateien innerhalb des topics-Verzeichnisses
    $base       = realpath(__DIR__);
    $scriptFull = realpath($base . '/' . $scriptRel);

    if ($scriptFull === false || !str_starts_with($scriptFull, $base) || !str_ends_with($scriptFull, '.php')) {
        echo json_encode(['ok' => false, 'output' => 'Ungültiger Skript-Pfad.', 'cmd' => '']);
        exit;
    }

    // Argumente sichern
    $argParts = [];
    foreach (explode(' ', $argsRaw) as $a) {
        $a = trim($a);
        if ($a !== '') {
            $argParts[] = escapeshellarg($a);
        }
    }

    // Debug-Argument einfügen
    if ($debugMode === 1) {
        $argParts[] = '--debug=1';
    }

    $phpBin = PHP_BINARY ?: '/usr/bin/php';
    $cmd    = escapeshellarg($phpBin) . ' ' . escapeshellarg($scriptFull);
    if (!empty($argParts)) {
        $cmd .= ' ' . implode(' ', $argParts);
    }
    $cmd .= ' 2>&1';

    // DHS_DEBUG als Env-Variable setzen (greift auch für Skripte ohne --debug-Arg)
    $envPrefix = 'DHS_DEBUG=' . $debugMode . ' ';

    $startTime = microtime(true);
    $output    = shell_exec($envPrefix . $cmd);
    $duration  = round(microtime(true) - $startTime, 2);

    echo json_encode([
        'ok'       => true,
        'output'   => $output ?? '(keine Ausgabe)',
        'cmd'      => $envPrefix . $cmd,
        'duration' => $duration,
        'debug'    => $debugMode === 1,
    ]);
    exit;
}

// ============================================================
// SKRIPT-KONFIGURATION
// ============================================================
// debug_arg: 'flag'     = --debug=1 wird angehängt
//            'positional3' = 3. Positionsargument ($argv[3])
//            null       = kein natives Debug-Arg (DHS_DEBUG Env-Var wird trotzdem gesetzt)
// ============================================================
$jobs = [

    'BA / Beauftragte' => [
        'icon'  => '👥',
        'color' => '#3b82f6',
        'jobs'  => [
            [
                'id'        => 'ap_sync',
                'name'      => 'AP-Sync',
                'desc'      => 'Synchronisiert Aktionspartner (aktionspartner_adressen) von NAV in die Adapter-DB. Truncate & REPLACE INTO mit Umlaut-Korrektur.',
                'script'    => 'ba/ap_sync.php',
                'args'      => '',
                'cron'      => '14 * * * *',
                'log'       => 'cron_ap_sync.log',
                'debug_arg' => null,
            ],
            [
                'id'        => 'ba_sync',
                'name'      => 'BA-Sync',
                'desc'      => 'Synchronisiert Beauftragte (NAV-Tabelle) in die Adapter-DB. Passwort-Normalisierung, email=memberid als Fallback.',
                'script'    => 'ba/ba_sync.php',
                'args'      => '',
                'cron'      => '12 * * * *',
                'log'       => 'cron_ba_sync.log',
                'debug_arg' => null,
            ],
            [
                'id'        => 'ba_bestellungen_sync',
                'name'      => 'BA-Bestellungen-Sync',
                'desc'      => 'Synchronisiert baorder und bamaterial von NAV. Batch-Insert (500er-Pakete), Transaktionsschutz, Markdown-Report-Archiv.',
                'script'    => 'ba/ba_bestellungen_sync.php',
                'args'      => '',
                'cron'      => '*/5 * * * *',
                'log'       => 'cron_ba_bestellungen.log',
                'debug_arg' => null,
            ],
        ],
    ],

    'Bestellungen' => [
        'icon'  => '🛒',
        'color' => '#f59e0b',
        'jobs'  => [
            [
                'id'        => 'z2cleanup',
                'name'      => 'Z2 Cleanup',
                'desc'      => 'Bereinigt Z2-Adressdaten: füllt fehlende PLZ/Ort aus PLZ-Tabelle, synchronisiert User-Tokens, sendet Protokoll-Mail.',
                'script'    => 'bestellungen/z2cleanup.php',
                'args'      => '',
                'cron'      => '10 3 * * *',
                'log'       => 'cron_z2cleanup.log',
                'debug_arg' => null,
            ],
            [
                'id'        => 'z2',
                'name'      => 'Z2 Transfer',
                'desc'      => 'Überträgt Bestellungen aus der lokalen Z2-Tabelle in Z2_dhs_bestellungen_zentraltabelle (NAV). Zahlungsart: Bankeinzug/Vorkasse. Debug: kein INSERT, Mail an debug_mail.',
                'script'    => 'bestellungen/z2.php',
                'args'      => '',
                'cron'      => '20 3 * * *',
                'log'       => 'cron_z2.log',
                'debug_arg' => 'flag',
            ],
        ],
    ],

    'Events' => [
        'icon'  => '📅',
        'color' => '#10b981',
        'jobs'  => [
            [
                'id'        => 'event_sync',
                'name'      => 'Event Sync (Stage)',
                'desc'      => 'Synchronisiert Veranstaltungen in die Stage-Umgebung. Herzwochen-Modus, Markdown-Logging, Umlaut-Korrektur.',
                'script'    => 'events/event_sync.php',
                'args'      => '',
                'cron'      => '*/15 * * * *',
                'log'       => 'cron_event_sync.log',
                'debug_arg' => null,
            ],
            [
                'id'        => 'event_sync_live',
                'name'      => 'Event Sync (Live)',
                'desc'      => 'Synchronisiert Veranstaltungen in die Live-Umgebung.',
                'script'    => 'events/event_sync_live.php',
                'args'      => '',
                'cron'      => '*/15 * * * *',
                'log'       => 'cron_event_sync_live.log',
                'debug_arg' => null,
            ],
            [
                'id'        => 'event_catcher',
                'name'      => 'Event Catcher',
                'desc'      => 'Erfasst AP-Aktionen aus aktionspartner_adressen → baaction. Typen: Vortrag, Online-Seminar, Telefon, Radio, Social-Media, CPR, Wiss. Fortbildung, Materialauslage.',
                'script'    => 'events/event_catcher.php',
                'args'      => '',
                'cron'      => '*/15 * * * *',
                'log'       => 'cron_event_catcher.log',
                'debug_arg' => null,
            ],
        ],
    ],

    'GOB / STS' => [
        'icon'  => '🏢',
        'color' => '#8b5cf6',
        'jobs'  => [
            [
                'id'        => 'gob_order',
                'name'      => 'Order → GOB-STS',
                'desc'      => 'Sendet neue Bestellungen an Business Central via OAuth 2.0 (V6). Batch-Processing (200/Lauf), automatischer Token-Refresh, PENDING-Retry-Logik. Konfiguration über gob_sts/.env.',
                'script'    => 'gob_sts/order.php',
                'args'      => '',
                'cron'      => '*/5 * * * *',
                'log'       => 'cron_gob_order.md',
                'debug_arg' => null,
            ],
        ],
    ],

    'Mitglieder / Spender' => [
        'icon'  => '❤️',
        'color' => '#ef4444',
        'jobs'  => [
            [
                'id'        => 'spender',
                'name'      => 'Spender-Export',
                'desc'      => 'Exportiert neue Spender (source: direkte_spende) als CSV/ZIP an spenden@herzstiftung.de. Debug: Mail nur an schramm@objectix.de.',
                'script'    => 'mitgliederSpender/spender.php',
                'args'      => 'Spender',
                'cron'      => '10 2 * * *',
                'log'       => 'cron_spender.log',
                'debug_arg' => 'positional3',
            ],
            [
                'id'        => 'mitglieder',
                'name'      => 'Mitglieder-Export',
                'desc'      => 'Exportiert neue Mitglieder (source: mitgliedsregistrierung) als CSV/ZIP an mitglieder@herzstiftung.de.',
                'script'    => 'mitgliederSpender/spender.php',
                'args'      => 'Mitglieder',
                'cron'      => '20 2 * * *',
                'log'       => 'cron_mitglieder.log',
                'debug_arg' => 'positional3',
            ],
            [
                'id'        => 'spender_dshf',
                'name'      => 'DSHF-Spender-Export',
                'desc'      => 'Exportiert DSHF-Spender (source: direkte_spende_dshf) als CSV/ZIP an dshf_spender@herzstiftung.de + Deckenbach.',
                'script'    => 'mitgliederSpender/spender.php',
                'args'      => 'SpenderDSHF',
                'cron'      => '30 2 * * *',
                'log'       => 'cron_spenderdshf.log',
                'debug_arg' => 'positional3',
            ],
        ],
    ],

    'NAV Sync' => [
        'icon'  => '🔄',
        'color' => '#06b6d4',
        'jobs'  => [
            [
                'id'        => 'nav_sync_neu',
                'name'      => 'NAV Sync Neu',
                'desc'      => 'Synchronisiert Mitgliederliste von Hosteurope-NAV (vwp3955) in Adapter-Stage. Version 1.0.7-hotfix. History-Logging in user_history, useractions.',
                'script'    => 'nav_sync_neu/nav_sync_neu.php',
                'args'      => '',
                'cron'      => '20 4 * * *',
                'log'       => 'cron_nav_sync_neu.log',
                'debug_arg' => null,
            ],
        ],
    ],

    'Ordernummern' => [
        'icon'  => '🔢',
        'color' => '#f97316',
        'jobs'  => [
            [
                'id'        => 'ordernumber_privat',
                'name'      => 'Ordernummern (Privat)',
                'desc'      => 'Exportiert Bestellnummern für Privatkunden (seit 2023-10-01) als CSV/ZIP mit Duplikat-Detection (Heatmap). Täglicher Versand.',
                'script'    => 'ordernumber/ordernumber.php',
                'args'      => 'ordernumber',
                'cron'      => '10 4 * * *',
                'log'       => 'cron_ordernumber.log',
                'debug_arg' => null,
            ],
            [
                'id'        => 'ordernumber_companies',
                'name'      => 'Ordernummern (Firmen)',
                'desc'      => 'Exportiert Bestellnummern für Firmenkunden mit Firma/Abteilung (COALESCE aus shoppingsession und z2.firmaprivat).',
                'script'    => 'ordernumber/ordernumber.php',
                'args'      => 'ordernumbers_for_companies',
                'cron'      => '20 4 * * *',
                'log'       => 'cron_ordernumber_companies.log',
                'debug_arg' => null,
            ],
            [
                'id'        => 'ordernumber_beauftragte',
                'name'      => 'Ordernummern (Beauftragte)',
                'desc'      => 'Exportiert Bestellnummern für Beauftragte mit BA-Zuordnung (BA-ID, BA-Adresse, Artikel). Täglicher Versand.',
                'script'    => 'ordernumber/ordernumber_beauftragte.php',
                'args'      => '',
                'cron'      => '0 4 * * *',
                'log'       => 'cron_ordernumber_beauftragte.log',
                'debug_arg' => null,
            ],
        ],
    ],

    'Sprechstunde' => [
        'icon'  => '🩺',
        'color' => '#ec4899',
        'jobs'  => [
            [
                'id'        => 'sprechstunde',
                'name'      => 'Sprechstunden-Export',
                'desc'      => 'Exportiert neue Sprechstunden-Anfragen aus consultation-Tabelle. Sendet strukturierte Mail mit Patienten-Daten, Diagnosen, Medikamenten an sprechstunde@herzstiftung.de.',
                'script'    => 'sprechstunde/sprechstunde.php',
                'args'      => '',
                'cron'      => '*/20 * * * *',
                'log'       => 'Sprechstunde.log',
                'debug_arg' => null,
            ],
        ],
    ],

    'Sync' => [
        'icon'  => '⚡',
        'color' => '#64748b',
        'jobs'  => [
            [
                'id'        => 'mailer_sync',
                'name'      => 'Mailer Sync',
                'desc'      => 'Cursor-basierte Sync der Mailer-Tabelle von Test-Server (87.106.153.72:24964) → Stage. Dedup per Checksum, max. 500 Datensätze/Lauf. State in mailer_sync.state.json.',
                'script'    => 'sync/mailer_sync.php',
                'args'      => '',
                'cron'      => '*/2 * * * *',
                'log'       => 'mailer_sync.log',
                'debug_arg' => null,
            ],
        ],
    ],

];

// ENV-Datei einlesen für Anzeige
$envPath = __DIR__ . '/.env';
$envLoaded = file_exists($envPath);
$appEnv    = 'unknown';
$appDebug  = '0';
if ($envLoaded && function_exists('loadEnv')) {
    $cfg      = loadEnv($envPath);
    $appEnv   = $cfg['APP_ENV']   ?? 'unknown';
    $appDebug = $cfg['APP_DEBUG'] ?? '0';
} elseif ($envLoaded) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        if (str_starts_with($l, 'APP_ENV='))   $appEnv   = explode('=', $l, 2)[1];
        if (str_starts_with($l, 'APP_DEBUG=')) $appDebug = explode('=', $l, 2)[1];
    }
}

// Cron-Beschreibung für Menschen lesbar
function cronHuman(string $cron): string {
    $map = [
        '*/2 * * * *'  => 'alle 2 Min.',
        '*/3 * * * *'  => 'alle 3 Min.',
        '*/5 * * * *'  => 'alle 5 Min.',
        '*/15 * * * *' => 'alle 15 Min.',
        '*/20 * * * *' => 'alle 20 Min.',
        '*/30 * * * *' => 'alle 30 Min.',
        '0 */2 * * *'  => 'alle 2 Std.',
        '12 * * * *'   => 'stündlich :12',
        '14 * * * *'   => 'stündlich :14',
        '10 2 * * *'   => 'täglich 02:10',
        '20 2 * * *'   => 'täglich 02:20',
        '30 2 * * *'   => 'täglich 02:30',
        '40 2 * * *'   => 'täglich 02:40',
        '50 2 * * *'   => 'täglich 02:50',
        '0 3 * * *'    => 'täglich 03:00',
        '10 3 * * *'   => 'täglich 03:10',
        '20 3 * * *'   => 'täglich 03:20',
        '0 4 * * *'    => 'täglich 04:00',
        '10 4 * * *'   => 'täglich 04:10',
        '20 4 * * *'   => 'täglich 04:20',
        '30 5 * * *'   => 'täglich 05:30',
    ];
    return $map[$cron] ?? $cron;
}

?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>DHS Cron-Dashboard</title>
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

  :root {
    --bg:        #0f172a;
    --surface:   #1e293b;
    --border:    #334155;
    --text:      #e2e8f0;
    --muted:     #94a3b8;
    --accent:    #38bdf8;
    --success:   #22c55e;
    --warn:      #f59e0b;
    --danger:    #ef4444;
    --radius:    10px;
    --font:      'Inter', 'Segoe UI', system-ui, sans-serif;
    --mono:      'JetBrains Mono', 'Fira Code', 'Consolas', monospace;
  }

  body {
    background: var(--bg);
    color: var(--text);
    font-family: var(--font);
    font-size: 14px;
    line-height: 1.6;
    min-height: 100vh;
  }

  /* ── Header ── */
  header {
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    padding: 14px 24px;
    display: flex;
    align-items: center;
    gap: 16px;
    position: sticky;
    top: 0;
    z-index: 100;
  }
  header h1 {
    font-size: 18px;
    font-weight: 700;
    color: #fff;
    flex: 1;
  }
  header h1 span { color: var(--accent); }

  .badge {
    padding: 3px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: .6px;
  }
  .badge-stage  { background: #854d0e; color: #fef3c7; }
  .badge-live   { background: #166534; color: #dcfce7; }
  .badge-debug  { background: #7c2d12; color: #fed7aa; }
  .badge-ok     { background: #14532d; color: #bbf7d0; }
  .badge-env-missing { background: #450a0a; color: #fca5a5; }

  /* ── Main layout ── */
  main { padding: 24px; max-width: 1400px; margin: 0 auto; }

  /* ── Category section ── */
  .category { margin-bottom: 36px; }
  .category-header {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 14px;
    padding-bottom: 10px;
    border-bottom: 1px solid var(--border);
  }
  .category-icon { font-size: 20px; }
  .category-title { font-size: 16px; font-weight: 700; color: #fff; }
  .category-count {
    margin-left: auto;
    font-size: 12px;
    color: var(--muted);
  }

  /* ── Job grid ── */
  .job-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
    gap: 14px;
  }

  /* ── Job card ── */
  .job-card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 10px;
    transition: border-color .15s;
  }
  .job-card:hover { border-color: #475569; }
  .job-card.running { border-color: var(--accent); }

  .job-header {
    display: flex;
    align-items: flex-start;
    gap: 8px;
  }
  .job-name {
    font-weight: 600;
    font-size: 14px;
    color: #fff;
    flex: 1;
  }
  .job-cron {
    font-family: var(--mono);
    font-size: 11px;
    color: var(--muted);
    background: #0f172a;
    padding: 2px 7px;
    border-radius: 4px;
    white-space: nowrap;
  }

  .job-desc {
    font-size: 12px;
    color: var(--muted);
    line-height: 1.5;
  }

  .job-meta {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
  }
  .job-meta .tag {
    font-size: 10px;
    padding: 2px 6px;
    border-radius: 4px;
    background: #0f172a;
    color: #64748b;
    border: 1px solid #1e3a5f;
  }
  .tag-debug { border-color: #1d4ed8 !important; color: var(--accent) !important; }

  /* ── Buttons ── */
  .job-actions { display: flex; gap: 8px; margin-top: 2px; }

  .btn {
    padding: 7px 14px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    border: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    transition: opacity .15s, transform .1s;
    flex: 1;
    justify-content: center;
  }
  .btn:active { transform: scale(.97); }
  .btn:disabled { opacity: .45; cursor: not-allowed; }

  .btn-run {
    background: #166534;
    color: #bbf7d0;
    border: 1px solid #166534;
  }
  .btn-run:hover:not(:disabled) { background: #15803d; }

  .btn-dry {
    background: #1e3a5f;
    color: var(--accent);
    border: 1px solid #1d4ed8;
  }
  .btn-dry:hover:not(:disabled) { background: #1e40af; }

  .btn-log {
    background: transparent;
    color: var(--muted);
    border: 1px solid var(--border);
    flex: 0;
    padding: 7px 10px;
  }
  .btn-log:hover:not(:disabled) { color: #fff; border-color: #64748b; }

  /* ── Status indicator ── */
  .job-status {
    font-size: 11px;
    display: flex;
    align-items: center;
    gap: 5px;
    color: var(--muted);
    min-height: 16px;
  }
  .status-dot {
    width: 7px; height: 7px;
    border-radius: 50%;
    background: var(--border);
    flex-shrink: 0;
  }
  .status-dot.success { background: var(--success); }
  .status-dot.error   { background: var(--danger); }
  .status-dot.running { background: var(--accent); animation: pulse 1s infinite; }

  @keyframes pulse {
    0%, 100% { opacity: 1; }
    50%       { opacity: .3; }
  }

  /* ── Output Modal ── */
  .modal-overlay {
    position: fixed; inset: 0;
    background: rgba(0,0,0,.7);
    z-index: 200;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    opacity: 0;
    pointer-events: none;
    transition: opacity .2s;
  }
  .modal-overlay.open { opacity: 1; pointer-events: all; }

  .modal {
    background: #0f172a;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    width: 100%;
    max-width: 900px;
    max-height: 85vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    transform: translateY(20px);
    transition: transform .2s;
  }
  .modal-overlay.open .modal { transform: translateY(0); }

  .modal-header {
    padding: 14px 18px;
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 10px;
    background: var(--surface);
    flex-shrink: 0;
  }
  .modal-title { font-weight: 700; font-size: 14px; color: #fff; flex: 1; }
  .modal-meta  { font-size: 12px; color: var(--muted); }

  .modal-cmd {
    padding: 10px 18px;
    background: #020617;
    font-family: var(--mono);
    font-size: 11px;
    color: #64748b;
    border-bottom: 1px solid var(--border);
    white-space: pre-wrap;
    word-break: break-all;
    flex-shrink: 0;
  }
  .modal-cmd::before { content: '$ '; color: #22c55e; }

  .modal-body {
    flex: 1;
    overflow-y: auto;
    padding: 14px 18px;
  }

  pre.terminal {
    font-family: var(--mono);
    font-size: 12px;
    line-height: 1.7;
    color: #a3e635;
    white-space: pre-wrap;
    word-break: break-word;
    margin: 0;
  }
  pre.terminal .line-err  { color: #f87171; }
  pre.terminal .line-warn { color: #fbbf24; }
  pre.terminal .line-ok   { color: #4ade80; }
  pre.terminal .line-info { color: #7dd3fc; }

  .modal-footer {
    padding: 10px 18px;
    border-top: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 10px;
    background: var(--surface);
    flex-shrink: 0;
  }
  .modal-footer .duration { font-size: 12px; color: var(--muted); flex: 1; }
  .modal-close {
    background: transparent;
    border: 1px solid var(--border);
    color: var(--muted);
    padding: 6px 14px;
    border-radius: 5px;
    cursor: pointer;
    font-size: 12px;
  }
  .modal-close:hover { color: #fff; border-color: #64748b; }

  /* ── Spinner ── */
  .spinner {
    display: inline-block;
    width: 14px; height: 14px;
    border: 2px solid transparent;
    border-top-color: var(--accent);
    border-radius: 50%;
    animation: spin .6s linear infinite;
  }
  @keyframes spin { to { transform: rotate(360deg); } }

  /* ── Footer ── */
  footer {
    text-align: center;
    padding: 20px;
    color: #1e293b;
    font-size: 12px;
    color: #334155;
    border-top: 1px solid #1e293b;
    margin-top: 20px;
  }
</style>
</head>
<body>

<header>
  <h1>DHS <span>Cron-Dashboard</span></h1>
  <?php if ($envLoaded): ?>
    <span class="badge badge-<?= htmlspecialchars($appEnv) ?>"><?= strtoupper(htmlspecialchars($appEnv)) ?></span>
    <?php if ($appDebug === '1'): ?>
      <span class="badge badge-debug">DEBUG GLOBAL AN</span>
    <?php else: ?>
      <span class="badge badge-ok">.env geladen</span>
    <?php endif; ?>
  <?php else: ?>
    <span class="badge badge-env-missing">.env fehlt</span>
  <?php endif; ?>
  <span style="font-size:12px;color:#475569;"><?= date('d.m.Y H:i') ?></span>
</header>

<main>

<?php foreach ($jobs as $categoryName => $category): ?>
<section class="category">
  <div class="category-header" style="border-bottom-color:<?= $category['color'] ?>33;">
    <span class="category-icon"><?= $category['icon'] ?></span>
    <span class="category-title" style="color:<?= $category['color'] ?>"><?= htmlspecialchars($categoryName) ?></span>
    <span class="category-count"><?= count($category['jobs']) ?> Skript<?= count($category['jobs']) > 1 ? 'e' : '' ?></span>
  </div>
  <div class="job-grid">
    <?php foreach ($category['jobs'] as $job): ?>
    <div class="job-card" id="card-<?= $job['id'] ?>">
      <div class="job-header">
        <span class="job-name"><?= htmlspecialchars($job['name']) ?></span>
        <span class="job-cron" title="Cron: <?= htmlspecialchars($job['cron']) ?>"><?= htmlspecialchars(cronHuman($job['cron'])) ?></span>
      </div>
      <p class="job-desc"><?= htmlspecialchars($job['desc']) ?></p>
      <div class="job-meta">
        <span class="tag"><?= htmlspecialchars($job['script']) ?></span>
        <?php if ($job['args']): ?>
          <span class="tag">arg: <?= htmlspecialchars($job['args']) ?></span>
        <?php endif; ?>
        <?php if ($job['debug_arg']): ?>
          <span class="tag tag-debug">Debug-native</span>
        <?php else: ?>
          <span class="tag" style="color:#475569;" title="Kein natives --debug-Argument. Debug wird via DHS_DEBUG=1 Env-Var übergeben.">Debug: env-only</span>
        <?php endif; ?>
      </div>
      <div class="job-actions">
        <button class="btn btn-run"
          onclick="runJob('<?= $job['id'] ?>', '<?= addslashes($job['script']) ?>', '<?= addslashes($job['args']) ?>', 0, '<?= addslashes($job['name']) ?>')">
          ▶ Ausführen
        </button>
        <button class="btn btn-dry"
          onclick="runJob('<?= $job['id'] ?>', '<?= addslashes($job['script']) ?>', '<?= addslashes($job['args']) ?>', 1, '<?= addslashes($job['name']) ?> [DRY RUN]')">
          🧪 Dry-Run
        </button>
        <?php if ($job['log']): ?>
        <button class="btn btn-log"
          title="Log: /data/app/vhosts/adapter/_/logs/<?= htmlspecialchars($job['log']) ?>"
          onclick="alert('Log:\n/data/app/vhosts/adapter/_/logs/<?= addslashes($job['log']) ?>')">📄</button>
        <?php endif; ?>
      </div>
      <div class="job-status" id="status-<?= $job['id'] ?>">
        <span class="status-dot"></span>
        <span class="status-text">Bereit</span>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>

</main>

<footer>
  DHS Adapter · Cron-Dashboard · <?= date('Y') ?> ·
  <code style="color:#475569;"><?= htmlspecialchars(__FILE__) ?></code>
</footer>

<!-- Output Modal -->
<div class="modal-overlay" id="modal-overlay" onclick="closeModal(event)">
  <div class="modal">
    <div class="modal-header">
      <span class="modal-title" id="modal-title">Ausgabe</span>
      <span class="modal-meta" id="modal-meta"></span>
    </div>
    <div class="modal-cmd" id="modal-cmd"></div>
    <div class="modal-body">
      <pre class="terminal" id="modal-output">Wird ausgeführt …</pre>
    </div>
    <div class="modal-footer">
      <span class="duration" id="modal-duration"></span>
      <button class="modal-close" onclick="closeModalBtn()">Schließen</button>
    </div>
  </div>
</div>

<script>
let activeJobId = null;

function setStatus(id, type, text) {
  const card = document.getElementById('card-' + id);
  const dot  = document.querySelector('#status-' + id + ' .status-dot');
  const txt  = document.querySelector('#status-' + id + ' .status-text');
  if (!dot || !txt) return;
  dot.className = 'status-dot' + (type ? ' ' + type : '');
  txt.textContent = text;
  if (card) {
    card.classList.toggle('running', type === 'running');
  }
}

function colorizeOutput(raw) {
  if (!raw) return '<span class="line-warn">(keine Ausgabe)</span>';
  return raw
    .split('\n')
    .map(line => {
      const esc = line
        .replace(/&/g,'&amp;')
        .replace(/</g,'&lt;')
        .replace(/>/g,'&gt;');
      if (/fehler|error|exception|fatal|rollback/i.test(line))  return '<span class="line-err">'  + esc + '</span>';
      if (/warnung|warning|hinweis/i.test(line))                 return '<span class="line-warn">' + esc + '</span>';
      if (/✅|erfolgreich|success|ok|done/i.test(line))          return '<span class="line-ok">'   + esc + '</span>';
      if (/\[info\]|\[schritt\]/i.test(line))                    return '<span class="line-info">' + esc + '</span>';
      return esc;
    })
    .join('\n');
}

function openModal(title, meta) {
  document.getElementById('modal-title').textContent   = title;
  document.getElementById('modal-meta').textContent    = meta;
  document.getElementById('modal-cmd').textContent     = '…';
  document.getElementById('modal-output').innerHTML    = '<span class="spinner"></span>  wird ausgeführt …';
  document.getElementById('modal-duration').textContent = '';
  document.getElementById('modal-overlay').classList.add('open');
}

function closeModal(event) {
  if (event.target === document.getElementById('modal-overlay')) closeModalBtn();
}
function closeModalBtn() {
  document.getElementById('modal-overlay').classList.remove('open');
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModalBtn(); });

async function runJob(id, script, args, debug, label) {
  if (activeJobId === id) return;
  activeJobId = id;

  const isDebug = debug === 1;
  const meta = isDebug ? '🧪 DRY-RUN — kein DB-Write, Mail → DEBUG_MAIL' : '▶ Produktion';
  openModal(label, meta);
  setStatus(id, 'running', isDebug ? 'Dry-Run läuft …' : 'Läuft …');

  // Buttons sperren
  const btns = document.querySelectorAll('#card-' + id + ' .btn');
  btns.forEach(b => b.disabled = true);

  try {
    const fd = new FormData();
    fd.append('action', 'run');
    fd.append('script', script);
    fd.append('args',   args);
    fd.append('debug',  debug);

    const resp = await fetch(window.location.pathname, { method: 'POST', body: fd });
    const data = await resp.json();

    document.getElementById('modal-cmd').textContent    = data.cmd || '';
    document.getElementById('modal-output').innerHTML   = colorizeOutput(data.output);
    document.getElementById('modal-duration').textContent = data.duration ? 'Dauer: ' + data.duration + ' s' : '';

    const success = !/(fehler|error|fatal|exception)/i.test(data.output || '');
    setStatus(id, success ? 'success' : 'error',
              (isDebug ? '[DRY] ' : '') + (success ? 'OK' : 'Fehler') + ' · ' + new Date().toLocaleTimeString('de'));

    // Output ans Ende scrollen
    const body = document.querySelector('.modal-body');
    if (body) body.scrollTop = body.scrollHeight;

  } catch (err) {
    document.getElementById('modal-output').innerHTML = '<span class="line-err">Netzwerkfehler: ' + err.message + '</span>';
    setStatus(id, 'error', 'Fehler · ' + new Date().toLocaleTimeString('de'));
  } finally {
    btns.forEach(b => b.disabled = false);
    activeJobId = null;
  }
}
</script>
</body>
</html>
