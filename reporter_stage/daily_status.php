<?php
/**
 * daily_status.php — Täglicher Status-Report per HTML-Mail + Monitoring-Seite
 *
 * Zwei Betriebsarten:
 *
 *   CLI  (von der Server-Crontab aufgerufen):
 *       php daily_status.php [datum] [debug]
 *         datum : YYYY-MM-DD  (Default: gestern)
 *         debug : 1 = Testmodus → Versand nur an schramm@objectix.de
 *       Beispiel (täglich 06:00 via crontab):
 *         0 6 * * *  php /pfad/daily_status.php >> .../aggregated.log 2>&1
 *
 *   Web  (Admin-Seite, in der Sidebar unter „System"):
 *       - Live-Vorschau des Reports
 *       - Empfänger bearbeiten (gespeichert in properties.daily_status_email)
 *       - „Jetzt senden" (CSRF-geschützt)
 *       - Letzter Lauf (aus logbook)
 *
 * Inhalt: SSL-Check, Bestellungen Vortag, neue User, Sprechstunde, Mails nach Status.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/ssl_check.php';

const DAILY_STATUS_JOB         = 'daily_status';
const DAILY_STATUS_DEFAULT_TO  = 'schramm@objectix.de';
const DAILY_STATUS_PROP_KEY    = 'daily_status_email';

// =============================================================================
// EMPFÄNGER-VERWALTUNG (properties-Tabelle)
// =============================================================================

/** Liest die konfigurierten Empfänger als Array. Fällt auf den Default zurück. */
function dailyStatusRecipients(PDO $db): array {
    $raw = '';
    try {
        $stmt = $db->prepare("SELECT valuex FROM properties WHERE keyx = :k LIMIT 1");
        $stmt->execute([':k' => DAILY_STATUS_PROP_KEY]);
        $raw = (string)($stmt->fetchColumn() ?: '');
    } catch (\Throwable) {
        // properties evtl. nicht vorhanden → Default
    }
    if (trim($raw) === '') {
        $raw = DAILY_STATUS_DEFAULT_TO;
    }
    return parseEmailList($raw);
}

/** Speichert die Empfängerliste (als kommaseparierten String). */
function setDailyStatusRecipients(PDO $db, string $value): void {
    $clean = implode(', ', parseEmailList($value));
    if ($clean === '') $clean = DAILY_STATUS_DEFAULT_TO;

    $chk = $db->prepare("SELECT COUNT(*) FROM properties WHERE keyx = :k");
    $chk->execute([':k' => DAILY_STATUS_PROP_KEY]);
    if ((int)$chk->fetchColumn() > 0) {
        $db->prepare("UPDATE properties SET valuex = :v WHERE keyx = :k")
           ->execute([':v' => $clean, ':k' => DAILY_STATUS_PROP_KEY]);
    } else {
        $db->prepare("INSERT INTO properties (keyx, valuex) VALUES (:k, :v)")
           ->execute([':k' => DAILY_STATUS_PROP_KEY, ':v' => $clean]);
    }
}

/** Zerlegt einen Freitext (Komma/Semikolon/Whitespace) in valide E-Mail-Adressen. */
function parseEmailList(string $raw): array {
    $parts = preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out   = [];
    foreach ($parts as $p) {
        if (filter_var($p, FILTER_VALIDATE_EMAIL)) {
            $out[strtolower($p)] = $p; // dedupliziert case-insensitiv
        }
    }
    return array_values($out);
}

// =============================================================================
// DATENERHEBUNG
// =============================================================================

/**
 * Klassifiziert eine mailer.smtp_response in 'delivered'|'temp'|'fail'|'unknown'.
 * Repliziert exakt die Logik aus mailer_monitor.php::smtpStatusBadge(),
 * damit die Zahlen mit dem Mailer-Monitor übereinstimmen.
 */
function classifyMailerResponse(?string $resp): string {
    if ($resp === null || trim($resp) === '') return 'unknown';
    if (preg_match('/erhalten[:\s]+(\d{3})/i', $resp, $m)) {
        $code = (int)$m[1];
    } elseif (preg_match('/\b([2-5]\d{2})\b/', $resp, $m)) {
        $code = (int)$m[1];
    } else {
        return 'unknown';
    }
    if ($code >= 200 && $code < 300) return 'delivered';
    if ($code >= 400 && $code < 500) return 'temp';
    if ($code >= 500)                return 'fail';
    return 'unknown';
}

/**
 * Sammelt alle Kennzahlen für einen Kalendertag ($date = YYYY-MM-DD).
 * Jede Teilabfrage ist gekapselt: schlägt eine fehl, wird nur ihr 'error'
 * gesetzt, der Rest des Reports bleibt nutzbar.
 */
function buildDailyStatusReport(PDO $db, string $date): array {
    $start = $date . ' 00:00:00';
    $end   = date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';

    // ── Bestellungen (z2): eine Bestellung = mehrere Zeilen mit gleicher identifikation ──
    $orders = ['count' => 0, 'lines' => 0, 'error' => null];
    try {
        $stmt = $db->prepare(
            "SELECT COUNT(DISTINCT identifikation) AS orders, COUNT(*) AS lines_cnt
             FROM z2 WHERE `timestamp` >= :s AND `timestamp` < :e"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        $row = $stmt->fetch() ?: [];
        $orders['count'] = (int)($row['orders'] ?? 0);
        $orders['lines'] = (int)($row['lines_cnt'] ?? 0);
    } catch (\Throwable $ex) {
        $orders['error'] = $ex->getMessage();
    }

    // ── Neue User (user.timestamp) ──
    $users = ['count' => 0, 'error' => null];
    try {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM user WHERE `timestamp` >= :s AND `timestamp` < :e"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        $users['count'] = (int)$stmt->fetchColumn();
    } catch (\Throwable $ex) {
        $users['error'] = $ex->getMessage();
    }

    // ── Sprechstunden-Anfragen (consultation.created_at) ──
    $consult = ['count' => 0, 'error' => null];
    try {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM consultation WHERE created_at >= :s AND created_at < :e"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        $consult['count'] = (int)$stmt->fetchColumn();
    } catch (\Throwable $ex) {
        $consult['error'] = $ex->getMessage();
    }

    // ── Verschickte Mails nach Status (mailer.smtp_response in PHP klassifiziert) ──
    $mails = ['delivered' => 0, 'temp' => 0, 'fail' => 0, 'unknown' => 0, 'total' => 0, 'error' => null];
    try {
        $stmt = $db->prepare(
            "SELECT smtp_response FROM mailer WHERE `timestamp` >= :s AND `timestamp` < :e"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        while (($resp = $stmt->fetchColumn()) !== false) {
            $mails[classifyMailerResponse($resp === null ? null : (string)$resp)]++;
            $mails['total']++;
        }
    } catch (\Throwable $ex) {
        $mails['error'] = $ex->getMessage();
    }

    // ── SSL-Check (frische Prüfung aller Domains) ──
    $ssl = null;
    try {
        $results = checkAllCerts();
        saveSslCache($results); // füttert auch den Web-Monitor-Cache
        $ssl = sslSummary($results);
    } catch (\Throwable $ex) {
        $ssl = ['error' => $ex->getMessage()];
    }

    return [
        'date'         => $date,
        'date_de'      => date('d.m.Y', strtotime($date)),
        'generated_at' => date('Y-m-d H:i:s'),
        'orders'       => $orders,
        'users'        => $users,
        'consultations'=> $consult,
        'mails'        => $mails,
        'ssl'          => $ssl,
    ];
}

// =============================================================================
// HTML-RENDERING (E-Mail-tauglich, alle Styles inline)
// =============================================================================

function renderDailyStatusHtml(array $r): string {
    $dateDe = e($r['date_de']);
    $gen    = e($r['generated_at']);

    // KPI-Kacheln
    $kpi = function (string $label, string $value, string $sub = '') {
        $subHtml = $sub !== '' ? '<div style="font-size:12px;color:#888;margin-top:2px;">' . $sub . '</div>' : '';
        return '<td style="padding:0 6px;width:33.33%;vertical-align:top;">'
            . '<div style="background:#f8f9fa;border:1px solid #e9ecef;border-radius:10px;padding:16px;text-align:center;">'
            . '<div style="font-size:30px;font-weight:700;color:#C8001A;line-height:1.1;">' . $value . '</div>'
            . '<div style="font-size:13px;color:#555;margin-top:4px;">' . $label . '</div>'
            . $subHtml
            . '</div></td>';
    };

    $ordersVal = $r['orders']['error'] ? '–' : (string)$r['orders']['count'];
    $ordersSub = $r['orders']['error']
        ? '<span style="color:#dc3545;">Fehler</span>'
        : $r['orders']['lines'] . ' Positionen';
    $usersVal   = $r['users']['error']   ? '–' : (string)$r['users']['count'];
    $consultVal = $r['consultations']['error'] ? '–' : (string)$r['consultations']['count'];

    $kpiRow = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;margin:0 -6px;">'
        . '<tr>'
        . $kpi('Bestellungen Vortag', $ordersVal, $ordersSub)
        . $kpi('Neue User', $usersVal)
        . $kpi('Sprechstunde', $consultVal)
        . '</tr></table>';

    // Mails nach Status
    $m = $r['mails'];
    if ($m['error']) {
        $mailHtml = '<p style="color:#dc3545;margin:0;">Fehler beim Lesen der Mailer-Tabelle: ' . e($m['error']) . '</p>';
    } else {
        $mailRow = function (string $label, int $count, string $color) use ($m) {
            $pct = $m['total'] > 0 ? round($count / $m['total'] * 100) : 0;
            return '<tr>'
                . '<td style="padding:6px 10px;border-bottom:1px solid #eee;">'
                . '<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' . $color . ';margin-right:8px;"></span>'
                . $label . '</td>'
                . '<td style="padding:6px 10px;border-bottom:1px solid #eee;text-align:right;font-weight:600;">' . $count . '</td>'
                . '<td style="padding:6px 10px;border-bottom:1px solid #eee;text-align:right;color:#888;">' . $pct . '%</td>'
                . '</tr>';
        };
        $mailHtml = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:14px;">'
            . '<tr><th style="text-align:left;padding:6px 10px;border-bottom:2px solid #dee2e6;">Status</th>'
            . '<th style="text-align:right;padding:6px 10px;border-bottom:2px solid #dee2e6;">Anzahl</th>'
            . '<th style="text-align:right;padding:6px 10px;border-bottom:2px solid #dee2e6;">Anteil</th></tr>'
            . $mailRow('Zugestellt (2xx)', $m['delivered'], '#198754')
            . $mailRow('Temp. Fehler (4xx)', $m['temp'], '#fd7e14')
            . $mailRow('Fehler (5xx)', $m['fail'], '#dc3545')
            . $mailRow('Unbekannt', $m['unknown'], '#adb5bd')
            . '<tr><td style="padding:8px 10px;font-weight:700;">Gesamt</td>'
            . '<td style="padding:8px 10px;text-align:right;font-weight:700;">' . $m['total'] . '</td>'
            . '<td style="padding:8px 10px;"></td></tr>'
            . '</table>';
    }

    // SSL
    $ssl = $r['ssl'];
    if (!is_array($ssl) || isset($ssl['error'])) {
        $errMsg  = is_array($ssl) ? ($ssl['error'] ?? 'unbekannt') : 'unbekannt';
        $sslHtml = '<p style="color:#dc3545;margin:0;">SSL-Prüfung fehlgeschlagen: ' . e($errMsg) . '</p>';
    } else {
        $c          = $ssl['counts'];
        $overall    = $ssl['overall'];
        $bannerBg   = $overall === 'success' ? '#d1e7dd' : ($overall === 'warning' ? '#fff3cd' : '#f8d7da');
        $bannerCol  = $overall === 'success' ? '#0a3622' : ($overall === 'warning' ? '#664d03' : '#58151c');
        $bannerText = $overall === 'success'
            ? 'Alle Zertifikate gültig.'
            : ($overall === 'warning' ? 'Einige Zertifikate laufen bald ab.' : 'Kritische Zertifikatsprobleme!');

        $sslHtml = '<div style="background:' . $bannerBg . ';color:' . $bannerCol
            . ';border-radius:8px;padding:10px 14px;font-weight:600;margin-bottom:10px;">' . e($bannerText) . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13px;margin-bottom:8px;">'
            . '<tr style="text-align:center;">'
            . '<td style="padding:6px;"><span style="color:#198754;font-weight:700;font-size:18px;">' . $c['ok'] . '</span><br>OK</td>'
            . '<td style="padding:6px;"><span style="color:#fd7e14;font-weight:700;font-size:18px;">' . $c['warning'] . '</span><br>Warnung</td>'
            . '<td style="padding:6px;"><span style="color:#dc3545;font-weight:700;font-size:18px;">' . $c['critical'] . '</span><br>Kritisch</td>'
            . '<td style="padding:6px;"><span style="color:#6c757d;font-weight:700;font-size:18px;">' . $c['error'] . '</span><br>Fehler</td>'
            . '</tr></table>';

        if (!empty($ssl['problems'])) {
            $rows = '';
            foreach ($ssl['problems'] as $p) {
                $col = $p['kind'] === 'warning' ? '#fd7e14' : '#dc3545';
                $info = $p['kind'] === 'error'
                    ? e($p['note'])
                    : ($p['days'] !== null ? ($p['days'] . ' Tage (' . e($p['note']) . ')') : '');
                $rows .= '<tr>'
                    . '<td style="padding:4px 10px;border-bottom:1px solid #eee;font-family:monospace;font-size:12px;">' . e($p['host']) . '</td>'
                    . '<td style="padding:4px 10px;border-bottom:1px solid #eee;color:' . $col . ';font-size:12px;">' . $info . '</td>'
                    . '</tr>';
            }
            $sslHtml .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">'
                . '<tr><th style="text-align:left;padding:4px 10px;border-bottom:2px solid #dee2e6;font-size:12px;">Domain</th>'
                . '<th style="text-align:left;padding:4px 10px;border-bottom:2px solid #dee2e6;font-size:12px;">Hinweis</th></tr>'
                . $rows . '</table>';
        } else {
            $sslHtml .= '<p style="color:#198754;margin:0;font-size:13px;">Keine auffälligen Domains.</p>';
        }
    }

    $section = function (string $title, string $body) {
        return '<div style="margin:0 0 22px;">'
            . '<h3 style="font-size:15px;color:#333;margin:0 0 10px;border-bottom:2px solid #C8001A;padding-bottom:6px;">' . $title . '</h3>'
            . $body . '</div>';
    };

    return '<!DOCTYPE html><html><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1.0"></head>'
        . '<body style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;background:#f5f5f5;margin:0;padding:20px;">'
        . '<div style="max-width:640px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.08);">'
        . '<div style="background:#C8001A;color:#fff;padding:22px 26px;">'
        . '<h1 style="margin:0;font-size:20px;">Tagesstatus &middot; Deutsche Herzstiftung</h1>'
        . '<p style="margin:6px 0 0;color:#ffd5da;font-size:14px;">Auswertung für <strong>' . $dateDe . '</strong></p>'
        . '</div>'
        . '<div style="padding:26px;">'
        . $section('Kennzahlen Vortag', $kpiRow)
        . $section('Verschickte Mails nach Status', $mailHtml)
        . $section('SSL-Zertifikate', $sslHtml)
        . '</div>'
        . '<div style="background:#f9fafb;padding:14px 26px;font-size:12px;color:#999;border-top:1px solid #eee;">'
        . 'Automatisch erzeugt von daily_status.php am ' . $gen . ' Uhr.'
        . '</div>'
        . '</div></body></html>';
}

// =============================================================================
// VERSAND
// =============================================================================

/**
 * Baut den Report, rendert die Mail und versendet sie an alle Empfänger.
 * Protokolliert das Ergebnis in der logbook-Tabelle.
 * Gibt ['report'=>..., 'html'=>..., 'sent'=>[], 'failed'=>[]] zurück.
 */
function sendDailyStatus(PDO $db, string $date, array $recipients): array {
    $report  = buildDailyStatusReport($db, $date);
    $html    = renderDailyStatusHtml($report);
    $subject = 'DHS Tagesstatus – ' . $report['date_de'];

    $mailer = new SmtpMailer();
    $sent   = [];
    $failed = [];
    foreach ($recipients as $to) {
        // Bewusst KEIN Eintrag in die mailer-Tabelle: die Status-Mail soll die
        // Mail-Statistik des Folgetags nicht selbst verfälschen.
        if ($mailer->send($to, $subject, $html)) {
            $sent[] = $to;
        } else {
            $failed[] = $to;
        }
    }

    $summary = sprintf(
        'Datum %s | Bestellungen %s | Neue User %s | Sprechstunde %s | Mails %d (Z %d/T %d/F %d) | Empfänger ok=%d fehl=%d',
        $report['date'],
        $report['orders']['error'] ? 'ERR' : $report['orders']['count'],
        $report['users']['error'] ? 'ERR' : $report['users']['count'],
        $report['consultations']['error'] ? 'ERR' : $report['consultations']['count'],
        $report['mails']['total'],
        $report['mails']['delivered'], $report['mails']['temp'], $report['mails']['fail'],
        count($sent), count($failed)
    );

    try {
        $db->prepare("INSERT INTO logbook (job, message, full) VALUES (:job, :msg, :full)")
           ->execute([':job' => DAILY_STATUS_JOB, ':msg' => $summary, ':full' => $html]);
    } catch (\Throwable) { /* Logging darf den Versand nicht blockieren */ }

    return ['report' => $report, 'html' => $html, 'sent' => $sent, 'failed' => $failed, 'summary' => $summary];
}

/** Letzter Lauf aus der logbook-Tabelle (für die Monitoring-Seite). */
function dailyStatusLastRun(PDO $db): ?array {
    try {
        $stmt = $db->prepare(
            "SELECT message, timestamp FROM logbook WHERE job = :job ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([':job' => DAILY_STATUS_JOB]);
        return $stmt->fetch() ?: null;
    } catch (\Throwable) {
        return null;
    }
}

// =============================================================================
// CLI-MODUS
// =============================================================================

if (PHP_SAPI === 'cli') {
    $date  = !empty($argv[1]) ? date('Y-m-d', strtotime($argv[1])) : date('Y-m-d', time() - 86400);
    $debug = !empty($argv[2]) ? (int)$argv[2] : 0;

    $db = getDb();
    $recipients = $debug ? [DAILY_STATUS_DEFAULT_TO] : dailyStatusRecipients($db);

    echo "[daily_status] Datum: $date | Debug: $debug | Empfänger: " . implode(', ', $recipients) . "\n";

    $res = sendDailyStatus($db, $date, $recipients);

    echo "[daily_status] " . $res['summary'] . "\n";
    foreach ($res['sent'] as $to)    echo "[daily_status] [OK]   $to\n";
    foreach ($res['failed'] as $to)  echo "[daily_status] [FAIL] $to\n";

    exit(empty($res['failed']) ? 0 : 1);
}

// =============================================================================
// WEB-MODUS (Admin-Seite)
// =============================================================================

require_once __DIR__ . '/layout.php';

requireLogin();
if (!isAdmin()) {
    setFlash('danger', 'Zugang verweigert.');
    header('Location: index.php?action=home');
    exit;
}

$db     = getDb();
$action = $_POST['action'] ?? '';

// ── POST-Handler ──────────────────────────────────────────────────────────────
if ($action !== '') {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiges CSRF-Token.');
        header('Location: daily_status.php');
        exit;
    }

    if ($action === 'save_recipients') {
        $valid = parseEmailList($_POST['recipients'] ?? '');
        if (empty($valid)) {
            setFlash('warning', 'Keine gültige E-Mail-Adresse erkannt – Standard (' . DAILY_STATUS_DEFAULT_TO . ') bleibt aktiv.');
        }
        setDailyStatusRecipients($db, $_POST['recipients'] ?? '');
        setFlash('success', 'Empfänger gespeichert: ' . implode(', ', dailyStatusRecipients($db)));
        header('Location: daily_status.php');
        exit;
    }

    if ($action === 'send_now') {
        $date = !empty($_POST['date']) ? date('Y-m-d', strtotime($_POST['date'])) : date('Y-m-d', time() - 86400);
        $res  = sendDailyStatus($db, $date, dailyStatusRecipients($db));
        if (empty($res['failed'])) {
            setFlash('success', 'Status-Mail für ' . date('d.m.Y', strtotime($date)) . ' versendet an: ' . implode(', ', $res['sent']));
        } else {
            setFlash('danger', 'Versand teilweise fehlgeschlagen. OK: ' . implode(', ', $res['sent'])
                . ' – Fehlgeschlagen: ' . implode(', ', $res['failed']));
        }
        header('Location: daily_status.php');
        exit;
    }
}

// ── Vorschau-Daten ────────────────────────────────────────────────────────────
$previewDate = !empty($_GET['date']) ? date('Y-m-d', strtotime($_GET['date'])) : date('Y-m-d', time() - 86400);
$recipients  = dailyStatusRecipients($db);
$lastRun     = dailyStatusLastRun($db);
$previewHtml = renderDailyStatusHtml(buildDailyStatusReport($db, $previewDate));
$csrf        = csrfToken();

layoutStart('Tagesstatus', 'daily_status', 'cron');
?>

<div class="top-bar">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-envelope-paper-fill me-2" style="color:var(--dhs-red)"></i>Tagesstatus-Report</h4>
        <small class="text-muted">
            Täglicher HTML-Status per E-Mail &bull; SSL, Bestellungen, neue User, Sprechstunde, Mail-Status
        </small>
    </div>
</div>

<div class="row g-4">
    <!-- Linke Spalte: Steuerung -->
    <div class="col-lg-4">
        <!-- Empfänger -->
        <div class="card mb-3">
            <div class="card-header"><i class="bi bi-people-fill me-2"></i>Empfänger</div>
            <div class="card-body">
                <form method="post" action="daily_status.php">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="save_recipients">
                    <label class="form-label small text-muted">Eine oder mehrere Adressen (Komma-getrennt)</label>
                    <textarea name="recipients" class="form-control mb-2" rows="2"
                              placeholder="schramm@objectix.de"><?= e(implode(', ', $recipients)) ?></textarea>
                    <button type="submit" class="btn btn-outline-secondary btn-sm w-100">
                        <i class="bi bi-save me-1"></i>Empfänger speichern
                    </button>
                </form>
            </div>
        </div>

        <!-- Jetzt senden -->
        <div class="card mb-3">
            <div class="card-header"><i class="bi bi-send-fill me-2"></i>Manuell senden</div>
            <div class="card-body">
                <form method="post" action="daily_status.php"
                      onsubmit="return confirm('Status-Mail jetzt an alle Empfänger senden?');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="send_now">
                    <label class="form-label small text-muted">Auswertungstag</label>
                    <input type="date" name="date" class="form-control mb-2" value="<?= e($previewDate) ?>">
                    <button type="submit" class="btn btn-danger btn-sm w-100">
                        <i class="bi bi-envelope-arrow-up me-1"></i>Jetzt senden
                    </button>
                </form>
            </div>
        </div>

        <!-- Status / letzter Lauf -->
        <div class="card mb-3">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>Letzter Lauf</div>
            <div class="card-body">
                <?php if ($lastRun): ?>
                    <div class="small text-muted mb-1">
                        <i class="bi bi-calendar-check me-1"></i><?= e($lastRun['timestamp'] ?? '') ?>
                    </div>
                    <div class="small" style="word-break:break-word;"><?= e($lastRun['message'] ?? '') ?></div>
                <?php else: ?>
                    <div class="text-muted small">Noch kein Lauf protokolliert.</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Cron-Hinweis -->
        <div class="card">
            <div class="card-header"><i class="bi bi-terminal me-2"></i>Zeitsteuerung (Crontab)</div>
            <div class="card-body">
                <p class="small text-muted mb-2">
                    Der tägliche Versand läuft über die Server-Crontab. Status erscheint
                    in der <a href="cron.php">CRON-Übersicht</a>.
                </p>
                <pre class="small mb-0 p-2" style="background:#f5f6f7;border-radius:6px;white-space:pre-wrap;">0 6 * * * php <?= e(__DIR__) ?>/daily_status.php</pre>
            </div>
        </div>
    </div>

    <!-- Rechte Spalte: Vorschau -->
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header d-flex align-items-center justify-content-between">
                <span><i class="bi bi-eye me-2"></i>Vorschau – <?= e(date('d.m.Y', strtotime($previewDate))) ?></span>
                <form method="get" action="daily_status.php" class="d-flex gap-2 align-items-center m-0">
                    <input type="date" name="date" class="form-control form-control-sm" style="width:auto;"
                           value="<?= e($previewDate) ?>" onchange="this.form.submit()">
                </form>
            </div>
            <div class="card-body p-0">
                <iframe title="Vorschau" style="width:100%;height:760px;border:0;background:#f5f5f5;"
                        srcdoc="<?= e($previewHtml) ?>"></iframe>
            </div>
        </div>
        <p class="text-muted small mt-2">
            <i class="bi bi-info-circle me-1"></i>
            Die Vorschau prüft die SSL-Zertifikate live – der Aufbau kann einige Sekunden dauern.
        </p>
    </div>
</div>

<?php
layoutEnd();
