<?php
require_once dirname(__DIR__, 1) . '/config/bootstrap.php';
include '/data/app/paths.php';
global $project_root;

include '/data/app/vhosts/properties.php';

require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

include $project_root .	'helper/connect_bb.php';

$debug = 0; //  PROD
//$debug = 1; //  All test for special date to schramm

//------------------------------------------

if ($debug == 1) {
    echo var_dump($_GET);
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ERROR);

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


$db_name = "bb";
$log     = "BB DB set\n";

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

$db_name = "BB_STAGE";
$db_user = dhsRequiredEnv('DHS_MIGRATED_MAILSERVICE_MAILER_LIVE_PHP_4C47F351_DB_USER_1');
$db_pass = dhsRequiredEnv('DHS_MIGRATED_MAILSERVICE_MAILER_LIVE_PHP_4C47F351_DB_PASS_1');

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
$handle       = fopen("/data/app/vhosts/adapter/mailservice/templates/mail_template_intern.html", "r") or die("Unable to open file mail_template_intern.txt!");
while ($inhalt = fgets($handle, 4096)) {
    $mailtemplate .= $inhalt;
}
fclose($handle);

$liefermailtemplate = "";
$handle             = fopen("/data/app/vhosts/adapter/mailservice/templates/mail_template_lieferschein.html", "r") or die("Unable to open file mail_template_lieferschein.txt!");
while ($inhalt = fgets($handle, 4096)) {
    $liefermailtemplate .= $inhalt;
}
fclose($handle);

logToFile("templates loaded from /data/app/vhosts/adapter/mailservice/templates/mail_template_lieferschein/intern.html");

// Get Data
$mysqli = mysqli_connect("app01-live", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%", "DHSADAPTER_STAGE");

if ($mysqli->connect_errno) {
    echo "Trying " . $db_address . " " . $db_name;
    echo "Failed to connect to MySQL: " . $mysqli->connect_error;
    exit();
}

if (!$mysqli->set_charset('utf8mb4')) {
    $mysqli->query("SET NAMES utf8mb4");
}

$selectSQL   = ("select * from babaskets where session='" . $sessionId . "'");
$itemPresent = $mysqli->query($selectSQL);
$items       = [];
$noitems     = true;
foreach ($itemPresent as $row) {
    $i = ['itemId' => $row["id"], 'amount' => $row["amount"], 'imagename' => $row["imagename"]];
    echo var_dump($i);
    array_push($items, $i);
    $noitems = false;
}

if ($noitems && ($sessionId != "628bdb8941457_65c473a343645")) {
    echo "1";
    exit();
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
if (trim($address['ba_salutation']) == "Herr" || trim($address['ba_salutation']) == "1" || trim($address['ba_salutation']) == "2" || trim($address['ba_salutation']) == "Frau") {

    if (trim($address['ba_salutation']) == "Herr" || trim($address['ba_salutation']) == "Frau") {
        $anrede = $address['ba_salutation'];
    } else {
        if (trim($address['ba_salutation']) == "2") {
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

$adresse = $anrede . " " . $address['title'] . "<br />";
$adresse .= $address['firstname'] . " " . $address['lastname'] . "<br />";
$adresse .= $address['company'] . "<br />";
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

$artikel = "<div style='margin:0 0 24px 0;'>";

foreach ($items as $item) {

    $a = getArtikel($item['itemId'], $mysqli);
    if ($item['amount'] > 0) {

        $artikel .= "<div style='margin:0 0 14px 0;'>";
        $artikel .= $item['amount'] . "x " . $a['name'];
        $artikel .= "</div>";
    }
}
$artikel .= "</div>";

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

// Keep message bodies in UTF-8 to preserve Unicode punctuation and special characters.

$date = date_create();
date_timestamp_get($date);

$uid1 = uniqid();
if ($debug == 1) {
    echo "### ENDE TEST ###";
    mailTo("dhs@objectix.de", "TEST Materialanforderung: " . $betreff, $liefermailtext); //, $absender, $absender, $absender, "", $debug);
    mailTo("schramm@objectix.de", "TEST BA WK", $mailtext);
    logToFile("sent (DEBUG)");

} else {
    echo "REGULAR";
    mailTo("baorder@objectix.de", "Materialanforderung: " . $betreff, $mailtext);          //, $absender, $absender, $absender, "", $debug);
    mailTo("baorder@objectix.de", "Materialanforderung Lieferschein: " . $betreff, $liefermailtext);          //, $absender, $absender, $absender, "", $debug);
    mailTo($address['ba_email'], "Materialanforderung: " . $betreff, $mailtext);           //, $absender, $absender, $absender, "", $debug);
    mailTo("versand@herzstiftung.de", "Lieferschein: " . $betreff, $liefermailtext);       //, $absender, $absender, $absender, "", $debug);
    mailTo("gast-waldmann@herzstiftung.de", "Lieferschein: " . $betreff, $liefermailtext); //, $absender, $absender, $absender, "", $debug);
    logToFile("sent");
}

mailTo("schramm@objectix.de", "(6) Mail sent by /data/app/vhosts/adapter/mailservice/mailer_live.php", $mailtext);


//if ($debug == 1) {
$selectSQL = ("update babaskets set session='" . $sessionId . "_" . $uid1 . "' where session='" . $sessionId . "'");
logToFile($selectSQL);

$mysqli->query($selectSQL);

//}

$uid2      = uniqid();
$reference = "/data/app/vhosts/adapter/mailservice/mailarchive/" . $uid2;
$myfile    = fopen($reference, "w");
fwrite($myfile, $mailtext);
fclose($myfile);

$uid3             = uniqid();
$reference_liefer = "/data/app/vhosts/adapter/mailservice/templates/" . $uid3;
$myfile           = fopen($reference_liefer, "w");
fwrite($myfile, $liefermailtext);
fclose($myfile);

if ($debug == 2) {
    $sql_mailer = ("insert into mailer (address, subject, content) values ('" . $address['ba_email'] . "', 'Materialanforderung', '" . $reference . "')");
    //$mysqli->query($sql_mailer);
    mysqli_query($dbAdapter, $sql_mailer);

    $sql_mailer = ("insert into mailer (address, subject, content) values ('versand@herzstiftung.de', 'Lieferschein: " . $betreff . "', '" . $reference_liefer . "')");
    //$mysqli->query($sql_mailer);
    mysqli_query($dbAdapter, $sql_mailer);
}

/*$id = 0;
$sql_count = ("select id from countex order by id desc limit 1;");
echo "countexSQL: " . $sql_count . "<br/>";
foreach ($db->query($sql_count) as $row) {
$id = $row['id'];
echo "countexId: " . $id . "<br/>";
}
$id = $id + 2;
 */

//$myObj->success = "Bestellung übermittelt";
//$myObj->error = "Probleme bei der Übermittlung";

//$myJSON = json_encode($myObj);

$mysqli->close();
return;

//mysqli_close($db);

function getArtikel($id, $mysqli)
{
    $safeId = mysqli_real_escape_string($mysqli, $id);
    $result = [];

    $selectSQL = ("select id, name, item_id from itemba where item_id='" . $safeId . "' or id='" . $safeId . "'");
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
    $logfile = fopen("/data/app/vhosts/mailer_ba.log", "a") or die("Unable to open file mailer_ba!");
    fwrite($logfile, $sessionId . "-" . $text . "\n");
    fclose($logfile);
}

