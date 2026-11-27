<?php

ini_set('display_errors', '1');
error_reporting(E_ALL);

// Environment
$env = "live";

// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/dbAdapter.php';
#include $project_root . 'helper/dbNav.php';

require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

$debug = 0;
// $debug = 1;   // Test für spezielles Datum an Schramm
// $debug = 2;   // Test für heute/gestern an Schramm
// $debug = 100; // Produktivversand mit frei wählbarem Datum

if (isset($_GET['debug'])) {
    $debug = (int)$_GET['debug'];
}

$bestellungenAnzeigen = 1;

echo "[INFO] Report-Skript gestartet.\n";

/**
 * Token erzeugen
 */
try {
    $new_token = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
    echo "[INFO] Token generiert: {$new_token}\n";
} catch (Exception $e) {
    echo "[FEHLER] Token konnte nicht generiert werden: " . $e->getMessage() . "\n";
    echo "[TIPP] Prüfe /proc/sys/kernel/random/uuid.\n";
}

/**
 * Referenzdatum ermitteln
 */
$today = determineReferenceDate($debug);
$heute = date("d.m.Y", $today);
$yesterday = date("Y-m-d", $today - 86400);

echo "[INFO] Referenzdatum heute: {$heute}\n";
echo "[INFO] Referenzdatum yesterday: {$yesterday}\n";

/**
 * Mailtemplate laden
 */
$templatePath = "/data/app/vhosts/adapter/_/topics/reports/mail_template.html";
$mailtemplate = loadMailTemplate($templatePath);

/**
 * Bereiche laden
 */
$spenderData = fetchFrbobjectSummary(
    $dbAdapter,
    '%live_Spendenformular%',
    $yesterday,
    'Spender'
);

$dshfData = fetchFrbobjectSummary(
    $dbAdapter,
    'direkte_spende_dshf',
    $yesterday,
    'DSHF Spender'
);

$mitgliederData = fetchFrbobjectSummary(
    $dbAdapter,
    '%live_Mitgliedsformular%',
    $yesterday,
    'Mitglieder'
);

/**
 * Bestellungen zählen
 */
$orders = 0;
if ((int)$bestellungenAnzeigen === 1) {
    $orders = countOrders($dbAdapter, $today);
}

/**
 * Mailinhalt bauen
 */
$message = buildReportHtml(
    $mitgliederData,
    $spenderData,
    $dshfData,
    $orders
);

$absender  = "info@herzstiftung.de";
$betreff   = "Tagesreport vom " . $heute;
$antwortan = "info@herzstiftung.de";

/**
 * Platzhalter im Template ersetzen
 */
$mailtext = str_replace("[[datum]]", $heute, $mailtemplate);
$mailtext = str_replace("{{TEXT}}", $message, $mailtext);

/**
 * Mail versenden
 */
mail_att($betreff, $mailtext, $absender, $absender, $antwortan, "", $debug);

/**
 * Stats schreiben
 */
$timestampNow = time();
if ($debug < 1 || $debug == 100) {
    writeStats($dbAdapter, $timestampNow, $orders, $mitgliederData['count'], $spenderData['count']);
}

/**
 * Logbook schreiben
 */
writeLogbook($dbAdapter, $betreff, $message);

/**
 * Verbindung schließen
 */
mysqli_close($dbAdapter);
echo "[INFO] Datenbankverbindung geschlossen.\n";
echo "[INFO] Skript abgeschlossen.\n";


/* =========================================================
 * HELPER
 * ========================================================= */

function determineReferenceDate(int $debug): int
{
    if ($debug > 0) {
        $today = strtotime("17 April 2026");

        if (isset($_GET['today']) && trim((string)$_GET['today']) !== '') {
            $tmpToday = strtotime((string)$_GET['today']);
            if ($tmpToday !== false) {
                $today = $tmpToday;
            } else {
                echo "[WARNUNG] Ungültiger today-Parameter: " . $_GET['today'] . "\n";
            }
        }

        if ($debug === 2) {
            $today = time();
        }

        return $today;
    }

    return time();
}

function loadMailTemplate(string $templatePath): string
{
    echo "[INFO] Mailtemplate wird geladen...\n";

    $handle = @fopen($templatePath, "r");
    if (!$handle) {
        echo "[FEHLER] Mailtemplate konnte nicht geöffnet werden!\n";
        echo "[TIPP] Prüfe den Pfad {$templatePath}.\n";
        return "<html><body><h3>Tagesreport [[datum]]</h3>{{TEXT}}</body></html>";
    }

    $mailtemplate = '';
    while (($inhalt = fgets($handle, 4096)) !== false) {
        $mailtemplate .= $inhalt;
    }
    fclose($handle);

    return $mailtemplate;
}

function fetchFrbobjectSummary(mysqli $db, string $sourceName, string $date, string $label): array
{
    $sourceEsc = mysqli_real_escape_string($db, $sourceName);
    $dateEsc   = mysqli_real_escape_string($db, $date);

    $sql = "
    SELECT
        transaction_id,
        MAX(company_name) AS company_name,
        MAX(first_name) AS first_name,
        MAX(last_name) AS last_name,
        MAX(rhythm) AS rhythm,
        MAX(amount) AS amount
    FROM frbobject
    WHERE source_name like '{$sourceEsc}'
      AND timestamp = '{$dateEsc}'
      AND bank_iban != '121212'
    GROUP BY transaction_id
    ORDER BY transaction_id
    ";

    echo "[INFO] SQL {$label}:\n{$sql}\n";

    $result = $db->query($sql);
    if (!$result) {
        echo "[FEHLER] Datenbankabfrage fehlgeschlagen ({$label}): " . mysqli_error($db) . "\n";
        echo "[TIPP] Prüfe die Datenbankverbindung und das SQL-Statement.\n";
        return [
            'count' => 0,
            'sum'   => 0,
            'list'  => ''
        ];
    }

    $sum = 0.0;
    $list = '';
    $count = 0;

    foreach ($result as $row) {
        $count++;
        $betrag = calculateAnnualizedAmount($row['amount'], $row['rhythm']);
        $sum += $betrag;

        $name = buildDisplayName(
            (string)$row['company_name'],
            (string)$row['first_name'],
            (string)$row['last_name']
        );

        $transactionId = htmlspecialchars((string)$row['transaction_id'], ENT_QUOTES, 'UTF-8');
        $safeName      = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

        $list .= "<li><small>{$transactionId}</small> {$safeName} (EUR " . number_format($betrag, 0, ',', '.') . ")</li>";
    }

    return [
        'count' => $count,
        'sum'   => $sum,
        'list'  => $list
    ];
}

function calculateAnnualizedAmount($amount, $rhythm): float
{
    $betrag = 0.0;
    $amount = is_numeric($amount) ? (float)$amount : 0.0;
    $rhythm = (int)$rhythm;

    if ($rhythm === 0) {
        $rhythm = 12;
    }

    if ($amount > 0 && $rhythm > 0) {
        $betrag = $amount * (12 / $rhythm);
    }

    return $betrag;
}

function buildDisplayName(string $companyName, string $firstName, string $lastName): string
{
    if (trim($companyName) !== '') {
        return "Firma " . mb_substr(trim($companyName), 0, 1) . ".";
    }

    $firstName = trim($firstName);
    $lastName  = trim($lastName);
    $lastInitial = $lastName !== '' ? mb_substr($lastName, 0, 1) . "." : '';

    return trim($firstName . ' ' . $lastInitial);
}

function countOrders(mysqli $db, int $today): int
{
    $start = date("Y-m-d", $today - 86400);
    $end   = date("Y-m-d", $today);

    $startEsc = mysqli_real_escape_string($db, $start);
    $endEsc   = mysqli_real_escape_string($db, $end);

    $sql = "
    SELECT COUNT(*) AS cnt
    FROM z2
    WHERE timestamp > '{$startEsc}'
      AND timestamp < '{$endEsc}'
    ";
    
    echo "[INFO] SQL Bestellungen:\n{$sql}\n";

    $result = $db->query($sql);
    if (!$result) {
        echo "[FEHLER] Datenbankabfrage fehlgeschlagen (Bestellungen): " . mysqli_error($db) . "\n";
        echo "[TIPP] Prüfe die Datenbankverbindung und das SQL-Statement.\n";
        return 0;
    }

    $row = $result->fetch_assoc();
    return isset($row['cnt']) ? (int)$row['cnt'] : 0;
}

function buildReportHtml(array $mitgliederData, array $spenderData, array $dshfData, int $orders): string
{
    $message = "<table border='1' cellpadding='6' cellspacing='0' style='border-collapse:collapse;'>";
    $message .= "<tr>";
    $message .= "<th>Daten des Vortages</th>";
    $message .= "<th>Anzahl</th>";
    $message .= "<th>Betrag</th>";
    $message .= "</tr>";

    $message .= "<tr>";
    $message .= "<td>Mitglieder</td>";
    $message .= "<td style='text-align:center;'>" . (int)$mitgliederData['count'] . "</td>";
    $message .= "<td style='text-align:center;'>&euro; " . number_format((float)$mitgliederData['sum'], 0, ',', '.') . "</td>";
    $message .= "</tr>";

    $message .= "<tr>";
    $message .= "<td>Spender</td>";
    $message .= "<td style='text-align:center;'>" . (int)$spenderData['count'] . "</td>";
    $message .= "<td style='text-align:center;'>&euro; " . number_format((float)$spenderData['sum'], 0, ',', '.') . "</td>";
    $message .= "</tr>";

    $message .= "<tr>";
    $message .= "<td>Spender DSHF</td>";
    $message .= "<td style='text-align:center;'>" . (int)$dshfData['count'] . "</td>";
    $message .= "<td style='text-align:center;'>&euro; " . number_format((float)$dshfData['sum'], 0, ',', '.') . "</td>";
    $message .= "</tr>";

    $message .= "<tr>";
    $message .= "<td>Bestellungen</td>";
    $message .= "<td style='text-align:center;'>" . (int)$orders . "</td>";
    $message .= "<td></td>";
    $message .= "</tr>";

    $message .= "</table>";

    $message .= "<br><br>";
    $message .= "<b>Mitglieder</b><br>";
    $message .= $mitgliederData['list'];
    $message .= "<br><b>Spender</b><br>";
    $message .= $spenderData['list'];
    $message .= "<br><b>Spender DSHF</b><br>";
    $message .= $dshfData['list'];
    $message .= "<br/><br/><br/><br/>/reporting/report.php";

    return $message;
}

function writeStats(mysqli $db, int $timestampNow, int $orders, int $members, int $donations): void
{
    $sql = "
    INSERT INTO stats (timestamp, orders, members, donations)
    VALUES (
        " . (int)$timestampNow . ",
        " . (int)$orders . ",
        " . (int)$members . ",
        " . (int)$donations . "
    )";

    if (!mysqli_query($db, $sql)) {
        echo "[FEHLER] Export konnte nicht dokumentiert werden: " . mysqli_error($db) . "\n";
        echo "[TIPP] Prüfe die Datenbankverbindung und das SQL-Statement.\n";
    } else {
        echo "[INFO] Stats erfolgreich geschrieben.\n";
    }
}

function writeLogbook(mysqli $db, string $subject, string $message): void
{
    $subjectEsc = mysqli_real_escape_string($db, $subject);
    $messageEsc = mysqli_real_escape_string($db, $message);

    $sql = "
    INSERT INTO logbook (job, message, full)
    VALUES ('report', '{$subjectEsc}', '{$messageEsc}')
    ";

    if (!mysqli_query($db, $sql)) {
        echo "[FEHLER] Logging fehlgeschlagen: " . mysqli_error($db) . "\n";
        echo "[TIPP] Prüfe die Datenbankverbindung und das SQL-Statement.\n";
    } else {
        echo "[INFO] Logbook erfolgreich geschrieben.\n";
    }
}

/* =========================================================
 * MAIL
 * ========================================================= */

function mail_att($subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug)
{
    echo "[FUNC mail_att {$debug}] Versand einer Mail gestartet...\n";
    echo "[FUNC mail_att] Betreff: {$subject}\n";

    if ($debug < 1 || $debug == 100) {
        //mail_mail('vestweber@herzstiftung.de', '', $subject, $message, $sender, $sender_email, $reply_email, [], 0, null);
        mail_mail('ouali@herzstiftung.de', '', $subject, $message, $sender, $sender_email, $reply_email, [], 0, null);
	    mail_mail('janssen@herzstiftung.de', '', $subject, $message, $sender, $sender_email, $reply_email, [], 0, null);
        mail_mail('Schmitt@herzstiftung.de', '', $subject, $message, $sender, $sender_email, $reply_email, [], 0, null);
        //mail_mail('schramm@objectix.de', 'dhs@objectix.de', $subject, $message, $sender, $sender_email, $reply_email, [], 0, null);
        mail_mail('merz@herzstiftung.de', '', $subject, $message, $sender, $sender_email, $reply_email, [], 0, null);
        mail_mail('thevis@herzstiftung.de', '', $subject, $message, $sender, $sender_email, $reply_email, [], 0, null);
    } else {
        echo "[FUNC mail_att] Debugmodus aktiv, Versand nur an schramm@objectix.de\n";
        mail_mail('schramm@objectix.de', '', $subject, $message, $sender, $sender_email, $reply_email, [], 0, null);
    }
}

/**
 * Alternative PHPMailer-Implementierung, derzeit ungenutzt
 */
function __mail_att($subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug)
{
    global $mail_user;
    global $mail_password;

    $mail = new PHPMailer(true);

    try {
        if (1 == 2) {
            $mail->Host = 'smtp.ionos.de';
            $mail->Username = 'info@dhs-frankfurt.de';
            $mail->Password = 'pyqde3-gYtzon-zohtig1';
            $mail->setFrom('info@dhs-frankfurt.de', 'OSS');
        } else {
            $mail->Host = 'wp1015006.mailout.server-he.de';
            $mail->Username = 'wp1015006-infodhs';
            $mail->Password = '2BQ%LJBmk#p=g!HuQ4Vp';
            $mail->setFrom('info@herzstiftung.de', 'Deutsche Herzstiftung e.V.');
        }

        $mail->isSMTP();
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;

        $mail->addReplyTo('info@herzstiftung.de', 'Deutsche Herzstiftung e.V.');

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        if ($debug < 1 || $debug == 100) {
            $mail->addAddress('schramm@objectix.de', 'MS');
            $mail->addAddress('vestweber@herzstiftung.de', 'Martin Vestweber');
            $mail->addAddress('Schmitt@herzstiftung.de', 'Benjamin Schmitt');
            $mail->addAddress('stroebel@herzstiftung.de', 'Nadine Stroebel');
            $mail->addAddress('thevis@herzstiftung.de', 'Larissa Thevis');
           //$mail->addBCC('dhs@objectix.de');
        } else {
            $mail->addAddress('schramm@objectix.de', 'DHS');
        }

        $mail->send();
        echo ".\n";
    } catch (Exception $e) {
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}\n";
    }
}
