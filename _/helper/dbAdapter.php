<?php
// DB-Zugang zentral aus der globalen .env (statt Hardcoding).
require_once '/data/app/vhosts/adapter/_/topics/env_loader.php';
loadEnv('/data/app/vhosts/adapter/.env');

if (!isset($env)) {
    $env = "live";
}

// live/else -> Adapter (Stage); dev -> Dev
if ($env == "dev") {
    $dbAdapter = mysqli_connect(getenv('DB_DEV_HOST'), getenv('DB_DEV_USER'), getenv('DB_DEV_PASS'), getenv('DB_DEV_NAME'));
} else {
    $dbAdapter = mysqli_connect(getenv('DB_ADAPTER_HOST'), getenv('DB_ADAPTER_USER'), getenv('DB_ADAPTER_PASS'), getenv('DB_ADAPTER_NAME'));
}

$dbAdapterMailerLib = mysqli_connect(getenv('DB_ADAPTER_HOST'), getenv('DB_ADAPTER_USER'), getenv('DB_ADAPTER_PASS'), getenv('DB_ADAPTER_NAME'));

mysqli_query($dbAdapter, "SET NAMES 'utf8'");
mysqli_query($dbAdapter, "SET CHARACTER SET 'utf8'");

if (! $dbAdapter) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$dbAdapter->query("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");
?>