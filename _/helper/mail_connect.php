<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
if (1 == 1) {
                                                      // Mailproperties
    $mailhost     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser     = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAIL_CONNECT_PHP_80A5C07D_MAILUSER_1');
    $mailpassword = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAIL_CONNECT_PHP_80A5C07D_MAILPASSWORD_1'); // SMTP password
    $mailsendfrom = "info@herzstiftung.de";

                                                           // Mailproperties DSHF
    $mailhost_DSHF     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser_DSHF     = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAIL_CONNECT_PHP_80A5C07D_MAILUSER_DSHF_1');
    $mailpassword_DSHF = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAIL_CONNECT_PHP_80A5C07D_MAILPASSWORD_DSHF_1'); // SMTP password
    $mailsendfrom_DSHF = "info@dshf.de";
}

$mail_user     = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAIL_CONNECT_PHP_80A5C07D_MAIL_USER_1');
$mail_password = dhsRequiredEnv('DHS_MIGRATED_HELPER_MAIL_CONNECT_PHP_80A5C07D_MAIL_PASSWORD_1');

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
            'header'  => "Content-type: application/x-www-form-urlencoded; charset=UTF-8\r\n",
            'method'  => 'POST',
            'content' => http_build_query($data),
        ],
    ];

    $context = stream_context_create($options);
    $result  = file_get_contents($url, false, $context);
    if ($result === false) {
        echo "Message could not be sent. Mailer Error\r\n";
    } else {
        echo "Message sent to " . $to . " !\r\n";
    }
}

