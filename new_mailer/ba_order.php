<?php
/**
 * ba_order.php — Materialbestellung der Beauftragten (BA).
 * Migration von _/helper/mailer.php auf den konsolidierten Mailer-Kern.
 *
 * GET-Vertrag unverändert:
 *   ernie = sessionId (Warenkorb), e = Veranstaltung, n = Bemerkungen
 *   (kein ernie -> Testmodus an schramm@objectix.de, wie im Original)
 *
 * Geschäftslogik bleibt erhalten (babaskets / baaddress / Artikel / Lieferschein).
 * Bereinigt gegenüber dem Original:
 *   - Transport über SmtpMailer (Profil DHS) statt ionos
 *   - Dublettenschutz + Persistenz (content = BLOB) über MailLogger
 *   - ALLE DB-Zugriffe als Prepared Statements (ernie kam ungefiltert aus GET)
 *   - Whitelist-CORS statt Origin-Spiegelung
 *   - durchgängig UTF-8 (kein mb_convert nach ISO-8859-1 gegen UTF-8-Header)
 *   - {{COMPANY}} wird jetzt tatsächlich befüllt (war im Original undefiniert)
 */

// ─── CONFIG — bitte einmalig prüfen ─────────────────────────────────────────
const MAILER_CORE = '/data/app/vhosts/adapter/core/mailer_bootstrap.php';
const TPL_INTERN  = '/home/adapter/mailservice/templates/mail_template_intern.html';
const TPL_LIEFER  = '/home/adapter/mailservice/templates/mail_template_lieferschein.html';
const BA_LOGFILE  = '/home/adapter/mailer_ba.log';
// ────────────────────────────────────────────────────────────────────────────

require_once MAILER_CORE;   // definiert env(), SmtpMailer, MailLogger, mailer_cors()

http_response_code(200);
ini_set('display_errors', '0');         // Fehler nie in den Response leaken
error_reporting(E_ALL);

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        error_log('ba_order FATAL: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        http_response_code(200);
        echo "\nFATAL caught *nl* \nREGULAR";
    }
});

if (mailer_cors()) {
    exit; // OPTIONS-Preflight
}

// ─── Geschäfts-DB (babaskets / baaddress / item) + mailer-Tabelle ───────────
// Hinweis: Der BA-Pfad schrieb seine mailer-Zeilen bisher in DIESE DB
// (DHSADAPTER_STAGE), nicht in die adapter-DB. Wir behalten das bei -> ein
// einziger Connection-Handle für Geschäftsdaten UND Logging.
$baDb = [
    'host' => env('BA_DB_HOST', 'app01-live'),
    'user' => env('BA_DB_USER', 'DHSADAPTER_STAGE_dbu_2'),
    'pass' => env('BA_DB_PASS', ''),                  // <- in env setzen (siehe README)
    'name' => env('BA_DB_NAME', 'DHSADAPTER_STAGE'),
    'port' => (int) env('BA_DB_PORT', '3306'),
];

$db = @new mysqli($baDb['host'], $baDb['user'], $baDb['pass'], $baDb['name'], $baDb['port']);
if ($db->connect_errno) {
    error_log('ba_order: DB-Verbindung fehlgeschlagen: ' . $db->connect_error);
    echo "DB-Fehler *nl* \nREGULAR";
    exit;
}
$db->set_charset('utf8mb4');

// ─── Eingaben ────────────────────────────────────────────────────────────────
$debug = false;
if (isset($_GET['ernie']) && $_GET['ernie'] !== '') {
    $sessionId = (string) $_GET['ernie'];
} else {
    $sessionId = '628bdb8941457_65c473a343645'; // Test-Session wie im Original
    $debug = true;
}
$e = isset($_GET['e']) ? (string) $_GET['e'] : '';
$n = isset($_GET['n']) ? (string) $_GET['n'] : '';

ba_log($sessionId, 'start');
echo 'start';
if ($debug) {
    echo '### TEST ###';
}

$heute  = date('d.m.Y');
$betreff = 'Materialbestellung vom ' . $heute;

// ─── Templates laden ─────────────────────────────────────────────────────────
$mailtemplate = @file_get_contents(TPL_INTERN);
$liefertpl    = @file_get_contents(TPL_LIEFER);
if ($mailtemplate === false || $liefertpl === false) {
    error_log('ba_order: Template nicht lesbar (' . TPL_INTERN . ' / ' . TPL_LIEFER . ')');
    echo "Template fehlt *nl* \nREGULAR";
    exit;
}
ba_log($sessionId, 'templates loaded');

// ─── Warenkorb (babaskets) ───────────────────────────────────────────────────
$items = [];
$stmt = $db->prepare('SELECT id, amount FROM babaskets WHERE session = ?');
$stmt->bind_param('s', $sessionId);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $items[] = ['itemId' => $row['id'], 'amount' => $row['amount']];
}
$stmt->close();

if (empty($items) && $sessionId !== '628bdb8941457_65c473a343645') {
    ba_log($sessionId, 'keine Positionen im Warenkorb');
    // wie im Original: trotzdem weiterlaufen (kein harter Abbruch)
}

// ─── Adresse (baaddress) ─────────────────────────────────────────────────────
$addrKeys = ['company', 'banummer', 'salutation', 'title', 'firstname', 'lastname',
             'street', 'streetno', 'zipcode', 'city', 'email', 'memberid',
             'ba_email', 'ba_memberid', 'ba_title', 'ba_lastname', 'ba_salutation'];
$address = array_fill_keys($addrKeys, '');

$stmt = $db->prepare('SELECT * FROM baaddress WHERE session = ?');
$stmt->bind_param('s', $sessionId);
$stmt->execute();
$res = $stmt->get_result();
if ($row = $res->fetch_assoc()) {
    $address['company']       = $row['company']     ?? '';
    $address['banummer']      = $row['user']        ?? '';
    $address['salutation']    = $row['salutation']  ?? '';
    $address['title']         = $row['title']       ?? '';
    $address['firstname']     = $row['firstname']   ?? '';
    $address['lastname']      = $row['lastname']    ?? '';
    $address['street']        = $row['street']      ?? '';
    $address['streetno']      = $row['housenumber'] ?? '';
    $address['zipcode']       = $row['zipcode']     ?? '';
    $address['city']          = $row['city']        ?? '';
    $address['email']         = $row['email']       ?? '';
    $address['memberid']      = $row['memberid']    ?? '';
    $address['ba_email']      = $row['ba_email']    ?? '';
    $address['ba_memberid']   = $row['ba_memberid'] ?? '';
    $address['ba_title']      = $row['ba_title']    ?? '';
    $address['ba_lastname']   = $row['ba_lastname'] ?? '';
    $address['ba_salutation'] = $row['ba_salutation'] ?? '';
}
$stmt->close();

// ─── Anrede für den Adressblock (Original-Logik) ─────────────────────────────
$anredeKurz = 'Herr';
$sal = trim($address['salutation']);
if ($sal === 'Herr' || $sal === '1' || $sal === '2' || $sal === 'Frau') {
    if ($sal === 'Herr' || $sal === 'Frau') {
        $anredeKurz = $sal;
    } else {
        $anredeKurz = ($sal === '2') ? 'Frau' : 'Herr';
    }
} else {
    $baSal = trim($address['ba_salutation']);
    if ($baSal === '2' || $baSal === 'Frau') {
        $anredeKurz = 'Frau,';
    }
}

$company = $address['company'];
$adresse  = $company . '<br />';
$adresse .= $anredeKurz . ' ' . $address['title'] . ' ';
if ($company === '') {
    $adresse .= '<br/>';
}
$adresse .= $address['firstname'] . ' ' . $address['lastname'] . '<br />';
$adresse .= $address['street'] . ' ' . $address['streetno'] . '<br />';
$adresse .= $address['zipcode'] . ' ' . $address['city'] . '<br />';
$adresse .= $address['email'] . '<br />';

// ─── Artikel-Tabellen ────────────────────────────────────────────────────────
$artikel = "<table cellspacing='20px'>";
foreach ($items as $item) {
    if ((int) $item['amount'] > 0) {
        $a = ba_get_artikel($db, (string) $item['itemId'], $baDb['name']);
        $artikel .= '<tr><td>' . htmlspecialchars((string) $item['amount']) . 'x</td>'
                  . '<td>' . htmlspecialchars($a['name']) . '</td></tr>';
    }
}
$artikel .= '</table>';

$artikel_liefer  = "<table cellspacing='20px'><caption>Materialanforderung</caption>";
$artikel_liefer .= '<thead><tr><th>Zeile</th><th>Artikel</th><th>Beschreibung</th><th>Menge</th></tr></thead>';
$zeile = 10000;
foreach ($items as $item) {
    $a = ba_get_artikel($db, (string) $item['itemId'], $baDb['name']);
    $artikel_liefer .= '<tr>'
        . '<td>' . $zeile . '</td>'
        . '<td>' . htmlspecialchars($a['item_id']) . '</td>'
        . '<td>' . htmlspecialchars($a['name']) . '</td>'
        . '<td>' . htmlspecialchars((string) $item['amount']) . '</td>'
        . '</tr>';
    $zeile += 10000;
}
$artikel_liefer .= '</table>';

echo $artikel; // Kompatibilitäts-Echo wie im Original

// ─── Anrede für die Templates ({{ANREDE}}) ───────────────────────────────────
$anrede = 'Sehr geehrter Herr ';
if ($address['ba_salutation'] === 'Frau' || $address['ba_salutation'] === '2') {
    $anrede = 'Sehr geehrte Frau ';
}
$anrede .= $address['ba_title'] . ' ' . $address['ba_lastname'];

// ─── Platzhalter ersetzen ─────────────────────────────────────────────────────
$mailtext = strtr($mailtemplate, [
    '{{DATUM}}'        => $heute,
    '{{BESTELLID}}'    => $sessionId,
    '{{COMPANY}}'      => $company,
    '{{ANREDE}}'       => $anrede,
    '{{ADRESSE}}'      => $adresse,
    '{{ARTIKEL}}'      => $artikel,
    '{{VERANSTALTUNG}}' => $e,
    '{{BEMERKUNGEN}}'  => $n,
]);

$liefermailtext = strtr($liefertpl, [
    '{{DATUM}}'         => $heute,
    '{{BESTELLID}}'     => $sessionId,
    '{{BANUMMER}}'      => $sessionId,
    '{{COMPANY}}'       => $company,
    '{{ANREDE}}'        => $anrede,
    '{{ADRESSE}}'       => $adresse,
    '{{BAMEMBERID}}'    => $address['ba_memberid'],
    '{{APMEMBERID}}'    => $address['memberid'],
    '{{ARTIKEL_LIEFER}}' => $artikel_liefer,
    '{{VERANSTALTUNG}}' => $e,
    '{{BEMERKUNGEN}}'   => $n,
]);

// Durchgängig UTF-8 sicherstellen (Templates/DB könnten Latin-1 liefern)
$mailtext       = ba_utf8($mailtext);
$liefermailtext = ba_utf8($liefermailtext);

// ─── Versand ─────────────────────────────────────────────────────────────────
$mailer = new SmtpMailer(SmtpMailer::PROFILE_DHS);   // BA läuft immer über DHS
$logger = new MailLogger($db, [
    'dedup_window'    => 0,   // 0 = keine Doubletten (jede frühere Sendung blockt)
    'exempt_subjects' => [],
]);

$betreffMat  = 'Materialanforderung: ' . $betreff;
$betreffLief = 'Lieferschein: ' . $betreff;

if ($debug) {
    $out = [ba_dispatch($mailer, $logger, 'schramm@objectix.de', 'TEST BA MAILER', $mailtext)];
} else {
    $out = [
        ba_dispatch($mailer, $logger, 'baorder@objectix.de',           $betreffMat,  $mailtext),
        ba_dispatch($mailer, $logger, $address['ba_email'],            $betreffMat,  $mailtext),
        ba_dispatch($mailer, $logger, 'versand@herzstiftung.de',       $betreffLief, $liefermailtext),
        ba_dispatch($mailer, $logger, 'gast-waldmann@herzstiftung.de', $betreffLief, $liefermailtext),
    ];
}
foreach ($out as $line) {
    ba_log($sessionId, $line);
}

// ─── Warenkorb "verbrauchen" (Original-Idempotenz) ───────────────────────────
$uid1       = uniqid();
$newSession = $sessionId . '_' . $uid1;
$stmt = $db->prepare('UPDATE babaskets SET session = ? WHERE session = ?');
$stmt->bind_param('ss', $newSession, $sessionId);
$stmt->execute();
$stmt->close();
ba_log($sessionId, 'basket consumed -> ' . $newSession);

$db->close();

echo $debug ? '### ENDE TEST ###' : 'REGULAR';
return;

// ─── Helfer ───────────────────────────────────────────────────────────────────

/** Artikel-Lookup. db_name == "BB_STAGE" -> ba_shop_item, sonst item (Original-Logik). */
function ba_get_artikel(mysqli $db, string $id, string $dbName): array
{
    if ($dbName === 'BB_STAGE') {
        $sql = 'SELECT id, name, item_id FROM ba_shop_item WHERE item_id = ?';
    } else {
        $sql = 'SELECT id, name, item_id FROM item WHERE id = ?';
    }
    $out  = ['id' => '', 'item_id' => '', 'name' => ''];
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        error_log('ba_get_artikel prepare failed: ' . $db->error);
        return $out;
    }
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        $out = [
            'id'      => (string) ($row['id'] ?? ''),
            'item_id' => (string) ($row['item_id'] ?? ''),
            'name'    => (string) ($row['name'] ?? ''),
        ];
    }
    $stmt->close();
    return $out;
}

/** Sendet eine Mail mit Dublettenschutz + Logging; gibt eine Statuszeile zurück. */
function ba_dispatch(SmtpMailer $mailer, MailLogger $logger, string $to, string $subject, string $body): string
{
    $to = trim($to);
    if ($to === '') {
        return '(leerer Empfänger): übersprungen';
    }
    $checksum = $logger->checksum($to, $subject, $body);

    if ($logger->isDuplicate($checksum, $subject)) {
        $logger->record($to, null, $subject, $body, SmtpMailer::PROFILE_DHS, $checksum,
            'Doublette — nicht versendet', MailLogger::STATUS_SKIPPED);
        return $to . ': Doublette unterdrückt';
    }

    $ok   = $mailer->send($to, $subject, $body);
    $resp = $mailer->getSmtpLog()[$to] ?? '';
    $logger->record($to, null, $subject, $body, SmtpMailer::PROFILE_DHS, $checksum,
        $resp, $ok ? MailLogger::STATUS_SENT : MailLogger::STATUS_FAILED);

    return $to . ': ' . ($ok ? 'OK (' . $resp . ')' : 'FEHLER ' . implode('; ', $mailer->getErrors()));
}

/** Normalisiert auf UTF-8, falls die Quelle Latin-1 ist. */
function ba_utf8(string $s): string
{
    return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
}

/** Logzeile in die BA-Logdatei (soft-fail, kein die()). */
function ba_log(string $sessionId, string $text): void
{
    $fh = @fopen(BA_LOGFILE, 'a');
    if ($fh) {
        @fwrite($fh, $sessionId . ' - ' . $text . "\n");
        @fclose($fh);
    }
}
