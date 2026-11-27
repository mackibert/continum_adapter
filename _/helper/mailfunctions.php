<?php

require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

function mailTo($to, $subject, $body)
{
    echo "connect_adapter.php/MailTo: " . $to . " " . $subject;
    mailIntern($to, $subject, $body);
}

function mail2To($to, $subject, $body)
{
    echo "connect_adapter.php/Mail2To: " . $to . " " . $subject;
    mailIntern($to, $subject, $body);
}

function mailIntern($to, $subject, $body)
{
    echo "connect_adapter.php/MailTo: " . $to . " " . $subject;
    mail_att(
        $to, // Empfänger
        'schramm@objectix.de',                      // BCC
        $subject,              // Betreff
        $body, // Nachricht (HTML)
        'info@herzstiftung.de',  // Absender
        'info@herzstiftung.de',  // Absender-Email
        'info@herzstiftung.de',  // Reply-To
        '',                      // Dateianhänge (optional)
        0                        // Debug-Modus (0=normal, 1=Test)
    );
    echo "Mailer: Mail sent!";
    /*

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
        */
}
?>
