<?php
if (1 == 1) {
                                                      // Mailproperties
    $mailhost     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser     = 'wp1015006-infodhs';
    $mailpassword = '2BQ%LJBmk#p=g!HuQ4Vp'; // SMTP password
    $mailsendfrom = "info@herzstiftung.de";

                                                           // Mailproperties DSHF
    $mailhost_DSHF     = 'wp1015006.mailout.server-he.de'; // Set the SMTP server to send through
    $mailuser_DSHF     = 'wp1015006-infodshf';
    $mailpassword_DSHF = 'tyhdyt-hUdcy0-fipquh'; // SMTP password
    $mailsendfrom_DSHF = "info@dshf.de";
}

$mail_user     = 'info@dhs-frankfurt.de';
$mail_password = 'pyqde3-gYtzon-zohtig1';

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

