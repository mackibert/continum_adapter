<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');

/**
 * Konfiguration
 */
$baseDir      = __DIR__;
$versionFile  = $baseDir . '/version.php';

// DB Hosteurope (Quelle)
$srcDsn  = 'mysql:host=vwp3955.webpack.hosteurope.de;dbname=db1015006-2;charset=utf8mb4';
$srcUser = 'db1015006-z2wei';
$srcPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_SYNC_MITGLIEDER_PHP_D8ABC9B6_SRCPASS_1');

// DB Continum (Ziel)
$dstDsn  = 'mysql:host=app01-live;dbname=DHSADAPTER_TEST;charset=utf8mb4';
$dstUser = 'DHSADAPTER_TEST_dbu_1';
$dstPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_SYNC_MITGLIEDER_PHP_D8ABC9B6_DSTPASS_1');

// Name der Quelltabelle
$sourceTableName = 'mitgliederliste';

// Spaltenliste der Tabelle (in Reihenfolge)
$columns = [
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
 * Helper für Markdown-Logging
 */
function sync_log($fh, string $text): void {
    fwrite($fh, $text . "\n");
}

try {
    /**
     * 3. Version lesen, erhöhen und speichern
     */
    if (!file_exists($versionFile)) {
        // Falls es die Datei noch nicht gibt, mit 0 starten
        file_put_contents($versionFile, "0");
    }

    $versionStr     = trim((string)file_get_contents($versionFile));
    $currentVersion = is_numeric($versionStr) ? (int)$versionStr : 0;
    $newVersion     = $currentVersion + 1;
    $prevVersion    = $currentVersion; // für späteren Vergleich

    file_put_contents($versionFile, (string)$newVersion);

    //  Markdown-Datei für diese Version öffnen
    $syncMdPath = $baseDir . "/sync-{$newVersion}.md";
    $syncFh = fopen($syncMdPath, 'a');
    if (!$syncFh) {
        throw new RuntimeException("Konnte sync-{$newVersion}.md nicht öffnen.");
    }

    sync_log($syncFh, "# Sync Version {$newVersion}");
    sync_log($syncFh, '');
    sync_log($syncFh, "## Schritt 1 – Version");
    sync_log($syncFh, "- Alte Version: **{$currentVersion}**");
    sync_log($syncFh, "- Neue Version: **{$newVersion}**");
    sync_log($syncFh, '');

    /**
     * 1. & 2. Verbindungen zu den beiden Datenbankservern aufbauen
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
    sync_log($syncFh, '');

    /**
     * 4. Kopie der Tabelle "mitgliederliste" auf Continum anlegen:
     *    mitgliederliste-{Versionsnummer}
     */

    $newTableName = "mitgliederliste-{$newVersion}";

    // Struktur der Quelltabelle von Hosteurope holen
    $showCreateStmt = $srcPdo->query("SHOW CREATE TABLE `{$sourceTableName}`");
    $createRow      = $showCreateStmt->fetch();
    if (!$createRow || !isset($createRow['Create Table'])) {
        throw new RuntimeException("Konnte 'SHOW CREATE TABLE {$sourceTableName}' nicht ausführen.");
    }

    $createSql = $createRow['Create Table'];

    // Tabellennamen im CREATE-Statement anpassen
    // Ersetzt nur das erste Vorkommen von `mitgliederliste`
    $createSql = preg_replace(
        '/CREATE TABLE\s+`' . preg_quote($sourceTableName, '/') . '`/i',
        'CREATE TABLE `' . $newTableName . '`',
        $createSql,
        1
    );

    // CREATE TABLE auf Continum ausführen
    $dstPdo->exec("DROP TABLE IF EXISTS `{$newTableName}`");
    $dstPdo->exec($createSql);

    // Daten von Hosteurope lesen
    $colListBacktick = implode(', ', array_map(fn($c) => "`{$c}`", $columns));
    $selectSql = "SELECT {$colListBacktick} FROM `{$sourceTableName}`";
    $selectStmt = $srcPdo->query($selectSql);

    // INSERT auf Continum vorbereiten
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    $insertSql = "INSERT INTO `{$newTableName}` ({$colListBacktick}) VALUES ({$placeholders})";
    $insertStmt = $dstPdo->prepare($insertSql);

    $dstPdo->beginTransaction();
    $rowCount = 0;

    while ($row = $selectStmt->fetch()) {
        $values = [];
        foreach ($columns as $col) {
            $values[] = $row[$col] ?? null;
        }
        $insertStmt->execute($values);
        $rowCount++;
    }

    $dstPdo->commit();

    sync_log($syncFh, "## Schritt 3 – Kopie der Mitgliederliste angelegt");
    sync_log($syncFh, "- Neue Tabelle auf Continum: `{$newTableName}`");
    sync_log($syncFh, "- Übertragene Datensätze: **{$rowCount}**");
    sync_log($syncFh, '');

    /**
     * 5. Differenz der beiden letzten Mitgliederlisten ermitteln
     *    Tabellen: mitgliederliste-{Versionsnummer} und mitgliederliste-{Versionsnummer-1}
     */
    $changesCount = 0;
    $changedIds   = [];

    if ($prevVersion > 0) {
        $prevTableName = "mitgliederliste-{$prevVersion}";

        // Prüfen, ob die alte Tabelle existiert
        $checkStmt = $dstPdo->prepare("SHOW TABLES LIKE :t");
        $checkStmt->execute([':t' => $prevTableName]);
        $existsPrev = (bool)$checkStmt->fetchColumn();

        if ($existsPrev) {
            sync_log($syncFh, "## Schritt 4 – Differenzen ermitteln");
            sync_log($syncFh, "- Neue Tabelle: `{$newTableName}`");
            sync_log($syncFh, "- Vorherige Tabelle: `{$prevTableName}`");

            // SQL für Differenzen: neue + geänderte Datensätze
            $diffSql = "
                SELECT m.`No_`
                FROM `{$newTableName}` m
                LEFT JOIN `{$prevTableName}` o
                    ON m.`No_` = o.`No_`
                WHERE
                    o.`No_` IS NULL
                    OR (
                        COALESCE(m.`Name`, '')                <> COALESCE(o.`Name`, '') OR
                        COALESCE(m.`Name 2`, '')              <> COALESCE(o.`Name 2`, '') OR
                        COALESCE(m.`Address`, '')             <> COALESCE(o.`Address`, '') OR
                        COALESCE(m.`Address 2`, '')           <> COALESCE(o.`Address 2`, '') OR
                        COALESCE(m.`City`, '')                <> COALESCE(o.`City`, '') OR
                        COALESCE(m.`Phone No_`, '')           <> COALESCE(o.`Phone No_`, '') OR
                        COALESCE(m.`Country_Region Code`, '') <> COALESCE(o.`Country_Region Code`, '') OR
                        COALESCE(m.`Post Code`, '')           <> COALESCE(o.`Post Code`, '') OR
                        COALESCE(m.`E-Mail`, '')              <> COALESCE(o.`E-Mail`, '') OR
                        COALESCE(m.`First Name`, '')          <> COALESCE(o.`First Name`, '') OR
                        COALESCE(m.`Middle Name`, '')         <> COALESCE(o.`Middle Name`, '') OR
                        COALESCE(m.`Surname`, '')             <> COALESCE(o.`Surname`, '') OR
                        COALESCE(m.`Job Title`, '')           <> COALESCE(o.`Job Title`, '') OR
                        COALESCE(m.`Salutation Code`, '')     <> COALESCE(o.`Salutation Code`, '') OR
                        COALESCE(m.`Address Status Code`, '') <> COALESCE(o.`Address Status Code`, '')
                    )
            ";

            $diffStmt = $dstPdo->query($diffSql);
            while ($row = $diffStmt->fetch()) {
                if (!empty($row['No_'])) {
                    $changedIds[] = $row['No_'];
                }
            }

            $changesCount = count($changedIds);

            sync_log($syncFh, "- Gefundene geänderte/neu hinzugekommene Datensätze: **{$changesCount}**");
            sync_log($syncFh, '');
        } else {
            sync_log($syncFh, "## Schritt 4 – Differenzen ermitteln");
            sync_log($syncFh, "- Vorherige Tabelle `{$prevTableName}` existiert nicht auf Continum.");
            sync_log($syncFh, "- Es werden keine Differenzen berechnet.");
            sync_log($syncFh, '');
        }
    } else {
        sync_log($syncFh, "## Schritt 4 – Differenzen ermitteln");
        sync_log($syncFh, "- Es existiert keine vorherige Version (Version 0).");
        sync_log($syncFh, "- Es werden keine Differenzen berechnet.");
        sync_log($syncFh, '');
    }

    /**
     * 6. IDs der geänderten Datensätze in CSV schreiben
     */
    if ($changesCount > 0) {
        $csvPath = $baseDir . "/changes-{$newVersion}.csv";
        $csvFh = fopen($csvPath, 'w');
        if (!$csvFh) {
            throw new RuntimeException("Konnte {$csvPath} nicht öffnen.");
        }

        // Header
        fputcsv($csvFh, ['No_']);

        foreach ($changedIds as $id) {
            fputcsv($csvFh, [$id]);
        }

        fclose($csvFh);

        sync_log($syncFh, "## Schritt 5 – CSV mit Änderungen");
        sync_log($syncFh, "- Datei: `changes-{$newVersion}.csv`");
        sync_log($syncFh, "- Anzahl IDs: **{$changesCount}**");
        sync_log($syncFh, '');
    } else {
        sync_log($syncFh, "## Schritt 5 – CSV mit Änderungen");
        sync_log($syncFh, "- Keine geänderten Datensätze gefunden oder Differenzen nicht berechnet.");
        sync_log($syncFh, '');
    }

    fclose($syncFh);

    echo "Sync Version {$newVersion} erfolgreich abgeschlossen.\n";
    echo "Markdown: {$syncMdPath}\n";
    if ($changesCount > 0) {
        echo "Changes CSV: changes-{$newVersion}.csv\n";
    }

} catch (Throwable $e) {
    // Falls das Markdown-File schon offen war, Fehler dort dokumentieren
    if (isset($syncFh) && is_resource($syncFh)) {
        sync_log($syncFh, "## Fehler");
        sync_log($syncFh, "- " . $e->getMessage());
        sync_log($syncFh, '');
        fclose($syncFh);
    }

    // Fehler auch nach außen ausgeben
    echo "Fehler beim Sync: " . $e->getMessage() . "\n";
    exit(1);
}
