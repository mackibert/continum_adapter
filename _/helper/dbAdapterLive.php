?php
// HINWEIS: Diese Datei beginnt fehlerhaft mit '?php' (das '<' fehlt) und wird
// dadurch aktuell NICHT als PHP ausgefuehrt. Tag bewusst unveraendert gelassen,
// um bestehendes Verhalten nicht zu aendern. DB-Zugang zentral aus globaler .env.
require_once '/data/app/vhosts/adapter/_/topics/env_loader.php';
loadEnv('/data/app/vhosts/adapter/.env');
$dbAdapter = mysqli_connect(getenv('DB_LIVE_HOST'), getenv('DB_LIVE_USER'), getenv('DB_LIVE_PASS'), getenv('DB_LIVE_NAME'));

mysqli_query($dbAdapter, "SET NAMES 'utf8'");
mysqli_query($dbAdapter, "SET CHARACTER SET 'utf8'");

if (! $dbAdapter) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$dbAdapter->query("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");
?>
