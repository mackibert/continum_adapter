<?php
// Standalone HostEurope-Bootstrap: keine paths.php- oder helper/connect.php-Abhängigkeit.
mysqli_report(MYSQLI_REPORT_OFF);

function eventDumpEnv(string $key, string $default = ''): string
{
    $value = getenv($key);
    if (is_string($value) && $value !== '') return $value;
    foreach ([($_ENV[$key] ?? null), ($_SERVER[$key] ?? null), ($GLOBALS['env'][$key] ?? null)] as $candidate) {
        if (is_string($candidate) && $candidate !== '') return $candidate;
    }
    return $default;
}

function eventDumpLoadEnvFile(string $file): bool
{
    if (!is_readable($file)) return false;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (str_starts_with($line, 'export ')) $line = substr($line, 7);
        $separator = strpos($line, '=');
        if ($separator === false) continue;
        $key = trim(substr($line, 0, $separator));
        $value = trim(substr($line, $separator + 1));
        $existingValue = getenv($key);
        if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key)
            || (is_string($existingValue) && $existingValue !== '')) continue;
        if (strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"')
            || ($value[0] === "'" && substr($value, -1) === "'"))) {
            $value = substr($value, 1, -1);
        }
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
    return true;
}

function eventDumpDatabaseConfigAvailable(): bool
{
    foreach (['HOST', 'NAME', 'USER', 'PASS'] as $suffix) {
        if (eventDumpEnv('DB_' . $suffix . '_kis') === '') return false;
    }
    return true;
}

function eventDumpConnect(string $prefix): mysqli
{
    $host = eventDumpEnv('DB_HOST_' . $prefix);
    $name = eventDumpEnv('DB_NAME_' . $prefix);
    $user = eventDumpEnv('DB_USER_' . $prefix);
    $password = eventDumpEnv('DB_PASS_' . $prefix);
    $port = (int)eventDumpEnv('DB_PORT_' . $prefix, '3306');
    $connection = @mysqli_connect($host, $user, $password, $name, $port);
    if (!$connection) throw new RuntimeException('Verbindung zur Datenbank DB_' . $prefix . ' fehlgeschlagen.');
    if (!mysqli_set_charset($connection, 'utf8mb4')) {
        mysqli_close($connection);
        throw new RuntimeException('Zeichensatz für DB_' . $prefix . ' konnte nicht gesetzt werden.');
    }
    return $connection;
}

try {
    $envFile = eventDumpEnv('EVENT_DUMP_ENV_FILE');
    $envCandidates = array_filter([
        $envFile,
        __DIR__ . '/../.env',
        __DIR__ . '/.env',
        '/data/app/vhosts/adapter/_/topics/.env',
        '/data/app/vhosts/adapter/.env',
    ]);
    foreach (array_unique($envCandidates) as $candidate) {
        eventDumpLoadEnvFile($candidate);
    }
    if (!eventDumpDatabaseConfigAvailable()) {
        throw new RuntimeException('DB_HOST_kis, DB_NAME_kis, DB_USER_kis und DB_PASS_kis müssen gesetzt sein.');
    }
    $dbNav = eventDumpConnect('kis');
    // Legacy-Name wird ausschließlich als Handle-Alias für SQL-Escapes verwendet.
    $dbAdapter = $dbNav;
} catch (Throwable $error) {
    error_log('Event dump standalone bootstrap failed: ' . get_class($error));
    http_response_code(503);
    exit('Event-Export kann nicht starten: HostEurope-Konfiguration oder Datenbankverbindung prüfen.');
}

$debug = 0;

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
$eventRecords = [];
$exportComplete = false;
$apiTransferSucceeded = false;
$runId = bin2hex(random_bytes(16));
$rfEventsHttp = 0;
$rfEventsDescription = 'Event-Übertragung wurde nicht gestartet.';
$rfApiBase = rtrim(eventDumpEnv('RF_API_BASE_URL'), '/');
$rfToken = trim(eventDumpEnv('RF_API_TOKEN'));
$rfEventsUrl = eventDumpEnv('RF_EVENTS_URL', $rfApiBase !== '' ? $rfApiBase . '/rf_events' : '');
$rfStatusUrl = eventDumpEnv('RF_STATUS_URL', $rfApiBase !== '' ? $rfApiBase . '/rf_status' : '');

$logFile = '/data/app/vhosts/adapter/_/topics/nav_sync_neu/event_sync.md';
$sqlFile = '/data/app/vhosts/adapter/_/topics/nav_sync_neu/event_sync.sql';
$logMd   = [];
$scriptStartTs = microtime(true);
$scriptStart = date('Y-m-d H:i:s');

$message .= "==========================================\n";
$message .= "Event-Catcher\n";
$message .= "------------------------------------------\n";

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

function rfPostJson(string $url, string $token, array $payload): array
{
    if ($url === '' || $token === '') {
        $missing = [];
        if ($url === '') $missing[] = 'RF_API_BASE_URL (oder RF_EVENTS_URL)';
        if ($token === '') $missing[] = 'RF_API_TOKEN';
        return ['status' => 503, 'error' => 'Host-Konfiguration unvollständig: ' . implode(' und ', $missing) . ' fehlt.', 'body' => ''];
    }
    if (!function_exists('curl_init')) return ['status' => 503, 'error' => 'PHP-cURL ist nicht verfügbar.', 'body' => ''];
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true))) {
        return ['status' => 503, 'error' => 'RESTful-Services-URL muss HTTPS verwenden.', 'body' => ''];
    }

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json; charset=utf-8',
            'Authorization: Bearer ' . $token,
            'X-RF-Token: ' . $token,
        ],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 120,
    ]);
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = $body === false ? curl_error($curl) : '';
    unset($curl);
    return ['status' => $status ?: 503, 'error' => $error, 'body' => is_string($body) ? $body : ''];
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
mdAdd($logMd, '| Run-ID | `' . mdEsc($runId) . '` |');
mdAdd($logMd, '| Herzwochen-Modus | ' . ($herzwochen ? 'true' : 'false') . ' |');
mdAdd($logMd, '| Ziel-Logdatei | `' . mdEsc($logFile) . '` |');
mdAdd($logMd, '');

try {
    // Zeichensätze sauber setzen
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
    $loopRows = 0;
    $skippedRows = [];
    $sourceEventIds = [];

    mdAddStep($logMd, 'Quelldaten gelesen: ' . $selectedRows . ' Zeilen aus `termineDHS`');
    mdAddStep($logMd, 'COUNT-CHECK: SQL-Treffer=' . $selectedRows . '; starte Zeilenverarbeitung.');

    mdAdd($logMd, '## Importierte Events');
    mdAdd($logMd, '');
    mdAdd($logMd, '| # | Event-ID | Datum extern | Datum intern | PLZ | Ort | Thema | Rahmen |');
    mdAdd($logMd, '|---:|---:|---|---|---|---|---|---|');

    foreach ($result as $row) {
        $loopRows++;
        if (!isset($row)) {
            $skippedRows[] = $loopRows;
            continue;
        }

        $sourceEventIds[] = (string)($row['termineDHS_ID'] ?? 'MISSING_ID');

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

        $eventRecord = [
            'id' => $id,
            'clean' => $clean,
            'event_id' => (int)$row['termineDHS_ID'] + 100,
            'topic' => (string)$row['termineDHS_kategorie'],
            'date_intern' => $datumIntern,
            'date_extern' => $targetDate,
            'time' => $time,
            'address' => (string)$row['termineDHS_strasse'],
            'zipcode' => (string)$row['termineDHS_plz'],
            'city' => (string)$row['termineDHS_ort'],
            'location' => $location,
            'frame' => $frame,
            'description' => (string)$row['termineDHS_beschreibung'],
        ];
        for ($speakerIndex = 1; $speakerIndex <= 10; $speakerIndex++) {
            $eventRecord['speaker_' . $speakerIndex] = (string)$row['termineDHS_referent' . $speakerIndex . '_name'];
            $eventRecord['address_' . $speakerIndex] = (string)$row['termineDHS_referent' . $speakerIndex . '_adresse'];
            $eventRecord['topic_' . $speakerIndex] = (string)$row['termineDHS_referent' . $speakerIndex . '_thema'];
        }
        $eventRecord['leadx'] = (string)$row['termineDHS_leitung_name'];
        $eventRecord['thema'] = (string)$row['termineDHS_thema'];
        $eventRecord['memberid'] = (string)$row['termineDHS_melder_kdnr'];
        $eventRecord['organizer'] = (string)$row['termineDHS_veranstalter'];
        $eventRecord['actions'] = $actions;
        $eventRecords[] = $eventRecord;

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

    $payloadRows = count($eventRecords);
    $sqlRows = count($sqlStatements);
    $stageSummary = 'COUNT-CHECK: SQL=' . $selectedRows . ', foreach=' . $loopRows
        . ', skipped=' . count($skippedRows) . ', events=' . $payloadRows
        . ', SQL-Audit=' . $sqlRows . ', counter=' . $cnt . '.';
    mdAddStep($logMd, $stageSummary);
    $message .= $stageSummary . "\n";
    if ($skippedRows !== []) {
        mdAddStep($logMd, 'SKIPPED foreach positions: ' . implode(',', $skippedRows));
    }
    if ($selectedRows !== $loopRows || $loopRows !== $payloadRows || $payloadRows !== $sqlRows || $sqlRows !== $cnt) {
        mdAddStep($logMd, 'COUNT-MISMATCH source IDs: ' . implode(',', $sourceEventIds));
    }

    //////////////////////////////
    $message .= "SQL-Export vorbereitet; Push an Adapter wird ausgeführt\n";
    mdAddStep($logMd, 'Event-INSERTs in SQL-Datei gesammelt; starte POST /rf_events');
    $exportComplete = true;

    $eventPush = rfPostJson($rfEventsUrl, $rfToken, [
        'run_id' => $runId,
        'source' => 'event_dump.php',
        'events' => $eventRecords,
    ]);
    $rfEventsHttp = $eventPush['status'];
    $eventResponse = json_decode($eventPush['body'], true);
    if ($eventPush['error'] !== '' || $rfEventsHttp < 200 || $rfEventsHttp >= 300 || !is_array($eventResponse) || ($eventResponse['ok'] ?? false) !== true) {
        $reason = $eventPush['error'] !== '' ? $eventPush['error'] : ($eventResponse['error'] ?? ('HTTP ' . $rfEventsHttp));
        $rfEventsDescription = 'Fehler beim Übertragen von ' . count($eventRecords) . ' Events: ' . mb_substr((string)$reason, 0, 700);
        mdAddStep($logMd, $rfEventsDescription);
        throw new RuntimeException($rfEventsDescription);
    }

    $runId = (string)($eventResponse['run_id'] ?? $runId);
    $apiReceived = isset($eventResponse['received']) ? (int)$eventResponse['received'] : null;
    $adapterCountSummary = 'COUNT-CHECK Adapter received=' . ($apiReceived === null ? 'missing' : $apiReceived)
        . '; POST events=' . count($eventRecords) . '; HTTP=' . $rfEventsHttp . '.';
    mdAddStep($logMd, $adapterCountSummary);
    $message .= $adapterCountSummary . "\n";
    if ($apiReceived !== null && $apiReceived !== count($eventRecords)) {
        mdAddStep($logMd, 'COUNT-MISMATCH Adapter received count differs from POST payload.');
        $message .= "COUNT-MISMATCH: Adapter-Anzahl weicht von der POST-Payload ab.\n";
    }
    $apiTransferSucceeded = true;
    $rfEventsDescription = count($eventRecords) . ' Events erfolgreich an den Adapter übertragen (Run ' . $runId . ').';
    $message .= $rfEventsDescription . "\n";
    mdAddStep($logMd, $rfEventsDescription . ' HTTP ' . $rfEventsHttp);

    echo nl2br($message);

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
    mdAddStep($logMd, $exportComplete ? 'Adapter-Push fehlgeschlagen; vollständiger SQL-Fallback bleibt verfügbar.' : 'Exportlauf vor Fertigstellung abgebrochen; Datenbank unverändert');
    mdAdd($logMd, '');
    mdAdd($logMd, '```text');
    mdAdd($logMd, $e->getMessage());
    mdAdd($logMd, '```');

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
        $sqlOutput[] = $exportComplete ? 'COMMIT;' : '-- Export unvollständig; vor Ausführung prüfen.';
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
    if (!$apiTransferSucceeded && $rfEventsHttp < 400) $rfEventsHttp = 500;
    $statusDescription = $rfEventsDescription;
    if (!$exportComplete && isset($e) && $e instanceof Throwable) {
        $statusDescription = 'Event-Sync fehlgeschlagen: ' . mb_substr($e->getMessage(), 0, 700);
    }
    $statusResult = rfPostJson($rfStatusUrl, $rfToken, [
        'timestamp' => gmdate(DATE_ATOM),
        'used_endpoint' => '/rf_events',
        'status' => $rfEventsHttp >= 100 && $rfEventsHttp <= 599 ? $rfEventsHttp : 500,
        'description' => $statusDescription . ' Anzahl Events: ' . count($eventRecords) . '.',
        'run_id' => $runId,
    ]);
    mdAddStep($logMd, 'Abschlussstatus an /rf_status: HTTP ' . $statusResult['status']
        . ($statusResult['error'] !== '' ? ' — ' . $statusResult['error'] : ''));
    $finalLog = implode("\n", $logMd) . "\n";
    @file_put_contents($logFile, $finalLog);

    if (isset($dbNav) && $dbNav) {
        mysqli_close($dbNav);
    }
}
