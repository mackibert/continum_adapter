<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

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

    header('Access-Control-Max-Age: 86400');    // cache for 1 day
    console.log("ORIGIN");
    console.log($_SERVER['HTTP_ORIGIN']);
}
echo file_get_contents('php://input');

///////////////////////
if (isset($_GET['debug'])) {
    $debug = 1;
} else {
    $debug = 0;
}

echo "############<br/>";
echo $debug . "<br/>";
echo "############<br/>";

///////////////////////
$attributes = ['mailtext', 'empfaenger'];

if ($debug==0) {

    echo "Getting from POST<br/>";
    foreach($attributes as $attribute) {
        if ($_POST[$attribute]== "") {
            echo "Missing " . $attribute . "<br/>";
            return;
        }
    }
    
} else {

    echo "Setting for Testmail<br/>";
    $_POST['empfaenger'] = "test@objectix.de";
    $_POST['subject'] = "testnachricht";
    $_POST['mailtext'] = "TEST-BODY";

}

$mailtext = ($_POST['mailtext']);
echo "mailtext<br/>";

echo var_dump($_POST);

$sql_age = ("select min(time_to_sec(timediff(now(), timestamp))) as age from mailer where address = '" . $_POST['empfaenger'] . "' and subject = '" . $_POST['subject'] . "'");
echo $sql_age;
$result = $dbAdapter->query($sql_age);
while ($obj = $result->fetch_object()) {
    echo var_dump($obj);
    if ($obj->age != NULL && $obj->age<10) {
        echo "FRAUD " . $obj->age . "<br/>";
        $_POST['mailtext'] = "Mail to " . $_POST['empfaenger'] . " ... " . $_POST['subject'];
        $_POST['empfaenger'] = "fraud@objectix.de";
        $_POST['subject'] = "Multi-Email-Sendout detected";
        
    }
}



$today = date("d.m.Y", time());
$absender   = "info@herzstiftung.de";

echo "start sending<br/>";

// Documentation
$uuidv4 = guidv4();

$myfile = fopen('/home/adapter/correspondence/' . $uuidv4 . '.html', "w");
fwrite($myfile, $mailtext);
fclose($myfile);
echo "archived<br/>";

$link = "https://adapter.herzstiftung.de/correspondence/"  . $uuidv4 . ".html";
$sql_admin = ("insert into useraction (action, email) values ('Mail gesendet (<a href=\"" . $link . "\">" . $link . "</a>)', '" . $_POST['empfaenger'] . "')");
echo $sql_admin . "<br/>";
mysqli_query($dbAdapter, $sql_admin);

$sql_mailer = ("insert into mailer (address, subject, content) values ('" . $_POST['empfaenger'] . "', '" . $_POST['subject'] . "', '" . $link . "')");
mysqli_query($dbAdapter, $sql_mailer);

// /Documentation
echo "documented<br/>";

//mail_att("schramm@objectix.de", "KOPIE: " . $_POST['subject'], $mailtext, $absender, $absender, $absender, "", $debug);
mail_att($_POST['empfaenger'], $_POST['subject'], $mailtext, $absender, $absender, $absender, "", $debug);

echo "done<br/>";



function __mail_att($to, $subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug) {

    $mail = new PHPMailer(true);

    try {

        $mail->isSMTP();                                            // Send using SMTP
        $mail->Host       = 'smtp.ionos.de';                    // Set the SMTP server to send through
        $mail->SMTPAuth   = true;
        $mail->Username   = 'info@dhs-frankfurt.de';                     // SMTP username
        $mail->Password   = 'pyqde3-gYtzon-zohtig1';                               // SMTP password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;                                    // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

//        $mail->addCustomHeader('MIME-Version', '1.0');
//        $mail->addCustomHeader('Content-type', 'text/plain; charset=utf-8');
        
        //Recipients
        $mail->setFrom('info@herzstiftung.de', '');
        $mail->addReplyTo('info@herzstiftung.de', '');

        // Content
        $mail->isHTML(true);                                  // Set email format to HTML
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        // SENDING

        if ($debug == 1) {
            echo "send 1<br/>";
            $mail->addAddress('schramm@objectix.de', 'DHS');     // Add a recipient
        } else {
            echo "send 2<br/>";
            $mail->addAddress($to, 'herzstiftung.de');     // Add a recipient
        }
        echo "sent<br/>";
        $mail->send();
    } catch (Exception $e) {
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}<br/>";
    }
}

function guidv4($data = null) {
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
