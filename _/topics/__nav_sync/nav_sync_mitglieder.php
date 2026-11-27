<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');
@ini_set('memory_limit', '512M'); // optional etwas anheben

/**
 * Konfiguration
 */
$baseDir     = __DIR__;
$versionFile = $baseDir . '/version.php';

// DB Hosteurope (Quelle)
$srcDsn  = 'mysql:host=vwp3955.webpack.hosteurope.de;dbname=db1015006-2;charset=utf8mb4';
$srcUser = 'db1015006-z2wei';
$srcPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NAV_SYNC_MITGLIEDER_PHP_350C3F3E_SRCPASS_1');

// DB Continum (Ziel)
$dstDsn  = 'mysql:host=app01-live;dbname=DHSADAPTER_TEST;charset=utf8mb4';
$dstUser = 'DHSADAPTER_TEST_dbu_1';
$dstPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NAV_SYNC_MITGLIEDER_PHP_350C3F3E_DSTPASS_1');

// Name der Quelltabelle auf Hosteurope
$sourceTableName = 'mitgliederliste';

// Spaltenliste aus mitgliederliste (mit Leerzeichen!)
$mitgliederColumns = [
    'No_',
    'Name',
    'Name 2',
    'Address',
    'Address 2',
    'City',
    'Phone No_',
    'Country_Region Code',
    'Post Code',
    'E-Mail',
    'First Name',
    'Middle Name',
    'Surname',
    'Job Title',
    'Salutation Code',
    'Address Status Code',
];

/**
 * Mapping mitgliederliste -> user_playground
 * (Status wird aus Address Status Code befüllt)
 */
$fieldMap = [
    'No_'                 => 'id',
    'City'                => 'city',
    'E-Mail'              => 'email',
    'First Name'          => 'firstname',
    'Surname'             => 'lastname',
    'Salutation Code'     => 'salutation',
    'Address Status Code' => 'status',
    'Address'             => 'street',
    'Job Title'           => 'title',
    'Country_Region Code' => 'country',
];

/**
 * Helper: Markdown-Logging
 */
function sync_log($fh, string $text): void {
    fwrite($fh, $text . "\n");
}

/**
 * Helper: History in user_history eintragen
 */
function log_user_history(PDO $pdo, string $email, string $activity): void {
    $sql = "
        INSERT INTO `user_history` (`email`, `timestamp`, `action`, `activity`)
        VALUES (:email, NOW(), :action, :activity)
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':email'    => $email,
        ':action'   => 'changed by nav_sync',
        ':activity' => $activity,
    ]);
}

/**
 * Helper: Wert aus Row holen (falls Spalte existiert)
 */
function get_col(array $row, string $col): ?string {
    return array_key_exists($col, $row)
        ? ($row[$col] !== null ? (string)$row[$col] : null)
        : null;
}

/**
 * Helper: passenden user_playground-Datensatz finden
 * Reihenfolge:
 * 1) id (No_ -> id)
 * 2) email
 * 3) First Name + Surname + Address + City
 */
function find_user_playground(PDO $pdo, ?string $no, ?string $email, ?string $firstname, ?string $surname, ?string $address, ?string $city): ?array
{
    // 1) Matching über id
    if ($no !== null && $no !== '') {
        $stmt = $pdo->prepare("SELECT * FROM `user_playground` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $no]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
    }

    // 2) Matching über email
    if ($email !== null && $email !== '') {
        $stmt = $pdo->prepare("SELECT * FROM `user_playground` WHERE `email` = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
    }

    // 3) Matching über Name + Adresse
    if ($firstname && $surname && $address && $city) {
        $stmt = $pdo->prepare("
            SELECT * FROM `user_playground`
            WHERE `firstname` = :fn
              AND `lastname`  = :ln
              AND `street`    = :street
              AND `city`      = :city
            LIMIT 1
        ");
        $stmt->execute([
            ':fn'     => $firstname,
            ':ln'     => $surname,
            ':street' => $address,
            ':city'   => $city,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
    }

    return null;
}

try {
    /**
     * 3. Version lesen, erhöhen und speichern
     */
    if (!file_exists($versionFile)) {
        file_put_contents($versionFile, "0");
    }

    $versionStr     = trim((string)file_get_contents($versionFile));
    $currentVersion = is_numeric($versionStr) ? (int)$versionStr : 0;
    $newVersion     = $currentVersion + 1;
    $prevVersion    = $currentVersion;

    file_put_contents($versionFile, (string)$newVersion);

    // Markdown-Datei öffnen
    $syncMdPath = $baseDir . "/sync-{$newVersion}.md";
    $syncFh = fopen($syncMdPath, 'a');
    if (!$syncFh) {
        throw new RuntimeException("Konnte sync-{$newVersion}.md nicht öffnen.");
    }

    sync_log($syncFh, "# Sync Version {$newVersion}");
    sync_log($syncFh, "");
    sync_log($syncFh, "## Schritt 1 – Version");
    sync_log($syncFh, "- Alte Version: **{$currentVersion}**");
    sync_log($syncFh, "- Neue Version: **{$newVersion}**");
    sync_log($syncFh, "");

    /**
     * 1 & 2. DB-Verbindungen
     */
    $srcPdo = new PDO($srcDsn, $srcUser, $srcPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $dstPdo = new PDO($dstDsn, $dstUser, $dstPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    sync_log($syncFh, "## Schritt 2 – Datenbank-Verbindungen");
    sync_log($syncFh, "- Quelle (Hosteurope): `db1015006-2`.`{$sourceTableName}`");
    sync_log($syncFh, "- Ziel (Continum): `DHSADAPTER_TEST`");
    sync_log($syncFh, "- Verbindungen erfolgreich aufgebaut.");
    sync_log($syncFh, "");

    /**
     * 4. Kopie von mitgliederliste → Continum (mitgliederliste-{Version})
     */
    $newTableName = "mitgliederliste-{$newVersion}";

    // Struktur von Hosteurope holen
    $showCreateStmt = $srcPdo->query("SHOW CREATE TABLE `{$sourceTableName}`");
    $createRow      = $showCreateStmt->fetch();
    if (!$createRow || !isset($createRow['Create Table'])) {
        throw new RuntimeException("SHOW CREATE TABLE {$sourceTableName} fehlgeschlagen.");
    }
    $createSql = $createRow['Create Table'];

    // Tabellenname anpassen
    $createSql = preg_replace(
        '/CREATE TABLE\s+`' . preg_quote($sourceTableName, '/') . '`/i',
        'CREATE TABLE `' . $newTableName . '`',
        $createSql,
        1
    );

    // Tabelle auf Continum neu anlegen
    $dstPdo->exec("DROP TABLE IF EXISTS `{$newTableName}`");
    $dstPdo->exec($createSql);

    // Daten von Hosteurope lesen
    $colListBacktick = implode(', ', array_map(fn($c) => "`{$c}`", $mitgliederColumns));
    $selectSql = "SELECT {$colListBacktick} FROM `{$sourceTableName}`";
    $selectStmt = $srcPdo->query($selectSql);

    // Insert auf Continum vorbereiten
    $placeholders = implode(', ', array_fill(0, count($mitgliederColumns), '?'));
    $insertSql = "INSERT INTO `{$newTableName}` ({$colListBacktick}) VALUES ({$placeholders})";
    $insertStmt = $dstPdo->prepare($insertSql);

    $dstPdo->beginTransaction();
    $rowCount = 0;
    while ($row = $selectStmt->fetch()) {
        $values = [];
        foreach ($mitgliederColumns as $col) {
            $values[] = $row[$col] ?? null;
        }
        $insertStmt->execute($values);
        $rowCount++;
    }
    $dstPdo->commit();

    sync_log($syncFh, "## Schritt 3 – Kopie der Mitgliederliste angelegt");
    sync_log($syncFh, "- Neue Tabelle auf Continum: `{$newTableName}`");
    sync_log($syncFh, "- Übertragene Datensätze: **{$rowCount}**");
    sync_log($syncFh, "");

    /**
     * Prepared Statements für user_playground
     */
    // UPDATE nach uid
    $updateSetParts = [];
    foreach ($fieldMap as $srcCol => $dstCol) {
        $updateSetParts[] = "`{$dstCol}` = :{$dstCol}";
    }
    $updateSql = "UPDATE `user_playground` SET " . implode(', ', $updateSetParts) . " WHERE `uid` = :uid";
    $updateUserStmt = $dstPdo->prepare($updateSql);

    // DELETE nach uid
    $deleteSql = "DELETE FROM `user_playground` WHERE `uid` = :uid";
    $deleteUserStmt = $dstPdo->prepare($deleteSql);

    // INSERT user_playground
    $insertColsUser = array_values($fieldMap);
    $insertColsUser = array_unique(array_merge(
        $insertColsUser,
        ['username', 'userid', 'access_token', 'onetimetoken', 'source']
    ));
    $insertColListUser      = implode(', ', array_map(fn($c) => "`{$c}`", $insertColsUser));
    $insertPlaceholdersUser = implode(', ', array_map(fn($c) => ":{$c}", $insertColsUser));
    $insertUserSql = "INSERT INTO `user_playground` ({$insertColListUser}) VALUES ({$insertPlaceholdersUser})";
    $insertUserStmt = $dstPdo->prepare($insertUserSql);

    /**
     * 5–8. Differenzen berechnen + CSV + user_playground + user_history
     */
    $changedCount = 0;
    $deletedCount = 0;
    $newCount     = 0;

    $csvFh   = null;
    $csvPath = $baseDir . "/changes-{$newVersion}.csv";

    if ($prevVersion > 0) {
        $prevTableName = "mitgliederliste-{$prevVersion}";

        // existiert die vorige Version?
        $checkStmt = $dstPdo->prepare("SHOW TABLES LIKE :t");
        $checkStmt->execute([':t' => $prevTableName]);
        $existsPrev = (bool)$checkStmt->fetchColumn();

        if ($existsPrev) {
            sync_log($syncFh, "## Schritt 4 – Differenzen zwischen Version {$prevVersion} und {$newVersion}");
            sync_log($syncFh, "- Alte Tabelle: `{$prevTableName}`");
            sync_log($syncFh, "- Neue Tabelle: `{$newTableName}`");
            sync_log($syncFh, "");

            // Spaltenlisten mit Aliases
            $colListPrevAliased = implode(', ', array_map(
                fn($c) => "p.`{$c}` AS `{$c}`",
                $mitgliederColumns
            ));
            $colListNewAliased = implode(', ', array_map(
                fn($c) => "n.`{$c}` AS `{$c}`",
                $mitgliederColumns
            ));

            // WHERE-Bedingung für geänderte Datensätze (alle Spalten außer No_)
            $diffConditions = [];
            foreach ($mitgliederColumns as $col) {
                if ($col === 'No_') {
                    continue;
                }
                $diffConditions[] = "COALESCE(n.`{$col}`, '') <> COALESCE(p.`{$col}`, '')";
            }
            $diffWhere = implode(' OR ', $diffConditions);

            // ggf. CSV öffnen + Header (change_type + alle Spalten)
            $ensureCsv = function () use (&$csvFh, $csvPath, $mitgliederColumns) {
                if ($csvFh === null) {
                    $csvFh = fopen($csvPath, 'w');
                    if (!$csvFh) {
                        throw new RuntimeException("Konnte {$csvPath} nicht öffnen.");
                    }
                    $header = array_merge(['change_type'], $mitgliederColumns);
                    fputcsv($csvFh, $header, ',', '"', '\\');
                }
            };

            /**
             * 5a. Geänderte Datensätze
             */
            if ($diffWhere !== '') {
                $diffChangedSql = "
                    SELECT n.`No_`
                    FROM `{$newTableName}` n
                    JOIN `{$prevTableName}` p ON n.`No_` = p.`No_`
                    WHERE {$diffWhere}
                ";
                $diffChangedStmt = $dstPdo->query($diffChangedSql);

                // Einzelne Rows nachladen
                $prevRowStmt = $dstPdo->prepare("SELECT {$colListBacktick} FROM `{$prevTableName}` WHERE `No_` = :no");
                $newRowStmt  = $dstPdo->prepare("SELECT {$colListBacktick} FROM `{$newTableName}` WHERE `No_` = :no");

                while ($rowId = $diffChangedStmt->fetch()) {
                    $no = $rowId['No_'];

                    $prevRowStmt->execute([':no' => $no]);
                    $oldRow = $prevRowStmt->fetch() ?: [];
                    $newRowStmt->execute([':no' => $no]);
                    $newRow = $newRowStmt->fetch() ?: [];

                    // Felddiffs bestimmen
                    $changes = [];
                    foreach ($mitgliederColumns as $col) {
                        $oldVal = get_col($oldRow, $col) ?? '';
                        $newVal = get_col($newRow, $col) ?? '';
                        if ($oldVal !== $newVal) {
                            $changes[$col] = [
                                'old' => $oldVal,
                                'new' => $newVal,
                            ];
                        }
                    }
                    if (empty($changes)) {
                        continue;
                    }

                    // CSV schreiben
                    $ensureCsv();
                    $csvRow = ['changed'];
                    foreach ($mitgliederColumns as $col) {
                        $csvRow[] = get_col($newRow, $col);
                    }
                    fputcsv($csvFh, $csvRow, ',', '"', '\\');

                    // 6. user_playground updaten
                    $noVal        = get_col($newRow, 'No_');
                    $emailVal     = get_col($newRow, 'E-Mail') ?? get_col($oldRow, 'E-Mail');
                    $firstNameVal = get_col($newRow, 'First Name') ?? get_col($oldRow, 'First Name');
                    $surnameVal   = get_col($newRow, 'Surname') ?? get_col($oldRow, 'Surname');
                    $addressVal   = get_col($newRow, 'Address') ?? get_col($oldRow, 'Address');
                    $cityVal      = get_col($newRow, 'City') ?? get_col($oldRow, 'City');

                    $userRow = find_user_playground(
                        $dstPdo,
                        $noVal,
                        $emailVal,
                        $firstNameVal,
                        $surnameVal,
                        $addressVal,
                        $cityVal
                    );

                    if ($userRow !== null) {
                        // UPDATE user_playground
                        $params = [];
                        foreach ($fieldMap as $srcCol => $dstCol) {
                            $params[":{$dstCol}"] = get_col($newRow, $srcCol);
                        }
                        $params[':uid'] = $userRow['uid'];

                        $updateUserStmt->execute($params);

                        // History-Text
                        $changesTexts = [];
                        foreach ($changes as $field => $values) {
                            if (!array_key_exists($field, $fieldMap)) {
                                continue; // nur gemappte Felder loggen
                            }
                            $changesTexts[] = "{$field}: '{$values['old']}' -> '{$values['new']}'";
                        }

                        $emailForHistory = $emailVal ?? ($userRow['email'] ?? '');
                        $activity = "Updated user_playground (uid={$userRow['uid']}, id={$userRow['id']}) "
                                  . "für mitgliederliste.No_={$noVal}. Changes: " . implode('; ', $changesTexts);
                        log_user_history($dstPdo, $emailForHistory, $activity);

                        sync_log($syncFh, "- UPDATE user_playground uid={$userRow['uid']} (id={$userRow['id']}), No_={$noVal}, Änderungen: " . implode('; ', $changesTexts));
                    } else {
                        // Kein passender Datensatz → wie "neu" anlegen
                        $emailForNew = $emailVal ?? '';
                        if ($emailForNew !== '') {
                            $insertParams = [];
                            foreach ($fieldMap as $srcCol => $dstCol) {
                                $insertParams[":{$dstCol}"] = get_col($newRow, $srcCol);
                            }
                            $insertParams[':username']     = $emailForNew;
                            $insertParams[':userid']       = $emailForNew;
                            $insertParams[':access_token'] = md5($emailForNew);
                            $insertParams[':onetimetoken'] = md5($emailForNew);
                            $insertParams[':source']       = 'dhs: created by nav_sync';

                            foreach ($insertColsUser as $col) {
                                $key = ":{$col}";
                                if (!array_key_exists($key, $insertParams)) {
                                    $insertParams[$key] = null;
                                }
                            }

                            $insertUserStmt->execute($insertParams);
                            $newUid = (int)$dstPdo->lastInsertId();

                            $activityParts = [];
                            foreach ($fieldMap as $srcCol => $dstCol) {
                                $activityParts[] = "{$dstCol}='" . (get_col($newRow, $srcCol) ?? '') . "'";
                            }
                            $activityParts[] = "username='{$emailForNew}'";
                            $activityParts[] = "userid='{$emailForNew}'";
                            $activityParts[] = "source='dhs: created by nav_sync'";

                            $activity = "Inserted new user_playground (uid={$newUid}) "
                                      . "für geänderten Datensatz No_={$noVal}, da kein bestehender Benutzer gefunden wurde. "
                                      . "Data: " . implode(', ', $activityParts);
                            log_user_history($dstPdo, $emailForNew, $activity);

                            sync_log($syncFh, "- INSERT user_playground uid={$newUid}, No_={$noVal}, weil kein passender Datensatz gefunden wurde.");
                        } else {
                            sync_log($syncFh, "- WARNUNG: Geänderter Datensatz No_={$noVal}, aber kein user_playground (und keine E-Mail) gefunden.");
                        }
                    }

                    $changedCount++;
                }
            }

            /**
             * 5b. Gelöschte Datensätze (in prev, nicht in new)
             */
            $deletedSql = "
                SELECT {$colListPrevAliased}
                FROM `{$prevTableName}` p
                LEFT JOIN `{$newTableName}` n ON p.`No_` = n.`No_`
                WHERE n.`No_` IS NULL
            ";
            $deletedStmt = $dstPdo->query($deletedSql);

            while ($oldRow = $deletedStmt->fetch()) {
                $noVal    = get_col($oldRow, 'No_') ?? '';
                $emailVal = get_col($oldRow, 'E-Mail') ?? '';

                // In CSV schreiben
                $ensureCsv();
                $csvRow = ['deleted'];
                foreach ($mitgliederColumns as $col) {
                    $csvRow[] = get_col($oldRow, $col);
                }
                fputcsv($csvFh, $csvRow, ',', '"', '\\');

                // 7. user_playground löschen
                $firstNameVal = get_col($oldRow, 'First Name');
                $surnameVal   = get_col($oldRow, 'Surname');
                $addressVal   = get_col($oldRow, 'Address');
                $cityVal      = get_col($oldRow, 'City');

                $userRow = find_user_playground(
                    $dstPdo,
                    $noVal,
                    $emailVal,
                    $firstNameVal,
                    $surnameVal,
                    $addressVal,
                    $cityVal
                );

                if ($userRow !== null) {
                    $deleteUserStmt->execute([':uid' => $userRow['uid']]);

                    // Originaldaten als Activity
                    $oldDataParts = [];
                    foreach ($mitgliederColumns as $col) {
                        $oldDataParts[] = "{$col}='" . (get_col($oldRow, $col) ?? '') . "'";
                    }
                    $activity = "Deleted user_playground (uid={$userRow['uid']}, id={$userRow['id']}) "
                              . "für No_={$noVal}. Original data: " . implode(', ', $oldDataParts);
                    $emailForHistory = $emailVal ?: ($userRow['email'] ?? '');
                    log_user_history($dstPdo, $emailForHistory, $activity);

                    sync_log($syncFh, "- DELETE user_playground uid={$userRow['uid']} (id={$userRow['id']}), No_={$noVal}, Originaldaten in user_history protokolliert.");
                } else {
                    sync_log($syncFh, "- INFO: Datensatz No_={$noVal} wurde in mitgliederliste gelöscht, aber kein passender user_playground gefunden.");
                }

                $deletedCount++;
            }

            /**
             * 5c. Neue Datensätze (in new, nicht in prev)
             */
            $newSql = "
                SELECT {$colListNewAliased}
                FROM `{$newTableName}` n
                LEFT JOIN `{$prevTableName}` p ON n.`No_` = p.`No_`
                WHERE p.`No_` IS NULL
            ";
            $newStmt = $dstPdo->query($newSql);

            while ($newRow = $newStmt->fetch()) {
                $noVal    = get_col($newRow, 'No_') ?? '';
                $emailVal = get_col($newRow, 'E-Mail') ?? '';

                // CSV
                $ensureCsv();
                $csvRow = ['new'];
                foreach ($mitgliederColumns as $col) {
                    $csvRow[] = get_col($newRow, $col);
                }
                fputcsv($csvFh, $csvRow, ',', '"', '\\');

                // 8. user_playground anlegen
                if ($emailVal === null || $emailVal === '') {
                    sync_log($syncFh, "- WARNUNG: Neuer Datensatz No_={$noVal}, fehlende E-Mail in user_playground mit dummy gefüllt.");
               	    $emailVal = "E-Mail-Adresse fehlt";
		 } 
		//else {
	            $insertParams = [];
	            foreach ($fieldMap as $srcCol => $dstCol) {
	                $insertParams[":{$dstCol}"] = get_col($newRow, $srcCol);
                    }

                    $insertParams[':username']     = $emailVal;
                    $insertParams[':userid']       = $emailVal;
                    $insertParams[':access_token'] = md5($emailVal);
                    $insertParams[':onetimetoken'] = md5($emailVal);
                    $insertParams[':source']       = 'dhs: created by nav_sync';

                    foreach ($insertColsUser as $col) {
                        $key = ":{$col}";
                        if (!array_key_exists($key, $insertParams)) {
                            $insertParams[$key] = null;
                        }
                    }

                    $insertUserStmt->execute($insertParams);
                    $newUid = (int)$dstPdo->lastInsertId();

                    $activityParts = [];
                    foreach ($fieldMap as $srcCol => $dstCol) {
                        $activityParts[] = "{$dstCol}='" . (get_col($newRow, $srcCol) ?? '') . "'";
                    }
                    $activityParts[] = "username='{$emailVal}'";
                    $activityParts[] = "userid='{$emailVal}'";
                    $activityParts[] = "source='dhs: created by nav_sync'";

                    $activity = "Inserted new user_playground (uid={$newUid}, id={$noVal}) "
                              . "für No_={$noVal}. Data: " . implode(', ', $activityParts);
                    log_user_history($dstPdo, $emailVal, $activity);

                    sync_log($syncFh, "- INSERT user_playground uid={$newUid}, id={$noVal}, neuer Benutzer aus mitgliederliste angelegt.");
             //   }

                $newCount++;
            }

            if ($csvFh !== null) {
                fclose($csvFh);
                sync_log($syncFh, "## Schritt 5 – CSV mit Differenzen");
                sync_log($syncFh, "- Datei: `changes-{$newVersion}.csv`");
            } else {
                sync_log($syncFh, "## Schritt 5 – CSV mit Differenzen");
                sync_log($syncFh, "- Keine Unterschiede, CSV nicht erstellt.");
            }

            sync_log($syncFh, "## Schritt 6 – Zusammenfassung");
            sync_log($syncFh, "- Geänderte Datensätze: **{$changedCount}**");
            sync_log($syncFh, "- Gelöschte Datensätze: **{$deletedCount}**");
            sync_log($syncFh, "- Neue Datensätze: **{$newCount}**");
            sync_log($syncFh, "");

        } else {
            sync_log($syncFh, "## Schritt 4 – Differenzen");
            sync_log($syncFh, "- Vorherige Tabelle `{$prevTableName}` existiert nicht – keine Diffs.");
            sync_log($syncFh, "");
        }
    } else {
        sync_log($syncFh, "## Schritt 4 – Differenzen");
        sync_log($syncFh, "- Keine vorherige Version vorhanden (Version 0).");
        sync_log($syncFh, "- Nur Kopie der aktuellen mitgliederliste angelegt, keine Sync-Operationen.");
        sync_log($syncFh, "");
    }

    fclose($syncFh);

    echo "Sync Version {$newVersion} erfolgreich abgeschlossen.\n";
    echo "Markdown: {$syncMdPath}\n";
    if (file_exists($csvPath)) {
        echo "Changes CSV: {$csvPath}\n";
    }

} catch (Throwable $e) {
    if (isset($syncFh) && is_resource($syncFh)) {
        sync_log($syncFh, "## Fehler");
        sync_log($syncFh, "- " . $e->getMessage());
        sync_log($syncFh, "");
        fclose($syncFh);
    }

    echo "Fehler beim Sync: " . $e->getMessage() . "\n";
    exit(1);
}
