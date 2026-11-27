<?php
declare(strict_types=1);
require_once dirname(__DIR__, 1) . '/config/bootstrap.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');

/**
 * Konfiguration
 */
$host = 'localhost';
$dbname = 'DHSADAPTER_STAGE';
$user = 'DHSADAPTER_STAGE_dbu_2';
$pass = dhsRequiredEnv('DHS_MIGRATED_SCERGKBGR_SYNC_USER_PHP_4B1D03BA_PASS_1');

$sourceTable = '`mitgliederliste-137`';
$targetTable = '`user`';

$defaultTokenPassword = dhsRequiredEnv('DHS_MIGRATED_SCERGKBGR_SYNC_USER_PHP_4B1D03BA_DEFAULTTOKENPASSWORD_1');

try {
    $pdo = new PDO(
        "mysql:host={$host};dbname={$dbname};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    echo "Starte Abgleich...\n";

    /**
     * Alle relevanten Datensätze aus der Mitgliederliste laden
     */
    $sqlSource = "
        SELECT
            `No_`,
            `Name`,
            `Name 2`,
            `Address`,
            `Address 2`,
            `City`,
            `Phone No_`,
            `Country_Region Code`,
            `Post Code`,
            `E-Mail`,
            `First Name`,
            `Middle Name`,
            `Surname`,
            `Job Title`,
            `Salutation Code`,
            `Address Status Code`
        FROM {$sourceTable}
        WHERE `E-Mail` IS NOT NULL
          AND TRIM(`E-Mail`) <> ''
    ";

    $stmtSource = $pdo->query($sqlSource);
    $sourceRows = $stmtSource->fetchAll();

    echo "Gefundene Mitgliederlisten-Datensätze mit E-Mail: " . count($sourceRows) . "\n";

    /**
     * Bereits vorhandene E-Mails aus user laden
     */
    $existingEmails = [];
    $stmtExisting = $pdo->query("
        SELECT LOWER(TRIM(email)) AS email
        FROM {$targetTable}
        WHERE email IS NOT NULL
          AND TRIM(email) <> ''
    ");

    foreach ($stmtExisting->fetchAll() as $row) {
        $existingEmails[$row['email']] = true;
    }

    echo "Bereits vorhandene user-E-Mails: " . count($existingEmails) . "\n";

    /**
     * Insert-Statement vorbereiten
     */
    $sqlInsert = "
        INSERT INTO {$targetTable} (
            id,
            access_token,
            city,
            email,
            firstname,
            lastname,
            onetimetoken,
            password,
            salutation,
            status,
            street,
            title,
            userid,
            username,
            zipcode,
            country,
            name,
            source
        ) VALUES (
            :id,
            :access_token,
            :city,
            :email,
            :firstname,
            :lastname,
            :onetimetoken,
            :password,
            :salutation,
            :status,
            :street,
            :title,
            :userid,
            :username,
            :zipcode,
            :country,
            :name,
            :source
        )
    ";

    $stmtInsert = $pdo->prepare($sqlInsert);

    $inserted = 0;
    $skippedExisting = 0;
    $skippedEmptyEmail = 0;
    $skippedDuplicateInSource = 0;

    $seenSourceEmails = [];

    $pdo->beginTransaction();

    foreach ($sourceRows as $row) {
        $emailRaw = $row['E-Mail'] ?? null;
        $email = $emailRaw !== null ? trim($emailRaw) : '';

        if ($email === '') {
            $skippedEmptyEmail++;
            continue;
        }

        $emailKey = mb_strtolower($email);

        // Doppelte E-Mails innerhalb der Mitgliederliste nur einmal verarbeiten
        if (isset($seenSourceEmails[$emailKey])) {
            $skippedDuplicateInSource++;
            continue;
        }
        $seenSourceEmails[$emailKey] = true;

        // Schon in user vorhanden?
        if (isset($existingEmails[$emailKey])) {
            $skippedExisting++;
            continue;
        }

        $street = trim((string)($row['Address'] ?? ''));
        $address2 = trim((string)($row['Address 2'] ?? ''));
        if ($address2 !== '') {
            $street = trim($street . ' ' . $address2);
        }

        $firstname = trim((string)($row['First Name'] ?? ''));
        $lastname  = trim((string)($row['Surname'] ?? ''));
        $fullName  = trim($firstname . ' ' . $lastname);

        // Falls Vor-/Nachname leer sind, auf Name/Name2 zurückfallen
        if ($fullName === '') {
            $name1 = trim((string)($row['Name'] ?? ''));
            $name2 = trim((string)($row['Name 2'] ?? ''));
            $fullName = trim($name1 . ' ' . $name2);
        }

        $idValue = null;
        if (!empty($row['No_']) && ctype_digit((string)$row['No_'])) {
            $idValue = (int)$row['No_'];
        }

        $stmtInsert->execute([
            ':id'            => $idValue,
            ':access_token'  => $defaultTokenPassword,
            ':city'          => trim((string)($row['City'] ?? '')) ?: null,
            ':email'         => $email,
            ':firstname'     => $firstname !== '' ? $firstname : null,
            ':lastname'      => $lastname !== '' ? $lastname : null,
            ':onetimetoken'  => $defaultTokenPassword,
            ':password'      => $defaultTokenPassword,
            ':salutation'    => trim((string)($row['Salutation Code'] ?? '')) ?: null,
            ':status'        => trim((string)($row['Address Status Code'] ?? '')) ?: null,
            ':street'        => $street !== '' ? $street : null,
            ':title'         => trim((string)($row['Job Title'] ?? '')) ?: null,
            ':userid'        => $email,
            ':username'      => $email,
            ':zipcode'       => trim((string)($row['Post Code'] ?? '')) ?: null,
            ':country'       => trim((string)($row['Country_Region Code'] ?? '')) ?: null,
            ':name'          => $fullName !== '' ? $fullName : null,
            ':source'        => 'mitgliederliste-147',
        ]);

        $existingEmails[$emailKey] = true;
        $inserted++;

        echo "Eingefügt: {$email}\n";
    }

    $pdo->commit();

    echo "\nFertig.\n";
    echo "Neu eingefügt: {$inserted}\n";
    echo "Übersprungen, bereits vorhanden: {$skippedExisting}\n";
    echo "Übersprungen, leere E-Mail: {$skippedEmptyEmail}\n";
    echo "Übersprungen, Dublette in Quelle: {$skippedDuplicateInSource}\n";

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    echo "Fehler: " . $e->getMessage() . "\n";
    exit(1);
}
