<?php
// Environment
$env = "live";

$debug = 0;

// Basis-Includes
include '/data/app/paths.php';
include $project_root .	'helper/dbAdapter.php';
//include $project_root .	'helper/dbNav.php';
include $project_root .	'helper/mailfunctions.php';

// PHPMailer wird nicht mehr direkt benötigt — Versand läuft über mailer.php


function mail_att($subject, $message, $recipient)
{
    mail_mail($recipient, "schramm@objectix.de", $subject, $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], $debug = 0, $sendername = null);
}

function guidv4($data = null) {
    $data = $data ?? random_bytes(16);
    assert(strlen($data) == 16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

/**
 * Delegiert den Versand an mailer.php.
 * mailer.php übernimmt: PHPMailer-Versand, SMTP-Dialog-Capture,
 * Archivierung der HTML-Kopie und INSERT/UPDATE in mailer (inkl. smtp_response).
 *
 * Gibt den Response-Text von mailer.php zurück (für Logging/Debugging).
 */
function postToMailer(string $to, string $subject, string $html, string $bcc = 'webseite@herzstiftung.de'): string
{
    $payload = http_build_query([
        'empfaenger' => $to,
        'subject'    => $subject,
        'mailtext'   => $html,
        'bcc'        => $bcc,
    ]);

    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/x-www-form-urlencoded\r\n"
                         . "Content-Length: " . strlen($payload) . "\r\n",
        'content'       => $payload,
        'timeout'       => 20,
        'ignore_errors' => true,
    ]]);

    $resp = @file_get_contents('https://adapter.herzstiftung.de/mailservice/mailer.php', false, $ctx);
    return ($resp !== false) ? $resp : 'ERROR: mailer.php nicht erreichbar';
}


    if (isset($_SERVER['REQUEST_METHOD'])) {

        if (isset($_SERVER['HTTP_ORIGIN'])) {
            // "*" ist mit Allow-Credentials: true ungültig (Browser lehnen es ab).
            // Daher die anfragende Origin spiegeln + Vary: Origin für korrektes Caching.
            header("Access-Control-Allow-Origin: " . $_SERVER['HTTP_ORIGIN']);
            header('Access-Control-Allow-Credentials: true');
            header('Vary: Origin');
            header('Access-Control-Max-Age: 86400');
        }

        if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {

            if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']))
                header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

            if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']))
                header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");

            exit(0);
        }

    } else {

    }

//////////////////////////////////////////////////////////////
// Here goes the sun

// Antwort ist reines JSON ([{"state":..,"message":..}]). Keine Debug-/HTML-Ausgaben
// mehr in den Body mischen — Diagnose läuft über $status in die tokenlink-Tabelle.
header('Content-Type: application/json; charset=utf-8');

// Die UID identifiziert die Zeile; die Mitglieds-ID ist nicht eindeutig.
$user_id  = (int)($_GET['id']  ?? 0);
$user_uid = (int)($_GET['uid'] ?? 0);

$status = "Token-Tool-Prozess\n";
$status .= "user_id: "  . $user_id  . "\n";
$status .= "user_uid: " . $user_uid . "\n";

$date = date_create();

$status .= "Datenbank verbunden\n";

    //////////////////////////////
    // RETRIEVE DATA
    // Das Admin-Backend hat das frische Einmal-Token bereits committed.
    // Hier keine Tokens erzeugen oder access_token verändern.
    try {
        if ($user_id <= 0 || $user_uid <= 0) {
            throw new RuntimeException('Gültige Mitglieds-ID und UID sind erforderlich.');
        }
        $stmtUser = mysqli_prepare($dbAdapter, 'SELECT id, email, onetimetoken FROM user WHERE uid = ? LIMIT 2');
        if (!$stmtUser) throw new RuntimeException('Mitgliedsabfrage konnte nicht vorbereitet werden.');
        mysqli_stmt_bind_param($stmtUser, 'i', $user_uid);
        if (!mysqli_stmt_execute($stmtUser) || !mysqli_stmt_store_result($stmtUser)) {
            throw new RuntimeException('Mitgliedsabfrage ist fehlgeschlagen.');
        }
        if (mysqli_stmt_num_rows($stmtUser) !== 1) {
            throw new RuntimeException('Mitglied nicht gefunden oder UID nicht eindeutig.');
        }
        mysqli_stmt_bind_result($stmtUser, $storedId, $email, $sendtoken);
        if (mysqli_stmt_fetch($stmtUser) !== true) throw new RuntimeException('Mitglied konnte nicht gelesen werden.');
        mysqli_stmt_close($stmtUser);
        if ((string)$storedId !== (string)$user_id) {
            throw new RuntimeException('Mitglieds-ID stimmt nicht mit der UID überein.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Keine gültige E-Mail-Adresse hinterlegt.');
        }
        if (!is_string($sendtoken) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $sendtoken)) {
            throw new RuntimeException('Kein frisches UUID-v4-Einmal-Token vorhanden. Bitte Versand über das Admin-Backend starten.');
        }
        $completeLink = 'https://www.herzstiftung.de/registration_via_email?' . http_build_query([
            'email' => $email,
            'ott' => $sendtoken,
        ], '', '&', PHP_QUERY_RFC3986);
        $link = '<a href="' . htmlspecialchars($completeLink, ENT_QUOTES, 'UTF-8') . '">Klicken Sie bitte hier, um Zugang zu erhalten</a>';
        $status .= "Gespeichertes Einmal-Token für UID " . $user_uid . " gelesen\n";
    } catch (Throwable $error) {
        error_log('sendtoken lookup failed: ' . $error->getMessage());
        http_response_code(400);
        echo json_encode([['state' => 'fail', 'message' => $error instanceof mysqli_sql_exception
            ? 'Datenbankabfrage fehlgeschlagen. Serverprotokoll prüfen.'
            : $error->getMessage()]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    $mailtext = "";

    $fh = fopen('/data/app/vhosts/adapter/mailservice/templates/mail_template_token.html', 'r');
    while ($line = fgets($fh)) {
        $mailtext .= $line;
    }
    fclose($fh);

    if (isset($link)) {
        $mailtext = str_replace("{{LINK}}", $link, $mailtext);
    }

    $veto = false;
    if (!isset($link)) {
        $veto = true;
        echo '[{"state": "fail", "message": "E-Mail nicht bekannt"}]';
    }

    if (!$veto) {

        // Vollständigen Mail-Inhalt vorab in mailer schreiben.
        // Checksum muss identisch zur Berechnung in mailer.php sein
        // (sha256 von empfaenger + subject + mailtext), damit mailer.php
        // per UPDATE WHERE checksum den smtp_response nachträgt.
        $subject_tok = 'Ihr Registrierungslink';
        $checksum    = hash('sha256', $email . $subject_tok . $mailtext);
        $sql_mailer  = "INSERT IGNORE INTO mailer (address, subject, content, checksum, timestamp)"
                     . " VALUES ("
                     . "'" . mysqli_real_escape_string($dbAdapter, $email)        . "', "
                     . "'" . mysqli_real_escape_string($dbAdapter, $subject_tok)  . "', "
                     . "'" . mysqli_real_escape_string($dbAdapter, $mailtext)     . "', "
                     . "'" . mysqli_real_escape_string($dbAdapter, $checksum)     . "', "
                     . " NOW())";
        mysqli_query($dbAdapter, $sql_mailer);

        // Erneuter Versand an dieselbe Adresse ergibt denselben Checksum → INSERT IGNORE
        // legt keine neue Zeile an, die alte smtp_response bliebe stehen. Daher die
        // bestehende Zeile zurücksetzen, damit dieser Versand frisch protokolliert wird
        // (mailer.php bzw. der Fallback unten schreiben dann die aktuelle Antwort).
        if (mysqli_affected_rows($dbAdapter) === 0) {
            if ($stmtReset = mysqli_prepare($dbAdapter, "UPDATE mailer SET smtp_response = '', timestamp = NOW() WHERE checksum = ?")) {
                mysqli_stmt_bind_param($stmtReset, 's', $checksum);
                mysqli_stmt_execute($stmtReset);
                mysqli_stmt_close($stmtReset);
                $status .= "mailer-Zeile existierte bereits — smtp_response zurückgesetzt\n";
            }
        }

        // Versand via mailer.php — schreibt smtp_response per UPDATE WHERE checksum
        $mailerResp = postToMailer($email, $subject_tok, $mailtext);
        $status    .= "mailer.php response: " . $mailerResp . "\n";

        // SMTP-Antwort in der mailer-Tabelle sichern — so wie in den anderen
        // Mail-Tools (vgl. logMailerEntry() im Admin-Backend). Fallback für den
        // Fall, dass mailer.php seinen eigenen UPDATE nicht ausführen konnte
        // (Timeout, Checksum-Mismatch, HTTP-Fehler). Der captured SMTP-Dialog
        // von mailer.php ist reichhaltiger, daher nur füllen, wenn noch leer.
        $sql_smtp = "UPDATE mailer SET smtp_response = ?"
                  . " WHERE checksum = ? AND (smtp_response IS NULL OR smtp_response = '')";
        if ($stmt = mysqli_prepare($dbAdapter, $sql_smtp)) {
            mysqli_stmt_bind_param($stmt, 'ss', $mailerResp, $checksum);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $status .= "smtp_response gespeichert (checksum " . substr($checksum, 0, 12) . "…)\n";
        } else {
            $status .= "ERROR smtp_response UPDATE: " . mysqli_error($dbAdapter) . "\n";
        }

        $status .= "Mail wurde an " . $email . " gesendet!\n";

        $email_esc  = mysqli_real_escape_string($dbAdapter, $email);
        $token_esc  = mysqli_real_escape_string($dbAdapter, $sendtoken);

        $sql_token = ("insert into log (id, email, action, content) values ('" . $user_id . "', '" . $email_esc . "', 'New token (" . $token_esc . ") sent', '" . urlencode($mailtext) . "');");
        if (mysqli_query($dbAdapter, $sql_token)) {
            $status .= "log-Eintrag geschrieben\n";
        } else {
            $status .= "Error logging (log): " . mysqli_error($dbAdapter) . "\n";
        }

        // tokenlink-INSERT zuletzt: $status enthält den kompletten Diagnose-Verlauf.
        $status_esc = mysqli_real_escape_string($dbAdapter, $status);
        $sql_token = ("insert into tokenlink (email, sendtoken, info) values ('" . $email_esc . "', 'New token (" . $token_esc . ") sent', '" . $status_esc . "');");
        if (mysqli_query($dbAdapter, $sql_token)) {
            // erfolgreich protokolliert — keine Body-Ausgabe
        } else {
            $status .= "Error logging (tokenlink): " . mysqli_error($dbAdapter) . "\n";
        }

        // Erfolgs-Antwort als reines JSON, ganz am Ende (kein Body-Output davor).
        echo json_encode([["state" => "ok", "message" => "Mail wurde an " . $email . " gesendet!"]]);

    }

    mysqli_close($dbAdapter);
    exit;
?>
