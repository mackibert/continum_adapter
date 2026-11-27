<?php
// Basis-Includes
//
// call from command line like: php spender.php Spender 2024-06-01 1
// oder mit Dashboard-Dry-Run:  php spender.php Spender --debug=1

require_once __DIR__ . '/../env_loader.php';
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';

//require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

if (empty($argv[1])) {
    die("No mode given!\n");
}
$mode = $argv[1];

// Prüfen, ob Datum übergeben wurde
if (!empty($argv[2]) && !str_starts_with($argv[2], '--')) {
    $datum = date("Y-m-d", strtotime($argv[2]));
} else {
    // Standard: gestern
    $datum = date("Y-m-d", time() - 86400);
}

// Debug: 0 = Produktion, 1 = Dry-Run (Mail nur an DEBUG_MAIL)
// Priorität: --debug=1 CLI-Arg > $argv[3] (Legacy) > DHS_DEBUG=1 Env-Var > APP_DEBUG=1 in .env
$debug = dhsDebug();
$debug = 1;
if ($debug === 0 && !empty($argv[3]) && !str_starts_with((string)$argv[3], '--')) {
    $debug = (int)$argv[3]; // Rückwärtskompatibilität: php spender.php Spender date 1
}
//$debug = 1;

/*
if (isset($argv)) {
    foreach ($argv as $arg) {
        if (preg_match('/--start-date=(.*)/', $arg, $matches)) {
            $start = $matches[1];
        }
        if (preg_match('/--mode=(.*)/', $arg, $matches)) {
            $end = $matches[1];
        } else {
            $end = date("Y-m-d", strtotime($start) + (60 * 60 * 24)); //    + 1 Tag
        }
        if (preg_match('/--debug=(.*)/', $arg, $matches)) {
            $debug = (int)$matches[1];
        }
    }
}
*/

// Ausgabe zur Kontrolle
echo "Modus: $mode\n";
echo "Datum: $datum\n";
echo "Debug: $debug\n";



// Hilfsfunktionen
function quittungCommon($origin)
{
    switch ($origin) {
        case "no_receipt": return "keine";
        case "receipt_end_of_year": return "Jahresanfang";
        case "receipt_now": return "sofort";
        default: return "-";
    }
}

function salutation($origin)
{
    switch ($origin) {
        case "Mr.": return "Herr";
        case "Mrs.":
        case "Ms.": return "Frau";
        default: return "";
    }
}

function rhythmus($origin)
{
    switch ($origin) {
        case "0": return "Einmalig";
        case "1": return "Monatlich";
        case "3": return "Vierteljaehrlich";
        case "6": return "Halbjaehrlich";
        default: return "Jaehrlich";
    }
}

function fb_type($origin)
{
    switch ($origin) {
        case "3": return "paypal";
        case "8": return "sepa_direct_debit";
        case "13": return "stripe_credit_card";
        default: return "?";
    }
}

// Logging
$logLines = [];

// Empfänger bestimmen
$toHost = $debug ? "objectix.de" : "herzstiftung.de";

// Konfiguration je nach Modus
switch ($mode) {
    case "Spender":
        $lastIndicator = "last_frb_row_spender";
        $spendenmail = "spenden@$toHost";
        $crit = "direkte_spende";
        $fileEXT = '_neue_spender.csv';
        break;
    case "Mitglieder":
        $lastIndicator = "last_frb_row_mitglieder";
        $spendenmail = "mitglieder@$toHost";
        $crit = "mitgliedsregistrierung";
        $fileEXT = '_neue_mitglieder.csv';
        break;
    case "SpenderDSHF":
        $lastIndicator = "last_frb_row_spender_dshf";
        $spendenmail = "dshf_spender@$toHost";
        $spendenmailCc = "Deckenbach@$toHost";
        $crit = "direkte_spende_dshf";
        $fileEXT = '_neue_spender_dshf.csv';
        break;
    default:
        die("Unknown mode: $mode");
}

// Zeitangaben
$now = time();
if ($datum != null) {
    $yesterday = date("Y-m-d", strtotime($datum));
    $gestern = date("d.m.Y", strtotime($datum));
} else {
    $yesterday = date("Y-m-d", $now - 86400);
    $gestern = date("d.m.Y", $now - 86400);
}
$today = date("d.m.Y", $now);

// Datei- und Downloadpfade
$export_path = "/data/app/vhosts/adapter/reporting/export/";
$newToken = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$timestamp = date("Ymd_Gis");
$onlyFilename = "{$newToken}_{$timestamp}{$fileEXT}";
$filename = $export_path . $onlyFilename;
$downloadLink = "https://adapter-neu.herzstiftung.de/reporting/export/{$onlyFilename}.zip";

// Log
$logLines[] = "\r\nExport-Datei: $filename";
$logLines[] = "\r\nDownload-Link: $downloadLink";

// CSV vorbereiten
$csvFile = fopen($filename, 'w');
fputs($csvFile, chr(0xEF) . chr(0xBB) . chr(0xBF));
$header = [
    "salutation", "first_name", "last_name", "title", "company", "country",
    "post_code", "city", "address", "birthday", "phone", "email",
    "bank_iban", "type(Payment)", "Zuordnung", "amount", "rhythm",
    "Spendenbescheinigung", "bank_account_owner", "bank_bic", "bank_country",
    "created_at", "transaction_id", "nachricht"
];
fputcsv($csvFile, $header, ";");

// Query vorbereiten und ausführen
/*$sql = "
    SELECT o.*
    FROM frbobject o
    JOIN (
        SELECT transaction_id, MAX(id) AS max_id
        FROM frbobject
        WHERE source_name = ?
          AND `timestamp` = ?
          AND bank_iban != '121212'
        GROUP BY transaction_id
    ) t ON t.max_id = o.id
";

$stmt = $dbAdapter->prepare($sql);
$stmt->bind_param("ss", $crit, $yesterday);
$stmt->execute();
$result = $stmt->get_result();
*/
$dbAdapter->query("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");

$stmt = $dbAdapter->prepare("
    SELECT * FROM frbobject
    WHERE source_name = ?
      AND timestamp = ?
      AND bank_iban != '121212'
    GROUP BY transaction_id
");
$stmt->bind_param("ss", $crit, $yesterday);
$stmt->execute();
$result = $stmt->get_result();


$summe = 0;
$cnt = 0;

// Zeilen verarbeiten
while ($row = $result->fetch_assoc()) {
    // Betrag auf Jahresbasis hochrechnen wie in report.php
    $amount = is_numeric($row['amount']) ? (float)$row['amount'] : 0.0;
    $rhythm = isset($row['rhythm']) ? (int)$row['rhythm'] : 0;
    if ($rhythm === 0) {
        $rhythm = 12;
    }
    $betrag = ($amount > 0 && $rhythm > 0) ? $amount * (12 / $rhythm) : 0.0;

    $datenzeile = [
        salutation($row['salutation']),
        $row['first_name'],
        $row['last_name'],
        $row['title'],
        $row['company_name'],
        $row['country'],
        "' " . $row['post_code'],
        $row['city'],
        trim($row['address'] . " " . $row['hausnummer']),
        $row['birthday'],
        "' " . $row['phone'],
        $row['email'],
        $row['bank_iban'],
        fb_type($row['fb_type_id']),
        $row['mitglied'],
        "' " . $betrag,
        rhythmus($row['rhythm']),
        quittungCommon($row['receipt_status']),
        $row['bank_account_owner'],
        $row['bank_bic'],
        $row['bank_country'],
        $row['timestamp'],
        $row['transaction_id'],
        trim($row['nachricht'] . " / " . $row['anmerkungen'])
    ];
    fputcsv($csvFile, $datenzeile, ";");
    echo "Verarbeite: " . var_dump($datenzeile) . "\n";
    $summe += $betrag;
    $cnt++;
}
fclose($csvFile);

// ZIP-Datei erzeugen
$zipCommand = "zip -P ep9sV5vm3 /data/app/vhosts/adapter/reporting/export/{$onlyFilename}.zip {$filename}";
system($zipCommand);

// Professioneller Mailtext
$message = <<<EOT
<style>
  body { font-family: Arial, sans-serif; color: #333; }
  h2 { color: #006699; }
  table { border-collapse: collapse; width: 100%; margin-top: 10px; }
  td, th { padding: 8px 12px; border: 1px solid #ccc; }
</style>

<h2>Neuer Datenexport - {$mode}</h2>
<p>am <strong>{$today}</strong> wurden neue Daten erstellt.</p>

<table>
  <tr>
    <th>Export-Datum</th>
    <td>{$gestern}</td>
  </tr>
  <tr>
    <th>Anzahl Datens&auml;tze</th>
    <td>{$cnt}</td>
  </tr>
  <tr>
    <th>Summe EUR</th>
    <td>{$summe}</td>
  </tr>
</table>

<p>Die Daten k&ouml;nnen hier heruntergeladen werden:</p>
<p><a href="{$downloadLink}" style="background:#006699;color:#fff;padding:10px 15px;text-decoration:none;border-radius:4px;">Download starten</a></p>

<hr style="margin-top:30px;">
<p style="font-size:0.9em;color:#888;">
Diese E-Mail wurde automatisch durch _/topics/spenderMitglieder/spender.php generiert.
</p>
EOT;

// Statistik aktualisieren
$check = $dbAdapter->prepare("SELECT timestamp FROM statistik WHERE timestamp = ?");
$check->bind_param("s", $yesterday);
$check->execute();
$checkResult = $check->get_result();
if ($checkResult->num_rows < 1) {
    $dbAdapter->query("INSERT INTO statistik (timestamp, mitglieder, mitglieder_amount, spender, spender_amount) VALUES ('$yesterday',0,0,0,0)");
}

switch ($mode) {
    case "Mitglieder":
        $dbAdapter->query("UPDATE statistik SET mitglieder={$cnt}, mitglieder_amount={$summe} WHERE timestamp='$yesterday'");
        $dbAdapter->query("INSERT INTO logbook (job, message, full) VALUES ('mitglieder','Mitgliedsdaten','$message')");
        break;
    case "Spender":
        $dbAdapter->query("UPDATE statistik SET spender={$cnt}, spender_amount={$summe} WHERE timestamp='$yesterday'");
        $dbAdapter->query("INSERT INTO logbook (job, message, full) VALUES ('spender','Spenderdaten','$message')");
        break;
    case "SpenderDSHF":
        $dbAdapter->query("UPDATE statistik SET spender_dshf={$cnt}, spender_dshf_amount={$summe} WHERE timestamp='$yesterday'");
        $dbAdapter->query("INSERT INTO logbook (job, message, full) VALUES ('spender_dshf','Spenderdaten','$message')");
        break;
}

// Properties aktualisieren
$dbAdapter->query("INSERT INTO properties (keyx, valuex) VALUES ('{$lastIndicator}', 0)");

// Mails versenden

$recipients[] = "schramm@objectix.de";
if ($debug == 0) {
    $recipients = [$spendenmail, "schramm@objectix.de", "merz@herzstiftung.de","thevis@herzstiftung.de"];
    if (isset($spendenmailCc)) {
        $recipients[] = $spendenmailCc;
    }
}   

$subject = "{$mode}-Daten";
foreach ($recipients as $recipient) {
    //echo("mail_mail called with: subject=$subject, sender=$sender, sender_email=$sender_email, reply_email=$reply_email");
    //mail_mail($recipient, '', $subject, $message, $sender, $sender_email, $reply_email, [], $debug = 0, $sendername = null);
       

    mailTo($recipient, $subject, $message);
}

// DB schließen
mysqli_close($dbAdapter);

// Log ausgeben
echo implode("\n", $logLines);
?>
