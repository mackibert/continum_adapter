<?php
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';

require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

if (1 == 1) {
                                                      // Mailproperties
    $mailhost     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser     = dhsRequiredEnv('DHS_MIGRATED_TOPICS_EVENTS_CONNECT_LIVE_PHP_D8AF953B_MAILUSER_1');
    $mailpassword = dhsRequiredEnv('DHS_MIGRATED_TOPICS_EVENTS_CONNECT_LIVE_PHP_D8AF953B_MAILPASSWORD_1'); // SMTP password
    $mailsendfrom = "info@herzstiftung.de";

                                                           // Mailproperties DSHF
    $mailhost_DSHF     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser_DSHF     = dhsRequiredEnv('DHS_MIGRATED_TOPICS_EVENTS_CONNECT_LIVE_PHP_D8AF953B_MAILUSER_DSHF_1');
    $mailpassword_DSHF = dhsRequiredEnv('DHS_MIGRATED_TOPICS_EVENTS_CONNECT_LIVE_PHP_D8AF953B_MAILPASSWORD_DSHF_1'); // SMTP password
    $mailsendfrom_DSHF = "info@dshf.de";
}

// Adapter-Database
$dbAdapter = mysqli_connect("app01-live", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%", "DHSADAPTER_STAGE");
mysqli_query($dbAdapter, "SET NAMES 'utf8'");
mysqli_query($dbAdapter, "SET CHARACTER SET 'utf8'");

/*$dbAdapter = mysqli_connect("app01-live", "DHSADAPTER_TEST_dbu_1", "ieh7AipeiyieRu]e", "DHSADAPTER_TEST");
mysqli_query($dbAdapter, "SET NAMES 'utf8'");
mysqli_query($dbAdapter, "SET CHARACTER SET 'utf8'");
*/
if (! $dbAdapter) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$dbTest = mysqli_connect("app01-live", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%", "DHSADAPTER_STAGE");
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

$mail_user     = dhsRequiredEnv('DHS_MIGRATED_TOPICS_EVENTS_CONNECT_LIVE_PHP_D8AF953B_MAIL_USER_1');
$mail_password = dhsRequiredEnv('DHS_MIGRATED_TOPICS_EVENTS_CONNECT_LIVE_PHP_D8AF953B_MAIL_PASSWORD_1');

function mailTo($to, $subject, $body)
{
    //$url = 'http://app01-live/mailservice/mailer.php';
    //mailIntern($url, $to, $subject, $body);
    mail_mail($to, '', $subject, $body, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 0);    
}

function mail2To($to, $subject, $body)
{
    //$url = 'https://adapter.herzstiftung.de/mailservice/mailerUTF8.php';
    //mailIntern($url, $to, $subject, $body);
    mail_mail($to, '', $subject, $body, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 0);    

}

function mailIntern($url, $to, $subject, $body)
{
    $data    = ['empfaenger' => $to, 'subject' => $subject, 'mailtext' => $body];
    $options = [
        'http' => [
            'header'  => "Content-type: application/x-www-form-urlencoded; charset=UTF-8\r\n",
            'method'  => 'POST',
            'content' => http_build_query($data),
        ],
    ];

    $context = stream_context_create($options);
    $result  = file_get_contents($url, false, $context);
    if ($result === false) {
        echo "Message could not be sent. Mailer Error\r\n";
        // letzten fehler ausgeben
        error_log("Mailer Error: " . error_get_last()['message']);
    } else {
        echo "Message sent to " . $to . " !\r\n";
    }
}
