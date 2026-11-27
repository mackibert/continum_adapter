<?php
declare(strict_types=1);

// Aufruf z. B.:
// php spender.php Spender 2024-06-01 1
// php spender.php Mitglieder 2026-03-31 1

include '/data/app/paths.php';
include $project_root . 'helper/connect_ohne_nav.php';

// require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');

if (empty($argv[1])) {
    die("No mode given!\n");
}
$mode = trim((string)$argv[1]);

if (!empty($argv[2])) {
    $datum = date("Y-m-d", strtotime((string)$argv[2]));
} else {
    $datum = date("Y-m-d", time() - 86400);
}

$debug = !empty($argv[3]) ? (int)$argv[3] : 0;

//$datum=date("2026-04-19");
$debug=0;

echo "Modus: {$mode}\n";
echo "Datum: {$datum}\n";
echo "Debug: {$debug}\n";

/* =========================================================
 * HELFER
 * ========================================================= */

function quittungCommon(?string $origin): string
{
    return match ($origin) {
        'no_receipt' => 'keine',
        'receipt_end_of_year' => 'Jahresanfang',
        'receipt_now' => 'sofort',
        default => '-',
    };
}

function salutation(?string $origin): string
{
    return match ($origin) {
        'Mr.' => 'Herr',
        'Mrs.', 'Ms.' => 'Frau',
        default => '',
    };
}

function rhythmus($origin): string
{
    return match ((string)$origin) {
        '0' => 'Einmalig',
        '1' => 'Monatlich',
        '3' => 'Vierteljaehrlich',
        '6' => 'Halbjaehrlich',
        default => 'Jaehrlich',
    };
}

function fb_type($origin): string
{
    return match ((string)$origin) {
        '3'  => 'paypal',
        '8'  => 'sepa_direct_debit',
        '13' => 'stripe_credit_card',
        default => '?',
    };
}

function csvSafe(?string $value): string
{
    return trim((string)$value);
}

function asFloat($value): float
{
    $value = trim((string)$value);
    if ($value === '') {
        return 0.0;
    }

    $value = str_replace(["\u{00A0}", ' '], '', $value);
    $value = str_replace(',', '.', $value);

    return is_numeric($value) ? (float)$value : 0.0;
}

function calculateAnnualizedAmount($amount, $rhythm): float
{
    $amount = is_numeric($amount) ? (float)$amount : 0.0;
    $rhythm = (int)$rhythm;

    // wie im anderen Report-Skript:
    // 0 => einmalig => intern als 12 behandeln, damit amount * (12/12) = amount
    if ($rhythm === 0) {
        $rhythm = 12;
    }

    if ($amount > 0 && $rhythm > 0) {
        return $amount * (12 / $rhythm);
    }

    return 0.0;
}

/* =========================================================
 * KONFIGURATION
 * ========================================================= */

$logLines = [];

$toHost = $debug ? "objectix.de" : "herzstiftung.de";
$spendenmailCc = null;

switch ($mode) {
    case "Spender":
        $lastIndicator = "last_frb_row_spender";
        $spendenmail   = "spenden@{$toHost}";
        $crit          = "%live_Spendenformular%";
        $fileEXT       = '_neue_spender.csv';
        $annualizeForStats = false;
        break;

    case "Mitglieder":
        $lastIndicator = "last_frb_row_mitglieder";
        $spendenmail   = "mitglieder@{$toHost}";
        $crit          = "%live_Mitgliedsformular%";
        $fileEXT       = '_neue_mitglieder.csv';
        $annualizeForStats = true;
        break;

    case "SpenderDSHF":
        $lastIndicator = "last_frb_row_spender_dshf";
        $spendenmail   = "dshf_spender@{$toHost}";
        $spendenmailCc = "Deckenbach@{$toHost}";
        $crit          = "direkte_spende_dshf";
        $fileEXT       = '_neue_spender_dshf.csv';
        $annualizeForStats = false;
        break;

    default:
        die("Unknown mode: {$mode}\n");
}

/* =========================================================
 * ZEITEN / DATEIEN
 * ========================================================= */

$now       = time();
$yesterday = date("Y-m-d", strtotime($datum));
$gestern   = date("d.m.Y", strtotime($datum));
$today     = date("d.m.Y", $now);

$export_path  = "/data/app/vhosts/adapter/reporting/export/";
$newToken     = trim((string)file_get_contents('/proc/sys/kernel/random/uuid'));
$fileTs       = date("Ymd_Gis");
$onlyFilename = "{$newToken}_{$fileTs}{$fileEXT}";
$filename     = $export_path . $onlyFilename;
$zipFilename  = "{$filename}.zip";
$downloadLink = "https://adapter-neu.herzstiftung.de/reporting/export/" . basename($zipFilename);

$logLines[] = "Export-Datei: {$filename}";
$logLines[] = "Download-Link: {$downloadLink}";

$csvFile = fopen($filename, 'w');
if ($csvFile === false) {
    die("CSV-Datei konnte nicht erstellt werden: {$filename}\n");
}

fputs($csvFile, chr(0xEF) . chr(0xBB) . chr(0xBF));

$header = [
    "salutation",
    "first_name",
    "last_name",
    "title",
    "company",
    "country",
    "post_code",
    "city",
    "address",
    "birthday",
    "phone",
    "email",
    "bank_iban",
    "type(Payment)",
    "Zuordnung",
    "amount",
    "amount_calculated",
    "rhythm",
    "Spendenbescheinigung",
    "bank_account_owner",
    "bank_bic",
    "bank_country",
    "created_at",
    "transaction_id",
    "nachricht"
];

// fputcsv-Warning behoben: escape explizit angeben
fputcsv($csvFile, $header, ";", '"', "\\");

/* =========================================================
 * OPTIONALER DEBUG-REPORT FÜR DUBLETTEN
 * ========================================================= */

if ($debug) {
    echo "\n--- ROHDATEN ZUM DEBUG ---\n";

    $rawSql = "
        SELECT id, transaction_id, amount, rhythm, `timestamp`, email, bank_iban
        FROM frbobject
        WHERE source_name like ?
          AND `timestamp` >= ?
          AND `timestamp` < DATE_ADD(?, INTERVAL 1 DAY)
          AND bank_iban != '121212'
        ORDER BY transaction_id, id
    ";
	echo $rawSql;

    $rawStmt = $dbAdapter->prepare($rawSql);
    if ($rawStmt) {
        $rawStmt->bind_param("sss", $crit, $yesterday, $yesterday);
        $rawStmt->execute();
        $rawResult = $rawStmt->get_result();

        $byTid = [];
        while ($r = $rawResult->fetch_assoc()) {
            $tid = (string)$r['transaction_id'];
            $byTid[$tid][] = $r;
        }

        foreach ($byTid as $tid => $rows) {
            if (count($rows) > 1) {
                echo "DUBLETTE transaction_id={$tid}\n";
                foreach ($rows as $r) {
                    echo "  id={$r['id']} amount={$r['amount']} rhythm={$r['rhythm']} timestamp={$r['timestamp']} iban={$r['bank_iban']} email={$r['email']}\n";
                }
            }
        }

        $rawResult->free();
        $rawStmt->close();
    }
}

/* =========================================================
 * HAUPTABFRAGE
 * Sauber: pro transaction_id genau eine definierte Zeile
 * ========================================================= */

$sql = "
    SELECT o.*
    FROM frbobject o
    INNER JOIN (
        SELECT transaction_id, MAX(id) AS max_id
        FROM frbobject
        WHERE source_name like ?
          AND `timestamp` >= ?
          AND `timestamp` < DATE_ADD(?, INTERVAL 1 DAY)
          AND bank_iban != '121212'
        GROUP BY transaction_id
    ) t ON t.max_id = o.id
    ORDER BY o.id
";

$stmt = $dbAdapter->prepare($sql);
if (!$stmt) {
    fclose($csvFile);
    die("Prepare fehlgeschlagen: " . $dbAdapter->error . "\n");
}

$stmt->bind_param("sss", $crit, $yesterday, $yesterday);

if (!$stmt->execute()) {
    fclose($csvFile);
    die("Execute fehlgeschlagen: " . $stmt->error . "\n");
}

$result = $stmt->get_result();
if ($result === false) {
    fclose($csvFile);
    die("get_result fehlgeschlagen: " . $stmt->error . "\n");
}

/* =========================================================
 * VERARBEITUNG
 * ========================================================= */

$summe = 0.0;
$cnt   = 0;

echo "\n--- VERARBEITETE ZEILEN ---\n";

while ($row = $result->fetch_assoc()) {
    $rawAmount    = asFloat($row['amount'] ?? 0);
    $annualAmount = calculateAnnualizedAmount($rawAmount, $row['rhythm'] ?? 0);
    $usedAmount   = $annualizeForStats ? $annualAmount : $rawAmount;

    $datenzeile = [
        salutation($row['salutation'] ?? null),
        csvSafe($row['first_name'] ?? ''),
        csvSafe($row['last_name'] ?? ''),
        csvSafe($row['title'] ?? ''),
        csvSafe($row['company_name'] ?? ''),
        csvSafe($row['country'] ?? ''),
        "' " . csvSafe($row['post_code'] ?? ''),
        csvSafe($row['city'] ?? ''),
        trim(csvSafe($row['address'] ?? '') . " " . csvSafe($row['hausnummer'] ?? '')),
        csvSafe($row['birthday'] ?? ''),
        "' " . csvSafe($row['phone'] ?? ''),
        csvSafe($row['email'] ?? ''),
        csvSafe($row['bank_iban'] ?? ''),
        fb_type($row['fb_type_id'] ?? null),
        csvSafe($row['mitglied'] == "Kinderherzstiftung" ? 'Mitglied KH' : 'Mitglied HS'),
        "' " . csvSafe((string)($row['amount'] ?? '0')),
        number_format($usedAmount, 2, '.', ''),
        rhythmus($row['rhythm'] ?? ''),
        quittungCommon($row['receipt_status'] ?? null),
        csvSafe($row['bank_account_owner'] ?? ''),
        csvSafe($row['bank_bic'] ?? ''),
        csvSafe($row['bank_country'] ?? ''),
        csvSafe($row['timestamp'] ?? ''),
        csvSafe($row['transaction_id'] ?? ''),
        trim(csvSafe($row['nachricht'] ?? '') . " / " . csvSafe($row['anmerkungen'] ?? ''))
    ];

    fputcsv($csvFile, $datenzeile, ";", '"', "\\");

    $cnt++;
    $summe += $usedAmount;

    echo sprintf(
        "[%02d] transaction_id=%s | id=%s | raw=%.2f | rhythm=%s | annual=%.2f | used=%.2f | teilsumme=%.2f\n",
        $cnt,
        (string)($row['transaction_id'] ?? ''),
        (string)($row['id'] ?? ''),
        $rawAmount,
        (string)($row['rhythm'] ?? ''),
        $annualAmount,
        $usedAmount,
        $summe
    );
}

$result->free();
$stmt->close();
fclose($csvFile);

$summe = round($summe, 2);

/* =========================================================
 * ZIP
 * ========================================================= */

$zipCmd = sprintf(
    'zip -j -P %s %s %s',
    escapeshellarg('ep9sV5vm3'),
    escapeshellarg($zipFilename),
    escapeshellarg($filename)
);

exec($zipCmd, $zipOutput, $zipReturnCode);

if ($zipReturnCode !== 0) {
    $logLines[] = "ZIP-Erstellung fehlgeschlagen. Return-Code: {$zipReturnCode}";
} else {
    $logLines[] = "ZIP-Datei erstellt: {$zipFilename}";
}

/* =========================================================
 * MAILTEXT
 * ========================================================= */

$summeFormatted = number_format($summe, 2, ',', '.');
$sumModeText = $annualizeForStats ? 'annualisiert' : 'roh';

$message = <<<EOT
<style>
  body { font-family: Arial, sans-serif; color: #333; }
  h2 { color: #006699; }
  table { border-collapse: collapse; width: 100%; margin-top: 10px; }
  td, th { padding: 8px 12px; border: 1px solid #ccc; text-align: left; }
</style>

<h2>Neuer Datenexport - {$mode}</h2>
<p>Am <strong>{$today}</strong> wurden neue Daten erstellt.</p>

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
    <th>Summe EUR ({$sumModeText})</th>
    <td>{$summeFormatted}</td>
  </tr>
</table>

<p>Die Daten k&ouml;nnen hier heruntergeladen werden:</p>
<p><a href="{$downloadLink}" style="background:#006699;color:#fff;padding:10px 15px;text-decoration:none;border-radius:4px;">Download starten</a></p>

<hr style="margin-top:30px;">
<p style="font-size:0.9em;color:#888;">
Diese E-Mail wurde automatisch durch _/topics/spenderMitglieder/spender.php generiert.
</p>
EOT;

/* =========================================================
 * STATISTIK
 * ========================================================= */

$check = $dbAdapter->prepare("SELECT `timestamp` FROM statistik WHERE `timestamp` = ?");
if (!$check) {
    die("Prepare statistik-check fehlgeschlagen: " . $dbAdapter->error . "\n");
}
$check->bind_param("s", $yesterday);
$check->execute();
$checkResult = $check->get_result();

if ($checkResult && $checkResult->num_rows < 1) {
    $insertStat = $dbAdapter->prepare("
        INSERT INTO statistik (`timestamp`, mitglieder, mitglieder_amount, spender, spender_amount)
        VALUES (?, 0, 0, 0, 0)
    ");
    if (!$insertStat) {
        die("Prepare statistik-insert fehlgeschlagen: " . $dbAdapter->error . "\n");
    }
    $insertStat->bind_param("s", $yesterday);
    $insertStat->execute();
    $insertStat->close();
}

if ($checkResult) {
    $checkResult->free();
}
$check->close();

switch ($mode) {
    case "Mitglieder":
        $upd = $dbAdapter->prepare("
            UPDATE statistik
            SET mitglieder = ?, mitglieder_amount = ?
            WHERE `timestamp` = ?
        ");
        if (!$upd) {
            die("Prepare statistik-update fehlgeschlagen: " . $dbAdapter->error . "\n");
        }
        $upd->bind_param("ids", $cnt, $summe, $yesterday);
        $upd->execute();
        $upd->close();

        $logStmt = $dbAdapter->prepare("
            INSERT INTO logbook (job, message, full)
            VALUES ('mitglieder', 'Mitgliedsdaten', ?)
        ");
        if ($logStmt) {
            $logStmt->bind_param("s", $message);
            $logStmt->execute();
            $logStmt->close();
        }
        break;

    case "Spender":
        $upd = $dbAdapter->prepare("
            UPDATE statistik
            SET spender = ?, spender_amount = ?
            WHERE `timestamp` = ?
        ");
        if (!$upd) {
            die("Prepare statistik-update fehlgeschlagen: " . $dbAdapter->error . "\n");
        }
        $upd->bind_param("ids", $cnt, $summe, $yesterday);
        $upd->execute();
        $upd->close();

        $logStmt = $dbAdapter->prepare("
            INSERT INTO logbook (job, message, full)
            VALUES ('spender', 'Spenderdaten', ?)
        ");
        if ($logStmt) {
            $logStmt->bind_param("s", $message);
            $logStmt->execute();
            $logStmt->close();
        }
        break;

    case "SpenderDSHF":
        $upd = $dbAdapter->prepare("
            UPDATE statistik
            SET spender_dshf = ?, spender_dshf_amount = ?
            WHERE `timestamp` = ?
        ");
        if (!$upd) {
            die("Prepare statistik-update fehlgeschlagen: " . $dbAdapter->error . "\n");
        }
        $upd->bind_param("ids", $cnt, $summe, $yesterday);
        $upd->execute();
        $upd->close();

        $logStmt = $dbAdapter->prepare("
            INSERT INTO logbook (job, message, full)
            VALUES ('spender_dshf', 'Spenderdaten', ?)
        ");
        if ($logStmt) {
            $logStmt->bind_param("s", $message);
            $logStmt->execute();
            $logStmt->close();
        }
        break;
}

/* =========================================================
 * PROPERTIES
 * ========================================================= */

$propValue = '0';

$propUpdate = $dbAdapter->prepare("
    UPDATE properties
    SET valuex = ?
    WHERE keyx = ?
");
if ($propUpdate) {
    $propUpdate->bind_param("ss", $propValue, $lastIndicator);
    $propUpdate->execute();

    if ($propUpdate->affected_rows === 0) {
        $propInsert = $dbAdapter->prepare("
            INSERT INTO properties (keyx, valuex)
            VALUES (?, ?)
        ");
        if ($propInsert) {
            $propInsert->bind_param("ss", $lastIndicator, $propValue);
            $propInsert->execute();
            $propInsert->close();
        }
    }
    $propUpdate->close();
}

/* =========================================================
 * MAILS
 * ========================================================= */

$recipients = ["schramm@objectix.de"];

if ($debug === 0) {
    $recipients = [
//        $spendenmail,
        "schramm@objectix.de",
        "merz@herzstiftung.de"
        //"thevis@herzstiftung.de"
    ];

    if (!empty($spendenmailCc)) {
        $recipients[] = $spendenmailCc;
    }
}

$recipients = array_values(array_unique(array_filter($recipients)));

$subject = "{$mode}-Daten";
foreach ($recipients as $recipient) {
    echo "Sende Mail an {$recipient}\n";
    mailTo($recipient, $subject, $message);
}

/* =========================================================
 * ENDE
 * ========================================================= */

mysqli_close($dbAdapter);

echo "\n--- ABSCHLUSS ---\n";
echo "Anzahl: {$cnt}\n";
echo "Summenmodus: " . ($annualizeForStats ? "annualisiert" : "roh") . "\n";
echo "Summe: {$summeFormatted}\n";
echo implode("\n", $logLines) . "\n";
?>
