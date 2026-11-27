<?php

require_once '/data/app/vhosts/adapter/_/topics/env_loader.php';
loadEnv('/data/app/vhosts/adapter/.env');

$dbNav = mysqli_connect(getenv('DB_NAV_HOST'), getenv('DB_NAV_USER'), getenv('DB_NAV_PASS'), getenv('DB_NAV_NAME'));
mysqli_query($dbNav, "SET NAMES 'utf8'");
mysqli_query($dbNav, "SET CHARACTER SET 'utf8'");

if (! $dbNav) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

?>
