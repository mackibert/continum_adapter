<?php
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

// Basis-Includes
echo "Lade Basic-Includes...\n";
include '/data/app/paths.php';
include $project_root .	'helper/dbAdapter.php';
//include $project_root .	'helper/dbNav.php';
//require_once $project_root .	'helper/mailfunctions.php';
require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

// Zentrale Konfiguration aus der globalen .env (statt Hardcoding)
require_once '/data/app/vhosts/adapter/_/topics/env_loader.php';
$cfg = loadEnv('/data/app/vhosts/adapter/.env');

ini_set('display_errors', '1');
error_reporting(E_ALL);

echo "=== Sprechstunden-Export Skript gestartet ===\n";
echo "Ausführungszeit: " . date('Y-m-d H:i:s') . "\n";
echo "Kommandozeile: /usr/bin/php /data/app/vhosts/adapter/_/topics/sprechstunde/sprechstunde.php\n\n";
echo "ACHTUNG: Viele hartcodings!!!!\n";

// Environment
$env = "live";
echo "Environment: " . $env . "\n";

$debug = 0; 
echo "Debug-Modus: " . ($debug == 1 ? "AN" : "AUS") . "\n"; 
echo "=== START Sprechstunden-Export Skript ===\n";
echo "Ausführungszeit: " . date('Y-m-d H:i:s') . "\n";
echo "Kommandozeile: /usr/bin/php /data/app/vhosts/adapter/_/topics/sprechstunde/sprechstunde.php\n\n";


// Basis-Includes
echo "Lade Individual-Includes...\n";
include $project_root . 'helper/connect_ohne_nav.php';

echo "  - paths.php geladen\n";
include $project_root .	'helper/dbAdapterLive.php';
echo "  - dbAdapterLive.php geladen\n";

// DB-Zugang zentral aus der globalen .env (DB_ADAPTER_* = Stage)
$dbAdapter = mysqli_connect(
    $cfg['DB_ADAPTER_HOST'],
    $cfg['DB_ADAPTER_USER'],
    $cfg['DB_ADAPTER_PASS'],
    $cfg['DB_ADAPTER_NAME']
);


echo "\nMail-Konfiguration...\n";
// SMTP-Zugang zentral aus der globalen .env (SMTP_DHS_*)
$mailhost     = $cfg['SMTP_DHS_HOST'];
echo "  - SMTP Host: " . $mailhost . "\n";
$mailuser     = $cfg['SMTP_DHS_USER'];
echo "  - SMTP User: " . $mailuser . "\n";
$mailpassword = $cfg['SMTP_DHS_PASSWORD'];
echo "  - SMTP Password: [gesetzt]\n";
$mailsendfrom = $cfg['SMTP_DHS_FROM'];
echo "  - Mail-Absender: " . $mailsendfrom . "\n";

$cnt = 0;
$message  = "";
$mailtext = "";
//$email = $argv[1];

$message .= "==========================================\n";
$message .= "SE - Sprechstunden-Export\n";
$message .= "------------------------------------------\n";

global $dbAdapter;

echo "\nPrüfe Datenbankverbindung...\n";
if(!$dbAdapter) {
  echo "FEHLER: Datenbankverbindung fehlgeschlagen!\n";
  exit("Verbindungsfehler: ".mysqli_connect_error());
}
echo "Datenbankverbindung erfolgreich hergestellt\n";

//////////////////////////////    
// RETRIEVE DATA
echo "\n=== DATEN ABRUFEN ===\n";    

if (isset($given_date)) {
    $last_frb_date = $given_date;
    $day_after_last_frb_date = date('Y-m-d', strtotime($last_frb_date . ' +1 day'));
    echo "Lade Abrufdatum aus Parameter: " . $last_frb_date . " to " . $day_after_last_frb_date . "\n";
    echo "\n=== SPRECHSTUNDEN VERARBEITEN ===\n";
    $sql = ("select c.id as cid, c.*, u.*, c.birthdate as bd from consultation c, user u where c.userid = u.id and c.created_at>'" . $last_frb_date . "' and c.created_at<'" . $day_after_last_frb_date . "' order by c.id desc" );

} else {
    $last_frb_date = "2099-01-01 00:00:00";
    echo "Lade letztes Abrufdatum...\n";

    $sql = ("SELECT max(sValueX) as sValueX FROM properties where keyx='last_consultation_date'");
    echo "SQL: " . $sql . "\n";
    $message .= $sql . "\n";
    $result = $dbAdapter->query($sql);
    foreach ($result as $row) {
        if (isset($row)) {
            $last_frb_date = $row['sValueX'];
            echo "Letztes Abrufdatum gefunden: " . $last_frb_date . "\n";
            $message .= "Last row: " . $last_frb_date . "\n";
        }
    }

    $message .= "starting from last_row " . $last_frb_date;
    echo "Starte Abruf ab: " . $last_frb_date . "\n";
    $message .= "------------------------------------------\n";
    $summe = 0;
    $dateien = [];


    echo "\n=== SPRECHSTUNDEN VERARBEITEN ===\n";
    $sql = ("select c.id as cid, c.*, u.*, c.birthdate as bd from consultation c, user u where c.userid = u.id and c.created_at>'" . $last_frb_date . "' order by c.id desc" );
    //$sql = ("select c.id as cid, c.*, u.*, c.birthdate as bd from consultation c, user u where c.userid = u.id and c.created_at>'2025-12-08' and c.created_at<'2026-01-01' order by c.id desc" );
}

echo "SQL: " . $sql . "\n";
$message .= "\n------------Sprechstunden-------------------\n";
$message .= $sql . "\n";
$result = $dbAdapter->query($sql);
echo "Gefundene Sprechstunden: " . $result->num_rows . "\n\n";
foreach ($result as $row) {
    echo "--- Verarbeite Sprechstunde ID: " . $row['id'] . " / UUID: " . $row['consultationuuid'] . " ---\n";

    
    ///Users/markusschramm/Downloads/Bauschild_1.pdf

    $gebDat = $row['bd'];
    echo "Geburtsdatum verarbeiten: " . ($gebDat ?: 'nicht vorhanden') . "\n";
    if (isset($gebDat) && strlen($gebDat)>4) {
        $gebDat = substr($gebDat,0,10);
        echo "Geburtsdatum formatiert: " . $gebDat . "\n";
    }
    // echo "\n------------Data-------------------\n";
    echo "Erstelle Mail-Text...\n";
    $mailtext = "<h2>Anfrage an die Online-Sprechstunde</h2>";

    $mailtext .= "ID: " . $row['id'] . "/" . $row['consultationuuid'] . "<br>";
    $mailtext .= "Name: " . normalize_text($row['firstname'] ?? '') . " " . normalize_text($row['lastname']) . "<br>";
    $mailtext .= "Mitgliedsnummer: " . $row['id'] . "<br>";
    $mailtext .= "E-Mail-Adresse: " . $row['email'] . "<hr>";
    $mailtext .= "Geburtsdatum: " . $gebDat . "<br>";
    $mailtext .= "Gr&ouml;sse: " . $row['height'] . "<br>";
    $mailtext .= "Gewicht: " . $row['weight'] . "<hr>";
    $mailtext .= "Thema: " . normalize_text($row['issue'] ?? '') . "<br>";
    $mailtext .= "<h3>Frage</h3> " . normalize_text($row['question'] ?? '') . "<hr>";  

    $mailtext .= "<br>";
    $mailtext .= "<h3>Diagnosen</h3>";
    echo "Lade Diagnosen...\n";
    $sql_d = ("select * from consultation_diagnose where consultationid = '" . $row['consultationuuid'] . "'");
    $message .= $sql_d . "\n";
    $result_d = $dbAdapter->query($sql_d);
    echo "  - Gefundene Diagnosen: " . $result_d->num_rows . "\n";
    foreach ($result_d as $row_d) {
        echo "  - Diagnose: " . $row_d['diagnose'] . "\n";
        $mailtext .= "Diagnose: " . normalize_text($row_d['diagnose'] ?? '') . "<br>";  
        $mailtext .= "Zeitpunkt: " . normalize_text($row_d['determination'] ?? '') . "<hr>";  
    }

    $mailtext .= "<br>";
    $mailtext .= "<h3>Medikation</h3>";
    echo "Lade Medikation...\n";
    $sql_m = ("select * from consultation_medication where consultationid = '" . $row['consultationuuid'] . "'");
    $message .= $sql_m . "\n";
    $result_m = $dbAdapter->query($sql_m);
    echo "  - Gefundene Medikamente: " . $result_m->num_rows . "\n";
    foreach ($result_m as $row_m) {
        echo "  - Medikament: " . $row_m['medicine'] . " (" . $row_m['dose'] . ")\n";
        $mailtext .= "Medikament: " . normalize_text($row_m['medicine'] ?? '') . "<br>";
        $mailtext .= "Dosierung: " . normalize_text($row_m['dose'] ?? '') . "<hr>";  
    }

    $mailtext .= "<br>";
    $mailtext .= "<h3>Dateianh&auml;nge</h3>";
    echo "Lade Dateianhänge...\n";
    $sql_f = ("select * from consultation_file where consultationid = '" . $row['consultationuuid'] . "'");
    //echo $sql_f;
    $message .= $sql_f . "\n";
    $result_f = $dbAdapter->query($sql_f);
    echo "  - Gefundene Dateien: " . $result_f->num_rows . "\n";
    $dateien = [];
    foreach ($result_f as $row_f) {
        //$mailtext .= "Download: <a href='https://adapter.herzstiftung.de/09ff9240-f4f4-435c-8741-b801f808e96b/" . $row_f['consultationfileid'] . "'>Anhang</a><br>";  
        $filePath = "/data/app/dhs_adapter/files/" . $row_f['consultationfileid'];
        echo "  - Datei: " . $row_f['consultationfileid'] . "\n";
        array_push($dateien, $filePath); 
    }

    $last_frb_date = $row['cid'] + 1;
    
    echo "\nVersende Mail...\n";
    if ($debug==1) {
        //sendMail("schramm@objectix.de", "Sprechstundenanfrage", $mailtext, $dateien, $dbAdapter);
        sendMail("schramm@objectix.de", "Sprechstundenanfrage", $mailtext, $dateien, $dbAdapter);

        echo "DEBUG-MODUS: Mail-Versand simuliert\n";
        echo "MAIL SENT " . $mailtext . "\n";
    } else {

        echo "Sende Mail an: schramm@objectix.de\n";
        sendMail("schramm@objectix.de", "Sprechstundenanfrage", $mailtext, $dateien, $dbAdapter);
        echo "Sende Mail an: sprechstunde@herzstiftung.de\n";
        sendMail("sprechstunde@herzstiftung.de", "Sprechstundenanfrage", $mailtext, $dateien, $dbAdapter);
    }
    echo "Sprechstunde ID " . $row['id'] . " erfolgreich verarbeitet\n\n";
    

    
}
$cnt = $result->num_rows;

echo "\n=== ABSCHLUSS ===\n";
echo "Anzahl verarbeitete Sprechstunden: " . $cnt . "\n";
$message .= "\n------------Logbook-Entry-------------------\n";
$sql_admin = "insert into logbook (job, message, full) values ('Sprechstunde', 'Sprechstunden-Daten', '" . mysqli_real_escape_string($dbAdapter, $message) . "')";
echo "Erstelle Logbook-Eintrag...\n";
$message .= $sql_admin . "\n";
mysqli_query($dbAdapter, $sql_admin);
echo "Logbook-Eintrag erstellt\n";
//echo "Sprechstunden-Daten übertragen\n";

if (!isset($given_date)) {
    $sql_admin = ("insert into properties (keyx, sValueX) values ('last_consultation_date', NOW())");
    echo "Aktualisiere letztes Abrufdatum...\n";
}
$message .= "\n------------Sprechstunden-------------------\n";
$message .= $sql_admin . "\n";
if (mysqli_query($dbAdapter, $sql_admin)) {
    echo "Letztes Abrufdatum erfolgreich aktualisiert auf: " . $last_frb_date . "\n";
    $message .= "Record updated successfully to " . $last_frb_date ;
} else {
    echo "FEHLER beim Aktualisieren des Abrufdatums: " . mysqli_error($dbAdapter) . "\n";
    $message .= "Error updating record: ";
}

echo "Schließe Datenbankverbindung...\n";
mysqli_close($dbAdapter);
echo "\n=== ENDE Sprechstunden-Export Skript ===\n";
echo "Erfolgreich abgeschlossen um: " . date('Y-m-d H:i:s') . "\n";


/////////////////////////////////////
// get Filename for fileId
/*
function getFilename($dbAdapter, $id) {
    
    $sql = ("select * from consultation_file where consultationfileid=\"" . $id . "\"");
    // echo $sql;
    $result = $dbAdapter->query($sql);
    foreach ($result as $row) {
        if (isset($row)) {
            echo "    [getFilename] Dateiname für UUID " . $id . ": " . $row['filename'] . "\n";
            return $row['filename'];
        }
    }
    echo "    [getFilename] WARNUNG: Kein Dateiname gefunden für UUID: " . $id . "\n";
    return null;
}

/////////////////////////////////////
// prepare the mail
function sendMail($email, $betreff, $mailtext, $dateien, $dbAdapter) {
    $absender   = "info@herzstiftung.de";
    $betreff    = "Sprechstunden-Daten";
    $antwortan  = "info@herzstiftung.de";
    $header = "From: info@herzstiftung.de";
    
    if ($email) {
        mail_att($email, $betreff, $mailtext, $absender, $absender, $antwortan, $dateien, $dbAdapter);
    } else {
        // echo $mailtext;
    } 
    
}
*/


/////////////////////////////////////
// just send the mail

/////////////////////////////////////
// prepare the mail
function sendMail($email, $betreff, $mailtext, $dateien, $dbAdapter) {
    global $debug;
    echo "  [sendMail] Bereite Mail-Versand vor...\n";
    echo "  [sendMail] Empfänger: " . $email . "\n";
    // Diese Werte waren vorher auch so gesetzt
    $absender   = "info@herzstiftung.de";
    $betreff    = "Sprechstunden-Daten";
    $antwortan  = "info@herzstiftung.de";
    echo "  [sendMail] Anhänge: " . count($dateien) . "\n";

    if ($email) {
       //mailTo($email, $betreff, $mailtext);
        mail_mail($email, '', $betreff, $mailtext, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', $dateien, $debug);

    /*
	 mail_att(
            $email,
            $betreff,
            $mailtext,
            $absender,
            $absender,
            $antwortan,
            $dateien,
            $dbAdapter
        );
*/
        echo "  [sendMail] Mail-Versand abgeschlossen\n";
    } else {
        // Kein Empfänger -> nichts senden
        echo "  [sendMail] FEHLER: Keine E-Mail-Adresse angegeben\n";
        error_log("[sendMail] Keine E-Mail-Adresse angegeben, Mail wird nicht versendet.");
    }
}

/////////////////////////////////////
// just send the mail (ohne Rekursion, speicherschonender)
/*
function __mail_att($to, $subject, $htmlMessage, $sender, $sender_email, $reply_email, $dateien, $dbAdapter) {
    echo "    [mail_att] Starte Mail-Versand...\n";
    echo "    [mail_att] Empfänger: " . $to . "\n";
    echo "    [mail_att] Betreff: " . $subject . "\n";
    $mail = new PHPMailer(true);

    // SMTP-Parameter kommen von außen (z. B. aus mailfunctions.php)
    global $mailhost;
    global $mailuser;
    global $mailpassword;
    global $mailsendfrom;

    // Grenzwerte wie im Original (ca. 30 MB / 40 MB)
    $maxAttachmentsSize   = 32153792; // ~30,6 MB: bis hier Anhänge erlauben
    $maxTotalMessageSize  = 41153792; // ~39,2 MB: darüber keine Mail mehr mit Anhängen
    echo "    [mail_att] Max Anhang-Größe: " . number_format($maxAttachmentsSize / 1024 / 1024, 2) . " MB\n";
    echo "    [mail_att] Max Gesamt-Größe: " . number_format($maxTotalMessageSize / 1024 / 1024, 2) . " MB\n";

    $messagesize = 0;
    $tooBig      = false;
    $skipped     = [];

    // Debug-Ausgabe für Nachvollziehbarkeit
    // echo "[mail_att] Sende an {$to}, Betreff: {$subject}\n";

    try {
        // Normalisiere $dateien zu Array
        if (!is_array($dateien)) {
            $dateien = ($dateien ? array($dateien) : []);
        }

        // PHPMailer vorbereiten
        echo "    [mail_att] Konfiguriere PHPMailer (SMTP)...\n";
        $mail->isSMTP();
        $mail->Host       = $mailhost;
        $mail->Username   = $mailuser;
        $mail->Password   = $mailpassword;
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;

        $mail->setFrom($mailsendfrom, "Deutsche Herzstiftung e.V.");
        $mail->addAddress($to, 'DHS');
        $mail->addReplyTo($reply_email ?: 'info@dhs-frankfurt.de', 'DHS Backend');
        $mail->addBCC('dhs@objectix.de');
        echo "    [mail_att] Mail-Header konfiguriert\n";

        // Attachments prüfen und anhängen
        echo "    [mail_att] Verarbeite " . count($dateien) . " Anhänge...\n";
        foreach ($dateien as $key => $val) {
            if (empty($val)) {
                continue;
            }

            $filePath = is_int($key) ? $val : $key;
            echo "    [mail_att] Prüfe Anhang: " . basename($filePath) . "\n";

            if (!file_exists($filePath) || !is_readable($filePath)) {
                echo "    [mail_att] FEHLER: Anhang nicht lesbar: {$filePath}\n";
                error_log("[mail_att] Anhang nicht lesbar: {$filePath}");
                continue;
            }

            $size = filesize($filePath);
            echo "    [mail_att] Dateigröße: " . number_format($size / 1024, 2) . " KB\n";
            $messagesize += $size;

            // echo "[mail_att]  Anhang: {$filePath} ({$size} Bytes), Gesamt: {$messagesize}\n";

            // Obergrenze für gesamte Nachricht prüfen
            if ($messagesize > $maxTotalMessageSize) {
                echo "    [mail_att] WARNUNG: Maximale Nachrichtengröße überschritten (" . number_format($messagesize / 1024 / 1024, 2) . " MB)\n";
                $tooBig = true;
                $skipped[] = $filePath;
                error_log("[mail_att] Nachricht zu groß, weitere Anhänge werden nicht angefügt. Gesamtgröße: {$messagesize}");
                break;
            }

            // Obergrenze für Anhänge -> diesen und weitere Anhänge nicht mehr anhängen
            if ($messagesize > $maxAttachmentsSize) {
                echo "    [mail_att] WARNUNG: Anhang übersprungen wegen Größenbeschränkung\n";
                $skipped[] = $filePath;
                error_log("[mail_att] Anhang wegen Größe ausgelassen: {$filePath}");
                continue;
            }

            // consultationfileid ist der Name der Datei (UUID)
            $fileId       = basename($filePath);
            $displayName  = getFilename($dbAdapter, $fileId);
            if (!$displayName) {
                $displayName = $fileId; // Fallback
            }
            echo "    [mail_att] Füge Anhang hinzu: " . $displayName . "\n";

            $mail->addAttachment($filePath, $displayName);
        }
        echo "    [mail_att] Gesamt-Nachrichtengröße: " . number_format($messagesize / 1024 / 1024, 2) . " MB\n";

        // Hinweistext, falls Anhänge ausgelassen wurden
        if (!empty($skipped)) {
            $htmlMessage .= "<hr><strong>Hinweis:</strong> Einige Anhänge konnten aufgrund der maximalen E-Mail-Größe nicht mitgesendet werden. Bitte wenden Sie sich bei Rückfragen an schramm@objectix.de.<br>";
        }

        // Wenn die Nachricht insgesamt zu groß wäre, optional nur Info-Mail ohne Anhänge senden
        if ($tooBig) {
            // Nur Info in Log + Fehlermail, keine Versandversuche mit riesigen Mails
            $msg = "MESSAGE SIZE EXCEEDED " . $messagesize . " Bytes für Empfänger {$to}. Mail wurde ohne Anhänge versendet oder ggf. verworfen.";
            echo "    [mail_att] FEHLER: Nachricht zu groß, sende Fehler-Mail\n";
            error_log("[mail_att] {$msg}");
            sendErrorMail($dbAdapter, "FEHLER SPRECHSTUNDEN-MAIL (zu groß)", $msg);
            // Anhänge sind ohnehin nicht angehängt, wir senden die Mail nur mit Text
        }

        // Inhalt setzen
        echo "    [mail_att] Setze Mail-Inhalt (HTML)...\n";
        $mail->isHTML(true);
        $mail->Subject = 'Sprechstundenanfrage';
        $mail->Body    = $htmlMessage;
        $mail->AltBody = strip_tags($htmlMessage);

        // Mail senden
        echo "    [mail_att] Sende Mail via SMTP...\n";
        $mail->send();
        echo "    [mail_att] Mail erfolgreich versendet an: " . $to . "\n";
        echo ".";
    } catch (Exception $e) {
        $err = "Sprechstunden-Mail an {$to} konnte nicht gesendet werden: {$mail->ErrorInfo}";
        echo "    [mail_att] FEHLER beim Mail-Versand: " . $mail->ErrorInfo . "\n";
        error_log("[mail_att] {$err}");
        // Kein rekursiver Aufruf von mail_att mehr!
        sendErrorMail($dbAdapter, "FEHLER SPRECHSTUNDEN-MAIL (PHPMailer)", $err);
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }
}
   

/////////////////////////////////////
// Fehler-Mails ohne Anhänge und ohne Rekursion
function sendErrorMail($dbAdapter, $subject, $text) {
    echo "    [sendErrorMail] Sende Fehler-Mail: " . $subject . "\n";
    $mail = new PHPMailer(true);

    global $mailhost;
    global $mailuser;
    global $mailpassword;
    global $mailsendfrom;

    try {
        echo "    [sendErrorMail] Konfiguriere PHPMailer...\n";
        $mail->isSMTP();
        $mail->Host       = $mailhost;
        $mail->Username   = $mailuser;
        $mail->Password   = $mailpassword;
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;

        $mail->setFrom($mailsendfrom, "Deutsche Herzstiftung e.V.");
        $mail->addAddress("schramm@objectix.de", "Fehler Sprechstunde");
        $mail->addReplyTo($mailsendfrom, "DHS Backend");

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = nl2br($text);
        $mail->AltBody = $text;

        $mail->send();
        echo "    [sendErrorMail] Fehler-Mail erfolgreich gesendet\n";
    } catch (Exception $e) {
        // Letzte Eskalationsstufe: nur noch loggen
        echo "    [sendErrorMail] KRITISCHER FEHLER: Konnte Fehler-Mail nicht senden: " . $mail->ErrorInfo . "\n";
        error_log("[sendErrorMail] Error sending error mail: " . $mail->ErrorInfo);
    }
}


function __mail_att($to, $subject, $message, $sender, $sender_email, $reply_email, $dateien, $dbAdapter) {   
    
    $mail = new PHPMailer(true);
    
    global $mailhost;
    global $mailuser;
    global $mailpassword;
    global $mailsendfrom;
    
    $messagesize = 0;

    try {

        if(!is_array($dateien)) {
            $dateien = array($dateien);
        }   
    
        $attachments = array();
        foreach($dateien AS $key => $val) {
            if(is_int($key)) {
                $datei = $val;
                $name = basename($datei);
            } else {
                $datei = $key;
                $name = basename($val);
            }
            echo ">" . $datei . "\n";
            try {
                $size = filesize($datei);
                echo ">" . $size . "\n";
                $data = file_get_contents($datei);
                $type = mime_content_type($datei);
                
                $messagesize += $size;
                
                if ($messagesize<32153792) {
                    $attachments[] = array("name"=>$name, "size"=>$size, "type"=>$type, "data"=>$data);
                } else {
                    mail_att("schramm@objectix.de", "FEHLER SPRECHSTUNDEN-MAIL", "MESSAGE SIZE EXCEEDED, file suspended from sending " . $datei . " for " . $to , "info@herzstiftung.de","info@herzstiftung.de","info@herzstiftung.de", array(), $dbAdapter);
                    
                        $message .= "<hr><h1 style='font-color: red; color: red;'>Achtung</h1><hr>Die Datei " . $datei . " konnte nicht angeh&auml;ngt werden, da dadurch die maximale E-Mail-Gr&ouml;ße überschritten w&uuml;rde. Bitte wenden Sie sich an Markus Schramm (schramm@objectix.de) um den Sachverhalt zu kl&auml;ren.";
                }

            } catch (Exception $exc) {
                echo "File not found";
            }
            
        }
        
        if ($messagesize>41153792) {
            mail_att("schramm@objectix.de", "FEHLER SPRECHSTUNDEN-MAIL", "MESSAGE SIZE EXCEEDED " . $messagesize . " for " . $to , "info@herzstiftung.de","info@herzstiftung.de","info@herzstiftung.de", array(), $dbAdapter);
            
        } else {
            
        
        $mail->isSMTP();
        
        // Send using SMTP
        $mail->Host = $mailhost; // Set the SMTP server to send through
        $mail->Username = $mailuser;
        $mail->Password = $mailpassword; // SMTP password
        $mail->setFrom($mailsendfrom, "Deutsche Herzstiftung e.V.");
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;                                    // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

                                  // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

        //Recipients
        $mail->addAddress($to, 'DHS');     // Add a recipient
        $mail->addReplyTo('info@dhs-frankfurt.de', 'DHS Backend');
        $mail->addBCC('dhs@objectix.de');

        // Attachments
        foreach($attachments AS $dat) {
            $mail->addAttachment("/var/files/" . $dat['name'], getFilename($dbAdapter, $dat['name']));    // Optional name
        }

        // Content
        $mail->isHTML(true);                                  // Set email format to HTML
        $mail->Subject = 'Sprechstundenanfrage';
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        $mail->send();
        }
        echo '.';

    } catch (Exception $e) {
        mail_att("schramm@objectix.de", "FEHLER SPRECHSTUNDEN-MAIL", $e, "info@herzstiftung.de","info@herzstiftung.de","info@herzstiftung.de", array(), $dbAdapter);
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }

}
*/

function getUmlauteArray() { 
    return array( 'Ã¼'=>'ü', 'Ã¤'=>'ä', 'Ã¶'=>'ö', 'Ã–'=>'Ö', 'ÃŸ'=>'ß', 'Ãœ'=>'Ü');
}

function fixeUmlaute($message) {
    // echo $message;
    $umlaute = getUmlauteArray();
    foreach ($umlaute as $key => $value) {
        $message = str_replace($key, $value, $message);
    } 
    return $message;
}

/**
 * Robust UTF-8 Normalisierung (für DB-Daten)
 */
function normalize_text($text) {
    if (!is_string($text) || $text === '') return '';
    
    // HTML-Entities dekodieren
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    
    // Prüfe, ob bereits UTF-8
    if (mb_check_encoding($text, 'UTF-8')) {
        return $text;
    }
    
    // Versuche von ISO-8859-1 zu UTF-8
    $converted = @mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
    if ($converted !== false && mb_check_encoding($converted, 'UTF-8')) {
        return $converted;
    }
    
    // Fallback: UTF-8 Repair
    return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
}




 /*
function pdf($name, $content, $dateien) {

    
    // Erstellung des PDF Dokuments
    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);

    // Dokumenteninformationen
    $pdf->SetCreator(PDF_CREATOR);
    $pdf->SetAuthor("-");
    $pdf->SetTitle('Sprechstunde '.$name);
    $pdf->SetSubject('Sprechstunde '.$name);
    $pdf->SetProtection(array('print', 'copy'), '', null, 0, null);

    // Header und Footer Informationen
    $pdf->setHeaderFont(Array(PDF_FONT_NAME_MAIN, '', PDF_FONT_SIZE_MAIN));
    $pdf->setFooterFont(Array(PDF_FONT_NAME_DATA, '', PDF_FONT_SIZE_DATA));

    // Auswahl des Font
    $pdf->SetDefaultMonospacedFont(PDF_FONT_MONOSPACED);

    // Auswahl der MArgins
    $pdf->SetMargins(PDF_MARGIN_LEFT, PDF_MARGIN_TOP, PDF_MARGIN_RIGHT);
    $pdf->SetHeaderMargin(PDF_MARGIN_HEADER);
    $pdf->SetFooterMargin(PDF_MARGIN_FOOTER);

    // Automatisches Autobreak der Seiten
    $pdf->SetAutoPageBreak(TRUE, PDF_MARGIN_BOTTOM);

    // Image Scale 
    $pdf->setImageScale(PDF_IMAGE_SCALE_RATIO);

    // Schriftart
    $pdf->SetFont('dejavusans', '', 10);

    // Neue Seite
    $pdf->AddPage();

    // Fügt den HTML Code in das PDF Dokument ein
    $pdf->writeHTML($content, true, false, true, false, '');


    //Variante 2: PDF im Verzeichnis abspeichern:
    $pdf->Output(dirname(__FILE__).'/'.$name, 'F');
    //// echo 'PDF herunterladen: <a href="'.$pdfName.'">'.$pdfName.'</a>';

 }
*/

?>
