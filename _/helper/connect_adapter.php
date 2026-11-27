<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
//require '/data/app/vhosts/adapter/mailservice/mailerLib.php';
                                              // Mailproperties
$mailhost = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
$mailuser = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_ADAPTER_PHP_08C82E2D_MAILUSER_1');

$mailpassword = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_ADAPTER_PHP_08C82E2D_MAILPASSWORD_1'); // SMTP password
$mailsendfrom = "info@herzstiftung.de";

//$dbAdapter = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
//$dbAdapter = mysqli_connect("87.106.153.72", "admin", "1303mack", "DHSADAPTER_TEST", 24964);
$dbAdapter = mysqli_connect("app01-live", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%", "DHSADAPTER_STAGE");
mysqli_query($dbAdapter, "SET NAMES 'utf8'");
if (! $dbAdapter) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$mail_user     = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_ADAPTER_PHP_08C82E2D_MAIL_USER_1');
$mail_password = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_ADAPTER_PHP_08C82E2D_MAIL_PASSWORD_1');

function createUserHistory($email, $action, $activity)
{
    global $dbAdapter;
    $sql_admin = ("insert into user_history (email, timestamp, action, activity) values ('" . $email . "','" . date("Y-m-d H:i:s") . "','" . $action . "','" . $activity . "')");
    echo "\n" . $sql_admin;
    if (mysqli_query($dbAdapter, $sql_admin)) {
        echo "\nUserHistory created successfully<br/>";
    } else {
        echo "\nError creating user: " . mysqli_error($dbAdapter);
    }
}

//function __mail_att($to, $bcc, $subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug, $sendername)
function mailToBcc($to, $bcc, $subject, $body)
{
    echo "connect_adapter.php/MailToBcc: " . $to . " " . $bcc . " " . $subject;
/*    mail_att(
    $to,
    $bcc,
    $subject,
    $body,
    'info@herzstiftung.de',
    'info@herzstiftung.de',
    'info@herzstiftung.de',
    '',
    0
);

    $url  = 'http://app01-live/mailservice/mailer.php';
    $data = ['empfaenger' => $to, 'bcc' => $bcc, 'subject' => $subject, 'mailtext' => $body];

    $options = [
        'http' => [
            'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
            'method'  => 'POST',
            'content' => http_build_query($data),
        ],
    ];

    $context = stream_context_create($options);
    $result  = file_get_contents($url, false, $context);
    echo $to . " " . $subject . " " . $result;
    if ($result === false) {
        echo "Message could not be sent. Mailer Error";

    } else {
        var_dump(http_response_code(200));
    }
        */
}

function mailTo22($to, $subject, $body)
{
    echo "connect_adapter.php/MailToBcc: " . $to . " " . $bcc . " " . $subject;
    /*
    $url  = 'http://app01-live/mailservice/mailer.php';
    $data = ['empfaenger' => $to, 'subject' => $subject, 'mailtext' => $body];

    $options = [
        'http' => [
            'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
            'method'  => 'POST',
            'content' => http_build_query($data),
        ],
    ];

    $context = stream_context_create($options);
    $result  = file_get_contents($url, false, $context);
    echo $to . " " . $subject . " " . $result;
    if ($result === false) {
        echo "Message could not be sent. Mailer Error";

    } else {
        echo "Mailer: Mail sent!";
        //var_dump(http_response_code(200));
    }
        */
}
