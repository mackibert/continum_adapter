<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '/home/adapter/phpmailer/Exception.php';
require '/home/adapter/phpmailer/PHPMailer.php';
require '/home/adapter/phpmailer/SMTP.php'; 

// CORS: only allow requests from a fixed whitelist of trusted origins
$allowed_origins = array(
    'https://herzstiftung.de',
    'https://www.herzstiftung.de',
    'https://beauftragte-herzstiftung-dev.datafarm.de',
    'https://beauftragte-herzstiftung-stage.datafarm.de',
    'https://www.beauftragte-herzstiftung.de',
    'https://beauftragte-herzstiftung.de',
    'https://adapter.herzstiftung.de',
    'https://adapter-neu.herzstiftung.de',
    'https://adapter-alternate.herzstiftung.de',
    'https://stage.herzstiftung.de',
    'https://dev.herzstiftung.de',
    'http://localhost:3000',
    'http://localhost:8080',
    'http://localhost:4200'
);

$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
if ($origin && in_array($origin, $allowed_origins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    if (!empty($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header('Access-Control-Allow-Headers: ' . $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']);
    } else {
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
    }
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
}

// respond to preflight and exit early
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}


///////////////////////
$debug = 0;
///////////////////////

$db_address = "localhost";
$db_name = "bb";
$db_user = "root";
$db_pass = "dhs1234";

if (isset($_GET['ernie'])) {
    $sessionId = $_GET['ernie'];
} else {
    $sessionId = "6299b981dd599";
}

if (isset($_GET['e'])) {
    $e = $_GET['e'];
} else {
    $e = "";
}

if (isset($_GET['n'])) {
    $n = $_GET['n'];
} else {
    $n = "";
}

$bestellungenAnzeigen = 1;

$path = "/export/";
$cnt = 0;
$message  = "";
$mitglieder = "";
$spender = "";

$heute = date("d.m.Y");
$new_token = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$filearray[] = [];

$today = date("d.m.Y", time());
$gestern = date("d.m.Y", time() - 60 * 60 * 24);
$yesterday = date("Y-m-d", time() - 60 * 60 * 24);

// $gestern = "10.12.2021";
// $yesterday = "2021-12-10";

$mailtemplate = "";
$handle = fopen("/home/adapter/templates/mail_template_intern.html", "r") or die("Unable to open file mail_template_intern.txt!");
while ($inhalt = fgets($handle, 4096)) {
    $mailtemplate .= $inhalt;
}
fclose($handle);

$liefermailtemplate = "";
$handle = fopen("/home/adapter/templates/mail_template_lieferschein.html", "r") or die("Unable to open file mail_template_lieferschein.txt!");
while ($inhalt = fgets($handle, 4096)) {
    $liefermailtemplate .= $inhalt;
}
fclose($handle);



// Get Data
$mysqli = new mysqli($db_address, $db_user, $db_pass, $db_name);

if ($mysqli -> connect_errno) {
  echo "Trying " . $db_address . " " . $db_name;  
  echo "Failed to connect to MySQL: " . $mysqli -> connect_error;
  exit();
}

$selectSQL = ("select * from babaskets where session='" . $sessionId . "'");
$itemPresent = $mysqli->query($selectSQL);
$items = array();
foreach ($itemPresent as $row) { 
    $i = array('itemId' => $row["id"], 'amount' => $row["amount"]);
    echo var_dump($i);
    array_push($items, $i);
}

$selectSQL = ("select * from baaddress where session='" . $sessionId . "'");
$itemPresent = $mysqli->query($selectSQL);
while ($row = $itemPresent -> fetch_array()) {
    //printf("%s (%s)\n", $obj->Lastname, $obj->Age);
    $address['company']= $row["company"];
    $address['salutation'] = $row["salutation"];
    $address['title'] = $row["title"];
    $address['firstname'] = $row["firstname"];
    $address['lastname'] = $row["lastname"];
    $address['street'] = $row["street"];
    $address['zipcode'] = $row["zipcode"];
    $address['city'] = $row["city"];
    $address['email'] = $row["email"];
}
$itemPresent -> free_result();

foreach ($itemPresent as $row) { 
//        $i = array('company' => $row["company"], 'title' => $row["title"]);
    array_push($address, array('company' => $row["company"]));
    array_push($address, array('salutation' => $row["salutation"]));
    array_push($address, array('title' => $row["title"]));
    array_push($address, array('firstname' => $row["firstname"]));
    array_push($address, array('lastname' => $row["lastname"]));
    array_push($address, array('street' => $row["street"]));
    array_push($address, array('zipcode' => $row["zipcode"]));
    array_push($address, array('city' => $row["city"]));
    array_push($address, array('email' => $row["email"]));
}
$adresse = $address['salutation'] . " " . $address['title'] . "<br />";
$adresse = $address['firstname'] . " " . $address['lastname'] . "<br />";
$adresse .= $address['street'] . "<br />";
$adresse .= $address['zipcode'] . " " . $address['city'] . "<br />";
$adresse .= $address['email'] . "<br />";

$ansprechpartner = "";

$absender   = "info@herzstiftung.de";
$betreff    = "Materialbestellung vom " . $heute;
$antwortan  = "info@herzstiftung.de";
$header = "From: info@herzstiftung.de";

$full = $message;

$artikel = "<table cellspacing='20px'>";

foreach($items as $item) { 

    $a = getArtikel($item['itemId'], $mysqli);

    $artikel .= "<tr>";
    $artikel .= "<td>";
    $artikel .= $item['amount'] . "x";
    $artikel .= "</td>";
    $artikel .= "<td>";
    $artikel .= $a['name'];
    $artikel .= "</td>";
    $artikel .= "</tr>";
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
foreach($items as $item) { 

    $a = getArtikel($item['itemId'], $mysqli);

    $artikel_liefer .= "<tr>";
    $artikel_liefer .= "<td>";
    $artikel_liefer .= $zeile;
    $artikel_liefer .= "</td>";
    $artikel_liefer .= "<td>";
    $artikel_liefer .= $item['item_id'];
    $artikel_liefer .= "</td>";
    $artikel_liefer .= "<td>";
    $artikel_liefer .= $a['name'];
    $artikel_liefer .= "</td>";
    $artikel_liefer .= "<td>";
    $artikel_liefer .= $item['amount'] . "x";
    $artikel_liefer .= "</td>";
    $artikel_liefer .= "</tr>";
    $zeile = $zeile + 10000;
} 
$artikel_liefer .= "</table>";

echo $artikel;

$anrede = "Sehr geehrter Herr ";
if ($address['salutation']=="Frau") {
    $anrede = "Sehr geehrte Frau ";
}
$anrede .= $address['title'] . " ";
$anrede .= $address['lastname'] . " ";


// Ersetzungen
$mailtext = $mailtemplate;
$mailtext = str_replace("[[datum]]", $heute, $mailtext);
$mailtext = str_replace("{{BESTELLID}}", $sessionId, $mailtext);
$mailtext = str_replace("{{ANREDE}}", $anrede, $mailtext);
$mailtext = str_replace("{{ADRESSE}}", $adresse, $mailtext);
$mailtext = str_replace("{{ARTIKEL}}", $artikel, $mailtext);
$mailtext = str_replace("{{VERANSTALTUNG}}", $e, $mailtext);
$mailtext = str_replace("{{BEMERKUNGEN}}", $n, $mailtext);

// Ersetzungen
$liefermailtext = $liefermailtemplate;
$liefermailtext = str_replace("[[datum]]", $heute, $liefermailtext);
$liefermailtext = str_replace("{{BESTELLID}}", $sessionId, $liefermailtext);
$liefermailtext = str_replace("{{ANREDE}}", $anrede, $liefermailtext);
$liefermailtext = str_replace("{{ADRESSE}}", $adresse, $liefermailtext);
$liefermailtext = str_replace("{{ARTIKEL_LIEFER}}", $artikel_liefer, $liefermailtext);
$liefermailtext = str_replace("{{VERANSTALTUNG}}", $e, $liefermailtext);
$liefermailtext = str_replace("{{BEMERKUNGEN}}", $n, $liefermailtext);


$myfile = fopen("/home/adapter/templates/mail.txt", "w") or die("Unable to open file mail.txt!");
fwrite($myfile, $mailtext);
fclose($myfile);

//mail_att($m, $betreff, $mailtext, $absender, $absender, $absender, "", $debug);

//./vhosts/adapter/mailservice/templates/mailer.php
$fh = fopen('/data/app/vhosts/adapter/_/logs/mail.log', 'a');   // 'a' = append, Pointer ans Dateiende
fwrite($fh, './vhosts/adapter/mailservice/templates/mailer.php ->' . PHP_EOL);
fclose($fh);

mail_att("schramm@objectix.de", "Materialanforderung: " . $betreff, $mailtext, $absender, $absender, $absender, "", $debug);

mail_att("schramm@objectix.de", "Lieferschein: " . $betreff, $liefermailtext, $absender, $absender, $absender, "", $debug);

mail_att("schramm@objectix.de", "(7) Mail sent by /data/app/vhosts/adapter/mailservice/templates/mailer.php: " . $betreff, $liefermailtext, $absender, $absender, $absender, "", $debug);

$date = date_create();
date_timestamp_get($date);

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

$mysqli -> close();
return;

//mysqli_close($db);

function getArtikel($id, $mysqli) {

    $selectSQL = ("select id, name from item where id='" . $id . "'");
    echo $selectSQL;
    $itemPresent = $mysqli->query($selectSQL);

    $result = array();
    foreach ($itemPresent as $row) { 
        return array('id' => $row["id"], 'name' => $row["name"]);
        //echo "*" . $row["name"]   ;
        //array_push($result, $i);
    }

    return $result;
}


function __mail_att($to, $subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug)
{

    $mail = new PHPMailer(true);

    try {

        $mail->isSMTP();                                            // Send using SMTP
        $mail->Host       = 'smtp.ionos.de';                    // Set the SMTP server to send through
        $mail->SMTPAuth   = true;
        $mail->Username   = 'info@dhs-frankfurt.de';                     // SMTP username
        $mail->Password   = 'pyqde3-gYtzon-zohtig';                               // SMTP password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;                                    // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

        //Recipients
        $mail->setFrom('info@herzstiftung.de', 'herzstiftung');
        $mail->addReplyTo('info@herzstiftung.de', 'herzstiftung');

        // Content
        $mail->isHTML(true);                                  // Set email format to HTML
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        // SENDING

        if ($debug == 1) {
            $mail->addAddress('schramm@objectix.de', 'DHS');     // Add a recipient

        } else {
            $mail->addAddress($to, 'herzstiftung.de');     // Add a recipient

        }

        $mail->send();
    } catch (Exception $e) {
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }
}
