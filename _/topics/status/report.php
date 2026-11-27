<?php
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

//$debug = 1; //  All test for special date to schramm
//$debug = 2; //  All test for today/yesterday to schramm
//$debug = 100; //  for given date and productive --> Mail will be sent

ini_set('display_errors', '1');
error_reporting(E_ALL);

// Environment
$env = "live";

$debug = 0; 

// Basis-Includes
include '/data/app/paths.php';
include $project_root .	'helper/dbAdapter.php';
include $project_root .	'helper/dbNav.php';
include $project_root .	'helper/mailfunctions.php';

///////////////////////

if (isset($_GET['debug'])) {
    $debug = $_GET['debug'];
}
///////////////////////

$bestellungenAnzeigen = 1;

$path = "/export/";
$cnt = 0;
$message  = "";
$mitglieder = "";
$spender = "";

$new_token = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$filearray[] = [];

if ($debug>0) {
    
    //$today = strtotime("01 December 2025");
    $today = strtotime("02 December 2025");
    if (isset($_GET['today'])) {
        $today = strtotime($_GET['today']);
    }
    $heute = date("d.m.Y", $today);
    $yesterday = date("Y-m-d", date($today) - 60 * 60 * 24);
    
    
    
} else {
    
    $today = strtotime("now");
    $heute = date("d.m.Y", date($today));
    $yesterday = date("Y-m-d", date($today) - 60 * 60 * 24);
    
}


$mailtemplate = "";
$handle = fopen ("/data/app/vhosts/adapter/_/helper/mail_template.html", "r");
while ( $inhalt = fgets ($handle, 4096 )) {
    $mailtemplate .= $inhalt;
}
fclose($handle);



$message = "";

$crit = "direkte_spende";

$sql = ("SELECT company_name, first_name, last_name, rhythm, amount, transaction_id FROM frbobject where source_name='" . $crit . "' and timestamp = '" . $yesterday . "' group by transaction_id");
Echo $sql;
$summe = 0;


$spenderliste = "";

$result = $dbAdapter->query($sql);
foreach ($result as $row) {
        
    $rhythm = $row['rhythm'];
    if ($rhythm == 0) {
        $rhythm = 12;
    }
    if (is_numeric($row['amount'])) {
        $betrag = $row['amount'] * (12 / $rhythm);
        $summe = $summe + $betrag;
    }
    
    if ($row['company_name']!="") {
        $name = "Firma " . substr($row['company_name'],0,1) . ".";
    } else {
        $name = $row['first_name'] . " " . substr($row['last_name'],0,1) . ".";
    }
    $spenderliste .= "<li><small>" . $row['transaction_id'] . "</small> " . $name . " (EUR " . $betrag . ")</li>";
    
}

$cnt = $result->num_rows;

$donations = $cnt;
$donations_sum = $summe;

$message .= "<b>Spender</b><br/>";
$message .= "Neu: " . $cnt . "<br/>";
$message .= "Summe EUR " . $summe . "<br/><br/>";
$message .= "---------------------------------------------------<br/>";
$message .= "<br/>";

$crit = "direkte_spende_dshf";

$sql = ("SELECT company_name, first_name, last_name, rhythm, amount, transaction_id  FROM frbobject where source_name='" . $crit . "' and timestamp = '" . $yesterday . "' group by transaction_id"); // . $new_last_indicator );
$summe_dshf = 0;
$cnt_dshf = 0;

$dshfspenderliste = "";
$result = $dbAdapter->query($sql);
foreach ($result as $row) {
    
    $rhythm = $row['rhythm'];
    if ($rhythm == 0) {
        $rhythm = 12;
    }
    if (is_numeric($row['amount'])) {
        $betrag = $row['amount'] * (12 / $rhythm);
        $summe_dshf = $summe_dshf + $betrag;
        $cnt_dshf++;
    }
    if ($row['company_name']!="") {
        $name = "Firma " . substr($row['company_name'],0,1) . ".";
    } else {
        $name = $row['first_name'] . " " . substr($row['last_name'],0,1) . ".";
    }
    $dshfspenderliste .= "<li><small>" . $row['transaction_id'] . "</small> " . $name . ". (EUR " . $betrag . ")</li>";
}

$donations_dshf = $result->num_rows;
$donations_sum_dshf = $summe_dshf;

$message .= "<b>DSHF Spender</b><br/>";
$message .= "Neu: " . $cnt_dshf . "<br/>";
$message .= "Summe EUR " . $summe_dshf . "<br/><br/>";
$message .= "---------------------------------------------------<br/>";
$message .= "<br/>";


/*
Mitglieder
*/
$crit = "mitgliedsregistrierung";

/////////////////
// 
$sql = ("SELECT company_name, first_name, last_name, rhythm, amount, transaction_id FROM frbobject where source_name='" . $crit . "' and timestamp = '" . $yesterday . "' group by transaction_id"); // . $new_last_indicator );
//$sql = ("SELECT * FROM frbobject where source_name='" . $crit . "' and id > " . $new_last_indicator );
$summe = 0;

$mtgliederliste = "";
$result = $dbAdapter->query($sql);
foreach ($result as $row) {
    if (is_numeric($row['amount'])) {
        if ($row['rhythm']>0) {
            if (is_numeric($row['amount'])) {
                $betrag = $row['amount'] * (12 / $row['rhythm']);
                $summe = $summe + $betrag;
            }
        }
    }
    if ($row['company_name']!="") {
        $name = "Firma " . substr($row['company_name'],0,1) . ".";
    } else {
        $name = $row['first_name'] . " " . substr($row['last_name'],0,1) . ".";
    }
    $mtgliederliste .= "<li><small>" . $row['transaction_id'] . "</small> " . $name . ". (EUR " . $betrag . ")</li>";
}
$cnt = $result->num_rows;

$members = $cnt;
$members_sum = $summe;

$message .= "<b>Mitglieder</b><br/>";
$message .= "Neu: " . $cnt . "<br/>";
$message .= "Summe EUR " . $summe . "<br/><br/>";
$message .= "---------------------------------------------------<br/>";
$message .= "<br/>";

$orders = 0;

if ($bestellungenAnzeigen == 1) {

    /*
Bestellungen
*/

    $start = date("Y-m-d", time() - (60 * 60 * 24)); //"2021-04-08"; //date("Y-m-d", time() - (60 * 60 * 24) * 2);
    $end = date("Y-m-d", time()); //"2021-04-11"; //date("Y-m-d", time());

//    $start = "2021-12-10";
//    $end = "2021-12-11";

    $summe = 0;

    $sql = ("select * from z2 where timestamp>'" . $start . "' and timestamp<'" . $end . "'");
    $result = $dbAdapter->query($sql);

    foreach ($result as $row) {
        $cnt++;
    }

    $orders = $cnt;

    $message .= "<b>Bestellungen</b><br/>";
    $message .= "Neu: " . $cnt . "<br/>";
    $message .= "<br/>";
    $message .= "---------------------------------------------------<br/>";
}
$message .= "<br/>";




$absender   = "info@herzstiftung.de";
$betreff    = "Tagesreport vom " . $heute ;
$antwortan  = "info@herzstiftung.de";
$header = "From: info@herzstiftung.de";

$full = $message;


$message = "<table>";

$message .= "<tr>";
$message .= "<th>";
$message .= "Daten des Vortages";
$message .= "</th>";
$message .= "<th>";
$message .= "Anzahl";
$message .= "</th>";
$message .= "<th>";
$message .= "Betrag";
$message .= "</th>";
$message .= "</tr>";


$message .= "<tr>";
$message .= "<td>";
$message .= "Mitglieder";
$message .= "</td>";
$message .= "<td style='text-align: center;'>";
$message .= $members;
$message .= "</td>";
$message .= "<td style='text-align: center;'>";
$message .= "&euro; " . $members_sum;
$message .= "</td>";
$message .= "</tr>";



$message .= "<tr>";

$message .= "<td>";
$message .= "Spender";
$message .= "</td>";
$message .= "<td style='text-align: center;'>";
$message .= $donations;
$message .= "</td>";
$message .= "<td style='text-align: center;'>";
$message .= "&euro; " . $donations_sum;
$message .= "</td>";

$message .= "</tr>";

$message .= "<tr>";

$message .= "<td>";
$message .= "Spender DSHF";
$message .= "</td>";
$message .= "<td style='text-align: center;'>";
$message .= $donations_dshf;
$message .= "</td>";
$message .= "<td style='text-align: center;'>";
$message .= "&euro; " . $donations_sum_dshf;
$message .= "</td>";

$message .= "</tr>";


$message .= "<tr>";

$message .= "<td>";
$message .= "Bestellungen";
$message .= "</td>";
$message .= "<td style='text-align: center;'>";
$message .= $orders;
$message .= "</td>";
$message .= "<td>";
$message .= "";
$message .= "</td>";

$message .= "</tr>";

$message .= "</table>";

$message .= "<br><br>";
$message .= "<b>Mitglieder</b><br>";
$message .= $mtgliederliste;
$message .= "<br><b>Spender</b><br>";
$message .= $spenderliste;
$message .= "<br><b>Spender DSHF</b><br>";
$message .= $dshfspenderliste;


$message .= "<br/><br/><br/><br/>/data/app/vhosts/adapter/_/topics/status/report.php";


// Ersetzungen
$mailtext = $mailtemplate;
$mailtext = str_replace("[[datum]]", $heute, $mailtext);
$mailtext = str_replace("{{TEXT}}", $message, $mailtext);


mail_att($betreff, $mailtext, $absender, $absender, $absender, "", $debug);


$date = date_create();
date_timestamp_get($date);

/*$id = 0;
$sql_count = ("select id from countex order by id desc limit 1;");
echo "countexSQL: " . $sql_count . "<br/>";
foreach ($dbAdapter->query($sql_count) as $row) {
    $id = $row['id'];
    echo "countexId: " . $id . "<br/>";
}
$id = $id + 2;
*/

if ($debug < 1 || $debug == 100) {
 
    $sql_token = ("insert into stats (timestamp, orders, members, donations) values ('" . date_timestamp_get($date) . "', '" . $orders . "','" . $members . "','" . $donations . "');");
    if (mysqli_query($dbAdapter, $sql_token)) {
        echo "Export documented\n";
    } else {
        echo "Error documenting" . mysqli_error($dbAdapter) . "\n";
    }
}

$message = str_replace("'", "`", $message);
$sql_admin = ("insert into logbook (job, message, full) values ('report', '" . $betreff . "', '" . $message . "')");
mysqli_query($dbAdapter, $sql_admin);


mysqli_close($dbAdapter);



function __mail_att($subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug)
{

    global $mail_user;
    global $mail_password;
    
    $mail = new PHPMailer(true);

    try {

         if (1 == 2) {

            // IONOS
            $mail->Host = 'smtp.ionos.de'; // Set the SMTP server to send through
            $mail->Username = 'info@dhs-frankfurt.de'; // SMTP username
            $mail->Password = 'pyqde3-gYtzon-zohtig1'; // SMTP password
            $mail->setFrom('info@dhs-frankfurt.de', 'OSS');
            
        } else {

            // KIS
            $mail->Host = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
            $mail->Username = 'wp1015006-infodhs';
            $mail->Password = '2BQ%LJBmk#p=g!HuQ4Vp'; // SMTP password
            $mail->setFrom('info@herzstiftung.de', 'Deutsche Herzstiftung e.V.');
        }

        $mail->isSMTP();                                            // Send using SMTP
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;                                    // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

        $mail->addReplyTo('info@herzstiftung.de', 'Deutsche Herzstiftung e.V.');
              
        // Content
        $mail->isHTML(true);                                  // Set email format to HTML
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        // SENDING

        if ($debug < 1 || $debug == 100) {
            
            $mail->addAddress('schramm@objectix.de', 'MS');
            $mail->addAddress('vestweber@herzstiftung.de', 'Martin Vestweber');
            $mail->addAddress('Schmitt@herzstiftung.de', 'Benjamin Schmitt');
            $mail->addAddress('stroebel@herzstiftung.de', 'Nadine Stroebel');
            $mail->addAddress('thevis@herzstiftung.de', 'Larissa Thevis');
//            $mail->addBCC('dhs@objectix.de');
//            $mail->addBCC('schramm@objectix.de', 'Markus Schramm (Tech-DHS)');
        } else {
            
            $mail->addAddress('schramm@objectix.de', 'DHS');     // Add a recipient
        }

        $mail->send();
        echo '.';
    } catch (Exception $e) {
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }
}
