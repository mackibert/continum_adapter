<?php
/**
 * monitor.php — Live-Monitoring-Dashboard (Admin-only)
 *
 * Aggregiert den Zustand der Subsysteme zu Ampeln/KPIs/Sparklines + "Letzte
 * Veränderungen"-Feed. Aktualisierung per SSE. Schwellwerte und Alarm-Kanäle
 * sind über die UI konfigurierbar (data/monitor_config.json).
 *
 * Subsysteme: DB · BC-API/Order-Sync · Mailer · FundraisingBox · Wallet ·
 *             Newsletter · SSL · Smoke-Tests · System · Login
 *
 * Endpunkte:
 *   monitor.php                 → Dashboard (EventSource auf ?action=stream)
 *   monitor.php?action=stream   → SSE Health-Snapshots (+ Alarm-Auswertung)
 *   monitor.php?action=health   → einmaliges JSON (auch für externe Uptime-Checks)
 *   monitor.php?action=check    → Health prüfen + ggf. Alarm senden (für Cron)
 *   monitor.php?action=save_config (POST) → Schwellwerte/Alarm speichern
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/uid_autofill.php';
require_once __DIR__ . '/smoke_check.php';
require_once __DIR__ . '/bc_availability.php';

const MON_CONFIG_FILE = __DIR__ . '/data/monitor_config.json';
const MON_STATE_FILE  = __DIR__ . '/data/monitor_alert_state.json';
const MON_UID_STATE   = __DIR__ . '/data/monitor_uid_state.json';

// Zugang: normal nur eingeloggte Admins. Ausnahme: ?action=check&token=… mit gültigem
// Cron-Token (für zeitgesteuerte Alarm-Prüfung ohne Login).
$monTokenOk = false;
if (in_array(($_GET['action'] ?? ''), ['check', 'report', 'smoketest'], true)) {
    $providedTok = (string)($_GET['token'] ?? '');
    $cfgTok = '';
    if ($providedTok !== '' && is_readable(MON_CONFIG_FILE)) {
        $j = json_decode((string)file_get_contents(MON_CONFIG_FILE), true);
        $cfgTok = is_array($j) ? (string)($j['alert_token'] ?? '') : '';
    }
    if ($cfgTok !== '' && hash_equals($cfgTok, $providedTok)) { $monTokenOk = true; }
}
if (!$monTokenOk) {
    if (!isLoggedIn()) { header('Location: index.php?action=login'); exit; }
    if (!isAdmin())    { http_response_code(403); die('Kein Zugriff.'); }
}

// ── Konfiguration (Defaults + Persistenz) ────────────────────────────────────
function monDefaults(): array
{
    return [
        'cron_warn_s'   => 900,    'cron_crit_s'  => 3600,
        'errrate_warn'  => 1.0,    'errrate_crit' => 5.0,
        'ssl_warn_d'    => 30,     'ssl_crit_d'   => 14,
        'disk_warn'     => 85,     'disk_crit'    => 95,
        'mem_warn'      => 85,     'mem_crit'     => 95,
        'smoke_stale_h' => 26,
        'logerr_warn'   => 10,     'logerr_crit'  => 100,
        'login_warn'    => 20,     'login_crit'   => 100,
        'frb_warn_h'    => 48,
        'wallet_warn_h' => 0,      // 0 = keine Warnung über Alter
        'nl_stale_d'    => 0,      // 0 = keine Warnung über letztes Versanddatum
        'stream_interval' => 10,
        // Alarm
        'alert_enabled'      => false,
        'alert_email'        => '',
        'alert_webhook'      => '',
        'alert_cooldown_min' => 30,
        'alert_on_recovery'  => true,
        'alert_level'        => 'warn', // ab welcher Stufe alarmiert wird: 'warn' oder 'crit'
        'alert_token'        => '',     // Cron-Token für ?action=check / ?action=report ohne Login
        'report_email'       => 'schramm@objectix.de', // Empfänger des Mitternachts-Tagesreports
        // Manueller Health-Check (Button im Dashboard): externer health.php-Endpunkt + Token.
        // health_url leer = gleiche Domain /health.php. Token wird NUR serverseitig gesendet.
        'health_url'         => '',
        'health_token'       => '',
    ];
}

function monConfig(): array
{
    static $cfg = null;
    if ($cfg !== null) { return $cfg; }
    $cfg = monDefaults();
    if (is_readable(MON_CONFIG_FILE)) {
        $j = json_decode((string)file_get_contents(MON_CONFIG_FILE), true);
        if (is_array($j)) { $cfg = array_merge($cfg, $j); }
    }
    return $cfg;
}

function monSaveConfig(array $in): bool
{
    $d = monDefaults();
    $out = monConfig();
    foreach ($d as $k => $def) {
        if (!array_key_exists($k, $in)) { continue; }
        if (is_bool($def))      { $out[$k] = (bool)$in[$k]; }
        elseif (is_int($def))   { $out[$k] = max(0, (int)$in[$k]); }
        elseif (is_float($def)) { $out[$k] = max(0, (float)$in[$k]); }
        else                    { $out[$k] = trim((string)$in[$k]); }
    }
    @mkdir(dirname(MON_CONFIG_FILE), 0775, true);
    return (bool)@file_put_contents(MON_CONFIG_FILE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

// ── Acknowledge / Fehlerspeicher zurücksetzen ────────────────────────────────
// Nicht-destruktiv: ein Zeitstempel-Wasserzeichen je Quelle. Fehler ÄLTER als dieses
// Wasserzeichen werden in Kachel/Feed ausgeblendet (das Log selbst bleibt erhalten).
const MON_ACK_FILE = __DIR__ . '/data/monitor_ack.json';
function monAck(): array
{
    static $a = null;
    if ($a !== null) { return $a; }
    $a = [];
    if (is_readable(MON_ACK_FILE)) {
        $j = json_decode((string)file_get_contents(MON_ACK_FILE), true);
        if (is_array($j)) { $a = $j; }
    }
    return $a;
}
function monAckTs(string $tile): ?string
{
    $ts = (int)(monAck()[$tile] ?? 0);
    return $ts > 0 ? date('Y-m-d H:i:s', $ts) : null;
}
function monSetAck(string $tile): bool
{
    $a = monAck(); $a[$tile] = time();
    @mkdir(dirname(MON_ACK_FILE), 0775, true);
    return (bool)@file_put_contents(MON_ACK_FILE, json_encode($a, JSON_UNESCAPED_SLASHES));
}

// ── Hilfen ───────────────────────────────────────────────────────────────────
function monWorst(string ...$states): string
{
    $rank = ['ok' => 0, 'unknown' => 1, 'warn' => 2, 'crit' => 3];
    $worst = 'ok';
    foreach ($states as $s) { if (($rank[$s] ?? 0) > ($rank[$worst] ?? 0)) { $worst = $s; } }
    return $worst;
}
function monAgeHuman(?int $ts): string
{
    if ($ts === null) { return '—'; }
    $d = max(0, time() - $ts);
    if ($d < 60) return $d . ' s';
    if ($d < 3600) return floor($d / 60) . ' min';
    if ($d < 86400) return floor($d / 3600) . ' h';
    return floor($d / 86400) . ' d';
}
function monTailLines(string $file, int $bytes = 65536): array
{
    if (!is_readable($file)) { return []; }
    $fh = @fopen($file, 'rb'); if (!$fh) { return []; }
    $size = fstat($fh)['size'] ?? 0;
    if ($size > $bytes) { fseek($fh, -$bytes, SEEK_END); }
    $data = stream_get_contents($fh); fclose($fh);
    return $data === false ? [] : array_values(array_filter(explode("\n", $data), fn($l) => trim($l) !== ''));
}
function monFirstReadable(array $paths): ?string
{
    foreach ($paths as $p) { if (is_readable($p)) { return $p; } }
    return null;
}
function monTrunc(?string $s, int $n = 200): string
{
    $s = trim((string)$s);
    return mb_strlen($s) > $n ? mb_substr($s, 0, $n) . '…' : $s;
}

/**
 * Übersetzt eine gespeicherte SMTP-Antwort in eine verständliche Fehlerursache.
 * Format (getSmtpLogText): "=== user@example.com ===\nconnect: …\n> RCPT TO:… < …\n
 *                          stage: RCPT TO\nFEHLER: … erhalten: 550 5.1.1 …".
 * Liefert ['code'=>int|null, 'enhanced'=>string|null, 'reason'=>string,
 *          'stage'=>?string, 'stage_label'=>?string, 'scope'=>string, 'detail'=>string].
 *   scope: 'systemic' (betrifft alle Mails: Verbindung/Auth/Absender) | 'recipient'
 *          (nur diese Adresse: Empfänger/Inhalt) | 'unknown'.
 */
function monSmtpExplain(?string $resp): array
{
    static $ENH = [
        '4.2.1'=>'Postfach voll (temporär)', '4.2.2'=>'Speicherlimit überschritten',
        '4.3.0'=>'Server-Problem (temporär)', '4.3.2'=>'System überlastet',
        '4.4.1'=>'Zielserver nicht erreichbar', '4.4.2'=>'Verbindung unterbrochen',
        '4.5.3'=>'Zu viele Empfänger', '4.7.0'=>'Sicherheitsfehler (temporär)',
        '4.7.1'=>'Temporär abgewiesen (Greylisting/Rate-Limit)', '4.7.28'=>'SPF/DMARC-Fehler (temporär)',
        '5.1.0'=>'Adressfehler', '5.1.1'=>'Empfänger-Adresse unbekannt',
        '5.1.2'=>'Unbekannte Domain', '5.1.3'=>'Adresse syntaktisch ungültig',
        '5.1.8'=>'Absender-Adresse ungültig', '5.2.0'=>'Postfach-Problem',
        '5.2.1'=>'Postfach nicht aktiv/gesperrt', '5.2.2'=>'Postfach voll',
        '5.2.3'=>'Nachricht zu groß', '5.4.0'=>'Routing-/DNS-Fehler',
        '5.5.0'=>'Protokollfehler', '5.5.1'=>'Befehl nicht erkannt',
        '5.5.2'=>'Syntaxfehler (HELO/EHLO)', '5.7.0'=>'Zugriff verweigert',
        '5.7.1'=>'Nachricht abgelehnt (Spam/Policy)', '5.7.8'=>'Authentifizierung fehlgeschlagen',
        '5.7.9'=>'Authentifizierung erforderlich', '5.7.26'=>'DMARC-Richtlinie verletzt',
    ];
    static $STAGE = [
        'CONNECT'=>'Verbindungsaufbau', 'GREETING'=>'Server-Begrüßung', 'EHLO'=>'Handshake (EHLO)',
        'STARTTLS'=>'TLS-Verschlüsselung', 'AUTH'=>'Authentifizierung am Mailserver',
        'MAIL FROM'=>'Absender', 'RCPT TO'=>'Empfänger', 'DATA'=>'Nachrichtenübertragung',
        'QUIT'=>'Abschluss',
    ];
    // Welche Phase betrifft alle Mails (systemisch) vs. nur diese Adresse?
    static $SYSTEMIC = ['CONNECT'=>1,'GREETING'=>1,'EHLO'=>1,'STARTTLS'=>1,'AUTH'=>1,'MAIL FROM'=>1];

    $resp = trim((string)$resp);
    $out  = ['code'=>null, 'enhanced'=>null, 'reason'=>'', 'stage'=>null,
             'stage_label'=>null, 'scope'=>'unknown', 'detail'=>$resp];

    // Phase aus dem gespeicherten Dialog lesen (vom Mailer geschrieben: "stage: RCPT TO")
    if (preg_match('/stage:\s*([A-Z][A-Z ]*)/', $resp, $ms)) {
        $out['stage']       = trim($ms[1]);
        $out['stage_label'] = $STAGE[$out['stage']] ?? $out['stage'];
        $out['scope']       = isset($SYSTEMIC[$out['stage']]) ? 'systemic' : 'recipient';
    }

    if ($resp === '' || stripos($resp, 'kein Response') !== false) {
        $out['reason'] = 'Keine Server-Antwort (Verbindung/Timeout)';
        $out['scope']  = $out['scope'] === 'unknown' ? 'systemic' : $out['scope'];
        return $out;
    }

    // Tatsächlich erhaltener Code: bei Fehlern steht er nach "erhalten:"
    $out['code'] = mailerSmtpCode($resp);
    // Enhanced-Status-Code (z. B. 5.1.1)
    if (preg_match('/\b([245]\.\d{1,3}\.\d{1,3})\b/', $resp, $m)) {
        $out['enhanced'] = $m[1];
    }

    $enhLabel = $out['enhanced'] !== null ? ($ENH[$out['enhanced']] ?? null) : null;
    if ($enhLabel !== null) {
        $out['reason'] = $enhLabel;
    } else {
        $c = $out['code'];
        $out['reason'] = $c === null ? 'Unbekannter SMTP-Fehler'
            : ($c >= 500 ? 'Dauerhaft abgelehnt (5xx)'
            : ($c >= 400 ? 'Temporär abgelehnt (4xx)'
            : 'SMTP-Antwort ' . $c));
    }
    // TLS-Handshake hat keinen SMTP-Code, aber eine klare Ursache
    if ($out['code'] === null && stripos($resp, 'TLS-Handshake') !== false) {
        $out['reason'] = 'TLS-Handshake fehlgeschlagen';
    }
    if ($out['code'] === null && stripos($resp, 'Verbindung fehlgeschlagen') !== false) {
        $out['reason'] = 'Mailserver nicht erreichbar (Verbindung/Timeout)';
    }
    return $out;
}

/** Liefert die letzten fehlgeschlagenen Mails mit decodierter Ursache (für das Mailer-Detail). */
function monMailerErrors(PDO $db, int $limit = 25): array
{
    $rows = [];
    try {
        $ackM  = monAckTs('mailer');
        $ackMc = $ackM ? (' AND timestamp > ' . $db->quote($ackM)) : '';
        $st = $db->query(
            "SELECT id, timestamp, address, subject, smtp_response FROM mailer
             WHERE (smtp_response IS NULL OR smtp_response LIKE '%FEHLER%' OR smtp_response LIKE '%kein Response%'){$ackMc}
             ORDER BY id DESC LIMIT " . max(1, min(100, $limit))
        );
        foreach ($st as $r) {
            $exp = monSmtpExplain($r['smtp_response'] ?? null);
            $rows[] = [
                'id'          => (int)$r['id'],
                'ts'          => $r['timestamp'] ? strtotime($r['timestamp']) : null,
                'address'     => (string)($r['address'] ?? ''),
                'subject'     => (string)($r['subject'] ?? ''),
                'code'        => $exp['code'],
                'enhanced'    => $exp['enhanced'],
                'reason'      => $exp['reason'],
                'stage'       => $exp['stage'],
                'stage_label' => $exp['stage_label'],
                'scope'       => $exp['scope'],
                'raw'         => monTrunc($r['smtp_response'] ?? '', 600),
            ];
        }
    } catch (Throwable $e) {}
    return $rows;
}

// ─────────────────────────────────────────────────────────────────────────────
// COLLECTORS
// ─────────────────────────────────────────────────────────────────────────────
function monHeavyCache(PDO $db): array
{
    static $cache = null; static $at = 0;
    if ($cache !== null && (time() - $at) < 60) { return $cache; }
    $out = ['backlog' => null, 'sizes' => []];
    try {
        $sql = "SELECT COUNT(*) FROM z2 z
                WHERE z.`timestamp` >= (CURDATE() - INTERVAL 1 DAY)
                  AND NOT EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id=z.id AND s.http_code IS NOT NULL AND s.http_code<300)
                  AND NOT EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id=z.id AND s.status='aborted')
                  AND ( NOT EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id=z.id)
                        OR EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id=z.id AND (s.status LIKE 'error%' OR s.status='retry'))
                        OR EXISTS (SELECT 1 FROM orderstatus s WHERE s.order_id=z.id AND s.status IN ('queued','transmitting','pending') AND s.updated_at <= NOW() - INTERVAL 300 SECOND) )";
        $out['backlog'] = (int)$db->query($sql)->fetchColumn();
    } catch (Throwable $e) {}
    try {
        $st = $db->query("SELECT TABLE_NAME, DATA_LENGTH+INDEX_LENGTH AS bytes, TABLE_ROWS
             FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
             AND TABLE_NAME IN ('z2','orderstatus','orderstatus_log','mailer','reporter_transactions','newsletter')");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out['sizes'][$r['TABLE_NAME']] = ['bytes' => (int)$r['bytes'], 'rows' => (int)$r['TABLE_ROWS']];
        }
    } catch (Throwable $e) {}
    $cache = $out; $at = time();
    return $cache;
}

/** 14-Tage-Trends für Sparklines (alle 5 min neu). */
function monTrends(PDO $db): array
{
    static $cache = null; static $at = 0;
    if ($cache !== null && (time() - $at) < 300) { return $cache; }

    $labels = [];
    for ($i = 13; $i >= 0; $i--) { $labels[] = date('Y-m-d', strtotime("-{$i} day")); }
    $align = function (array $map) use ($labels) {
        return array_map(fn($d) => (int)($map[$d] ?? 0), $labels);
    };
    $series = ['labels' => $labels, 'bc' => [], 'mailer' => [], 'frb' => []];

    try {
        $m = [];
        foreach ($db->query("SELECT DATE(started_at) d, COALESCE(SUM(sent),0) c FROM order_sync_runs WHERE started_at >= (CURDATE() - INTERVAL 13 DAY) GROUP BY DATE(started_at)") as $r) { $m[$r['d']] = (int)$r['c']; }
        $series['bc'] = $align($m);
    } catch (Throwable $e) { $series['bc'] = array_fill(0, 14, 0); }
    try {
        $m = [];
        foreach ($db->query("SELECT DATE(timestamp) d, COUNT(*) c FROM mailer WHERE timestamp >= (CURDATE() - INTERVAL 13 DAY) GROUP BY DATE(timestamp)") as $r) { $m[$r['d']] = (int)$r['c']; }
        $series['mailer'] = $align($m);
    } catch (Throwable $e) { $series['mailer'] = array_fill(0, 14, 0); }
    try {
        $m = [];
        foreach ($db->query("SELECT DATE(created_at) d, COUNT(*) c FROM reporter_transactions WHERE created_at >= (CURDATE() - INTERVAL 13 DAY) GROUP BY DATE(created_at)") as $r) { $m[$r['d']] = (int)$r['c']; }
        $series['frb'] = $align($m);
    } catch (Throwable $e) { $series['frb'] = array_fill(0, 14, 0); }

    $cache = $series; $at = time();
    return $cache;
}

function monBcSync(PDO $db, array $cfg): array
{
    $m = ['last_run_age'=>null,'sent_today'=>0,'errors_today'=>0,'err_rate'=>0.0,'p95_ms'=>null,'backlog'=>null,'aborted_today'=>0,'cron_age'=>null,
          'oauth_ok'=>null,'service_ok'=>null,'entities_ok'=>0,'entities_total'=>count(BC_AVAIL_ENTITIES),'api_failed'=>0,'probe_ms'=>null,'checks'=>[],'probe_error'=>null];
    try {
        $row = $db->query("SELECT started_at, bc_p95_ms FROM order_sync_runs ORDER BY started_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($row) { $m['last_run_age'] = $row['started_at'] ? strtotime($row['started_at']) : null; $m['p95_ms'] = $row['bc_p95_ms'] !== null ? (float)$row['bc_p95_ms'] : null; }
        $agg = $db->query("SELECT COALESCE(SUM(sent),0) s, COALESCE(SUM(errors),0) e FROM order_sync_runs WHERE started_at >= CURDATE()")->fetch(PDO::FETCH_ASSOC);
        $m['sent_today'] = (int)$agg['s']; $m['errors_today'] = (int)$agg['e'];
        $tot = $m['sent_today'] + $m['errors_today'];
        $m['err_rate'] = $tot > 0 ? round($m['errors_today'] / $tot * 100, 1) : 0.0;
    } catch (Throwable $e) {}
    try { $m['aborted_today'] = (int)$db->query("SELECT COUNT(*) FROM orderstatus_log WHERE status='aborted' AND created_at >= CURDATE()")->fetchColumn(); } catch (Throwable $e) {}
    $m['backlog'] = monHeavyCache($db)['backlog'];

    $logFile = env('ORDER_SYNC_LOG_FILE', '/data/app/vhosts/adapter/_/topics/gob_sts/order_run.log');
    if (is_readable($logFile)) {
        $m['cron_age'] = filemtime($logFile);
    }

    // Check-BC-Avail is the authority for BC availability. Cache for one minute
    // within the long-lived SSE request to avoid re-probing on every 10s tick.
    static $probeCache = null;
    static $probeAt = 0;
    if ($probeCache === null || time() - $probeAt >= 60) {
        try {
            $probeCache = bcAvailRun(['connect_timeout' => 5, 'timeout' => 12]);
        } catch (Throwable $error) {
            $probeCache = [
                'ok' => false,
                'oauth_ok' => false,
                'service_ok' => false,
                'entities_ok' => 0,
                'entities_total' => count(BC_AVAIL_ENTITIES),
                'failed' => count(BC_AVAIL_ENTITIES) + 2,
                'duration_ms' => 0,
                'checks' => [],
                'error' => mb_substr($error->getMessage(), 0, 500),
            ];
        }
        $probeAt = time();
    }
    $m['oauth_ok'] = $probeCache['oauth_ok'];
    $m['service_ok'] = $probeCache['service_ok'];
    $m['entities_ok'] = (int)$probeCache['entities_ok'];
    $m['entities_total'] = (int)$probeCache['entities_total'];
    $m['api_failed'] = (int)$probeCache['failed'];
    $m['probe_ms'] = (int)$probeCache['duration_ms'];
    $m['checks'] = $probeCache['checks'];
    $m['probe_error'] = $probeCache['error'] ?? null;
        $apiStatus = !empty($probeCache['ok']) ? 'ok' : 'crit';

        return ['status'=>$apiStatus,'label'=>'BC API','metrics'=>$m,
            'detail'=>'API '.$m['entities_ok'].'/'.$m['entities_total'].' Entities · Order-Sync-Heartbeat '.monAgeHuman($m['cron_age']).' · '.($m['backlog']??'—').' offen'];
}

function monMailer(PDO $db, array $cfg): array
{
    $m = ['today'=>0,'errors_today'=>0,'err_rate'=>0.0,'last_age'=>null,'week'=>0,'ack'=>monAckTs('mailer')];
    $states = [];
    try {
        $ackCond = $m['ack'] ? (' AND timestamp > ' . $db->quote($m['ack'])) : '';
        $row = $db->query("SELECT SUM(DATE(timestamp)=CURDATE()) today,
               SUM(DATE(timestamp)=CURDATE() AND (smtp_response IS NULL OR smtp_response LIKE '%FEHLER%' OR smtp_response LIKE '%kein Response%'){$ackCond}) err_today,
               SUM(timestamp >= DATE_SUB(NOW(), INTERVAL 7 DAY)) week, MAX(timestamp) last_ts FROM mailer")->fetch(PDO::FETCH_ASSOC);
        $m['today']=(int)($row['today']??0); $m['errors_today']=(int)($row['err_today']??0); $m['week']=(int)($row['week']??0);
        $m['last_age']=!empty($row['last_ts'])?strtotime($row['last_ts']):null;
        $m['err_rate']=$m['today']>0?round($m['errors_today']/$m['today']*100,1):0.0;
        if ($m['err_rate']>$cfg['errrate_crit']) { $states[]='crit'; } elseif ($m['err_rate']>$cfg['errrate_warn']) { $states[]='warn'; }
    } catch (Throwable $e) { $states[]='unknown'; }
    return ['status'=>monWorst(...$states ?: ['ok']),'label'=>'Mailer','metrics'=>$m,'detail'=>$m['today'].' heute · '.$m['errors_today'].' Fehler'];
}

function monFrb(PDO $db, array $cfg): array
{
    // Gesundheit der FRB-Anbindung = Frische des IMPORTS (fetched_at), nicht der Spende selbst:
    // reporter_transactions wird nur durch den FRB-Sync befüllt; created_at ist datumsgenau (YYYY-MM-DD).
    $m = ['last_sync'=>null,'last_donation'=>null,'today'=>0,'h24'=>0,'total'=>0];
    $states = [];
    try {
        $row = $db->query("SELECT MAX(fetched_at) last_sync, MAX(created_at) last_don,
               SUM(created_at = CURDATE()) today, COUNT(*) total FROM reporter_transactions")->fetch(PDO::FETCH_ASSOC);
        $m['last_sync']     = !empty($row['last_sync']) ? strtotime($row['last_sync']) : null;
        $m['last_donation'] = !empty($row['last_don'])  ? strtotime($row['last_don'])  : null;
        $m['today'] = (int)($row['today'] ?? 0);
        $m['total'] = (int)($row['total'] ?? 0);
        $m['h24']   = (int)$db->query("SELECT COUNT(*) FROM reporter_transactions WHERE created_at >= (CURDATE() - INTERVAL 1 DAY)")->fetchColumn();
        if ($m['last_sync'] === null)                                          { $states[] = 'unknown'; }
        elseif ((time() - $m['last_sync']) > max(1,(int)$cfg['frb_warn_h'])*3600) { $states[] = 'warn'; }
    } catch (Throwable $e) { $states[] = 'unknown'; }
    return ['status'=>monWorst(...$states ?: ['ok']),'label'=>'FundraisingBox','metrics'=>$m,
            'detail'=>'Import vor '.monAgeHuman($m['last_sync']).' · letzte Spende '.($m['last_donation']?date('d.m.Y',$m['last_donation']):'—')];
}

function monDb(PDO $db): array
{
    $heavy = monHeavyCache($db);
    $m = ['reachable'=>true,'schema'=>null,'sizes'=>$heavy['sizes'],'biggest'=>'','biggest_mb'=>0];
    $states = ['ok'];
    try { $m['schema']=(string)$db->query('SELECT DATABASE()')->fetchColumn(); } catch (Throwable $e) { $m['reachable']=false; $states=['crit']; }
    $maxB=0; foreach ($m['sizes'] as $t=>$i) { if ($i['bytes']>$maxB) { $maxB=$i['bytes']; $m['biggest']=$t; } }
    $m['biggest_mb']=round($maxB/1048576,1);
    return ['status'=>monWorst(...$states),'label'=>'Datenbank','metrics'=>$m,'detail'=>($m['schema']?:'n/a').' · größte: '.($m['biggest']?:'—').' '.$m['biggest_mb'].' MB'];
}

function monWallet(PDO $db, array $cfg): array
{
    $m = ['devices'=>null,'last_reg'=>null];
    $states = [];
    try {
        $has = $db->query("SHOW TABLES LIKE 'wallet_devices'")->fetchColumn();
        if ($has === false) { return ['status'=>'unknown','label'=>'Wallet','metrics'=>$m,'detail'=>'keine Tabelle']; }
        $row = $db->query("SELECT COUNT(*) c, MAX(registered_at) last_reg FROM wallet_devices")->fetch(PDO::FETCH_ASSOC);
        $m['devices']=(int)($row['c']??0);
        $m['last_reg']=!empty($row['last_reg'])?strtotime($row['last_reg']):null;
        if (!empty($cfg['wallet_warn_h']) && $m['last_reg']!==null && (time()-$m['last_reg'])>$cfg['wallet_warn_h']*3600) { $states[]='warn'; }
    } catch (Throwable $e) { $states[]='unknown'; }
    return ['status'=>monWorst(...$states ?: ['ok']),'label'=>'Wallet','metrics'=>$m,'detail'=>($m['devices']??'—').' Geräte · letzte Reg. '.monAgeHuman($m['last_reg'])];
}

function monNewsletter(PDO $db, array $cfg): array
{
    $m = ['signup_30'=>0,'cancel_30'=>0,'last_send'=>null];
    $states = [];
    try {
        $row = $db->query("SELECT SUM(remove='1' AND timestamp>=DATE_SUB(NOW(),INTERVAL 30 DAY)) signups,
               SUM(remove='cancel' AND timestamp>=DATE_SUB(NOW(),INTERVAL 30 DAY)) cancels FROM newsletter")->fetch(PDO::FETCH_ASSOC);
        $m['signup_30']=(int)($row['signups']??0); $m['cancel_30']=(int)($row['cancels']??0);
    } catch (Throwable $e) { $states[]='unknown'; }
    try {
        $ls = $db->query("SELECT MAX(sent_at) FROM newsletter_sends")->fetchColumn();
        $m['last_send'] = $ls ? strtotime($ls) : null;
        if (!empty($cfg['nl_stale_d']) && $m['last_send']!==null && (time()-$m['last_send'])>$cfg['nl_stale_d']*86400) { $states[]='warn'; }
    } catch (Throwable $e) {}
    return ['status'=>monWorst(...$states ?: ['ok']),'label'=>'Newsletter','metrics'=>$m,
            'detail'=>'+'.$m['signup_30'].' / -'.$m['cancel_30'].' (30d) · Versand '.monAgeHuman($m['last_send'])];
}

function monSsl(array $cfg): array
{
    $m = ['min_days'=>null,'hosts'=>[],'error_hosts'=>0];
    $states = [];
    $file = __DIR__ . '/data/ssl_cache.json';
    if (!is_readable($file)) { return ['status'=>'unknown','label'=>'SSL','metrics'=>$m,'detail'=>'kein Cache']; }
    $data = json_decode((string)file_get_contents($file), true);
    if (!is_array($data)) { return ['status'=>'unknown','label'=>'SSL','metrics'=>$m,'detail'=>'Cache unleserlich']; }
    $items = [];
    foreach ($data as $v) { if (is_array($v) && (isset($v['days_left'])||isset($v['error'])||isset($v['host']))) { $items[]=$v; } }
    foreach ($items as $it) {
        $host=$it['host']??'?';
        if (!empty($it['error'])) { $m['error_hosts']++; $m['hosts'][]=['host'=>$host,'days'=>null,'error'=>true]; $states[]='crit'; continue; }
        $days=isset($it['days_left'])?(int)$it['days_left']:null;
        $m['hosts'][]=['host'=>$host,'days'=>$days,'error'=>false];
        if ($days!==null) { $m['min_days']=$m['min_days']===null?$days:min($m['min_days'],$days);
            if ($days<$cfg['ssl_crit_d']) { $states[]='crit'; } elseif ($days<$cfg['ssl_warn_d']) { $states[]='warn'; } }
    }
    return ['status'=>monWorst(...$states ?: ['ok']),'label'=>'SSL','metrics'=>$m,'detail'=>$m['min_days']===null?(count($items).' Hosts'):('min. '.$m['min_days'].' Tage')];
}

function monSmoke(array $cfg): array
{
    $m = ['total'=>0,'passed'=>0,'failed'=>0,'age'=>null];
    $file = __DIR__ . '/test-results/smoke-latest.json';
    if (!is_readable($file)) { return ['status'=>'unknown','label'=>'Smoke-Tests','metrics'=>$m,'detail'=>'kein Ergebnis']; }
    $data = json_decode((string)file_get_contents($file), true) ?: [];
    $m['total']=(int)($data['total_tests']??0); $m['passed']=(int)($data['passed']??0); $m['failed']=(int)($data['failed']??0); $m['age']=filemtime($file);
    $age=time()-$m['age']; $status='ok';
    if ($m['failed']>0) { $status='crit'; } elseif ($age>$cfg['smoke_stale_h']*3600) { $status='warn'; }
    return ['status'=>$status,'label'=>'Smoke-Tests','metrics'=>$m,'detail'=>$m['passed'].'/'.$m['total'].' grün · vor '.monAgeHuman($m['age'])];
}

function monSystem(array $cfg): array
{
    $m = ['load1'=>null,'cpus'=>null,'load_pct'=>null,'mem_pct'=>null,'disk_pct'=>null,'uptime'=>null,'log_errors'=>null];
    $states = [];
    if (is_readable('/proc/loadavg')) {
        $la=explode(' ',(string)file_get_contents('/proc/loadavg')); $m['load1']=(float)($la[0]??0);
        $cpus=is_readable('/proc/cpuinfo')?max(1,substr_count((string)file_get_contents('/proc/cpuinfo'),'processor')):1;
        $m['cpus']=$cpus; $m['load_pct']=round($m['load1']/$cpus*100);
        if ($m['load1']>2*$cpus) { $states[]='crit'; } elseif ($m['load1']>$cpus) { $states[]='warn'; }
    }
    if (is_readable('/proc/meminfo')) {
        $mi=(string)file_get_contents('/proc/meminfo');
        if (preg_match('/MemTotal:\s+(\d+)/',$mi,$t)&&preg_match('/MemAvailable:\s+(\d+)/',$mi,$a)) {
            $tot=(int)$t[1]; $av=(int)$a[1];
            if ($tot>0) { $m['mem_pct']=round((1-$av/$tot)*100);
                if ($m['mem_pct']>$cfg['mem_crit']) { $states[]='crit'; } elseif ($m['mem_pct']>$cfg['mem_warn']) { $states[]='warn'; } }
        }
    }
    $free=@disk_free_space('/'); $tot=@disk_total_space('/');
    if ($free!==false && $tot && $tot>0) { $m['disk_pct']=round((1-$free/$tot)*100);
        if ($m['disk_pct']>$cfg['disk_crit']) { $states[]='crit'; } elseif ($m['disk_pct']>$cfg['disk_warn']) { $states[]='warn'; } }
    if (is_readable('/proc/uptime')) { $m['uptime']=(int)(float)explode(' ',(string)file_get_contents('/proc/uptime'))[0]; }
    $errLog=monFirstReadable(['/var/log/apache2/app01-live_error.log','/var/log/apache2/error.log','/var/log/httpd/error_log','/var/log/nginx/error.log']);
    if ($errLog) {
        // Nur ECHTE Fehler der letzten Stunde zählen (keine Warnings/Notices/Deprecated).
        $lines=monTailLines($errLog,262144);
        $cutoff=time()-3600; $errs=0;
        foreach ($lines as $l) {
            // genuine Fehler: PHP Fatal/Parse ODER Apache-Modul-Fehler [xyz:error]
            if (!preg_match('/\bPHP (Fatal error|Parse error)\b/i',$l) && !preg_match('/\[[a-z_]+:error\]/i',$l)) { continue; }
            // Warnungen/Hinweise sind keine Fehler
            if (preg_match('/\bPHP (Warning|Notice|Deprecated)\b/i',$l)) { continue; }
            // Apache-Zeitstempel berücksichtigen, falls vorhanden: [Sat Jun 14 11:00:00.000000 2026]
            if (preg_match('/^\[\w{3}\s+(\w{3})\s+(\d{1,2})\s+(\d{2}:\d{2}:\d{2})(?:\.\d+)?\s+(\d{4})\]/',$l,$tm)) {
                $ts=strtotime("{$tm[1]} {$tm[2]} {$tm[4]} {$tm[3]}");
                if ($ts!==false && $ts<$cutoff) { continue; }
            }
            $errs++;
        }
        $m['log_errors']=$errs;
        $m['log_window']='1h';
        if ($errs>$cfg['logerr_crit']) { $states[]='crit'; } elseif ($errs>$cfg['logerr_warn']) { $states[]='warn'; }
    }
    return ['status'=>monWorst(...$states ?: ['ok']),'label'=>'System','metrics'=>$m,
            'detail'=>($m['load1']!==null?'Load '.$m['load1']:'').($m['mem_pct']!==null?' · RAM '.$m['mem_pct'].'%':'').($m['disk_pct']!==null?' · Disk '.$m['disk_pct'].'%':'')];
}

/**
 * Parst fehlgeschlagene Login-Versuche aus dem syslog-Tail (Zeit / E-Mail / versuchtes
 * Passwort), gleiche Erkennung wie login_monitor.php. 60 s gecacht.
 *
 * @return array<int,array{ts:?int,email:string,password:string}>
 */
function monLoginAttempts(int $hours = 24, int $limit = 200): array
{
    static $cache = null; static $at = 0;
    if ($cache === null || (time() - $at) >= 60) {
        $cache = [];
        $file = monFirstReadable(['/var/log/syslog','/var/log/messages']);
        if ($file) {
            $lines = monTailLines($file, 524288);
            $year = (int)date('Y'); $now = time();
            foreach ($lines as $l) {
                if (strpos($l, 'dhs_adapter') === false) { continue; }
                if (!preg_match('/(\w{3}\s+\d+\s+\d+:\d+:\d+).*email (\S+?)password (.+?)(?:>>|user )/', $l, $mm)) { continue; }
                $ts = @strtotime($mm[1] . ' ' . $year);
                if ($ts === false) { $ts = null; }
                elseif ($ts > $now + 86400) { $ts = @strtotime($mm[1] . ' ' . ($year - 1)) ?: null; }
                $cache[] = ['ts' => $ts, 'email' => strtolower(trim($mm[2])), 'password' => trim($mm[3])];
            }
        }
        $at = time();
    }
    $since = time() - max(1, $hours) * 3600;
    $out = array_values(array_filter($cache, fn($e) => $e['ts'] === null || $e['ts'] >= $since));
    usort($out, fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
    return $limit > 0 ? array_slice($out, 0, $limit) : $out;
}

function monLogin(array $cfg): array
{
    $file = monFirstReadable(['/var/log/syslog','/var/log/messages']);
    if (!$file) { return ['status'=>'unknown','label'=>'Login','metrics'=>['failed_24h'=>null],'detail'=>'syslog n/a']; }
    $fails = count(monLoginAttempts(24, 0));
    $m = ['failed_24h' => $fails];
    $status = 'ok';
    if ($fails > $cfg['login_crit']) { $status = 'crit'; }
    elseif ($fails > $cfg['login_warn']) { $status = 'warn'; }
    return ['status'=>$status,'label'=>'Login','metrics'=>$m,'detail'=>$fails.' Fehlversuche (24h)'];
}

/**
 * UID-Integrität: zählt user-Datensätze ohne UID (NULL/0). Diese werden vom
 * Cron (?action=check) automatisch mit der nächsten freien UID gefüllt — die
 * Kachel zeigt offene Fälle sowie das Ergebnis der letzten Auto-Reparatur.
 */
function monUid(PDO $db): array
{
    $m = ['missing'=>0, 'dup_rows'=>0, 'dup_groups'=>0, 'last_fix_ts'=>null, 'last_fixed'=>0];
    $states = [];
    try {
        $m['missing'] = (int)$db->query("SELECT COUNT(*) FROM user WHERE uid IS NULL OR uid = 0")->fetchColumn();
        $dg = $db->query("SELECT COUNT(*) groups, COALESCE(SUM(c-1),0) rows FROM
                          (SELECT COUNT(*) c FROM user WHERE uid IS NOT NULL AND uid > 0 GROUP BY uid HAVING c > 1) t")
                 ->fetch(PDO::FETCH_ASSOC);
        $m['dup_groups'] = (int)($dg['groups'] ?? 0);
        $m['dup_rows']   = (int)($dg['rows'] ?? 0);
        // Dubletten verletzen die Eindeutigkeit → crit; nur fehlende UIDs → warn.
        if ($m['dup_rows'] > 0)     { $states[] = 'crit'; }
        elseif ($m['missing'] > 0)  { $states[] = 'warn'; }
    } catch (Throwable $e) { $states[] = 'unknown'; }

    if (is_readable(MON_UID_STATE)) {
        $j = json_decode((string)file_get_contents(MON_UID_STATE), true);
        if (is_array($j)) {
            $m['last_fix_ts'] = isset($j['ts']) ? (int)$j['ts'] : null;
            $m['last_fixed']  = isset($j['fixed']) ? (int)$j['fixed'] : 0;
        }
    }

    $open = [];
    if ($m['dup_rows'] > 0) { $open[] = $m['dup_rows'] . ' Dubletten-Zeilen (' . $m['dup_groups'] . ' UID-Werte)'; }
    if ($m['missing'] > 0)  { $open[] = $m['missing'] . ' ohne UID'; }
    $detail = $open
        ? (implode(' · ', $open) . ' — Auto-Fix beim nächsten Cron-Lauf')
        : ('alle UIDs eindeutig' . ($m['last_fix_ts'] ? ' · zuletzt repariert: ' . monAgeHuman($m['last_fix_ts']) . ' her' : ''));
    return ['status'=>monWorst(...$states ?: ['ok']),'label'=>'UID-Vergabe','metrics'=>$m,'detail'=>$detail];
}

/**
 * Führt die automatische UID-Vergabe aus (für den regelmäßigen Cron-Lauf): füllt
 * uid=0/NULL und schreibt das Ergebnis nach MON_UID_STATE, damit die Kachel den
 * letzten Stand zeigen kann. Tut nichts, wenn keine offenen Datensätze existieren.
 */
function monUidAutofillRun(PDO $db): array
{
    $res = uidDedupeAndFill($db, true);
    if ($res['executed'] && $res['reassigned'] > 0) {
        @mkdir(dirname(MON_UID_STATE), 0775, true);
        @file_put_contents(MON_UID_STATE, json_encode([
            'ts'    => time(),
            'fixed' => $res['reassigned'],
        ], JSON_UNESCAPED_SLASHES));
    }
    return $res;
}

/** Feed mit Fehler-Details. */
function monFeed(PDO $db): array
{
    $events = [];
    $add = function (?int $ts, string $sev, string $icon, string $text, string $detail = '') use (&$events) {
        if ($ts === null) { return; }
        $events[] = ['ts'=>$ts,'sev'=>$sev,'icon'=>$icon,'text'=>$text,'detail'=>$detail];
    };
    try {
        foreach ($db->query("SELECT started_at, sent, errors FROM order_sync_runs ORDER BY started_at DESC LIMIT 6") as $r) {
            $add(strtotime($r['started_at']), ((int)$r['errors']>0?'warn':'ok'), 'bi-arrow-repeat',
                'BC-Lauf: '.(int)$r['sent'].' sent, '.(int)$r['errors'].' Fehler');
        }
    } catch (Throwable $e) {}
    try {
        $ackB = monAckTs('bc'); $ackBc = $ackB ? (' AND created_at > ' . $db->quote($ackB)) : '';
        foreach ($db->query("SELECT order_id, identifikation, status, http_code, error_message, created_at FROM orderstatus_log WHERE (status='aborted' OR status LIKE 'error%'){$ackBc} ORDER BY id DESC LIMIT 8") as $r) {
            $sev = $r['status']==='aborted' ? 'crit' : 'warn';
            $det = '';
            if ($r['http_code'] !== null) { $det .= 'HTTP '.(int)$r['http_code'].' '; }
            if (!empty($r['error_message'])) { $det .= monTrunc($r['error_message'], 240); }
            $add(strtotime($r['created_at']), $sev, 'bi-x-octagon',
                'Order '.($r['identifikation'] ?: $r['order_id']).': '.$r['status'], trim($det));
        }
    } catch (Throwable $e) {}
    try {
        $ackM = monAckTs('mailer'); $ackMc = $ackM ? (' AND timestamp > ' . $db->quote($ackM)) : '';
        foreach ($db->query("SELECT timestamp, address, subject, smtp_response FROM mailer WHERE (smtp_response IS NULL OR smtp_response LIKE '%FEHLER%' OR smtp_response LIKE '%kein Response%'){$ackMc} ORDER BY id DESC LIMIT 6") as $r) {
            $exp  = monSmtpExplain($r['smtp_response'] ?? null);
            // Systemische Fehler (Verbindung/Auth/Absender) betreffen ALLE Mails → crit;
            // empfängerbezogene (Adresse/Inhalt) nur diese eine Mail → warn.
            $sev  = $exp['scope'] === 'systemic' ? 'crit' : 'warn';
            $head = 'SMTP-Fehler an '.($r['address'] ?: '?')
                  . ($exp['code'] !== null ? ' ('.$exp['code'].($exp['enhanced'] ? ' '.$exp['enhanced'] : '').')' : '')
                  . ($exp['stage_label'] ? ' — '.$exp['stage_label'] : '');
            $det  = $exp['reason']
                  . ($r['subject'] ? ' · Betreff: '.monTrunc($r['subject'], 60) : '')
                  . ' · '.monTrunc($r['smtp_response'] ?: 'keine Server-Antwort', 220);
            $add(strtotime($r['timestamp']), $sev, 'bi-envelope-exclamation', $head, trim($det));
        }
    } catch (Throwable $e) {}
    try {
        foreach ($db->query("SELECT created_at, fetched_at, first_name, last_name FROM reporter_transactions ORDER BY fetched_at DESC LIMIT 4") as $r) {
            $name=trim(($r['first_name']??'').' '.($r['last_name']??''));
            $ts = !empty($r['fetched_at']) ? strtotime($r['fetched_at']) : (!empty($r['created_at']) ? strtotime($r['created_at']) : null);
            $add($ts, 'ok', 'bi-heart', 'FRB-Spende importiert'.($name!==''?': '.$name:''));
        }
    } catch (Throwable $e) {}
    $sf = __DIR__ . '/test-results/smoke-latest.json';
    if (is_readable($sf)) {
        $sd=json_decode((string)file_get_contents($sf),true) ?: []; $failed=(int)($sd['failed']??0);
        $det='';
        if ($failed>0 && !empty($sd['results']) && is_array($sd['results'])) {
            $names=[]; foreach ($sd['results'] as $t) { if (($t['status']??'')!=='pass') { $names[]=$t['name'] ?? $t['title'] ?? '?'; } }
            $det = 'fehlgeschlagen: '.monTrunc(implode(', ', $names), 240);
        }
        $add(filemtime($sf), $failed>0?'crit':'ok', 'bi-clipboard-check',
            'Smoke-Test: '.(int)($sd['passed']??0).'/'.(int)($sd['total_tests']??0).' grün', $det);
    }
    usort($events, fn($a,$b)=>$b['ts']<=>$a['ts']);
    return array_slice($events, 0, 18);
}

function collectHealth(): array
{
    $cfg = monConfig();
    $db = null;
    try { $db = getDb(); } catch (Throwable $e) { $db = null; }
    if ($db === null) {
        return ['ts'=>time(),'overall'=>'crit',
                'tiles'=>['db'=>['status'=>'crit','label'=>'Datenbank','metrics'=>[],'detail'=>'nicht erreichbar']],
                'feed'=>[],'trends'=>['labels'=>[],'bc'=>[],'mailer'=>[],'frb'=>[]]];
    }
    $tiles = [
        'db'         => monDb($db),
        'bc'         => monBcSync($db, $cfg),
        'mailer'     => monMailer($db, $cfg),
        'frb'        => monFrb($db, $cfg),
        'wallet'     => monWallet($db, $cfg),
        'newsletter' => monNewsletter($db, $cfg),
        'ssl'        => monSsl($cfg),
        'smoke'      => monSmoke($cfg),
        'system'     => monSystem($cfg),
        'login'      => monLogin($cfg),
        'uid'        => monUid($db),
    ];
    $overall = monWorst(...array_map(fn($t)=>$t['status'], $tiles));
    return ['ts'=>time(),'overall'=>$overall,'tiles'=>$tiles,'feed'=>monFeed($db),'trends'=>monTrends($db)];
}

// ── Alarm ────────────────────────────────────────────────────────────────────
/** Versendet eine Alarm-Nachricht über die konfigurierten Kanäle und gibt das Ergebnis zurück. */
function monSendAlert(array $cfg, string $subject, string $text): array
{
    $res = ['email' => null, 'email_errors' => [], 'webhook' => null, 'webhook_http' => null];

    if (!empty($cfg['alert_webhook'])) {
        try {
            $payload = json_encode(['text' => "*{$subject}*\n" . $text]);
            $ctx = stream_context_create(['http' => ['method'=>'POST','header'=>"Content-Type: application/json\r\n",
                'content'=>$payload,'timeout'=>8,'ignore_errors'=>true]]);
            $r = @file_get_contents($cfg['alert_webhook'], false, $ctx);
            foreach ((array)($http_response_header ?? []) as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $mm)) { $res['webhook_http'] = (int)$mm[1]; }
            }
            $res['webhook'] = ($r !== false && ($res['webhook_http'] === null || $res['webhook_http'] < 400));
        } catch (Throwable $e) { $res['webhook'] = false; $res['email_errors'][] = 'Webhook: ' . $e->getMessage(); }
    }

    if (!empty($cfg['alert_email'])) {
        try {
            $html = '<h3>' . htmlspecialchars($subject) . '</h3><pre style="font:13px monospace">' . htmlspecialchars($text) . '</pre>';
            $mailer = new SmtpMailer();
            $res['email'] = $mailer->send($cfg['alert_email'], $subject, $html, $text);
            $res['email_errors'] = $mailer->getErrors();
        } catch (Throwable $e) { $res['email'] = false; $res['email_errors'][] = $e->getMessage(); }
    }

    if ($res['email'] === false || $res['webhook'] === false) {
        error_log('[monitor] Alarm-Versand fehlgeschlagen: ' . json_encode($res));
    }
    return $res;
}

/**
 * Wertet den Health-Snapshot aus und alarmiert bei Übergang auf/über der konfigurierten
 * Stufe (warn|crit). State + Cooldown in MON_STATE_FILE. Gibt eine Zusammenfassung zurück.
 */
function monMaybeAlert(array $health): array
{
    $cfg = monConfig();
    if (empty($cfg['alert_enabled'])) { return ['sent' => false, 'reason' => 'disabled']; }
    if (empty($cfg['alert_email']) && empty($cfg['alert_webhook'])) { return ['sent' => false, 'reason' => 'no_channel']; }

    $rank = ['ok'=>0,'unknown'=>1,'warn'=>2,'crit'=>3];
    $threshold = (($cfg['alert_level'] ?? 'warn') === 'crit') ? 3 : 2;
    $cooldown = max(1, (int)$cfg['alert_cooldown_min']) * 60;
    $now = time();

    $fh = @fopen(MON_STATE_FILE, 'c+');
    if (!$fh) { return ['sent' => false, 'reason' => 'state_unwritable']; }
    if (!flock($fh, LOCK_EX)) { fclose($fh); return ['sent' => false, 'reason' => 'locked']; }
    $raw = stream_get_contents($fh);
    $state = json_decode($raw ?: '[]', true);
    if (!is_array($state)) { $state = []; }
    $tiles = $state['tiles'] ?? [];

    $alerts = [];
    foreach ($health['tiles'] as $key => $t) {
        $cur = $t['status'];
        $prev = $tiles[$key]['status'] ?? 'ok';
        $lastAlert = (int)($tiles[$key]['last_alert'] ?? 0);
        $curR = $rank[$cur] ?? 0; $prevR = $rank[$prev] ?? 0;

        if ($curR >= $threshold) {
            if ($prevR < $threshold || ($now - $lastAlert) >= $cooldown) {
                $alerts[] = ['sev'=>$cur, 'label'=>$t['label'], 'detail'=>$t['detail'] ?? ''];
                $tiles[$key]['last_alert'] = $now;
            }
        } elseif (!empty($cfg['alert_on_recovery']) && $prevR >= $threshold) {
            $alerts[] = ['sev'=>'ok', 'label'=>$t['label'], 'detail'=>$t['detail'] ?? ''];
        }
        $tiles[$key]['status'] = $cur;
    }
    $state['tiles'] = $tiles; $state['overall'] = $health['overall'];
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($state, JSON_UNESCAPED_UNICODE));
    fflush($fh); flock($fh, LOCK_UN); fclose($fh);

    if (!$alerts) { return ['sent' => false, 'reason' => 'no_change']; }

    $bad = array_values(array_filter($alerts, fn($a)=>$a['sev']!=='ok'));
    $rec = array_values(array_filter($alerts, fn($a)=>$a['sev']==='ok'));
    $subject = $bad ? ('⚠ DHS Monitoring: ' . count($bad) . ' Problem(e)') : '🟢 DHS Monitoring: erholt';
    $lines = [];
    foreach ($bad as $a) { $lines[] = ($a['sev']==='crit'?'🔴':'🟠') . ' ' . $a['label'] . ' — ' . $a['detail']; }
    foreach ($rec as $a) { $lines[] = '🟢 ' . $a['label'] . ' wieder ok — ' . $a['detail']; }
    $text = implode("\n", $lines);

    $send = monSendAlert($cfg, $subject, $text);
    return ['sent' => true, 'count' => count($alerts), 'result' => $send, 'subject' => $subject];
}

// ── Chronologie je Überwachungs-Element ──────────────────────────────────────
const MON_HISTORY_STATE     = __DIR__ . '/data/monitor_history_state.json';
const MON_HISTORY_INTERVAL  = 300;   // auch ohne Statuswechsel höchstens alle 5 min eine Zeile/Tile
const MON_HISTORY_RETENTION = 60;    // Tage

function monEnsureHistory(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS monitor_history (
            id      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            ts      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            tile    VARCHAR(40) NOT NULL,
            status  VARCHAR(20) NOT NULL,
            changed TINYINT NOT NULL DEFAULT 0,
            detail  VARCHAR(255) NULL,
            metrics LONGTEXT NULL,
            INDEX idx_mh_tile_ts (tile, ts),
            INDEX idx_mh_ts (ts)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {}
}

/** Schreibt je Tile eine History-Zeile bei Statuswechsel bzw. spätestens alle MON_HISTORY_INTERVAL s. */
function monRecordHistory(array $health): void
{
    try { $db = getDb(); } catch (Throwable $e) { return; }
    monEnsureHistory($db);

    $now = time();
    $fh = @fopen(MON_HISTORY_STATE, 'c+');
    if (!$fh) { return; }
    if (!flock($fh, LOCK_EX)) { fclose($fh); return; }
    $state = json_decode(stream_get_contents($fh) ?: '[]', true);
    if (!is_array($state)) { $state = []; }

    $toWrite = [];
    foreach ($health['tiles'] as $key => $t) {
        $prev   = $state[$key]['status'] ?? null;
        $lastTs = (int)($state[$key]['ts'] ?? 0);
        $changed = ($prev !== null && $prev !== $t['status']) ? 1 : 0;
        if ($prev === null || $changed || ($now - $lastTs) >= MON_HISTORY_INTERVAL) {
            $toWrite[] = [$key, $t['status'], $changed, (string)($t['detail'] ?? ''), $t['metrics'] ?? []];
            $state[$key] = ['status' => $t['status'], 'ts' => $now];
        }
    }
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($state, JSON_UNESCAPED_UNICODE));
    fflush($fh); flock($fh, LOCK_UN); fclose($fh);

    if (!$toWrite) { return; }
    try {
        $st = $db->prepare("INSERT INTO monitor_history (tile, status, changed, detail, metrics) VALUES (?,?,?,?,?)");
        foreach ($toWrite as $r) {
            $st->execute([$r[0], $r[1], $r[2], mb_substr($r[3], 0, 255), json_encode($r[4], JSON_UNESCAPED_UNICODE)]);
        }
    } catch (Throwable $e) {}

    if (mt_rand(1, 300) === 1) { // gelegentlich aufräumen
        try { $db->exec("DELETE FROM monitor_history WHERE ts < (NOW() - INTERVAL " . MON_HISTORY_RETENTION . " DAY)"); } catch (Throwable $e) {}
    }
}

// ── Management-Tagesreport ───────────────────────────────────────────────────
function monTileValue(string $key, array $t): string
{
    $m = $t['metrics'] ?? [];
    switch ($key) {
        case 'db':         return (string)($m['schema'] ?? 'n/a');
        case 'bc':         return ($m['entities_ok'] ?? 0) . '/' . ($m['entities_total'] ?? count(BC_AVAIL_ENTITIES)) . ' Entities';
        case 'mailer':     return (($m['today'] ?? 0)) . ' Mails (' . ($m['errors_today'] ?? 0) . ' Fehler)';
        case 'frb':        return (($m['today'] ?? 0)) . ' Spenden heute';
        case 'wallet':     return (($m['devices'] ?? '—')) . ' Geräte';
        case 'newsletter': return '+' . ($m['signup_30'] ?? 0) . ' / -' . ($m['cancel_30'] ?? 0) . ' (30T)';
        case 'ssl':        return isset($m['min_days']) && $m['min_days'] !== null ? $m['min_days'] . ' Tage' : '—';
        case 'smoke':      return ($m['passed'] ?? 0) . '/' . ($m['total'] ?? 0) . ' grün';
        case 'system':     return isset($m['load1']) && $m['load1'] !== null ? 'Load ' . $m['load1'] : '—';
        case 'login':      return ($m['failed_24h'] ?? '—') . ' Fehlversuche (24h)';
        case 'uid':        return (($m['dup_rows'] ?? 0)) . ' Dubl. · ' . (($m['missing'] ?? 0)) . ' ohne UID';
    }
    return '';
}

function monReportIncidents(PDO $db, int $hours = 24): array
{
    try {
        return $db->query("SELECT ts, tile, status, detail FROM monitor_history
                           WHERE changed = 1 AND ts >= (NOW() - INTERVAL {$hours} HOUR)
                           ORDER BY ts ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
}

/** Baut Betreff + HTML + Plaintext des Tagesreports. */
function monRenderReport(array $health, array $incidents): array
{
    $order = ['db','bc','mailer','frb','wallet','newsletter','ssl','smoke','system','login','uid'];
    $col   = ['ok'=>'#16a34a','warn'=>'#d97706','crit'=>'#dc2626','unknown'=>'#64748b'];
    $tiles = $health['tiles'];
    $overall = $health['overall'];

    $crit = $warn = [];
    foreach ($order as $k) {
        if (!isset($tiles[$k])) { continue; }
        if ($tiles[$k]['status'] === 'crit') { $crit[] = $tiles[$k]['label']; }
        elseif ($tiles[$k]['status'] === 'warn') { $warn[] = $tiles[$k]['label']; }
    }
    $emoji    = $overall === 'crit' ? '🔴' : ($overall === 'warn' ? '🟠' : '🟢');
    $headline = $crit ? (count($crit) . ' kritisch' . ($warn ? ' · ' . count($warn) . ' Warnung(en)' : ''))
              : ($warn ? (count($warn) . ' Warnung(en)') : 'Alle Systeme OK');
    $subject  = "{$emoji} DHS Monitoring – Tagesreport " . date('d.m.Y') . ": {$headline}";

    $h = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

    $rowsHtml = '';
    foreach ($order as $k) {
        $t = $tiles[$k] ?? null; if (!$t) { continue; }
        $c = $col[$t['status']] ?? '#64748b';
        $rowsHtml .= '<tr>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #eee"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' . $c . '"></span></td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #eee;font-weight:bold">' . $h($t['label']) . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #eee;color:' . $c . ';font-weight:bold;text-transform:uppercase">' . $h($t['status']) . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #eee">' . $h(monTileValue($k, $t)) . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #eee;color:#475569;font-size:13px">' . $h($t['detail'] ?? '') . '</td>'
            . '</tr>';
    }

    if ($incidents) {
        $incHtml = '<table style="width:100%;border-collapse:collapse;font-size:13px"><tbody>';
        foreach ($incidents as $i) {
            $c = $col[$i['status']] ?? '#64748b';
            $lbl = $tiles[$i['tile']]['label'] ?? $i['tile'];
            $incHtml .= '<tr>'
                . '<td style="padding:4px 8px;border-bottom:1px solid #f1f5f9;white-space:nowrap;color:#64748b">' . $h(date('d.m. H:i', strtotime($i['ts']))) . '</td>'
                . '<td style="padding:4px 8px;border-bottom:1px solid #f1f5f9;font-weight:bold">' . $h($lbl) . '</td>'
                . '<td style="padding:4px 8px;border-bottom:1px solid #f1f5f9;color:' . $c . ';font-weight:bold;text-transform:uppercase">→ ' . $h($i['status']) . '</td>'
                . '<td style="padding:4px 8px;border-bottom:1px solid #f1f5f9;color:#475569">' . $h($i['detail'] ?? '') . '</td>'
                . '</tr>';
        }
        $incHtml .= '</tbody></table>';
    } else {
        $incHtml = '<div style="color:#16a34a">Keine Statuswechsel in den letzten 24 Stunden.</div>';
    }

    $bc = $tiles['bc']['metrics'] ?? []; $ma = $tiles['mailer']['metrics'] ?? []; $fr = $tiles['frb']['metrics'] ?? [];
    $sy = $tiles['system']['metrics'] ?? []; $ssl = $tiles['ssl']['metrics'] ?? []; $lg = $tiles['login']['metrics'] ?? [];
    $kpi = [
        ['BC übertragen heute',     ($bc['sent_today'] ?? 0)],
        ['BC Fehler heute',         ($bc['errors_today'] ?? 0) . ' (' . ($bc['err_rate'] ?? 0) . ' %)'],
        ['BC offene Kandidaten',    ($bc['backlog'] ?? '—')],
        ['Mails heute / Fehler',    ($ma['today'] ?? 0) . ' / ' . ($ma['errors_today'] ?? 0)],
        ['FRB Spenden (24h)',       ($fr['h24'] ?? 0)],
        ['Login-Fehlversuche (24h)',($lg['failed_24h'] ?? '—')],
        ['RAM / Disk',              ($sy['mem_pct'] ?? '—') . ' % / ' . ($sy['disk_pct'] ?? '—') . ' %'],
        ['SSL min. Restlaufzeit',   ($ssl['min_days'] ?? '—') . ' Tage'],
    ];
    $kpiHtml = '';
    foreach ($kpi as $r) {
        $kpiHtml .= '<tr><td style="padding:4px 10px;color:#64748b">' . $h($r[0]) . '</td><td style="padding:4px 10px;font-weight:bold">' . $h((string)$r[1]) . '</td></tr>';
    }

    $bannerBg  = $overall === 'crit' ? '#fee2e2' : ($overall === 'warn' ? '#fef3c7' : '#dcfce7');
    $bannerCol = $col[$overall] ?? '#16a34a';

    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:720px;margin:0 auto;color:#0f172a">'
        . '<h2 style="margin:0 0 4px">DHS Monitoring – Tagesreport</h2>'
        . '<div style="color:#64748b;font-size:13px">Stand: ' . $h(date('d.m.Y H:i')) . ' · Zeitraum: letzte 24 Stunden</div>'
        . '<div style="margin:14px 0;padding:12px 16px;border-radius:8px;background:' . $bannerBg . ';color:' . $bannerCol . ';font-weight:bold;font-size:16px">' . $emoji . ' Gesamtstatus: ' . $h($headline) . '</div>'
        . ($crit ? '<div style="color:#dc2626;font-size:13px;margin-bottom:6px"><b>Kritisch:</b> ' . $h(implode(', ', $crit)) . '</div>' : '')
        . ($warn ? '<div style="color:#d97706;font-size:13px;margin-bottom:6px"><b>Warnung:</b> ' . $h(implode(', ', $warn)) . '</div>' : '')
        . '<h3 style="margin:18px 0 6px">Subsysteme</h3>'
        . '<table style="width:100%;border-collapse:collapse;font-size:14px"><tbody>' . $rowsHtml . '</tbody></table>'
        . '<h3 style="margin:18px 0 6px">Statuswechsel (letzte 24 h)</h3>' . $incHtml
        . '<h3 style="margin:18px 0 6px">Kennzahlen</h3>'
        . '<table style="border-collapse:collapse;font-size:14px"><tbody>' . $kpiHtml . '</tbody></table>'
        . '<div style="margin-top:18px;color:#94a3b8;font-size:12px">Automatischer Tagesreport · <a href="http://app01-live/reporter_stage/monitor.php">Live-Dashboard öffnen</a></div>'
        . '</div>';

    $text = "DHS Monitoring – Tagesreport " . date('d.m.Y H:i') . "\nGesamtstatus: {$headline}\n\nSubsysteme:\n";
    foreach ($order as $k) {
        $t = $tiles[$k] ?? null; if (!$t) { continue; }
        $text .= sprintf("  [%-7s] %-14s %s — %s\n", strtoupper($t['status']), $t['label'], monTileValue($k, $t), $t['detail'] ?? '');
    }
    $text .= "\nStatuswechsel (24h):\n";
    if ($incidents) {
        foreach ($incidents as $i) {
            $lbl = $tiles[$i['tile']]['label'] ?? $i['tile'];
            $text .= sprintf("  %s  %-14s -> %-5s %s\n", date('d.m. H:i', strtotime($i['ts'])), $lbl, strtoupper($i['status']), $i['detail'] ?? '');
        }
    } else { $text .= "  keine\n"; }

    return ['subject' => $subject, 'html' => $html, 'text' => $text];
}

function monSendReport(?string $toOverride = null): array
{
    $cfg = monConfig();
    $to = $toOverride !== null && $toOverride !== '' ? $toOverride : trim((string)($cfg['report_email'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Keine gültige Report-E-Mail konfiguriert.'];
    }
    $health = collectHealth();
    $incidents = [];
    try { $incidents = monReportIncidents(getDb(), 24); } catch (Throwable $e) {}
    $r = monRenderReport($health, $incidents);
    try {
        $mailer = new SmtpMailer();
        $ok = $mailer->send($to, $r['subject'], $r['html'], $r['text']);
        return ['ok' => $ok, 'to' => $to, 'subject' => $r['subject'], 'errors' => $mailer->getErrors()];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// ── Action-Routing ───────────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';

if ($action === 'save_config') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { http_response_code(403); echo json_encode(['ok'=>false,'error'=>'CSRF']); exit; }
    $ok = monSaveConfig($_POST);
    echo json_encode(['ok'=>$ok, 'config'=>$ok ? json_decode((string)@file_get_contents(MON_CONFIG_FILE), true) : null], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'smoketest') {   // read-only Smoketest über alle angebundenen Systeme
    session_write_close();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode(smokeRunAll(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)
        ?: '{"overall":"crit","checks":[],"summary":{},"error":"encode"}';
    exit;
}

if ($action === 'health') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode(collectHealth(), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'config') {           // aktuelle Schwellwerte (für das Detail-Panel)
    session_write_close();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode(monConfig(), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'health_proxy') {     // manueller Health-Check (Admin-only, Token bleibt serverseitig)
    session_write_close();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $cfg  = monConfig();
    $mode = (($_GET['mode'] ?? 'health') === 'diag') ? 'diag' : 'health';

    // Ziel-URL: konfiguriert oder gleiche Domain /health.php
    $base = trim((string)($cfg['health_url'] ?? ''));
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base   = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/health.php';
    }
    $sep = (strpos($base, '?') === false) ? '?' : '&';
    $url = $base . $sep . 'key=' . rawurlencode((string)($cfg['health_token'] ?? '')) . ($mode === 'diag' ? '&diag=1' : '');

    $t0  = microtime(true);
    $ctx = stream_context_create([
        'http' => ['method' => 'GET', 'timeout' => 15, 'ignore_errors' => true,
                   'header' => "Accept: application/json\r\nUser-Agent: DHS-Monitor HealthCheck\r\n"],
        'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $ms   = round((microtime(true) - $t0) * 1000);
    $status = null;
    foreach ((array)($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $mm)) { $status = (int)$mm[1]; }
    }
    $data = ($body !== false && $body !== '') ? json_decode($body, true) : null;
    echo json_encode([
        'ok'     => $body !== false && $status !== null && $status < 400,
        'http'   => $status,
        'ms'     => $ms,
        'mode'   => $mode,
        // URL mit maskiertem Token zur Anzeige (Token NICHT an den Browser geben)
        'target' => preg_replace('/key=[^&]*/', 'key=***', $url),
        'data'   => is_array($data) ? $data : null,
        'raw'    => is_array($data) ? null : substr((string)$body, 0, 4000),
        'error'  => $body === false ? 'Endpunkt nicht erreichbar (Timeout/DNS/TLS?)' : null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'login_attempts') {   // tatsächliche Login-Versuche mit Daten (für das Login-Detail)
    session_write_close();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $hours = max(1, min(168, (int)($_GET['hours'] ?? 48)));
    echo json_encode(['rows' => monLoginAttempts($hours, 300)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'mailer_errors') {    // fehlgeschlagene Mails mit decodierter Ursache (für das Mailer-Detail)
    session_write_close();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
    $rows = [];
    try { $rows = monMailerErrors(getDb(), $limit); } catch (Throwable $e) {}
    echo json_encode(['rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'check') {           // für Cron: prüfen + ggf. alarmieren + UID-Auto-Fix
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    // UID-Auto-Vergabe (Dubletten + fehlende) VOR dem Health-Snapshot, damit die Kachel
    // den Erfolg sofort zeigt.
    $uidFix = ['dup_rows'=>0, 'missing'=>0, 'reassigned'=>0, 'executed'=>false, 'error'=>null];
    try {
        $db = getDb();
        $r  = monUidAutofillRun($db);
        $uidFix = ['dup_rows'=>$r['dup_rows'], 'missing'=>$r['missing'], 'reassigned'=>$r['reassigned'],
                   'executed'=>$r['executed'], 'error'=>$r['error']];
    } catch (Throwable $e) { $uidFix['error'] = $e->getMessage(); }

    $h = collectHealth();
    try { monRecordHistory($h); } catch (Throwable $e) {}
    $alert = monMaybeAlert($h);
    echo json_encode(['overall'=>$h['overall'], 'ts'=>$h['ts'], 'alert'=>$alert, 'uid_fix'=>$uidFix], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'report') {           // Tagesreport senden (Mitternachts-Cron via Token oder Admin)
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    // Empfänger-Override nur für eingeloggte Admins (Test); der Cron nutzt die Config.
    $to = null;
    if (!$monTokenOk) {
        $cand = trim((string)($_GET['to'] ?? ''));
        if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_EMAIL)) { $to = $cand; }
    }
    echo json_encode(monSendReport($to), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'history') {          // Chronologie eines Elements (für das Detail-Panel)
    session_write_close();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $tile  = preg_replace('/[^a-z_]/', '', (string)($_GET['tile'] ?? ''));
    $hours = max(1, min(2160, (int)($_GET['hours'] ?? 72)));
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 150)));
    $out = ['tile' => $tile, 'rows' => []];
    // Primär-Messwert je Tile (für die Werte-Grafik im Verlauf)
    $primary = ['bc'=>'entities_ok','mailer'=>'errors_today','frb'=>'today','db'=>'biggest_mb',
                'wallet'=>'devices','newsletter'=>'signup_30','ssl'=>'min_days',
                'smoke'=>'failed','system'=>'disk_pct','login'=>'failed_24h','uid'=>'missing'];
    $plabel  = ['bc'=>'Erreichbare BC-Entities','mailer'=>'Fehler heute','frb'=>'Spenden heute','db'=>'Größte Tabelle (MB)',
                'wallet'=>'Geräte','newsletter'=>'Anmeldungen 30T','ssl'=>'SSL Restlaufzeit (Tage)',
                'smoke'=>'Fehlgeschlagen','system'=>'Disk %','login'=>'Login-Fehlversuche','uid'=>'Datensätze ohne UID'];
    $pkey = $primary[$tile] ?? null;
    $out['primary'] = $pkey;
    $out['primary_label'] = $plabel[$tile] ?? 'Wert';
    if ($tile !== '') {
        try {
            $db = getDb();
            $st = $db->query("SELECT ts, status, changed, detail, metrics FROM monitor_history
                              WHERE tile = " . $db->quote($tile) . "
                                AND ts >= (NOW() - INTERVAL {$hours} HOUR)
                              ORDER BY id DESC LIMIT {$limit}");
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $val = null;
                if ($pkey !== null && !empty($r['metrics'])) {
                    $mm = json_decode($r['metrics'], true);
                    if (is_array($mm) && isset($mm[$pkey]) && is_numeric($mm[$pkey])) { $val = $mm[$pkey] + 0; }
                }
                $r['val'] = $val;
                unset($r['metrics']);
            }
            unset($r);
            $out['rows'] = $rows;
        } catch (Throwable $e) { $out['error'] = $e->getMessage(); }
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'test_alert') {      // Test der Alarm-Zustellung (Admin)
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { http_response_code(403); echo json_encode(['ok'=>false,'error'=>'CSRF']); exit; }
    $cfg = monConfig();
    // Aktuelle Formularwerte zulassen, damit man vor dem Speichern testen kann
    if (isset($_POST['alert_email']))   { $cfg['alert_email']   = trim((string)$_POST['alert_email']); }
    if (isset($_POST['alert_webhook'])) { $cfg['alert_webhook'] = trim((string)$_POST['alert_webhook']); }
    if (empty($cfg['alert_email']) && empty($cfg['alert_webhook'])) {
        echo json_encode(['ok'=>false,'error'=>'Kein Kanal konfiguriert (E-Mail oder Webhook angeben).']); exit;
    }
    $res = monSendAlert($cfg, '🔔 DHS Monitoring: Testalarm', 'Test der Alarm-Zustellung um ' . date('Y-m-d H:i:s') . '.');
    echo json_encode(['ok'=>true, 'result'=>$res], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'ack') {              // Fehlerspeicher zurücksetzen (Wasserzeichen)
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { http_response_code(403); echo json_encode(['ok'=>false,'error'=>'CSRF']); exit; }
    $tile = preg_replace('/[^a-z_]/', '', (string)($_POST['tile'] ?? ''));
    if (!in_array($tile, ['mailer','bc'], true)) {
        echo json_encode(['ok'=>false,'error'=>'Für dieses Element nicht zurücksetzbar.']); exit;
    }
    $ok = monSetAck($tile);
    echo json_encode(['ok'=>$ok, 'tile'=>$tile, 'ts'=>time()], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'stream') {
    session_write_close();
    @set_time_limit(0); ignore_user_abort(false);
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: text/event-stream; charset=utf-8'); header('Cache-Control: no-cache'); header('X-Accel-Buffering: no');
    $cfg = monConfig();
    $interval = max(3, (int)$cfg['stream_interval']);
    $start = time();
    do {
        $h = collectHealth();
        try { monRecordHistory($h); } catch (Throwable $e) {} // Chronologie persistieren (throttled)
        try { monMaybeAlert($h); } catch (Throwable $e) {}     // Alarm auch ohne Cron (Cooldown verhindert Spam)
        echo "event: health\ndata: " . json_encode($h, JSON_UNESCAPED_UNICODE) . "\n\n";
        @ob_flush(); flush();
        if (connection_aborted()) { break; }
        for ($i=0; $i<$interval; $i++) { sleep(1); if (connection_aborted()) { break 2; } }
    } while (time() - $start < 300);
    exit;
}

// ── Seite ────────────────────────────────────────────────────────────────────
$cfg  = monConfig();
$csrf = csrfToken();
require_once __DIR__ . '/layout.php';
layoutStart('Monitoring', 'monitor', 'mitglieder');

// Felder für das Einstellungen-Formular (Label, Key, Einheit)
$thr = [
    ['BC-Cron warn (s)','cron_warn_s'], ['BC-Cron crit (s)','cron_crit_s'],
    ['Fehlerquote warn (%)','errrate_warn'], ['Fehlerquote crit (%)','errrate_crit'],
    ['SSL warn (Tage)','ssl_warn_d'], ['SSL crit (Tage)','ssl_crit_d'],
    ['Disk warn (%)','disk_warn'], ['Disk crit (%)','disk_crit'],
    ['RAM warn (%)','mem_warn'], ['RAM crit (%)','mem_crit'],
    ['Smoke veraltet (h)','smoke_stale_h'],
    ['error.log warn','logerr_warn'], ['error.log crit','logerr_crit'],
    ['Logins warn/24h','login_warn'], ['Logins crit/24h','login_crit'],
    ['FRB Warnung (h)','frb_warn_h'], ['Wallet Warnung (h, 0=aus)','wallet_warn_h'],
    ['Newsletter veraltet (Tage, 0=aus)','nl_stale_d'], ['Stream-Intervall (s)','stream_interval'],
];
?>
<style>
.mon-wrap{color:#0f172a}
.mon-alert{display:none;margin-bottom:1rem}
.mon-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:1rem}
.mon-tile{background:#0f172a;color:#e2e8f0;border-radius:12px;padding:14px 16px;cursor:pointer;transition:transform .1s,box-shadow .1s}
.mon-tile:hover{transform:translateY(-2px);box-shadow:0 6px 18px #0f172a55}
.mon-dt h6{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:#64748b;font-weight:700;margin:.9rem 0 .35rem}
.mon-dt table{width:100%;font-size:.84rem}.mon-dt td{padding:3px 6px;border-bottom:1px solid #f1f5f9}
.mon-dt td:first-child{color:#64748b;white-space:nowrap;width:45%}
.mon-dt code{font-size:.78rem}
.mon-strip{display:flex;gap:1px;height:18px;border-radius:4px;overflow:hidden;background:#f1f5f9}
.mon-strip>span{flex:1 1 auto;min-width:1px}
.mon-dt canvas{max-height:150px}
.mon-tile .lbl{font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;font-weight:700}
.mon-tile .dot{width:12px;height:12px;border-radius:50%;display:inline-block;margin-right:6px;vertical-align:middle}
.mon-tile .val{font-size:1.3rem;font-weight:800;margin-top:6px;line-height:1.15}
.mon-tile .det{font-size:.71rem;color:#94a3b8;margin-top:4px;min-height:1.1em}
.dot-ok{background:#22c55e;box-shadow:0 0 8px #22c55e88}.dot-warn{background:#f59e0b;box-shadow:0 0 8px #f59e0b88}
.dot-crit{background:#ef4444;box-shadow:0 0 10px #ef4444aa;animation:monpulse 1s infinite}.dot-unknown{background:#64748b}
@keyframes monpulse{0%,100%{opacity:1}50%{opacity:.4}}
.mon-tile.s-crit{outline:2px solid #ef4444}.mon-tile.s-warn{outline:1px solid #f59e0b}
.mon-kpi{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:10px 14px}
.mon-kpi .lbl{font-size:.68rem;text-transform:uppercase;letter-spacing:.04em;color:#64748b;font-weight:700}
.mon-kpi .val{font-size:1.3rem;font-weight:800;line-height:1.1;margin-top:2px}
.mon-kpi canvas{margin-top:6px;max-height:38px}
.mon-grid2{display:grid;grid-template-columns:1.3fr 1fr;gap:14px}@media(max-width:900px){.mon-grid2{grid-template-columns:1fr}}
.mon-card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:14px 16px}
.mon-card h6{font-size:.8rem;text-transform:uppercase;letter-spacing:.03em;color:#64748b;font-weight:700;margin-bottom:.75rem}
.mon-feed{list-style:none;margin:0;padding:0;max-height:460px;overflow:auto}
.mon-feed li{padding:6px 2px;border-bottom:1px solid #f1f5f9;font-size:.84rem}
.mon-feed .hl{display:flex;gap:10px;align-items:baseline}
.mon-feed .t{color:#94a3b8;font-variant-numeric:tabular-nums;font-size:.74rem;white-space:nowrap}
.mon-feed .ev-ok i{color:#22c55e}.mon-feed .ev-warn i{color:#f59e0b}.mon-feed .ev-crit i{color:#ef4444}
.mon-feed .det{margin:2px 0 0 28px;font-size:.74rem;color:#b91c1c;font-family:ui-monospace,monospace;white-space:pre-wrap;word-break:break-word}
.mon-conn{font-size:.72rem;color:#64748b}
.sys-bar{height:6px;border-radius:4px;background:#e5e7eb;overflow:hidden;margin-top:6px}.sys-bar>span{display:block;height:100%}
</style>

<div class="mon-wrap">
  <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h5 class="mb-0"><i class="bi bi-activity me-2"></i>Monitoring</h5>
    <div class="d-flex align-items-center gap-3">
      <span class="mon-conn"><span class="dot dot-unknown" id="mon-conn-dot" style="width:9px;height:9px"></span> <span id="mon-conn-txt">verbinde…</span> · Stand <span id="mon-updated">—</span></span>
      <button class="btn btn-sm btn-outline-primary" id="monHealthBtn"><i class="bi bi-heart-pulse me-1"></i>Health-Check</button>
      <button class="btn btn-sm btn-outline-success" id="monSmokeBtn"><i class="bi bi-broadcast-pin me-1"></i>Smoketest</button>
      <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#monCfg"><i class="bi bi-gear me-1"></i>Einstellungen</button>
    </div>
  </div>

  <div class="alert mon-alert" id="mon-alert"><i class="bi bi-exclamation-triangle-fill me-2"></i><span id="mon-alert-txt"></span></div>

  <div class="mon-row" id="mon-tiles"></div>
  <div class="mon-row" id="mon-kpis"></div>

  <div class="mon-grid2">
    <div class="mon-card"><h6>Letzte Veränderungen</h6><ul class="mon-feed" id="mon-feed"><li class="text-muted">lade…</li></ul></div>
    <div class="mon-card"><h6>System &amp; Heartbeats</h6><div id="mon-system" class="small text-muted">lade…</div></div>
  </div>
</div>

<!-- Einstellungen -->
<div class="modal fade" id="monCfg" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header py-2"><h5 class="modal-title" style="font-size:1rem"><i class="bi bi-gear me-2"></i>Monitoring-Einstellungen</h5>
      <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
      <form id="monCfgForm">
        <div class="fw-semibold mb-2">Schwellwerte</div>
        <div class="row g-2">
          <?php foreach ($thr as [$lbl,$key]): ?>
          <div class="col-6 col-md-4">
            <label class="form-label small mb-0"><?= e($lbl) ?></label>
            <input type="number" step="any" class="form-control form-control-sm" name="<?= e($key) ?>" value="<?= e((string)$cfg[$key]) ?>">
          </div>
          <?php endforeach; ?>
        </div>
        <hr>
        <div class="fw-semibold mb-2">Alarm</div>
        <div class="form-check form-switch mb-2">
          <input class="form-check-input" type="checkbox" id="alert_enabled" name="alert_enabled" <?= !empty($cfg['alert_enabled'])?'checked':'' ?>>
          <label class="form-check-label small" for="alert_enabled">Alarme aktiv (bei kritischem Status)</label>
        </div>
        <div class="row g-2">
          <div class="col-md-6"><label class="form-label small mb-0">Alarm-E-Mail</label>
            <input type="email" class="form-control form-control-sm" name="alert_email" value="<?= e($cfg['alert_email']) ?>" placeholder="ops@…"></div>
          <div class="col-md-6"><label class="form-label small mb-0">Webhook-URL (Slack/MS Teams)</label>
            <input type="url" class="form-control form-control-sm" name="alert_webhook" value="<?= e($cfg['alert_webhook']) ?>" placeholder="https://hooks…"></div>
          <div class="col-6 col-md-3"><label class="form-label small mb-0">Alarm ab Stufe</label>
            <select class="form-select form-select-sm" name="alert_level">
              <option value="warn" <?= ($cfg['alert_level']??'warn')==='warn'?'selected':'' ?>>Warnung (gelb)</option>
              <option value="crit" <?= ($cfg['alert_level']??'warn')==='crit'?'selected':'' ?>>Kritisch (rot)</option>
            </select></div>
          <div class="col-6 col-md-3"><label class="form-label small mb-0">Cooldown (min)</label>
            <input type="number" class="form-control form-control-sm" name="alert_cooldown_min" value="<?= e((string)$cfg['alert_cooldown_min']) ?>"></div>
          <div class="col-6 col-md-4 d-flex align-items-end"><div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" id="alert_on_recovery" name="alert_on_recovery" <?= !empty($cfg['alert_on_recovery'])?'checked':'' ?>>
            <label class="form-check-label small" for="alert_on_recovery">auch bei Erholung melden</label></div></div>
          <div class="col-12"><label class="form-label small mb-0">Cron-Token <span class="text-muted">(für <code>?action=check</code> ohne Login; leer = deaktiviert)</span></label>
            <div class="input-group input-group-sm">
              <input type="text" class="form-control form-control-sm" name="alert_token" id="alert_token" value="<?= e($cfg['alert_token']) ?>" placeholder="leer = Cron-Zugang aus">
              <button type="button" class="btn btn-outline-secondary" id="monGenToken">Neu generieren</button>
            </div></div>
        </div>
        <div class="small text-muted mt-2">Cron für 24/7-Alarme (Token nach dem Speichern gültig):
          <pre class="mt-1 mb-0 p-2 rounded" style="background:#f5f6f7;font-size:.72rem;white-space:pre-wrap;word-break:break-all"><span id="monCronUrl">—</span></pre></div>

        <hr>
        <div class="fw-semibold mb-2">Tagesreport (Mitternacht)</div>
        <div class="row g-2">
          <div class="col-md-8"><label class="form-label small mb-0">Report-E-Mail</label>
            <input type="email" class="form-control form-control-sm" name="report_email" id="report_email" value="<?= e($cfg['report_email']) ?>"></div>
          <div class="col-md-4 d-flex align-items-end">
            <button type="button" class="btn btn-sm btn-outline-info w-100" id="monReportSend"><i class="bi bi-envelope-paper me-1"></i>Report jetzt senden</button></div>
        </div>
        <div class="small text-muted mt-2">Mitternachts-Cron (Token nach dem Speichern gültig):
          <pre class="mt-1 mb-0 p-2 rounded" style="background:#f5f6f7;font-size:.72rem;white-space:pre-wrap;word-break:break-all"><span id="monReportCron">—</span></pre></div>
        <div id="monReportResult" class="small mt-1" style="display:none"></div>

        <hr>
        <div class="fw-semibold mb-2">Manueller Health-Check</div>
        <div class="row g-2">
          <div class="col-md-7"><label class="form-label small mb-0">health.php-URL <span class="text-muted">(leer = gleiche Domain <code>/health.php</code>)</span></label>
            <input type="url" class="form-control form-control-sm" name="health_url" value="<?= e($cfg['health_url']) ?>" placeholder="http://app01-live/health.php"></div>
          <div class="col-md-5"><label class="form-label small mb-0">Health-Token</label>
            <input type="text" class="form-control form-control-sm" name="health_token" value="<?= e($cfg['health_token']) ?>" placeholder="HEALTH_TOKEN"></div>
        </div>
        <div class="small text-muted mt-1">Der Token wird ausschließlich serverseitig an <code>health.php</code> gesendet (nicht an den Browser-Request). Knopf „Health-Check" oben rechts.</div>
      </form>
      <div id="monTestResult" class="small mt-2" style="display:none"></div>
    </div>
    <div class="modal-footer py-2">
      <span class="small text-success me-auto" id="monCfgSaved" style="display:none"><i class="bi bi-check-circle me-1"></i>gespeichert</span>
      <button type="button" class="btn btn-sm btn-outline-info" id="monTestSend"><i class="bi bi-send me-1"></i>Test senden</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Schließen</button>
      <button type="button" class="btn btn-sm btn-primary" id="monCfgSave"><i class="bi bi-save me-1"></i>Speichern</button>
    </div>
  </div></div>
</div>

<!-- Kachel-Detail -->
<div class="modal fade" id="monDetail" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header py-2"><h5 class="modal-title" id="monDetailTitle" style="font-size:1rem">Detail</h5>
      <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body" id="monDetailBody"></div>
    <div class="modal-footer py-2"><button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Schließen</button></div>
  </div></div>
</div>

<!-- Health-Check -->
<div class="modal fade" id="monHealth" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header py-2">
      <h5 class="modal-title" style="font-size:1rem"><i class="bi bi-heart-pulse me-2"></i>Health-Check <span id="monHealthBadge"></span></h5>
      <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
    </div>
    <div class="modal-body" id="monHealthBody"><div class="text-muted small">—</div></div>
    <div class="modal-footer py-2">
      <span class="small text-muted me-auto" id="monHealthMeta"></span>
      <button type="button" class="btn btn-sm btn-outline-primary" id="monHealthRun"><i class="bi bi-arrow-clockwise me-1"></i>Erneut prüfen</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" id="monHealthDiag"><i class="bi bi-clipboard-data me-1"></i>Diagnose (diag)</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Schließen</button>
    </div>
  </div></div>
</div>

<!-- Smoketest (read-only über alle angebundenen Systeme) -->
<div class="modal fade" id="monSmoke" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header py-2">
      <h5 class="modal-title" style="font-size:1rem"><i class="bi bi-broadcast-pin me-2"></i>Smoketest <span id="monSmokeBadge"></span></h5>
      <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
    </div>
    <div class="modal-body" id="monSmokeBody"><div class="text-muted small">—</div></div>
    <div class="modal-footer py-2">
      <span class="small text-muted me-auto" id="monSmokeMeta">read-only · keine Datenänderung, keine bezahlten API-Calls</span>
      <button type="button" class="btn btn-sm btn-outline-success" id="monSmokeRun"><i class="bi bi-arrow-clockwise me-1"></i>Erneut prüfen</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Schließen</button>
    </div>
  </div></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    var MON_CSRF = <?= json_encode($csrf) ?>;
    var TILE_ORDER = ['db','bc','mailer','frb','wallet','newsletter','ssl','smoke','system','login','uid'];
    var ICON = {db:'bi-hdd-stack',bc:'bi-cloud-check',mailer:'bi-envelope',frb:'bi-heart',wallet:'bi-wallet2',newsletter:'bi-newspaper',ssl:'bi-shield-lock',smoke:'bi-clipboard-check',system:'bi-cpu',login:'bi-person-lock',uid:'bi-fingerprint'};

    var connDot=document.getElementById('mon-conn-dot'),connTxt=document.getElementById('mon-conn-txt');
    var elTiles=document.getElementById('mon-tiles'),elKpis=document.getElementById('mon-kpis'),elFeed=document.getElementById('mon-feed'),elSys=document.getElementById('mon-system'),elUpd=document.getElementById('mon-updated'),elAlert=document.getElementById('mon-alert'),elAlertTxt=document.getElementById('mon-alert-txt');
    function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
    function dotCls(s){return 'dot-'+(s||'unknown');}
    function fmtClock(ts){var d=new Date(ts*1000);function p(n){return(n<10?'0':'')+n;}return p(d.getHours())+':'+p(d.getMinutes())+':'+p(d.getSeconds());}
    function ageH(ts){if(!ts)return'—';var s=Math.max(0,Math.floor(Date.now()/1000)-ts);if(s<60)return s+'s';if(s<3600)return Math.floor(s/60)+'min';if(s<86400)return Math.floor(s/3600)+'h';return Math.floor(s/86400)+'d';}

    function tileValue(key,t){var m=t.metrics||{};switch(key){
        case 'db': return esc(m.schema||'n/a');
        case 'bc': return (m.entities_ok!=null?m.entities_ok:0)+'/'+(m.entities_total!=null?m.entities_total:0)+' Entities';
        case 'mailer': return (m.today||0)+' Mails';
        case 'frb': return (m.today!=null?m.today:0)+' heute';
        case 'wallet': return (m.devices!=null?m.devices:'—')+' Geräte';
        case 'newsletter': return '+'+(m.signup_30||0)+' / -'+(m.cancel_30||0);
        case 'ssl': return (m.min_days!=null?m.min_days+' Tage':'—');
        case 'smoke': return (m.passed||0)+'/'+(m.total||0);
        case 'system': return (m.load1!=null?'Load '+m.load1:'—');
        case 'login': return (m.failed_24h!=null?m.failed_24h:'—');
        case 'uid': { var dr=m.dup_rows||0, ms=m.missing||0; return (dr+ms)===0?'eindeutig':((dr?dr+' Dubl.':'')+(dr&&ms?' · ':'')+(ms?ms+' ohne UID':'')); }
    } return '';}

    // Sparklines
    var charts={};
    function spark(id,data,color){
        var c=document.getElementById(id); if(!c||typeof Chart==='undefined')return;
        if(charts[id]){ charts[id].data.datasets[0].data=data; charts[id].update('none'); return; }
        charts[id]=new Chart(c,{type:'line',data:{labels:data.map(function(_,i){return i;}),datasets:[{data:data,borderColor:color,borderWidth:1.5,pointRadius:0,tension:.35,fill:true,backgroundColor:color+'22'}]},
            options:{responsive:true,plugins:{legend:{display:false},tooltip:{enabled:false}},scales:{x:{display:false},y:{display:false,beginAtZero:true}},animation:false}});
    }

    function render(h){
        lastHealth=h;
        elUpd.textContent=fmtClock(h.ts);
        if(h.overall==='crit'||h.overall==='warn'){
            var crit=TILE_ORDER.filter(function(k){return h.tiles[k]&&h.tiles[k].status==='crit';}).map(function(k){return h.tiles[k].label;});
            var warn=TILE_ORDER.filter(function(k){return h.tiles[k]&&h.tiles[k].status==='warn';}).map(function(k){return h.tiles[k].label;});
            elAlert.className='alert mon-alert '+(h.overall==='crit'?'alert-danger':'alert-warning');elAlert.style.display='block';
            elAlertTxt.textContent=(crit.length?'KRITISCH: '+crit.join(', '):'')+(crit.length&&warn.length?' · ':'')+(warn.length?'Warnung: '+warn.join(', '):'');
        } else { elAlert.style.display='none'; }

        var html='';
        TILE_ORDER.forEach(function(k){var t=h.tiles[k];if(!t)return;
            html+='<div class="mon-tile s-'+t.status+'" data-key="'+k+'" title="Klicken für Details"><div class="lbl"><span class="dot '+dotCls(t.status)+'"></span><i class="bi '+(ICON[k]||'bi-dot')+' me-1"></i>'+esc(t.label)+'</div><div class="val">'+esc(tileValue(k,t))+'</div><div class="det">'+esc(t.detail||'')+'</div></div>';});
        elTiles.innerHTML=html;

        var bc=h.tiles.bc?h.tiles.bc.metrics:{},ma=h.tiles.mailer?h.tiles.mailer.metrics:{},fr=h.tiles.frb?h.tiles.frb.metrics:{};
        // KPI-Gerüst (inkl. Sparkline-Canvas) nur EINMAL bauen, danach nur Werte/Daten updaten.
        if(!elKpis.children.length){
            elKpis.innerHTML=
                '<div class="mon-kpi"><div class="lbl">BC sent heute</div><div class="val" id="kpi-bc">—</div><canvas id="spk-bc"></canvas></div>'+
                '<div class="mon-kpi"><div class="lbl">Mails heute</div><div class="val" id="kpi-ma">—</div><canvas id="spk-ma"></canvas></div>'+
                '<div class="mon-kpi"><div class="lbl">FRB /24h</div><div class="val" id="kpi-fr">—</div><canvas id="spk-fr"></canvas></div>'+
                '<div class="mon-kpi"><div class="lbl">BC Fehlerquote</div><div class="val" id="kpi-er">—</div></div>'+
                '<div class="mon-kpi"><div class="lbl">BC p95</div><div class="val" id="kpi-p95">—</div></div>'+
                '<div class="mon-kpi"><div class="lbl">BC aborted heute</div><div class="val" id="kpi-ab">—</div></div>';
        }
        document.getElementById('kpi-bc').textContent=(bc.sent_today||0);
        document.getElementById('kpi-ma').textContent=(ma.today||0);
        document.getElementById('kpi-fr').textContent=(fr.h24||0);
        document.getElementById('kpi-er').textContent=(bc.err_rate!=null?bc.err_rate+' %':'—');
        document.getElementById('kpi-p95').textContent=(bc.p95_ms!=null?Math.round(bc.p95_ms)+' ms':'—');
        document.getElementById('kpi-ab').textContent=(bc.aborted_today||0);
        var tr=h.trends||{};
        spark('spk-bc',tr.bc||[], '#3b82f6'); spark('spk-ma',tr.mailer||[], '#10b981'); spark('spk-fr',tr.frb||[], '#ef4444');

        if(h.feed&&h.feed.length){
            elFeed.innerHTML=h.feed.map(function(e){
                var d=(e.detail&&(e.sev==='warn'||e.sev==='crit'))?'<div class="det">'+esc(e.detail)+'</div>':'';
                return '<li class="ev-'+e.sev+'"><div class="hl"><span class="t">'+fmtClock(e.ts)+'</span><i class="bi '+e.icon+'"></i><span>'+esc(e.text)+'</span></div>'+d+'</li>';
            }).join('');
        } else { elFeed.innerHTML='<li class="text-muted">keine Ereignisse</li>'; }

        var s=h.tiles.system?h.tiles.system.metrics:{},b=h.tiles.bc?h.tiles.bc.metrics:{},ssl=h.tiles.ssl?h.tiles.ssl.metrics:{},sm=h.tiles.smoke?h.tiles.smoke.metrics:{},db=h.tiles.db?h.tiles.db.metrics:{};
        function bar(pct,crit,warn){var c=pct>crit?'#ef4444':(pct>warn?'#f59e0b':'#22c55e');return '<div class="sys-bar"><span style="width:'+Math.min(100,pct||0)+'%;background:'+c+'"></span></div>';}
        var sizes=db.sizes||{};var sizeRows=Object.keys(sizes).map(function(t){return t+' '+(Math.round((sizes[t].bytes||0)/1048576*10)/10)+' MB';}).join(' · ');
        elSys.innerHTML=
            '<div class="d-flex justify-content-between"><span>Load ('+(s.cpus||'?')+' Kerne)</span><b>'+(s.load1!=null?s.load1:'—')+'</b></div>'+bar(s.load_pct,200,100)+
            '<div class="d-flex justify-content-between mt-2"><span>RAM</span><b>'+(s.mem_pct!=null?s.mem_pct+'%':'—')+'</b></div>'+bar(s.mem_pct,95,85)+
            '<div class="d-flex justify-content-between mt-2"><span>Disk</span><b>'+(s.disk_pct!=null?s.disk_pct+'%':'—')+'</b></div>'+bar(s.disk_pct,95,85)+
            '<hr class="my-2">'+
            '<div class="d-flex justify-content-between"><span>BC-Cron Heartbeat</span><b>'+ageH(b.cron_age)+'</b></div>'+
            '<div class="d-flex justify-content-between"><span>Uptime</span><b>'+(s.uptime!=null?ageH(Math.floor(Date.now()/1000)-s.uptime):'—')+'</b></div>'+
            '<div class="d-flex justify-content-between"><span>error.log (Tail)</span><b>'+(s.log_errors!=null?s.log_errors:'—')+'</b></div>'+
            '<div class="d-flex justify-content-between"><span>SSL min. Restlaufzeit</span><b>'+(ssl.min_days!=null?ssl.min_days+' Tage':'—')+'</b></div>'+
            '<div class="d-flex justify-content-between"><span>Smoke aktualisiert</span><b>'+ageH(sm.age)+'</b></div>'+
            (sizeRows?'<hr class="my-2"><div class="text-muted" style="font-size:.72rem">'+esc(sizeRows)+'</div>':'');
    }

    // ── Kachel-Details ────────────────────────────────────────────
    var lastHealth=null, monCfg=null;
    fetch('monitor.php?action=config').then(function(r){return r.json();}).then(function(c){monCfg=c;}).catch(function(){});

    function fmtVal(v,fmt){
        if(v==null||v==='')return '—';
        switch(fmt){
            case 'age': return ageH(v)+' her';
            case 'date': return new Date(v*1000).toLocaleDateString('de-DE');
            case 'datetime': return new Date(v*1000).toLocaleString('de-DE');
            case 'ms': return Math.round(v)+' ms';
            case 'pct': return v+' %';
            case 'num': return Number(v).toLocaleString('de-DE');
            case 'bool': return v?'ja':'nein';
        }
        return esc(v);
    }

    var DESC={
      db:{src:"SELECT DATABASE() + information_schema.TABLES (Tabellengrößen).",
          what:"Prüft, ob die Datenbank erreichbar ist, und liest Größe/Zeilen kritischer Tabellen.",
          thr:function(c){return "crit, wenn die DB nicht erreichbar ist.";},
          fields:[["Schema","schema","str"],["Größte Tabelle","biggest","str"],["Größe (MB)","biggest_mb","str"]]},
      bc:{src:"Check-BC-Avail: OAuth Client Credentials, API-Service-Dokument und GET-Proben aller sechs konfigurierten Entities ($top=0, read-only). Ergebnis 60 s innerhalb des SSE-Streams gecacht. Order-Sync-KPIs kommen separat aus order_sync_runs und z2/orderstatus.",
          what:"Prüft die Erreichbarkeit der BC-API wie Check-BC-Avail. OAuth, Service-Dokument oder eine fehlgeschlagene Entity-Probe setzen die Kachel auf kritisch. Zusätzlich bleiben Kennzahlen des Order-Syncs sichtbar.",
          thr:function(c){return "API-Ampel: crit, wenn OAuth, Service-Dokument oder mindestens eine Entity-Probe fehlschlägt. Order-Sync-Heartbeat und Fehlerquote werden separat informativ angezeigt und beeinflussen diese API-Ampel nicht.";},
          fields:[["OAuth erreichbar","oauth_ok","bool"],["API-Service-Dokument","service_ok","bool"],["Erreichbare Entities","entities_ok","num"],["Entities gesamt","entities_total","num"],["Fehlgeschlagene Proben","api_failed","num"],["Probe-Laufzeit","probe_ms","ms"],["OAuth-/Probe-Fehler","probe_error","str"],["Cron-Heartbeat","cron_age","age"],["Letzter Order-Lauf","last_run_age","age"],["Offene Kandidaten","backlog","num"],["Fehlerquote heute","err_rate","pct"],["sent heute","sent_today","num"],["Fehler heute","errors_today","num"],["aborted heute","aborted_today","num"],["p95-Latenz","p95_ms","ms"]]},
      mailer:{src:"Tabelle mailer (timestamp, smtp_response).",
          what:"Prüft die SMTP-Übergabe, nicht die endgültige Zustellung. Ein finales 250 nach DATA bestätigt nur die Annahme durch den SMTP-Server. Fehler = smtp_response enthält „FEHLER“ oder „kein Response“. Bei unklarer Annahme vor Neuversand das Dublettenrisiko prüfen. Nachverfolgung und IDs stehen im Mailer-Monitor. Die Liste „Fehlerhafte Mails“ zeigt SMTP-Phase und Ursache inkl. Roh-Dialog. Verbindung/Auth/Absender sind „systemisch“, Empfänger/Inhalt betreffen nur die einzelne Adresse.",
          thr:function(c){return "Fehlerquote: warn > "+c.errrate_warn+" %, crit > "+c.errrate_crit+" %.";},
          fields:[["Heute","today","num"],["Fehler heute","errors_today","num"],["Fehlerquote","err_rate","pct"],["Woche","week","num"],["Letzte Mail","last_age","age"]]},
      frb:{src:"reporter_transactions (befüllt durch den FRB-Sync frb_sync_*). fetched_at = Importzeit, created_at = Spendendatum (datumsgenau).",
          what:"Prüft die Frische des FRB-Imports — NICHT Echtzeit-Spenden. Eine neue Spende erscheint erst nach dem nächsten Sync. Warnt, wenn der letzte Import zu lange her ist.",
          thr:function(c){return "warn, wenn letzter Import älter als "+c.frb_warn_h+" h.";},
          fields:[["Letzter Import","last_sync","age"],["Letzte Spende (Datum)","last_donation","date"],["Heute","today","num"],["Letzte 24h","h24","num"],["Gesamt","total","num"]]},
      wallet:{src:"Tabelle wallet_devices.",
          what:"Prüft die Wallet-Registrierungen: Anzahl Geräte und letzte Registrierung.",
          thr:function(c){return c.wallet_warn_h>0?("warn, wenn letzte Reg. älter als "+c.wallet_warn_h+" h."):"keine Altersschwelle (0 = aus).";},
          fields:[["Geräte","devices","num"],["Letzte Registrierung","last_reg","age"]]},
      newsletter:{src:"Tabellen newsletter (remove) + newsletter_sends (sent_at).",
          what:"Newsletter: An-/Abmeldungen der letzten 30 Tage und Zeitpunkt des letzten Versands.",
          thr:function(c){return c.nl_stale_d>0?("warn, wenn letzter Versand älter als "+c.nl_stale_d+" Tage."):"keine Altersschwelle (0 = aus).";},
          fields:[["Anmeldungen 30 T.","signup_30","num"],["Abmeldungen 30 T.","cancel_30","num"],["Letzter Versand","last_send","age"]]},
      ssl:{src:"data/ssl_cache.json (geschrieben von ssl_check.php).",
          what:"Prüft die SSL-Zertifikats-Restlaufzeit je Host.",
          thr:function(c){return "warn < "+c.ssl_warn_d+" Tage, crit < "+c.ssl_crit_d+" Tage.";},
          fields:[["Min. Restlaufzeit (Tage)","min_days","num"],["Hosts mit Fehler","error_hosts","num"]]},
      smoke:{src:"test-results/smoke-latest.json (Playwright-Reporter).",
          what:"Letztes Smoke-Test-Ergebnis gegen herzstiftung.de.",
          thr:function(c){return "crit, wenn fehlgeschlagene Tests > 0 · warn, wenn älter als "+c.smoke_stale_h+" h.";},
          fields:[["Bestanden","passed","num"],["Fehlgeschlagen","failed","num"],["Gesamt","total","num"],["Aktualisiert","age","age"]]},
      system:{src:"/proc/loadavg, /proc/meminfo, disk_free_space('/'), /proc/uptime, error.log (nur echte Fehler der letzten Stunde, ohne Warnings/Notices).",
          what:"System-Zustand: Load (CPU-Auslastung), RAM, Disk, Uptime und echte Fehler im error.log der letzten Stunde. „Load“ = mittlere Zahl der Prozesse, die CPU wollen — Load ≈ Kerne bedeutet ~100 % ausgelastet, darunter = freie Kapazität.",
          thr:function(c){return "Disk: warn > "+c.disk_warn+" %, crit > "+c.disk_crit+" % · RAM: warn > "+c.mem_warn+" %, crit > "+c.mem_crit+" % · Load: warn > Kerne, crit > 2×Kerne · error.log (1h): warn > "+c.logerr_warn+", crit > "+c.logerr_crit+".";},
          fields:[["Load (1 min)","load1","str"],["Kerne","cpus","num"],["RAM","mem_pct","pct"],["Disk","disk_pct","pct"],["Fehler error.log (1h)","log_errors","num"]]},
      login:{src:"/var/log/syslog (Tail): Zeilen mit „dhs_adapter“ + Fehler-Stichwort.",
          what:"Fehlgeschlagene Login-Versuche (best-effort aus dem syslog-Tail).",
          thr:function(c){return "warn > "+c.login_warn+", crit > "+c.login_crit+" / 24h.";},
          fields:[["Fehlversuche","failed_24h","num"]]},
      uid:{src:"Tabelle user (uid). Auto-Fix: uid_autofill.php (uidDedupeAndFill) — läuft beim Cron-Lauf ?action=check, zeilenweise per UPDATE … LIMIT 1, ändert nur die Spalte uid.",
          what:"Stellt sicher, dass jede uid EINDEUTIG ist. Erkennt (a) Dubletten — mehrere Zeilen mit derselben uid — und (b) fehlende uid (0/NULL). Beim regelmäßigen Cron-Lauf werden beide automatisch korrigiert: bei Dubletten behält eine Zeile die uid, alle weiteren sowie die fehlenden bekommen eine neue, freie uid — zuerst die kleinste LÜCKE im vergebenen Bereich, sonst MAX(uid)+1. Es wird ausschließlich uid geändert, sonst nichts.",
          thr:function(c){return "crit bei Dubletten (Eindeutigkeit verletzt) · warn bei fehlenden UIDs. Beides wird beim nächsten Cron-Lauf automatisch behoben.";},
          fields:[["Dubletten-Zeilen","dup_rows","num"],["betroffene UID-Werte","dup_groups","num"],["Datensätze ohne UID","missing","num"],["Zuletzt automatisch repariert","last_fix_ts","age"],["Dabei vergebene UIDs","last_fixed","num"]]}
    };

    var detailChart=null;
    function shortTs(s){var m=String(s).match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);return m?(m[3]+'.'+m[2]+' '+m[4]+':'+m[5]):s;}
    function statusColor(s){return s==='ok'?'#22c55e':s==='warn'?'#f59e0b':s==='crit'?'#ef4444':'#64748b';}

    function openDetail(key){
        if(!lastHealth||!lastHealth.tiles[key])return;
        var t=lastHealth.tiles[key], m=t.metrics||{}, d=DESC[key]||{};
        document.getElementById('monDetailTitle').innerHTML='<span class="dot '+dotCls(t.status)+'"></span> '+esc(t.label)+' — Detail';
        var rows=(d.fields||[]).map(function(f){return '<tr><td>'+esc(f[0])+'</td><td><b>'+fmtVal(m[f[1]],f[2])+'</b></td></tr>';}).join('');
        var extra='';
        if(key==='ssl'&&m.hosts&&m.hosts.length){
            extra='<h6>Hosts</h6><table>'+m.hosts.map(function(h){return '<tr><td>'+esc(h.host)+'</td><td>'+(h.error?'<span class="text-danger">Fehler</span>':(h.days!=null?h.days+' Tage':'—'))+'</td></tr>';}).join('')+'</table>';
        }
        if(key==='db'&&m.sizes){
            var sr=Object.keys(m.sizes).map(function(tn){return '<tr><td>'+esc(tn)+'</td><td>'+(Math.round((m.sizes[tn].bytes||0)/1048576*10)/10)+' MB · '+Number(m.sizes[tn].rows||0).toLocaleString('de-DE')+' Zeilen</td></tr>';}).join('');
            if(sr)extra='<h6>Tabellen</h6><table>'+sr+'</table>';
        }
        if(key==='bc'&&Array.isArray(m.checks)){
            var bcRows=m.checks.map(function(c){return '<tr><td>'+esc(c.name)+'</td><td><code>'+esc(c.method+' '+c.path)+'</code></td><td>'+(c.ok?'<span class="text-success">HTTP '+esc(c.http)+'</span>':'<span class="text-danger">'+esc(c.http==null?'Fehler':'HTTP '+c.http)+'</span>')+'</td><td>'+esc(c.ms)+' ms</td><td>'+esc(c.detail)+'</td></tr>';}).join('');
            extra='<h6>BC-Erreichbarkeitstests</h6><div class="table-responsive"><table><thead><tr><th>Prüfung</th><th>Request</th><th>Status</th><th>Zeit</th><th>Ergebnis</th></tr></thead><tbody>'+bcRows+'</tbody></table></div>';
        }
        var thr=d.thr?(monCfg?d.thr(monCfg):'(Schwellwerte werden geladen…)'):'—';
        var badge=t.status==='ok'?'bg-success':t.status==='warn'?'bg-warning text-dark':t.status==='crit'?'bg-danger':'bg-secondary';
        var canReset=(key==='mailer'||key==='bc');
        var resetBlock=canReset
            ? '<h6>Fehlerspeicher</h6><div><button class="btn btn-sm btn-outline-danger" id="monAckBtn"><i class="bi bi-eraser me-1"></i>Zurücksetzen</button>'
              +(m.ack?'<span class="small text-muted ms-2">zuletzt zurückgesetzt: '+esc(m.ack)+'</span>':'')
              +'<div class="small text-muted mt-1">Blendet Fehler vor dem jetzigen Zeitpunkt aus (Log bleibt erhalten).</div></div>'
            : '';

        var mailErrBlock=(key==='mailer')
            ? '<h6>Fehlerhafte Mails <span class="text-muted small" id="monMailErrCount"></span></h6>'
              +'<div id="monMailErrors" class="small text-muted">lädt…</div>'
            : '';

        document.getElementById('monDetailBody').innerHTML=
            '<div class="mon-dt">'+
            '<div class="mb-2">'+esc(d.what||'')+'</div>'+
            '<h6>Aktueller Status</h6><div><span class="badge '+badge+'">'+t.status+'</span> <span class="text-muted small">'+esc(t.detail||'')+'</span></div>'+
            '<h6>Verlauf (7 Tage)</h6>'+
            '<div class="mon-strip" id="monDetailStrip"></div>'+
            '<div class="small text-muted mt-1" id="monDetailChartLbl"></div>'+
            '<div class="mt-1" style="height:140px"><canvas id="monDetailChart"></canvas></div>'+
            '<h6>Messwerte · letzter Lauf ('+(lastHealth?fmtClock(lastHealth.ts):'')+')</h6><table>'+rows+'</table>'+extra+
            mailErrBlock+
            '<h6 id="monHistHead">Chronologie</h6><div id="monDetailHistory" class="small text-muted">lädt…</div>'+
            '<h6>Schwellwerte</h6><div class="small text-muted">'+esc(thr)+'</div>'+
            '<h6>Datenquelle</h6><div class="small"><code>'+esc(d.src||'')+'</code></div>'+
            resetBlock+
            '</div>';

        if(detailChart){ try{detailChart.destroy();}catch(e){} detailChart=null; }

        var ackBtn=document.getElementById('monAckBtn');
        if(ackBtn){ ackBtn.addEventListener('click',function(){
            if(!confirm('Fehlerspeicher für „'+t.label+'“ zurücksetzen?\nÄltere Fehler werden ausgeblendet (das Log bleibt erhalten).'))return;
            var fd=new FormData(); fd.append('csrf_token',MON_CSRF); fd.append('tile',key);
            ackBtn.disabled=true;
            fetch('monitor.php?action=ack',{method:'POST',body:fd}).then(function(r){return r.json();}).then(function(d2){
                if(d2.ok){ ackBtn.outerHTML='<span class="text-success small"><i class="bi bi-check-circle me-1"></i>zurückgesetzt</span>'; loadHist(); if(key==='mailer'){ loadMailerErrors(); } }
                else { ackBtn.disabled=false; alert('Fehler: '+(d2.error||'unbekannt')); }
            }).catch(function(){ ackBtn.disabled=false; });
        });}

        function loadHist(){
            fetch('monitor.php?action=history&tile='+encodeURIComponent(key)+'&hours=168&limit=200').then(function(r){return r.json();}).then(function(dd){
                var rs=(dd.rows||[]).slice().reverse(); // alt → neu
                var strip=document.getElementById('monDetailStrip'), histEl=document.getElementById('monDetailHistory'),
                    cv=document.getElementById('monDetailChart'), lbl=document.getElementById('monDetailChartLbl');
                if(!rs.length){ if(strip)strip.innerHTML=''; if(cv)cv.style.display='none'; if(histEl)histEl.innerHTML='<span class="text-muted">noch keine Einträge — wird ab jetzt aufgezeichnet.</span>'; return; }
                if(strip){ strip.innerHTML=rs.map(function(r){return '<span style="background:'+statusColor(r.status)+'" title="'+esc(r.ts+' · '+r.status+(r.detail?' · '+r.detail:''))+'"></span>';}).join(''); }
                var hasVal=rs.some(function(r){return r.val!=null;});
                if(detailChart){ try{detailChart.destroy();}catch(e){} detailChart=null; }
                if(hasVal&&cv&&typeof Chart!=='undefined'){
                    cv.style.display='';
                    if(lbl)lbl.textContent='Werte-Verlauf: '+(dd.primary_label||'Wert');
                    detailChart=new Chart(cv,{type:'line',
                        data:{labels:rs.map(function(r){return shortTs(r.ts);}),datasets:[{label:dd.primary_label||'Wert',data:rs.map(function(r){return r.val;}),borderColor:'#2563eb',backgroundColor:'#2563eb22',borderWidth:1.5,pointRadius:0,tension:.3,fill:true,spanGaps:true}]},
                        options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:{ticks:{maxTicksLimit:8,font:{size:9}}},y:{beginAtZero:true,ticks:{font:{size:9}}}}}});
                } else { if(cv)cv.style.display='none'; if(lbl)lbl.textContent=''; }
                // Login: statt Status-Chronologie die tatsächlichen Versuche zeigen (siehe loadLoginAttempts)
                if(key!=='login' && histEl){ histEl.innerHTML='<table>'+(dd.rows||[]).map(function(r){var cls=r.status==='ok'?'dot-ok':r.status==='warn'?'dot-warn':r.status==='crit'?'dot-crit':'dot-unknown';return '<tr><td style="white-space:nowrap"><span class="dot '+cls+'" style="width:9px;height:9px"></span> '+esc(r.ts)+(Number(r.changed)?' <span class="badge bg-secondary" style="font-size:.6rem">Wechsel</span>':'')+'</td><td>'+esc(r.detail||'')+'</td></tr>';}).join('')+'</table>'; }
            }).catch(function(){ if(key!=='login'){ var histEl=document.getElementById('monDetailHistory'); if(histEl)histEl.innerHTML='<span class="text-danger">Chronologie nicht ladbar</span>'; } });
        }

        // Fehlerhafte Mails mit decodierter Ursache (für das Mailer-Detail)
        function loadMailerErrors(){
            var el=document.getElementById('monMailErrors'); if(!el)return;
            var cnt=document.getElementById('monMailErrCount');
            fetch('monitor.php?action=mailer_errors&limit=25').then(function(r){return r.json();}).then(function(dd){
                var rs=dd.rows||[];
                if(cnt)cnt.textContent=rs.length?('· '+rs.length):'';
                if(!rs.length){ el.innerHTML='<span class="text-success">keine fehlgeschlagenen Mails (seit letztem Zurücksetzen)</span>'; return; }
                var nSys=rs.filter(function(r){return r.scope==='systemic';}).length;
                var hint=nSys?('<div class="small mb-2" style="color:#b91c1c"><i class="bi bi-exclamation-octagon me-1"></i>'+nSys+' Fehler in einer systemischen Phase (Verbindung/Auth/Absender) — betrifft i.d.R. ALLE Mails, nicht nur einzelne Empfänger.</div>'):'';
                el.innerHTML=hint+'<table><tr><td><b>Zeit</b></td><td><b>Empfänger</b></td><td><b>Phase</b></td><td><b>Ursache</b></td></tr>'+
                    rs.map(function(r){
                        var t=r.ts?new Date(r.ts*1000).toLocaleString('de-DE'):'—';
                        var code=r.code!=null?('<span class="badge bg-danger" style="font-size:.6rem">'+esc(r.code)+(r.enhanced?' '+esc(r.enhanced):'')+'</span> '):'';
                        var sysBadge=r.scope==='systemic'?' <span class="badge bg-dark" style="font-size:.55rem">systemisch</span>':'';
                        var stage=r.stage_label?('<span class="badge '+(r.scope==='systemic'?'bg-danger':'bg-secondary')+'" style="font-size:.6rem">'+esc(r.stage_label)+'</span>'):'<span class="text-muted">—</span>';
                        var subj=r.subject?'<div class="text-muted" style="font-size:.72rem">'+esc(r.subject)+'</div>':'';
                        var raw=r.raw?'<div class="text-muted" style="font-size:.68rem"><code>'+esc(r.raw)+'</code></div>':'';
                        return '<tr><td style="white-space:nowrap;vertical-align:top">'+esc(t)+'</td>'+
                               '<td style="vertical-align:top">'+esc(r.address||'?')+subj+'</td>'+
                               '<td style="vertical-align:top;white-space:nowrap">'+stage+sysBadge+'</td>'+
                               '<td style="vertical-align:top">'+code+esc(r.reason||'')+raw+'</td></tr>';
                    }).join('')+'</table>';
            }).catch(function(){ el.innerHTML='<span class="text-danger">Fehlerhafte Mails nicht ladbar</span>'; });
        }

        // Login: nur tatsächliche Versuche (>0) mit den eingegebenen Daten — keine 0-Zeilen
        function loadLoginAttempts(){
            var el=document.getElementById('monDetailHistory'); if(!el)return;
            el.innerHTML='lädt…';
            fetch('monitor.php?action=login_attempts&hours=48').then(function(r){return r.json();}).then(function(dd){
                var rs=dd.rows||[];
                if(!rs.length){ el.innerHTML='<span class="text-success">keine fehlgeschlagenen Login-Versuche in den letzten 48 h</span>'; return; }
                el.innerHTML='<table><tr><td><b>Zeit</b></td><td><b>E-Mail</b></td><td><b>versuchtes Passwort</b></td></tr>'+
                    rs.map(function(r){var t=r.ts?new Date(r.ts*1000).toLocaleString('de-DE'):'—';
                        return '<tr><td style="white-space:nowrap">'+esc(t)+'</td><td>'+esc(r.email||'')+'</td><td><code>'+esc(r.password||'')+'</code></td></tr>';}).join('')+'</table>';
            }).catch(function(){ el.innerHTML='<span class="text-danger">Login-Versuche nicht ladbar</span>'; });
        }

        var histHead=document.getElementById('monHistHead');
        if(key==='login' && histHead){ histHead.textContent='Versuchte Logins (48h)'; }

        bootstrap.Modal.getOrCreateInstance(document.getElementById('monDetail')).show();
        loadHist();
        if(key==='login'){ loadLoginAttempts(); }
        if(key==='mailer'){ loadMailerErrors(); }
    }

    elTiles.addEventListener('click',function(ev){
        var tile=ev.target.closest('.mon-tile'); if(!tile)return;
        var k=tile.getAttribute('data-key'); if(k)openDetail(k);
    });

    var es;
    function connect(){
        es=new EventSource('monitor.php?action=stream');
        es.addEventListener('open',function(){connDot.className='dot dot-ok';connTxt.textContent='live';});
        es.addEventListener('health',function(ev){try{render(JSON.parse(ev.data));}catch(e){}});
        es.addEventListener('error',function(){connDot.className='dot dot-warn';connTxt.textContent='reconnect…';});
    }
    connect();

    // ── Manueller Health-Check ────────────────────────────────────────────────
    (function(){
        var btn=document.getElementById('monHealthBtn'); if(!btn)return;
        var modal=document.getElementById('monHealth');
        var body=document.getElementById('monHealthBody'), badge=document.getElementById('monHealthBadge'),
            meta=document.getElementById('monHealthMeta');

        function statusBadge(ok,http){
            var cls=ok?'bg-success':'bg-danger', txt=ok?'OK':'FEHLER';
            return '<span class="badge '+cls+'">'+txt+(http?(' · HTTP '+http):'')+'</span>';
        }
        function kvTable(obj){
            return '<table class="table table-sm mb-0" style="font-size:.8rem">'+Object.keys(obj).map(function(k){
                var v=obj[k]; if(v&&typeof v==='object') v=JSON.stringify(v);
                return '<tr><td class="text-muted" style="width:38%">'+esc(k)+'</td><td class="font-monospace">'+esc(String(v))+'</td></tr>';
            }).join('')+'</table>';
        }
        function render(d){
            badge.innerHTML=statusBadge(d.ok,d.http);
            meta.textContent=(d.mode==='diag'?'Diagnose':'Health')+' · '+(d.ms!=null?d.ms+' ms':'')+' · '+(d.target||'');
            if(!d.ok && d.error){ body.innerHTML='<div class="alert alert-danger mb-2"><i class="bi bi-exclamation-triangle me-1"></i>'+esc(d.error)+'</div>'; }
            else { body.innerHTML=''; }
            var m=d.data;
            if(m && typeof m==='object'){
                var head='';
                if(m.status){ head+='<div class="mb-2">Status: '+statusBadge(m.status==='ok',null)+' <span class="text-muted small">'+esc(m.status)+'</span></div>'; }
                // Health-Checks (Standard-Modus)
                if(m.checks && typeof m.checks==='object'){
                    head+='<h6 class="mt-2">Checks</h6><table class="table table-sm mb-2" style="font-size:.8rem"><tbody>'+
                        Object.keys(m.checks).map(function(name){var c=m.checks[name]||{};var ok=!!c.ok;
                            var det=c.detail; if(det&&typeof det==='object')det=JSON.stringify(det);
                            return '<tr><td style="width:30%"><span class="dot '+(ok?'dot-ok':'dot-crit')+'" style="width:9px;height:9px"></span> '+esc(name)+'</td><td class="font-monospace">'+esc(det!=null?String(det):(ok?'ok':'fehler'))+'</td></tr>';
                        }).join('')+'</tbody></table>';
                }
                // FPM-Status hervorheben (häufigster Stolperstein)
                if(m.fpm_status){
                    var f=m.fpm_status, isErr=f&&f.error;
                    head+='<h6 class="mt-2">FPM-Status</h6>'+(isErr
                        ? '<div class="alert alert-warning py-2 mb-2" style="font-size:.8rem"><b>'+esc(f.error)+'</b>'+(f.socket_check?'<br>'+esc(f.socket_check):'')+(f.socket?'<br><code>'+esc(f.socket)+'</code>':'')+'</div>'
                        : '<div class="mb-2">'+kvTable(f)+'</div>');
                }
                body.innerHTML+=head+
                    '<details class="mt-2"><summary class="small text-muted" style="cursor:pointer">Rohdaten (JSON)</summary>'+
                    '<pre style="font-size:.72rem;background:#f5f6f7;padding:.5rem;border-radius:6px;max-height:340px;overflow:auto">'+esc(JSON.stringify(m,null,2))+'</pre></details>';
            } else if(d.raw){
                body.innerHTML+='<pre style="font-size:.72rem;background:#f5f6f7;padding:.5rem;border-radius:6px;max-height:420px;overflow:auto">'+esc(d.raw)+'</pre>';
            } else if(d.ok){
                body.innerHTML+='<div class="text-muted small">Keine verwertbaren Daten.</div>';
            }
        }
        function run(mode){
            badge.innerHTML='<span class="spinner-border spinner-border-sm text-muted"></span>';
            meta.textContent=''; body.innerHTML='<div class="text-muted small">prüfe…</div>';
            fetch('monitor.php?action=health_proxy&mode='+(mode||'health'))
                .then(function(r){return r.json();}).then(render)
                .catch(function(){ badge.innerHTML=statusBadge(false,null); body.innerHTML='<div class="text-danger small">Anfrage fehlgeschlagen.</div>'; });
        }
        btn.addEventListener('click',function(){ bootstrap.Modal.getOrCreateInstance(modal).show(); run('health'); });
        document.getElementById('monHealthRun').addEventListener('click',function(){ run('health'); });
        document.getElementById('monHealthDiag').addEventListener('click',function(){ run('diag'); });
    })();

    // Cron-Token: generieren + Cron-Zeile anzeigen
    var tokInput=document.getElementById('alert_token'), cronUrl=document.getElementById('monCronUrl');
    function updateCronUrl(){
        var base=location.origin+location.pathname;
        var tok=(tokInput.value||'').trim();
        cronUrl.textContent='*/5 * * * * curl -s "'+base+'?action=check'+(tok?('&token='+tok):'')+'"'+(tok?'':'   # ← erst Token setzen & speichern');
        var rc=document.getElementById('monReportCron');
        if(rc){ rc.textContent='0 0 * * * curl -s "'+base+'?action=report'+(tok?('&token='+tok):'')+'"'+(tok?'':'   # ← erst Token setzen & speichern'); }
    }
    document.getElementById('monGenToken').addEventListener('click',function(){
        var a=new Uint8Array(24); (window.crypto||window.msCrypto).getRandomValues(a);
        tokInput.value=Array.from(a).map(function(b){return b.toString(16).padStart(2,'0');}).join('');
        updateCronUrl();
    });
    tokInput.addEventListener('input',updateCronUrl);
    updateCronUrl();

    // Einstellungen speichern
    document.getElementById('monCfgSave').addEventListener('click',function(){
        var form=document.getElementById('monCfgForm');var fd=new FormData(form);
        fd.set('alert_enabled', document.getElementById('alert_enabled').checked?'1':'0');
        fd.set('alert_on_recovery', document.getElementById('alert_on_recovery').checked?'1':'0');
        fd.append('csrf_token', MON_CSRF);
        fetch('monitor.php?action=save_config',{method:'POST',body:fd}).then(function(r){return r.json();}).then(function(d){
            var ok=document.getElementById('monCfgSaved'); ok.style.display='inline'; setTimeout(function(){ok.style.display='none';},2500);
        });
    });

    // Test-Alarm senden (nutzt die aktuell eingetragenen E-Mail/Webhook-Werte)
    document.getElementById('monTestSend').addEventListener('click',function(){
        var box=document.getElementById('monTestResult');
        box.style.display='block'; box.className='small mt-2 text-muted'; box.textContent='sende Test…';
        var fd=new FormData();
        fd.append('csrf_token',MON_CSRF);
        fd.append('alert_email', (document.querySelector('[name=alert_email]')||{}).value||'');
        fd.append('alert_webhook', (document.querySelector('[name=alert_webhook]')||{}).value||'');
        fetch('monitor.php?action=test_alert',{method:'POST',body:fd}).then(function(r){return r.json();}).then(function(d){
            if(!d.ok){ box.className='small mt-2 text-danger'; box.textContent='Fehler: '+(d.error||'unbekannt'); return; }
            var r=d.result||{}, parts=[];
            if(r.email!==null){ parts.push('E-Mail: '+(r.email?'✅ gesendet':'❌ fehlgeschlagen')+(r.email_errors&&r.email_errors.length?(' — '+r.email_errors.join('; ')):'')); }
            if(r.webhook!==null){ parts.push('Webhook: '+(r.webhook?'✅ ok':'❌ fehlgeschlagen')+(r.webhook_http?(' (HTTP '+r.webhook_http+')'):'')); }
            var fail=(r.email===false)||(r.webhook===false);
            box.className='small mt-2 '+(fail?'text-danger':'text-success');
            box.innerHTML=parts.map(function(p){return p.replace(/</g,'&lt;');}).join('<br>')||'kein Kanal';
        }).catch(function(e){ box.className='small mt-2 text-danger'; box.textContent='Netzwerkfehler: '+e; });
    });

    // Tagesreport jetzt senden (Test an die eingetragene Report-E-Mail)
    document.getElementById('monReportSend').addEventListener('click',function(){
        var box=document.getElementById('monReportResult');
        box.style.display='block'; box.className='small mt-1 text-muted'; box.textContent='erstelle & sende Report…';
        var to=(document.getElementById('report_email')||{}).value||'';
        fetch('monitor.php?action=report'+(to?('&to='+encodeURIComponent(to)):'')).then(function(r){return r.json();}).then(function(d){
            if(d.ok){ box.className='small mt-1 text-success'; box.textContent='✅ Report gesendet an '+(d.to||to); }
            else { box.className='small mt-1 text-danger'; box.textContent='❌ '+((d.errors&&d.errors.length)?d.errors.join('; '):(d.error||'Fehler')); }
        }).catch(function(e){ box.className='small mt-1 text-danger'; box.textContent='Netzwerkfehler: '+e; });
    });
})();
</script>

<script>
// ── Smoketest (read-only über alle angebundenen Systeme) ──────────────────────
(function(){
  var btn=document.getElementById('monSmokeBtn'); if(!btn) return;
  var modalEl=document.getElementById('monSmoke');
  var body=document.getElementById('monSmokeBody'), badge=document.getElementById('monSmokeBadge'),
      meta=document.getElementById('monSmokeMeta'), runBtn=document.getElementById('monSmokeRun');
  function esc(s){var d=document.createElement('div');d.textContent=(s==null?'':String(s));return d.innerHTML;}
  var COLOR={ok:'#22c55e',warn:'#f59e0b',crit:'#ef4444',skip:'#94a3b8'};
  var LABEL={ok:'OK',warn:'Warnung',crit:'Fehler',skip:'—'};
  function badgeHtml(status,txt){
    var bg=status==='ok'?'success':(status==='warn'?'warning':(status==='crit'?'danger':'secondary'));
    return '<span class="badge text-bg-'+bg+'">'+esc(txt)+'</span>';
  }
  function render(d){
    if(!d||!d.checks){ body.innerHTML='<div class="text-danger small">Ungültige Antwort.</div>'; return; }
    badge.innerHTML=badgeHtml(d.overall, (d.overall==='ok'?'Alles OK':(d.overall==='warn'?'Warnungen':'Fehler')));
    var s=d.summary||{};
    meta.innerHTML='read-only · '+(s.ok||0)+' OK · '+(s.warn||0)+' Warnung · '+(s.crit||0)+' Fehler · '+(s.skip||0)+' übersprungen · '
      +(d.duration_ms!=null?Math.round(d.duration_ms)+' ms':'');
    var groups={}, order=[];
    d.checks.forEach(function(c){ if(!groups[c.group]){groups[c.group]=[];order.push(c.group);} groups[c.group].push(c); });
    var html='';
    order.forEach(function(g){
      html+='<h6 class="text-muted" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;font-weight:700;margin:.9rem 0 .35rem">'+esc(g)+'</h6>';
      html+='<table class="table table-sm mb-0" style="font-size:.84rem"><tbody>';
      groups[g].forEach(function(c){
        html+='<tr>'
          +'<td style="width:16px"><span style="display:inline-block;width:11px;height:11px;border-radius:50%;background:'+(COLOR[c.status]||'#94a3b8')+'"></span></td>'
          +'<td style="white-space:nowrap;font-weight:600">'+esc(c.label)+'</td>'
          +'<td class="text-muted">'+esc(c.detail)+'</td>'
          +'<td class="text-end text-muted" style="white-space:nowrap">'+(c.ms?Math.round(c.ms)+' ms':'')+'</td>'
          +'<td class="text-end" style="white-space:nowrap">'+badgeHtml(c.status,LABEL[c.status]||c.status)+'</td>'
          +'</tr>';
      });
      html+='</tbody></table>';
    });
    body.innerHTML=html;
  }
  function run(){
    body.innerHTML='<div class="d-flex align-items-center gap-2 text-muted small"><span class="spinner-border spinner-border-sm"></span>Prüfe angebundene Systeme … (read-only)</div>';
    badge.innerHTML=''; runBtn.disabled=true;
    fetch('monitor.php?action=smoketest',{headers:{'X-Requested-With':'XMLHttpRequest'}})
      .then(function(r){return r.json();})
      .then(render)
      .catch(function(e){ body.innerHTML='<div class="text-danger small">Netzwerk-/Antwortfehler: '+esc(String(e))+'</div>'; })
      .finally(function(){ runBtn.disabled=false; });
  }
  btn.addEventListener('click',function(){
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
    run();
  });
  runBtn.addEventListener('click',run);
})();
</script>
<?php
layoutEnd();
