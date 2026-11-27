<?php

ini_set('display_errors', '1');
error_reporting(E_ALL);

// Environment
$env = "live";

// Basis-Includes
include '/data/app/paths.php';
include $project_root .	'helper/dbAdapter.php';
//include $project_root .	'helper/mailfunctions.php';
require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

// Ensure DB connection uses utf8mb4 for any DB-derived content
if (isset($dbAdapter) && function_exists('mysqli_set_charset')) {
    @mysqli_set_charset($dbAdapter, 'utf8mb4');
}

$debug = 0; 

if (isset($argv[1])) {
    $debug = $argv[1];
    echo "Continue with " . $debug . "\n";    
} 

if (isset($_SERVER['HTTP_ORIGIN'])) {
    // Decide if the origin in $_SERVER['HTTP_ORIGIN'] is one
    // you want to allow, and if so:
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
}

// Access-Control headers are received during OPTIONS requests
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] == 'OPTIONS') {

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']))
    // may also be using PUT, PATCH, HEAD etc
    {
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    }

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }

    exit(0);
}

/******************************
 Aufruf-Parameter

 Keine              : Die aktuelle Bestellstatistik des Vortags wird an webseite versandt

 ernie=2024-09-02   :  Die Bestellstatistik des 2.9. wird versandt

 bert=1             : Es wird nur ausgegeben, keine Mail

 $debug=1           : Mail an schramm@
 */

$path               = "/export/";
$cnt                = 0;
$new_last_indicator = 0;
$message            = "";
$mitglieder         = "";
$spender            = "";

$heute         = date("Y-m-d");
$heute_display = date("d.m.Y");

//$heute         = date("Y-m-d", strtotime("2026-01-11"));   
//$heute_display = date("d.m.Y", strtotime("2026-01-11"));


if (isset($_GET['ernie'])) {
    //echo ($_GET['ernie']);
    $heute = date($_GET['ernie']);
    //echo ($heute);
    $heute_display = $_GET['ernie'];
}

$new_token   = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$filearray[] = [];

$message = '<!doctype html><html><head><meta charset="utf-8"><style>
body{font-family: Arial,Helvetica,sans-serif;color:#222;background:#fff}
.container{max-width:900px;margin:0 auto;padding:18px}
.header{border-bottom:1px solid #e6e6e6;margin-bottom:14px;padding-bottom:8px}
h1{font-size:20px;margin:0;padding:0}
.lead{color:#555;margin:8px 0 16px}
.stats{width:100%;border-collapse:collapse;margin-top:10px}
.stats th,.stats td{border:1px solid #e9e9e9;padding:8px;text-align:left;font-size:13px}
.stats tr:nth-child(even){background:#fcfcfc}
.stats th{background:#f5f5f5;font-weight:600}
.sep{border-top:1px solid #eee;margin:12px 0}
.footer{font-size:12px;color:#888;margin-top:18px}
/* Vergleichsspalten initial ausblenden */
.hide-compare .col-prev, .hide-compare .col-pct { display: none; }
.compare-controls{margin:8px 0}
.compare-controls button{background:#0073aa;color:white;border:0;padding:6px 10px;border-radius:4px;cursor:pointer}
</style></head><body><div class="container"><div class="header"><h1>Bestellstatistik vom ' . $heute_display . '</h1></div>';
$message .= '<p class="lead">Report erstellt am: ' . date('d.m.Y H:i') . '</p>';

/*
Bestellungen
*/
$dbAdapter->query("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");

$new_token   = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$filearray[] = [];

$yesterday = date('Y-m-d', strtotime('-1 day', strtotime($heute)));
//$gestern = date("d.m.Y", strtotime('-1 day', strtotime($heute)));

$summe = 0;

$message .= "<h2>Bestellungen Vortag</h2>";
$message .= "<div class=\"sep\"></div>";

$user = ("select medium, count(medium) as cnt from z2 where timestamp>'" . $yesterday . "' and timestamp<'" . $heute . "' group by medium order by cnt desc;");
$userresult = $dbAdapter->query($user);

// Werte des vorherigen Tages (zur Berechnung der prozentualen Veränderung)
$two_days_ago = date('Y-m-d', strtotime('-2 day', strtotime($heute)));
$prevQuery = ("select medium, count(medium) as cnt from z2 where timestamp>'" . $two_days_ago . "' and timestamp<'" . $yesterday . "' group by medium;");
$prevResult = $dbAdapter->query($prevQuery);
$prevCounts = array();
foreach ($prevResult as $prow) {
    $prevCounts[$prow['medium']] = (int)$prow['cnt'];
}

$message .= "<table class=\"stats hide-compare\" id=\"compareTable\"><thead><tr><th>Medium</th><th>Anzahl</th><th class=\"col-prev\">Vorheriger Tag</th><th class=\"col-pct\">Δ (%)</th></tr></thead><tbody>";
$seen = array();
foreach ($userresult as $urow) {
    $medium = htmlspecialchars($urow['medium']);
    $cnt = (int)$urow['cnt'];
    $prev = isset($prevCounts[$urow['medium']]) ? (int)$prevCounts[$urow['medium']] : 0;
    $seen[$urow['medium']] = true;

    if ($prev === 0) {
        $deltaText = ($cnt === 0) ? '0%' : 'Neu';
    } else {
        $pct = round((($cnt - $prev) / $prev) * 100, 1);
        $deltaText = (($pct > 0) ? '+' : '') . $pct . '%';
    }

    $message .= "<tr><td>" . $medium . "</td><td>" . $cnt . "</td><td class=\"col-prev\">" . $prev . "</td><td class=\"col-pct\">" . $deltaText . "</td></tr>";
    $summe += 1;

}

// Medien, die nur am vorherigen Tag vorhanden waren
foreach ($prevCounts as $m => $p) {
    if (isset($seen[$m])) continue;
    $medium = htmlspecialchars($m);
    $cnt = 0;
    $deltaText = '-100%';
    $message .= "<tr><td>" . $medium . "</td><td>" . $cnt . "</td><td class=\"col-prev\">" . $p . "</td><td class=\"col-pct\">" . $deltaText . "</td></tr>";
}

$message .= "</tbody></table><div class=\"sep\"></div>";


$message .= "<h2>Bestellungen gesamt</h2>";
$message .= "<div class=\"sep\"></div>";

$dbAdapter->query("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");

$user = ("select medium, count(medium) as cnt from z2  group by medium order by cnt desc;");
$userresult = $dbAdapter->query($user);

$message .= "<table class=\"stats\">";
$itemsList = array();
foreach ($userresult as $urow) {
    $itemsList[] = $urow; // speichere für spätere Historie
    $message .= "<tr>";

    $message .= "<td>" . $urow['medium'] . "</td><td>" . $urow['cnt'] . "</td>";
    $summe += 1;
    $message .= "</tr>";

}
$message .= "</table>";

$orders = $cnt;

$message .= "<p><strong>Neu:</strong> " . $summe . "</p>";

$message .= "<h2>7-Tage-Historie (z2) — Top 25 Medien</h2>";
$message .= "<div class=\"sep\"></div>";

// Berechne die 7 letzten Tage (endend mit dem Vortag)
$days = array();
$dayLabels = array();
$endBase = strtotime($yesterday);
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-{$i} days", $endBase));
    $days[] = $d;
    $dayLabels[] = date('d.m', strtotime($d));
}

// Top 25 Medien in z2 innerhalb des 7-Tage-Fensters
$startWindow = $days[0];
$endWindow = date('Y-m-d', strtotime('+1 day', strtotime($yesterday)));
$topZ2Query = "SELECT medium, COUNT(*) as total FROM z2 WHERE timestamp>='" . $startWindow . "' AND timestamp<'" . $endWindow . "' GROUP BY medium ORDER BY total DESC LIMIT 25";
$topZ2Result = $dbAdapter->query($topZ2Query);

$message .= "<table class=\"stats\"><thead><tr><th>Medium</th>";
foreach ($dayLabels as $dl) {
    $message .= "<th>" . $dl . "</th>";
}
$message .= "</tr></thead><tbody>";

foreach ($topZ2Result as $trow) {
    $medium = $trow['medium'];
    $message .= "<tr><td>" . htmlspecialchars($medium) . "</td>";

    foreach ($days as $d) {
        $dStart = $d;
        $dEnd = date('Y-m-d', strtotime('+1 day', strtotime($d)));
        $q = "SELECT COUNT(*) as cnt FROM z2 WHERE medium='" . mysqli_real_escape_string($dbAdapter, $medium) . "' AND timestamp>='" . $dStart . "' AND timestamp<'" . $dEnd . "'";
        $res = $dbAdapter->query($q);
        $count = 0;
        if ($res) { foreach ($res as $r) { $count = (int)$r['cnt']; } }
        $message .= "<td>" . $count . "</td>";
    }

    $message .= "</tr>";
}

$message .= "</tbody></table>";
$message .= "<div class=\"sep\"></div>";
$message .= "<div class=\"footer\">Diese E-Mail wurde automatisch erzeugt. Pfad: /data/app/vhosts/adapter/_/topics/status/stats.php</div>";


/*
$absender   = "info@dhs-frankfurt.de";
$betreff    = "Tagesreport vom " . $heute;
$antwortan  = "info@dhs-frankfurt.de";
$header = "From: info@dhs-frankfurt.de";

$full = $message;

if ($debug==0) {
    mail_att($betreff, $message, $absender, $absender, $absender, "");
} else {
    mail_att($betreff, $message, $absender, $absender, $absender, "");
}
*/

$betreff = "Bestellstatistik vom " . $heute_display;

// Ensure message and subject are UTF-8 encoded for mail sending
if (function_exists('mb_convert_encoding')) {
    $message = mb_convert_encoding($message, 'UTF-8', 'auto');
    $betreff = mb_convert_encoding($betreff, 'UTF-8', 'auto');
} else {
    // Fallbacks: best-effort UTF-8
    $message = utf8_encode($message);
    $betreff = utf8_encode($betreff);
}

//mailTo($absender,$betreff, $message);

if (! isset($_GET['bert'])) {
    // function mail_mail($to, $bcc, $subject, $message, $sender='info@herzstiftung.de', $sender_email='info@herzstiftung.de', $reply_email='info@herzstiftung.de', $dateien=[], $debug = 0, $sendername = null)

    if ($debug == 1) {
        //mailTo("schramm@objectix.de", $betreff, $message);
        mail_mail("schramm@objectix.de", '', $betreff, $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 1);

    } else {
	        mail_mail("janssen@herzstiftung.de", '', $betreff, $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 0);
        mail_mail("thevis@herzstiftung.de", '', $betreff, $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 0);
        //mail_mail("dhs@objectix.de", '', $betreff, $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 0);
        mail_mail("merz@herzstiftung.de", '', $betreff, $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 0);
        mail_mail("ney@herzstiftung.de", '', $betreff, $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 0);
    }

    $date = date_create();
    date_timestamp_get($date);

    $sql_admin = ("insert into logbook (job, message, full) values ('orderstats', 'Bestellstatistik', '...shortened...')");
    mysqli_query($dbAdapter, $sql_admin);

} else {
    echo $message;
}

/*
$sql_token = ("insert into stats (timestamp, orders, members, donations) values ('" . date_timestamp_get($date) ."', '" . $orders . "','','');");
echo $sql_token . "\n";
if (mysqli_query($dbAdapter, $sql_token)) {
    echo "Export documented\n";
} else {
    echo "Error documenting" . mysqli_error($dbAdapter) . "\n";
}
*/
mysqli_close($dbAdapter);

/*
function __mail_att($subject, $message, $sender, $sender_email, $reply_email, $dateien) {

    $mail = new PHPMailer(true);

    global $mail_user;
    global $mail_password;

    try {

        $mail->isSMTP();                                            // Send using SMTP                                           // Send using SMTP
        $mail->Host       = 'smtp.ionos.de';                    // Set the SMTP server to send through
        $mail->SMTPAuth   = true;
        $mail->Username   = $mail_user;                     // SMTP username
        $mail->Password   = $mail_password;                               // SMTP password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;

        //Recipients
        $mail->setFrom('web@herzstiftung.de', 'DHS');
        $mail->addReplyTo('web@herzstiftung.de', 'DHS Backend');

        // Content
        $mail->isHTML(true);                                  // Set email format to HTML
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        // SENDING

        if (1==2) {
            $mail->addAddress('debug_dhs@objectix.de', 'DHS');     // Add a recipient

        } else {
            $mail->addAddress('vestweber@herzstiftung.de', 'Martin Vestweber');
            $mail->addAddress('schmitt@herzstiftung.de', 'Benjamin Schmitt');
            $mail->addAddress('stroebel@herzstiftung.de', 'Nadine Stroebel');
            $mail->addAddress('thevis@herzstiftung.de', 'Larissa Thevis');
            $mail->addBCC('dhs@objectix.de');
            $mail->addBCC('schramm@objectix.de', 'Markus Schramm (Tech-DHS)');
        }

        $mail->send();
        echo '.';

    } catch (Exception $e) {
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }

 }
*/
