<?php
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';
/**
 * Migration: mitgliederliste-{$mitglVersion} + user  ->  tempuser
 *
 * Ablauf:
 *  1) tempuser anlegen (Struktur wie user)
 *  2) Alle Datensaetze aus `{$mitglTable}` (gemappt) in tempuser einfuegen
 *  3) Alle Datensaetze aus `user`, die NICHT in `{$mitglTable}` enthalten
 *     sind (Match per E-Mail, case-insensitive), in tempuser einfuegen
 *  4) Passwoerter (und ergaenzend access_token / onetimetoken / token_type)
 *     aus der urspruenglichen `user`-Tabelle in tempuser uebernehmen
 *
 * Annahme: Abgleich erfolgt ueber die E-Mail-Adresse.
 */

// -----------------------------------------------------------------------------
// 1. DB-Verbindung
// -----------------------------------------------------------------------------
$dbHost = 'app01-live';
$dbName = 'DHSADAPTER_STAGE';
$dbUser = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_4_SANITIZE_USER_PHP_AE90B31F_DBUSER_1');
$dbPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_4_SANITIZE_USER_PHP_AE90B31F_DBPASS_1');

$versionFile = __DIR__ . '/version.php';
if (!file_exists($versionFile)) {
    fwrite(STDERR, "version.php nicht gefunden in " . __DIR__ . PHP_EOL);
    exit(1);
}
$mitglVersion = (int) trim(file_get_contents($versionFile));
if ($mitglVersion <= 0) {
    fwrite(STDERR, "Ungueltige Versionsnummer in version.php: " . trim(file_get_contents($versionFile)) . PHP_EOL);
    exit(1);
}
$mitglTable = 'mitgliederliste-' . $mitglVersion;

$logFh = fopen(__DIR__ . '/sync.log', 'a') ?: null;
if ($logFh) fwrite($logFh, "\n## 4 – sanitize_user\n\n");

$scriptStart = microtime(true);

function logInfo(string $msg): void {
    global $logFh;
    $line = '[' . date('Y-m-d H:i:s') . "] {$msg}" . PHP_EOL;
    echo $line;
    if (!empty($logFh)) fwrite($logFh, $line);
}

function logStep(int $n, string $title): void {
    global $logFh;
    $line = '[' . date('Y-m-d H:i:s') . "] ── Schritt {$n}: {$title}" . PHP_EOL;
    echo PHP_EOL . $line;
    if (!empty($logFh)) fwrite($logFh, PHP_EOL . $line);
}

function logElapsed(float $start): void {
    global $logFh;
    $sec = round(microtime(true) - $start, 2);
    $line = '[' . date('Y-m-d H:i:s') . "]    (Dauer: {$sec}s)" . PHP_EOL;
    echo $line;
    if (!empty($logFh)) fwrite($logFh, $line);
}

function logBlank(): void {
    global $logFh;
    echo PHP_EOL;
    if (!empty($logFh)) fwrite($logFh, PHP_EOL);
}

logInfo("Starte Migration");
logInfo("  Host     : {$dbHost}");
logInfo("  Datenbank: {$dbName}");
logInfo("  Benutzer : {$dbUser}");

try {
    $t = microtime(true);
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    logInfo("  Verbindung hergestellt (" . round(microtime(true) - $t, 2) . "s)");
} catch (PDOException $e) {
    fwrite(STDERR, "DB-Verbindung fehlgeschlagen: " . $e->getMessage() . PHP_EOL);
    exit(1);
}

// -----------------------------------------------------------------------------
// 2. Doublettencheck user
// -----------------------------------------------------------------------------
try {
    logStep(2, "Doublettencheck user");
    $t     = microtime(true);
    $runId = date('Ymd_His');
    $runAt = date('Y-m-d H:i:s');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_sync_duplicates` (
            id          BIGINT AUTO_INCREMENT PRIMARY KEY,
            run_id      VARCHAR(20)             NOT NULL,
            run_at      DATETIME                NOT NULL,
            dup_type    ENUM('ERROR','ALLOWED') NOT NULL,
            user_id     VARCHAR(255)            DEFAULT NULL,
            email       VARCHAR(255)            DEFAULT NULL,
            occurrences INT                     NOT NULL,
            INDEX idx_dup_run  (run_id),
            INDEX idx_dup_type (dup_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // --- Doubletten auf id --------------------------------------------------

    // ERROR: gleiche id UND gleiche email -> exakte Duplikatzeile
    $cntErrId = $pdo->exec("
        INSERT INTO `user_sync_duplicates`
               (run_id, run_at, dup_type, user_id, email, occurrences)
        SELECT '{$runId}', '{$runAt}', 'ERROR',
               id, email, COUNT(*)
        FROM `user`
        GROUP BY id, email
        HAVING COUNT(*) > 1
    ");
    logInfo("  id-Doubletten ERROR (gleiche id + email)    : {$cntErrId}");

    // ALLOWED: gleiche id, aber unterschiedliche emails -> Familienaccount
    $cntAllowedId = $pdo->exec("
        INSERT INTO `user_sync_duplicates`
               (run_id, run_at, dup_type, user_id, email, occurrences)
        SELECT '{$runId}', '{$runAt}', 'ALLOWED',
               id, NULL, COUNT(*)
        FROM `user`
        GROUP BY id
        HAVING COUNT(*) > 1 AND COUNT(DISTINCT email_norm) > 1
    ");
    logInfo("  id-Doubletten ALLOWED (Familienaccount)     : {$cntAllowedId}");

    // --- Doubletten auf E-Mail ----------------------------------------------

    // ERROR: gleiche email unter verschiedenen ids
    $cntErrEmail = $pdo->exec("
        INSERT INTO `user_sync_duplicates`
               (run_id, run_at, dup_type, user_id, email, occurrences)
        SELECT '{$runId}', '{$runAt}', 'ERROR',
               NULL, email, COUNT(*)
        FROM `user`
        WHERE email IS NOT NULL AND TRIM(email) <> ''
        GROUP BY email
        HAVING COUNT(*) > 1
    ");
    logInfo("  E-Mail-Doubletten ERROR (gleiche email)     : {$cntErrEmail}");

    logElapsed($t);

    // Konsolenausgabe
    $dupRows = $pdo->query("
        SELECT dup_type, user_id, email, occurrences
        FROM `user_sync_duplicates`
        WHERE run_id = '{$runId}'
        ORDER BY dup_type, user_id, email
    ")->fetchAll();

    $cntTotal = count($dupRows);
    logBlank();
    logInfo("┌──────────────────────────────────────────────────────────────┐");
    logInfo("│  DOUBLETTENCHECK  run_id: {$runId}");
    logInfo("│  id ERROR: {$cntErrId}  |  id ALLOWED: {$cntAllowedId}  |  E-Mail ERROR: {$cntErrEmail}");
    logInfo("├─────────┬──────────────────────────┬──────────────────────────┬──────┤");
    logInfo("│ Typ     │ user_id                  │ E-Mail                   │  Anz │");
    logInfo("├─────────┼──────────────────────────┼──────────────────────────┼──────┤");
    foreach ($dupRows as $row) {
        $typ    = str_pad($row['dup_type'],   7);
        $uid    = str_pad((string)($row['user_id'] ?? ''), 24);
        $mail   = str_pad((string)($row['email']   ?? ''), 24);
        $occ    = str_pad((string)$row['occurrences'], 4, ' ', STR_PAD_LEFT);
        logInfo("│ {$typ} │ {$uid} │ {$mail} │ {$occ} │");
    }
    logInfo("└─────────┴──────────────────────────┴──────────────────────────┴──────┘");
    logBlank();

    $totalSec = round(microtime(true) - $scriptStart, 2);
    logInfo("Doublettencheck abgeschlossen. run_id={$runId}  Gesamtdauer: {$totalSec}s");

    // -------------------------------------------------------------------------
    // 3. Änderungen in user übernehmen
    // -------------------------------------------------------------------------
    /*
    logStep(3, "Aenderungen in user uebernehmen");
    $t = microtime(true);

    // 3a. Neue Datensätze: in tempuser vorhanden, aber nicht in user
    $colNames = $pdo->query(
        "SELECT COLUMN_NAME
         FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = 'user'
           AND EXTRA NOT LIKE '%GENERATED%'
         ORDER BY ORDINAL_POSITION"
    )->fetchAll(PDO::FETCH_COLUMN);
    $userCols = implode(', ', array_map(fn(string $c) => "`{$c}`", $colNames));

    $cntInserted = $pdo->exec("
        INSERT INTO `user` ({$userCols})
        SELECT {$userCols}
        FROM `tempuser` t
        WHERE NOT EXISTS (SELECT 1 FROM `user` u WHERE u.id = t.id)
    ");
    logInfo("  Neue Datensaetze eingefuegt: {$cntInserted}");

    // Index auf id sicherstellen (verhindert Full-Table-Scan im JOIN)
    foreach (['tempuser', 'user'] as $tbl) {
        $idxExists = (int)$pdo->query("
            SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME   = '{$tbl}'
              AND COLUMN_NAME  = 'id'
        ")->fetchColumn() > 0;
        if (!$idxExists) {
            logInfo("  Lege Index auf {$tbl}.id an ...");
            $pdo->exec("ALTER TABLE `{$tbl}` ADD INDEX `idx_{$tbl}_id` (`id`)");
        }
    }

    // 3b. Geänderte Felder: UPDATE der diff-relevanten Felder per id
    $whereChanged = implode(' OR ', array_map(
        fn(string $f) => "NOT (u.`{$f}` <=> t.`{$f}`)",
        $diffFields
    ));
    $setClause = implode(",\n            ", array_map(
        fn(string $f) => "u.`{$f}` = t.`{$f}`",
        $diffFields
    ));

    $cntUpdated = $pdo->exec("
        UPDATE `user` u
        JOIN `tempuser` t ON u.id = t.id
        SET {$setClause}
        WHERE {$whereChanged}
    ");
    logInfo("  Datensaetze aktualisiert  : {$cntUpdated}");
    logElapsed($t);
    */

    $totalSec = round(microtime(true) - $scriptStart, 2);
    logInfo("Abgeschlossen. Gesamtdauer: {$totalSec}s");
} catch (Throwable $e) {
    fwrite(STDERR, "FEHLER: " . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, "  in " . $e->getFile() . " Zeile " . $e->getLine() . PHP_EOL);
    if (!empty($logFh)) {
        fwrite($logFh, "\n**FEHLER:** " . $e->getMessage() . "\n");
        fclose($logFh);
    }
    exit(1);
}

if (!empty($logFh)) fclose($logFh);

$next = __DIR__ . '/5_check_frbobject.php';
if (file_exists($next)) {
    passthru(PHP_BINARY . ' ' . escapeshellarg($next), $ec);
    if ($ec !== 0) exit($ec);
}

