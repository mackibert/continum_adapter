<?php
//require '/home/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
//require '/home/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
//require '/home/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';

$cnt      = 0;
$message  = "";
$mailtext = "";

$debug = 0;

if (isset($argv)) {
    foreach ($argv as $arg) {
        if (preg_match('/--start-date=(.*)/', $arg, $matches)) {
            $start = $matches[1];
        }
        if (preg_match('/--end-date=(.*)/', $arg, $matches)) {
            $end = $matches[1];
        } else {
            $end = date("Y-m-d", strtotime($start) + (60 * 60 * 24)); //    + 1 Tag
        }
        if (preg_match('/--debug=(.*)/', $arg, $matches)) {
            $debug = (int)$matches[1];
        }
    }
}

if (!isset($start) || $start == '') {
    $startTime = date('Y-m-d H:i:s');

    echo "==========================================\n";
    echo "Z2-Transfer aus lokaler Z2 gestartet\n";
    echo "Startzeit   : {$startTime}\n";
    echo "Debug-Modus : " . ($debug == 1 ? "AN (kein Schreiben nach NAV, nur Anzeige)" : "AUS (Schreiben aktiv)") . "\n";
    echo "------------------------------------------\n\n";

    $message .= "==========================================\n";
    $message .= "Z2-Transfer aus lokaler Z2\n";
    $message .= "------------------------------------------\n";

    //$start = "2025-09-05"; //date("Y-m-d", time() - (60 * 60 * 24) * 2);
    $start = date("Y-m-d", time() - (60 * 60 * 24)); //"2021-04-08"; //date("Y-m-d", time() - (60 * 60 * 24) * 2);
    $end   = date("Y-m-d", time());                  //"2021-04-11"; //date("Y-m-d", time());

} else {

    $startTime = $start;

    echo "==========================================\n";
    echo "Z2-Transfer vom Admin-Backend manuell gestartet\n";
    echo "Startzeit   : {$startTime}\n";
    echo "Debug-Modus : " . ($debug == 1 ? "AN (kein Schreiben nach NAV, nur Anzeige)" : "AUS (Schreiben aktiv)") . "\n";
    echo "------------------------------------------\n\n";

    $message .= "==========================================\n";
    $message .= "Z2-Transfer aus lokaler Z2\n";
    $message .= "------------------------------------------\n";
    
    echo "-1-----------------------------------------\n\n";
    
}
$startTime = date('Y-m-d H:i:s');

//////////////////////////////
// RETRIEVE DATA

$id = 65001;

echo "[INFO] Verarbeitungszeitraum: {$start} bis {$end}\n";
$message .= "starting for range " . $start . " to " . $end . "\n";
$message .= "------------------------------------------\n";

$summe  = 0;
$anzahl = 0;

// ------------------------------------------------------------
// SCHRITT 1: Aufräumen lokaler Z2 (Test-/Debug-Einträge löschen)
// ------------------------------------------------------------
echo "\n[SCHRITT 1] Bereinige lokale Z2-Tabelle von Test-/Debug-Einträgen\n";
$cleansql = "delete from z2 where ort like '%francisco%' or email like '%objectix.de'";
echo "[SCHRITT 1] SQL: {$cleansql}\n";

$result = $dbAdapter->query($cleansql);
if ($result === false) {
    echo "[SCHRITT 1][FEHLER] Cleanup fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
} else {
    echo "[SCHRITT 1] Cleanup-Query ausgeführt.\n";
}

// ------------------------------------------------------------
// SCHRITT 2: Auswahl der relevanten Z2-Datensätze
// ------------------------------------------------------------
echo "\n[SCHRITT 2] Selektiere relevante Z2-Datensätze für den Zeitraum\n";
//$sql = ("select * from z2 where timestamp > '2025-02-19' and hausnummer_alt is null");
$sql = "select distinct * from z2 where timestamp>'" . $start . "' and timestamp<'" . $end . "' group by email, mediumcodierung order by timestamp asc";
//$sql = ("select distinct * from z2 where timestamp>'2024-03-01' and  timestamp<'2024-03-02' group by email, mediumcodierung order by timestamp asc");

//echo $sql;
//$sql = ("select * from z2 where id>6734847 and timestamp<'2022-11-07' group by email, mediumcodierung order by timestamp asc");
//select * from z2 where id>6734847 and timestamp<'2022-11-07' group by email, mediumcodierung order by timestamp asc
//$sql = ("select * from z2 where id>=7238285 group by email, mediumcodierung order by timestamp asc");

echo "[SCHRITT 2] SQL (Z2-Quelle): {$sql}\n";

// ONLY_FULL_GROUP_BY temporär deaktivieren
echo "[SCHRITT 2] Deaktiviere ONLY_FULL_GROUP_BY für diese Session\n";
$dbAdapter->query("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");

// Item-Mapping EINMAL vorladen (statt N+1-Subquery je Datensatz)
$itemMap = [];
$itemRes = $dbAdapter->query("SELECT item_id, name FROM item UNION SELECT item_id, name FROM item_ap");
if ($itemRes instanceof mysqli_result) {
    while ($ir = $itemRes->fetch_assoc()) { $itemMap[trim((string)$ir['name'])] = $ir['item_id']; }
    $itemRes->free();
}
echo "[SCHRITT 2] Item-Mapping vorgeladen: " . count($itemMap) . " Eintraege.\n";

// Unbuffered/streamed lesen -> nicht die ganze z2-Ergebnismenge im RAM halten
$result = $dbAdapter->query($sql, MYSQLI_USE_RESULT);
if ($result === false) {
    echo "[SCHRITT 2][FEHLER] Fehler beim SELECT auf z2: " . mysqli_error($dbAdapter) . "\n";
} else {
    echo "[SCHRITT 2] SELECT (streamed) erfolgreich ausgeführt.\n";
}

// ------------------------------------------------------------
// SCHRITT 3: Vorbereitung des INSERT-Statements für NAV-Tabelle
// ------------------------------------------------------------
echo "\n[SCHRITT 3] Bereite INSERT-Statement für Z2_dhs_bestellungen_zentraltabelle vor\n";
$colHeader = "insert into Z2_dhs_bestellungen_zentraltabelle (medium, identifikation, mediumcodierung, anzahl, blz, ort, email, vorname, kontoinhaber, konto, nachname, anrede, strasse, titel, plz, land, timestamp, zahlungsmethode, weitere_bestellungen, mitgliedchecked, firmaprivat, adresszusatz, institution, betrag,bank, bearbeitet, strasseAlt, plzAlt, ortAlt, landAlt, mnr, time) values ";

// Batch-Insert-Puffer statt einem einzigen riesigen INSERT-String im RAM
$batchSize   = 500;
$batchVals   = [];
$batchErrors = 0;

$z2FlushBatch = function () use (&$batchVals, &$batchErrors, $colHeader, $dbNav, $debug) {
    if (!$batchVals) { return; }
    $sqlBatch  = $colHeader . strip_tags(implode(',', $batchVals)) . ';';
    $batchVals = [];
    if ($debug == 1) {
        echo "[SCHRITT 3][DEBUG] Batch (" . strlen($sqlBatch) . " Zeichen) NICHT geschrieben.\n";
        return;
    }
    if (!mysqli_query($dbNav, $sqlBatch)) {
        $batchErrors++;
        echo "[SCHRITT 3][FEHLER] Batch-INSERT nach NAV fehlgeschlagen: " . mysqli_error($dbNav) . "\n";
    }
};

$loopIndex = 0;

foreach ($result as $row) {
    $loopIndex++;
    echo "[SCHRITT 3] Datensatz {$loopIndex}: E-Mail=" . $row['email'] . ", Medium=" . $row['medium'] . ", Identifikation=" . $row['identifikation'] . "\n";

    // Item-ID aus vorgeladenem Mapping (kein N+1-Query mehr)
    $r       = trim($row['medium']);
    $item_id = $itemMap[$r] ?? '-';
    echo "[SCHRITT 3]    item_id zu Medium '" . $r . "': " . $item_id . "\n";

    // Titel-Mapping
    $titel = "";
    if ($row['titel'] == "0") {
        $titel = "Prof. Dr.";
    } else if ($row['titel'] == "1") {
        $titel = "Prof.";
    } else if ($row['titel'] == "2") {
        $titel = "Dr. med.";
    } else if ($row['titel'] == "3") {
        $titel = "Dr.";
    }

    // Ausschlüsse (Test-Adressen)
    if ($row['email'] != "schramm@objectix.de"
        && (!str_contains($row['email'], "thevis@herzstiftung.de"))
        && (!str_contains($row['email'], "lari.thevis@gmx.de"))
    ) {

        echo "[SCHRITT 3]    E-Mail wird berücksichtigt: " . $row['email'] . "\n";

        $kontoinhaber = str_replace("'", "`", $row['kontoinhaber']);
        $vorname      = str_replace("'", "`", $row['vorname']);
        $nachname     = korrigiereUmlaute(str_replace("'", "`", $row['nachname']));

        $strasse = str_replace("'", "`", $row['strasse']);
        $strasse = str_replace("\\", "", $row['strasse']);
        $strasse = korrigiereUmlaute(str_replace("_", "", $strasse));

        $email = str_replace("'", "`", $row['email']);
        $ort   = str_replace("'", "`", $row['ort']);

        $dt = new DateTime();
        $datetime = $dt->format('Y-m-d H:i:s');

        if ($row['anzahlprivate'] > 0) {
            echo "[SCHRITT 3]    anzahlprivate > 0 (" . $row['anzahlprivate'] . "), Bestellung wird exportiert.\n";

            // Zahlungsweg abhängig von Konto
            if ($row['konto'] != "") {
                $zahlungsart = "Bankeinzug";
                echo "[SCHRITT 3]    Zahlungsart: " . $zahlungsart . " (Konto vorhanden)\n";

                $batchVals[] = "('" . $row['mediumcodierung'] . "','" . $row['identifikation'] . "','" . $item_id . "','" . $row['anzahlprivate'] . "','" . $row['blz'] . "','" . $ort . "','" . $email . "','" . $vorname . "','" . $kontoinhaber . "','" . $row['konto'] . "','" . $nachname . "','" . $row['anrede'] . "','" . $strasse . "','" . $titel . "','" . $row['plz'] . "','" . $row['land'] . "','" . $row['timestamp'] . "','Bankeinzug','','','','','',0,'','', '" . korrigiereUmlaute($row['strasse_alt']) . "', '" . $row['plz_alt'] . "', '" . korrigiereUmlaute($row['ort_alt']) . "', '" . $row['land_alt'] . "', '" . $row['mnr'] . "', '" . $datetime . "')";
            } else {
                $zahlungsart = "Vorkasse";
                echo "[SCHRITT 3]    Zahlungsart: " . $zahlungsart . " (kein Konto => Vorkasse)\n";

                $batchVals[] = "('" . $row['mediumcodierung'] . "','" . $row['identifikation'] . "','" . $item_id . "','" . $row['anzahlprivate'] . "','" . $row['blz'] . "','" . $ort . "','" . $email . "','" . $vorname . "','','','" . $nachname . "','" . $row['anrede'] . "','" . $strasse . "','" . $titel . "','" . $row['plz'] . "','" . $row['land'] . "','" . $row['timestamp'] . "','Vorkasse','','','','','',0,'','', '" . korrigiereUmlaute($row['strasse_alt']) . "', '" . $row['plz_alt'] . "', '" . korrigiereUmlaute($row['ort_alt']) . "', '" . $row['land_alt'] . "', '" . $row['mnr'] . "', '" . $datetime . "')";
            }

            if ($debug == 1) {
                echo "[SCHRITT 3][DEBUG]    " . $strasse . " | " . $row['identifikation'] . " | " . $email . "\n";
            }

            $summe  += $row['betrag'];
            $anzahl += 1;

            if (count($batchVals) >= $batchSize) { $z2FlushBatch(); }

        } else {
            echo "[SCHRITT 3][HINWEIS]    anzahlprivate = 0, Datensatz wird nicht exportiert.\n";
        }

    } else {
        echo "[SCHRITT 3][HINWEIS]    Test-/Ausschluss-E-Mail gefunden, Datensatz wird ignoriert: " . $row['email'] . "\n";
    }
}

// Restlichen Batch schreiben und Stream-Result freigeben
$z2FlushBatch();
if ($result instanceof mysqli_result) { $result->free(); }

echo "\n[SCHRITT 3] Aufbau/Schreiben der Bestellungen abgeschlossen.\n";
echo "[SCHRITT 3] Anzahl exportierter Bestellungen: {$anzahl}\n";
echo "[SCHRITT 3] Summe Beträge: " . number_format($summe, 2, ',', '.') . " EUR\n";
if ($batchErrors > 0) {
    echo "[SCHRITT 3][WARNUNG] {$batchErrors} Batch-INSERT(s) fehlgeschlagen.\n";
}

// ------------------------------------------------------------
// SCHRITT 4: INSERT in NAV / Zieltabelle + Mail + Logbook
// ------------------------------------------------------------
echo "\n[SCHRITT 4] Schreibe Daten nach Z2_dhs_bestellungen_zentraltabelle und sende Mail/Log\n";

if ($debug == 1) {

    echo "[SCHRITT 4][DEBUG] Kein Write in NAV (Batches wurden im Debug-Modus nicht geschrieben).\n";
    $mailtext = "Z2-Cron ist auf DEBUG, kein Write in NAV.<hr/>";
    mailTo("schramm@objectix.de", "Z2-Cron ist auf DEBUG", $mailtext);

} else {

    echo "[SCHRITT 4] Bestellungen wurden in Batches nach NAV geschrieben.\n";
    echo ".";

    $mailtext  = "Bestellungen gesendet an Z2<hr/>";
    $mailtext .= "Gesendet: " . $anzahl . "<hr>";

    echo "\n[SCHRITT 4] Sende Bestätigungs-Mail an schramm@objectix.de\n";
    mailTo("schramm@objectix.de", "Bestellungen an Z2", $mailtext);

    $sql_admin = "insert into logbook (job, message, full) values ('z2', 'Bestellungen gesendet an Z2', '" . $mailtext . "')";
    echo "[SCHRITT 4] Logbook-SQL: {$sql_admin}\n";

    if (!mysqli_query($dbAdapter, $sql_admin)) {
        echo "[SCHRITT 4][FEHLER] Logbook-Insert fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
    } else {
        echo "[SCHRITT 4] Logbook-Insert erfolgreich.\n";
    }
}

// ------------------------------------------------------------
// (auskommentierter PLZ-Check bleibt unverändert)
// ------------------------------------------------------------

/*
$mailtext = "<hr/>Checking for lost zipcodes<br/>";

$checksql = ("select distinct(email) from z2");
$checkresult = $dbAdapter->query($checksql);
foreach ($checkresult as $subrow) {
    $email = $subrow['email'];
    $email=str_replace("'", "", $email);

    echo "E-Mail without PLZ : " . $email . "<br/>\n";
    // select distinct(zipcode) from shoppingsession where zipcode!="" and email="sabine.schuster@web.de"

    $plzsql = ("select distinct(zipcode) from shoppingsession where zipcode!='' and email='" . trim($email) . "'");
    $plzresult = $dbAdapter->query($plzsql);
    foreach ($plzresult as $plzrow) {
        $plz = $plzrow['zipcode'];
        echo "PLZ found: " . $plz . "<br/>\n";
        if (is_numeric($plz)) {
            $addplzsql = ("update z2 set plz='" . $plz . "' where email='" . $email . "'");
            echo $addplzsql . "\n";
            $dbAdapter->query($addplzsql);
            $mailtext .= $email . " enriched with " . $plz . "<br/>";

        } else {
            $mailtext .= "<b>No Zipcode for " . $email . " found! CHECK!</b><br/>";

        }
        //echo $addplzsql;
    }

}
*/

mysqli_close($dbNav);
mysqli_close($dbAdapter);

$endTime = date('Y-m-d H:i:s');

echo "\n\n==========================================\n";
echo "Z2-Transfer aus lokaler Z2 beendet\n";
echo "Endzeit                : {$endTime}\n";
echo "Gesendete Bestellungen : {$anzahl}\n";
echo "Gesamtsumme Beträge    : " . number_format($summe, 2, ',', '.') . " EUR\n";
echo "==========================================\n\n";

echo $mailtext . "\n\n";
echo($sql . "\n\n");

function korrigiereUmlaute($string)
{
    return $string;
    /*
    echo ">>>KORREKTUR für " . $string . "\n";

    $korrekterString = utf8_decode(utf8_encode($string));
    echo ">K für '" . $korrekterString . "' == '" . utf8_decode(utf8_encode($korrekterString)) . "'\n";
    if ($korrekterString == utf8_decode(utf8_encode($korrekterString))) {
        $encoding = mb_detect_encoding($korrekterString, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);

        // Konvertiere nach UTF-8, falls nötig
        if ($encoding && $encoding !== 'UTF-8') {
            return mb_convert_encoding($korrekterString, 'UTF-8', $encoding);
        }

        // Standardmäßig zurückgeben, falls schon UTF-8
        return $korrekterString;
    }
    echo ">K2 " . $korrekterString . "\n";
    echo ">----------------------" . "\n";

    return $korrekterString;*/
}

function mapUmlaute($string)
{
    $ersetzungen = [
        "Ã¼"               => "ü",
        "Ã¤"               => "ä",
        "Ã¶"               => "ö",
        "ÃŸ"               => "ß",
        "Ãœ"               => "Ü",
        "Ã„"               => "Ä",
        "Ã–"               => "Ö",
        "\xC3\x9F"         => "ß",
        "\xC3\x83\xC2\x9F" => "ß",
        "\xC3\x83\xC2\xBC" => "ü",
        "\xC3\x83\xC2\xA4" => "ä",
        "\xC3\x83\xC2\xB6" => "ö",
    ];
    return strtr($string, $ersetzungen);
}
