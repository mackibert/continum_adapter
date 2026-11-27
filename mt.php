<?php
require '/data/app/vhosts/adapter/mailservice/mailerLib.php';

mail_att(
    'schramm@objectix.de',
    '',
    'Betreff',
    '<b>Mailtext</b>',
    'info@herzstiftung.de',
    'info@herzstiftung.de',
    'info@herzstiftung.de',
    '',
    0
);
