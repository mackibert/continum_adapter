<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
include '/home/paths.php';
global $project_root;
include $project_root .	'helper/connect.php';
$debug = 0; //  PROD
//$debug = 1; //  All test for special date to schramm

//------------------------------------------

if ($debug == 1) {
    echo var_dump($_GET);
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ERROR);

require '/home/adapter/mailservice/phpmailer/Exception.php';
require '/home/adapter/mailservice/phpmailer/PHPMailer.php';
require '/home/adapter/mailservice/phpmailer/SMTP.php';

http_response_code(200);
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        error_log("mailer2.php FATAL: " . $err['message'] . " in " . $err['file'] . ":" . $err['line']);
    }
});

if (isset($_SERVER['HTTP_ORIGIN'])) {
    // Decide if the origin in $_SERVER['HTTP_ORIGIN'] is one
    // you want to allow, and if so:
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    header('Access-Control-Allow-Credentials: true');
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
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

    exit(1);
}

$db_name = "BB_STAGE";
$log     = "--------";

if (isset($_SERVER['HTTP_REFERER'])) {
    echo "HTTP_REFERER: " . $_SERVER['HTTP_REFERER'] . "\n";
    if (strpos($_SERVER['HTTP_REFERER'], "stage") !== false) {
        $db_name = "BB_STAGE";
        $log .= "Stage DB detected\n";
    } else if (strpos($_SERVER['HTTP_REFERER'], "dev") !== false) {
        $db_name = "BB_DEV";
        $log .= "Dev DB detected\n";
    }
}

$db_user = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAILER_PHP_B7B4A430_DB_USER_1');
$db_pass = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAILER_PHP_B7B4A430_DB_PASS_1');

$db_address = "app01-live";
$db_user    = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAILER_PHP_B7B4A430_DB_USER_2');
$db_name    = "DHSADAPTER_STAGE";
$db_pass    = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAILER_PHP_B7B4A430_DB_PASS_2');
$port       = 3306;

//$mysqli = new mysqli($db_address, $db_user, $db_pass, $db_name);


if (isset($_GET['ernie'])) {
    $sessionId = $_GET['ernie'];
} else {
    $sessionId = "628bdb8941457_65c473a343645";
//    mail_att("dev0@objectix.de", "TEST MAILER", "TEST", "schramm@objectix.de", "schramm@objectix.de", "schramm@objectix.de", "", $debug);
    $debug = 1;
    echo "### TEST ###";
}
echo "start";
logToFile("start");

if (isset($_GET['e'])) {
    $e = $_GET['e'];
} else {
    $e = "";
}
logToFile($e);

if (isset($_GET['n'])) {
    $n = $_GET['n'];
} else {
    $n = "";
}
logToFile($n);

$bestellungenAnzeigen = 1;

$path       = "/export/";
$cnt        = 0;
$message    = "";
$mitglieder = "";
$spender    = "";

$heute       = date("d.m.Y");
$new_token   = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$filearray[] = [];

$today     = date("d.m.Y", time());
$gestern   = date("d.m.Y", time() - 60 * 60 * 24);
$yesterday = date("Y-m-d", time() - 60 * 60 * 24);

// $gestern = "10.12.2021";
// $yesterday = "2021-12-10";

$mailtemplate = "";
$handle       = fopen("/home/adapter/mailservice/templates/mail_template_intern.html", "r") or die("Unable to open file mail_template_intern.txt!");
while ($inhalt = fgets($handle, 4096)) {
    $mailtemplate .= $inhalt;
}
fclose($handle);

$liefermailtemplate = "";
$handle             = fopen("/home/adapter/mailservice/templates/mail_template_lieferschein.html", "r") or die("Unable to open file mail_template_lieferschein.txt!");
while ($inhalt = fgets($handle, 4096)) {
    $liefermailtemplate .= $inhalt;
}
fclose($handle);

logToFile("templates loaded from /home/adapter/mailservice/templates/mail_template_lieferschein/intern.html");

// Get Data
$mysqli = new mysqli($db_address, $db_user, $db_pass, $db_name);

if ($mysqli->connect_errno) {
    echo "Trying " . $db_address . " " . $db_name;
    echo "Failed to connect to MySQL: " . $mysqli->connect_error;
    exit();
}

if (!$mysqli->set_charset('utf8mb4')) {
    $mysqli->query("SET NAMES utf8mb4");
}

$selectSQL   = ("select * from babaskets where session='" . $sessionId . "'");
echo $selectSQL;
$itemPresent = $mysqli->query($selectSQL);
$items       = [];
$noitems     = true;
foreach ($itemPresent as $row) {
    $i = ['itemId' => $row["id"], 'amount' => $row["amount"]];
    echo var_dump($i);
    array_push($items, $i);
    $noitems = false;
}

if ($noitems && ($sessionId != "628bdb8941457_65c473a343645")) {
    echo "1";
 //   exit();
}

$selectSQL   = ("select * from baaddress where session='" . $sessionId . "'");
$itemPresent = $mysqli->query($selectSQL);
while ($row = $itemPresent->fetch_array()) {
    //printf("%s (%s)\n", $obj->Lastname, $obj->Age);
    $address['company']       = $row["company"];
    $address['banummer']      = $row["user"];
    $address['salutation']    = $row["salutation"];
    $address['title']         = $row["title"];
    $address['firstname']     = $row["firstname"];
    $address['lastname']      = $row["lastname"];
    $address['street']        = $row["street"];
    $address['streetno']      = $row["housenumber"];
    $address['zipcode']       = $row["zipcode"];
    $address['city']          = $row["city"];
    $address['email']         = $row["email"];
    $address['memberid']      = $row["memberid"];
    $address['ba_email']      = $row["ba_email"];
    $address['ba_memberid']   = $row["ba_memberid"];
    $address['ba_title']      = $row["ba_title"];
    $address['ba_lastname']   = $row["ba_lastname"];
    $address['ba_salutation'] = $row["ba_salutation"];
}
//$itemPresent -> free_result();

foreach ($itemPresent as $row) {
//        $i = array('company' => $row["company"], 'title' => $row["title"]);
    array_push($address, ['company' => $row["company"]]);
    array_push($address, ['salutation' => $row["salutation"]]);
    array_push($address, ['title' => $row["title"]]);
    array_push($address, ['firstname' => $row["firstname"]]);
    array_push($address, ['lastname' => $row["lastname"]]);
    array_push($address, ['street' => $row["street"]]);
    array_push($address, ['streetno' => $row["housenumber"]]);
    array_push($address, ['zipcode' => $row["zipcode"]]);
    array_push($address, ['city' => $row["city"]]);
    array_push($address, ['email' => $row["email"]]);
    array_push($address, ['memberid' => $row["memberid"]]);
    array_push($address, ['ba_email' => $row["ba_email"]]);
    array_push($address, ['ba_memberid' => $row["ba_memberid"]]);
    array_push($address, ['ba_title' => $row["ba_title"]]);
    array_push($address, ['ba_lastname' => $row["ba_lastname"]]);
    array_push($address, ['ba_salutation' => $row["ba_salutation"]]);
}

$anrede = "Herr";
if (trim($address['salutation']) == "Herr" || trim($address['salutation']) == "1" || trim($address['salutation']) == "2" || trim($address['salutation']) == "Frau") {

    if (trim($address['salutation']) == "Herr" || trim($address['salutation']) == "Frau") {
        $anrede = $address['salutation'];
    } else {
        if (trim($address['salutation']) == "2") {
            $anrede = "Frau";
        } else {
            $anrede = "Herr";
        }
    }

} else {
    if (trim($address['ba_salutation']) == "2" || trim($address['ba_salutation']) == "Frau") {
        $anrede = "Frau" . ",";
    }
}

$adresse = $address['company'] . "<br />";
$adresse .= $anrede . " " . $address['title'] . " ";
if ($address['company'] == "") {
    $adresse .= "<br/>";
}
$adresse .= $address['firstname'] . " " . $address['lastname'] . "<br />";
$adresse .= $address['street'] . " " . $address['streetno'] . "<br />";
$adresse .= $address['zipcode'] . " " . $address['city'] . "<br />";
$adresse .= $address['email'] . "<br />";

$memberid = $address['memberid'];

$ansprechpartner = "";

$absender  = "info@herzstiftung.de";
$betreff   = "Materialbestellung vom " . $heute;
$antwortan = "info@herzstiftung.de";
$header    = "From: info@herzstiftung.de";

$full = $message;

$artikel = "<table cellspacing='20px'>";

foreach ($items as $item) {

    $a = getArtikel($item['itemId'], $mysqli);
    if ($item['amount'] > 0) {

        $artikel .= "<tr>";
        $artikel .= "<td>";
        $artikel .= $item['amount'] . "x";
        $artikel .= "</td>";
        $artikel .= "<td>";
        $artikel .= $a['name'];
        $artikel .= "</td>";
        $artikel .= "</tr>";
    }
}
$artikel .= "</table>";

$artikel_liefer = "<table cellspacing='20px'><caption>Materialanforderung</caption>";

$artikel_liefer .= "<thead><tr>";
$artikel_liefer .= "<th>";
$artikel_liefer .= "Zeile";
$artikel_liefer .= "</th>";
$artikel_liefer .= "<th>";
$artikel_liefer .= "Artikel";
$artikel_liefer .= "</th>";
$artikel_liefer .= "<th>";
$artikel_liefer .= "Beschreibung";
$artikel_liefer .= "</th>";
$artikel_liefer .= "<th>";
$artikel_liefer .= "Menge";
$artikel_liefer .= "</th>";
$artikel_liefer .= "</tr></thead>";

$zeile = 10000;
foreach ($items as $item) {

    $a = getArtikel($item['itemId'], $mysqli);

    $artikel_liefer .= "<tr>";
    $artikel_liefer .= "<td>";
    $artikel_liefer .= $zeile;
    $artikel_liefer .= "</td>";
    $artikel_liefer .= "<td>";
    $artikel_liefer .= $a['item_id'];
    $artikel_liefer .= "</td>";
    $artikel_liefer .= "<td>";
    $artikel_liefer .= $a['name'];
    $artikel_liefer .= "</td>";
    $artikel_liefer .= "<td>";
    $artikel_liefer .= $item['amount'];
    $artikel_liefer .= "</td>";
    $artikel_liefer .= "</tr>";
    $zeile = $zeile + 10000;
}
$artikel_liefer .= "</table>";

echo $artikel;

$anrede = "Sehr geehrter Herr ";
if ($address['ba_salutation'] == "Frau" || $address['ba_salutation'] == "2") {
    $anrede = "Sehr geehrte Frau ";
}
$anrede .= $address['ba_title'] . " ";
$anrede .= $address['ba_lastname'];

// Ersetzungen
$mailtext = $mailtemplate;
$mailtext = str_replace("{{DATUM}}", $heute, $mailtext);
$mailtext = str_replace("{{BESTELLID}}", $sessionId, $mailtext);
$mailtext = str_replace("{{COMPANY}}", $company, $mailtext);
$mailtext = str_replace("{{ANREDE}}", $anrede, $mailtext);
$mailtext = str_replace("{{ADRESSE}}", $adresse, $mailtext);
$mailtext = str_replace("{{ARTIKEL}}", $artikel, $mailtext);
$mailtext = str_replace("{{VERANSTALTUNG}}", $e, $mailtext);
$mailtext = str_replace("{{BEMERKUNGEN}}", $n, $mailtext);

// Ersetzungen
$liefermailtext = $liefermailtemplate;
$liefermailtext = str_replace("{{DATUM}}", $heute, $liefermailtext);
$liefermailtext = str_replace("{{BESTELLID}}", $sessionId, $liefermailtext);
$liefermailtext = str_replace("{{BANUMMER}}", $sessionId, $liefermailtext);
$liefermailtext = str_replace("{{COMPANY}}", $company, $liefermailtext);
$liefermailtext = str_replace("{{ANREDE}}", $anrede, $liefermailtext);
$liefermailtext = str_replace("{{ADRESSE}}", $adresse, $liefermailtext);
$liefermailtext = str_replace("{{BAMEMBERID}}", $address['ba_memberid'], $liefermailtext);
$liefermailtext = str_replace("{{APMEMBERID}}", $address['memberid'], $liefermailtext);
$liefermailtext = str_replace("{{ARTIKEL_LIEFER}}", $artikel_liefer, $liefermailtext);
$liefermailtext = str_replace("{{VERANSTALTUNG}}", $e, $liefermailtext);
$liefermailtext = str_replace("{{BEMERKUNGEN}}", $n, $liefermailtext);

//$myfile = fopen("/home/adapter/phpmailer/mail.txt", "w") or die("Unable to open file mail.txt!");
//fwrite($myfile, $mailtext);
//fclose($myfile);

//mail_att($m, $betreff, $mailtext, $absender, $absender, $absender, "", $debug);

$fh = fopen('/data/app/vhosts/adapter/_/logs/mail.log', 'a');   // 'a' = append, Pointer ans Dateiende
fwrite($fh, './vhosts/adapter/_/helper/mailer.php ->' . $address['ba_email'] . PHP_EOL);
fclose($fh);

// Keep message bodies in UTF-8 to preserve Unicode punctuation and special characters.

// Archive vor dem Versand anlegen → Pfad steht in der Mailer-Tabelle
$uid1             = uniqid();
$uid2             = uniqid();
$reference        = "/home/adapter/mailservice/mailarchive/" . $uid2;
$myfile           = fopen($reference, "w");
fwrite($myfile, $mailtext);
fclose($myfile);

$uid3             = uniqid();
$reference_liefer = "/home/adapter/mailservice/mailarchive/" . $uid3;
$myfile           = fopen($reference_liefer, "w");
fwrite($myfile, $liefermailtext);
fclose($myfile);

if ($debug == 1) {
    echo "### ENDE TEST ###";
    mail_att("schramm@objectix.de", "TEST BA MAILER", $mailtext, $reference);
    logToFile("sent (DEBUG)");
} else {
    echo "REGULAR";
    mail_att("baorder@objectix.de",           "Materialanforderung: " . $betreff, $mailtext,       $reference);
    mail_att($address['ba_email'],            "Materialanforderung: " . $betreff, $mailtext,       $reference);
    mail_att("versand@herzstiftung.de",       "Lieferschein: "        . $betreff, $liefermailtext, $reference_liefer);
    mail_att("gast-waldmann@herzstiftung.de", "Lieferschein: "        . $betreff, $liefermailtext, $reference_liefer);
    logToFile("sent");
}

$selectSQL = "UPDATE babaskets SET session='" . $sessionId . "_" . $uid1 . "' WHERE session='" . $sessionId . "'";
logToFile($selectSQL);
$mysqli->query($selectSQL);

$mysqli->close();
return;

//mysqli_close($db);

function getArtikel($id, $mysqli)
{
    $safeId = mysqli_real_escape_string($mysqli, $id);
    $result = [];

    $selectSQL = ("select id, name, item_id from item where id='" . $safeId . "'");
    $itemPresent = $mysqli->query($selectSQL);
    if ($itemPresent) {
        foreach ($itemPresent as $row) {
            return ['id' => $row["id"], 'item_id' => $row["item_id"], 'name' => $row["name"]];
        }
    }

    $selectSQL = ("select id, name, item_id from ba_shop_item where item_id='" . $safeId . "' or id='" . $safeId . "'");
    $itemPresent = $mysqli->query($selectSQL);
    if ($itemPresent) {
        foreach ($itemPresent as $row) {
            return ['id' => $row["id"], 'item_id' => $row["item_id"], 'name' => $row["name"]];
        }
    }

    return $result;
}

function logToFile($text)
{
    global $sessionId;
    $logfile = fopen("/home/adapter/mailer_ba.log", "a") or die("Unable to open file mailer_ba!");
    fwrite($logfile, $sessionId . "-" . $text . "\n");
    fclose($logfile);
}

function mail_att(string $to, string $subject, string $body, string $archiveRef = ''): void
{
    global $mysqli;

    $mail = new PHPMailer(true);

    // Vollständigen SMTP-Dialog abfangen (CLIENT + SERVER)
    $smtpLog = '';
    $mail->SMTPDebug  = 2;
    $mail->Debugoutput = function(string $str, int $level) use (&$smtpLog): void {
        $smtpLog .= $str;
    };
    $sentAt = date('Y-m-d H:i:s');

    try {
        $mail->isSMTP();
        $mail->Host       = 'smtp.ionos.de';
        $mail->SMTPAuth   = true;
        $mail->Username   = 'info@dhs-frankfurt.de';
        $mail->Password   = 'pyqde3-gYtzon-zohtig1';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        $mail->CharSet    = 'UTF-8';

        $sendername = '=?UTF-8?B?' . base64_encode('Deutsche Herzstiftung e.V.') . '?=';
        $mail->setFrom('info@herzstiftung.de', $sendername);
        $mail->addReplyTo('info@herzstiftung.de', '');
        $mail->addAddress($to);

        $mail->isHTML(true);
        $mail->Subject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $mail->Body    = $body;
        $mail->AltBody = strip_tags($body);

        $mail->send();

        // DATA-Response aus dem Dialog extrahieren (letzter 250-Code = Queue-Quittung)
        $dataResp = null;
        if (preg_match_all('/SERVER -> CLIENT:\s*(250[^\r\n]+)/i', $smtpLog, $m)) {
            $dataResp = trim(array_pop($m[1]));
        }

        $msgId = trim($mail->getLastMessageID());
        $lines = [$to . ': ' . ($dataResp ?: '250 Ok')];
        if ($msgId)  $lines[] = '# Message-ID: ' . $msgId;
        $lines[] = '# Sent: '  . $sentAt;
        $lines[] = '# Host: '  . $mail->Host . ':' . $mail->Port . ' (TLS)';
        $lines[] = '# From: '  . $mail->From;
        $smtpResponse = implode("\n", $lines);

    } catch (Exception $e) {
        $lastServerLine = '';
        if (preg_match('/SERVER -> CLIENT:\s*(\d{3}[^\r\n]+)\s*$/m', $smtpLog, $lastM)) {
            $lastServerLine = trim($lastM[1]);
        }
        $smtpResponse = ($lastServerLine && !str_starts_with($lastServerLine, '2'))
            ? $to . ': FEHLER: Erwartet 250, erhalten: ' . $lastServerLine
            : $to . ': FEHLER: ' . $mail->ErrorInfo;
        error_log("mailer2.php FEHLER to $to: " . $mail->ErrorInfo);
    }

    if ($mysqli && !$mysqli->connect_errno) {
        $checksum = hash('sha256', $to . $subject . $body);
        $esc      = mysqli_real_escape_string($mysqli, $smtpResponse ?? '');
        $chkEsc   = mysqli_real_escape_string($mysqli, $checksum);
        $toEsc    = mysqli_real_escape_string($mysqli, $to);
        $subjEsc  = mysqli_real_escape_string($mysqli, $subject);
        $contEsc  = mysqli_real_escape_string($mysqli, $archiveRef);
        mysqli_query($mysqli,
            "INSERT IGNORE INTO mailer (address, subject, content, checksum, smtp_response)
             VALUES ('$toEsc', '$subjEsc', '$contEsc', '$chkEsc', '$esc')"
        );
    }
}

/*
function __mail_att($to, $subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug)
{
global $dbAdapter;
$mail = new PHPMailer(true);

try {
//Encoding (Umlaute) settings
$mail->CharSet   = 'UTF-8';
$mail->Encoding  = 'base64';
} catch (Exception $e) {
// Ignore
}

try {

$mail->isSMTP();                                            // Send using SMTP
$mail->Host       = 'smtp.ionos.de';                    // Set the SMTP server to send through
$mail->SMTPAuth   = true;
$mail->Username   = 'info@dhs-frankfurt.de';                     // SMTP username
$mail->Password   = 'pyqde3-gYtzon-zohtig1';                               // SMTP password
$mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
$mail->Port       = 587;                                    // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

//Recipients
$mail->setFrom('info@herzstiftung.de', 'herzstiftung');
$mail->addReplyTo('info@herzstiftung.de', 'herzstiftung');

// Content
$mail->isHTML(true);                                  // Set email format to HTML
$mail->Subject = $subject;
$mail->Body    = $message;
$mail->Header  = "MIME-Version: 1.0\r\nContent-type: text/plain; charset=UTF-8\r\n";
$mail->AltBody = strip_tags($message);

// SENDING

if ($debug == 1) {
$mail->addAddress('webseite@herzstiftung.de', 'DHS');     // Add a recipient
$mail->addCC('mschramm@gmail.com', 'mschramm@gmail.com');

} else {
$mail->addAddress($to, 'DHS');
$mail->addBCC('schramm@objectix.de', 'schramm@objectix.de');

}

$mail->send();

$sql_admin = ("insert into logbook (job, message, full) values ('ba-mailer', 'Mailsystem Beauftragte', 'Message send')");
mysqli_query($dbAdapter, $sql_admin);

} catch (Exception $e) {
echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";

$sql_admin = ("insert into logbook (job, message, full, color) values ('ba-mailer', 'Mailsystem Beauftragte', 'Message could not be sent. Mailer Error: " . $mail->ErrorInfo . "', 'primary')");
mysqli_query($dbAdapter, $sql_admin);

}
}
 */
