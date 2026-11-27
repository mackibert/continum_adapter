<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '/home/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

include '/home/adapter/crons/connect_adapter.php';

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

    if (isset($_SERVER['REQUEST_METHOD'])) {
    
        if (isset($_SERVER['HTTP_ORIGIN'])) {
            // Decide if the origin in $_SERVER['HTTP_ORIGIN'] is one
            // you want to allow, and if so:
            header("Access-Control-Allow-Origin: *");
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Max-Age: 86400');    // cache for 1 day
        }

        // Access-Control headers are received during OPTIONS requests
        if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
            
            if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']))
                // may also be using PUT, PATCH, HEAD etc
                header("Access-Control-Allow-Methods: GET, POST, OPTIONS");         
            
            if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']))
                header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");

            exit(0);
        }
        $user_id = htmlentities($_GET['id'], ENT_QUOTES, 'UTF-8');
        $user_id = filter_var($user_id, FILTER_SANITIZE_EMAIL);
        
        $user_uid = htmlentities($_GET['uid'], ENT_QUOTES, 'UTF-8');
        $user_uid = filter_var($user_uid, FILTER_SANITIZE_EMAIL);
    
    } else {

        $user_id = 1;
        $user_uid="";
    }
        
//////////////////////////////////////////////////////////////
// Here goes the sun

$status = "Token-Tool-Prozess";

    $date = date_create();

      // DB-Connect
      $db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
      if(!$db) {
          exit("Verbindungsfehler: ".mysqli_connect_error());
      }

$status .= "Datenbank verbunden\n";

   
    //XX bis 22.7.
    //X2X seit 22.7.21
    //oxQWRtaW ab 2023, wird mit e-Mail Adresse angereichert
    /*$new_token = "oxQWRtaW"; //str_replace("-", "", trim($new_token)) . "X2X";


    // todo
    //update user set access_token='1', onetimetoken='1' where id='1'
    $sql_new_token = ("update user set access_token='" . $new_token . "', onetimetoken='" . $new_token . "' where id='" . $user_id . "'");
    if (mysqli_query($db, $sql_new_token)) {
        $status .= "new Token set\n";
    } else {
        $status .= "ERROR new Token set\n";
    }
     */
  
//$sql = ("SELECT count(email) FROM user where email='" . $user_id . "'");


      //////////////////////////////    
    // RETRIEVE DATA    
    $completeLink = "";
    if (isset($user_uid) && $user_uid!="") {
        $sql = ("SELECT email, access_token FROM user where uid='" . $user_uid . "'");
        $newId = $user_id + 1000;
        $sql_deactivate = ("update user set access_token='---', onetimetoken='----', id='" . $newId . "', history='former " . $user_id . " ', onetimetoken='" . $new_token . "' where id='" . $user_id . "' and uid!=" . $user_uid);
        if (mysqli_query($db, $sql_deactivate)) {
            $status .= "Other entries deactivated\n";
            $status .= $sql_deactivate . "\n";
        } else {
            $status .= "ERROR Other entries deactivated\n";
        }
    } else {
        $sql = ("SELECT email, access_token FROM user where id='" . $user_id . "'");
    }
    //echo "<li>sql: " . $sql . "</li>";
    $sendtoken = "";

    foreach ($db->query($sql) as $row) {
        $encoded = urlencode("oxQWRtaW__" . $row['email']);
        $completeLink = "https://www.herzstiftung.de/registration_via_email?email=" . urlencode($row['email']) . "&ott=" . $encoded;
        $link = "<a href='" . $completeLink  . "'>Klicken Sie bitte hier, um Zugang zu erhalten</a>";
        $email = $row['email'];
        $token = $row['onetimetoken'];
        $sendtoken = $row['access_token'];
        $status .= "$sendtoken: " . $sendtoken . "\n";
    }

    if ($email=="") {
        //echo '[{"state": "fail", "message": "Keine E-MAIL Adresse vorhanden für Mitglied# ' . $user_id . ' "}]';
        exit;
    }
    // TODO: MULTI-EMAIL

    $mailtext = "";

    $fh = fopen('/home/adapter/mailservice/templates/mail_template_token.html','r');
    while ($line = fgets($fh)) {
        $mailtext .= $line;
    }
    fclose($fh);

    if (isset($link)) {
     
        $mailtext = str_replace("{{LINK}}", $link, $mailtext);

    }

    $veto = false;
    if (isset($link)) {
        
    } else {
        $veto = true;
        //echo '[{"state": "fail", "message": "E-Mail nicht bekannt"}]';
    }

    if (!$veto) {
        
        mailToBCC($email, "webseite@herzstiftung.de", "Ihr Registrierungslink", $mailtext);
        
        //echo '[{"state": "ok", "message": "Mail wurde an ' . $email . ' gesendet!"}]';
        $status .= "Mail wurde an " . $email . " gesendet!\n";

        $sql_token = ("insert into log (id, email, action, content) values ('" . $user_id . "', '" . $email . "', 'New token (" . $sendtoken . ") sent', '" . urlencode($mailtext) . "');");
        if (mysqli_query($db, $sql_token)) {
            //echo "<li>logged</li>";
        } else {
            echo "Error logging: " . mysqli_error($db) . "\n";
        }
        
        $sql_token = ("insert into tokenlink (email, sendtoken, info) values ('" . $email . "', 'New token (" . $sendtoken . ") sent', '" . $status . "');");
        if (mysqli_query($db, $sql_token)) {
            //echo "<li>logged</li>";
        } else {
            //echo "Error logging: " . mysqli_error($db) . "\n";
        }

        $uuidv4 = guidv4();

        $myfile = fopen('/home/adapter/correspondence/' . $uuidv4 . '.html', "w");
        fwrite($myfile, $mailtext);
        fclose($myfile);
        //echo "archived<br/>";

        /*
        $link = "https://adapter.herzstiftung.de/correspondence/"  . $uuidv4 . ".html";
        $sql_admin = ("insert into useraction (action, email) values ('Mail gesendet (<a href=\"" . $link . "\">" . $link . "</a>)', '" . $_POST['empfaenger'] . "')");
        echo $sql_admin . "<br/>";
        if (mysqli_query($db, $sql_admin)) {
            echo "<li>logged</li>";
        } else {
            echo "Error logging: " . mysqli_error($db) . "\n";
        }

*/

        $reference = "/home/adapter/mailservice/mailarchive/" . $uuidv4 . '.html';
        $myfile = fopen($reference, "w") or die("Unable to open file!");
        fwrite($myfile, $mailtext);
        fclose($myfile);
        $sql_mailer = ("insert into mailer (address, subject, content) values ('" . $email . "', 'MAILSERVICE: New token (" . $sendtoken . ") sent', '" . $reference . "')");
        mysqli_query($db, $sql_mailer);
        
    } 

    mysqli_close($db);
    exit;
?>