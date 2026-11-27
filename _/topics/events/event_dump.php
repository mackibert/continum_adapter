<?php
// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';

$debug = 0;

$dbNav = mysqli_connect(getenv('DB_NAV_HOST'), getenv('DB_NAV_USER'), getenv('DB_NAV_PASS'), getenv('DB_NAV_NAME'));
mysqli_query($dbNav, "SET NAMES 'utf8'");
mysqli_query($dbNav, "SET CHARACTER SET 'utf8'");

if (! $dbNav) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}
/*
-Vortragsveranstaltung / Gesundheitstag
- Online-Seminar / Videobeitrag
- Telefonaktion / Telefonsprechstunde
- Radioaktion / Radiohörersprechstunde / Podcast
- Social-Media-Aktivität
- Kurs zur Rettung bei Herzstillstand
- Wiss. Fortbildung für Fachpersonal
- Materialauslage
*/

/**********************
 *
 *  HERZWOCHENMODUS
 *  false: Ohne Rahmen "Herzwochen"
 *  true:  Alle Daten
 */
$herzwochen = false;

$cnt      = 0;
$message  = "";
$mailtext = "";
$id       = 0;
$events   = "";
$sqlStatements = [];
$syncSucceeded = false;

$logFile = '/data/app/vhosts/adapter/_/topics/nav_sync_neu/event_sync.md';
$sqlFile = '/data/app/vhosts/adapter/_/topics/nav_sync_neu/event_sync.sql';
$logMd   = [];
$scriptStartTs = microtime(true);
$scriptStart = date('Y-m-d H:i:s');

$message .= "==========================================\n";
$message .= "Event-Catcher\n";
$message .= "------------------------------------------\n";

mysqli_report(MYSQLI_REPORT_OFF);

// --------------------------------------------------
// MARKDOWN-LOG HILFSFUNKTIONEN
// --------------------------------------------------
function mdAdd(&$logMd, $line = '')
{
    $logMd[] = $line;
}

function mdAddStep(&$logMd, $text)
{
    $logMd[] = '- [' . date('H:i:s') . '] ' . $text;
}

function mdEsc($text)
{
    $text = (string)$text;
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = str_replace('|', '\\|', $text);
    return $text;
}

function dbs($db, $value)
{
    return mysqli_real_escape_string($db, (string)$value);
}

function getUmlauteArray()
{
    return ['Ã¼' => 'ü', 'Ã¤' => 'ä', 'Ã¶' => 'ö', 'Ã–' => 'Ö', 'ÃŸ' => 'ß', 'Ãœ' => 'Ü'];
}

function fixeUmlaute($message)
{
    $umlaute = getUmlauteArray();
    foreach ($umlaute as $key => $value) {
        $message = str_replace($key, $value, $message);
    }
    return $message;
}

// --------------------------------------------------
// MARKDOWN-LOG START
// --------------------------------------------------
mdAdd($logMd, '# Event Sync Log');
mdAdd($logMd, '');
mdAdd($logMd, '## Lauf');
mdAddStep($logMd, 'Skript gestartet');
mdAdd($logMd, '');
mdAdd($logMd, '| Feld | Wert |');
mdAdd($logMd, '|---|---|');
mdAdd($logMd, '| Start | ' . mdEsc($scriptStart) . ' |');
mdAdd($logMd, '| Host | ' . mdEsc(gethostname()) . ' |');
mdAdd($logMd, '| Herzwochen-Modus | ' . ($herzwochen ? 'true' : 'false') . ' |');
mdAdd($logMd, '| Ziel-Logdatei | `' . mdEsc($logFile) . '` |');
mdAdd($logMd, '');

try {
    // Zeichensätze sauber setzen
    mysqli_set_charset($dbAdapter, "utf8mb4");
    mysqli_set_charset($dbNav, "utf8mb4");
    mdAddStep($logMd, 'MySQL-Charset auf utf8mb4 gesetzt');

    //////////////////////////////
    // EXPORT MODE: Event-Datenbank wird nicht verändert.
    $message .= "Exportmodus: event wird nicht in der Datenbank verändert\n";
    mdAddStep($logMd, 'Exportmodus: keine Änderungen an `event` in der Datenbank');

    //////////////////////////////
    // Die Zieltabelle bleibt unverändert; SQL wird unten in eine Datei exportiert.
    $message .= "event-Tabelle bleibt unverändert\n";
    mdAddStep($logMd, 'TRUNCATE übersprungen; Tabelle `event` bleibt unverändert');

    //////////////////////////////
    // RETRIEVE DATA
    $current_date = date("Y-m-d");

    if ($herzwochen == true) {
        $sql = "SELECT * 
                FROM termineDHS 
                WHERE (
                    termineDHS_datumintern >= '" . mysqli_real_escape_string($dbNav, $current_date) . "'
                    OR termineDHS_datum = 'Okt. 2021'
                    OR termineDHS_datum = 'Nov. 2021'
                    OR termineDHS_datum = 'Dez. 2021'
                )";
    } else {
        $sql = "SELECT * 
                FROM termineDHS 
                WHERE (
                    termineDHS_datumintern >= '" . mysqli_real_escape_string($dbNav, $current_date) . "'
                    OR termineDHS_datum = 'Okt. 2021'
                    OR termineDHS_datum = 'Nov. 2021'
                    OR termineDHS_datum = 'Dez. 2021'
                )
                AND termineDHS_rahmen != 'Herzwochen'";
    }

    mdAdd($logMd, '## SQL-Auswahl');
    mdAdd($logMd, '```sql');
    mdAdd($logMd, trim($sql));
    mdAdd($logMd, '```');
    mdAdd($logMd, '');

    $result = $dbNav->query($sql);
    if (!$result) {
        throw new Exception("Fehler beim Lesen aus termineDHS: " . mysqli_error($dbNav));
    }

    $selectedRows = 0;
    if ($result instanceof mysqli_result) {
        $selectedRows = $result->num_rows;
    }

    mdAddStep($logMd, 'Quelldaten gelesen: ' . $selectedRows . ' Zeilen aus `termineDHS`');

    mdAdd($logMd, '## Importierte Events');
    mdAdd($logMd, '');
    mdAdd($logMd, '| # | Event-ID | Datum extern | Datum intern | PLZ | Ort | Thema | Rahmen |');
    mdAdd($logMd, '|---:|---:|---|---|---|---|---|---|');

    foreach ($result as $row) {
        if (!isset($row)) {
            continue;
        }

        $id += 1;
        $actions = "";

        $clean = strtolower(str_replace(" ", "", (string)$row['termineDHS_ort']));

        // Standardwerte
        $targetDate  = "";
        $datumIntern = "";
        $frame       = (string)$row['termineDHS_rahmen'];
        $time        = (string)$row['termineDHS_zeit'];

        // Sonderfälle für Monatsangaben
        if ($row['termineDHS_datum'] === "Okt. 2021") {
            $targetDate  = "Okt. 2021";
            $datumIntern = "2021-10-01";
            $time        = "";
        } elseif ($row['termineDHS_datum'] === "Nov. 2021") {
            $targetDate  = "Nov. 2021";
            $datumIntern = "2021-11-01";
            $time        = "";
        } elseif ($row['termineDHS_datum'] === "Dez. 2021") {
            $targetDate  = "Dez. 2021";
            $datumIntern = "2021-12-01";
            $time        = "";
        } else {
            // Externes Datum
            if (!empty($row['termineDHS_datum'])) {
                try {
                    $date = new DateTime($row['termineDHS_datum']);
                    //$date->modify('+1 day');
                    $targetDate = $date->format('d.m.Y');
                } catch (Exception $e) {
                    $targetDate = (string)$row['termineDHS_datum'];
                }
            }

            // Internes Datum +3 Tage
            if (!empty($row['termineDHS_datumintern'])) {
                try {
                    $date = new DateTime($row['termineDHS_datumintern']);
                    $date->modify('+1 day');
                    $datumIntern = $date->format('Y-m-d');
                } catch (Exception $e) {
                    $datumIntern = (string)$row['termineDHS_datumintern'];
                }
            }
        }

        $location = str_replace(",", " - ", (string)$row['termineDHS_lokalitaet']);

        $exp = "INSERT INTO event (
                    id, clean, event_id, topic, date_intern, date_extern, time,
                    address, zipcode, city, location, frame, description,
                    speaker_1, address_1, topic_1,
                    speaker_2, address_2, topic_2,
                    speaker_3, address_3, topic_3,
                    speaker_4, address_4, topic_4,
                    speaker_5, address_5, topic_5,
                    speaker_6, address_6, topic_6,
                    speaker_7, address_7, topic_7,
                    speaker_8, address_8, topic_8,
                    speaker_9, address_9, topic_9,
                    speaker_10, address_10, topic_10,
                    leadx, thema, memberid, organizer, actions
                ) VALUES (
                    " . (int)$id . ",
                    '" . dbs($dbAdapter, $clean) . "',
                    " . ((int)$row['termineDHS_ID'] + 100) . ",
                    '" . dbs($dbAdapter, $row['termineDHS_kategorie']) . "',
                    '" . dbs($dbAdapter, $datumIntern) . "',
                    '" . dbs($dbAdapter, $targetDate) . "',
                    '" . dbs($dbAdapter, $time) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_strasse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_plz']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_ort']) . "',
                    '" . dbs($dbAdapter, $location) . "',
                    '" . dbs($dbAdapter, $frame) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_beschreibung']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent1_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent1_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent1_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent2_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent2_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent2_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent3_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent3_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent3_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent4_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent4_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent4_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent5_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent5_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent5_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent6_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent6_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent6_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent7_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent7_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent7_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent8_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent8_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent8_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent9_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent9_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent9_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_referent10_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent10_adresse']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_referent10_thema']) . "',

                    '" . dbs($dbAdapter, $row['termineDHS_leitung_name']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_thema']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_melder_kdnr']) . "',
                    '" . dbs($dbAdapter, $row['termineDHS_veranstalter']) . "',
                    '" . dbs($dbAdapter, $actions) . "'
                )";

        $sqlStatements[] = rtrim($exp, "; \r\n") . ";";
        $message .= "Event-SQL für ID " . $id . " in Export aufgenommen\n";

        $events .= $targetDate . " "
            . str_replace("\"", "", (string)$row['termineDHS_plz']) . " "
            . str_replace("\"", "", (string)$row['termineDHS_ort']) . " "
            . str_replace("\"", "", (string)$row['termineDHS_lokalitaet']) . "<hr>";

        $cnt++;

        mdAdd(
            $logMd,
            '| ' . $id
            . ' | ' . (int)$row['termineDHS_ID']
            . ' | ' . mdEsc($targetDate)
            . ' | ' . mdEsc($datumIntern)
            . ' | ' . mdEsc($row['termineDHS_plz'])
            . ' | ' . mdEsc($row['termineDHS_ort'])
            . ' | ' . mdEsc(mb_substr((string)$row['termineDHS_thema'], 0, 80))
            . ' | ' . mdEsc($frame)
            . ' |'
        );
    }

    //////////////////////////////
    // Event-INSERTs werden nicht ausgeführt.
    $syncSucceeded = true;
    $message .= "SQL-Export vorbereitet; keine Event-Datenbanktransaktion ausgeführt\n";
    mdAddStep($logMd, 'Event-INSERTs in SQL-Datei gesammelt; Datenbank unverändert');

    echo nl2br($message);

    //////////////////////////////
    // LOGBOOK
    $sql_admin = "INSERT INTO logbook (job, message, full)
                  VALUES (
                    'eventSync',
                    '" . dbs($dbAdapter, $id . " events synced") . "',
                    '" . dbs($dbAdapter, $events) . "'
                  )";

    mysqli_query($dbAdapter, $sql_admin);

    mdAdd($logMd, '');
    mdAdd($logMd, '## Ergebnis');
    mdAdd($logMd, '');
    mdAdd($logMd, '| Kennzahl | Wert |');
    mdAdd($logMd, '|---|---|');
    mdAdd($logMd, '| Gelesene Datensätze | ' . $selectedRows . ' |');
    mdAdd($logMd, '| Importierte Events | ' . $cnt . ' |');
    mdAdd($logMd, '| SQL-Export | `' . mdEsc($sqlFile) . '` |');

} catch (Exception $e) {
    echo "<pre>";
    echo "FEHLER IM EVENT-SYNC\n";
    echo "--------------------\n";
    echo $e->getMessage() . "\n";
    echo "</pre>";

    mdAdd($logMd, '');
    mdAdd($logMd, '## Fehler');
    mdAdd($logMd, '');
    mdAddStep($logMd, 'Exportlauf abgebrochen; Datenbank unverändert');
    mdAdd($logMd, '');
    mdAdd($logMd, '```text');
    mdAdd($logMd, $e->getMessage());
    mdAdd($logMd, '```');

    $sql_error = "INSERT INTO logbook (job, message, full)
                  VALUES (
                    'eventSync',
                    'ERROR',
                    '" . dbs($dbAdapter, $e->getMessage()) . "'
                  )";
    @mysqli_query($dbAdapter, $sql_error);
} finally {
    $scriptEndTs = microtime(true);
    $scriptEnd = date('Y-m-d H:i:s');
    $duration = round($scriptEndTs - $scriptStartTs, 3);

    // SQL-Export schreiben; ein unvollständiger Lauf erhält absichtlich kein COMMIT.
    $sqlDir = dirname($sqlFile);
    if (!is_dir($sqlDir) && !@mkdir($sqlDir, 0775, true) && !is_dir($sqlDir)) {
        mdAddStep($logMd, 'FEHLER: SQL-Exportverzeichnis konnte nicht angelegt werden: ' . $sqlDir);
    } else {
        $sqlOutput = [
            '-- Generiert von event_sync.php am ' . date('Y-m-d H:i:s'),
            '-- Die event-Tabelle wurde vom Skript nicht verändert.',
            'SET NAMES utf8mb4;',
            'START TRANSACTION;',
            '',
        ];
        $sqlOutput = array_merge($sqlOutput, $sqlStatements);
        $sqlOutput[] = '';
        $sqlOutput[] = $syncSucceeded ? 'COMMIT;' : '-- Export unvollständig; vor Ausführung prüfen.';
        if (@file_put_contents($sqlFile, implode("\n", $sqlOutput) . "\n", LOCK_EX) === false) {
            mdAddStep($logMd, 'FEHLER: SQL-Export konnte nicht geschrieben werden: ' . $sqlFile);
        } else {
            mdAddStep($logMd, 'SQL-Export geschrieben: ' . $sqlFile . ' (' . count($sqlStatements) . ' INSERTs)');
        }
    }

    mdAdd($logMd, '');
    mdAdd($logMd, '## Abschluss');
    mdAdd($logMd, '');
    mdAdd($logMd, '| Feld | Wert |');
    mdAdd($logMd, '|---|---|');
    mdAdd($logMd, '| Ende | ' . mdEsc($scriptEnd) . ' |');
    mdAdd($logMd, '| Dauer in Sekunden | ' . mdEsc($duration) . ' |');
    mdAdd($logMd, '| Importierte Events | ' . mdEsc($cnt) . ' |');
    mdAdd($logMd, '| Letzte interne ID | ' . mdEsc($id) . ' |');

    // Verzeichnis sicherstellen
    $logDir = dirname($logFile);
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }

    // Markdown-Log schreiben
    $finalLog = implode("\n", $logMd) . "\n";
    @file_put_contents($logFile, $finalLog);

    if (isset($dbNav) && $dbNav) {
        mysqli_close($dbNav);
    }
    if (isset($dbAdapter) && $dbAdapter) {
        mysqli_close($dbAdapter);
    }
}
