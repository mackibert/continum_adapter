<?php
include '/home/paths.php';
global $project_root;
include $project_root .	'helper/connect_adapter.php';
$debug = 0; //  All test for special date to schramm

//------------------------------------------

require '/home/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';



if (isset($_SERVER['HTTP_ORIGIN'])) {
    // Decide if the origin in $_SERVER['HTTP_ORIGIN'] is one
    // you want to allow, and if so:
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
}

// Access-Control headers are received during OPTIONS requests
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']))
    // may also be using PUT, PATCH, HEAD etc
    {
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    }

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }

    exit(0);
}

/******************************
 Aufruf-Parameter

 Keine              : Die aktuelle Bestellstatistik des Vortags wird an webseite versandt

 ernie=2024-09-02   :  Die Bestellstatistik des 2.9. wird versandt

 bert=1             : Es wird nur ausgegeben, keine Mail

 $debug=1           : Mail an schramm@
 */

$path               = "/export/";
$cnt                = 0;
$new_last_indicator = 0;
$message            = "";
$mitglieder         = "";
$spender            = "";

$heute         = date("Y-m-d");
$heute_display = date("d.m.Y");

if (isset($_GET['ernie'])) {
    //echo ($_GET['ernie']);
    $heute = date($_GET['ernie']);
    //echo ($heute);
    $heute_display = $_GET['ernie'];
}

$new_token   = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$filearray[] = [];

$message = "<b>Bestellstatistik vom " . $heute_display . "</b><br/>";
$message .= "------------------------------<br/>";
$message .= "<br/>";

/*
Bestellungen
*/

$new_token   = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$filearray[] = [];

$yesterday = date('Y-m-d', strtotime('-1 day', strtotime($heute)));
//$gestern = date("d.m.Y", strtotime('-1 day', strtotime($heute)));

$summe = 0;

$message .= "<b>Bestellungen Vortag</b><br/>";
$message .= "---------------------------------------------------<br/>";

$user = ("select medium, count(medium) as cnt from z2 where timestamp>'" . $yesterday . "' and timestamp<'" . $heute . "' group by medium order by cnt desc;");
//echo $user;
$userresult = $dbAdapter->query($user);

$message .= "<table>";
foreach ($userresult as $urow) {
    $message .= "<tr>";

    $message .= "<td>" . $urow['medium'] . "</td><td>" . $urow['cnt'] . "</td>";
    $summe += 1;
    $message .= "</tr>";

}
$message .= "</table><hr>";

$message .= "<b>Bestellungen gesamt</b><br/>";
$message .= "---------------------------------------------------<br/>";

$user       = ("select si.item_id, i.name, count(si.item_id) as cnt from shopping_item si, item i where i.item_id=si.item_id and instr(si.session_identifier, '_c')>0 group by si.item_id order by cnt desc;");
$userresult = $dbAdapter->query($user);

$message .= "<table>";
foreach ($userresult as $urow) {
    $message .= "<tr>";

    $message .= "<td>" . $urow['item_id'] . "</td><td>" . $urow['name'] . "</td><td>" . $urow['cnt'] . "</td>";
    $summe += 1;
    $message .= "</tr>";

}
$message .= "</table>";

$orders = $cnt;

$message .= "Neu: " . $summe . "<br/>";
$message .= "<br/>";
$message .= "---------------------------------------------------<br/>";
$message .= "<br/>";
$message .= "<br/>";
$message .= "<br/>";
$message .= "<br/>";
$message .= "<br/>";
$message .= "/crons/stats.php<br/>";
$message .= "<br/>";
$message .= "---------------------------------------------------<br/>";

/*
$absender   = "info@dhs-frankfurt.de";
$betreff    = "Tagesreport vom " . $heute;
$antwortan  = "info@dhs-frankfurt.de";
$header = "From: info@dhs-frankfurt.de";

$full = $message;

if ($debug==0) {
    mail_att($betreff, $message, $absender, $absender, $absender, "");
} else {
    mail_att($betreff, $message, $absender, $absender, $absender, "");
}
*/

$betreff = "Bestellstatistik vom " . $heute_display;

//mailTo($absender,$betreff, $message);

if (! isset($_GET['bert'])) {

    if ($debug == 1) {
        mailTo("schramm@objectix.de", "DEBUG " . $betreff, $message);

    } else {
        mailTo("thevis@herzstiftung.de", $betreff, $message);
        mailTo("stroebel@herzstiftung.de", $betreff, $message);
        mailTo("ney@herzstiftung.de", $betreff, $message);

    }

    $date = date_create();
    date_timestamp_get($date);

    $sql_admin = ("insert into logbook (job, message, full) values ('orderstats', 'Bestellstatistik', '" . $message . "');");
    
} else {

    $sql_admin = ("insert into logbook (job, message, full) values ('debug_orderstats', 'Bestellstatistik', '" . $message . "');");

}
mysqli_query($dbAdapter, $sql_admin);

/*
$sql_token = ("insert into stats (timestamp, orders, members, donations) values ('" . date_timestamp_get($date) ."', '" . $orders . "','','');");
echo $sql_token . "\n";
if (mysqli_query($dbAdapter, $sql_token)) {
    echo "Export documented\n";
} else {
    echo "Error documenting" . mysqli_error($dbAdapter) . "\n";
}
*/
mysqli_close($dbAdapter);

/*
function __mail_att($subject, $message, $sender, $sender_email, $reply_email, $dateien) {

    $mail = new PHPMailer(true);

    global $mail_user;
    global $mail_password;

    try {

        $mail->isSMTP();                                            // Send using SMTP                                           // Send using SMTP
        $mail->Host       = 'smtp.ionos.de';                    // Set the SMTP server to send through
        $mail->SMTPAuth   = true;
        $mail->Username   = $mail_user;                     // SMTP username
        $mail->Password   = $mail_password;                               // SMTP password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;

        //Recipients
        $mail->setFrom('web@herzstiftung.de', 'DHS');
        $mail->addReplyTo('web@herzstiftung.de', 'DHS Backend');

        // Content
        $mail->isHTML(true);                                  // Set email format to HTML
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        // SENDING

        if (1==2) {
            $mail->addAddress('debug_dhs@objectix.de', 'DHS');     // Add a recipient

        } else {
            $mail->addAddress('vestweber@herzstiftung.de', 'Martin Vestweber');
            $mail->addAddress('schmitt@herzstiftung.de', 'Benjamin Schmitt');
            $mail->addAddress('stroebel@herzstiftung.de', 'Nadine Stroebel');
            $mail->addAddress('thevis@herzstiftung.de', 'Larissa Thevis');
            $mail->addBCC('dhs@objectix.de');
            $mail->addBCC('schramm@objectix.de', 'Markus Schramm (Tech-DHS)');
        }

        $mail->send();
        echo '.';

    } catch (Exception $e) {
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }

 }
*/
