<?php
/**
 * CLI-Script: Spender/Mitglieder-Export und E-Mail-Benachrichtigung
 *
 * Aufruf: php cron_spender.php [Modus] [Datum] [Debug]
 *   Modus : Spender | Mitglieder | SpenderDSHF
 *   Datum : YYYY-MM-DD  (Default: gestern)
 *   Debug : 1 = Testmodus (Mail nur an schramm@objectix.de)
 *
 * Beispiel: php cron_spender.php Spender 2024-06-01 1
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';

// ── Argumente ────────────────────────────────────────────────────────────────

if (empty($argv[1])) {
    die("Kein Modus angegeben!\nVerwendung: php cron_spender.php [Spender|Mitglieder|SpenderDSHF] [Datum] [Debug]\n");
}

$mode  = $argv[1];
$datum = !empty($argv[2])
    ? date('Y-m-d', strtotime($argv[2]))
    : date('Y-m-d', time() - 86400);
$debug = !empty($argv[3]) ? (int)$argv[3] : 0;

echo "Modus: $mode\n";
echo "Datum: $datum\n";
echo "Debug: $debug\n\n";

// ── Hilfsfunktionen ──────────────────────────────────────────────────────────

function quittungCommon(string $v): string {
    return match($v) {
        'no_receipt'          => 'keine',
        'receipt_end_of_year' => 'Jahresanfang',
        'receipt_now'         => 'sofort',
        default               => '-',
    };
}

function salutationDe(string $v): string {
    return match($v) {
        'Mr.'         => 'Herr',
        'Mrs.', 'Ms.' => 'Frau',
        default       => '',
    };
}

function rhythmusDe(string $v): string {
    return match($v) {
        '0' => 'Einmalig',
        '1' => 'Monatlich',
        '3' => 'Vierteljaehrlich',
        '6' => 'Halbjaehrlich',
        default => 'Jaehrlich',
    };
}

function fbType(string $v): string {
    return match($v) {
        '3'  => 'paypal',
        '8'  => 'sepa_direct_debit',
        '13' => 'stripe_credit_card',
        default => '?',
    };
}

function generateUuid(): string {
    if (is_readable('/proc/sys/kernel/random/uuid')) {
        return trim(file_get_contents('/proc/sys/kernel/random/uuid'));
    }
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

// ── Modus-Konfiguration ──────────────────────────────────────────────────────

$toHost          = 'objectix.de';
$extraRecipients = [];

switch ($mode) {
    case 'Spender':
        $lastIndicator = 'last_frb_row_spender';
        $mainRecipient = "spenden@$toHost";
        $crit          = 'direkte_spende';
        $fileEXT       = '_neue_spender.csv';
        break;
    case 'Mitglieder':
        $lastIndicator = 'last_frb_row_mitglieder';
        $mainRecipient = "mitglieder@$toHost";
        $crit          = 'mitgliedsregistrierung';
        $fileEXT       = '_neue_mitglieder.csv';
        break;
    case 'SpenderDSHF':
        $lastIndicator   = 'last_frb_row_spender_dshf';
        $mainRecipient   = "dshf_spender@$toHost";
        $extraRecipients = ["Deckenbach@$toHost"];
        $crit            = 'direkte_spende_dshf';
        $fileEXT         = '_neue_spender_dshf.csv';
        break;
    default:
        die("Unbekannter Modus: $mode\n");
}

// ── Export-Pfade ─────────────────────────────────────────────────────────────

$exportPath   = rtrim(env('EXPORT_PATH', '/data/app/vhosts/adapter/reporting/export'), '/') . '/';
$downloadBase = rtrim(env('EXPORT_DOWNLOAD_URL', 'http://app01-live/reporting/export'), '/') . '/';
$zipPassword  = env('EXPORT_ZIP_PASSWORD');
if ($zipPassword === '') {
    throw new RuntimeException('EXPORT_ZIP_PASSWORD fehlt in der .env.');
}

$uuid          = generateUuid();
$timestamp     = date('Ymd_Gis');
$filenameOnly  = "{$uuid}_{$timestamp}{$fileEXT}";
$filename      = $exportPath . $filenameOnly;
$downloadLink  = $downloadBase . $filenameOnly . '.zip';

$gestern = date('d.m.Y', strtotime($datum));
$today   = date('d.m.Y');

echo "Export-Datei : $filename\n";
echo "Download-Link: $downloadLink\n\n";

// ── CSV erstellen ────────────────────────────────────────────────────────────

$csvFile = fopen($filename, 'w');
if (!$csvFile) {
    die("Export-Verzeichnis nicht beschreibbar: $exportPath\n");
}

fputs($csvFile, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM

$header = [
    'salutation', 'first_name', 'last_name', 'title', 'company', 'country',
    'post_code', 'city', 'address', 'birthday', 'phone', 'email',
    'bank_iban', 'type(Payment)', 'Zuordnung', 'amount', 'rhythm',
    'Spendenbescheinigung', 'bank_account_owner', 'bank_bic', 'bank_country',
    'created_at', 'transaction_id', 'nachricht',
];
fputcsv($csvFile, $header, ';');

// ── DB-Abfrage ───────────────────────────────────────────────────────────────

$db = getDb();
$db->exec("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");

$stmt = $db->prepare("
    SELECT * FROM frbobject
    WHERE source_name = :crit
      AND `timestamp` = :datum
      AND bank_iban  != '121212'
    GROUP BY transaction_id
");
$stmt->execute([':crit' => $crit, ':datum' => $datum]);
$rows = $stmt->fetchAll();

$summe = 0.0;
$cnt   = 0;

foreach ($rows as $row) {
    $datenzeile = [
        salutationDe($row['salutation'] ?? ''),
        $row['first_name']       ?? '',
        $row['last_name']        ?? '',
        $row['title']            ?? '',
        $row['company_name']     ?? '',
        $row['country']          ?? '',
        "' " . ($row['post_code']  ?? ''),
        $row['city']             ?? '',
        trim(($row['address'] ?? '') . ' ' . ($row['hausnummer'] ?? '')),
        $row['birthday']         ?? '',
        "' " . ($row['phone']      ?? ''),
        $row['email']            ?? '',
        $row['bank_iban']        ?? '',
        fbType((string)($row['fb_type_id'] ?? '')),
        $row['mitglied']         ?? '',
        "' " . ($row['amount']     ?? ''),
        rhythmusDe((string)($row['rhythm'] ?? '')),
        quittungCommon($row['receipt_status'] ?? ''),
        $row['bank_account_owner'] ?? '',
        $row['bank_bic']           ?? '',
        $row['bank_country']       ?? '',
        $row['timestamp']          ?? '',
        $row['transaction_id']     ?? '',
        trim(($row['nachricht'] ?? '') . ' / ' . ($row['anmerkungen'] ?? '')),
    ];
    fputcsv($csvFile, $datenzeile, ';');
    echo "Verarbeite: " . ($row['transaction_id'] ?? '?') . "\n";
    $summe += (float)($row['amount'] ?? 0);
    $cnt++;
}
fclose($csvFile);

echo "\n$cnt Datensätze exportiert, Summe: $summe EUR\n\n";

// ── ZIP erzeugen (passwortgeschützt) ─────────────────────────────────────────

$zipTarget = $exportPath . $filenameOnly . '.zip';
system('zip -P ' . escapeshellarg($zipPassword) . ' ' . escapeshellarg($zipTarget) . ' ' . escapeshellarg($filename));

// ── Mail-Body ────────────────────────────────────────────────────────────────

$message = <<<EOT
<style>
  body { font-family: Arial, sans-serif; color: #333; }
  h2 { color: #C8001A; }
  table { border-collapse: collapse; width: 100%; margin-top: 10px; }
  td, th { padding: 8px 12px; border: 1px solid #ccc; }
  th { background: #f5f5f5; text-align: left; }
</style>

<h2>Neuer Datenexport &ndash; {$mode}</h2>
<p>Am <strong>{$today}</strong> wurden neue Daten f&uuml;r <strong>{$gestern}</strong> erstellt.</p>

<table>
  <tr><th>Export-Datum</th><td>{$gestern}</td></tr>
  <tr><th>Anzahl Datens&auml;tze</th><td>{$cnt}</td></tr>
  <tr><th>Summe EUR</th><td>{$summe}</td></tr>
</table>

<p style="margin-top:20px;">Die Daten k&ouml;nnen hier heruntergeladen werden:</p>
<p>
  <a href="{$downloadLink}"
     style="background:#C8001A;color:#fff;padding:10px 20px;text-decoration:none;border-radius:4px;display:inline-block;">
    Download starten
  </a>
</p>

<hr style="margin-top:30px;border:none;border-top:1px solid #eee;">
<p style="font-size:0.85em;color:#999;">
  Diese E-Mail wurde automatisch durch cron_spender.php (DHS-Admin-Backend) generiert.
</p>
EOT;

// ── Statistik aktualisieren ───────────────────────────────────────────────────

$chk = $db->prepare("SELECT timestamp FROM statistik WHERE timestamp = :ts");
$chk->execute([':ts' => $datum]);
if (!$chk->fetch()) {
    $db->prepare("INSERT INTO statistik (timestamp, mitglieder, mitglieder_amount, spender, spender_amount)
                  VALUES (:ts, 0, 0, 0, 0)")
       ->execute([':ts' => $datum]);
}

switch ($mode) {
    case 'Mitglieder':
        $db->prepare("UPDATE statistik SET mitglieder = :cnt, mitglieder_amount = :sum WHERE timestamp = :ts")
           ->execute([':cnt' => $cnt, ':sum' => $summe, ':ts' => $datum]);
        $db->prepare("INSERT INTO logbook (job, message, full) VALUES ('mitglieder', 'Mitgliedsdaten', :msg)")
           ->execute([':msg' => $message]);
        break;
    case 'Spender':
        $db->prepare("UPDATE statistik SET spender = :cnt, spender_amount = :sum WHERE timestamp = :ts")
           ->execute([':cnt' => $cnt, ':sum' => $summe, ':ts' => $datum]);
        $db->prepare("INSERT INTO logbook (job, message, full) VALUES ('spender', 'Spenderdaten', :msg)")
           ->execute([':msg' => $message]);
        break;
    case 'SpenderDSHF':
        $db->prepare("UPDATE statistik SET spender_dshf = :cnt, spender_dshf_amount = :sum WHERE timestamp = :ts")
           ->execute([':cnt' => $cnt, ':sum' => $summe, ':ts' => $datum]);
        $db->prepare("INSERT INTO logbook (job, message, full) VALUES ('spender_dshf', 'Spenderdaten', :msg)")
           ->execute([':msg' => $message]);
        break;
}

// ── Properties aktualisieren ─────────────────────────────────────────────────

$db->prepare("INSERT IGNORE INTO properties (keyx, valuex) VALUES (:key, 0)")
   ->execute([':key' => $lastIndicator]);

// ── Mails versenden ───────────────────────────────────────────────────────────

$recipients = $debug
    ? ['schramm@objectix.de']
    : array_merge([$mainRecipient, 'dhs@objectix.de'], $extraRecipients);

$subject = "{$mode}-Daten";
$mailer  = new SmtpMailer();

echo "Versende E-Mails...\n";
foreach ($recipients as $recipient) {
    $ok = $mailer->send($recipient, $subject, $message);
    echo ($ok ? '[OK]  ' : '[FAIL]') . " $recipient\n";
    if (!$ok) {
        foreach ($mailer->getErrors() as $err) {
            echo "      Fehler: $err\n";
        }
    }
}

echo "\nFertig.\n";
