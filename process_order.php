<?php
include '/data/app/vhosts/adapter/_/helper/mail_connect.php';
$debug = 0; //  PROD

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ERROR);

require '/data/app/vhosts/adapter/mailservice/phpmailer/Exception.php';
require '/data/app/vhosts/adapter/mailservice/phpmailer/PHPMailer.php';
require '/data/app/vhosts/adapter/mailservice/phpmailer/SMTP.php';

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

// Antwort als JSON (kannst du auch "text/plain" machen, wenn dein Client das erwartet)
header('Content-Type: application/json; charset=utf-8');

/*
try {
  $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    logToFile("Content-Type: " . $contentType . "\r\n");
  // 1) application/json (Alternative, falls du später JSON sendest)
  if (stripos($contentType, 'application/json') !== false) {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $event     = $data['event']     ?? null;
    $notes     = $data['notes']     ?? null;
    $recipient = $data['recipient'] ?? null;
    $user      = $data['user']      ?? null;   // hier bereits Array/Objekt
    $items     = $data['items']     ?? [];     // hier bereits Array
  }
  // 2) application/x-www-form-urlencoded (so sendet dein Angular-Code)
  else {
    logToFile("Request method: " . $_SERVER['REQUEST_METHOD'] . "\r\n");
    // PHP decodiert x-www-form-urlencoded automatisch in $_POST
 /*   $user     = json_encode($_POST['user'])     ?? null;
    $items     = json_encode($_POST['items'])     ?? null;
    $event     = $_POST['event']     ?? null;
    $notes     = $_POST['notes']     ?? null;
    $recipient = $_POST['recipient'] ?? null;
*/


    ///////////// Over POST 
    // user & items sind JSON-Strings: in Arrays wandeln
    $user  = isset($_POST['user'])  ? json_decode($_POST['user'],  true) : null;
    $items = isset($_POST['items']) ? json_decode($_POST['items'], true) : [];
    $recipient = isset($_POST['recipient']) ? json_decode($_POST['recipient'], true) : null;
    logToFile("decoded user: " . json_encode($user) . "\r\n");
    logToFile("decoded items: " . json_encode($items) . "\r\n");
    logToFile("decoded recipient: " . json_encode($recipient) . "\r\n");


    // Beispiel: einfache Validierung / Normalisierung
    $event     = trim((string)$event);
    $notes     = $notes !== null ? trim((string)$notes) : null;

    $orderId = bin2hex(random_bytes(8));
    logToFile("json response prepared");

    /*
    echo json_encode([
        'success'  => true,
    'orderId'  => $orderId,
    'received' => [
      'event'     => $event,
      'notes'     => $notes,
      'recipient' => $recipient,
      'user'      => $user,
      'items'     => $items,
    ],
  ], JSON_UNESCAPED_UNICODE);
*/

$salutation = $_POST['user']['salutation'];
$title      = $_POST['user']['title'];
$firstname  = $_POST['user']['firstname'];
$lastname   = $_POST['user']['lastname'];
$street     = $_POST['user']['street'];
$housenumber= $_POST['user']['housenumber'];
$zipcode    = $_POST['user']['zipcode'];
$city       = $_POST['user']['city'];
$country    = $_POST['user']['country'];
$company    = $_POST['user']['company'];
$sessionId  = $_POST['sessionId'];
$event      = $_POST['event'];
$notes      = $_POST['notes'];
$address    = $_POST['recipient'];
$items      = $_POST['items'];

logToFile("---------------------");
logToFile($firstname . " " . $lastname . ", " . $street . " " . $housenumber . ", " . $zipcode . " " . $city . ", " . $country);
logToFile("---------------------");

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

logToFile("data available:\nevent=" . $event . ",\n notes=" . $notes . ",\n recipient=" . $recipient . ",\n user=" . json_encode($user) . ", items=" . json_encode($items));

logToFile("TEST" . $user->street . " " . $user->housenumber . ", " . $user->zipcode);
$anrede = "Sehr geehrter Herr ";
if ($user->salutation == "Frau" || $user->salutation == "2") {
    $anrede = "Sehr geehrte Frau ";     
}
$anrede .= $user->title . " ";
$anrede .= $user->lastname;
$anrede = "Sehr geehrte Damen und Herren";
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

// Ersetzung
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
logToFile("liefermailtext prepared for " . $address['email'] . " with name " . $user['firstname'] . " " . $user['lastname'] . " and address " . $address['street'] . " " . $address['housenumber'] . ", " . $address['zipcode'] . " " . $address['city']);  
//$myfile = fopen("/home/adapter/phpmailer/mail.txt", "w") or die("Unable to open file mail.txt!");
//fwrite($myfile, $mailtext);
//fclose($myfile);

//mail_att($m, $betreff, $mailtext, $absender, $absender, $absender, "", $debug);

// Keep message bodies in UTF-8 to preserve Unicode punctuation and special characters.

$date = date_create();
date_timestamp_get($date);

$uid1 = uniqid();
if ($debug == 1) {
    //echo "### ENDE TEST ###";
    //mailTo("dhs@objectix.de", "TEST Materialanforderung: " . $betreff, $mailtext); //, $absender, $absender, $absender, "", $debug);
    logToFile("Try sending test mail (DEBUG)");
    mailTo("schramm@objectix.de", "TEST BA MAILER", $mailtext);
    logToFile("sent (DEBUG)");

} else {
    //echo "REGULAR";
    mailTo("schramm@objectix.de", "Lieferschein: " . $betreff, $liefermailtext);          //, $absender, $absender, $absender, "", $debug);
    mailTo("schramm@objectix.de", "Materialanforderung: " . $betreff, $mailtext);          //, $absender, $absender, $absender, "", $debug);
  //  mailTo("versand@herzstiftung.de", "Lieferschein: " . $betreff, $liefermailtext);       //, $absender, $absender, $absender, "", $debug);
  //  mailTo("gast-waldmann@herzstiftung.de", "Lieferschein: " . $betreff, $liefermailtext); //, $absender, $absender, $absender, "", $debug);
  //  mailTo($address['email'], "Materialanforderung: " . $betreff, $mailtext);           //, $absender, $absender, $absender, "", $debug);
  //  mailTo($address['ba_email'], "Materialanforderung: " . $betreff, $mailtext);           //, $absender, $absender, $absender, "", $debug);
    //mailTo("thevis@herzstiftung.de", "Materialanforderung: " . $betreff, $mailtext);           //, $absender, $absender, $absender, "", $debug);
    logToFile("sent");
}
/*
//if ($debug == 1) {
$selectSQL = ("update babaskets set session='" . $sessionId . "_" . $uid1 . "' where session='" . $sessionId . "'");
logToFile($selectSQL);

$mysqli->query($selectSQL);

//}

$uid2      = uniqid();
$reference = "/home/adapter/mailservice/mailarchive/" . $uid2;
$myfile    = fopen($reference, "w");
fwrite($myfile, $mailtext);
fclose($myfile);

$uid3             = uniqid();
$reference_liefer = "/home/adapter/mailservice/mailarchive/" . $uid3;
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
//echo "countexSQL: " . $sql_count . "<br/>";
foreach ($db->query($sql_count) as $row) {
$id = $row['id'];
//echo "countexId: " . $id . "<br/>";
}
$id = $id + 2;


//$myObj->success = "Bestellung übermittelt";
//$myObj->error = "Probleme bei der Übermittlung";

//$myJSON = json_encode($myObj);

//$mysqli->close();
*/
return;

//mysqli_close($db);


function logToFile($text)
{
    global $sessionId;
    $logfile = fopen("/data/app/vhosts/adapter/logs/mailer_ba.log", "a") or die("Unable to open file mailer_ba!");
    fwrite($logfile, $sessionId . "-" . $text . "\n");
    fclose($logfile);
}
