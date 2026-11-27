<?php
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';
/**
 * Merge: tempuser -> user
 *
 * Ablauf:
 *  1) Indizes auf user.id und tempuser.id sicherstellen.
 *  2) Diff tempuser <-> user (Abgleich per id):
 *      - NEU:       id in tempuser, aber nicht in user
 *      - MODIFIED:  gleiche id, abweichender Wert in einem der diffFields
 *     Ergebnis wird in user_sync_diff geschrieben und auf der Konsole
 *     ausgegeben.
 *  3) In einer Transaktion:
 *      3a) Neue Datensaetze in user einfuegen
 *      3b) Geaenderte Felder in user aktualisieren
 *
 * Hinweise:
 *  - Der Abgleich erfolgt durchgaengig ueber `id` (= No_ aus mitgliederliste).
 *    Die E-Mail dient nur als Anzeigespalte in user_sync_diff.
 *  - DELETED-Datensaetze (in user vorhanden, in tempuser nicht) werden
 *    aktuell weder gemeldet noch entfernt.
 *  - Passwoerter / Tokens werden hier nicht angefasst; das uebernimmt
 *    4_sanitize_user.php.
 */

$dbHost = 'app01-live';
$dbName = 'DHSADAPTER_STAGE';
$dbUser = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_3_MERGE_TEMPUSER_TO_USER_PHP_87A82427_DBUSER_1');
$dbPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_3_MERGE_TEMPUSER_TO_USER_PHP_87A82427_DBPASS_1');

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
if ($logFh) fwrite($logFh, "\n## 3 – merge_tempuser_to_user\n\n");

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

// Felder, die zwischen tempuser und user abgeglichen werden.
// userid/username bewusst nicht enthalten, um Login-Identifier nicht zu ueberschreiben.
$diffFields = [
    'id', 'firstname', 'lastname', 'street', 'zipcode', 'city',
    'salutation', 'country', 'name',
    'email', 'title'
];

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

try {
    // -------------------------------------------------------------------------
    // 1. Indizes auf id sicherstellen (vor allen Joins, kein impliziter Commit
    //    spaeter innerhalb der Transaktion).
    // -------------------------------------------------------------------------
    logStep(1, "Indizes sicherstellen");
    $t = microtime(true);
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
        } else {
            logInfo("  Index auf {$tbl}.id vorhanden");
        }
    }
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 2. Diff: tempuser <-> user (Abgleich per id)
    // -------------------------------------------------------------------------
    logStep(2, "Diff tempuser <-> user");
    $t     = microtime(true);
    $runId = date('Ymd_His');
    $runAt = date('Y-m-d H:i:s');

    $pdo->exec("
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

    // NEU: id in tempuser, aber nicht in user
    $cntNew = $pdo->exec("
        INSERT INTO `user_sync_diff`
               (run_id, run_at, change_type, email, field_name, old_value, new_value)
        SELECT '{$runId}', '{$runAt}', 'NEW',
               t.email, 'id', NULL, t.id
        FROM `tempuser` t
        LEFT JOIN `user` u ON u.id = t.id
        WHERE u.id IS NULL
    ");
    logInfo("  Neu (kein Match in user per id): {$cntNew}");

    // MODIFIED: gleiche id, abweichender Feldwert
    // old_value = Wert in user (aktuell), new_value = Wert in tempuser (neu)
    $cntMod = 0;
    foreach ($diffFields as $field) {
        $n = $pdo->exec("
            INSERT INTO `user_sync_diff`
                   (run_id, run_at, change_type, email, field_name, old_value, new_value)
            SELECT '{$runId}', '{$runAt}', 'MODIFIED',
                   t.email, '{$field}',
                   u.`{$field}`,
                   t.`{$field}`
            FROM `tempuser` t
            JOIN `user` u ON u.id = t.id
            WHERE NOT (u.`{$field}` <=> t.`{$field}`)
        ");
        if ($n > 0) {
            logInfo("    {$field}: {$n} Aenderung(en)");
        }
        $cntMod += $n;
    }
    logInfo("  Geaendert: {$cntMod} Feldaenderungen gesamt");
    logElapsed($t);

    // Alle Änderungen dieses Laufs auf die Konsole ausgeben
    $rows = $pdo->query("
        SELECT change_type, email, field_name, old_value, new_value
        FROM `user_sync_diff`
        WHERE run_id = '{$runId}'
        ORDER BY change_type, email, field_name
    ")->fetchAll();

    logBlank();
    logInfo("┌─────────────────────────────────────────────────────────────────┐");
    logInfo("│  DIFF-AUSGABE  run_id: {$runId}");
    logInfo("│  Neu: {$cntNew}  |  Geaendert: {$cntMod} Feldaenderungen");
    logInfo("├──────────────┬──────────────────────────┬────────────┬──────────────────────────┬──────────────────────────┤");
    logInfo("│ Typ          │ E-Mail                   │ Feld       │ Alt                      │ Neu                      │");
    logInfo("├──────────────┼──────────────────────────┼────────────┼──────────────────────────┼──────────────────────────┤");
    foreach ($rows as $row) {
        $type  = str_pad($row['change_type'], 12);
        $email = str_pad((string)($row['email']      ?? ''), 24);
        $field = str_pad((string)($row['field_name'] ?? ''), 10);
        $old   = str_pad(mb_strimwidth((string)($row['old_value'] ?? ''), 0, 24, '…'), 24);
        $new   = str_pad(mb_strimwidth((string)($row['new_value'] ?? ''), 0, 24, '…'), 24);
        logInfo("│ {$type} │ {$email} │ {$field} │ {$old} │ {$new} │");
    }
    logInfo("└──────────────┴──────────────────────────┴────────────┴──────────────────────────┴──────────────────────────┘");
    logBlank();

    // -------------------------------------------------------------------------
    // 3. Aenderungen in user uebernehmen (in einer Transaktion)
    // -------------------------------------------------------------------------
    logStep(3, "Aenderungen in user uebernehmen");
    $t = microtime(true);

    $pdo->beginTransaction();

    // 3a. Neue Datensaetze: in tempuser vorhanden, aber nicht in user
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

    // 3b. Geaenderte Felder: UPDATE der diff-relevanten Felder per id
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

    $pdo->commit();
    logElapsed($t);

    $totalSec = round(microtime(true) - $scriptStart, 2);
    logInfo("Abgeschlossen. run_id={$runId}  Gesamtdauer: {$totalSec}s");

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "FEHLER: " . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, "  in " . $e->getFile() . " Zeile " . $e->getLine() . PHP_EOL);
    if (!empty($logFh)) {
        fwrite($logFh, "\n**FEHLER:** " . $e->getMessage() . "\n");
        fclose($logFh);
    }
    exit(1);
}

if (!empty($logFh)) fclose($logFh);

$next = __DIR__ . '/4_sanitize_user.php';
if (file_exists($next)) {
    passthru(PHP_BINARY . ' ' . escapeshellarg($next), $ec);
    if ($ec !== 0) exit($ec);
}
