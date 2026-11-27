<?php
/**
 * Export "ordernumber" (privat) und "ordernumbers_for_companies" (Firmen)
 * CSV inkl. UTF-8 BOM, ZIP, Logging und Mailversand.
 *
 * Aufruf:
 *   php ordernumber.php ordernumber
 *   php ordernumber.php ordernumbers_for_companies
 */

ini_set('display_errors', '1');
error_reporting(E_ALL);

// Basis-Includes
include '/data/app/paths.php';
include $project_root .	'helper/connect_ohne_nav.php';
include $project_root .	'helper/connect_bb.php';
$debug = 0; //  PROD
//$debug = 1; //  All test for special date to schramm



$cnt = 0;
$message = "";
$mailtext = "";
$heute = date("Ymd_Gis");
$heatmap = "";

$itemliste = array();

//$context = "ordernumber";
$context = "ordernumbers_for_beauftragte";

$mailtext = "==========================================<br>";
$mailtext .= "Ordernummern-(Beauftragte)-Export<br>";

$mailtext .= "------------------------------------------<br>";
$mailtext .= "\n";
$mailtext .= "Bei Fragen bitte einfach melden (schramm@objectix.de).<br>";

$path = "/data/app/vhosts/adapter";
$filename = "/reporting/export/" . $context . "_" . $heute . ".csv";
$csvFile = fopen($path . $filename, 'w');

echo $filename;

fputs($csvFile, $bom = (chr(0xEF) . chr(0xBB) . chr(0xBF)));
// sessionid<1000000
$datenzeile = ["TS", "ID", "MemberID", "Email", "Firma", "Vorname", "Nachname", "Strasse", "PLZ", "Ort", "BA_ID", "BA-Email", "BA-Vorname", "BA-Nachname", "BA-Strasse", "BA-PLZ", "BA-Ort", "Artikel (IDs)", "Artikel (Titel)"];
fputcsv($csvFile, $datenzeile, ";", '"', "\\");

$lastsession = "";

// Collect the items for easy access
$itemsquery = "select id, item_id, name from item";
$items = $dbBB->query($itemsquery);
foreach ($items as $item) {
    $itemliste[$item['id']] = $item['item_id'];
    $itemnameliste[$item['id']] = $item['name'];
}

$address = "select DATE_ADD(ts,interval 2 hour) as times, session,memberid,email,company, firstname,lastname,street,zipcode,city,ba_memberid,ba_email,ba_firstname,ba_lastname,ba_street,ba_zipcode,ba_city from baaddress where (ba_memberid!='') order by ts desc";
$addressresult = $dbBB->query($address);

foreach ($addressresult as $addressrow) {

    $sessions = "select distinct session from babaskets where session like '" . $addressrow['session'] . "%'"; //  limit 10
    $sessionsresult = $dbBB->query($sessions);
    
    $order = "";
    $orderPlus = "";
    
    foreach ($sessionsresult as $subsession) {
        
        $datenzeile = array();
        
        $user = "select DATE_ADD(ts,interval 2 hour) as times2, ts, amount, id from babaskets where session = '" . $subsession['session'] . "'"; //  limit 10
        $userresult = $dbBB->query($user);
        $rowts = "";
        foreach ($userresult as $row) {
            if (isset($itemliste[$row['id']])) {
                $artikel = $itemliste[$row['id']];
                $order .= $row['amount'] . "x " . $itemliste[$row['id']] . ", ";
                $orderPlus .= $row['amount'] . "x " . $itemnameliste[$row['id']] . ", ";
                
            } else {
                $order = $row['amount'] . "x " . "unbekannter Artikel(" . $row['id'] . "), ";
            }
        }
        
        $datenzeile = [$row['times2'], $addressrow['session'] . "(" . $subsession['session'] . ")", $addressrow['memberid'], $addressrow['email'], $addressrow['company'], $addressrow['firstname'], $addressrow['lastname'], $addressrow['street'], $addressrow['zipcode'], $addressrow['city'], $addressrow['ba_memberid'], $addressrow['ba_email'], $addressrow['ba_firstname'], $addressrow['ba_lastname'], $addressrow['ba_street'], $addressrow['ba_zipcode'], $addressrow['ba_city']];
        array_push($datenzeile, $order);
        array_push($datenzeile, $orderPlus);
        
        if ($addressrow['email']!="schramm@objectix.de" && $addressrow['ba_email']!="thevis@herzstiftung.de") {
            fputcsv($csvFile, $datenzeile, ";", '"', "\\");
        }
        $order = "";
        $orderPlus = "";
        
    }
}

fclose($csvFile);

echo "log";
$sql_admin = ('insert into logbook (job, message, full) values ("orderNumberBeauftragte", "Bestellnummern Beauftragte", "' . $mailtext . $heatmap . '")');
echo $sql_admin;
mysqli_query($dbAdapter, $sql_admin);

mysqli_close($dbBB);

$mailtext .= "---------------------------------------------------<br/>";
$mailtext .= "Das ZIP-Kennwort ist das bekannte der anderen Exporte <br/>";
$mailtext .= "---------------------------------------------------<br/>";

system('zip -P ep9sV5vm3 ' . $path . $filename . '.zip ' . $path . $filename);
$mailtext .= "Download hier: <br/>";
$mailtext .= "https://adapter-neu.herzstiftung.de" . $filename . ".zip <br/>";

$full = $message; // . "--Mitglieder:--<br/>" . $mitglieder . "--Spender:--<br/>" . $spender;
//$spendenmail = "schramm@objectix.de";

if ($debug == 1) {
    mailTo("dhs@objectix.de", "Ordernummerliste Beauftragte(DEBUG)", $mailtext);
    //mailTo("webseite@herzstiftung.de", "Ordernummerliste (DEBUG)", $mailtext);

} else {
    mailTo("webseite@herzstiftung.de", "Ordernummerliste Beauftragte", $mailtext);
    mailTo("versand@herzstiftung.de", "Ordernummerliste Beauftragte", $mailtext);
    //mailTo("it@herzstiftung.de", "Ordernummerliste", $mailtext);
    //mailTo("verkauf@herzstiftung.de", "Ordernummerliste", $mailtext);
}

/*
/////////////////////////////////////
// just send the mail
function __mail_att($to, $message, $debug) {

$mail = new PHPMailer(true);

global $mail_user;
global $mail_password;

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
$mail->Subject = 'Ordernummern';
$mail->Body    = $message;
$mail->AltBody = strip_tags($message);

if ($debug == 1) {
$mail->addAddress('schramm@objectix.de', 'DHS'); // Add a recipient

} else {
$mail->addAddress('schramm@objectix.de', 'DHS'); // Add a recipient
$mail->addAddress("it@herzstiftung.de", 'herzstiftung.de'); // Add a recipient
}

$mail->send();
echo '.';

} catch (Exception $e) {
echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
}

}
 */

function getTitel($titelId) {
    if ($titelId=="") {
        return "";
    }
    $titel = array('Prof. Dr.','Prof.','Dr. med.','Dr.','','');
    return $titel[$titelId];
}

function getUmlauteArray() {
    return array('Ã¼' => 'ü', 'Ã¤' => 'ä', 'Ã¶' => 'ö', 'Ã–' => 'Ö', 'ÃŸ' => 'ß', 'Ãœ' => 'Ü');
}

function fixeUmlaute($message) {
    //echo $message;
    $umlaute = getUmlauteArray();
    foreach ($umlaute as $key => $value) {
        $message = str_replace($key, $value, $message);
    }
    return $message;
}
