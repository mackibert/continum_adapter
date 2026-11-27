<?php

declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');
@ini_set('memory_limit', '512M');

// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';

$targetDB = "stage";  // stage | live | old

echo "1.0.9-hotfix " . $targetDB . "\n";

/**
 * Konfiguration
 */
$baseDir     = __DIR__;
$versionFile = $baseDir . '/version.php';

// DB Hosteurope (Quelle)
$srcDsn  = 'mysql:host=vwp3955.webpack.hosteurope.de;dbname=db1015006-2;charset=utf8mb4';
$srcUser = 'db1015006-z2wei';
$srcPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_1_GET_MITGLIEDERLISTE_PHP_9374DA5B_SRCPASS_1');

// DB Continum (Ziel)
if ($targetDB === "stage") {
    $dstDsn  = 'mysql:host=app01-live;dbname=DHSADAPTER_STAGE;charset=utf8mb4';
    $dstUser = 'DHSADAPTER_STAGE_dbu_2';
    $dstPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_1_GET_MITGLIEDERLISTE_PHP_9374DA5B_DSTPASS_1');
} elseif ($targetDB === "old") {
    $dstDsn  = 'mysql:host=87.106.153.72;dbname=DHSADAPTER_TEST;charset=utf8mb4';
    $dstUser = 'admin';
    $dstPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_1_GET_MITGLIEDERLISTE_PHP_9374DA5B_DSTPASS_2');
} else {
    $dstDsn  = 'mysql:host=app01-live;dbname=DHSADAPTER_TEST;charset=utf8mb4';
    $dstUser = 'DHSADAPTER_TEST_dbu_1';
    $dstPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_1_GET_MITGLIEDERLISTE_PHP_9374DA5B_DSTPASS_3');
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
 * NEU: Sicherstellen, dass `E-Mail` auf der Sync-Tabelle indexiert ist
 * (für E-Mail-Index auf Sync-Tabellen).
 */
function ensure_index_on_email(PDO $pdo, string $table, $syncFh = null): void
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :t
          AND COLUMN_NAME = 'E-Mail'
    ");
    $stmt->execute([':t' => $table]);
    $exists = (int)$stmt->fetchColumn() > 0;

    if ($exists) {
        if ($syncFh) {
            sync_log($syncFh, "- Index-Check: `{$table}` hat bereits einen Index auf `E-Mail`.");
        }
        return;
    }

    $idxName = 'idx_email_sync';
    $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$idxName}` (`E-Mail`)");
    if ($syncFh) {
        sync_log($syncFh, "- Index angelegt: `{$table}`.`{$idxName}` auf `E-Mail`");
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

    file_put_contents($versionFile, (string)$newVersion);

    $syncMdPath = $baseDir . '/sync.log';
    $syncFh = fopen($syncMdPath, 'w');
    if (!$syncFh) {
        throw new RuntimeException("Konnte sync.log nicht öffnen.");
    }

    sync_log($syncFh, "# Sync-Lauf " . date('Y-m-d H:i:s') . " – Version {$newVersion}");
    sync_log($syncFh, "");
    sync_log($syncFh, "## 1 – get_mitgliederliste");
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
    ensure_index_on_email($dstPdo, $newTableName, $syncFh);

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

    // ─────────────────────────────────────────────────────────────────────────
    // Schritt 4 – Diff: mitgliederliste-{$newVersion} <-> mitgliederliste-{$currentVersion}
    // ─────────────────────────────────────────────────────────────────────────
    $runId         = date('Ymd_His');
    $runAt         = date('Y-m-d H:i:s');
    $prevTableName = 'mitgliederliste-' . $currentVersion;

    sync_log($syncFh, "## Schritt 4 – Diff `{$newTableName}` vs. `{$prevTableName}`");

    $prevExists = (bool)(int)$dstPdo->query("
        SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME   = '{$prevTableName}'
    ")->fetchColumn();

    if ($currentVersion <= 0 || !$prevExists) {
        $reason = $currentVersion <= 0
            ? 'Erstlauf – keine Vorgängerversion'
            : "Vorgängertabelle `{$prevTableName}` nicht gefunden";
        echo "[Diff] Übersprungen: {$reason}\n";
        sync_log($syncFh, "- Übersprungen: {$reason}");
        sync_log($syncFh, "");
    } else {
        $dstPdo->exec("
            CREATE TABLE IF NOT EXISTS `user_sync_diff` (
                id          BIGINT AUTO_INCREMENT PRIMARY KEY,
                run_id      VARCHAR(20)  NOT NULL,
                run_at      DATETIME     NOT NULL,
                change_type ENUM('NEW','DELETED','MODIFIED') NOT NULL,
                email       VARCHAR(255) DEFAULT NULL,
                field_name  VARCHAR(100) DEFAULT NULL,
                old_value   TEXT         DEFAULT NULL,
                new_value   TEXT         DEFAULT NULL,
                INDEX idx_diff_run   (run_id),
                INDEX idx_diff_email (email(100))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // NEU: No_ existiert in neuer Tabelle, aber nicht in Vorgänger
        $cntDiffNew = $dstPdo->exec("
            INSERT INTO `user_sync_diff`
                   (run_id, run_at, change_type, email, field_name, old_value, new_value)
            SELECT '{$runId}', '{$runAt}', 'NEW',
                   NULLIF(TRIM(n.`E-Mail`), ''),
                   'No_', NULL, n.`No_`
            FROM `{$newTableName}` n
            LEFT JOIN `{$prevTableName}` p ON p.`No_` = n.`No_`
            WHERE p.`No_` IS NULL
        ");

        // GELOESCHT: No_ existiert im Vorgänger, aber nicht in neuer Tabelle
        $cntDiffDeleted = $dstPdo->exec("
            INSERT INTO `user_sync_diff`
                   (run_id, run_at, change_type, email, field_name, old_value, new_value)
            SELECT '{$runId}', '{$runAt}', 'DELETED',
                   NULLIF(TRIM(p.`E-Mail`), ''),
                   'No_', p.`No_`, NULL
            FROM `{$prevTableName}` p
            LEFT JOIN `{$newTableName}` n ON n.`No_` = p.`No_`
            WHERE n.`No_` IS NULL
        ");

        // GEAENDERT: gleiche No_, rohe Felddirektvergleiche (keine Normalisierung nötig)
        $diffCols = [
            'E-Mail', 'Name', 'Name 2', 'First Name', 'Middle Name', 'Surname',
            'Address', 'Address 2', 'Post Code', 'City', 'Country_Region Code',
            'Phone No_', 'Job Title', 'Salutation Code', 'Address Status Code',
        ];

        $cntDiffMod = 0;
        foreach ($diffCols as $col) {
            $colQ = "`{$col}`";
            $n = $dstPdo->exec("
                INSERT INTO `user_sync_diff`
                       (run_id, run_at, change_type, email, field_name, old_value, new_value)
                SELECT '{$runId}', '{$runAt}', 'MODIFIED',
                       NULLIF(TRIM(n.`E-Mail`), ''),
                       " . $dstPdo->quote($col) . ",
                       p.{$colQ},
                       n.{$colQ}
                FROM `{$newTableName}` n
                JOIN `{$prevTableName}` p ON p.`No_` = n.`No_`
                WHERE NOT (n.{$colQ} <=> p.{$colQ})
            ");
            $cntDiffMod += $n;
            if ($n > 0) {
                echo "[Diff] {$col}: {$n} Änderung(en)\n";
                sync_log($syncFh, "- `{$col}`: {$n} Änderung(en)");
            }
        }

        echo "[Diff] Neu: {$cntDiffNew} | Gelöscht: {$cntDiffDeleted} | Feldänderungen: {$cntDiffMod}\n";
        sync_log($syncFh, "");
        sync_log($syncFh, "| Kategorie      | Anzahl |");
        sync_log($syncFh, "|----------------|--------|");
        sync_log($syncFh, "| Neu            | {$cntDiffNew} |");
        sync_log($syncFh, "| Gelöscht       | {$cntDiffDeleted} |");
        sync_log($syncFh, "| Feldänderungen | {$cntDiffMod} |");
        sync_log($syncFh, "");
        sync_log($syncFh, "- run_id: `{$runId}`");
        sync_log($syncFh, "");
    }

    fclose($syncFh);

    echo "[INFO] Schritt 1 abgeschlossen. Starte Sync-Kette...\n";

    $script2 = $baseDir . '/2_user_from_mitgliederliste.php';
    if (file_exists($script2)) {
        passthru(PHP_BINARY . ' ' . escapeshellarg($script2), $chainExitCode);
        if ($chainExitCode !== 0) {
            echo "[WARNUNG] Sync-Kette mit Fehler beendet (Exit-Code {$chainExitCode}).\n";
        }
    } else {
        echo "[WARNUNG] 2_user_from_mitgliederliste.php nicht gefunden.\n";
    }

    $logContent = file_get_contents($syncMdPath) ?: '';
    $subject    = "Sync Version {$newVersion} – " . date('Y-m-d H:i:s');

    $sql_admin = "insert into logbook (job, message, full) values ('navSync', '" . addslashes($subject) . "', '" . addslashes(mb_substr($logContent, 0, 65000)) . "')";
    if (!mysqli_query($dbAdapter, $sql_admin)) {
        echo "[FEHLER] Logbook-Insert fehlgeschlagen: " . mysqli_error($dbAdapter) . "\n";
    } else {
        echo "[INFO] Logbook-Insert erfolgreich.\n";
    }

    mailTo("schramm@objectix.de", "navSyncNeu", $logContent);
    echo "[INFO] Mail verschickt.\n";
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
