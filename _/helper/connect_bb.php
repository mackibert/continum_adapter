<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
 
    // Mailproperties
    $mailhost = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_BB_PHP_3ACE35C0_MAILUSER_1');
    $mailpassword = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_BB_PHP_3ACE35C0_MAILPASSWORD_1'); // SMTP password
    $mailsendfrom = "info@herzstiftung.de";

    $dbBB = mysqli_connect("localhost", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%", "DHSADAPTER_STAGE");
    mysqli_query($dbBB, "SET NAMES 'utf8'");
    if (!$dbBB) {
        exit("Verbindungsfehler: " . mysqli_connect_error());
    }

/*    $dbAdapter = mysqli_connect("", "admin", "1303mack", "DHSADAPTER_TEST");
    mysqli_query($dbAdapter, "SET NAMES 'utf8'");
    if (!$dbAdapter) {
        exit("Verbindungsfehler: " . mysqli_connect_error());
    }
*/

    $mail_user = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_BB_PHP_3ACE35C0_MAIL_USER_1');
    $mail_password = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_BB_PHP_3ACE35C0_MAIL_PASSWORD_1');


function mailToBcc($to, $bcc, $subject, $body) {
    $url = 'http://app01-live/mailservice/mailer.php';
    $data = ['empfaenger' => $to, 'bcc' => $bcc, 'subject' => $subject, 'mailtext' => $body];

    $options = [
        'http' => [
            'header' => "Content-type: application/x-www-form-urlencoded\r\n",
            'method' => 'POST',
            'content' => http_build_query($data),
        ],
    ];

    $context = stream_context_create($options);
    $result = file_get_contents($url, false, $context);
    echo $to . " " . $subject . " " . $result;
    if ($result === false) {
        echo "Message could not be sent. Mailer Error";
        
    } else {
        var_dump(http_response_code(200));
    }
}

function mailTo3($to,$subject, $body) {
    $url = 'http://app01-live/mailservice/mailer.php';
    $data = ['empfaenger' => $to, 'subject' => $subject, 'mailtext' => $body];

    $options = [
        'http' => [
            'header' => "Content-type: application/x-www-form-urlencoded\r\n",
            'method' => 'POST',
            'content' => http_build_query($data),
        ],
    ];

    $context = stream_context_create($options);
    $result = file_get_contents($url, false, $context);
    echo $to . " " . $subject . " " . $result;
    if ($result === false) {
        echo "Message could not be sent. Mailer Error";
        
    } else {
        var_dump(http_response_code(200));
    }
}

?>
