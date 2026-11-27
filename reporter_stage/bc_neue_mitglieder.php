<?php
/**
 * Neue Mitgliederdaten in BC — Liste aller Contacts, die seit einem Stichzeitpunkt
 * in Business Central geändert wurden.
 *
 *  - Standard: letzte 48 Stunden
 *  - Stichzeitpunkt per Hand setzbar (datetime-local)
 *  - "Seit letztem Abruf": nutzt den gespeicherten Wasserzeichen-Zeitpunkt
 *
 * Datengrundlage ist der gemeinsame Live-Helfer bcmlContactsSince() (bevorzugt
 * das stundengenaue Feld systemModifiedAt, Fallback lastDateModified).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/bc_member_lookup.php';
require_once __DIR__ . '/mailer.php';

// ── Cron-Endpunkt (ohne Login, Token-geschützt) ──────────────────────────────
// Aufruf: bc_neue_mitglieder.php?action=cron&token=<BC_CRON_TOKEN>[&since=…][&dry=1]
// Standard-Zeitraum: seit dem letzten Abruf (Wasserzeichen), sonst letzte 48 h.
// Führt den Abgleich aus (Insert/Update, ausser Passwort) und mailt die Zusammenfassung.
if (($_GET['action'] ?? '') === 'cron') {
    header('Content-Type: application/json; charset=utf-8');
    $want = (string)env('BC_CRON_TOKEN');
    $got  = trim((string)($_GET['token'] ?? ''));
    if ($want === '' || $got === '' || !hash_equals($want, $got)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'unauthorized']);
        exit;
    }
    @set_time_limit(600);
    @ini_set('memory_limit', '512M');
    $dry = (($_GET['dry'] ?? '') === '1');

    $sinceRaw = trim((string)($_GET['since'] ?? ''));
    if ($sinceRaw !== '') {
        $ts = strtotime(str_replace('T', ' ', $sinceRaw));
        if ($ts === false) $ts = time() - 3600;
    } else {
        // Cron nimmt bewusst immer nur die letzte Stunde.
        $ts = time() - 3600;
    }

    $res = bcmlContactsSince(date('Y-m-d H:i:s', $ts), ['max_records' => 20000]);
    if (empty($res['ok'])) {
        echo json_encode(['ok' => false, 'error' => $res['error'] ?? 'BC-Abruf fehlgeschlagen',
                          'since' => date('c', $ts)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    bcNewSetWatermark(date('Y-m-d H:i:s'));

    $records = $res['records'] ?? [];
    $recon   = bcReconcileContactsToUsers(getDb(), $records, !$dry);

    $mail = null;
    if (!$dry) {
        try {
            $html    = bcNewReconcileEmailHtml($recon, $ts, $res['field'] ?? 'lastDateModified');
            $subject = sprintf('BC-Mitglieder-Abgleich (Cron) – %d neu, %d aktualisiert (%s)',
                (int)$recon['inserted'], (int)$recon['updated'], date('d.m.Y H:i'));
            $mail = (new SmtpMailer())->send('schramm@objectix.de', $subject, $html) ? 'sent' : 'failed';
        } catch (Throwable $e) {
            $mail = $e->getMessage();
        }
    }

    echo json_encode([
        'ok'        => true,
        'dry'       => $dry,
        'since'     => date('c', $ts),
        'field'     => $res['field'],
        'fetched'   => count($records),
        'inserted'  => (int)$recon['inserted'],
        'updated'   => (int)$recon['updated'],
        'unchanged' => (int)$recon['unchanged'],
        'skipped_nonmember' => (int)($recon['skipped_nonmember'] ?? 0),
        'errors'    => count($recon['errors']),
        'mail'      => $mail,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Cron-Endpunkt: Delta-Status-Abgleich (ohne Login, Token-geschützt) ────────
// Aufruf: bc_neue_mitglieder.php?action=status_cron&token=<BC_CRON_TOKEN>[&full=1][&dry=1]
// Prüft nur die seit dem letzten Lauf in BC geänderten Kontakte gegen die user
// (Status gobMember → 'kein Mitglied'/'ok'). full=1 erzwingt den Vollabgleich.
if (($_GET['action'] ?? '') === 'status_cron') {
    header('Content-Type: application/json; charset=utf-8');
    $want = (string)env('BC_CRON_TOKEN');
    $got  = trim((string)($_GET['token'] ?? ''));
    if ($want === '' || $got === '' || !hash_equals($want, $got)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'unauthorized']);
        exit;
    }
    @set_time_limit(900);
    @ini_set('memory_limit', '512M');
    $dry   = (($_GET['dry'] ?? '') === '1');
    $scope = (($_GET['full'] ?? '') === '1') ? 'full' : 'delta';
    $runAt = date('Y-m-d H:i:s');
    $opts  = ['max_records' => 200000];
    if ($scope === 'delta') $opts['since'] = bcStatusDeltaSince();

    $r = bcReconcileUsersMembership(getDb(), !$dry, $opts);
    if (!empty($r['ok']) && $scope === 'delta' && !$dry) bcStatusSetWatermark($runAt);

    echo json_encode([
        'ok'         => !empty($r['ok']),
        'dry'        => $dry,
        'scope'      => $scope,
        'since'      => $opts['since'] ?? null,
        'contacts'   => (int)($r['contacts'] ?? 0),
        'checked'    => (int)($r['checked'] ?? 0),
        'in_bc'      => (int)($r['in_bc'] ?? 0),
        'downgraded' => (int)($r['downgraded'] ?? 0),
        'upgraded'   => (int)($r['upgraded'] ?? 0),
        'unchanged'  => (int)($r['unchanged'] ?? 0),
        'errors'     => count($r['errors'] ?? []),
        'error'      => $r['error'] ?? null,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

requireModule('bc');

// ── Streaming-Endpunkt für den Status-Abgleich (Progressbar) ─────────────────
// Liefert NDJSON (eine JSON-Zeile je Fortschritts-Event). POST + CSRF.
if (($_GET['action'] ?? '') === 'status_stream') {
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');   // nginx: Antwort nicht puffern
    $emit = static function (array $d): void {
        echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        @flush();
    };
    if (!verifyCsrf()) { $emit(['phase' => 'error', 'error' => 'Ungültiges CSRF-Token — bitte Seite neu laden.']); exit; }
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    while (ob_get_level() > 0) @ob_end_flush();

    $execute = (($_POST['status_mode'] ?? '') === 'execute');
    // scope=delta → nur seit dem letzten Status-Abgleich geänderte BC-Contacts prüfen.
    $scope   = (($_POST['status_scope'] ?? '') === 'delta') ? 'delta' : 'full';
    $runAt   = date('Y-m-d H:i:s');
    $reconOpts = ['max_records' => 200000,
        'on_contacts' => static function (int $n) use ($emit) { $emit(['phase' => 'contacts', 'contacts' => $n]); },
        'on_progress' => static function (int $done, int $total, array $s) use ($emit) {
            $emit(['phase' => 'progress', 'done' => $done, 'total' => $total,
                   'downgraded' => (int)$s['downgraded'], 'upgraded' => (int)$s['upgraded'], 'in_bc' => (int)$s['in_bc']]);
        },
    ];
    if ($scope === 'delta') $reconOpts['since'] = bcStatusDeltaSince();
    $emit(['phase' => 'start', 'execute' => $execute, 'scope' => $scope, 'since' => $reconOpts['since'] ?? null]);

    $result = bcReconcileUsersMembership(getDb(), $execute, $reconOpts);

    // Wasserzeichen nur nach einer echten ÜBERNAHME fortschreiben (wie der Cron) —
    // eine reine Vorschau darf den Delta-Startpunkt nicht verschieben.
    if ($scope === 'delta' && $execute && !empty($result['ok'])) bcStatusSetWatermark($runAt);

    $mail = null;
    if ($execute && !empty($result['ok'])) {
        try {
            $mail = (new SmtpMailer())->sendNotification(
                sprintf('BC-Status-Abgleich – %d herabgestuft, %d hochgestuft', (int)$result['downgraded'], (int)$result['upgraded']),
                [
                    'Geprüfte user'  => (int)$result['checked'],
                    'In BC gefunden' => (int)$result['in_bc'],
                    'kein Mitglied'  => (int)$result['downgraded'],
                    'wieder ok'      => (int)$result['upgraded'],
                    'unverändert'    => (int)$result['unchanged'],
                    'Fehler'         => count($result['errors']),
                ],
                $_SESSION['admin_user'] ?? 'admin'
            ) ? 'sent' : 'Versand fehlgeschlagen.';
        } catch (Throwable $e) { $mail = $e->getMessage(); }
    }
    $result['details'] = array_slice($result['details'] ?? [], 0, 300);   // Payload klein halten
    $emit(['phase' => 'done', 'result' => $result, 'mail' => $mail]);
    exit;
}

// ── Wasserzeichen (Zeitpunkt des letzten Abrufs) ─────────────────────────────
function bcNewWatermarkFile(): string { return __DIR__ . '/data/bc_contacts_watermark.json'; }

function bcNewGetWatermark(): ?string
{
    $f = bcNewWatermarkFile();
    if (!is_readable($f)) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    $v = is_array($j) ? trim((string)($j['last_fetch_at'] ?? '')) : '';
    return $v !== '' ? $v : null;
}

function bcNewSetWatermark(string $ts): void
{
    $dir = dirname(bcNewWatermarkFile());
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    @file_put_contents(bcNewWatermarkFile(), json_encode(['last_fetch_at' => $ts], JSON_UNESCAPED_SLASHES), LOCK_EX);
}

// ── Wasserzeichen für den Status-Abgleich (eigener Zeitpunkt, separat vom Import) ──
function bcStatusWatermarkFile(): string { return __DIR__ . '/data/bc_status_watermark.json'; }

function bcStatusGetWatermark(): ?string
{
    $f = bcStatusWatermarkFile();
    if (!is_readable($f)) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    $v = is_array($j) ? trim((string)($j['last_status_at'] ?? '')) : '';
    return $v !== '' ? $v : null;
}

function bcStatusSetWatermark(string $ts): void
{
    $dir = dirname(bcStatusWatermarkFile());
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    @file_put_contents(bcStatusWatermarkFile(), json_encode(['last_status_at' => $ts], JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/**
 * Ermittelt den 'since'-Zeitpunkt für einen Delta-Status-Abgleich: gespeichertes
 * Wasserzeichen, sonst konservativer Default (30 Tage). Ein kleiner Sicherheits-
 * Rücklauf (BC_STATUS_OVERLAP_MIN, Default 120 min) fängt verspätete BC-Änderungen ab.
 */
function bcStatusDeltaSince(): string
{
    $wm = bcStatusGetWatermark();
    $ts = $wm !== null ? strtotime(str_replace('T', ' ', $wm)) : false;
    if ($ts === false) $ts = time() - 30 * 86400;
    $overlap = max(0, (int)env('BC_STATUS_OVERLAP_MIN', '120')) * 60;
    return date('Y-m-d H:i:s', $ts - $overlap);
}

/** Anzeigename eines Contact-Datensatzes. */
function bcNewContactName(array $c): string
{
    $n = trim((string)($c['name'] ?? '') . ' ' . (string)($c['name2'] ?? ''));
    if ($n === '') $n = trim((string)($c['firstName'] ?? '') . ' ' . (string)($c['surname'] ?? ''));
    return $n;
}

/**
 * Baut die edle HTML-Benachrichtigung über die durchgeführten Abgleich-Aktionen.
 * Reine Inline-Styles + Tabellen-Layout für maximale E-Mail-Client-Kompatibilität.
 */
function bcNewReconcileEmailHtml(array $r, int $sinceTs, string $field): string
{
    $esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $ins = (int)($r['inserted'] ?? 0);
    $upd = (int)($r['updated'] ?? 0);
    $unc = (int)($r['unchanged'] ?? 0);
    $err = count($r['errors'] ?? []);
    $runAt   = date('d.m.Y H:i');
    $sinceAt = date('d.m.Y H:i', $sinceTs);
    $admin   = trim((string)($_SESSION['admin_user'] ?? '')) ?: '—';

    // ── Kennzahlen-Kacheln ──
    $stat = static function (string $label, int $val, string $color) use ($esc): string {
        return '<td align="center" style="padding:14px 8px;">'
            . '<div style="font:700 30px/1 Georgia,\'Times New Roman\',serif;color:' . $color . ';">' . $val . '</div>'
            . '<div style="font:600 11px/1.4 Arial,sans-serif;letter-spacing:.08em;text-transform:uppercase;color:#8a8f98;margin-top:6px;">' . $esc($label) . '</div>'
            . '</td>';
    };

    // ── Detailzeilen (nur neu/aktualisiert, begrenzt) ──
    $rowsHtml = '';
    $shown = 0;
    foreach (($r['details'] ?? []) as $d) {
        $act = $d['action'] ?? '';
        if ($act !== 'insert' && $act !== 'update') continue;
        if ($shown >= 300) break;
        $shown++;
        $badge = $act === 'insert'
            ? '<span style="display:inline-block;padding:2px 9px;border-radius:12px;background:#fbeada;color:#b9631a;font:600 11px Arial,sans-serif;">neu angelegt</span>'
            : '<span style="display:inline-block;padding:2px 9px;border-radius:12px;background:#e4eefb;color:#1a4d8f;font:600 11px Arial,sans-serif;">aktualisiert</span>';
        $fields = !empty($d['fields']) ? implode(', ', $d['fields']) : '—';
        $bg = ($shown % 2 === 0) ? '#fafbfc' : '#ffffff';
        $rowsHtml .= '<tr style="background:' . $bg . ';">'
            . '<td style="padding:9px 14px;font:600 13px Arial,sans-serif;color:#2c3138;white-space:nowrap;">' . $esc($d['key'] ?? '') . '</td>'
            . '<td style="padding:9px 14px;font:400 13px Arial,sans-serif;color:#5a616b;">' . $esc($d['email'] ?? '—') . '</td>'
            . '<td style="padding:9px 14px;">' . $badge . '</td>'
            . '<td style="padding:9px 14px;font:400 12px Arial,sans-serif;color:#5a616b;">' . $esc($fields) . '</td>'
            . '</tr>';
    }
    if ($rowsHtml === '') {
        $rowsHtml = '<tr><td colspan="4" style="padding:18px;text-align:center;font:400 13px Arial,sans-serif;color:#9aa0a8;">Keine Neuanlagen oder Änderungen in diesem Lauf.</td></tr>';
    }

    // ── Fehlerliste ──
    $errHtml = '';
    if ($err > 0) {
        $items = '';
        foreach (array_slice($r['errors'], 0, 30) as $e) {
            $items .= '<li style="margin-bottom:4px;">' . $esc($e['key'] ?? '') . ': ' . $esc($e['error'] ?? '') . '</li>';
        }
        $errHtml = '<tr><td style="padding:0 32px 24px;">'
            . '<div style="border-left:3px solid #d9534f;background:#fdf3f2;padding:12px 16px;border-radius:0 6px 6px 0;">'
            . '<div style="font:700 13px Arial,sans-serif;color:#a94442;margin-bottom:6px;">' . $err . ' Fehler</div>'
            . '<ul style="margin:0;padding-left:18px;font:400 12px Arial,sans-serif;color:#a94442;">' . $items . '</ul>'
            . '</div></td></tr>';
    }

    return '<!doctype html><html><body style="margin:0;padding:0;background:#eef0f3;">'
      . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef0f3;padding:28px 0;">'
      . '<tr><td align="center">'
      . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:640px;max-width:640px;background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 4px 18px rgba(20,30,50,.08);">'
      // Header
      . '<tr><td style="background:linear-gradient(135deg,#b31b28,#8f1420);padding:26px 32px;">'
      . '<div style="font:700 12px/1 Arial,sans-serif;letter-spacing:.14em;text-transform:uppercase;color:#f4c7cb;">Deutsche Herzstiftung · Business Central</div>'
      . '<div style="font:700 23px/1.3 Georgia,serif;color:#ffffff;margin-top:8px;">Mitglieder-Abgleich abgeschlossen</div>'
      . '</td></tr>'
      // Meta
      . '<tr><td style="padding:22px 32px 4px;">'
      . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font:400 13px Arial,sans-serif;color:#5a616b;">'
      . '<tr><td style="padding:3px 0;">Lauf durchgeführt am</td><td align="right" style="padding:3px 0;font-weight:600;color:#2c3138;">' . $esc($runAt) . ' Uhr</td></tr>'
      . '<tr><td style="padding:3px 0;">Geänderte BC-Daten seit</td><td align="right" style="padding:3px 0;font-weight:600;color:#2c3138;">' . $esc($sinceAt) . ' Uhr</td></tr>'
      . '<tr><td style="padding:3px 0;">Filterfeld</td><td align="right" style="padding:3px 0;font-weight:600;color:#2c3138;">' . $esc($field) . '</td></tr>'
      . '<tr><td style="padding:3px 0;">Ausgeführt von</td><td align="right" style="padding:3px 0;font-weight:600;color:#2c3138;">' . $esc($admin) . '</td></tr>'
      . '</table></td></tr>'
      // Stat-Kacheln
      . '<tr><td style="padding:18px 24px 6px;">'
      . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #eceef1;border-radius:10px;">'
      . '<tr>' . $stat('Neu angelegt', $ins, '#1a7a3c') . $stat('Aktualisiert', $upd, '#1a4d8f') . $stat('Unverändert', $unc, '#8a8f98') . $stat('Fehler', $err, $err > 0 ? '#c0392b' : '#8a8f98') . '</tr>'
      . '</table></td></tr>'
      // Detail-Tabelle
      . '<tr><td style="padding:20px 32px 6px;">'
      . '<div style="font:700 12px Arial,sans-serif;letter-spacing:.08em;text-transform:uppercase;color:#8a8f98;margin-bottom:10px;">Durchgeführte Aktionen</div>'
      . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #eceef1;border-radius:8px;overflow:hidden;">'
      . '<tr style="background:#f5f6f8;">'
      . '<th align="left" style="padding:9px 14px;font:700 11px Arial,sans-serif;letter-spacing:.05em;text-transform:uppercase;color:#8a8f98;">Nr.</th>'
      . '<th align="left" style="padding:9px 14px;font:700 11px Arial,sans-serif;letter-spacing:.05em;text-transform:uppercase;color:#8a8f98;">E-Mail</th>'
      . '<th align="left" style="padding:9px 14px;font:700 11px Arial,sans-serif;letter-spacing:.05em;text-transform:uppercase;color:#8a8f98;">Aktion</th>'
      . '<th align="left" style="padding:9px 14px;font:700 11px Arial,sans-serif;letter-spacing:.05em;text-transform:uppercase;color:#8a8f98;">Geänderte Felder</th>'
      . '</tr>' . $rowsHtml . '</table>'
      . ($shown >= 300 ? '<div style="font:400 11px Arial,sans-serif;color:#9aa0a8;margin-top:8px;">Nur die ersten 300 Aktionen aufgelistet.</div>' : '')
      . '</td></tr>'
      . $errHtml
      // Footer
      . '<tr><td style="padding:20px 32px 26px;border-top:1px solid #eceef1;">'
      . '<div style="font:400 11px/1.6 Arial,sans-serif;color:#a2a8b0;">Automatische Benachrichtigung aus dem DHS Admin-Backend · Modul „Neue Mitgliederdaten in BC". '
      . 'Bekannte Mitglieder wurden nur in geänderten Feldern aktualisiert (ohne Passwort), unbekannte neu angelegt.</div>'
      . '</td></tr>'
      . '</table></td></tr></table></body></html>';
}

// ── Stichzeitpunkt bestimmen (GET/POST 'since' oder Default 48h) ───────────────

$defaultTs = time() - 48 * 3600;
$sinceRaw  = trim((string)($_POST['since'] ?? $_GET['since'] ?? ''));
$sinceTs   = $sinceRaw !== '' ? strtotime(str_replace('T', ' ', $sinceRaw)) : false;
if ($sinceTs === false) $sinceTs = $defaultTs;

$sinceInput = date('Y-m-d\TH:i', $sinceTs);           // Wert fürs datetime-local-Feld
$sinceQuery = date('Y-m-d H:i:s', $sinceTs);          // an den Helfer
$watermark  = bcNewGetWatermark();

// ── Daten holen ──────────────────────────────────────────────────────────────
@set_time_limit(120);
$res = bcmlContactsSince($sinceQuery, ['max_records' => 20000]);
if (!empty($res['ok'])) bcNewSetWatermark(date('Y-m-d H:i:s'));

$records = $res['records'] ?? [];

// Neueste zuerst sortieren (nach dem tatsächlich genutzten Änderungsfeld).
$modField = $res['field'] ?? 'lastDateModified';
usort($records, static function ($a, $b) use ($modField) {
    return strcmp((string)($b[$modField] ?? ''), (string)($a[$modField] ?? ''));
});

// ── CSV-Export ────────────────────────────────────────────────────────────────
if (($_GET['export'] ?? '') === 'csv') {
    $cols = ['no', 'name', 'name2', 'firstName', 'surname', 'eMail', 'phoneNo',
             'address', 'postCode', 'city', 'county', 'companyName', 'lastDateModified', 'systemModifiedAt'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bc_neue_mitglieder_' . date('Ymd_His') . '.csv"');
    $fh = fopen('php://output', 'wb');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, $cols, ',', '"', '\\');
    foreach ($records as $c) {
        $row = [];
        foreach ($cols as $col) {
            $v = $c[$col] ?? '';
            if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
            $row[] = (string)$v;
        }
        fputcsv($fh, $row, ',', '"', '\\');
    }
    fclose($fh);
    exit;
}

// ── Abgleich mit user-Tabelle (Vorschau/Übernehmen) ──────────────────────────
$db          = getDb();
$reconResult = null;   // Ergebnis eines ausgelösten Laufs (Vorschau ODER Übernahme)
$reconExec   = false;
$reconError  = null;
$reconMail   = null;   // 'sent' | Fehlermeldung
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mode'])) {
    if (!verifyCsrf()) {
        $reconError = 'Ungültiges CSRF-Token — bitte Seite neu laden.';
    } elseif (!empty($records)) {
        $reconExec   = ($_POST['mode'] === 'execute');
        $reconResult = bcReconcileContactsToUsers($db, $records, $reconExec);

        // Nach einem echten Lauf eine Zusammenfassung per Mail versenden.
        if ($reconExec) {
            try {
                $html    = bcNewReconcileEmailHtml($reconResult, $sinceTs, $modField);
                $subject = sprintf('BC-Mitglieder-Abgleich – %d neu, %d aktualisiert (%s)',
                    (int)$reconResult['inserted'], (int)$reconResult['updated'], date('d.m.Y H:i'));
                $ok = (new SmtpMailer())->send('schramm@objectix.de', $subject, $html);
                $reconMail = $ok ? 'sent' : 'Versand fehlgeschlagen.';
            } catch (Throwable $e) {
                $reconMail = $e->getMessage();
            }
        }
    }
}

// ── Status-Abgleich: ALLE user gegen BC (gobMember → status) ─────────────────
$statusResult = null;   // Ergebnis des Umkehr-Abgleichs (Vorschau ODER Übernahme)
$statusExec   = false;
$statusError  = null;
$statusMail   = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['status_mode'])) {
    if (!verifyCsrf()) {
        $statusError = 'Ungültiges CSRF-Token — bitte Seite neu laden.';
    } else {
        @set_time_limit(600);
        @ini_set('memory_limit', '512M');
        $statusExec   = ($_POST['status_mode'] === 'execute');
        $statusScope  = (($_POST['status_scope'] ?? '') === 'delta') ? 'delta' : 'full';
        $statusRunAt  = date('Y-m-d H:i:s');
        $statusOpts   = ['max_records' => 200000];
        if ($statusScope === 'delta') $statusOpts['since'] = bcStatusDeltaSince();
        $statusResult = bcReconcileUsersMembership($db, $statusExec, $statusOpts);
        if (empty($statusResult['ok'])) {
            $statusError = $statusResult['error'] ?? 'BC-Status-Abgleich fehlgeschlagen.';
        } else {
            // Wasserzeichen nur nach echter Übernahme fortschreiben (wie der Cron).
            if ($statusScope === 'delta' && $statusExec) bcStatusSetWatermark($statusRunAt);
            if ($statusExec) {
            try {
                $statusMail = (new SmtpMailer())->sendNotification(
                    sprintf('BC-Status-Abgleich – %d herabgestuft, %d hochgestuft',
                        (int)$statusResult['downgraded'], (int)$statusResult['upgraded']),
                    [
                        'Geprüfte user'   => (int)$statusResult['checked'],
                        'In BC gefunden'  => (int)$statusResult['in_bc'],
                        'kein Mitglied'   => (int)$statusResult['downgraded'],
                        'wieder ok'       => (int)$statusResult['upgraded'],
                        'unverändert'     => (int)$statusResult['unchanged'],
                        'Fehler'          => count($statusResult['errors']),
                    ],
                    $_SESSION['admin_user'] ?? 'admin'
                ) ? 'sent' : 'Versand fehlgeschlagen.';
            } catch (Throwable $e) {
                $statusMail = $e->getMessage();
            }
            }
        }
    }
}

// Für Zeilen-Badges immer eine (Trocken-)Vorschau des Ist-Zustands berechnen.
// Nach einer Übernahme liefert dies den aktualisierten Stand. Bei sehr großen
// Listen wird die Auto-Vorschau übersprungen (Klick auf "Vorschau" erzwingt sie).
$autoLimit = (int)env('BC_RECONCILE_AUTO_LIMIT', '2000');
$preview   = $reconResult
    ?? ((!empty($records) && count($records) <= $autoLimit) ? bcReconcileContactsToUsers($db, $records, false) : ['details' => []]);
$statusByEmail = [];
$statusByNo    = [];
foreach (($preview['details'] ?? []) as $d) {
    if (!empty($d['email'])) $statusByEmail[strtolower((string)$d['email'])] = $d;
    $statusByNo[(string)$d['key']] = $d;
}

require_once __DIR__ . '/layout.php';
layoutStart('Neue Mitgliederdaten in BC', 'bc_new', 'bc');
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h5 class="mb-0 fw-bold"><i class="bi bi-person-lines-fill me-2" style="color:#0d6efd;"></i>Neue Mitgliederdaten in BC</h5>
        <small class="text-muted">Contacts, die seit dem gewählten Zeitpunkt in Business Central geändert wurden.</small>
    </div>
    <?php if (!empty($records)): ?>
    <a class="btn btn-sm btn-outline-secondary" href="bc_neue_mitglieder.php?since=<?= urlencode($sinceInput) ?>&export=csv">
        <i class="bi bi-download me-1"></i>CSV-Export
    </a>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="card-body py-3">
        <form method="GET" action="bc_neue_mitglieder.php" class="row g-2 align-items-end">
            <div class="col-auto">
                <label class="form-label mb-1" style="font-size:.82rem;">Geändert seit</label>
                <input type="datetime-local" name="since" value="<?= e($sinceInput) ?>" class="form-control form-control-sm" style="min-width:220px;">
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-arrow-clockwise me-1"></i>Aktualisieren</button>
            </div>
            <div class="col-auto">
                <a class="btn btn-sm btn-outline-secondary" href="bc_neue_mitglieder.php"><i class="bi bi-clock-history me-1"></i>Letzte 48 h</a>
            </div>
            <?php if ($watermark !== null): ?>
            <div class="col-auto">
                <a class="btn btn-sm btn-outline-info" href="bc_neue_mitglieder.php?since=<?= urlencode(date('Y-m-d\TH:i', strtotime($watermark))) ?>"
                   title="Seit dem letzten Abruf am <?= e($watermark) ?>">
                    <i class="bi bi-bookmark-check me-1"></i>Seit letztem Abruf
                </a>
            </div>
            <?php endif; ?>
        </form>
        <div class="mt-2 d-flex flex-wrap gap-3" style="font-size:.78rem;">
            <span class="text-muted">Stichzeitpunkt: <strong><?= e(date('d.m.Y H:i', $sinceTs)) ?></strong></span>
            <?php if ($watermark !== null): ?>
            <span class="text-muted">Letzter Abruf: <strong><?= e(date('d.m.Y H:i', strtotime($watermark))) ?></strong></span>
            <?php endif; ?>
            <?php if (!empty($res['ok'])): ?>
            <span class="text-muted">Filterfeld: <code><?= e($modField) ?></code>
                <?= empty($res['precise']) ? '<span class="badge bg-warning-subtle text-warning-emphasis border ms-1">nur datumsgenau</span>' : '' ?>
            </span>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (empty($res['ok'])): ?>
<div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle me-1"></i>
    BC-Abfrage fehlgeschlagen: <?= e($res['error'] ?? 'unbekannter Fehler') ?>
</div>
<?php endif; ?>

<?php if (!empty($records) || $reconResult !== null): ?>
<div class="card mb-3">
    <div class="card-body py-2 d-flex flex-wrap align-items-center gap-2">
        <span class="text-muted" style="font-size:.82rem;"><i class="bi bi-people me-1"></i>Abgleich mit Mitgliederdatenbank:</span>
        <form method="post" class="d-flex flex-wrap align-items-center gap-2 mb-0">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="since" value="<?= e($sinceInput) ?>">
            <button type="submit" name="mode" value="preview" class="btn btn-sm btn-outline-primary"><i class="bi bi-search me-1"></i>Vorschau</button>
            <button type="submit" name="mode" value="execute" class="btn btn-sm btn-success"
                    onclick="return confirm('Änderungen jetzt in die Mitgliederdatenbank übernehmen?\n\nBekannte Mitglieder: nur geänderte Felder (ausser Passwort).\nUnbekannte werden neu angelegt.');">
                <i class="bi bi-database-check me-1"></i>Übernehmen
            </button>
        </form>
        <span class="text-muted ms-auto" style="font-size:.74rem;">Bekannt → nur geänderte Felder (ohne Passwort) · Unbekannt → neu anlegen</span>
    </div>
</div>
<?php endif; ?>

<?php if ($reconError !== null): ?>
<div class="alert alert-danger py-2"><i class="bi bi-x-octagon me-1"></i><?= e($reconError) ?></div>
<?php endif; ?>

<?php if ($reconResult !== null): ?>
<div class="alert <?= $reconExec ? 'alert-success' : 'alert-info' ?> py-2">
    <div class="fw-semibold mb-1">
        <?= $reconExec ? '<i class="bi bi-check2-circle me-1"></i>Abgleich übernommen' : '<i class="bi bi-eye me-1"></i>Vorschau (noch nichts gespeichert)' ?>:
        <?= (int)$reconResult['inserted'] ?> neu · <?= (int)$reconResult['updated'] ?> aktualisiert · <?= (int)$reconResult['unchanged'] ?> unverändert<?php if (!empty($reconResult['skipped_nonmember'])): ?> · <?= (int)$reconResult['skipped_nonmember'] ?> kein Mitglied<?php endif; ?><?php if (!empty($reconResult['errors'])): ?> · <?= count($reconResult['errors']) ?> Fehler<?php endif; ?>
    </div>
    <?php if (!empty($reconResult['errors'])): ?>
    <ul class="mb-0" style="font-size:.8rem;">
        <?php foreach (array_slice($reconResult['errors'], 0, 20) as $er): ?>
        <li><code><?= e($er['key']) ?></code>: <?= e($er['error']) ?></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($reconExec): ?>
    <div style="font-size:.8rem;" class="mt-1">
        <?php if ($reconMail === 'sent'): ?>
            <i class="bi bi-envelope-check me-1"></i>Zusammenfassung per Mail an <strong>schramm@objectix.de</strong> versendet.
        <?php else: ?>
            <i class="bi bi-envelope-exclamation me-1 text-warning"></i>Mailversand: <?= e((string)$reconMail) ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card mb-3 border-warning-subtle">
    <div class="card-body py-2 d-flex flex-wrap align-items-center gap-2">
        <span class="text-muted" style="font-size:.82rem;"><i class="bi bi-shield-check me-1"></i>Status-Abgleich (alle user gegen BC):</span>
        <form method="post" id="statusForm" class="d-flex flex-wrap align-items-center gap-2 mb-0">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="status_scope" id="statusScope" value="full">
            <button type="submit" name="status_mode" value="preview" data-status-mode="preview" data-status-scope="delta" onclick="document.getElementById('statusScope').value='delta'" class="btn btn-sm btn-outline-warning"><i class="bi bi-lightning-charge me-1"></i>Delta-Vorschau</button>
            <button type="submit" name="status_mode" value="execute" data-status-mode="execute" data-status-scope="delta" onclick="document.getElementById('statusScope').value='delta'" class="btn btn-sm btn-warning">
                <i class="bi bi-lightning-charge-fill me-1"></i>Delta übernehmen
            </button>
            <span class="vr mx-1"></span>
            <button type="submit" name="status_mode" value="preview" data-status-mode="preview" data-status-scope="full" onclick="document.getElementById('statusScope').value='full'" class="btn btn-sm btn-outline-secondary"><i class="bi bi-search me-1"></i>Voll-Vorschau</button>
            <button type="submit" name="status_mode" value="execute" data-status-mode="execute" data-status-scope="full" onclick="document.getElementById('statusScope').value='full'" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-database-check me-1"></i>Voll übernehmen
            </button>
        </form>
        <span class="text-muted ms-auto" style="font-size:.74rem;">
            <?php $swm = bcStatusGetWatermark(); ?>
            Delta = nur seit <?= $swm !== null ? e(date('d.m.Y H:i', strtotime(str_replace('T', ' ', $swm)))) . ' Uhr' : 'Beginn (30 Tage)' ?> in BC geänderte Kontakte
        </span>
    </div>
    <div id="statusProgress" class="px-3 pb-2" style="display:none;">
        <div class="d-flex justify-content-between align-items-center mb-1">
            <small id="statusPhaseText" class="text-muted">Starte…</small>
            <small id="statusCounts" class="text-muted"></small>
        </div>
        <div class="progress" style="height:8px;">
            <div id="statusBar" class="progress-bar progress-bar-striped progress-bar-animated bg-warning" role="progressbar" style="width:0%"></div>
        </div>
    </div>
</div>
<div id="statusStreamResult"></div>
<script>
(function(){
    var form = document.getElementById('statusForm');
    if (!form || !window.fetch || !window.ReadableStream) return;   // ohne Streaming: Server-POST-Fallback
    var prog = document.getElementById('statusProgress');
    var bar  = document.getElementById('statusBar');
    var phaseText = document.getElementById('statusPhaseText');
    var counts = document.getElementById('statusCounts');
    var out  = document.getElementById('statusStreamResult');
    var csrf = form.querySelector('input[name=csrf_token]').value;
    var nf   = function(n){ return (n|0).toLocaleString('de-DE'); };

    function setBar(pct, indeterminate){
        bar.style.width = (indeterminate ? 100 : pct) + '%';
        bar.classList.toggle('progress-bar-animated', indeterminate || pct < 100);
    }
    function buttons(disabled){ form.querySelectorAll('button').forEach(function(b){ b.disabled = disabled; }); }
    function esc(s){ var d=document.createElement('div'); d.textContent = (s==null?'':String(s)); return d.innerHTML; }

    function run(mode){
        if (mode === 'execute' && !confirm('Mitglieds-Status jetzt anhand von BC (gobMember) setzen?\n\nIn BC vorhanden, aber nicht gobMember → status = \'kein Mitglied\'.\nWieder gobMember, aber lokal \'kein Mitglied\' → zurück auf \'ok\'.\nAndere Status bleiben unberührt.')) return;
        var scope = document.getElementById('statusScope').value || 'full';
        out.innerHTML = '';
        prog.style.display = '';
        phaseText.textContent = scope === 'delta' ? 'Geänderte BC-Contacts werden geladen…' : 'BC-Contacts werden geladen…';
        counts.textContent = '';
        setBar(0, true);
        buttons(true);

        var body = 'csrf_token=' + encodeURIComponent(csrf) + '&status_mode=' + encodeURIComponent(mode) + '&status_scope=' + encodeURIComponent(scope);
        fetch('bc_neue_mitglieder.php?action=status_stream', {
            method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: body
        }).then(function(resp){
            var reader = resp.body.getReader(), dec = new TextDecoder(), buf = '';
            function pump(){
                return reader.read().then(function(r){
                    if (r.done){ if(buf.trim()) try{ handle(JSON.parse(buf)); }catch(e){} buttons(false); return; }
                    buf += dec.decode(r.value, {stream:true});
                    var lines = buf.split('\n'); buf = lines.pop();
                    lines.forEach(function(line){ if(line.trim()){ try{ handle(JSON.parse(line)); }catch(e){} } });
                    return pump();
                });
            }
            return pump();
        }).catch(function(err){
            phaseText.textContent = 'Fehler: ' + err; setBar(0,false); buttons(false);
        });
    }

    function handle(m){
        if (m.phase === 'contacts'){
            phaseText.textContent = nf(m.contacts) + ' BC-Contacts geladen · gleiche user ab…';
        } else if (m.phase === 'progress'){
            var pct = m.total > 0 ? Math.round(m.done / m.total * 100) : 0;
            setBar(pct, false);
            phaseText.textContent = 'Prüfe user ' + nf(m.done) + ' / ' + nf(m.total);
            counts.textContent = '↓ ' + nf(m.downgraded) + ' · ↑ ' + nf(m.upgraded);
        } else if (m.phase === 'error'){
            phaseText.textContent = 'Fehler: ' + (m.error||'unbekannt'); setBar(0,false); buttons(false);
        } else if (m.phase === 'done'){
            setBar(100, false); buttons(false);
            var r = m.result || {};
            if (!r.ok){ phaseText.textContent = 'Fehler: ' + (r.error||'unbekannt'); return; }
            phaseText.textContent = 'Abgeschlossen.';
            out.innerHTML = render(r, m.mail);
            setTimeout(function(){ prog.style.display='none'; }, 900);
        }
    }

    function render(r, mail){
        var rows = (r.details||[]).map(function(d){
            var badge = d.action==='downgrade' ? 'bg-secondary-subtle text-secondary-emphasis' : 'bg-success-subtle text-success-emphasis';
            return '<tr><td><code>'+ (d.uid|0) +'</code></td><td>'+ esc(d.email) +'</td><td><span class="text-muted">'+ esc(d.from||'(leer)') +'</span></td><td><span class="badge '+badge+' border">'+ esc(d.to) +'</span></td></tr>';
        }).join('');
        var table = rows ? '<div class="table-responsive" style="max-height:260px;overflow:auto;"><table class="table table-sm mb-0" style="font-size:.8rem;"><thead><tr><th>UID</th><th>E-Mail</th><th>von</th><th>nach</th></tr></thead><tbody>'+rows+'</tbody></table></div>' : '';
        var more = (r.details && r.details.length >= 300) ? '<div class="text-muted mt-1" style="font-size:.75rem;">Nur die ersten 300 Änderungen angezeigt.</div>' : '';
        var mailLine = '';
        if (mail !== null && mail !== undefined){
            mailLine = (mail==='sent')
                ? '<div class="mt-1" style="font-size:.8rem;"><i class="bi bi-envelope-check me-1"></i>Zusammenfassung per Mail versendet.</div>'
                : '<div class="mt-1" style="font-size:.8rem;"><i class="bi bi-envelope-exclamation me-1 text-warning"></i>Mailversand: '+esc(mail)+'</div>';
        }
        var cls = (mail !== null && mail !== undefined) ? 'alert-success' : 'alert-info';
        var head = (mail !== null && mail !== undefined) ? '<i class="bi bi-check2-circle me-1"></i>Status-Abgleich übernommen: ' : '<i class="bi bi-eye me-1"></i>Vorschau (noch nichts gespeichert): ';
        return '<div class="alert '+cls+' py-2"><div class="fw-semibold mb-1">'+ head
            + (r.downgraded|0) + ' → „kein Mitglied" · ' + (r.upgraded|0) + ' → „ok" · ' + (r.unchanged|0) + ' unverändert '
            + '<span class="text-muted">('+ (r.checked|0) +' geprüft, '+ (r.in_bc|0) +' in BC, '+ (r.contacts|0) +' BC-Contacts)</span>'
            + (r.errors && r.errors.length ? ' · '+r.errors.length+' Fehler' : '')
            + '</div>'+ table + more + mailLine +'</div>';
    }

    form.querySelectorAll('[data-status-mode]').forEach(function(btn){
        btn.addEventListener('click', function(ev){ ev.preventDefault();
            document.getElementById('statusScope').value = btn.getAttribute('data-status-scope') || 'full';
            run(btn.getAttribute('data-status-mode'));
        });
    });
})();
</script>

<?php if ($statusError !== null): ?>
<div class="alert alert-danger py-2"><i class="bi bi-x-octagon me-1"></i><?= e($statusError) ?></div>
<?php endif; ?>

<?php if ($statusResult !== null && !empty($statusResult['ok'])): ?>
<div class="alert <?= $statusExec ? 'alert-success' : 'alert-info' ?> py-2">
    <div class="fw-semibold mb-1">
        <?= $statusExec ? '<i class="bi bi-check2-circle me-1"></i>Status-Abgleich übernommen' : '<i class="bi bi-eye me-1"></i>Vorschau (noch nichts gespeichert)' ?>:
        <?= (int)$statusResult['downgraded'] ?> → „kein Mitglied" · <?= (int)$statusResult['upgraded'] ?> → „ok" · <?= (int)$statusResult['unchanged'] ?> unverändert
        <span class="text-muted">(<?= (int)$statusResult['checked'] ?> geprüft, <?= (int)$statusResult['in_bc'] ?> in BC, <?= number_format((int)$statusResult['contacts'], 0, ',', '.') ?> BC-Contacts)</span><?php if (!empty($statusResult['errors'])): ?> · <?= count($statusResult['errors']) ?> Fehler<?php endif; ?>
    </div>
    <?php if (!empty($statusResult['details'])): ?>
    <div class="table-responsive" style="max-height:260px;overflow:auto;">
        <table class="table table-sm mb-0" style="font-size:.8rem;">
            <thead><tr><th>UID</th><th>E-Mail</th><th>von</th><th>nach</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($statusResult['details'], 0, 300) as $d): ?>
                <tr>
                    <td><code><?= (int)$d['uid'] ?></code></td>
                    <td><?= e((string)$d['email']) ?></td>
                    <td><span class="text-muted"><?= e((string)$d['from'] ?: '(leer)') ?></span></td>
                    <td><span class="badge <?= $d['action'] === 'downgrade' ? 'bg-secondary-subtle text-secondary-emphasis' : 'bg-success-subtle text-success-emphasis' ?> border"><?= e((string)$d['to']) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if (count($statusResult['details']) > 300): ?><div class="text-muted mt-1" style="font-size:.75rem;">Nur die ersten 300 Änderungen angezeigt.</div><?php endif; ?>
    <?php endif; ?>
    <?php if ($statusExec): ?>
    <div style="font-size:.8rem;" class="mt-1">
        <?php if ($statusMail === 'sent'): ?>
            <i class="bi bi-envelope-check me-1"></i>Zusammenfassung per Mail versendet.
        <?php else: ?>
            <i class="bi bi-envelope-exclamation me-1 text-warning"></i>Mailversand: <?= e((string)$statusMail) ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="d-flex align-items-center gap-2 mb-2">
    <span class="badge bg-primary-subtle text-primary-emphasis border"><?= number_format(count($records), 0, ',', '.') ?> Datensätze</span>
    <?php if (count($records) >= 20000): ?><span class="text-muted" style="font-size:.78rem;">(Limit erreicht — Zeitraum eingrenzen)</span><?php endif; ?>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-hover table-sm mb-0" style="font-size:.86rem;">
            <thead>
                <tr>
                    <th class="ps-3">Nr.</th><th>Name</th><th>E-Mail</th><th>Telefon</th>
                    <th>PLZ</th><th>Ort</th><th>Geändert</th><th>Lokal</th><th class="text-end pe-3">Aktionen</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($records)): ?>
                <tr><td colspan="9" class="text-center text-muted py-4">Keine geänderten Datensätze im gewählten Zeitraum.</td></tr>
            <?php else: ?>
                <?php foreach ($records as $c):
                    $no    = (string)($c['no'] ?? '');
                    $mail  = (string)($c['eMail'] ?? '');
                    $modAt = (string)($c[$modField] ?? ($c['systemModifiedAt'] ?? $c['lastDateModified'] ?? ''));
                    $modFmt = $modAt !== '' && ($mts = strtotime($modAt)) ? date('d.m.Y H:i', $mts) : ($modAt ?: '—');
                    $st = ($mail !== '' ? ($statusByEmail[strtolower($mail)] ?? null) : null)
                        ?? ($no !== '' ? ($statusByNo[$no] ?? null) : null);
                ?>
                <tr>
                    <td class="ps-3"><code><?= e($no) ?></code></td>
                    <td><?= e(bcNewContactName($c) ?: '—') ?></td>
                    <td><?php if ($mail !== ''): ?><small data-email="<?= e($mail) ?>"><?= e($mail) ?></small><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
                    <td><small><?= e((string)($c['phoneNo'] ?? '')) ?></small></td>
                    <td><small><?= e((string)($c['postCode'] ?? '')) ?></small></td>
                    <td><?= e((string)($c['city'] ?? '')) ?></td>
                    <td><small class="text-muted"><?= e($modFmt) ?></small></td>
                    <td>
                        <?php
                            $act = $st['action'] ?? null;
                            if ($act === 'insert'):
                        ?><span class="badge bg-warning-subtle text-warning-emphasis border" style="font-size:.7rem;">neu</span>
                        <?php elseif ($act === 'update'): ?>
                            <span class="badge bg-info-subtle text-info-emphasis border" style="font-size:.7rem;"
                                  title="Geänderte Felder: <?= e(implode(', ', $st['fields'] ?? [])) ?>">Änderung</span>
                        <?php elseif ($act === 'unchanged'): ?>
                            <span class="badge bg-success-subtle text-success-emphasis border" style="font-size:.7rem;">aktuell</span>
                        <?php elseif ($act === 'skip_nonmember'): ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis border" style="font-size:.7rem;" title="Kein gesetztes Mitglieds-Flag (gobMember) – wird nicht übernommen">kein Mitglied</span>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end pe-3">
                        <?php if ($no !== ''): ?>
                        <a href="index.php?action=view&id=<?= urlencode($no) ?>&email=<?= urlencode($mail) ?>" class="btn btn-outline-primary btn-sm py-0" title="Lokal öffnen">Details</a>
                        <?php endif; ?>
                        <?php if ($mail !== ''): ?>
                        <a href="history.php?q=<?= urlencode($mail) ?>&field=email" class="btn btn-outline-info btn-sm py-0" title="Deep-Dive"><i class="bi bi-diagram-3"></i></a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php layoutEnd(); ?>
