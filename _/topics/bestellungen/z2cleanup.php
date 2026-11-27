<?php
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

// Environment
$env = "live";

// Debug-Modus: 1 = nur anzeigen, nichts wirklich schreiben/senden
$debug = 0; 

// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/dbAdapter.php';
include $project_root . 'helper/mailfunctions.php';

$cnt       = 0;
$message   = "";
$mailtext  = "";
$startTime = date('Y-m-d H:i:s');

echo "==========================================\n";
echo "Z2-Cleanup gestartet\n";
echo "Startzeit       : {$startTime}\n";
echo "Environment     : {$env}\n";
echo "Debug-Modus     : " . ($debug == 1 ? "AN (keine DB-Updates, keine Mails)" : "AUS (DB-Updates/Mails aktiv)") . "\n";
echo "------------------------------------------\n\n";

$message .= "==========================================\n";
$message .= "Z2-Cleanup\n";
$message .= "------------------------------------------\n";

//////////////////////////////
// RETRIEVE DATA
$exp     = "";
$export  = "";
$dateien = [];
$plzOrtCache = [];

// ------------------------------------------------------------
// 1. Schritt: Z2-Datensätze ohne Ort, Ort aus PLZ ermitteln
// ------------------------------------------------------------
echo "[SCHRITT 1] Suche Z2-Datensätze ohne Ort (ort='')\n";
$sql = "select * from z2 where ort=''";
echo "[SCHRITT 1] SQL: {$sql}\n";

$result = $dbAdapter->query($sql);
$step1Count = 0;

foreach ($result as $row) {
    $step1Count++;
    echo "[SCHRITT 1] Datensatz {$step1Count}: E-Mail={$row['email']}, Identifikation={$row['identifikation']}\n";

    // Alte Variante für ordernumber, aktuell nicht genutzt
    $ordernumber = explode("-", $row['identifikation']);

    $user_query = "select id, zipcode, city, street from shoppingsession where email= '" . $row['email'] . "' and city='' order by id;";
    echo "[SCHRITT 1]    Suche passende shoppingsession:\n";
    echo "               {$user_query}\n";

    $userresult = $dbAdapter->query($user_query);
    $urow = null;
    foreach ($userresult as $r) {
        $urow = $r;
    }

    if (!$urow) {
        echo "[SCHRITT 1][WARNUNG] Keine shoppingsession zu E-Mail '" . $row['email'] . "' gefunden. Überspringe PLZ/Ort-Bestimmung.\n";
        continue;
    }

    echo "[SCHRITT 1]    Gefundene PLZ im shoppingsession-Eintrag: " . $urow['zipcode'] . "\n";

    $ort      = "";
    $zip      = $urow['zipcode'];
    if (array_key_exists($zip, $plzOrtCache)) {
        $ort = $plzOrtCache[$zip];
    } else {
        $plz_sql = "select ort from plz where plz='" . $zip . "'";
        echo "[SCHRITT 1]    SQL PLZ->Ort: {$plz_sql}\n";
        $plz_result = $dbAdapter->query($plz_sql);
        if ($plz_result instanceof mysqli_result) {
            while ($plz_row = $plz_result->fetch_assoc()) { $ort = $plz_row['ort']; }
            $plz_result->free();
        }
        $plzOrtCache[$zip] = $ort;
    }

    if (strlen(trim($ort)) < 2) {
        echo "[SCHRITT 1][WARNUNG] Kein Ort für PLZ " . $urow['zipcode'] . " gefunden, setze 'Fehler Adresserfassung'\n";
        $ort = "Fehler Adresserfassung";
    }

    $address = "update z2 set ort='" . $ort . "' where plz= '" . $urow['zipcode'] . "'";
    $cnt++;

    echo "[SCHRITT 1]    Update-Statement (#{$cnt}): {$address}\n";

    if ($debug == 1) {
        echo "[SCHRITT 1]    DEBUG: Update nur angezeigt, nicht ausgeführt.\n";
    } else {
        mysqli_query($dbAdapter, "SET NAMES 'utf8'");
        if (mysqli_query($dbAdapter, $address)) {
            echo "[SCHRITT 1]    OK: Update erfolgreich.\n";
            $message .= "Record send to Z2: " . $address . "<br/>\n";
        } else {
            echo "[SCHRITT 1][FEHLER] Update fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
            $message .= "Error sending " . $address . "<br/>\n";
        }
    }
}

if (isset($result) && $result instanceof mysqli_result) { $result->free(); }
echo "\n[SCHRITT 1] Abgeschlossen. Verarbeitete Z2-Datensätze (ohne Ort): {$step1Count}\n\n";

// ------------------------------------------------------------
// 2. Schritt: Z2-Datensätze mit leerem Ort oder zu kurzer Straße
// ------------------------------------------------------------
echo "[SCHRITT 2] Suche Z2-Datensätze mit leerem Ort oder zu kurzer Straße\n";
$sql = "select * from z2 where ort='' or length(trim(strasse))<4";
echo "[SCHRITT 2] SQL: {$sql}\n";

$result     = $dbAdapter->query($sql);
$step2Count = 0;

foreach ($result as $row) {
    $step2Count++;
    echo "[SCHRITT 2] Datensatz {$step2Count}: E-Mail={$row['email']}, Identifikation={$row['identifikation']}\n";

    $ordernumber = explode("-", $row['identifikation']);

    $user_query = "select city, street from shoppingsession where email= '" . $row['email'] . "'  order by id asc limit 1;";
    echo "[SCHRITT 2]    Suche erste shoppingsession mit Adresse:\n";
    echo "               {$user_query}\n";

    $userresult = $dbAdapter->query($user_query);
    $urow = null;
    foreach ($userresult as $r) {
        $urow = $r;
    }

    if (!$urow) {
        echo "[SCHRITT 2][WARNUNG] Keine shoppingsession zu E-Mail '" . $row['email'] . "' gefunden. Überspringe.\n";
        continue;
    }

    $street = $urow['street'];
    $city   = $urow['city'];

    if (strlen(trim($urow['street'])) < 4) {
        echo "[SCHRITT 2][WARNUNG] Straße zu kurz/leer, setze 'Fehler Adresserfassung'\n";
        $street = "Fehler Adresserfassung";
        $city   = "Fehler Adresserfassung";
    }

    if (strlen(trim($urow['city'])) < 2) {
        echo "[SCHRITT 2][WARNUNG] Stadt zu kurz/leer, setze 'Fehler Adresserfassung'\n";
        $city = "Fehler Adresserfassung";
    }

    $address = "update z2 set ort='" . $city . "', strasse='" . $street . "' where email= '" . $row['email'] . "' and identifikation like '%-" . $ordernumber[1] . "'";
    $cnt++;

    echo "[SCHRITT 2]    Update-Statement (#{$cnt}): {$address}\n";

    if ($debug == 1) {
        echo "[SCHRITT 2]    DEBUG: Update nur angezeigt, nicht ausgeführt.\n";
    } else {
        mysqli_query($dbAdapter, "SET NAMES 'utf8'");
        if (mysqli_query($dbAdapter, $address)) {
            echo "[SCHRITT 2]    OK: Update erfolgreich.\n";
            $message .= "Record send to Z2: " . $address . "<br/>\n";
        } else {
            echo "[SCHRITT 2][FEHLER] Update fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
            $message .= "Error sending " . $address . "<br/>\n";
        }
    }
}

if (isset($result) && $result instanceof mysqli_result) { $result->free(); }
echo "\n[SCHRITT 2] Abgeschlossen. Verarbeitete Z2-Datensätze (Ort/Straße): {$step2Count}\n\n";

// ------------------------------------------------------------
// 3. Schritt: Logbook-Eintrag + Mail mit Zusammenfassung
// ------------------------------------------------------------
$mailtext  = "Adresses cleared<hr/>";
$mailtext .= "Cleaned: " . $cnt . "<hr>";

$message = str_replace("'", "`", $message);

$sql_admin = "insert into logbook (job, message, full) values ('z2cleanup', 'Adressbereinigung', '" . $mailtext . "')";
echo "[SCHRITT 3] Vorbereitung Logbook- und Mail-Eintrag\n";
echo "[SCHRITT 3] Gesamtanzahl bearbeiteter Adressen: {$cnt}\n";
echo "[SCHRITT 3] Logbook-SQL: {$sql_admin}\n";

echo "[SCHRITT 3] Mail-Text (HTML):\n{$mailtext}\n";

if ($debug == 1) {
    echo "[SCHRITT 3] DEBUG: Mail und Logbook-Insert werden NICHT ausgeführt.\n";
} else {
    echo "[SCHRITT 3] Sende Protokoll-Mail über PHPMailer...\n";
    mail_att($mailtext);

    echo "[SCHRITT 3] Schreibe Logbook-Eintrag für z2cleanup...\n";
    if (!mysqli_query($dbAdapter, $sql_admin)) {
        echo "[SCHRITT 3][FEHLER] Logbook-Insert fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
    } else {
        echo "[SCHRITT 3] Logbook-Insert erfolgreich.\n";
    }
}

// ------------------------------------------------------------
// 4. Schritt: Token-Sync access_token <- onetimetoken
// ------------------------------------------------------------
echo "\n[SCHRITT 4] Starte Token-Synchronisation (user.access_token <- user.onetimetoken)\n";
$address = "update  user set access_token=onetimetoken  where onetimetoken != access_token ;";
echo "[SCHRITT 4] SQL: {$address}\n";

$tokenssynced = "";

if ($debug == 1) {
    echo "[SCHRITT 4] DEBUG: Token-Sync nur angezeigt, nicht ausgeführt.\n";
} else {
    mysqli_query($dbAdapter, "SET NAMES 'utf8'");
    if (mysqli_query($dbAdapter, $address)) {
        $tokenssynced = $dbAdapter->affected_rows . " tokens syncronized";
        echo "[SCHRITT 4] OK: {$tokenssynced}\n";
    } else {
        $tokenssynced = "Error sending " . $address;
        echo "[SCHRITT 4][FEHLER] Token-Sync fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
    }

    $sql_admin = "insert into logbook (job, message, full) values ('tokensync', 'Tokenabgleich', '" . $tokenssynced . "')";
    echo "[SCHRITT 4] Logbook-SQL Token-Sync: {$sql_admin}\n";

    if (!mysqli_query($dbAdapter, $sql_admin)) {
        echo "[SCHRITT 4][FEHLER] Logbook-Insert Token-Sync fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
    } else {
        echo "[SCHRITT 4] Logbook-Insert Token-Sync erfolgreich.\n";
    }
}

mysqli_close($dbAdapter);

$endTime = date('Y-m-d H:i:s');

echo "\n==========================================\n";
echo "Z2-Cleanup beendet\n";
echo "Endzeit             : {$endTime}\n";
echo "Gesamt Adress-Updates: {$cnt}\n";
echo "Token-Sync          : {$tokenssynced}\n";
echo "==========================================\n";



/////////////////////////////////////
// prepare the mail
function sendMail($email, $betreff, $mailtext, $dateien, $dbAdapter)
{
    $absender  = "info@herzstiftung.de";
    $betreff   = "Sprechstunden-Daten";
    $antwortan = "info@herzstiftung.de";
    $header    = "From: info@herzstiftung.de";

    echo "[FUNC sendMail] Aufruf: email={$email}, betreff={$betreff}\n";

    if ($email) {
        echo "[FUNC sendMail] Sende Mail über mail_att (weitere Parameter werden aktuell ignoriert).\n";
        mail_att($mailtext);
    } else {
        echo "[FUNC sendMail][HINWEIS] Keine E-Mail-Adresse angegeben, Mail wird nicht versendet.\n";
    }
}

/////////////////////////////////////
// just send the mail
function mail_att($message)
{
    echo "[FUNC mail_att] Versand einer Mail gestartet...\n";

    mail_mail("schramm@objectix.de", "", "Cleanup Z2", $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], $debug = 0, $sendername = null);

    /*
    $mail = new PHPMailer(true);

    $mailhost     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser     = dhsRequiredEnv('DHS_MIGRATED_TOPICS_BESTELLUNGEN_Z2CLEANUP_PHP_12C310BB_MAILUSER_1');
    $mailpassword = dhsRequiredEnv('DHS_MIGRATED_TOPICS_BESTELLUNGEN_Z2CLEANUP_PHP_12C310BB_MAILPASSWORD_1'); // SMTP password
    $mailsendfrom = "info@herzstiftung.de";

    try {

        //Server settings
        //$mail->SMTPDebug = SMTP::DEBUG_SERVER;                      // Enable verbose debug output
        $mail->isSMTP(); // Send using SMTP
        $mail->Host       = $mailhost; // Set the SMTP server to send through
        $mail->Username   = $mailuser;
        $mail->Password   = $mailpassword; // SMTP password
        $mail->setFrom($mailsendfrom, "Deutsche Herzstiftung e.V.");
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;       //     or `PHPMailer::ENCRYPTION_SMTPS` above

        //Recipients
        $mail->setFrom('info@herzstiftung.de', 'DHS');
        $mail->addAddress("schramm@objectix.de", 'DHS'); // Add a recipient
        $mail->addReplyTo('info@herzstiftung.de', 'DHS Backend');

        // Content
        $mail->isHTML(true); // Set email format to HTML
        $mail->Subject = 'Cleanup Z2';
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        echo "[FUNC mail_att] Sende Mail an schramm@objectix.de...\n";
        $mail->send();
        echo "[FUNC mail_att] Mail erfolgreich versendet.\n";

    } catch (Exception $e) {
        echo "[FUNC mail_att][FEHLER] Message could not be sent. Mailer Error: {$mail->ErrorInfo}\n";
    }
        */
}

function getUmlauteArray()
{
    return array('Ã¼' => 'ü', 'Ã¤' => 'ä', 'Ã¶' => 'ö', 'Ã–' => 'Ö', 'ÃŸ' => 'ß', 'Ãœ' => 'Ü');
}

function fixeUmlaute($message)
{
    echo "[FUNC fixeUmlaute] Ursprünglicher Text:\n";
    echo $message . "\n";

    $umlaute = getUmlauteArray();
    foreach ($umlaute as $key => $value) {
        $message = str_replace($key, $value, $message);
    }

    echo "[FUNC fixeUmlaute] Bereinigter Text:\n";
    echo $message . "\n";

    return $message;
}
