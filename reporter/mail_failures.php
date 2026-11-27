<?php
/**
 * mail_failures.php — Fehlgeschlagene Mails auflisten und erneut versenden.
 *
 * Fehlerkriterium identisch zum Monitor (monitor.php / monMailerErrors):
 *   smtp_response IS NULL  OR  LIKE '%FEHLER%'  OR  LIKE '%kein Response%'
 * Ein finales "250 …" nach DATA bestätigt nur die SMTP-Annahme. Die SMTP-Diagnose spiegelt
 * monSmtpExplain() aus monitor.php — bewusst lokal gehalten, da die Module im
 * Projekt eigenständige Einstiegspunkte sind (kein gemeinsamer Include-Layer).
 *
 * Resend nutzt SmtpMailer::sendAndLog() — dieselbe Logik wie der Einzel-Resend
 * in mailer_monitor.php: der neue Versuch wird wieder in mailer geloggt und
 * erscheint danach mit seinem eigenen Ergebnis (Erfolg/Fehler).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';

requireModule('mailer');

// ── SMTP-Fehlerdiagnose (Spiegel von monitor.php::monSmtpExplain) ──────────────
function mfSmtpExplain(?string $resp): array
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
    static $SYSTEMIC = ['CONNECT'=>1,'GREETING'=>1,'EHLO'=>1,'STARTTLS'=>1,'AUTH'=>1,'MAIL FROM'=>1];

    $resp = trim((string)$resp);
    $out  = ['code'=>null, 'enhanced'=>null, 'reason'=>'', 'stage'=>null,
             'stage_label'=>null, 'scope'=>'unknown', 'detail'=>$resp];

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
    $out['code'] = mailerSmtpCode($resp);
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
    if ($out['code'] === null && stripos($resp, 'TLS-Handshake') !== false) {
        $out['reason'] = 'TLS-Handshake fehlgeschlagen';
    }
    if ($out['code'] === null && stripos($resp, 'Verbindung fehlgeschlagen') !== false) {
        $out['reason'] = 'Mailserver nicht erreichbar (Verbindung/Timeout)';
    }
    return $out;
}

/** WHERE-Fragment für "fehlgeschlagen" — identisch zum Monitor. */
const MF_FAIL_COND = "(smtp_response IS NULL OR smtp_response LIKE '%FEHLER%' OR smtp_response LIKE '%kein Response%')";

/** Interne Domains (herzstiftung.de / objectix.de, inkl. Subdomains) — gelten NICHT als extern. */
const MF_INTERNAL_DOMAINS = ['herzstiftung.de', 'objectix.de'];

/** true, wenn die Adresse ein externer Empfänger (Nutzer/Mitglied) ist — nicht herzstiftung/objectix. */
function mfIsExternal(?string $addr): bool
{
    $a  = strtolower(trim((string)$addr));
    $at = strrpos($a, '@');
    if ($at === false) return false;
    $domain = substr($a, $at + 1);
    if ($domain === '') return false;
    foreach (MF_INTERNAL_DOMAINS as $int) {
        if ($domain === $int || str_ends_with($domain, '.' . $int)) return false;
    }
    return true;
}

/**
 * Stufen des SMTP-Dialogs in ihrer natürlichen Reihenfolge — Grundlage für die
 * grafische Mailfluss-Darstellung. `systemic` = Fehler in dieser Phase betrifft
 * potenziell ALLE Mails (Verbindung/Auth/Absender), nicht nur eine Adresse.
 * Die Keys entsprechen exakt den von mfSmtpExplain() gelieferten Stage-Werten.
 */
function mfFlowStages(): array
{
    return [
        ['key' => 'CONNECT',   'label' => 'Verbindung',  'systemic' => true],
        ['key' => 'GREETING',  'label' => 'Begrüßung',   'systemic' => true],
        ['key' => 'EHLO',      'label' => 'EHLO',        'systemic' => true],
        ['key' => 'STARTTLS',  'label' => 'TLS',         'systemic' => true],
        ['key' => 'AUTH',      'label' => 'Auth',        'systemic' => true],
        ['key' => 'MAIL FROM', 'label' => 'Absender',    'systemic' => true],
        ['key' => 'RCPT TO',   'label' => 'Empfänger',   'systemic' => false],
        ['key' => 'DATA',      'label' => 'Übertragung', 'systemic' => false],
    ];
}

// Resent-Status liegt in der DB (Tabelle mail_resent) → deploymentübergreifend
// (alle Instanzen an derselben Datenbank teilen sich die Markierung).
// Die frühere dateibasierte Ablage wird einmalig in die DB migriert.
const MF_RESENT_FILE = __DIR__ . '/data/mail_resent.json';

/** Legt die Tabelle für erneut versendete Mails an (idempotent, einmal pro Request). */
function mfEnsureResentTable(PDO $db): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS mail_resent (
                mail_id   INT UNSIGNED NOT NULL PRIMARY KEY,
                resent_at DATETIME     NOT NULL,
                resent_by VARCHAR(190) NULL,
                ok        TINYINT(1)   NOT NULL DEFAULT 0
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        mfMigrateResentFile($db);
        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** Einmalige Übernahme einer alten data/mail_resent.json in die DB (danach umbenannt). */
function mfMigrateResentFile(PDO $db): void
{
    if (!is_readable(MF_RESENT_FILE)) return;
    $j = json_decode((string)@file_get_contents(MF_RESENT_FILE), true);
    if (is_array($j)) {
        foreach ($j as $mid => $info) {
            $id = (int)$mid;
            if ($id <= 0) continue;
            mfWriteResent($db, $id, (string)($info['at'] ?? date('Y-m-d H:i:s')), (string)($info['by'] ?? ''), !empty($info['ok']));
        }
    }
    @rename(MF_RESENT_FILE, MF_RESENT_FILE . '.migrated');
}

/** Interner Upsert eines Resent-Eintrags. */
function mfWriteResent(PDO $db, int $id, string $at, string $by, bool $ok): void
{
    $st = $db->prepare(
        "INSERT INTO mail_resent (mail_id, resent_at, resent_by, ok)
         VALUES (:id, :at, :by, :ok)
         ON DUPLICATE KEY UPDATE resent_at = VALUES(resent_at), resent_by = VALUES(resent_by), ok = VALUES(ok)"
    );
    $st->execute([':id' => $id, ':at' => $at, ':by' => mb_substr($by, 0, 190), ':ok' => $ok ? 1 : 0]);
}

/** Merkt sich eine erneut versendete (angestoßene) Mail-ID (deploymentübergreifend in der DB). */
function mfMarkResent(PDO $db, int $id, bool $ok): void
{
    try {
        if (!mfEnsureResentTable($db)) return;
        mfWriteResent($db, $id, date('Y-m-d H:i:s'), (string)($_SESSION['admin_user'] ?? 'admin'), $ok);
    } catch (Throwable $e) { /* nicht kritisch für den Versand */ }
}

/** Liefert Resent-Infos [ (int)mail_id => ['at','by','ok'] ] für die angegebenen IDs. */
function mfResentFor(PDO $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
    if (!$ids || !mfEnsureResentTable($db)) return [];
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT mail_id, resent_at, resent_by, ok FROM mail_resent WHERE mail_id IN ($in)");
        $st->execute($ids);
        $out = [];
        foreach ($st as $row) {
            $out[(int)$row['mail_id']] = [
                'at' => $row['resent_at'], 'by' => $row['resent_by'], 'ok' => (int)$row['ok'] === 1,
            ];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/** Versendet eine gespeicherte Mail erneut. Gibt [ok(bool), meldung(string)] zurück. */
function mfResendOne(PDO $db, int $id): array
{
    $st = $db->prepare("SELECT id, address, subject, content FROM mailer WHERE id = :id LIMIT 1");
    $st->execute([':id' => $id]);
    $mail = $st->fetch(PDO::FETCH_ASSOC);
    if (!$mail) return [false, "#$id nicht gefunden"];

    $to      = trim((string)($mail['address'] ?? ''));
    $subject = (string)($mail['subject'] ?? '');
    $content = (string)($mail['content'] ?? '');

    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return [false, "#$id: ungültige Empfängeradresse"];
    if ($subject === '' || $content === '')                    return [false, "#$id: Betreff oder Inhalt fehlt"];

    $mailer = new SmtpMailer();
    $source = 'mail_failures/resend | ' . ($_SESSION['admin_user'] ?? 'admin') . ' | origin:' . (int)$mail['id'];
    $ok     = $mailer->sendAndLog($db, $to, $subject, $content, $source);
    if ($ok) return [true, "$to (#$id)"];

    $errs = $mailer->getErrors();
    return [false, "$to (#$id): " . ($errs ? implode('; ', $errs) : 'SMTP-Versand fehlgeschlagen')];
}

// ── Resend-Handler (POST) ──────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';
if (($action === 'resend' || $action === 'resend_bulk') && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Redirect-Ziel aus einem query-sicheren Zeichensatz (schützt vor Header-Injection)
    $rawReturn = preg_replace('/[^A-Za-z0-9=&_\-]/', '', (string)($_POST['return'] ?? ''));
    $return = 'mail_failures.php' . ($rawReturn !== '' ? '?' . $rawReturn : '');
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiges CSRF-Token.');
        header('Location: ' . $return); exit;
    }

    $ids = [];
    if ($action === 'resend') {
        $ids = [(int)($_POST['id'] ?? 0)];
    } else {
        foreach ((array)($_POST['ids'] ?? []) as $v) { $iv = (int)$v; if ($iv > 0) $ids[] = $iv; }
    }
    $ids = array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));

    if (!$ids) {
        setFlash('warning', 'Keine Mail zum erneuten Versand ausgewählt.');
        header('Location: ' . $return); exit;
    }

    try {
        $db = getDb();
        $alreadyResent = mfResentFor($db, $ids);
        $ok = 0; $fail = 0; $skipped = 0; $failMsgs = [];
        foreach ($ids as $id) {
            // Doppelversand-Schutz: bereits angestoßene IDs nicht erneut senden
            if (isset($alreadyResent[$id])) { $skipped++; continue; }
            [$success, $msg] = mfResendOne($db, $id);
            mfMarkResent($db, $id, $success);
            if ($success) { $ok++; } else { $fail++; if (count($failMsgs) < 8) $failMsgs[] = $msg; }
        }
        $skipNote = $skipped > 0 ? " ($skipped bereits zuvor versendet, übersprungen)" : '';
        if ($ok === 0 && $fail === 0 && $skipped > 0) {
            setFlash('info', "Nichts gesendet: alle ausgewählten Mails wurden bereits zuvor erneut versendet.");
        } elseif ($ok > 0 && $fail === 0) {
            setFlash('success', ($ok === 1 ? 'Mail wurde erneut gesendet.' : "$ok Mails wurden erneut gesendet.") . $skipNote);
        } elseif ($ok > 0) {
            setFlash('warning', "$ok Mail(s) erneut gesendet, $fail fehlgeschlagen{$skipNote}: " . implode(' · ', $failMsgs));
        } else {
            setFlash('danger', "Erneuter Versand fehlgeschlagen ($fail){$skipNote}: " . implode(' · ', $failMsgs));
        }
    } catch (Throwable $e) {
        setFlash('danger', 'Erneuter Versand fehlgeschlagen: ' . $e->getMessage());
    }
    header('Location: ' . $return); exit;
}

// ── Zeitfilter ─────────────────────────────────────────────────────────────────
$today     = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
// Standard-Zeitraum: gestern + heute
$fromRaw   = (string)($_GET['from'] ?? $yesterday);
$toRaw     = (string)($_GET['to']   ?? $today);
$vd = fn($s) => (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1);
$from = $vd($fromRaw) ? $fromRaw : $yesterday;
$to   = $vd($toRaw)   ? $toRaw   : $today;
if ($from > $to) { [$from, $to] = [$to, $from]; }
$onlySystemic = ($_GET['scope'] ?? '') === 'systemic';
// Standard: nur externe Empfänger; explizit mit ext=0 abschaltbar
$onlyExternal = ($_GET['ext'] ?? '1') !== '0';
// Phasen-Filter aus der Mailfluss-Grafik: gültige Stage-Keys + 'NONE' (Fehler ohne Phase)
$stageFilter    = (string)($_GET['stage'] ?? '');
$allowedStages  = array_merge(array_column(mfFlowStages(), 'key'), ['NONE']);
if (!in_array($stageFilter, $allowedStages, true)) $stageFilter = '';

// Aktuelle Filter zentral halten; mfUrl() erzeugt Links, die die Filter erhalten
// (Wert null in $overrides entfernt den jeweiligen Parameter).
$curFilters = ['from' => $from, 'to' => $to, 'ext' => $onlyExternal ? '1' : '0'];
if ($onlySystemic) $curFilters['scope'] = 'systemic';
if ($stageFilter !== '') $curFilters['stage'] = $stageFilter;
$mfUrl = function (array $overrides = []) use ($curFilters): string {
    $p = array_filter(array_merge($curFilters, $overrides), fn($v) => $v !== null);
    return '?' . http_build_query($p);
};
$returnQs = http_build_query($curFilters);

// ── Daten laden ────────────────────────────────────────────────────────────────
$dbErr = null; $rows = []; $resentSet = []; $stats = ['total'=>0,'systemic'=>0,'recipient'=>0,'recips'=>0];
// Mailfluss-Zähler: fehlgeschlagene Mails je SMTP-Phase (+ ohne erkennbare Phase)
$stageCounts  = array_fill_keys(array_column(mfFlowStages(), 'key'), 0);
$noStageCount = 0;
try {
    $db  = getDb();
    $sql = "SELECT id, timestamp, address, subject, smtp_response
            FROM mailer
            WHERE DATE(timestamp) BETWEEN :from AND :to
              AND " . MF_FAIL_COND . "
            ORDER BY timestamp DESC, id DESC
            LIMIT 2000";
    $st = $db->prepare($sql);
    $st->execute([':from' => $from, ':to' => $to]);
    $recips   = [];
    $flowKeys = array_column(mfFlowStages(), 'key');
    foreach ($st as $r) {
        $exp = mfSmtpExplain($r['smtp_response'] ?? null);
        if ($onlySystemic && $exp['scope'] !== 'systemic') continue;
        if ($onlyExternal && !mfIsExternal($r['address'] ?? null)) continue;

        // Mailfluss-Verteilung: bewusst VOR dem Phasen-Filter zählen, damit das
        // Diagramm stets alle Phasen zeigt und als Drilldown-Navigation dient.
        $sk = $exp['stage'] ?? null;
        if ($sk !== null && in_array($sk, $flowKeys, true)) { $stageCounts[$sk]++; }
        else                                                { $noStageCount++;    }

        // Phasen-Filter (Klick in der Grafik) wirkt nur auf Tabelle + KPIs
        if ($stageFilter !== '') {
            if ($stageFilter === 'NONE' && $sk !== null)       continue;
            if ($stageFilter !== 'NONE' && $sk !== $stageFilter) continue;
        }

        $r['exp'] = $exp;
        $rows[] = $r;
        $stats['total']++;
        if ($exp['scope'] === 'systemic') $stats['systemic']++; else $stats['recipient']++;
        if (!empty($r['address'])) $recips[strtolower(trim((string)$r['address']))] = true;
    }
    $stats['recips'] = count($recips);
    $resentSet = mfResentFor($db, array_map(fn($r) => (int)$r['id'], $rows));
} catch (Throwable $e) {
    $dbErr = $e->getMessage();
}

$scopeBadge = function(string $scope): string {
    if ($scope === 'systemic') return '<span class="badge bg-danger">systemisch</span>';
    if ($scope === 'recipient') return '<span class="badge bg-warning text-dark">Empfänger</span>';
    return '<span class="badge bg-secondary">unklar</span>';
};

layoutStart('Fehlgeschlagene Mails', 'mail_failures', 'mitglieder');
?>
<style>
    .mf-card { background:#fff; border:1px solid #e6e8eb; border-radius:10px; padding:1rem 1.25rem; }
    .mf-kpi { font-size:1.6rem; font-weight:700; line-height:1; }
    .mf-kpi-label { font-size:.72rem; text-transform:uppercase; letter-spacing:.05em; color:#8a9099; }
    .mf-table td { vertical-align:middle; }
    .mf-raw { font-family:monospace; font-size:.72rem; white-space:pre-wrap; word-break:break-word;
              background:#f5f6f7; border-radius:6px; padding:.5rem .6rem; max-height:220px; overflow:auto; }
    .mf-sub { max-width:340px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .mf-reason { font-size:.82rem; }

    /* Grafischer Mailfluss (SMTP-Pipeline) */
    .mf-flow { display:flex; align-items:stretch; gap:.35rem; overflow-x:auto; padding:.25rem .1rem .5rem; }
    .mf-node { flex:0 0 auto; min-width:72px; text-decoration:none; display:flex; flex-direction:column;
               align-items:center; justify-content:center; gap:.2rem; padding:.5rem .45rem; border-radius:9px;
               border:1px solid #e6e8eb; background:#fbfcfd; color:#6b7280; transition:box-shadow .12s, border-color .12s; }
    .mf-node:hover { border-color:#c7ccd1; box-shadow:0 1px 5px rgba(0,0,0,.07); }
    .mf-node-count { font-size:1.15rem; font-weight:700; line-height:1; }
    .mf-node-label { font-size:.66rem; text-transform:uppercase; letter-spacing:.03em; text-align:center; line-height:1.06; }
    .mf-node.is-zero { opacity:.5; }
    .mf-node.is-sys  { border-color:#f1c0c0; background:#fdf2f2; color:#b02a37; }
    .mf-node.is-sys  .mf-node-count { color:#b02a37; }
    .mf-node.is-rcpt { border-color:#f3d9a8; background:#fff8ec; color:#9a6a00; }
    .mf-node.is-rcpt .mf-node-count { color:#9a6a00; }
    .mf-node.is-active { outline:2px solid #0d6efd; outline-offset:1px; }
    .mf-arrow { display:flex; align-items:center; color:#c2c7cd; font-size:.85rem; }
    .mf-arrow.mf-zone { border-left:2px dashed #d7dbe0; margin-left:.15rem; padding-left:.35rem; }
    .mf-dot { display:inline-block; width:10px; height:10px; border-radius:50%; vertical-align:middle; margin-right:.25rem; }
    .mf-dot-sys  { background:#d9534f; }
    .mf-dot-rcpt { background:#e0a200; }
</style>

<div class="d-flex flex-wrap gap-2 align-items-end mb-3">
    <form method="GET" class="d-flex flex-wrap gap-2 align-items-end">
        <div>
            <label class="mf-kpi-label d-block mb-1">Von</label>
            <input type="date" name="from" value="<?= e($from) ?>" class="form-control form-control-sm">
        </div>
        <div>
            <label class="mf-kpi-label d-block mb-1">Bis</label>
            <input type="date" name="to" value="<?= e($to) ?>" class="form-control form-control-sm">
        </div>
        <?php if ($onlySystemic): ?><input type="hidden" name="scope" value="systemic"><?php endif; ?>
        <?php if ($stageFilter !== ''): ?><input type="hidden" name="stage" value="<?= e($stageFilter) ?>"><?php endif; ?>
        <input type="hidden" name="ext" value="<?= $onlyExternal ? '1' : '0' ?>">
        <button class="btn btn-primary btn-sm"><i class="bi bi-funnel me-1"></i>Anwenden</button>
    </form>
    <div class="btn-group btn-group-sm" role="group">
        <a class="btn btn-outline-secondary <?= ($from===$yesterday && $to===$today) ? 'active' : '' ?>"
           href="<?= e($mfUrl(['from'=>$yesterday,'to'=>$today])) ?>">Gestern + heute</a>
        <a class="btn btn-outline-secondary <?= ($from===$yesterday && $to===$yesterday) ? 'active' : '' ?>"
           href="<?= e($mfUrl(['from'=>$yesterday,'to'=>$yesterday])) ?>">Gestern</a>
        <a class="btn btn-outline-secondary <?= ($from===$today && $to===$today) ? 'active' : '' ?>"
           href="<?= e($mfUrl(['from'=>$today,'to'=>$today])) ?>">Heute</a>
        <a class="btn btn-outline-secondary" href="<?= e($mfUrl(['from'=>date('Y-m-d', strtotime('-6 days')),'to'=>$today])) ?>">7 Tage</a>
        <a class="btn btn-outline-secondary" href="<?= e($mfUrl(['from'=>date('Y-m-d', strtotime('-29 days')),'to'=>$today])) ?>">30 Tage</a>
    </div>

    <?php if ($onlyExternal): ?>
        <a class="btn btn-primary btn-sm" href="<?= e($mfUrl(['ext'=>'0'])) ?>"
           title="Filter aufheben — auch interne Adressen (herzstiftung.de / objectix.de) zeigen">
            <i class="bi bi-people-fill me-1"></i>nur externe Mails: an<i class="bi bi-x-lg ms-2"></i></a>
    <?php else: ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?= e($mfUrl(['ext'=>'1'])) ?>"
           title="Nur Mails an Nutzer/Mitglieder — herzstiftung.de &amp; objectix.de ausblenden">
            <i class="bi bi-people me-1"></i>nur externe Mails anzeigen</a>
    <?php endif; ?>

    <?php if ($onlySystemic): ?>
        <a class="btn btn-outline-danger btn-sm" href="<?= e($mfUrl(['scope'=>null])) ?>">
            <i class="bi bi-x-circle me-1"></i>Filter „nur systemisch" aus</a>
    <?php endif; ?>
    <a class="btn btn-outline-secondary btn-sm ms-auto" href="mailer_monitor.php" title="Live-Feed aller Mails">
        <i class="bi bi-envelope me-1"></i>Mailer-Monitor</a>
</div>

<?php if ($dbErr !== null): ?>
    <div class="alert alert-danger"><i class="bi bi-database-x me-2"></i>Datenbank nicht erreichbar: <?= e($dbErr) ?></div>
<?php else: ?>

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3"><div class="mf-card">
        <div class="mf-kpi"><?= (int)$stats['total'] ?></div>
        <div class="mf-kpi-label">Fehlgeschlagen</div></div></div>
    <div class="col-6 col-md-3"><div class="mf-card">
        <div class="mf-kpi text-danger"><?= (int)$stats['systemic'] ?></div>
        <div class="mf-kpi-label">Systemisch</div></div></div>
    <div class="col-6 col-md-3"><div class="mf-card">
        <div class="mf-kpi text-warning"><?= (int)$stats['recipient'] ?></div>
        <div class="mf-kpi-label">Empfängerspezifisch</div></div></div>
    <div class="col-6 col-md-3"><div class="mf-card">
        <div class="mf-kpi"><?= (int)$stats['recips'] ?></div>
        <div class="mf-kpi-label">Betroffene Adressen</div></div></div>
</div>

<?php
// ── Grafischer Mailfluss: SMTP-Dialog als Pipeline, Anzahl Fehler je Phase ──────
$flowStages = mfFlowStages();
$flowTotal  = array_sum($stageCounts) + $noStageCount;
if ($flowTotal > 0):
?>
<div class="mf-card mf-flow-card mb-3">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
        <div>
            <span class="fw-semibold"><i class="bi bi-diagram-3 me-1"></i>Mailfluss – wo die Zustellung abbricht</span>
            <span class="text-muted small ms-2 d-none d-md-inline">SMTP-Dialog von der Verbindung bis zur Übertragung · Zahl = fehlgeschlagene Mails je Phase · Klick filtert die Liste</span>
        </div>
        <?php if ($stageFilter !== ''): ?>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e($mfUrl(['stage'=>null])) ?>">
                <i class="bi bi-x-circle me-1"></i>Phasen-Filter aus</a>
        <?php endif; ?>
    </div>

    <div class="mf-flow">
        <?php if ($noStageCount > 0): $act = ($stageFilter === 'NONE'); ?>
            <a class="mf-node is-sys <?= $act ? 'is-active' : '' ?>"
               href="<?= e($mfUrl(['stage' => $act ? null : 'NONE'])) ?>"
               title="Fehler ohne erkennbare Phase – meist keine Server-Antwort / Timeout (systemisch)">
                <span class="mf-node-count"><?= (int)$noStageCount ?></span>
                <span class="mf-node-label">kein<br>Response</span>
            </a>
            <span class="mf-arrow"><i class="bi bi-chevron-right"></i></span>
        <?php endif; ?>

        <?php foreach ($flowStages as $i => $stg):
            $key  = $stg['key'];
            $c    = (int)($stageCounts[$key] ?? 0);
            $act  = ($stageFilter === $key);
            $cls  = $c > 0 ? ($stg['systemic'] ? 'is-sys' : 'is-rcpt') : 'is-zero';
            $zone = ($i < count($flowStages) - 1) && $stg['systemic'] && !$flowStages[$i + 1]['systemic'];
        ?>
            <a class="mf-node <?= $cls ?> <?= $act ? 'is-active' : '' ?>"
               href="<?= e($mfUrl(['stage' => $act ? null : $key])) ?>"
               title="<?= e($stg['label']) ?> – <?= $c ?> fehlgeschlagen<?= $c > 0 ? ' (Filter anwenden)' : '' ?>">
                <span class="mf-node-count"><?= $c ?></span>
                <span class="mf-node-label"><?= e($stg['label']) ?></span>
            </a>
            <?php if ($i < count($flowStages) - 1): ?>
                <span class="mf-arrow <?= $zone ? 'mf-zone' : '' ?>"
                      <?= $zone ? 'title="Grenze: systemisch → empfängerspezifisch"' : '' ?>>
                    <i class="bi bi-chevron-right"></i></span>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <div class="mf-flow-legend small text-muted mt-2">
        <span class="mf-dot mf-dot-sys"></span> systemisch (Verbindung/Auth/Absender – betrifft potenziell alle Mails)
        <span class="mf-dot mf-dot-rcpt ms-3"></span> empfängerspezifisch (Empfänger/Übertragung)
    </div>
</div>
<?php endif; ?>

<?php if ($stats['systemic'] > 0 && !$onlySystemic): ?>
    <div class="alert alert-danger d-flex align-items-center">
        <i class="bi bi-exclamation-octagon-fill me-2 fs-5"></i>
        <div><strong><?= (int)$stats['systemic'] ?> systemische Fehler</strong> (Verbindung/Auth/Absender) betreffen
             potenziell <em>alle</em> Mails, nicht nur die einzelne Adresse — meist die eigentliche Ursache eines Ausfalls.
             <a href="<?= e($mfUrl(['scope'=>'systemic'])) ?>" class="alert-link">Nur systemische zeigen</a>.</div>
    </div>
<?php endif; ?>

<?php if (!$rows): ?>
    <div class="mf-card text-center text-muted py-5">
        <i class="bi bi-check-circle fs-3 d-block mb-2 text-success"></i>
        Keine fehlgeschlagenen Mails im Zeitraum <?= e($from) ?> – <?= e($to) ?><?= $onlyExternal ? ' (nur externe Empfänger)' : '' ?><?= $stageFilter !== '' ? ' in der gewählten Phase' : '' ?>.
        <?php if ($stageFilter !== '' && $flowTotal > 0): ?>
            <div class="mt-2"><a href="<?= e($mfUrl(['stage'=>null])) ?>">Phasen-Filter aufheben</a>, um alle Phasen zu sehen.</div>
        <?php endif; ?>
    </div>
<?php else: ?>

<form method="POST" action="mail_failures.php?action=resend_bulk" id="bulkForm"
      onsubmit="return confirm('Ausgewählte Mails erneut senden?');">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="return" value="<?= e($returnQs) ?>">
    <div class="d-flex align-items-center gap-2 mb-2">
        <button type="submit" class="btn btn-primary btn-sm" id="bulkBtn" disabled>
            <i class="bi bi-arrow-repeat me-1"></i>Ausgewählte erneut senden (<span id="selCount">0</span>)</button>
        <span class="text-muted small">Max. 2000 Zeilen angezeigt.</span>
    </div>

    <div class="mf-card p-0">
    <table class="table table-hover table-sm mf-table mb-0 align-middle">
        <thead>
            <tr>
                <th style="width:34px"><input type="checkbox" id="chkAll" class="form-check-input"></th>
                <th>Zeitpunkt</th>
                <th>Empfänger</th>
                <th>Betreff</th>
                <th>Phase</th>
                <th>Umfang</th>
                <th>Ursache</th>
                <th class="text-end">Aktion</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): $exp = $r['exp']; $id = (int)$r['id']; $resent = $resentSet[$id] ?? null; ?>
            <tr class="<?= $resent ? 'table-light text-muted' : '' ?>">
                <td><?php if ($resent): ?>
                        <i class="bi bi-check2-all text-success" title="bereits erneut versendet"></i>
                    <?php else: ?>
                        <input type="checkbox" name="ids[]" value="<?= $id ?>" class="form-check-input rowChk">
                    <?php endif; ?></td>
                <td class="text-nowrap small"><?= e((string)$r['timestamp']) ?></td>
                <td class="small"><?= e((string)($r['address'] ?? '')) ?: '<span class="text-muted">—</span>' ?></td>
                <td class="mf-sub small" title="<?= e((string)($r['subject'] ?? '')) ?>"><?= e((string)($r['subject'] ?? '')) ?></td>
                <td class="small"><?php if ($exp['stage_label']): ?>
                        <span class="badge <?= $exp['scope']==='systemic'?'bg-danger':'bg-secondary' ?>"><?= e($exp['stage_label']) ?></span>
                    <?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
                <td><?= $scopeBadge($exp['scope']) ?></td>
                <td class="mf-reason">
                    <?= e($exp['reason']) ?>
                    <?php if ($exp['code'] || $exp['enhanced']): ?>
                        <span class="text-muted">(<?= e(trim(($exp['code'] ? $exp['code'] : '') . ' ' . ($exp['enhanced'] ?? ''))) ?>)</span>
                    <?php endif; ?>
                    <?php if (trim((string)$exp['detail']) !== ''): ?>
                        <a class="ms-1 text-decoration-none small" data-bs-toggle="collapse" href="#raw<?= $id ?>"
                           title="SMTP-Rohdialog"><i class="bi bi-chevron-down"></i></a>
                        <div class="collapse" id="raw<?= $id ?>"><div class="mf-raw mt-1"><?= e((string)$exp['detail']) ?></div></div>
                    <?php endif; ?>
                </td>
                <td class="text-end">
                    <?php if ($resent): ?>
                        <span class="badge <?= !empty($resent['ok']) ? 'bg-success' : 'bg-secondary' ?>"
                              title="Erneut versendet am <?= e((string)($resent['at'] ?? '')) ?> von <?= e((string)($resent['by'] ?? '')) ?><?= empty($resent['ok']) ? ' — Versuch schlug fehl' : '' ?>">
                            <i class="bi bi-check2-all me-1"></i>erneut versendet</span>
                    <?php else: ?>
                        <button type="submit" form="single<?= $id ?>" class="btn btn-outline-primary btn-sm"
                                title="Diese Mail erneut senden"><i class="bi bi-arrow-repeat"></i></button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</form>

<?php /* Einzel-Resend-Formulare (außerhalb des Bulk-Forms, damit kein verschachteltes <form>) */ ?>
<?php foreach ($rows as $r): $id = (int)$r['id']; if (isset($resentSet[$id])) continue; ?>
    <form method="POST" action="mail_failures.php?action=resend" id="single<?= $id ?>" class="d-none"
          onsubmit="return confirm('Diese Mail erneut senden?');">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="return" value="<?= e($returnQs) ?>">
    </form>
<?php endforeach; ?>

<?php endif; /* rows */ ?>
<?php endif; /* dbErr */ ?>

<?php
layoutEnd(<<<'JS'
(function () {
    var chkAll = document.getElementById('chkAll');
    var boxes  = Array.prototype.slice.call(document.querySelectorAll('.rowChk'));
    var btn    = document.getElementById('bulkBtn');
    var cnt    = document.getElementById('selCount');
    function refresh() {
        var n = boxes.filter(function (b) { return b.checked; }).length;
        if (cnt) cnt.textContent = n;
        if (btn) btn.disabled = n === 0;
        if (chkAll) chkAll.checked = n > 0 && n === boxes.length;
    }
    if (chkAll) chkAll.addEventListener('change', function () {
        boxes.forEach(function (b) { b.checked = chkAll.checked; });
        refresh();
    });
    boxes.forEach(function (b) { b.addEventListener('change', refresh); });
    refresh();
})();
JS);
