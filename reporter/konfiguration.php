<?php
/**
 * konfiguration.php — zentrale Admin-Oberfläche zum Bearbeiten der Konfiguration.
 *
 * Verwaltet (siehe config/registry.php):
 *   - .env-Einstellungen (Schreibziel: zentrale Parent-.env dirname(__DIR__).'/.env')
 *   - data/monitor_config.json (Monitoring-Schwellen/Alarm)
 * SMTP-Server-Blöcke haben einen eigenen Editor (smtp_server.php) und werden nur verlinkt.
 *
 * Nur Admins. Jede Änderung wird in config/audit.log (JSON Lines) dokumentiert.
 * Geheimnisse werden maskiert („••• gesetzt") und niemals im Klartext ausgegeben/protokolliert.
 *
 * Bewusst wird monitor.php NICHT eingebunden (dessen Top-Level rendert das Dashboard);
 * Monitor-Keys/Typen/Defaults stehen in der Registry.
 */

require_once __DIR__ . '/config.php';
if (!isLoggedIn()) { header('Location: index.php?action=login'); exit; }
if (!isAdmin())    { http_response_code(403); die('Kein Zugriff.'); }
require_once __DIR__ . '/layout.php';

$REGISTRY = require __DIR__ . '/config/registry.php';

const CFG_AUDIT_FILE   = __DIR__ . '/config/audit.log';
const CFG_MONITOR_FILE = __DIR__ . '/data/monitor_config.json';
const CFG_SECRET_RE    = '/(PASS|PASSWORD|SECRET|KEY|HASH|TOKEN|AUTH|P12)/i';

// ── Helper: Secret- & Gruppen-Zuordnung ─────────────────────────────────────────
function cfgIsSecret(string $key, array $meta): bool
{
    if (array_key_exists('secret', $meta)) return (bool)$meta['secret'];
    return preg_match(CFG_SECRET_RE, $key) === 1;
}

function cfgGroupFor(string $key, array $meta, array $prefixes): string
{
    if (!empty($meta['group'])) return $meta['group'];
    foreach ($prefixes as $pre => $grp) {
        if (str_starts_with($key, $pre)) return $grp;
    }
    return 'sonstige';
}

/** Schreibziel für .env: zentrale Parent-.env, sonst lokale (mit Warnung). @return array{0:string,1:bool} [pfad, istZentral] */
function cfgEnvTarget(): array
{
    $parent = dirname(__DIR__) . '/.env';
    if (is_file($parent)) return [$parent, true];
    return [__DIR__ . '/.env', false];
}

// ── Helper: .env In-Place-Write-back (erhält Kommentare/Reihenfolge) ─────────────
/**
 * Quotet einen Wert nur, wenn nötig. loadEnv() (config.php) trimmt nur außen,
 * splittet auf das erste '=' und behandelt inline-'#' NICHT als Kommentar — daher
 * müssen '#', '=' und mittige Leerzeichen NICHT gequotet werden. Quotes nur bei
 * leerem Wert oder führenden/abschließenden Whitespaces (roundtrip-sicher).
 */
function cfgEnvQuote(string $v): string
{
    if ($v === '' || $v !== trim($v) || $v[0] === '"' || $v[0] === "'") {
        return '"' . $v . '"';
    }
    return $v;
}

/**
 * Ersetzt NUR die Schlüssel aus $changes zeilenweise in $file und erhält
 * Kommentare, Reihenfolge, Leerzeilen und unbekannte Zeilen. Legt vorher ein
 * Backup an und schreibt atomar (temp + rename, LOCK_EX).
 * @return array{ok:bool,written?:string[],error?:string}
 */
function cfgEnvWriteBack(string $file, array $changes): array
{
    if (!$changes) return ['ok' => true, 'written' => []];

    foreach ($changes as $k => $v) {
        if (strpos((string)$v, '"') !== false) {
            return ['ok' => false, 'error' => "Wert für {$k} enthält ein Anführungszeichen (\") — bitte direkt in der Datei setzen."];
        }
        if (preg_match('/[\r\n]/', (string)$v)) {
            return ['ok' => false, 'error' => "Wert für {$k} enthält einen Zeilenumbruch — nicht erlaubt."];
        }
    }

    $exists = is_file($file);
    if ($exists && !is_writable($file))                     return ['ok' => false, 'error' => "Datei nicht beschreibbar: {$file}"];
    if (!$exists && !is_writable(dirname($file)))           return ['ok' => false, 'error' => "Verzeichnis nicht beschreibbar: " . dirname($file)];

    $raw   = $exists ? (string)file_get_contents($file) : '';
    $crlf  = strpos($raw, "\r\n") !== false;
    $eol   = $crlf ? "\r\n" : "\n";
    $lines = $raw === '' ? [] : explode("\n", str_replace("\r\n", "\n", $raw));

    $remaining = $changes;
    $written   = [];
    foreach ($lines as $i => $line) {
        $t = ltrim($line);
        if ($t === '' || $t[0] === '#') continue;
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        $key = trim(substr($line, 0, $pos));
        if (array_key_exists($key, $remaining)) {
            $lines[$i] = $key . '=' . cfgEnvQuote((string)$remaining[$key]);
            $written[] = $key;
            unset($remaining[$key]);   // nur erstes Vorkommen ersetzen
        }
    }
    if ($remaining) {
        if ($lines && end($lines) !== '') $lines[] = '';
        $lines[] = '# --- via Konfigurationsoberfläche ' . date('Y-m-d H:i:s') . ' ---';
        foreach ($remaining as $k => $v) { $lines[] = $k . '=' . cfgEnvQuote((string)$v); $written[] = $k; }
    }

    if ($exists) { @copy($file, $file . '.bak-' . date('Ymd-His')); cfgPruneBackups($file, 10); }

    $out = implode($eol, $lines);
    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $out, LOCK_EX) === false) return ['ok' => false, 'error' => "Temporärdatei nicht schreibbar: {$tmp}"];
    if (!@rename($tmp, $file)) { @unlink($tmp); return ['ok' => false, 'error' => 'Schreiben fehlgeschlagen (rename).']; }
    return ['ok' => true, 'written' => $written];
}

function cfgPruneBackups(string $file, int $keep): void
{
    $baks = glob($file . '.bak-*') ?: [];
    if (count($baks) <= $keep) return;
    sort($baks);   // .bak-Ymd-His → lexikografisch = chronologisch
    foreach (array_slice($baks, 0, count($baks) - $keep) as $old) @unlink($old);
}

// ── Helper: Monitor-JSON laden/speichern (ohne monitor.php einzubinden) ──────────
function cfgCast($v, string $type)
{
    switch ($type) {
        case 'int':   return max(0, (int)$v);
        case 'float': return max(0, (float)$v);
        case 'bool':  return $v === true || (is_string($v) && $v !== '' && $v !== '0' && strtolower($v) !== 'false');
        default:      return trim((string)$v);
    }
}

/** Aktuelle Monitor-Werte: Registry-Defaults als Basis, Datei überschreibt. */
function cfgMonitorLoad(array $reg): array
{
    $base = [];
    foreach (($reg['keys'] ?? []) as $k => $m) {
        if (($m['source'] ?? '') === 'monitor') $base[$k] = $m['default'] ?? '';
    }
    if (is_readable(CFG_MONITOR_FILE)) {
        $j = json_decode((string)file_get_contents(CFG_MONITOR_FILE), true);
        if (is_array($j)) $base = array_merge($base, $j);
    }
    return $base;
}

/** @return array{ok:bool,error?:string} */
function cfgMonitorSave(array $changes, array $model): array
{
    $file = CFG_MONITOR_FILE;
    $cur  = [];
    if (is_readable($file)) {
        $j = json_decode((string)file_get_contents($file), true);
        if (is_array($j)) $cur = $j;
    }
    foreach ($changes as $k => $v) {
        $cur[$k] = cfgCast($v, $model[$k]['type'] ?? 'string');
    }
    @mkdir(dirname($file), 0775, true);
    if ($file !== '' && is_file($file)) { @copy($file, $file . '.bak-' . date('Ymd-His')); cfgPruneBackups($file, 10); }
    $json = json_encode($cur, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $tmp  = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) return ['ok' => false, 'error' => 'monitor_config.json nicht schreibbar (Verzeichnis-Rechte prüfen).'];
    if (!@rename($tmp, $file)) { @unlink($tmp); return ['ok' => false, 'error' => 'monitor_config.json Umbenennen fehlgeschlagen.']; }
    return ['ok' => true];
}

// ── Helper: Audit-Log (JSON Lines) ──────────────────────────────────────────────
function cfgAudit(array $entries): void
{
    if (!$entries) return;
    @mkdir(dirname(CFG_AUDIT_FILE), 0750, true);
    $admin  = (string)($_SESSION['admin_user'] ?? 'admin');
    $deploy = basename(__DIR__);
    $ts     = date('Y-m-d H:i:s');
    $buf    = '';
    foreach ($entries as $e) {
        $buf .= json_encode([
            'ts'         => $ts,
            'admin'      => $admin,
            'deployment' => $deploy,
            'source'     => $e['source'],
            'key'        => $e['key'],
            'old'        => $e['old'],
            'new'        => $e['new'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
    @file_put_contents(CFG_AUDIT_FILE, $buf, FILE_APPEND | LOCK_EX);
}

/** Letzte $limit Audit-Zeilen, neueste zuerst; kaputte Zeilen werden übersprungen. */
function cfgAuditRead(int $limit = 300): array
{
    if (!is_readable(CFG_AUDIT_FILE)) return [];
    $lines = @file(CFG_AUDIT_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $lines = array_slice($lines, -$limit);
    $out = [];
    foreach (array_reverse($lines) as $ln) {
        $j = json_decode($ln, true);
        if (is_array($j) && isset($j['key'])) $out[] = $j;
    }
    return $out;
}

// ── Modell: alle Schlüssel mit Quelle/Gruppe/Secret/Wert ────────────────────────
/** @return array{0:array<string,array>,1:array} [model, prefixes] */
function cfgBuildModel(array $reg): array
{
    $prefixes = $reg['prefixes'] ?? [];
    $rkeys    = $reg['keys'] ?? [];
    $model    = [];

    // ENV: alle real geladenen .env-Keys + in der Registry als env markierte
    $envKeys = array_keys($GLOBALS['env'] ?? []);
    foreach ($rkeys as $k => $m) { if (($m['source'] ?? 'env') === 'env') $envKeys[] = $k; }
    $envKeys = array_values(array_unique($envKeys));
    sort($envKeys);
    foreach ($envKeys as $k) {
        $m = $rkeys[$k] ?? [];
        $model[$k] = [
            'source' => 'env',
            'group'  => cfgGroupFor($k, $m, $prefixes),
            'secret' => cfgIsSecret($k, $m),
            'label'  => $m['label'] ?? $k,
            'help'   => $m['help'] ?? '',
            'type'   => 'string',
            'value'  => (string)env($k, (string)($m['default'] ?? '')),
        ];
    }

    // MONITOR: aus der Registry, Werte aus cfgMonitorLoad
    $mon = cfgMonitorLoad($reg);
    foreach ($rkeys as $k => $m) {
        if (($m['source'] ?? '') !== 'monitor') continue;
        $model[$k] = [
            'source' => 'monitor',
            'group'  => $m['group'] ?? 'monitor',
            'secret' => cfgIsSecret($k, $m),
            'label'  => $m['label'] ?? $k,
            'help'   => $m['help'] ?? '',
            'type'   => $m['type'] ?? 'string',
            'value'  => array_key_exists($k, $mon) ? $mon[$k] : ($m['default'] ?? ''),
        ];
    }

    return [$model, $prefixes];
}

// ── POST: speichern (CSRF + PRG) ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiges CSRF-Token — bitte Seite neu laden.');
        header('Location: konfiguration.php'); exit;
    }

    [$model] = cfgBuildModel($REGISTRY);
    $posted  = (array)($_POST['cfg'] ?? []);
    $cleared = (array)($_POST['clr'] ?? []);

    $envChanges = []; $monChanges = []; $audit = [];

    foreach ($model as $key => $m) {
        $src = $m['source']; $secret = $m['secret']; $type = $m['type']; $cur = $m['value'];

        if ($type === 'bool') {
            $new  = isset($posted[$key]);
            $curB = ($cur === true || $cur === 1 || $cur === '1' || (is_string($cur) && strtolower($cur) === 'true'));
            if ($new !== $curB) {
                $monChanges[$key] = $new;
                $audit[] = ['source' => $src, 'key' => $key, 'old' => $curB ? 'true' : 'false', 'new' => $new ? 'true' : 'false'];
            }
            continue;
        }

        if ($secret) {
            if (!empty($cleared[$key])) {
                if ((string)$cur !== '') {
                    if ($src === 'env') $envChanges[$key] = ''; else $monChanges[$key] = '';
                    $audit[] = ['source' => $src, 'key' => $key, 'old' => '‹gesetzt›', 'new' => '‹geleert›'];
                }
                continue;
            }
            $raw = array_key_exists($key, $posted) ? (string)$posted[$key] : '';
            if ($raw === '') continue;   // leeres Secret-Feld = unverändert
            if ($src === 'env') $envChanges[$key] = $raw; else $monChanges[$key] = $raw;
            $audit[] = ['source' => $src, 'key' => $key, 'old' => ((string)$cur !== '' ? '‹gesetzt›' : '‹leer›'), 'new' => '‹geändert›'];
            continue;
        }

        // Klartext-Feld
        if (!array_key_exists($key, $posted)) continue;
        $raw = (string)$posted[$key];
        if ($raw === (string)$cur) continue;
        if ($src === 'env') $envChanges[$key] = $raw; else $monChanges[$key] = $raw;
        $audit[] = ['source' => $src, 'key' => $key, 'old' => (string)$cur, 'new' => $raw];
    }

    $msgs = []; $err = null; $doneAudit = [];

    if ($envChanges) {
        [$target, $isParent] = cfgEnvTarget();
        $res = cfgEnvWriteBack($target, $envChanges);
        if ($res['ok']) {
            $msgs[] = count($res['written']) . ' .env-Wert(e) gespeichert' . ($isParent ? ' (zentral)' : ' — nur lokal, zentrale .env fehlt!');
            foreach ($audit as $a) if ($a['source'] === 'env') $doneAudit[] = $a;
        } else {
            $err = '.env: ' . $res['error'];
        }
    }
    if (!$err && $monChanges) {
        $res = cfgMonitorSave($monChanges, $model);
        if ($res['ok']) {
            $msgs[] = count($monChanges) . ' Monitor-Wert(e) gespeichert';
            foreach ($audit as $a) if ($a['source'] === 'monitor') $doneAudit[] = $a;
        } else {
            $err = 'Monitor: ' . $res['error'];
        }
    }

    if ($doneAudit) cfgAudit($doneAudit);

    if ($err)          setFlash('danger', $err . ($msgs ? ' — zuvor gespeichert: ' . implode(', ', $msgs) : ''));
    elseif ($msgs)     setFlash('success', implode(' · ', $msgs));
    else               setFlash('info', 'Keine Änderungen erkannt.');

    header('Location: konfiguration.php'); exit;
}

// ── Render ──────────────────────────────────────────────────────────────────────
[$model, $prefixes] = cfgBuildModel($REGISTRY);
$groups = $REGISTRY['groups'];
[$envTarget, $envIsParent] = cfgEnvTarget();

// nach Gruppe bündeln (in Registry-Reihenfolge)
$byGroup = [];
foreach ($model as $key => $m) { $byGroup[$m['group']][$key] = $m; }
// evtl. Gruppen ohne Registry-Definition ans Ende
foreach (array_keys($byGroup) as $g) { if (!isset($groups[$g])) $groups[$g] = ['label' => ucfirst($g), 'icon' => 'bi-three-dots']; }

$auditRows = cfgAuditRead(300);
$csrf = csrfToken();

$boolTrue = function ($v): bool {
    return $v === true || $v === 1 || $v === '1' || (is_string($v) && strtolower($v) === 'true');
};

layoutStart('Konfiguration', 'konfiguration', 'mitglieder');
?>
<style>
    .cfg-note { font-size:.8rem; color:#6c757d; }
    .cfg-card { background:#fff; border:1px solid #e6e8eb; border-radius:10px; padding:1rem 1.25rem; margin-bottom:1rem; }
    .cfg-card h6 { font-weight:700; margin-bottom:.9rem; display:flex; align-items:center; gap:.5rem; }
    .cfg-row { display:flex; align-items:center; gap:.75rem; padding:.35rem 0; border-bottom:1px solid #f2f3f5; }
    .cfg-row:last-child { border-bottom:0; }
    .cfg-key { flex:0 0 34%; min-width:180px; }
    .cfg-key code { font-size:.72rem; color:#8a9099; }
    .cfg-key .lbl { font-size:.9rem; font-weight:600; }
    .cfg-help { font-size:.72rem; color:#9aa0a8; }
    .cfg-val { flex:1; display:flex; align-items:center; gap:.5rem; }
    .cfg-val input[type=text], .cfg-val input[type=password] { font-family:monospace; font-size:.82rem; }
    .cfg-secret-badge { font-size:.68rem; }
    .cfg-clear { font-size:.72rem; color:#9aa0a8; white-space:nowrap; }
    .cfg-audit td { font-size:.8rem; vertical-align:middle; }
    .cfg-audit code { font-size:.75rem; }
</style>

<ul class="nav nav-tabs mb-3" role="tablist">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-settings" type="button">
        <i class="bi bi-sliders2 me-1"></i>Einstellungen</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-audit" type="button">
        <i class="bi bi-journal-text me-1"></i>Änderungsprotokoll <span class="badge bg-secondary"><?= count($auditRows) ?></span></button></li>
</ul>

<div class="tab-content">
    <!-- ── Einstellungen ── -->
    <div class="tab-pane fade show active" id="tab-settings">

        <div class="alert alert-info d-flex align-items-start gap-2">
            <i class="bi bi-info-circle-fill mt-1"></i>
            <div class="small">
                Änderungen an <code>.env</code> werden in
                <strong><?= e($envIsParent ? 'die zentrale .env' : 'die lokale .env') ?></strong>
                geschrieben (<code><?= e($envTarget) ?></code>)<?= $envIsParent ? ' — sie gilt für alle Deployments.' : ' — zentrale .env nicht gefunden, Änderungen gelten nur lokal!' ?>
                Vor jedem Schreiben wird automatisch ein Backup (<code>.env.bak-…</code>) angelegt.
                Geheimnisse werden maskiert; ein leeres Feld lässt den Wert unverändert.
                <br>Änderungen an <code>DB_*</code> oder <code>ADMIN_PASS_HASH</code> können den Zugang beeinträchtigen.
            </div>
        </div>

        <form method="POST" action="konfiguration.php"
              onsubmit="return confirm('Konfigurationsänderungen speichern? Ein Backup wird automatisch angelegt.');">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">

            <?php foreach ($groups as $gKey => $g): ?>
                <?php if (empty($byGroup[$gKey])) continue; ?>
                <div class="cfg-card">
                    <h6><i class="bi <?= e($g['icon'] ?? 'bi-gear') ?>"></i><?= e($g['label']) ?>
                        <span class="badge bg-light text-muted fw-normal"><?= count($byGroup[$gKey]) ?></span></h6>

                    <?php foreach ($byGroup[$gKey] as $key => $m): ?>
                        <div class="cfg-row">
                            <div class="cfg-key">
                                <div class="lbl"><?= e($m['label']) ?>
                                    <?php if ($m['secret']): ?><i class="bi bi-shield-lock-fill text-warning cfg-secret-badge" title="Geheimnis — maskiert"></i><?php endif; ?>
                                </div>
                                <code><?= e($key) ?></code>
                                <?php if ($m['help']): ?><div class="cfg-help"><?= e($m['help']) ?></div><?php endif; ?>
                            </div>
                            <div class="cfg-val">
                                <?php if ($m['type'] === 'bool'): ?>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" role="switch"
                                               name="cfg[<?= e($key) ?>]" value="1" <?= $boolTrue($m['value']) ? 'checked' : '' ?>>
                                    </div>
                                <?php elseif ($m['secret']): ?>
                                    <input type="password" class="form-control form-control-sm" autocomplete="new-password"
                                           name="cfg[<?= e($key) ?>]"
                                           placeholder="<?= (string)$m['value'] !== '' ? '••• gesetzt (leer lassen = unverändert)' : 'nicht gesetzt' ?>">
                                    <?php if ((string)$m['value'] !== ''): ?>
                                        <label class="cfg-clear"><input type="checkbox" name="clr[<?= e($key) ?>]" value="1"> leeren</label>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <input type="text" class="form-control form-control-sm"
                                           name="cfg[<?= e($key) ?>]" value="<?= e((string)$m['value']) ?>">
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php if ($gKey === 'smtp'): ?>
                        <div class="cfg-note mt-2"><i class="bi bi-arrow-right-short"></i>
                            Mehrere SMTP-Server verwalten:
                            <a href="smtp_server.php">SMTP-Server-Editor</a>.</div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <div class="d-flex justify-content-end mb-4">
                <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Änderungen speichern</button>
            </div>
        </form>
    </div>

    <!-- ── Änderungsprotokoll ── -->
    <div class="tab-pane fade" id="tab-audit">
        <div class="cfg-card">
            <h6><i class="bi bi-journal-text"></i>Änderungsprotokoll <span class="cfg-note">(neueste zuerst, max. 300)</span></h6>
            <?php if (!$auditRows): ?>
                <div class="text-muted small">Noch keine Änderungen protokolliert.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm cfg-audit mb-0">
                        <thead><tr>
                            <th>Zeitpunkt</th><th>Admin</th><th>Deployment</th><th>Quelle</th>
                            <th>Schlüssel</th><th>Alt</th><th>Neu</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($auditRows as $r): ?>
                            <tr>
                                <td class="text-nowrap"><?= e((string)($r['ts'] ?? '')) ?></td>
                                <td><?= e((string)($r['admin'] ?? '')) ?></td>
                                <td><span class="badge bg-light text-muted"><?= e((string)($r['deployment'] ?? '')) ?></span></td>
                                <td><span class="badge <?= ($r['source'] ?? '') === 'env' ? 'bg-primary' : 'bg-info text-dark' ?>"><?= e((string)($r['source'] ?? '')) ?></span></td>
                                <td><code><?= e((string)($r['key'] ?? '')) ?></code></td>
                                <td><code><?= e((string)($r['old'] ?? '')) ?></code></td>
                                <td><code><?= e((string)($r['new'] ?? '')) ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php layoutEnd(); ?>
