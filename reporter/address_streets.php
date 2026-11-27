<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
if (!hasModule('address_streets') && !hasModule('address_database')) {
    requireModule('address_streets');
}
header('Location: address_database.php');
exit;
