<?php
require_once __DIR__ . '/config/bootstrap.php';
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
$dbUser = dhsRequiredEnv('DHS_MIGRATED_SYNC_USER_SHORT_PHP_64FBE1CD_DBUSER_1');
$dbPass = dhsRequiredEnv('DHS_MIGRATED_SYNC_USER_SHORT_PHP_64FBE1CD_DBPASS_1');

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

$scriptStart = microtime(true);

function logInfo(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . "] {$msg}" . PHP_EOL;
}

function logStep(int $n, string $title): void {
    echo PHP_EOL;
    echo '[' . date('Y-m-d H:i:s') . "] ── Schritt {$n}: {$title}" . PHP_EOL;
}

function logElapsed(float $start): void {
    $sec = round(microtime(true) - $start, 2);
    echo '[' . date('Y-m-d H:i:s') . "]    (Dauer: {$sec}s)" . PHP_EOL;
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

try {
    // Quell-Tabellen zaehlen
    $cntUser   = (int) $pdo->query("SELECT COUNT(*) FROM `user`")->fetchColumn();
    $cntMitgl  = (int) $pdo->query("SELECT COUNT(*) FROM `{$mitglTable}`")->fetchColumn();
    $cntUserPw = (int) $pdo->query("SELECT COUNT(*) FROM `user` WHERE password IS NOT NULL AND password <> ''")->fetchColumn();
    logInfo("Quelldaten:");
    logInfo("  user                : {$cntUser} Datensaetze ({$cntUserPw} mit Passwort)");
    logInfo("  mitgliederliste-{$mitglVersion} : {$cntMitgl} Datensaetze");

    // Persistente Tabellen vor der Transaktion anlegen (DDL = implicit commit)
    logInfo("Stelle sicher dass Analyse-Tabellen existieren ...");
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
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_sync_duplicates` (
            id          BIGINT AUTO_INCREMENT PRIMARY KEY,
            run_id      VARCHAR(20)  NOT NULL,
            run_at      DATETIME     NOT NULL,
            dup_type    ENUM('ERROR','ALLOWED') NOT NULL COMMENT 'ERROR=gleiche id+email, ALLOWED=Familienaccount',
            user_id     VARCHAR(255) DEFAULT NULL,
            email       VARCHAR(255) DEFAULT NULL,
            occurrences INT          NOT NULL,
            INDEX idx_dup_run  (run_id),
            INDEX idx_dup_type (dup_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_sync_report` (
            id       BIGINT AUTO_INCREMENT PRIMARY KEY,
            run_id   VARCHAR(20)  NOT NULL,
            run_at   DATETIME     NOT NULL,
            category VARCHAR(100) NOT NULL,
            metric   VARCHAR(200) NOT NULL,
            value    TEXT         DEFAULT NULL,
            INDEX idx_report_run (run_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Pre-flight: Doubletten in Quelltabellen pruefen
    $dupMitglNo    = (int) $pdo->query("SELECT COUNT(*) - COUNT(DISTINCT `No_`) FROM `{$mitglTable}`")->fetchColumn();
    $dupMitglEmail = (int) $pdo->query("SELECT COUNT(*) - COUNT(DISTINCT LOWER(TRIM(`E-Mail`))) FROM `{$mitglTable}` WHERE `E-Mail` IS NOT NULL AND TRIM(`E-Mail`) <> ''")->fetchColumn();
    $dupUserEmail  = (int) $pdo->query("SELECT COUNT(*) - COUNT(DISTINCT email_norm) FROM `user` WHERE email IS NOT NULL AND TRIM(email) <> ''")->fetchColumn();
    logInfo("Doubletten-Pruefung Quelltabellen:");
    logInfo("  mitgliederliste-{$mitglVersion} No_       : " . ($dupMitglNo    > 0 ? "WARNUNG {$dupMitglNo} Duplikate -> werden dedupliziert" : "ok"));
    logInfo("  mitgliederliste-{$mitglVersion} E-Mail     : " . ($dupMitglEmail > 0 ? "WARNUNG {$dupMitglEmail} Duplikate -> werden dedupliziert" : "ok"));
    logInfo("  user email                     : " . ($dupUserEmail  > 0 ? "WARNUNG {$dupUserEmail} Duplikate -> werden dedupliziert" : "ok"));

    $pdo->beginTransaction();
    logInfo("Transaktion gestartet.");

    // -------------------------------------------------------------------------
    // 2. tempuser-Tabelle (frisch) anlegen
    // -------------------------------------------------------------------------
    logStep(2, "tempuser-Tabelle anlegen");
    $t = microtime(true);

    logInfo("  DROP TABLE IF EXISTS tempuser ...");
    $pdo->exec("DROP TABLE IF EXISTS `tempuser`");

    logInfo("  CREATE TABLE tempuser LIKE user ...");
    $pdo->exec("CREATE TABLE `tempuser` LIKE `user`");

    logInfo("  Index idx_tempuser_password ...");
    $pdo->exec("CREATE INDEX idx_tempuser_password   ON `tempuser` (`password`(64))");

    logInfo("  Index idx_tempuser_source ...");
    $pdo->exec("CREATE INDEX idx_tempuser_source     ON `tempuser` (`source`)");

    logInfo("  -> Tabelle und Indizes bereit.");
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 3. Datensaetze aus mitgliederliste-{$mitglVersion} -> tempuser (mit Mapping)
    // -------------------------------------------------------------------------
    logStep(3, "mitgliederliste-{$mitglVersion} -> tempuser");
    $t = microtime(true);
    logInfo("  Fuege {$cntMitgl} Datensaetze ein ...");

    $sqlInsertFromMitglieder = <<<SQL
        INSERT INTO `tempuser` (
            uid,
            id,
            userid,
            username,
            name,
            firstname,
            lastname,
            email,
            street,
            zipcode,
            city,
            country,
            salutation,
            title,
            status,
            source
        )
        SELECT
            ROW_NUMBER() OVER (ORDER BY m.`No_`)                          AS uid,
            m.`No_`                                                       AS id,
            m.`E-Mail`                                                    AS userid,
            m.`E-Mail`                                                    AS username,
            NULLIF(TRIM(CONCAT_WS(' ', m.`Name`, m.`Name 2`)), '')        AS name,
            NULLIF(TRIM(CONCAT_WS(' ', m.`First Name`, m.`Middle Name`)), '') AS firstname,
            m.`Surname`                                                   AS lastname,
            m.`E-Mail`                                                    AS email,
            NULLIF(TRIM(CONCAT_WS(' ', m.`Address 2`, m.`Address`)), '')  AS street,
            m.`Post Code`                                                 AS zipcode,
            m.`City`                                                      AS city,
            m.`Country_Region Code`                                       AS country,
            m.`Salutation Code`                                           AS salutation,
            m.`Job Title`                                                 AS title,
            m.`Address Status Code`                                       AS status,
            '{$mitglTable}'                                         AS source
        FROM (
            SELECT *,
                   ROW_NUMBER() OVER (PARTITION BY `No_`                    ORDER BY `No_`) AS rn_no,
                   ROW_NUMBER() OVER (PARTITION BY LOWER(TRIM(`E-Mail`))    ORDER BY `No_`) AS rn_email
            FROM `{$mitglTable}`
        ) m
        WHERE m.rn_no = 1 AND m.rn_email = 1
SQL;

    $countMitglieder = $pdo->exec($sqlInsertFromMitglieder);
    logInfo("  -> {$countMitglieder} von {$cntMitgl} Datensaetzen eingefuegt.");
    if ($countMitglieder !== $cntMitgl) {
        logInfo("  WARNUNG: Differenz von " . ($cntMitgl - $countMitglieder) . " Datensaetzen!");
    }
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 4. user -> tempuser, sofern E-Mail nicht in mitgliederliste-{$mitglVersion} vorkommt
    // -------------------------------------------------------------------------
    logStep(4, "user -> tempuser (nur nicht in mitgliederliste-{$mitglVersion})");
    $t = microtime(true);

    logInfo("  Ermittle Spaltenliste (ohne generierte Spalten) ...");
    $stmtCols = $pdo->query(
        "SELECT COLUMN_NAME
         FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = 'user'
           AND EXTRA NOT LIKE '%GENERATED%'
         ORDER BY ORDINAL_POSITION"
    );
    $colNames        = $stmtCols->fetchAll(PDO::FETCH_COLUMN);
    $userCols        = implode(', ', array_map(fn(string $c) => "`{$c}`",      $colNames));
    $userColsAliased = implode(', ', array_map(fn(string $c) => "u.`{$c}`",    $colNames));
    logInfo("  " . count($colNames) . " Spalten gefunden: " . implode(', ', $colNames));

    $sqlInsertRemainingUsers = <<<SQL
        INSERT INTO `tempuser` ({$userCols})
        SELECT {$userCols}
        FROM (
            SELECT {$userColsAliased},
                   ROW_NUMBER() OVER (PARTITION BY u.email_norm ORDER BY u.uid) AS rn
            FROM `user` u
            LEFT JOIN `{$mitglTable}` m
                   ON LOWER(TRIM(u.email)) = LOWER(TRIM(m.`E-Mail`))
                  AND u.email IS NOT NULL
                  AND m.`E-Mail` IS NOT NULL
            WHERE m.`E-Mail` IS NULL
        ) sub
        WHERE sub.rn = 1
SQL;

    $countRemaining = $pdo->exec($sqlInsertRemainingUsers);
    $skipped        = $cntUser - $countRemaining;
    logInfo("  -> {$countRemaining} Datensaetze aus user eingefuegt.");
    logInfo("     ({$skipped} bereits ueber mitgliederliste-{$mitglVersion} vorhanden, uebersprungen)");
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 5. Passwoerter aus user in tempuser uebernehmen
    // -------------------------------------------------------------------------
    logStep(5, "Passwoerter aus user -> tempuser (nur mitgliederliste-{$mitglVersion}-Eintraege)");
    $t = microtime(true);

    $cntMitglWithEmail = (int) $pdo->query(
        "SELECT COUNT(*) FROM `tempuser` WHERE source = '{$mitglTable}' AND email IS NOT NULL"
    )->fetchColumn();
    logInfo("  {$cntMitglWithEmail} Mitglieder-Eintraege mit E-Mail als Kandidaten.");

    // Hilfstabelle mit normalisierten E-Mails aus user anlegen, damit der JOIN
    // keinen Full-Table-Scan auf user benoetigt (LOWER/TRIM verhindert Indexnutzung).
    logInfo("  Baue Passwort-Lookup-Tabelle aus user ...");
    $pdo->exec("DROP TEMPORARY TABLE IF EXISTS `tmp_pw_lookup`");
    $pdo->exec("
        CREATE TEMPORARY TABLE `tmp_pw_lookup` (
            email_norm   VARCHAR(255) NOT NULL,
            password     VARCHAR(255),
            access_token VARCHAR(255),
            onetimetoken VARCHAR(255),
            token_type   VARCHAR(50),
            PRIMARY KEY (email_norm)
        ) AS
        SELECT
            LOWER(TRIM(email))  AS email_norm,
            MAX(password)       AS password,
            MAX(access_token)   AS access_token,
            MAX(onetimetoken)   AS onetimetoken,
            MAX(token_type)     AS token_type
        FROM `user`
        WHERE password IS NOT NULL AND password <> ''
          AND email IS NOT NULL
          AND TRIM(email) <> ''
        GROUP BY LOWER(TRIM(email))
    ");
    $cntLookup = (int) $pdo->query("SELECT COUNT(*) FROM `tmp_pw_lookup`")->fetchColumn();
    logInfo("  -> {$cntLookup} Eintraege in Lookup-Tabelle.");

    $sqlUpdatePasswords = <<<SQL
        UPDATE `tempuser` t
        JOIN `tmp_pw_lookup` p
          ON t.email_norm = p.email_norm
        SET
            t.password      = p.password,
            t.access_token  = COALESCE(t.access_token,  p.access_token),
            t.onetimetoken  = COALESCE(t.onetimetoken,  p.onetimetoken),
            t.token_type    = COALESCE(t.token_type,    p.token_type)
        WHERE t.source = '{$mitglTable}'
SQL;

    $countPwUpdated = $pdo->exec($sqlUpdatePasswords);
    $pdo->exec("DROP TEMPORARY TABLE IF EXISTS `tmp_pw_lookup`");
    $cntNoPw        = $cntMitglWithEmail - $countPwUpdated;
    logInfo("  -> Passwoerter fuer {$countPwUpdated} Datensaetze uebernommen.");
    logInfo("     ({$cntNoPw} Mitglieder ohne bekanntes Passwort)");
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 6. onetimetoken + access_token pauschal setzen
    // -------------------------------------------------------------------------
    logStep(6, "onetimetoken + access_token setzen");
    $t = microtime(true);

    $countTokens = $pdo->exec("UPDATE `tempuser` SET `onetimetoken` = 'oxQWRtaW', `access_token` = 'oxQWRtaW'");
    logInfo("  -> Tokens fuer {$countTokens} Datensaetze gesetzt.");
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 7. Sanity-Check
    // -------------------------------------------------------------------------
    logStep(7, "Sanity-Check");
    $totalTemp      = (int) $pdo->query("SELECT COUNT(*) FROM `tempuser`")->fetchColumn();
    $tempWithPw     = (int) $pdo->query("SELECT COUNT(*) FROM `tempuser` WHERE password IS NOT NULL AND password <> ''")->fetchColumn();
    $tempWithEmail  = (int) $pdo->query("SELECT COUNT(*) FROM `tempuser` WHERE email IS NOT NULL AND email <> ''")->fetchColumn();
    $tempFromMitgl  = (int) $pdo->query("SELECT COUNT(*) FROM `tempuser` WHERE source = '{$mitglTable}'")->fetchColumn();
    $tempFromUser   = (int) $pdo->query("SELECT COUNT(*) FROM `tempuser` WHERE source != '{$mitglTable}' OR source IS NULL")->fetchColumn();

    logInfo("  Erwartet : user({$cntUser}) + mitgliederliste({$cntMitgl}) - Schnittmenge");
    logInfo("  tempuser gesamt          : {$totalTemp}");
    logInfo("    davon aus mitglieder   : {$tempFromMitgl}");
    logInfo("    davon aus user         : {$tempFromUser}");
    logInfo("    mit E-Mail             : {$tempWithEmail}");
    logInfo("    mit Passwort           : {$tempWithPw}");
    $tempDupEmail = (int) $pdo->query("SELECT COUNT(*) - COUNT(DISTINCT email_norm) FROM `tempuser` WHERE email_norm IS NOT NULL")->fetchColumn();
    $tempDupId    = (int) $pdo->query("SELECT COUNT(*) - COUNT(DISTINCT id)         FROM `tempuser` WHERE id IS NOT NULL")->fetchColumn();
    logInfo("    Doubletten email_norm  : " . ($tempDupEmail > 0 ? "WARNUNG {$tempDupEmail}" : "0 (ok)"));
    logInfo("    Doubletten id          : " . ($tempDupId    > 0 ? "WARNUNG {$tempDupId}"    : "0 (ok)"));

    // -------------------------------------------------------------------------
    // 7b. Diff: tempuser vs. user -> user_sync_diff (Abgleich per id)
    // -------------------------------------------------------------------------
    logStep(7, "Diff tempuser <-> user (Abgleich per id)");
    $t     = microtime(true);
    $runId = date('Ymd_His');
    $runAt = date('Y-m-d H:i:s');

    // Filter: nur Datensaetze ohne echte E-Mail (leer oder *@keine.email)
    $emailFilter = "(t.email IS NULL OR TRIM(t.email) = '' OR t.email LIKE '%@keine.email')";

    // Neu angelegte Datensaetze: in tempuser vorhanden, aber keine id in user
    $cntNew = $pdo->exec("
        INSERT INTO `user_sync_diff` (run_id, run_at, change_type, email, field_name, old_value, new_value)
        SELECT '{$runId}', '{$runAt}', 'NEW', t.email,
               'created', NULL, 'Angelegt am {$runAt}'
        FROM `tempuser` t
        LEFT JOIN `user` u ON t.id = u.id
        WHERE u.id IS NULL
          AND {$emailFilter}
    ");
    logInfo("  Neu (kein Match in user per id): {$cntNew}");

    // Geaenderte Felder: gleiche id, aber unterschiedliche Werte (user -> tempuser)
    // old_value = Wert in user (vor Migration), new_value = Wert in tempuser (nach Migration)
    $diffFields = ['email','name','firstname','lastname','street','zipcode','city','country',
                   'salutation','title','status','userid','username'];
    $cntMod = 0;
    foreach ($diffFields as $field) {
        $n = $pdo->exec("
            INSERT INTO `user_sync_diff` (run_id, run_at, change_type, email, field_name, old_value, new_value)
            SELECT '{$runId}', '{$runAt}', 'MODIFIED', t.email,
                   '{$field}', u.`{$field}`, t.`{$field}`
            FROM `tempuser` t
            JOIN `user` u ON t.id = u.id
            WHERE NOT (u.`{$field}` <=> t.`{$field}`)
              AND {$emailFilter}
        ");
        if ($n > 0) {
            logInfo("    {$field}: {$n} Aenderung(en)");
        }
        $cntMod += $n;
    }
    logInfo("  Geaendert: {$cntMod} Feldaenderungen gesamt (user -> tempuser)");
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 8. Sicherheitskopie anlegen
    // -------------------------------------------------------------------------
    logStep(8, "Sicherheitskopie user-Tabelle");
    $t = microtime(true);
    $backupTable = 'user_backup_' . date('Ymd_His');
    logInfo("  Erstelle {$backupTable} ...");
    $pdo->exec("CREATE TABLE `{$backupTable}` AS SELECT * FROM `user`");
    $cntBackup = (int) $pdo->query("SELECT COUNT(*) FROM `{$backupTable}`")->fetchColumn();
    logInfo("  -> {$cntBackup} Datensaetze gesichert in `{$backupTable}`.");
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 9. user leeren und mit tempuser befuellen
    // -------------------------------------------------------------------------
    
    logStep(9, "user <- tempuser");
    $t = microtime(true);
    logInfo("  Leere user-Tabelle ({$cntUser} Datensaetze) ...");
    $pdo->exec("DELETE FROM `user`");
    logInfo("  Schreibe {$totalTemp} Datensaetze aus tempuser ...");
    $countInserted = $pdo->exec("INSERT INTO `user` ({$userCols}) SELECT {$userCols} FROM `tempuser`");
    logInfo("  -> {$countInserted} Datensaetze in user geschrieben.");
    logElapsed($t);

    $pdo->commit();

    // -------------------------------------------------------------------------
    // 10. Finaler Check: Doubletten + Vergleich user <-> Backup + Report
    // -------------------------------------------------------------------------
    logStep(10, "Finaler Check: Doubletten, Backup-Vergleich, Report");
    $t = microtime(true);

    $stmtReport = $pdo->prepare(
        "INSERT INTO `user_sync_report` (run_id, run_at, category, metric, value) VALUES (?, ?, ?, ?, ?)"
    );
    $stmtDup = $pdo->prepare(
        "INSERT INTO `user_sync_duplicates` (run_id, run_at, dup_type, user_id, email, occurrences) VALUES (?, ?, ?, ?, ?, ?)"
    );

    // -- Doubletten-Analyse in user ----------------------------------------
    logInfo("  Analysiere Doubletten in user ...");

    // ERROR: gleiche id UND gleiche email
    $errDups = $pdo->query("
        SELECT id, email, COUNT(*) AS occurrences
        FROM `user`
        GROUP BY id, email
        HAVING COUNT(*) > 1
        ORDER BY occurrences DESC
    ")->fetchAll();
    foreach ($errDups as $row) {
        $stmtDup->execute([$runId, $runAt, 'ERROR', $row['id'], $row['email'], $row['occurrences']]);
    }
    $cntErrDup = count($errDups);
    logInfo("  Fehler-Doubletten (id + email identisch) : {$cntErrDup}");
    $stmtReport->execute([$runId, $runAt, 'Doubletten', 'Fehler-Doubletten (id+email)', $cntErrDup]);

    // ALLOWED: gleiche id, verschiedene emails (Familienaccount)
    $allowedDups = $pdo->query("
        SELECT id, COUNT(DISTINCT email_norm) AS email_count, COUNT(*) AS occurrences
        FROM `user`
        GROUP BY id
        HAVING COUNT(*) > 1 AND COUNT(DISTINCT email_norm) > 1
        ORDER BY occurrences DESC
    ")->fetchAll();
    foreach ($allowedDups as $row) {
        $stmtDup->execute([$runId, $runAt, 'ALLOWED', $row['id'], null, $row['occurrences']]);
    }
    $cntAllowedDup = count($allowedDups);
    logInfo("  Erlaubte Doubletten (Familienaccount, id mit versch. Email): {$cntAllowedDup}");
    $stmtReport->execute([$runId, $runAt, 'Doubletten', 'Erlaubte Doubletten (Familienaccount)', $cntAllowedDup]);

    // -- Vergleich user <-> Backup -----------------------------------------
    logInfo("  Vergleiche user <-> {$backupTable} ...");

    $cntOnlyInBackup = (int) $pdo->query("
        SELECT COUNT(*) FROM `{$backupTable}` b
        LEFT JOIN `user` u ON b.id = u.id
        WHERE u.id IS NULL
    ")->fetchColumn();

    $cntOnlyInUser = (int) $pdo->query("
        SELECT COUNT(*) FROM `user` u
        LEFT JOIN `{$backupTable}` b ON u.id = b.id
        WHERE b.id IS NULL
    ")->fetchColumn();

    $cntEmailChanged = (int) $pdo->query("
        SELECT COUNT(*) FROM `user` u
        JOIN `{$backupTable}` b ON u.id = b.id
        WHERE NOT (u.email_norm <=> b.email_norm)
    ")->fetchColumn();

    $cntUnchanged = (int) $pdo->query("
        SELECT COUNT(*) FROM `user` u
        JOIN `{$backupTable}` b ON u.id = b.id
        WHERE (u.email_norm <=> b.email_norm)
    ")->fetchColumn();

    logInfo("    Nur im Backup (entfernt)      : {$cntOnlyInBackup}");
    logInfo("    Nur in user (neu)             : {$cntOnlyInUser}");
    logInfo("    id gleich, Email geaendert    : {$cntEmailChanged}");
    logInfo("    Unveraendert (id + email)     : {$cntUnchanged}");

    $stmtReport->execute([$runId, $runAt, 'Backup-Vergleich', 'Nur im Backup (entfernt)',    $cntOnlyInBackup]);
    $stmtReport->execute([$runId, $runAt, 'Backup-Vergleich', 'Nur in user (neu hinzu)',     $cntOnlyInUser]);
    $stmtReport->execute([$runId, $runAt, 'Backup-Vergleich', 'Email geaendert (gleiche id)',$cntEmailChanged]);
    $stmtReport->execute([$runId, $runAt, 'Backup-Vergleich', 'Unveraendert',                $cntUnchanged]);

    // -- Migrationsstatistik in Report schreiben ---------------------------
    $cntUserFinal = (int) $pdo->query("SELECT COUNT(*) FROM `user`")->fetchColumn();
    $stmtReport->execute([$runId, $runAt, 'Migration', 'Quelltabelle mitgliederliste',  $cntMitgl]);
    $stmtReport->execute([$runId, $runAt, 'Migration', 'Quelltabelle user (vorher)',     $cntUser]);
    $stmtReport->execute([$runId, $runAt, 'Migration', 'user gesamt (nachher)',          $cntUserFinal]);
    $stmtReport->execute([$runId, $runAt, 'Migration', 'Backup-Tabelle',                $backupTable]);
    $stmtReport->execute([$runId, $runAt, 'Migration', 'Gesamtdauer (s)',               round(microtime(true) - $scriptStart, 2)]);

    // -- Adress-Abgleich user <-> mitgliederliste (per id = No_) ----------
    logInfo("  Adress-Abgleich user <-> {$mitglTable} ...");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_sync_address_diff` (
            id          BIGINT AUTO_INCREMENT PRIMARY KEY,
            run_id      VARCHAR(20)  NOT NULL,
            run_at      DATETIME     NOT NULL,
            user_id     VARCHAR(255) DEFAULT NULL,
            email       VARCHAR(255) DEFAULT NULL,
            field_name  VARCHAR(50)  NOT NULL,
            user_value  TEXT         DEFAULT NULL,
            mitgl_value TEXT         DEFAULT NULL,
            INDEX idx_adrdiff_run (run_id),
            INDEX idx_adrdiff_id  (user_id(100))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Mitgliederliste-Ausdrücke pro Adressfeld (entspricht Mapping in Schritt 3)
    $addrFields = [
        'street'  => "NULLIF(TRIM(CONCAT_WS(' ', m.`Address 2`, m.`Address`)), '')",
        'zipcode' => "NULLIF(TRIM(m.`Post Code`), '')",
        'city'    => "NULLIF(TRIM(m.`City`), '')",
        'country' => "NULLIF(TRIM(m.`Country_Region Code`), '')",
    ];

    $cntAddrDiff     = 0;
    $addrFieldCounts = [];
    foreach ($addrFields as $userField => $mitglExpr) {
        $n = $pdo->exec("
            INSERT INTO `user_sync_address_diff`
                (run_id, run_at, user_id, email, field_name, user_value, mitgl_value)
            SELECT '{$runId}', '{$runAt}',
                   u.id, u.email, '{$userField}',
                   u.`{$userField}`,
                   {$mitglExpr}
            FROM `user` u
            JOIN `{$mitglTable}` m ON u.id = m.`No_`
            WHERE NOT (u.`{$userField}` <=> {$mitglExpr})
        ");
        $addrFieldCounts[$userField] = $n;
        if ($n > 0) {
            logInfo("    {$userField}: {$n} Abweichung(en)");
        }
        $stmtReport->execute([$runId, $runAt, 'Adress-Abgleich', $userField, $n]);
        $cntAddrDiff += $n;
    }

    $cntNoMatch = (int) $pdo->query("
        SELECT COUNT(*) FROM `user` u
        LEFT JOIN `{$mitglTable}` m ON u.id = m.`No_`
        WHERE m.`No_` IS NULL AND u.id IS NOT NULL AND u.id <> ''
    ")->fetchColumn();

    logInfo("  Adress-Abweichungen gesamt        : {$cntAddrDiff}");
    logInfo("  user-Eintraege ohne Mitglieder-Match: {$cntNoMatch}");
    $stmtReport->execute([$runId, $runAt, 'Adress-Abgleich', 'Gesamt Abweichungen',        $cntAddrDiff]);
    $stmtReport->execute([$runId, $runAt, 'Adress-Abgleich', 'user ohne Mitglieder-Match', $cntNoMatch]);

    logElapsed($t);

    // -- Report-Ausgabe ----------------------------------------------------
    echo PHP_EOL;
    logInfo("┌─────────────────────────────────────────────────────┐");
    logInfo("│  REPORT run_id: {$runId}");
    logInfo("├─────────────────────────────────────────────────────┤");
    logInfo("│  MIGRATION");
    logInfo("│    mitgliederliste         : {$cntMitgl}");
    logInfo("│    user vorher             : {$cntUser}");
    logInfo("│    user nachher            : {$cntUserFinal}");
    logInfo("├─────────────────────────────────────────────────────┤");
    logInfo("│  DOUBLETTEN");
    logInfo("│    Fehler (id+email gleich): {$cntErrDup}");
    logInfo("│    Erlaubt (Familienaccount): {$cntAllowedDup}");
    logInfo("├─────────────────────────────────────────────────────┤");
    logInfo("│  BACKUP-VERGLEICH vs. {$backupTable}");
    logInfo("│    Entfernt                : {$cntOnlyInBackup}");
    logInfo("│    Neu hinzu               : {$cntOnlyInUser}");
    logInfo("│    Email geaendert         : {$cntEmailChanged}");
    logInfo("│    Unveraendert            : {$cntUnchanged}");
    logInfo("├─────────────────────────────────────────────────────┤");
    logInfo("│  ADRESS-ABGLEICH user <-> {$mitglTable}");
    logInfo("│    street  : " . ($addrFieldCounts['street']  ?? 0) . " Abweichung(en)");
    logInfo("│    zipcode : " . ($addrFieldCounts['zipcode'] ?? 0) . " Abweichung(en)");
    logInfo("│    city    : " . ($addrFieldCounts['city']    ?? 0) . " Abweichung(en)");
    logInfo("│    country : " . ($addrFieldCounts['country'] ?? 0) . " Abweichung(en)");
    logInfo("│    Gesamt  : {$cntAddrDiff}  |  ohne Match: {$cntNoMatch}");
    logInfo("└─────────────────────────────────────────────────────┘");

    $totalSec = round(microtime(true) - $scriptStart, 2);
    echo PHP_EOL;
    logInfo("Migration erfolgreich abgeschlossen. Gesamtdauer: {$totalSec}s");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
        logInfo("Transaktion zurueckgerollt.");
    }
    fwrite(STDERR, "FEHLER: " . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, "  in " . $e->getFile() . " Zeile " . $e->getLine() . PHP_EOL);
    exit(1);
}
