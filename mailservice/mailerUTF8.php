<?php

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

include '/home/adapter/crons/connect.php';

require '/home/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

if (isset($_SERVER['HTTP_ORIGIN'])) {
    // Decide if the origin in $_SERVER['HTTP_ORIGIN'] is one
    // you want to allow, and if so:

    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    header('Access-Control-Allow-Credentials: true');
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

    header('Access-Control-Max-Age: 86400'); // cache for 1 day
    console . log("ORIGIN");
    console . log($_SERVER['HTTP_ORIGIN']);
}
//$output .= file_get_contents('php://input');

///////////////////////
if (isset($_GET['debug'])) {
    $debug = 1;
} else {
    $debug = 0;
}

$output = "############ *nl* ";
$output .= "\ndebug: " . $debug . " *nl* ";
$output .= "\n############ *nl* ";

///////////////////////
$attributes = ['mailtext', 'empfaenger', 'subject'];

if ($debug == 0) {

    $output .= "\nGetting data from POST *nl* ";
    foreach ($attributes as $attribute) {
        if ($_POST[$attribute] == "") {
            $output .= "\nMissing " . $attribute . " *nl* ";
            return;
        }
    }
    $output .= "\nData got *nl* ";

} else {

    $output .= "\nSetting data for Testmail *nl* ";
    $_POST['empfaenger'] = "dhs@objectix.de";
    $_POST['subject']    = "testnachricht";
    $_POST['mailtext']   = "TEST-BODY";

}
$output .= "\n####Before fraud check######## *nl* ";

$mailtext = ($_POST['mailtext']);
$output .= "\nempfaenger: " . $_POST['empfaenger'] . " *nl* ";
$output .= "\nsubject: " . $_POST['subject'] . " *nl* ";
$output .= "\nmailtext: ---shortened--- *nl* ";
$output .= "\n############ *nl* ";

$checksum = hash('sha256', $_POST['empfaenger'] . $_POST['subject'] . $_POST['mailtext']);

if ((strpos($_POST['subject'], "Tagesreport", 0) < 0) && $_POST['subject'] != 'Ihre Kennwort-Anfrage' && $_POST['subject'] != 'Ihr Sprechstundeneintrag wurde übermittelt!' && $_POST['subject'] != 'Ihr Registrierungslink') {

    $sql_age = ("select checksum from mailer where checksum = '" . $checksum . "' and (subject != 'Ihre Kennwort-Anfrage' and subject != 'Ihr Sprechstundeneintrag wurde übermittelt!' and subject != 'Ihr Registrierungslink')");
    $result  = $dbAdapter->query($sql_age);
    while ($obj = $result->fetch_object()) {
        $output .= "\nwhile checksum is " . $obj->checksum . " *nl* ";
        if ($obj->checksum != null && $obj->checksum != "") {
            $output .= "\nFRAUD " . $obj->timestamp . " *nl* ";
            $_POST['mailtext']   = "Mail to " . $_POST['empfaenger'] . " ... " . $_POST['subject'];
            $_POST['empfaenger'] = "fraud@objectix.de";
            $_POST['subject']    = "Multi-Email-Sendout detected";
        }
    }
}
/*
$sql_age = ("select min(time_to_sec(timediff(now(), timestamp))) as age from mailer where address = '" . $_POST['empfaenger'] . "'");
$output .= "\nAGE :" . $sql_age . " *nl* ";
$result = $dbAdapter->query($sql_age);
while ($obj = $result->fetch_object()) {
$output .= "\nwhile age is " . $obj->age . " *nl* ";
if ($obj->age != NULL && $obj->age<5) {
$output .= "\nFRAUD " . $obj->age . " *nl* ";
$_POST['mailtext'] = "Mail to " . $_POST['empfaenger'] . " ... " . $_POST['subject'];
$_POST['empfaenger'] = "fraud@objectix.de";
$_POST['subject'] = "Multi-Email-Sendout detected";
}
}
$output .= "\n####After fraud check######## *nl* ";
$output .= "\nempfaenger: " . $_POST['empfaenger'] . " *nl* ";
$output .= "\nsubject: " . $_POST['subject'] . " *nl* ";
$output .= "\nmailtext: " . $_POST['mailtext'] . " *nl* ";
$output .= "\n############ *nl* ";
 */

$today    = date("d.m.Y", time());
$absender = "info@herzstiftung.de";

$origin = "DHS";
if (strpos($mailtext, "Herzforschung") > 0) {
    $origin = "DSHF";
}

$output .= "\n* start sending *nl* ";

// Documentation
$uuidv4 = guidv4();

$myfile = fopen('/home/adapter/correspondence/' . $uuidv4 . '.html', "w");
fwrite($myfile, utf8_encode($mailtext));
fclose($myfile);
$output .= "\n* archived to /home/adapter/correspondence/$uuidv4.html *nl* ";

$link      = "https://adapter.herzstiftung.de/correspondence/" . $uuidv4 . ".html";
$sql_admin = ("insert into useraction (action, email) values ('Mail gesendet (<a href=\"" . $link . "\">" . $link . "</a>)', '" . $_POST['empfaenger'] . "')");
$output .= "\n* " . $sql_admin . " *nl* ";
mysqli_query($dbAdapter, $sql_admin);

// /Documentation
$output .= "\ndocumented in mailer-table<br/>";
$sql_mailer = ("insert into mailer (address, subject, content, checksum) values ('" . $_POST['empfaenger'] . "', '" . utf8_encode($_POST['subject']) . "', '" . $link . "', '" . $checksum . "')");
mysqli_query($dbAdapter, $sql_mailer);
//$output .= "\n* " . $sql_admin . " *nl* ";

$bcc = "";
if (isset($_POST['bcc'])) {
    $bcc = $_POST['bcc'];
}
//mail_att("schramm@objectix.de", "KOPIE: " . $_POST['subject'], $output, $absender, $absender, $absender, "", $debug);
$bcc = "";
if (isset($_POST['bcc'])) {
    $bcc = $_POST['bcc'];
}
echo $_POST['empfaenger'] . " " . $bcc . " " . $_POST['subject'];

mail_att($_POST['empfaenger'], $bcc, $_POST['subject'], $mailtext, $absender, $absender, $absender, "", $debug, $sendername);
$output .= "\nMail sent!" . " *nl* ";

echo $output;

function __mail_att($to, $bcc, $subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug, $sendername)
{

    //if ($to=="lur.murschall@t-online.de") {
    //    $to="special@objectix.de";
    //}
    $mail = new PHPMailer(true);
    global $output;
    global $dbAdapter;

    global $origin;

    global $mailhost;
    global $mailuser;
    global $mailpassword;
    global $mailsendfrom;

    global $mailhost_DSHF;
    global $mailuser_DSHF;
    global $mailpassword_DSHF;
    global $mailsendfrom_DSHF;

    if ($bcc == "") {
        $bcc = "dhs@objectix.de";
    }

    try {

        // KIS
        if ($origin == "DHS") {
            $sendername     = ("=?UTF-8?B?" . base64_encode("Deutsche Herzstiftung e.V.") . "?=");
            $mail->Host     = $mailhost; // Set the SMTP server to send through
            $mail->Username = $mailuser;
            $mail->Password = $mailpassword; // SMTP password
            $mail->setFrom('info@herzstiftung.de', $sendername);
            $mail->addReplyTo('info@herzstiftung.de', '');

        } else {
            $sendername     = ("=?UTF-8?B?" . base64_encode("Deutsche Stiftung für Herzforschung") . "?=");
            $mail->Host     = $mailhost_DSHF; // Set the SMTP server to send through
            $mail->Username = $mailuser_DSHF;
            $mail->Password = $mailpassword_DSHF; // SMTP password
            $mail->setFrom('info@dshf.de', $sendername);
            $mail->addReplyTo('info@dshf.de', '');
        }

        $mail->isSMTP();
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS; // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;                            // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

        $mail->CharSet = 'UTF-8';

                             // Content
        $mail->isHTML(true); // Set email format to HTML
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        // SENDING

        if ($debug == 1) {
            $output .= "\n+++ debug send *nl* ";
            $mail->addAddress('schramm@objectix.de', 'DHS'); // Add a recipient

        } else {
            $output .= "\n+ send normally *nl* ";
            $mail->addAddress($to, 'herzstiftung.de'); // Add a recipient
            $mail->addBcc($bcc, 'herzstiftung.de');    // Add a recipient
        }
        $output .= "\n+ sending *nl* ";
        if ($subject != "Multi-Email-Sendout detected") {
            //if ($to!="bludzuweitwerner@gmail.com") {
            $mail->send();
            //}
        } else {
            echo ">>Multi-Email-Sendout detected to " . $to;
        }

        if ($subject == "TEST BA MAILER") {
            $sql_admin = ("insert into logbook (job, message, full, color) values ('mailer', 'Mailsystem OK', 'Message send', 'green')");
            mysqli_query($dbAdapter, $sql_admin);
        }

    } catch (Exception $e) {

        $output .= "\nMessage could not be sent. Mailer Error: {$mail->ErrorInfo}<br/>";

        $sql_admin = ("insert into logbook (job, message, full, color) values ('mailer', 'Mailsystem FAILED', '" . $output . "', 'red')");
        mysqli_query($dbAdapter, $sql_admin);

    }
}

function guidv4($data = null)
{
    // Generate 16 bytes (128 bits) of random data or use the data passed into the function.
    $data = $data ?? random_bytes(16);
    assert(strlen($data) == 16);

    // Set version to 0100
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    // Set bits 6-7 to 10
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

    // Output the 36 character UUID.
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}
