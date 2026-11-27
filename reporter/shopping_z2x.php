<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
requireModule('bestellungen');
header('Location: bestellnummern_abgleich.php', true, 302);
exit;
