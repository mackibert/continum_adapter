<?php
/**
 * Export "ordernumber" (privat) und "ordernumbers_for_companies" (Firmen)
 * CSV inkl. UTF-8 BOM, ZIP, Logging und Mailversand.
 *
 * Aufruf:
 *   php ordernumber.php ordernumber
 *   php ordernumber.php ordernumbers_for_companies
 */

ini_set('display_errors', '1');
error_reporting(E_ALL);

// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/connect_ohne_nav.php';

//include '/home/paths.php';
//global $project_root;
include $project_root . 'helper/connect_adapter.php'; // erwartet $dbAdapter (mysqli)
$debug = 0; // 1 = DEBUG (nur ausgeben), 0 = PROD (Mails versenden)

use PHPMailer\PHPMailer\PHPMailer;

if (PHP_SAPI !== 'cli') {
    header("Location: https://www.herzstiftung.de");
    exit();
}

/* ===== Kontext bestimmen (robust) ===== */
$contextInput = isset($argv[1]) ? strtolower(trim($argv[1])) : '';
if ($contextInput === '') {
    fwrite(STDERR, "Missing context. Use 'ordernumber' or 'ordernumbers_for_companies'.\n");
    exit(1);
}
$ctxCompanies = in_array($contextInput, [
    'ordernumbers_for_companies',
    'ordernumber_for_companies',
    'companies'
], true);
$ctxPrivate = in_array($contextInput, [
    'ordernumber',
    'ordernumbers',
    'private'
], true);
if (!$ctxCompanies && !$ctxPrivate) {
    fwrite(STDERR, "Unknown context '{$contextInput}'.\n");
    exit(1);
}

echo "[INFO] Skript gestartet.\n";
echo "[INFO] Kontext erkannt: {$contextInput}\n";
echo "[INFO] Export-Modus: " . ($ctxCompanies ? "Firmen" : "Privat") . "\n";

/* ===== Meta / Ausgabe ===== */
$mailtext = "";
$heute    = date("Ymd_Gis");

$mailtext .= "==========================================<br>";
$mailtext .= $ctxCompanies ? "Ordernummern-(Firmen)-Export<br>" : "Ordernummern-Export<br>";
$mailtext .= "------------------------------------------<br>";
$mailtext .= "Bis die Bestellnummern auch in Navision &uuml;bernommen werden, erhalten<br>";
$mailtext .= "Sie jeden Morgen eine komplette Liste mit den Bestellnummer-Zuordnungen.<br>\n";
$mailtext .= "Bei Fragen bitte einfach melden (schramm@objectix.de).<br>";

$path     = "/data/app/vhosts/adapter";
$filename = "/reporting/export/" . ($ctxCompanies ? "ordernumbers_for_companies" : "ordernumber") . "_" . $heute . ".csv";
echo "[INFO] Exportdatum: {$heute}\n";
echo "[INFO] CSV-Dateiname: {$filename}\n";

/* ===== CSV vorbereiten ===== */
if (!is_dir(dirname($path . $filename))) {
    @mkdir(dirname($path . $filename), 0775, true);
}
$csvFile  = fopen($path . $filename, 'w');
if (!$csvFile) {
    fwrite(STDERR, "Cannot open CSV for writing: {$path}{$filename}\n");
    exit(1);
}
fputs($csvFile, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM
echo "[INFO] CSV-Datei geöffnet und BOM geschrieben.\n";

$headerCommon = ["Bestellnummer", "Zeitpunkt(UTC)", "Email", "Titel", "Anrede", "Vorname", "Nachname",
                 "Strasse", "PLZ", "Ort", "Strasse_alt", "PLZ_alt", "Ort_alt",
                 "Bezahlmethode", "Kontoinhaber", "IBAN", "BIC"];
$header = $ctxCompanies
    ? array_merge($headerCommon, ["Firma", "Abteilung", "Artikel"])
    : array_merge($headerCommon, ["Artikel"]);
fputcsv($csvFile, $header, ";", '"', "\\");
echo "[INFO] CSV-Header geschrieben.\n";

/* ===== DB: Einstellungen (größere GROUP_CONCAT) ===== */
if ($dbAdapter instanceof mysqli) {
    $dbAdapter->query("SET SESSION group_concat_max_len = 8192");
}
echo "[INFO] DB-Session-Settings gesetzt.\n";

/* ===== Hilfs-Ausdrücke für Fallback aus z2.firmaprivat =====
   Wir wandeln <br>/<br/> in '|' um. Danach:
   - company_fallback = erstes Segment vor '|'
   - dept_fallback    = zweites Segment, falls vorhanden (sonst NULL)
*/
$fpNormalize = "REPLACE(REPLACE(REPLACE(z2.firmaprivat, '<br/>', '|'), '<br>', '|'), '<BR>', '|')";
$companyFallback = "NULLIF(TRIM(SUBSTRING_INDEX($fpNormalize, '|', 1)), '')";
$deptFallback    = "NULLIF(
    TRIM(
        CASE
            WHEN $fpNormalize LIKE '%|%'
            THEN SUBSTRING_INDEX($fpNormalize, '|', -1)
            ELSE ''
        END
    ), ''
)";

/* ===== JOIN auf shoppingsession: Session-ID dynamisch aus identifikation (= Teil nach erstem '-') ===== */
$joinSession = "LEFT JOIN shoppingsession ss
                  ON ss.sessionid = CASE
                       WHEN LOCATE('-', z2.identifikation) > 0
                       THEN SUBSTRING(z2.identifikation, LOCATE('-', z2.identifikation) + 1)
                       ELSE z2.identifikation
                     END";

/* ===== Artikelauflösung: Katalogcode vor eindeutigem Namen ===== */
$articleCode = "COALESCE(coded.item_id, exact_code.item_id, prefix_code.item_id, named.item_id)";

/* ===== SELECT-Basis mit Aggregaten für Firma/Abteilung (COALESCE + MAX) =====
   Wichtig: '%%' statt '%' wegen sprintf.
*/
$selectBase = "
    WITH catalog AS (
        SELECT item_id, name, 1 AS priority FROM item WHERE item_id IS NOT NULL AND item_id <> ''
        UNION ALL
        SELECT item_id, name, 2 AS priority FROM item_ap WHERE item_id IS NOT NULL AND item_id <> ''
    ),
    catalog_codes AS (
        SELECT DISTINCT item_id FROM catalog
    ),
    catalog_names AS (
        SELECT name,
            CASE
                WHEN COUNT(DISTINCT CASE WHEN priority = 1 THEN item_id END) = 1
                    THEN MIN(CASE WHEN priority = 1 THEN item_id END)
                WHEN COUNT(DISTINCT CASE WHEN priority = 1 THEN item_id END) = 0
                    AND COUNT(DISTINCT item_id) = 1 THEN MIN(item_id)
            END AS item_id
        FROM catalog
        GROUP BY name
    )
    SELECT
        z2.identifikation,
        z2.timestamp,
        z2.email,
        z2.titel,
        z2.anrede,
        z2.vorname,
        z2.nachname,
        z2.strasse,
        z2.plz,
        z2.ort,
        z2.strasse_alt,
        z2.plz_alt,
        z2.ort_alt,
        z2.zahlungsmethode,
        z2.kontoinhaber,
        z2.konto,
        z2.firmaprivat,
        %s
        GROUP_CONCAT(
            DISTINCT CONCAT(z2.anzahlprivate, 'x', $articleCode)
            ORDER BY $articleCode
            SEPARATOR ','
        ) AS items,
        COUNT(DISTINCT CASE WHEN $articleCode IS NULL THEN z2.id END) AS unresolved_items
    FROM z2
    LEFT JOIN catalog_codes coded ON coded.item_id = TRIM(z2.mediumcodierung)
    LEFT JOIN catalog_codes exact_code ON exact_code.item_id = TRIM(z2.medium)
    LEFT JOIN catalog_codes prefix_code ON prefix_code.item_id = SUBSTRING_INDEX(TRIM(z2.medium), ' ', 1)
    LEFT JOIN catalog_names named ON named.name = TRIM(z2.medium)
    %s
    WHERE z2.timestamp > '2023-10-01'
      AND z2.email NOT LIKE '%%objectix%%'
      %s
    GROUP BY
        z2.identifikation, z2.timestamp, z2.email, z2.titel, z2.anrede,
        z2.vorname, z2.nachname, z2.strasse, z2.plz, z2.ort,
        z2.strasse_alt, z2.plz_alt, z2.ort_alt, z2.zahlungsmethode,
        z2.kontoinhaber, z2.konto, z2.firmaprivat
    ORDER BY z2.timestamp DESC
";

/* Firmen: Firma/Abteilung aus ss.*, sonst Fallback aus z2.firmaprivat */
if ($ctxCompanies) {
    $selectExtraCols = "
        MAX(COALESCE(NULLIF(TRIM(ss.company), ''), $companyFallback))   AS company,
        MAX(COALESCE(NULLIF(TRIM(ss.department), ''), $deptFallback))   AS department,
    ";
    $whereTail       = "AND TRIM(z2.firmaprivat) != '' AND TRIM(z2.firmaprivat) != '<br>'";
    $optimized_query = sprintf($selectBase, $selectExtraCols, $joinSession, $whereTail);
} else {
    $selectExtraCols = ""; // keine Firmen-Spalten
    $whereTail       = "AND (TRIM(z2.firmaprivat) = '' OR TRIM(z2.firmaprivat) = '<br>')";
    $optimized_query = sprintf($selectBase, $selectExtraCols, "", $whereTail);
}

/* ===== Query ausführen ===== */
$userresult = ($dbAdapter instanceof mysqli)
    ? $dbAdapter->query($optimized_query)
    : false;

if ($userresult === false) {
    fwrite(STDERR, "DB query failed: " . ($dbAdapter instanceof mysqli ? $dbAdapter->error : 'unknown') . "\n");
    fclose($csvFile);
    exit(1);
}
echo "[INFO] Datenbankabfrage erfolgreich.\n";

/* ===== Laufvariablen (Duplicate-Detection) ===== */
$last_email          = "";
$last_identifikation = "";
$last_timestamp      = "";
$heatmap             = ".=OK t=tolerated n=Doppelklicker/entfernt\n";

/* ===== Helper ===== */
function getTitel($titelId)
{
    if ($titelId === "" || $titelId === null) return "";
    $map = [
        '0' => 'Prof. Dr.',
        '1' => 'Prof.',
        '2' => 'Dr. med.',
        '3' => 'Dr.',
        '4' => '',
        '5' => ''
    ];
    $key = (string)$titelId;
    return $map[$key] ?? '';
}
function getUmlauteArray()
{
    return ['Ã¼' => 'ü', 'Ã¤' => 'ä', 'Ã¶' => 'ö', 'Ã–' => 'Ö', 'ÃŸ' => 'ß', 'Ãœ' => 'Ü'];
}
function fixeUmlaute($message)
{
    return strtr($message, getUmlauteArray());
}

/* Fallback-Mailer, falls nicht global vorhanden */
if (!function_exists('mailTo')) {
    function mailTo($to, $subject, $html)
    {
        $mail = new PHPMailer(true);
        try {
            $mail->CharSet = 'UTF-8';
            $mail->setFrom('noreply@herzstiftung.de', 'Adapter Export');
            $mail->addAddress($to);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $html;
            $mail->AltBody = strip_tags(str_replace("<br>", "\n", $html));
            $mail->send();
        } catch (Exception $e) {
            error_log("Mail error to {$to}: " . $e->getMessage());
        }
    }
}

/* ===== Export-Schleife ===== */
while ($row = $userresult->fetch_assoc()) {
    $items_string = isset($row['items']) && $row['items'] !== '' ? $row['items'] : '';

    $kontoinhaber = $row['kontoinhaber'];
    $konto = $row['konto'];

    if ($row['zahlungsmethode'] == "VORKASSE") {
        $kontoinhaber = '';
        $konto = '';
    } 

    if ($ctxCompanies) {
        // Immer Firma/Abteilung befüllt (dank SELECT: company/department bereits mit Fallback)
        $firma     = $row['company']    ?? '';
        $abteilung = $row['department'] ?? '';


        $line = [
            $row['identifikation'] ?? '',
            $row['timestamp'] ?? '',
            $row['email'] ?? '',
            getTitel($row['titel'] ?? ''),
            $row['anrede'] ?? '',
            $row['vorname'] ?? '',
            $row['nachname'] ?? '',
            $row['strasse'] ?? '',
            $row['plz'] ?? '',
            $row['ort'] ?? '',
            $row['strasse_alt'] ?? '',
            $row['plz_alt'] ?? '',
            $row['ort_alt'] ?? '',
            $row['zahlungsmethode'] ?? '',
            $kontoinhaber ?? '',
            $konto ?? '', // IBAN
            '',                  // BIC (nicht vorhanden -> leer)
            $firma,
            $abteilung,
            $items_string
        ];
    } else {
        $line = [
            $row['identifikation'] ?? '',
            $row['timestamp'] ?? '',
            $row['email'] ?? '',
            getTitel($row['titel'] ?? ''),
            $row['anrede'] ?? '',
            $row['vorname'] ?? '',
            $row['nachname'] ?? '',
            $row['strasse'] ?? '',
            $row['plz'] ?? '',
            $row['ort'] ?? '',
            $row['strasse_alt'] ?? '',
            $row['plz_alt'] ?? '',
            $row['ort_alt'] ?? '',
            $row['zahlungsmethode'] ?? '',
            $kontoinhaber ?? '',
            $konto ?? '', // IBAN
            '',                  // BIC
            $items_string
        ];
    }

    // Filter out Testorders
    $testEmails = [
        'lari.thevis@gmx.de',
        'nadine.stroebel@gmx.de',
        'test01@herzstiftung.de',
        'pekalp@herzstiftung.de',
        'thevis@herzstiftung.de',
        'thevis@herzstifung.de',
        'merz@herzstiftung.de',
        'stroebel@herzstiftung.de',
        'schramm@objectix.de'
    ];

    if (!in_array($row['email'], $testEmails)) {
        if ((int)$row['unresolved_items'] > 0) {
            fwrite(STDERR, "[WARN] Bestellung {$row['identifikation']}: {$row['unresolved_items']} Artikelposition(en) ohne eindeutige Katalogzuordnung.\n");
        }
        // Duplikat-Detection wie gehabt
        if ($last_email === ($row['email'] ?? '') && $last_identifikation === ($row['identifikation'] ?? '')) {
            $diff = abs((int)strtotime($last_timestamp) - (int)strtotime($row['timestamp'] ?? ''));
            if ($diff > 60) {
                fputcsv($csvFile, $line, ";", '"', "\\");
                $heatmap .= "t(" . ($row['identifikation'] ?? '') . ")";
            } else {
                $heatmap .= "n(" . ($row['identifikation'] ?? '') . ")";
            }
        } else {
            $heatmap .= ".";
            fputcsv($csvFile, $line, ";", '"', "\\");
        }

    }   

    if ($debug == 2) {
        var_dump($line);
    }

    $last_email          = $row['email'] ?? '';
    $last_identifikation = $row['identifikation'] ?? '';
    $last_timestamp      = $row['timestamp'] ?? '';
}
$userresult->free();
echo "[INFO] CSV-Datei geschlossen.\n";

fclose($csvFile);

/* ===== Logging ===== */
if ($debug == 1) {
    echo $mailtext;
} else {
    $job = $ctxCompanies ? "orderNumberCompanies" : "orderNumber";
    $sql_admin = sprintf(
        'INSERT INTO logbook (job, message, full) VALUES ("%s", "Bestellnummern", "---")',
        $dbAdapter->real_escape_string($job),
        $dbAdapter->real_escape_string($mailtext . $heatmap)
    );
    mysqli_query($dbAdapter, $sql_admin);
}
echo "[INFO] Logging abgeschlossen.\n";

/* ===== Abschluss: ZIP & Mail ===== */
mysqli_close($dbAdapter);
echo "[INFO] Datenbankverbindung geschlossen.\n";

$mailtext .= "---------------------------------------------------<br/>";
$mailtext .= "Das ZIP-Kennwort ist das bekannte der anderen Exporte <br/>";
$mailtext .= "---------------------------------------------------<br/>";

$zipCmd = sprintf(
    'zip -j -P %s %s %s',
    escapeshellarg('ep9sV5vm3'),
    escapeshellarg($path . $filename . '.zip'),
    escapeshellarg($path . $filename)
);
system($zipCmd);
echo "[INFO] ZIP-Archiv erstellt: {$filename}.zip\n";

$mailtext .= "Download hier: <br/>";
$mailtext .= "https://adapter-neu.herzstiftung.de" . $filename . ".zip <br/>";

$subject = $ctxCompanies ? "Ordernummerliste-Companies" : "Ordernummerliste";

if ($debug == 1) {
    mailTo("schramm@objectix.de", $subject . " (DEBUG)", $mailtext);
    echo "Mail sent (DEBUG)\n";
} else {
    $recipients = [
        "thevis@herzstiftung.de",
        "stroebel@herzstiftung.de",
        "schramm@objectix.de",
        "bestellung@herzstiftung.de",
        "infohekis@herzstiftung.de",
        "verkauf@herzstiftung.de",
    ];
    foreach ($recipients as $rcpt) {
        mailTo($rcpt, $subject, $mailtext);
    }
    echo "[INFO] Mailversand abgeschlossen.\n";
}
?>
