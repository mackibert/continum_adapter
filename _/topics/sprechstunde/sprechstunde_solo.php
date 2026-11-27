<html>
    <body>
<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
ini_set('memory_limit', '256M');

include '/home/adapter/crons/connect_adapter.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '/home/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

$debug = 1;

$cnt = 0;
$message  = "";
$mailtext = "";
//$email = $argv[1];

$message .= "==========================================\n";
$message .= "SE - Sprechstunden-Ausgabe\n";
$message .= "------------------------------------------\n";


if(!$dbAdapter) {
  exit("Verbindungsfehler: ".mysqli_connect_error());
}

//////////////////////////////    
// RETRIEVE DATA    
$last_frb_row = 0;

//$last_frb_row = "9000000";

$sql = ("select c.id as cid, c.*, u.*, c.birthdate as bd from consultation c, user u where c.userid = u.id and c.userid=" . $_GET['mnr'] . " order by c.id desc" );
//echo $sql;
$message .= "\n------------Sprechstunden-------------------\n";
//$message .= $sql . "\n";
$result = $dbAdapter->query($sql);
foreach ($result as $row) {

    ///Users/markusschramm/Downloads/Bauschild_1.pdf

    $gebDat = $row['bd'];
    if (isset($gebDat) && strlen($gebDat)>4) {
        $gebDat = substr($gebDat,0,10);
    }
    // //echo "\n------------Data-------------------\n";
    $mailtext = "<h2>Anfrage an die Online-Sprechstunde</h2>";

    $mailtext .= "ID: " . $row['id'] . "/" . $row['consultationuuid'] . "<br>";
    $mailtext .= "Name: " . utf8_decode($row['firstname']) . " " . utf8_decode($row['lastname']) . "<br>";
    $mailtext .= "Mitgliedsnummer: " . $row['id'] . "<br>";
    $mailtext .= "E-Mail-Adresse: " . $row['email'] . "<hr>";
    $mailtext .= "Geburtsdatum: " . $gebDat . "<br>";
    $mailtext .= "Gr&ouml;sse: " . $row['height'] . "<br>";
    $mailtext .= "Gewicht: " . $row['weight'] . "<hr>";
    $mailtext .= "Thema: " . utf8_decode($row['issue']) . "<br>";
    $mailtext .= "<h3>Frage</h3> " . utf8_decode($row['question']) . "<hr>";  

    $mailtext .= "<br>";
    $mailtext .= "<h3>Diagnosen</h3>";
    $sql_d = ("select * from consultation_diagnose where consultationid = '" . $row['consultationuuid'] . "'");
    $message .= $sql_d . "\n";
    $result_d = $dbAdapter->query($sql_d);
    foreach ($result_d as $row_d) {
        $mailtext .= "Diagnose: " . utf8_decode($row_d['diagnose']) . "<br>";  
        $mailtext .= "Zeitpunkt: " . utf8_decode($row_d['determination']) . "<hr>";  
    }

    $mailtext .= "<br>";
    $mailtext .= "<h3>Medikation</h3>";
    $sql_m = ("select * from consultation_medication where consultationid = '" . $row['consultationuuid'] . "'");
    $message .= $sql_m . "\n";
    $result_m = $dbAdapter->query($sql_m);
    foreach ($result_m as $row_m) {
        $mailtext .= "Medikament: " . utf8_decode($row_m['medicine']) . "<br>";
        $mailtext .= "Dosierung: " . utf8_decode($row_m['dose']) . "<hr>";  
    }

    $mailtext .= "<br>";
    $dateien = [];
    /*
    $mailtext .= "<h3>Dateianh&auml;nge</h3>";
    $sql_f = ("select * from consultation_file where consultationid = '" . $row['consultationuuid'] . "'");
    //echo $sql_f;
    $message .= $sql_f . "\n";
    $result_f = $dbAdapter->query($sql_f);
    $dateien = [];
    foreach ($result_f as $row_f) {
        //$mailtext .= "Download: <a href='https://adapter.herzstiftung.de/09ff9240-f4f4-435c-8741-b801f808e96b/" . $row_f['consultationfileid'] . "'>Anhang</a><br>";  
        array_push($dateien, "/var/files/" . $row_f['consultationfileid']); 
    }
*/
    
    if ($debug==1) {
        //echo "Send Mail";
        sendMail("schramm@objectix.de", "Sprechstundenanfrage", $mailtext, $dateien, $dbAdapter);
    } else {
        //sendMail("schramm@objectix.de", "Sprechstundenanfrage", $mailtext, $dateien, $dbAdapter);
        //sendMail("sprechstunde@herzstiftung.de", "Sprechstundenanfrage", $mailtext, $dateien, $dbAdapter);
    }
    echo utf8_encode($mailtext);
    echo "<hr>";
        
}
$cnt = $result->num_rows;

mysqli_close($dbAdapter);


//echo $message;
//echo "------------------------------<br/>";
//echo $mailtext;


/////////////////////////////////////
// get Filename for fileId
function getFilename($dbAdapter, $id) {
   
    $sql = ("select * from consultation_file where consultationfileid=\"" . $id . "\"");
    // //echo $sql;
    $result = $dbAdapter->query($sql);
    foreach ($result as $row) {
        if (isset($row)) {
            return $row['filename'];
        }
    }

}
/////////////////////////////////////
// prepare the mail
function sendMail($email, $betreff, $mailtext, $dateien, $dbAdapter) {
    //echo "Sent Mail 1";
    $absender   = "info@herzstiftung.de";
    $betreff    = "Sprechstunden-Daten";
    $antwortan  = "info@herzstiftung.de";
    $header = "From: info@herzstiftung.de";
    
    if ($email) {
        //echo "Sent Mail 2";
        mail_att($email, $betreff, $mailtext, $absender, $absender, $absender, $dateien, $dbAdapter);
    } else {
        // //echo $mailtext;
    } 
    
}



/////////////////////////////////////
// just send the mail
function __mail_att($to, $subject, $message, $sender, $sender_email, $reply_email, $dateien, $dbAdapter) {   
    
    $mail = new PHPMailer(true);

    global $mail_user;
    global $mail_password;

    //try {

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
           /*
            //echo "> " . $datei . "\n";
            try {
                $size = filesize($datei);
                //echo "> " . $size . "\n";
                $data = file_get_contents($datei);
                $type = mime_content_type($datei);
                
                $attachments[] = array("name"=>$name, "size"=>$size, "type"=>$type, "data"=>$data);

            } catch (Exception $exc) {
                //echo "File not found";
            }
            */
        }

        //echo "Preparing to send to " . $to;
        $mail->isSMTP();                                            // Send using SMTP
        $mail->Host       = 'smtp.ionos.de';                    // Set the SMTP server to send through
        $mail->SMTPAuth   = true;
        $mail->Username   = $mail_user;                     // SMTP username
        $mail->Password   = $mail_password;                               // SMTP password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;                                    // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

        // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

        //Recipients
        $mail->setFrom('info@dhs-frankfurt.de', 'DHS');
        $mail->addAddress($to, 'DHS');     // Add a recipient
        $mail->addReplyTo('info@dhs-frankfurt.de', 'DHS Backend');
        //$mail->addBCC('dhs@objectix.de');

        // Attachments
        //echo "Adding attachments";
        foreach($attachments AS $dat) {
            $mail->addAttachment("/var/files/" . $dat['name'], getFilename($dbAdapter, $dat['name']));    // Optional name
        }

        // Content
        //echo "finalize1";
        $mail->isHTML(true);                                  // Set email format to HTML
        $mail->Subject = 'Sprechstundenanfrage';
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);
        //echo "finalize2";
        //$mail->send();
        //echo "finalize3";

        //echo ".......done.......";

        /*
    } catch (Exception $e) {
        //echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }
    */

}

function getUmlauteArray() { 
    return array( 'Ã¼'=>'ü', 'Ã¤'=>'ä', 'Ã¶'=>'ö', 'Ã–'=>'Ö', 'ÃŸ'=>'ß', 'Ãœ'=>'Ü');
}

function fixeUmlaute($message) {
    //echo $message;
    $umlaute = getUmlauteArray();
    foreach ($umlaute as $key => $value) {
        $message = str_replace($key, $value, $message);
    } 
    return $message;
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
    //// //echo 'PDF herunterladen: <a href="'.$pdfName.'">'.$pdfName.'</a>';

 }
*/

?>

</body>
</html>