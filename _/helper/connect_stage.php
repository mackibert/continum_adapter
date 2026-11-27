<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
if (1 == 1) {
                                                      // Mailproperties
    $mailhost     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser     = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_STAGE_PHP_7B5319CC_MAILUSER_1');
    $mailpassword = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_STAGE_PHP_7B5319CC_MAILPASSWORD_1'); // SMTP password
    $mailsendfrom = "info@herzstiftung.de";

                                                           // Mailproperties DSHF
    $mailhost_DSHF     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser_DSHF     = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_STAGE_PHP_7B5319CC_MAILUSER_DSHF_1');
    $mailpassword_DSHF = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_STAGE_PHP_7B5319CC_MAILPASSWORD_DSHF_1'); // SMTP password
    $mailsendfrom_DSHF = "info@dshf.de";
}

// Adapter-Database
$dbAdapter = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_STAGE");
mysqli_query($dbAdapter, "SET NAMES 'utf8'");
mysqli_query($dbAdapter, "SET CHARACTER SET 'utf8'");

if (! $dbAdapter) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$dbTest = mysqli_connect("localhost", "admin", "1303mack", "test");
mysqli_query($dbTest, "SET NAMES 'utf8'");
mysqli_query($dbTest, "SET CHARACTER SET 'utf8'");

if (! $dbTest) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$dbNav = mysqli_connect("vwp3955.webpack.hosteurope.de", "db1015006-z2wei", "33!%Xzk2lRtZUA43", "db1015006-2");
mysqli_query($dbNav, "SET NAMES 'utf8'");
mysqli_query($dbNav, "SET CHARACTER SET 'utf8'");

if (! $dbNav) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$mail_user     = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_STAGE_PHP_7B5319CC_MAIL_USER_1');
$mail_password = dhsRequiredEnv('DHS_MIGRATED_HELPER_CONNECT_STAGE_PHP_7B5319CC_MAIL_PASSWORD_1');

function mailTo($to, $subject, $body)
{
    $url = 'http://app01-live/mailservice/mailer.php';
    mailIntern($url, $to, $subject, $body);
}

function mail2To($to, $subject, $body)
{
    $url = 'https://adapter.herzstiftung.de/mailservice/mailerUTF8.php';
    mailIntern($url, $to, $subject, $body);
}

function mailIntern($url, $to, $subject, $body)
{

    $data    = ['empfaenger' => $to, 'subject' => $subject, 'mailtext' => $body];
    $options = [
        'http' => [
            'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
            'method'  => 'POST',
            'content' => http_build_query($data),
        ],
    ];

    $context = stream_context_create($options);
    $result  = file_get_contents($url, false, $context);
    //echo $to . " " . $subject . " " . $result;
    if ($result === false) {
        http_response_code(400);
        //echo "Message could not be sent. Mailer Error";

    } else {
        http_response_code(200);
        //var_dump(http_response_code(200));
    }
}
