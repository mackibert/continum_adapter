<?php
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';
/**
 * Mapping: mitgliederliste-{version} -> tempuser
 *
 * Liest die aktuelle Versionsnummer aus version.php und schreibt die
 * gemappten Datensaetze in `tempuser`.
 *
 * Deduplizierung:
 *  - Pro `No_` nur eine Zeile (rn_no = 1).
 *  - Pro normalisierter Mailadresse (LOWER+TRIM) nur eine Zeile (rn_email = 1).
 *  - Datensaetze ohne Mail (NULL oder Leerstring) werden NICHT zusammengefasst,
 *    sondern alle einzeln uebernommen. Der Partitionsschluessel wird in diesem
 *    Fall pro `No_` synthetisch eindeutig gemacht.
 *  - Leere/whitespace-Mails werden in den Zielspalten auf NULL normalisiert,
 *    damit UNIQUE-Indizes auf userid/username/email nicht auf '' kollidieren.
 */

$dbHost = 'app01-live';
$dbName = 'DHSADAPTER_STAGE';
$dbUser = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_2_USER_FROM_MITGLIEDERLISTE_PHP_6DB6BBA0_DBUSER_1');
$dbPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_2_USER_FROM_MITGLIEDERLISTE_PHP_6DB6BBA0_DBPASS_1');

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
if ($logFh) fwrite($logFh, "\n## 2 – user_from_mitgliederliste\n\n");

try {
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

    // tempuser anlegen falls nicht vorhanden, sonst leeren
    $pdo->exec("CREATE TABLE IF NOT EXISTS `tempuser` LIKE `user`");
    $pdo->exec("DELETE FROM `tempuser`");

    $count = $pdo->exec(<<<SQL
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
            ROW_NUMBER() OVER (ORDER BY m.`No_`)                               AS uid,
            m.`No_`                                                            AS id,
            NULLIF(TRIM(m.`E-Mail`), '')                                       AS userid,
            NULLIF(TRIM(m.`E-Mail`), '')                                       AS username,
            NULLIF(TRIM(CONCAT_WS(' ', m.`Name`, m.`Name 2`)), '')             AS name,
            NULLIF(TRIM(CONCAT_WS(' ', m.`First Name`, m.`Middle Name`)), '')  AS firstname,
            m.`Surname`                                                        AS lastname,
            NULLIF(TRIM(m.`E-Mail`), '')                                       AS email,
            NULLIF(TRIM(CONCAT_WS(' ', m.`Address 2`, m.`Address`)), '')       AS street,
            m.`Post Code`                                                      AS zipcode,
            m.`City`                                                           AS city,
            m.`Country_Region Code`                                            AS country,
            m.`Salutation Code`                                                AS salutation,
            m.`Job Title`                                                      AS title,
            m.`Address Status Code`                                            AS status,
            '{$mitglTable}'                                                    AS source
        FROM (
            SELECT *,
                   ROW_NUMBER() OVER (
                       PARTITION BY `No_`
                       ORDER BY `No_`
                   ) AS rn_no,
                   ROW_NUMBER() OVER (
                       PARTITION BY
                           CASE
                               WHEN `E-Mail` IS NULL OR TRIM(`E-Mail`) = ''
                                    THEN CONCAT('__no_email__:', `No_`)
                               ELSE LOWER(TRIM(`E-Mail`))
                           END
                       ORDER BY `No_`
                   ) AS rn_email
            FROM `{$mitglTable}`
        ) m
        WHERE m.rn_no = 1 AND m.rn_email = 1
SQL);

    $logLine = "{$count} Datensaetze aus {$mitglTable} in tempuser geschrieben.";
    echo $logLine . PHP_EOL;
    if ($logFh) fwrite($logFh, "- {$logLine}\n");

} catch (Throwable $e) {
    fwrite(STDERR, "FEHLER: " . $e->getMessage() . PHP_EOL);
    if ($logFh) {
        fwrite($logFh, "\n**FEHLER:** " . $e->getMessage() . "\n");
        fclose($logFh);
    }
    exit(1);
}

if ($logFh) fclose($logFh);

$next = __DIR__ . '/3_merge_tempuser_to_user.php';
if (file_exists($next)) {
    passthru(PHP_BINARY . ' ' . escapeshellarg($next), $ec);
    if ($ec !== 0) exit($ec);
}
