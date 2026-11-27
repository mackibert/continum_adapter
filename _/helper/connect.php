<?php

require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

// Konfiguration zentral aus der globalen .env (statt Hardcoding).
require_once '/data/app/vhosts/adapter/_/topics/env_loader.php';
loadEnv('/data/app/vhosts/adapter/.env');

if (1 == 1) {
    // Mailproperties DHS (aus .env: SMTP_DHS_*)
    $mailhost     = getenv('SMTP_DHS_HOST');
    $mailuser     = getenv('SMTP_DHS_USER');
    $mailpassword = getenv('SMTP_DHS_PASSWORD');
    $mailsendfrom = getenv('SMTP_DHS_FROM');

    // Mailproperties DSHF (aus .env: SMTP_DSHF_*)
    $mailhost_DSHF     = getenv('SMTP_DSHF_HOST');
    $mailuser_DSHF     = getenv('SMTP_DSHF_USER');
    $mailpassword_DSHF = getenv('SMTP_DSHF_PASSWORD');
    $mailsendfrom_DSHF = getenv('SMTP_DSHF_FROM');
}

// Adapter-Database (aus .env: DB_ADAPTER_*)
$dbAdapter = mysqli_connect(getenv('DB_ADAPTER_HOST'), getenv('DB_ADAPTER_USER'), getenv('DB_ADAPTER_PASS'), getenv('DB_ADAPTER_NAME'));
mysqli_query($dbAdapter, "SET NAMES 'utf8'");
mysqli_query($dbAdapter, "SET CHARACTER SET 'utf8'");

if (! $dbAdapter) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$dbTest = mysqli_connect(getenv('DB_ADAPTER_HOST'), getenv('DB_ADAPTER_USER'), getenv('DB_ADAPTER_PASS'), getenv('DB_ADAPTER_NAME'));
mysqli_query($dbTest, "SET NAMES 'utf8'");
mysqli_query($dbTest, "SET CHARACTER SET 'utf8'");

if (! $dbTest) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$dbNav = mysqli_connect(getenv('DB_NAV_HOST'), getenv('DB_NAV_USER'), getenv('DB_NAV_PASS'), getenv('DB_NAV_NAME'));
mysqli_query($dbNav, "SET NAMES 'utf8'");
mysqli_query($dbNav, "SET CHARACTER SET 'utf8'");

if (! $dbNav) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$mail_user     = getenv('SMTP_IONOS_USER');
$mail_password = getenv('SMTP_IONOS_PASSWORD');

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
