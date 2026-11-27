<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');
@ini_set('memory_limit', '512M');

// Basis-Includes
require_once __DIR__ . '/../env_loader.php';
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';

$targetDB = "stage";  // stage | live | old

echo "1.0.7-hotfix " . $targetDB . "\n";

/**
 * Konfiguration
 */
$baseDir     = __DIR__;
$versionFile = $baseDir . '/version.php';

// HOTFIX: Schritt 5.1 standardmaessig deaktivieren, um haengende Row-Updates zu vermeiden.
$enableZipReconcileStep = false;
$zipReconcileMode = 'join'; // 'join' | 'row'
// HOTFIX: Schritt 9 standardmaessig deaktivieren, um Hänger durch grosse fetchAll()-Mengen zu vermeiden.
$enableAddressReconcileStep = false;

// DB Hosteurope (Quelle) — Credentials aus zentraler .env
$srcDsn  = 'mysql:host=' . dhsCfg('DB_NAV_HOST') . ';dbname=' . dhsCfg('DB_NAV_NAME') . ';charset=utf8mb4';
$srcUser = dhsCfg('DB_NAV_USER');
$srcPass = dhsCfg('DB_NAV_PASS');

// DB Continum (Ziel) — Credentials aus zentraler .env
if ($targetDB === "stage") {
    $dstDsn  = 'mysql:host=' . dhsCfg('DB_ADAPTER_HOST') . ';dbname=' . dhsCfg('DB_ADAPTER_NAME') . ';charset=utf8mb4';
    $dstUser = dhsCfg('DB_ADAPTER_USER');
    $dstPass = dhsCfg('DB_ADAPTER_PASS');
} elseif ($targetDB === "old") {
    $dstDsn  = 'mysql:host=' . dhsCfg('DB_TEST_HOST') . ';dbname=' . dhsCfg('DB_TEST_NAME') . ';charset=utf8mb4';
    $dstUser = dhsCfg('DB_TEST_USER');
    $dstPass = dhsCfg('DB_TEST_PASS');
} else {
    $dstDsn  = 'mysql:host=' . dhsCfg('DB_LIVE_HOST') . ';dbname=' . dhsCfg('DB_LIVE_NAME') . ';charset=utf8mb4';
    $dstUser = dhsCfg('DB_LIVE_USER');
    $dstPass = dhsCfg('DB_LIVE_PASS');
}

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
 * Mapping mitgliederliste -> user
 */
$fieldMap = [
    'No_'                 => 'id',
    'City'                => 'city',
    'E-Mail'              => 'email',
    'First Name'          => 'firstname',
    'Surname'             => 'lastname',
    'Salutation Code'     => 'salutation',
    'Address Status Code' => 'status',
    'Address 2'           => 'street',
    'Job Title'           => 'title',
    'Country_Region Code' => 'country',
    'Post Code'           => 'zipcode',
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
        ':email'    => trim($email),
        ':action'   => 'changed by nav_sync',
        ':activity' => $activity,
    ]);
}

/**
 * Helper: Änderungen in useractions loggen (Best Effort)
 */
function log_user_action(PDO $pdo, ?string $email, string $action, string $details): void {
    try {
        $sql = "
            INSERT INTO `useractions` (`email`, `timestamp`, `action`, `details`)
            VALUES (:email, NOW(), :action, :details)
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':email'   => $email ? trim($email) : '',
            ':action'  => $action,
            ':details' => $details,
        ]);
    } catch (Throwable $e) {
        return;
    }
}

/**
 * Helper: Wert aus Row holen
 */
function get_col(array $row, string $col): ?string {
    if (!array_key_exists($col, $row) || $row[$col] === null) {
        return null;
    }
    $v = trim((string)$row[$col]);
    return $v === '' ? null : $v;
}

/**
 * Helper: Anrede normalisieren
 */
function normalize_salutation(?string $value): ?string {
    if ($value === null) {
        return null;
    }

    $v = trim($value);
    if ($v === '') {
        return null;
    }

    $upper = mb_strtoupper($v, 'UTF-8');

    return match ($upper) {
        '1'                                => 'Herr',
        '2'                                => 'Frau',
        'HERR', 'HR', 'MR', 'MISTER'      => 'Herr',
        'FRAU', 'FR', 'MRS', 'MS', 'MISS' => 'Frau',
        'FAMILIE'                          => 'Familie',
        default                            => $v,
    };
}

/**
 * Helper: Land normalisieren
 */
function normalize_country(?string $value): string {
    if ($value === null) {
        return 'DE';
    }

    $v = trim($value);
    if ($v === '') {
        return 'DE';
    }

    $upper = mb_strtoupper($v, 'UTF-8');

    return match ($upper) {
        'D', 'DE', 'DEU', 'GERMANY', 'DEUTSCHLAND'                     => 'DE',
        'A', 'AT', 'AUT', 'AUSTRIA', 'ÖSTERREICH', 'OESTERREICH'      => 'AT',
        'CH', 'CHE', 'SWITZERLAND', 'SCHWEIZ'                         => 'CH',
        default                                                       => (strlen($upper) >= 2 ? $upper : 'DE'),
    };
}

/**
 * Helper: gemappte Werte transformieren
 */
function map_value(string $srcCol, ?string $value): ?string {
    return match ($srcCol) {
        'Salutation Code'     => normalize_salutation($value),
        'Country_Region Code' => normalize_country($value),
        default               => $value,
    };
}

/**
 * Helper: Adresse für Matching bestimmen
 */
function pick_address(?array $preferredRow, ?array $fallbackRow = null): ?string {
    $candidates = [
        $preferredRow ? get_col($preferredRow, 'Address 2') : null,
        $preferredRow ? get_col($preferredRow, 'Address')   : null,
        $fallbackRow  ? get_col($fallbackRow,  'Address 2') : null,
        $fallbackRow  ? get_col($fallbackRow,  'Address')   : null,
    ];

    foreach ($candidates as $candidate) {
        if ($candidate !== null && trim($candidate) !== '') {
            return trim($candidate);
        }
    }

    return null;
}

/**
 * Helper: Tabelle auf DB-Default-Charset/Collation bringen
 * WICHTIG: Nur für Sync-Tabellen verwenden, NICHT für produktive `user`.
 */
function ensure_table_collation(PDO $pdo, string $table, string $charset, string $collation, $syncFh = null): void
{
    $stmt = $pdo->prepare("
        SELECT TABLE_COLLATION
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :t
        LIMIT 1
    ");
    $stmt->execute([':t' => $table]);
    $current = $stmt->fetchColumn();

    if (!$current) {
        if ($syncFh) {
            sync_log($syncFh, "- Collation-Check: Tabelle `{$table}` nicht gefunden (übersprungen).");
        }
        return;
    }

    if ((string)$current !== (string)$collation) {
        if ($syncFh) {
            sync_log($syncFh, "- Collation-Fix: `{$table}` {$current} -> {$collation}");
        }
        $pdo->exec("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET {$charset} COLLATE {$collation}");
    } else {
        if ($syncFh) {
            sync_log($syncFh, "- Collation OK: `{$table}` = {$current}");
        }
    }
}

/**
 * HOTFIX:
 * Produktive Tabellen nur prüfen, nicht verändern.
 */
function check_table_collation(PDO $pdo, string $table, string $expectedCollation, $syncFh = null): void
{
    $stmt = $pdo->prepare("
        SELECT TABLE_COLLATION
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :t
        LIMIT 1
    ");
    $stmt->execute([':t' => $table]);
    $current = $stmt->fetchColumn();

    if ($syncFh) {
        if (!$current) {
            sync_log($syncFh, "- Collation-Check: Tabelle `{$table}` nicht gefunden.");
        } elseif ((string)$current !== (string)$expectedCollation) {
            sync_log($syncFh, "- WARNUNG: Tabelle `{$table}` hat Collation `{$current}` statt `{$expectedCollation}`. Kein Auto-ALTER im Sync.");
        } else {
            sync_log($syncFh, "- Collation OK: `{$table}` = {$current}");
        }
    }
}

/**
 * HOTFIX:
 * Sicherstellen, dass `No_` auf Sync-Tabellen indexiert ist.
 */
function ensure_index_on_no(PDO $pdo, string $table, $syncFh = null): void
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :t
          AND COLUMN_NAME = 'No_'
    ");
    $stmt->execute([':t' => $table]);
    $exists = (int)$stmt->fetchColumn() > 0;

    if ($exists) {
        if ($syncFh) {
            sync_log($syncFh, "- Index-Check: `{$table}` hat bereits einen Index auf `No_`.");
        }
        return;
    }

    $idxName = 'idx_no_sync';
    $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$idxName}` (`No_`)");
    if ($syncFh) {
        sync_log($syncFh, "- Index angelegt: `{$table}`.`{$idxName}` auf `No_`");
    }
}

/**
 * Helper: passenden user-Datensatz finden
 */
function find_user(PDO $pdo, ?string $no, ?string $email, ?string $firstname, ?string $surname, ?string $address, ?string $city, ?string $zipcode): ?array
{
    if ($no !== null && $no !== '') {
        $stmt = $pdo->prepare("SELECT * FROM `user` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $no]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
    }

    if ($email !== null && $email !== '') {
        $stmt = $pdo->prepare("SELECT * FROM `user` WHERE `email` = :email LIMIT 1");
        $stmt->execute([':email' => trim($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
    }

    if ($firstname && $surname && $address && $city && $zipcode) {
        $stmt = $pdo->prepare("
            SELECT * FROM `user`
            WHERE `firstname` = :fn
              AND `lastname`  = :ln
              AND `street`    = :street
              AND `city`      = :city
              AND `zipcode`   = :zipcode
            LIMIT 1
        ");
        $stmt->execute([
            ':fn'      => $firstname,
            ':ln'      => $surname,
            ':street'  => $address,
            ':city'    => $city,
            ':zipcode' => $zipcode,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
    }

    return null;
}

try {
    if (!file_exists($versionFile)) {
        file_put_contents($versionFile, "0");
    }

    $versionStr     = trim((string)file_get_contents($versionFile));
    $currentVersion = is_numeric($versionStr) ? (int)$versionStr : 0;
    $newVersion     = $currentVersion + 1;
    $prevVersion    = $currentVersion;

    file_put_contents($versionFile, (string)$newVersion);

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

    $srcPdo = new PDO($srcDsn, $srcUser, $srcPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $dstPdo = new PDO($dstDsn, $dstUser, $dstPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $dstCharset   = (string)$dstPdo->query("SELECT @@character_set_database")->fetchColumn();
    $dstCollation = (string)$dstPdo->query("SELECT @@collation_database")->fetchColumn();

    // PK-Spaltenname der user-Tabelle automatisch erkennen
    $pkStmt = $dstPdo->query("
        SELECT COLUMN_NAME
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME   = 'user'
          AND CONSTRAINT_NAME = 'PRIMARY'
        LIMIT 1
    ");
    $userPkCol = (string)($pkStmt->fetchColumn() ?: 'uid');
    echo "[Init] user-Tabelle PK-Spalte: `{$userPkCol}`\n";

    // Diagnose: Stichprobe user-Tabelle
    $diagStmt = $dstPdo->query("SELECT `{$userPkCol}`, `id`, `email` FROM `user` ORDER BY `{$userPkCol}` DESC LIMIT 5");
    echo "[Init] user-Tabelle Stichprobe (TOP 5 nach {$userPkCol} DESC):\n";
    foreach ($diagStmt->fetchAll(PDO::FETCH_ASSOC) as $dr) {
        echo "  {$userPkCol}={$dr[$userPkCol]}, id={$dr['id']}, email={$dr['email']}\n";
    }
    $zeroUidCount = (int)$dstPdo->query("SELECT COUNT(*) FROM `user` WHERE `{$userPkCol}` = 0 OR `{$userPkCol}` IS NULL")->fetchColumn();
    echo "[Init] user-Zeilen mit {$userPkCol}=0/NULL: {$zeroUidCount}\n";

    $engineRow = $dstPdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $userEngine = $engineRow['ENGINE'] ?? 'unknown';
    echo "[Init] user-Tabelle Storage Engine: {$userEngine}\n";

    if ($zeroUidCount > 0) {
        echo "[Init] Repair: Weise {$zeroUidCount} Zeilen mit {$userPkCol}=0 neue UIDs zu...\n";
        $dstPdo->exec("SET @__repair_uid = (SELECT COALESCE(MAX(`{$userPkCol}`), 0) FROM `user` WHERE `{$userPkCol}` > 0)");
        $repaired = $dstPdo->exec("UPDATE `user` SET `{$userPkCol}` = (@__repair_uid := @__repair_uid + 1) WHERE `{$userPkCol}` = 0 OR `{$userPkCol}` IS NULL");
        $newAutoInc = (int)$dstPdo->query("SELECT COALESCE(MAX(`{$userPkCol}`), 1) + 1 FROM `user`")->fetchColumn();
        $dstPdo->exec("ALTER TABLE `user` AUTO_INCREMENT = {$newAutoInc}");
        echo "[Init] Repair abgeschlossen: {$repaired} Zeilen korrigiert.\n";
        sync_log($syncFh, "- Repair: {$repaired} user-Zeilen hatten uid=0 und wurden mit neuen UIDs versehen.");
    }

    sync_log($syncFh, "## Schritt 2 – Datenbank-Verbindungen");
    sync_log($syncFh, "- Quelle (Hosteurope): `db1015006-2`.`{$sourceTableName}`");
    sync_log($syncFh, "- Ziel (Continum): `{$targetDB}`");
    sync_log($syncFh, "- Ziel-DB Charset: `{$dstCharset}`");
    sync_log($syncFh, "- Ziel-DB Collation: `{$dstCollation}`");
    sync_log($syncFh, "- Verbindungen erfolgreich aufgebaut.");
    sync_log($syncFh, "");

    // HOTFIX: user nur prüfen, nicht anfassen
    check_table_collation($dstPdo, 'user', $dstCollation, $syncFh);

    $newTableName = "mitgliederliste-{$newVersion}";

    $showCreateStmt = $srcPdo->query("SHOW CREATE TABLE `{$sourceTableName}`");
    $createRow      = $showCreateStmt->fetch();
    if (!$createRow || !isset($createRow['Create Table'])) {
        throw new RuntimeException("SHOW CREATE TABLE {$sourceTableName} fehlgeschlagen.");
    }
    $createSql = $createRow['Create Table'];

    $createSql = preg_replace(
        '/CREATE TABLE\s+`' . preg_quote($sourceTableName, '/') . '`/i',
        'CREATE TABLE `' . $newTableName . '`',
        $createSql,
        1
    );

    $dstPdo->exec("DROP TABLE IF EXISTS `{$newTableName}`");
    $dstPdo->exec($createSql);

    ensure_table_collation($dstPdo, $newTableName, $dstCharset, $dstCollation, $syncFh);
    ensure_index_on_no($dstPdo, $newTableName, $syncFh);

    $colListBacktick = implode(', ', array_map(fn($c) => "`{$c}`", $mitgliederColumns));

    $countStmt = $srcPdo->query("SELECT COUNT(*) as total FROM `{$sourceTableName}`");
    $totalSource = (int)$countStmt->fetchColumn();
    sync_log($syncFh, "- Quelldatensätze in `{$sourceTableName}`: **{$totalSource}**");

    $selectSql = "SELECT {$colListBacktick} FROM `{$sourceTableName}`";
    $countSelectStmt = $srcPdo->query("SELECT COUNT(*) FROM ({$selectSql}) AS subq");
    $totalSelect = (int)$countSelectStmt->fetchColumn();

    if ($totalSelect != $totalSource) {
        sync_log($syncFh, "- **WARNUNG:** SELECT mit Spaltenliste liefert nur {$totalSelect} statt {$totalSource} Zeilen!");
        sync_log($syncFh, "- Differenz bereits beim SELECT: " . ($totalSource - $totalSelect));
    } else {
        sync_log($syncFh, "- SELECT mit Spaltenliste OK: {$totalSelect} Zeilen");
    }

    $selectStmt = $srcPdo->query($selectSql);

    $placeholders = implode(', ', array_fill(0, count($mitgliederColumns), '?'));
    $insertSql = "INSERT INTO `{$newTableName}` ({$colListBacktick}) VALUES ({$placeholders})";
    $insertStmt = $dstPdo->prepare($insertSql);

    $dstPdo->beginTransaction();
    $rowCount = 0;
    $errorCount = 0;
    $fetchedRows = 0;

    while ($row = $selectStmt->fetch()) {
        $fetchedRows++;
        $values = [];
        foreach ($mitgliederColumns as $col) {
            $values[] = $row[$col] ?? null;
        }

        try {
            $insertStmt->execute($values);
            $rowCount++;
        } catch (PDOException $e) {
            $errorCount++;
            $noValue = $row['No_'] ?? 'unknown';
            if ($errorCount <= 50) {
                sync_log($syncFh, "  - FEHLER beim Insert von No_={$noValue}: " . $e->getMessage());
            }
        }

        if ($fetchedRows % 10000 === 0) {
            echo "Fortschritt: {$fetchedRows} Zeilen gelesen, {$rowCount} eingefügt, {$errorCount} Fehler\n";
        }
    }
    $dstPdo->commit();

    sync_log($syncFh, "- Gelesene Zeilen aus Quelle: **{$fetchedRows}**");

    $countDstStmt = $dstPdo->query("SELECT COUNT(*) as total FROM `{$newTableName}`");
    $totalDestination = (int)$countDstStmt->fetchColumn();

    sync_log($syncFh, "## Schritt 3 – Kopie der Mitgliederliste angelegt");
    sync_log($syncFh, "- Neue Tabelle auf Continum: `{$newTableName}`");
    sync_log($syncFh, "- Quelldatensätze (COUNT): **{$totalSource}**");
    sync_log($syncFh, "- Gelesene Zeilen (FETCH): **{$fetchedRows}**");
    sync_log($syncFh, "- Erfolgreich eingefügt: **{$rowCount}**");
    sync_log($syncFh, "- Tatsächlich in Zieltabelle (COUNT): **{$totalDestination}**");
    sync_log($syncFh, "");

    $updateSetParts = [];
    foreach ($fieldMap as $srcCol => $dstCol) {
        $updateSetParts[] = "`{$dstCol}` = COALESCE(:{$dstCol}, `{$dstCol}`)";
    }
    $updateSql = "UPDATE `user` SET " . implode(', ', $updateSetParts) . " WHERE `{$userPkCol}` = :uid";
    $updateUserStmt = $dstPdo->prepare($updateSql);

    $deleteSql = "DELETE FROM `user` WHERE `{$userPkCol}` = :uid";
    $deleteUserStmt = $dstPdo->prepare($deleteSql);

    $insertColsUser = array_values($fieldMap);
    $insertColsUser = array_unique(array_merge(
        $insertColsUser,
        ['username', 'userid', 'access_token', 'onetimetoken', 'source']
    ));
    $insertColListUser      = implode(', ', array_map(fn($c) => "`{$c}`", $insertColsUser));
    $insertPlaceholdersUser = implode(', ', array_map(fn($c) => ":{$c}", $insertColsUser));
    $insertUserSql = "INSERT INTO `user` ({$insertColListUser}) VALUES ({$insertPlaceholdersUser})";
    $insertUserStmt = $dstPdo->prepare($insertUserSql);

    $changedCount = 0;
    $deletedCount = 0;
    $newCount     = 0;
    $reconciled   = 0;

    $csvFh   = null;
    $csvPath = $baseDir . "/changes-{$newVersion}.csv";
    $addrFixCount = 0;

    if ($prevVersion > 0) {
        $prevTableName = "mitgliederliste-{$prevVersion}";

        $checkStmt = $dstPdo->prepare("SHOW TABLES LIKE :t");
        $checkStmt->execute([':t' => $prevTableName]);
        $existsPrev = (bool)$checkStmt->fetchColumn();

        if ($existsPrev) {
            ensure_table_collation($dstPdo, $prevTableName, $dstCharset, $dstCollation, $syncFh);
            ensure_index_on_no($dstPdo, $prevTableName, $syncFh);

            // HOTFIX: user nur prüfen, nicht anfassen
            check_table_collation($dstPdo, 'user', $dstCollation, $syncFh);
            check_table_collation($dstPdo, $newTableName, $dstCollation, $syncFh);

            sync_log($syncFh, "## Schritt 4 – Differenzen zwischen Version {$prevVersion} und {$newVersion}");
            sync_log($syncFh, "- Alte Tabelle: `{$prevTableName}`");
            sync_log($syncFh, "- Neue Tabelle: `{$newTableName}`");
            sync_log($syncFh, "");

            $colListPrevAliased = implode(', ', array_map(
                fn($c) => "p.`{$c}` AS `{$c}`",
                $mitgliederColumns
            ));
            $colListNewAliased = implode(', ', array_map(
                fn($c) => "n.`{$c}` AS `{$c}`",
                $mitgliederColumns
            ));

            $diffConditions = [];
            foreach ($mitgliederColumns as $col) {
                if ($col === 'No_') {
                    continue;
                }
                $diffConditions[] = "COALESCE(n.`{$col}`, '') <> COALESCE(p.`{$col}`, '')";
            }
            $diffWhere = implode(' OR ', $diffConditions);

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

            if ($diffWhere !== '') {
                if (!$enableStep4ChangedReconcile) {
                    echo "[Schritt 4] Änderungen übersprungen (enableStep4ChangedReconcile=false).\n";
                    sync_log($syncFh, "- Schritt 4 (geänderte Datensätze) übersprungen (Hotfix: enableStep4ChangedReconcile=false)");
                } else {
                    $diffChangedSql = "
                        SELECT n.`No_`
                        FROM `{$newTableName}` n
                        JOIN `{$prevTableName}` p ON n.`No_` = p.`No_`
                        WHERE {$diffWhere}
                    ";
                    echo "[Schritt 4] Starte Diff-Query (geänderte Datensätze)...\n";
                    $diffChangedStmt = $dstPdo->query($diffChangedSql);
                    echo "[Schritt 4] Diff-Query abgeschlossen, verarbeite Änderungen...\n";

                    $prevRowStmt = $dstPdo->prepare("SELECT {$colListBacktick} FROM `{$prevTableName}` WHERE `No_` = :no");
                    $newRowStmt  = $dstPdo->prepare("SELECT {$colListBacktick} FROM `{$newTableName}` WHERE `No_` = :no");

                    $diffChangedProcessed = 0;
                    while ($rowId = $diffChangedStmt->fetch()) {
                        $diffChangedProcessed++;
                        if ($diffChangedProcessed % 500 === 0) {
                            echo "[Schritt 4] Änderungen verarbeitet: {$diffChangedProcessed}, user-Updates: {$changedCount}\n";
                        }
                        $no = $rowId['No_'];

                        $prevRowStmt->execute([':no' => $no]);
                        $oldRow = $prevRowStmt->fetch() ?: [];
                        $newRowStmt->execute([':no' => $no]);
                        $newRow = $newRowStmt->fetch() ?: [];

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

                        $ensureCsv();
                        $csvRow = ['changed'];
                        foreach ($mitgliederColumns as $col) {
                            $csvRow[] = get_col($newRow, $col);
                        }
                        fputcsv($csvFh, $csvRow, ',', '"', '\\');

                        $noVal        = get_col($newRow, 'No_');
                        $emailVal     = get_col($newRow, 'E-Mail') ?? get_col($oldRow, 'E-Mail');
                        $firstNameVal = get_col($newRow, 'First Name') ?? get_col($oldRow, 'First Name');
                        $surnameVal   = get_col($newRow, 'Surname') ?? get_col($oldRow, 'Surname');
                        $addressVal   = pick_address($newRow, $oldRow);
                        $cityVal      = get_col($newRow, 'City') ?? get_col($oldRow, 'City');
                        $zipcodeVal   = get_col($newRow, 'Post Code') ?? get_col($oldRow, 'Post Code');

                        $userRow = find_user(
                            $dstPdo,
                            $noVal,
                            $emailVal ? trim($emailVal) : null,
                            $firstNameVal,
                            $surnameVal,
                            $addressVal,
                            $cityVal,
                            $zipcodeVal
                        );

                        if ($userRow !== null) {
                            $params = [];
                            foreach ($fieldMap as $srcCol => $dstCol) {
                                $params[":{$dstCol}"] = map_value($srcCol, get_col($newRow, $srcCol));
                            }
                            $params[':uid'] = $userRow['uid'];

                            $updateUserStmt->execute($params);

                            $changesTexts = [];
                            foreach ($changes as $field => $values) {
                                if (!array_key_exists($field, $fieldMap)) {
                                    continue;
                                }

                                $oldText = $values['old'];
                                $newText = $values['new'];

                                if ($field === 'Salutation Code') {
                                    $oldText = normalize_salutation($oldText) ?? '';
                                    $newText = normalize_salutation($newText) ?? '';
                                } elseif ($field === 'Country_Region Code') {
                                    $oldText = normalize_country($oldText) ?? '';
                                    $newText = normalize_country($newText) ?? '';
                                }

                                $changesTexts[] = "{$field}: '{$oldText}' -> '{$newText}'";
                            }

                            $emailForHistory = $emailVal ?? ($userRow['email'] ?? '');
                            $activity = "Updated user (uid={$userRow['uid']}, id={$userRow['id']}) "
                                      . "für mitgliederliste.No_={$noVal}. Changes: " . implode('; ', $changesTexts);
                            log_user_history($dstPdo, $emailForHistory, $activity);

                            sync_log($syncFh, "- UPDATE user uid={$userRow['uid']} (id={$userRow['id']}), No_={$noVal}, Änderungen: " . implode('; ', $changesTexts));
                        } else {
                            $emailForNew = $emailVal ?? '';
                            if ($emailForNew !== '') {
                                $insertParams = [];
                                foreach ($fieldMap as $srcCol => $dstCol) {
                                    $insertParams[":{$dstCol}"] = map_value($srcCol, get_col($newRow, $srcCol));
                                }
                                $insertParams[':username']     = trim($emailForNew);
                                $insertParams[':userid']       = trim($emailForNew);
                                $insertParams[':access_token'] = 'oxQWRtaW';
                                $insertParams[':onetimetoken'] = 'oxQWRtaW';
                                $insertParams[':source']       = 'dhs: created by nav_sync';

                                foreach ($insertColsUser as $col) {
                                    $key = ":{$col}";
                                    if (!array_key_exists($key, $insertParams)) {
                                        $insertParams[$key] = null;
                                    }
                                }

                                $insertUserStmt->execute($insertParams);
                                $newUid = (int)$dstPdo->lastInsertId();

                                $activity = "Inserted new user (uid={$newUid}) "
                                            . "für geänderten Datensatz No_={$noVal}, da kein bestehender Benutzer gefunden wurde.";
                                log_user_history($dstPdo, $emailForNew, $activity);

                                sync_log($syncFh, "- INSERT user uid={$newUid}, No_={$noVal}, weil kein passender Datensatz gefunden wurde.");
                            } else {
                                sync_log($syncFh, "- WARNUNG: Geändert Datensatz No_={$noVal}, aber kein user (und keine E-Mail) gefunden.");
                            }
                        }

                        $changedCount++;
                    }
                    echo "[Schritt 4] Änderungen fertig: {$diffChangedProcessed} geprüft, {$changedCount} user-Updates.\n";
                }
            }

            echo "[Schritt 4] Starte Query für gelöschte Datensätze...\n";
            $deletedSql = "
                SELECT {$colListPrevAliased}
                FROM `{$prevTableName}` p
                LEFT JOIN `{$newTableName}` n ON p.`No_` = n.`No_`
                WHERE n.`No_` IS NULL
            ";
            $deletedStmt = $dstPdo->query($deletedSql);
            echo "[Schritt 4] Query gelöschte Datensätze abgeschlossen, verarbeite...\n";

            while ($oldRow = $deletedStmt->fetch()) {
                $noVal    = get_col($oldRow, 'No_') ?? '';
                $emailVal = get_col($oldRow, 'E-Mail') ?? '';

                $ensureCsv();
                $csvRow = ['deleted'];
                foreach ($mitgliederColumns as $col) {
                    $csvRow[] = get_col($oldRow, $col);
                }
                fputcsv($csvFh, $csvRow, ',', '"', '\\');

                $firstNameVal = get_col($oldRow, 'First Name');
                $surnameVal   = get_col($oldRow, 'Surname');
                $addressVal   = pick_address($oldRow, null);
                $cityVal      = get_col($oldRow, 'City');
                $zipcodeVal   = get_col($oldRow, 'Post Code');

                $userRow = find_user(
                    $dstPdo,
                    $noVal,
                    $emailVal,
                    $firstNameVal,
                    $surnameVal,
                    $addressVal,
                    $cityVal,
                    $zipcodeVal
                );

                if ($userRow !== null) {
                    $deleteUserStmt->execute([':uid' => $userRow['uid']]);
                    $activity = "Deleted user (uid={$userRow['uid']}, id={$userRow['id']}) für No_={$noVal}.";
                    $emailForHistory = $emailVal ?: ($userRow['email'] ?? '');
                    log_user_history($dstPdo, $emailForHistory, $activity);

                    sync_log($syncFh, "- DELETE user uid={$userRow['uid']} (id={$userRow['id']}), No_={$noVal}");
                } else {
                    sync_log($syncFh, "- INFO: Datensatz No_={$noVal} gelöscht, aber kein passender user gefunden.");
                }

                $deletedCount++;
            }
            echo "[Schritt 4] Gelöschte Datensätze fertig: {$deletedCount} verarbeitet.\n";

            echo "[Schritt 4] Starte Query für neue Datensätze...\n";
            $newSql = "
                SELECT {$colListNewAliased}
                FROM `{$newTableName}` n
                LEFT JOIN `{$prevTableName}` p ON n.`No_` = p.`No_`
                WHERE p.`No_` IS NULL
            ";
            $newStmt = $dstPdo->query($newSql);
            echo "[Schritt 4] Query neue Datensätze abgeschlossen, verarbeite...\n";

            while ($newRow = $newStmt->fetch()) {
                $noVal    = get_col($newRow, 'No_') ?? '';
                $emailVal = get_col($newRow, 'E-Mail') ?? '';

                $ensureCsv();
                $csvRow = ['new'];
                foreach ($mitgliederColumns as $col) {
                    $csvRow[] = get_col($newRow, $col);
                }
                fputcsv($csvFh, $csvRow, ',', '"', '\\');

                if ($emailVal === null || $emailVal === '') {
                    sync_log($syncFh, "- WARNUNG: Neuer Datensatz No_={$noVal}, fehlende E-Mail in user mit dummy gefüllt.");
                    $emailVal = "E-Mail-Adresse fehlt";
                }

                $firstNameNew = get_col($newRow, 'First Name');
                $surnameNew   = get_col($newRow, 'Surname');
                $addressNew   = pick_address($newRow);
                $cityNew      = get_col($newRow, 'City');
                $zipcodeNew   = get_col($newRow, 'Post Code');

                $existingUser = find_user($dstPdo, $noVal, $emailVal, $firstNameNew, $surnameNew, $addressNew, $cityNew, $zipcodeNew);

                if ($existingUser !== null) {
                    sync_log($syncFh, "- SKIP INSERT (Doublette): No_={$noVal}, bestehender user uid={$existingUser['uid']} gefunden.");
                    $newCount++;
                    continue;
                }

                $insertParams = [];
                foreach ($fieldMap as $srcCol => $dstCol) {
                    $insertParams[":{$dstCol}"] = map_value($srcCol, get_col($newRow, $srcCol));
                }

                $insertParams[':username']     = $emailVal;
                $insertParams[':userid']       = $emailVal;
                $insertParams[':access_token'] = 'oxQWRtaW';
                $insertParams[':onetimetoken'] = 'oxQWRtaW';
                $insertParams[':source']       = 'dhs: created by nav_sync';

                foreach ($insertColsUser as $col) {
                    $key = ":{$col}";
                    if (!array_key_exists($key, $insertParams)) {
                        $insertParams[$key] = null;
                    }
                }

                $insertUserStmt->execute($insertParams);
                $newUid = (int)$dstPdo->lastInsertId();

                $activity = "Inserted new user (uid={$newUid}, id={$noVal}) für No_={$noVal}.";
                log_user_history($dstPdo, $emailVal, $activity);

                sync_log($syncFh, "- INSERT user uid={$newUid}, id={$noVal}");

                $newCount++;
            }
            echo "[Schritt 4] Neue Datensätze fertig: {$newCount} verarbeitet.\n";

            if ($csvFh !== null) {
                fclose($csvFh);
                sync_log($syncFh, "## Schritt 5 – CSV mit Differenzen");
                sync_log($syncFh, "- Datei: `changes-{$newVersion}.csv`");
            } else {
                sync_log($syncFh, "## Schritt 5 – CSV mit Differenzen");
                sync_log($syncFh, "- Keine Unterschiede, CSV nicht erstellt.");
            }

            sync_log($syncFh, "");
            sync_log($syncFh, "## Schritt 5.1 – Force-Reconcile zipcode (Post Code) gegen aktuelle Mitgliederliste");

            // HOTFIX: user nur prüfen, nicht anfassen
            check_table_collation($dstPdo, 'user', $dstCollation, $syncFh);
            check_table_collation($dstPdo, $newTableName, $dstCollation, $syncFh);

            if (!$enableZipReconcileStep) {
                echo "[Schritt 5.1] Übersprungen (enableZipReconcileStep=false).\n";
                sync_log($syncFh, "- Schritt 5.1 übersprungen (Hotfix: enableZipReconcileStep=false)");
                $reconciled = 0;
            } else {
                if ($zipReconcileMode === 'join') {
                    echo "[Schritt 5.1] Starte JOIN-Update-Modus...\n";
                    $dstPdo->exec("SET SESSION innodb_lock_wait_timeout = 10");
                    $dstPdo->exec("SET SESSION lock_wait_timeout = 10");

                    $zipJoinUpdateSql = "
                        UPDATE `user` u
                        JOIN `{$newTableName}` n ON n.`No_` = u.`id`
                        SET u.`zipcode` = n.`Post Code`
                        WHERE COALESCE(u.`zipcode`, '') <> COALESCE(n.`Post Code`, '')
                    ";

                    $reconciled = (int)$dstPdo->exec($zipJoinUpdateSql);
                    echo "[Schritt 5.1] JOIN-Update abgeschlossen: {$reconciled} Updates.\n";
                    sync_log($syncFh, "- Schritt 5.1 Modus: join");
                    sync_log($syncFh, "- Zipcode-Reconcile Updates (JOIN): **{$reconciled}**");
                } else {
                    echo "[Schritt 5.1] Starte Zipcode-Reconcile-Query (row-Modus)...\n";
                    $zipRowsStmt = $dstPdo->query("
                        SELECT u.`{$userPkCol}` AS uid, n.`Post Code` AS new_zip
                        FROM `user` u
                        JOIN `{$newTableName}` n ON n.`No_` = u.`id`
                        WHERE COALESCE(u.`zipcode`, '') <> COALESCE(n.`Post Code`, '')
                    ");
                    $zipRows = $zipRowsStmt->fetchAll(PDO::FETCH_ASSOC);
                    echo "[Schritt 5.1] Zipcode-Reconcile: " . count($zipRows) . " Zeilen zu aktualisieren.\n";

                    $zipUpdateStmt = $dstPdo->prepare("
                        UPDATE `user`
                        SET `zipcode` = :zipcode
                        WHERE `{$userPkCol}` = :uid
                        LIMIT 1
                    ");

                    $zipCurrentStmt = $dstPdo->prepare("
                        SELECT `zipcode`
                        FROM `user`
                        WHERE `{$userPkCol}` = :uid
                        LIMIT 1
                    ");

                    $dstPdo->exec("SET SESSION innodb_lock_wait_timeout = 10");
                    $dstPdo->exec("SET SESSION lock_wait_timeout = 10");
                    $dstPdo->exec("SET SESSION autocommit = 1");
                    echo "[Schritt 5.1] Session lock_wait_timeout=10, innodb_lock_wait_timeout=10 gesetzt.\n";
                    echo "[Schritt 5.1] Autocommit aktiv, keine Lang-Transaktion in Schritt 5.1.\n";
                    sync_log($syncFh, "- Schritt 5.1 Timeouts: lock_wait_timeout=10, innodb_lock_wait_timeout=10");
                    sync_log($syncFh, "- Schritt 5.1 Modus: row");

                    $batchSize = 500;
                    $i = 0;
                    $zipSkipped = 0;
                    $zipLockErrors = 0;
                    $zipAlreadyCurrent = 0;
                    $maxZipErrors = 20;
                    if (!empty($zipRows)) {
                        echo "[Schritt 5.1] Starte Updates ohne beginTransaction()...\n";
                        foreach ($zipRows as $zr) {
                            $uid = (int)$zr['uid'];
                            if ($uid <= 0) {
                                $zipSkipped++;
                                continue;
                            }
                            if ($i === 0) {
                                echo "[Schritt 5.1] Erstes UPDATE (uid={$uid})...\n";
                            }
                            try {
                                $zipCurrentStmt->execute([':uid' => $uid]);
                                $currZip = $zipCurrentStmt->fetchColumn();
                                $newZip = $zr['new_zip'];

                                if ((string)($currZip ?? '') === (string)($newZip ?? '')) {
                                    $zipAlreadyCurrent++;
                                    continue;
                                }

                                $zipUpdateStmt->execute([
                                    ':uid'     => $uid,
                                    ':zipcode' => $newZip,
                                ]);
                                $i++;
                                if ($i % $batchSize === 0) {
                                    echo "[Schritt 5.1] Zipcode-Updates ausgeführt: {$i}\n";
                                }
                            } catch (PDOException $e) {
                                $zipLockErrors++;
                                $msg = $e->getMessage();
                                echo "[Schritt 5.1] UPDATE-Fehler bei uid={$uid}: {$msg}\n";
                                if ($zipLockErrors <= 50) {
                                    sync_log($syncFh, "- WARNUNG: Zipcode-Update fehlgeschlagen für uid={$uid}: {$msg}");
                                }
                                if ($zipLockErrors >= $maxZipErrors) {
                                    echo "[Schritt 5.1] ABBRUCH: Fehlergrenze {$maxZipErrors} erreicht, Rest wird übersprungen.\n";
                                    sync_log($syncFh, "- ABBRUCH Schritt 5.1: Fehlergrenze {$maxZipErrors} erreicht");
                                    break;
                                }
                            }
                        }
                    }
                    if ($zipSkipped > 0) {
                        echo "[Schritt 5.1] WARNUNG: {$zipSkipped} Zeilen übersprungen (uid=0/NULL) – JOIN-Problem prüfen!\n";
                        sync_log($syncFh, "- WARNUNG: {$zipSkipped} Zipcode-Zeilen übersprungen (uid=0/NULL)");
                    }
                    if ($zipAlreadyCurrent > 0) {
                        echo "[Schritt 5.1] INFO: {$zipAlreadyCurrent} Zeilen waren bereits aktuell.\n";
                        sync_log($syncFh, "- INFO: {$zipAlreadyCurrent} Zipcode-Zeilen bereits aktuell (Skip)");
                    }
                    if ($zipLockErrors > 0) {
                        echo "[Schritt 5.1] WARNUNG: {$zipLockErrors} UPDATE-Fehler (z.B. Lock-Timeout) wurden übersprungen.\n";
                        sync_log($syncFh, "- WARNUNG: {$zipLockErrors} Zipcode-Updates mit Fehler (z.B. Lock-Timeout) übersprungen");
                    }
                    echo "[Schritt 5.1] Zipcode-Reconcile abgeschlossen: {$i} Updates, {$zipLockErrors} Fehler.\n";
                    $reconciled = count($zipRows);
                    sync_log($syncFh, "- Zipcode-Reconcile Updates (row): **{$reconciled}**");
                }
            }

            sync_log($syncFh, "");

            sync_log($syncFh, "## Schritt 9 – Finaler Adress-/Land-/Anrede-Abgleich gegen aktuelle Mitgliederliste (nur gemappte User)");

            check_table_collation($dstPdo, 'user', $dstCollation, $syncFh);
            check_table_collation($dstPdo, $newTableName, $dstCollation, $syncFh);

            if (!$enableAddressReconcileStep) {
                echo "[Schritt 9] Übersprungen (enableAddressReconcileStep=false).\n";
                sync_log($syncFh, "- Schritt 9 übersprungen (Hotfix: enableAddressReconcileStep=false)");
            } else {
                $addrSelectSql = "
                 SELECT
                     u.`{$userPkCol}` AS uid, u.`id`,
                     u.`email` AS user_email,
                     u.`street` AS u_street,
                     u.`city`   AS u_city,
                     u.`zipcode` AS u_zip,
                     u.`country` AS u_country,
                     u.`salutation` AS u_salutation,

                     n.`No_` AS m_id,
                     NULLIF(TRIM(COALESCE(n.`Address 2`, '')), '') AS m_addr2,
                     NULLIF(TRIM(COALESCE(n.`Address`, '')), '')   AS m_addr1,
                     NULLIF(TRIM(COALESCE(n.`City`, '')), '')      AS m_city,
                     NULLIF(TRIM(COALESCE(n.`Post Code`, '')), '') AS m_zip,
                     NULLIF(TRIM(COALESCE(n.`Country_Region Code`, '')), '') AS m_country,
                     NULLIF(TRIM(COALESCE(n.`Salutation Code`, '')), '') AS m_salutation,
                     NULLIF(TRIM(COALESCE(n.`E-Mail`, '')), '')    AS m_email
                 FROM `user` u
                 JOIN `{$newTableName}` n ON n.`No_` = u.`id`
             ";

                echo "[Schritt 9] Starte Adress-Reconcile-Query...\n";
                $addrRows = $dstPdo->query($addrSelectSql)->fetchAll(PDO::FETCH_ASSOC);
                echo "[Schritt 9] Adress-Reconcile: " . count($addrRows) . " gematchte User geladen.\n";

                $addrUpdateStmt = $dstPdo->prepare("
                    UPDATE `user`
                    SET
                        `street`     = COALESCE(:street, `street`),
                        `city`       = COALESCE(:city, `city`),
                        `zipcode`    = COALESCE(:zipcode, `zipcode`),
                        `country`    = COALESCE(:country, `country`),
                        `salutation` = COALESCE(:salutation, `salutation`)
                    WHERE `{$userPkCol}` = :uid
                ");

                $batchSizeAddr = 200;
                $addrCounter = 0;
                $addrScanned = 0;
                $txOpen = false;

                foreach ($addrRows as $r) {
                    $addrScanned++;
                    if ($addrScanned % 10000 === 0) {
                        echo "[Schritt 9] Gescannt: {$addrScanned}, geändert: {$addrFixCount}\n";
                    }
                    $uid = (int)$r['uid'];
                    if ($uid <= 0) {
                        continue;
                    }

                    $mStreet     = ($r['m_addr2'] ?: ($r['m_addr1'] ?: null));
                    $mCity       = ($r['m_city'] ?: null);
                    $mZip        = ($r['m_zip'] ?: null);
                    $mCountry    = normalize_country($r['m_country'] ?: null);
                    $mSalutation = normalize_salutation($r['m_salutation'] ?: null);

                    $changes = [];

                    if ($mStreet !== null && trim((string)($r['u_street'] ?? '')) !== trim((string)$mStreet)) {
                        $changes['street'] = ['old' => (string)($r['u_street'] ?? ''), 'new' => $mStreet];
                    }
                    if ($mCity !== null && trim((string)($r['u_city'] ?? '')) !== trim((string)$mCity)) {
                        $changes['city'] = ['old' => (string)($r['u_city'] ?? ''), 'new' => $mCity];
                    }
                    if ($mZip !== null && trim((string)($r['u_zip'] ?? '')) !== trim((string)$mZip)) {
                        $changes['zipcode'] = ['old' => (string)($r['u_zip'] ?? ''), 'new' => $mZip];
                    }
                    if ($mCountry !== null && trim((string)($r['u_country'] ?? '')) !== $mCountry) {
                        $changes['country'] = ['old' => (string)($r['u_country'] ?? ''), 'new' => $mCountry];
                    }
                    if ($mSalutation !== null && trim((string)($r['u_salutation'] ?? '')) !== $mSalutation) {
                        $changes['salutation'] = ['old' => (string)($r['u_salutation'] ?? ''), 'new' => $mSalutation];
                    }

                    if (empty($changes)) {
                        continue;
                    }

                    if (!$txOpen) {
                        $dstPdo->beginTransaction();
                        $txOpen = true;
                    }

                    $addrUpdateStmt->execute([
                        ':uid'        => $uid,
                        ':street'     => $mStreet,
                        ':city'       => $mCity,
                        ':zipcode'    => $mZip,
                        ':country'    => $mCountry,
                        ':salutation' => $mSalutation,
                    ]);

                    $affected = $addrUpdateStmt->rowCount();
                    if ($affected > 0) {
                        $addrFixCount++;
                        $addrCounter++;

                        $parts = [];
                        foreach ($changes as $f => $v) {
                            $parts[] = "{$f}: '{$v['old']}' -> '{$v['new']}'";
                        }

                        $emailForLog = $r['m_email'] ?: ($r['user_email'] ?? '');
                        $detail = "Adress-/Land-/Anrede-Abgleich via Mitgliederliste: user.uid={$uid}, user.id={$r['id']}. " . implode('; ', $parts);

                        sync_log($syncFh, "- FIX uid={$uid} (id={$r['id']}): " . implode('; ', $parts));
                        log_user_action($dstPdo, $emailForLog, 'address_reconcile', $detail);

                        if ($addrCounter % $batchSizeAddr === 0) {
                            $dstPdo->commit();
                            $txOpen = false;
                        }
                    }
                }

                if ($txOpen) {
                    $dstPdo->commit();
                }
                echo "[Schritt 9] Adress-Reconcile abgeschlossen: {$addrScanned} gescannt, {$addrFixCount} Updates.\n";

                sync_log($syncFh, "- Adress-/Land-/Anrede-Abgleich Updates: **{$addrFixCount}**");
                sync_log($syncFh, "");
            }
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

    $subject = "Sync Version {$newVersion} erfolgreich abgeschlossen";
    echo $subject . ".\n";
    echo "Markdown: {$syncMdPath}\n";
    if (file_exists($csvPath)) {
        echo "Changes CSV: {$csvPath}\n";
    }

    $mailtext = "Sync Version {$newVersion} erfolgreich abgeschlossen.\n\n";
    if (file_exists($csvPath)) {
        $mailtext .= file_get_contents($csvPath);
    } else {
        $mailtext .= "Keine Änderungen (CSV nicht erstellt).\n\n";
    }
    $mailtext .= "Markdown: {$syncMdPath}\n";

    $sql_admin = "insert into logbook (job, message, full) values ('navSync', '" . $subject . "', '" . $mailtext . "')";
    
    if (!mysqli_query($dbAdapter, $sql_admin)) {
        echo "[FEHLER] Logbook-Insert fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
    } else {
        echo "[INFO] Logbook-Insert erfolgreich.\n";
    }
    echo "[INFO] Logging abgeschlossen.\n";

    mailTo("schramm@objectix.de", "navSyncNeu", $mailtext);
    echo "Mail sent (DEBUG)\n";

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
