<?php
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';
/**
 * check_frbobject + Konsistenz-Abgleich gegen mitgliederliste-{version}
 *
 * Ablauf:
 *  2) Diagnose: Welche frbobject-Datensaetze (letzte 3 Wochen) haben keinen
 *     Treffer in user? (E-Mail-Vergleich, case-insensitive)
 *  3) Diese Datensaetze in user nachtragen (PHP-seitig normalisiert)
 *  4) user-Datensaetze, die weder in tempuser noch in frbobject (3 Wochen)
 *     auftauchen, werden (mit Ausnahmen) auf status = 'deprecated' gesetzt.
 *  5) user.userid und user.username auf den Wert von user.email ziehen.
 *  6) Finaler Abgleich: ALLE Mitglieder aus mitgliederliste-{version},
 *     die in user fehlen (per id), werden ergaenzt – unabhaengig vom
 *     Address-Status-Code. Der Status wird 1:1 aus der Mitgliederliste
 *     uebernommen.
 *  7) Konsolidierung user vs. mitgliederliste-{version}:
 *      - user ohne Match in mitgliederliste   -> unangetastet
 *      - user mit Match (id ODER email)       -> behalten
 *        (Doubletten mit gleicher id UND email: hoechste uid gewinnt)
 *
 * Hinweis: Der Abgleich gegen user erfolgt
 *  - in Schritt 2/3/4 ueber LOWER(TRIM(email))
 *  - in Schritt 6 ueber id (= No_ aus mitgliederliste)
 *  - in Schritt 7 ueber id ODER email
 */

// -----------------------------------------------------------------------------
// 1. DB-Verbindung
// -----------------------------------------------------------------------------
$dbHost = 'app01-live';
$dbName = 'DHSADAPTER_STAGE';
$dbUser = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_5_CHECK_FRBOBJECT_PHP_2604FC76_DBUSER_1');
$dbPass = dhsRequiredEnv('DHS_MIGRATED_TOPICS_NAV_SYNC_NEU_5_CHECK_FRBOBJECT_PHP_2604FC76_DBPASS_1');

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
if ($logFh) fwrite($logFh, "\n## 5 – check_frbobject\n\n");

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
// 2. frbobject-Abgleich: Datensaetze in frbobject, nicht in user (per E-Mail)
// -----------------------------------------------------------------------------
try {
    logStep(2, "frbobject <-> user Abgleich per E-Mail");
    $t = microtime(true);

    $cutoff = date('Y-m-d', strtotime('-3 weeks'));
    logInfo("  Betrachtungszeitraum: ab {$cutoff} (letzte 3 Wochen)");

    $cntFrb      = (int) $pdo->query("SELECT COUNT(*) FROM `frbobject` WHERE `timestamp` >= '{$cutoff}'")->fetchColumn();
    $cntFrbEmail = (int) $pdo->query("SELECT COUNT(*) FROM `frbobject` WHERE `timestamp` >= '{$cutoff}' AND email IS NOT NULL AND TRIM(email) <> ''")->fetchColumn();
    $cntUser     = (int) $pdo->query("SELECT COUNT(*) FROM `user`")->fetchColumn();
    logInfo("  frbobject gesamt          : {$cntFrb}");
    logInfo("  frbobject mit E-Mail      : {$cntFrbEmail}");
    logInfo("  user gesamt               : {$cntUser}");

    // Datensaetze in frbobject ohne Treffer in user (case-insensitiver E-Mail-Vergleich)
    $missing = $pdo->query("
        SELECT f.id,
               f.email,
               f.first_name,
               f.last_name,
               f.post_code,
               f.city,
               f.country,
               f.timestamp,
               f.type,
               f.source_name
        FROM `frbobject` f
        LEFT JOIN `user` u
               ON LOWER(TRIM(f.email)) = LOWER(TRIM(u.email))
        WHERE u.email IS NULL
          AND f.email IS NOT NULL
          AND TRIM(f.email) <> ''
          AND f.`timestamp` >= '{$cutoff}'
        ORDER BY f.email, f.id
    ")->fetchAll();

    $cntMissing = count($missing);
    logInfo("  In frbobject, nicht in user: {$cntMissing}");
    logElapsed($t);

    logBlank();
    logInfo("┌──────────────────────────────────────────────────────────────────────────────────┐");
    logInfo("│  FRBOBJECT NICHT IN USER  ({$cntMissing} Datensaetze)");
    logInfo("├──────┬──────────────────────────────┬────────────────┬────────────────┬──────────────────────┬────────────┬──────────────────────┤");
    logInfo("│  id  │ E-Mail                       │ Vorname        │ Nachname       │ Ort                  │ Datum      │ Typ / Quelle         │");
    logInfo("├──────┼──────────────────────────────┼────────────────┼────────────────┼──────────────────────┼────────────┼──────────────────────┤");
    foreach ($missing as $row) {
        $id      = str_pad((string)($row['id']          ?? ''), 4,  ' ', STR_PAD_LEFT);
        $email   = str_pad(mb_strimwidth((string)($row['email']       ?? ''), 0, 28, '…'), 28);
        $fname   = str_pad(mb_strimwidth((string)($row['first_name']  ?? ''), 0, 14, '…'), 14);
        $lname   = str_pad(mb_strimwidth((string)($row['last_name']   ?? ''), 0, 14, '…'), 14);
        $city    = str_pad(mb_strimwidth((string)($row['city']        ?? ''), 0, 20, '…'), 20);
        $date    = str_pad((string)($row['timestamp']   ?? ''), 10);
        $typesrc = str_pad(mb_strimwidth(
            trim(($row['type'] ?? '') . ' ' . ($row['source_name'] ?? '')), 0, 20, '…'
        ), 20);
        logInfo("│ {$id} │ {$email} │ {$fname} │ {$lname} │ {$city} │ {$date} │ {$typesrc} │");
    }
    logInfo("└──────┴──────────────────────────────┴────────────────┴────────────────┴──────────────────────┴────────────┴──────────────────────┘");
    logBlank();

    $totalSec = round(microtime(true) - $scriptStart, 2);
    logInfo("Abgleich abgeschlossen. Gesamtdauer: {$totalSec}s");

    // -------------------------------------------------------------------------
    // 3. Geplante Inserts anzeigen, dann ausfuehren
    // -------------------------------------------------------------------------
    logStep(3, "frbobject -> user (nur neue Datensaetze)");
    $t = microtime(true);

    $maxUid = (int)$pdo->query("SELECT COALESCE(MAX(uid), 0) FROM `user`")->fetchColumn();
    logInfo("  Aktuell hoechste uid in user: {$maxUid}");

    function mapCountry(string $raw): string {
        $v = strtoupper(trim($raw));
        if ($v === '') return 'DE';
        if (in_array($v, ['D','DE','DEU','GERMANY','DEUTSCHLAND'], true)) return 'DE';
        if (in_array($v, ['A','AT','AUT','AUSTRIA','ÖSTERREICH','OESTERREICH'], true)) return 'AT';
        if (in_array($v, ['CH','CHE','SWITZERLAND','SCHWEIZ'], true)) return 'CH';
        return mb_strlen(trim($raw)) >= 2 ? $v : 'DE';
    }

    function mapSalutation(string $raw): ?string {
        switch (strtoupper(trim($raw))) {
            case '1': case 'HERR': case 'HR': case 'MR': case 'MISTER': return 'Herr';
            case '2': case 'FRAU': case 'FR': case 'MRS': case 'MS': case 'MISS': return 'Frau';
            case 'FAMILIE': return 'Familie';
        }
        $t = trim($raw);
        return $t !== '' ? $t : null;
    }

    // Kandidaten holen (plain SELECT, kein ROW_NUMBER)
    $candidates = $pdo->query("
        SELECT f.id,
               f.email,
               f.first_name,
               f.last_name,
               f.company_name,
               f.address,
               f.hausnummer,
               f.post_code,
               f.city,
               f.country,
               f.salutation,
               f.title,
               f.receipt_status,
               f.timestamp
        FROM `frbobject` f
        LEFT JOIN `user` u ON LOWER(TRIM(f.email)) = LOWER(TRIM(u.email))
        WHERE u.email IS NULL
          AND f.email IS NOT NULL AND TRIM(f.email) <> ''
          AND f.`timestamp` >= '{$cutoff}'
        ORDER BY f.id
    ")->fetchAll();

    // PHP-seitig normalisieren und uid vergeben
    $planned    = [];
    $rownum     = 0;
    foreach ($candidates as $c) {
        $rownum++;
        $firstName = trim($c['first_name'] ?? '');
        $lastName  = trim($c['last_name']  ?? '');
        $company   = trim($c['company_name'] ?? '');
        $nameFull  = trim($firstName . ' ' . $lastName);
        if ($nameFull === '') $nameFull = $company !== '' ? $company : null;

        $addr = trim(trim($c['address'] ?? '') . ' ' . trim($c['hausnummer'] ?? ''));

        $planned[] = [
            'uid'          => $maxUid + $rownum,
            'id'           => $c['id'],
            'userid'       => $c['email'],
            'username'     => $c['email'],
            'name'         => $nameFull !== '' ? $nameFull : null,
            'firstname'    => $firstName !== '' ? $firstName : null,
            'lastname'     => $lastName  !== '' ? $lastName  : null,
            'email'        => $c['email'],
            'street'       => $addr     !== '' ? $addr     : null,
            'zipcode'      => trim($c['post_code'] ?? '') ?: null,
            'city'         => trim($c['city']      ?? '') ?: null,
            'country'      => mapCountry($c['country'] ?? ''),
            'salutation'   => mapSalutation($c['salutation'] ?? ''),
            'title'        => trim($c['title']          ?? '') ?: null,
            'status'       => trim($c['receipt_status'] ?? '') ?: null,
            'source'       => 'frbobject',
            'password'     => 'oxQWRtaW',
            'access_token' => 'oxQWRtaW',
            'onetimetoken' => 'oxQWRtaW',
            '_timestamp'   => $c['timestamp'],
        ];
    }

    $cntPlanned = count($planned);
    logInfo("  Geplante Inserts: {$cntPlanned}");

    logBlank();
    logInfo("┌──────┬──────┬──────────────────────────────┬────────────────────────────────┬──────────────────────────┬──────────┐");
    logInfo("│  uid │  id  │ E-Mail                       │ Name                           │ Ort / PLZ                │ Datum    │");
    logInfo("├──────┼──────┼──────────────────────────────┼────────────────────────────────┼──────────────────────────┼──────────┤");
    foreach ($planned as $row) {
        $uid   = str_pad((string)$row['uid'],  4, ' ', STR_PAD_LEFT);
        $id    = str_pad((string)$row['id'],   4, ' ', STR_PAD_LEFT);
        $email = str_pad(mb_strimwidth((string)$row['email'],         0, 28, '…'), 28);
        $name  = str_pad(mb_strimwidth((string)($row['name'] ?? ''),  0, 30, '…'), 30);
        $loc   = str_pad(mb_strimwidth(
            trim(($row['city'] ?? '') . ' ' . ($row['zipcode'] ?? '')), 0, 24, '…'
        ), 24);
        $ts    = str_pad(substr((string)($row['_timestamp'] ?? ''), 0, 10), 10);
        logInfo("│ {$uid} │ {$id} │ {$email} │ {$name} │ {$loc} │ {$ts} │");
    }
    logInfo("└──────┴──────┴──────────────────────────────┴────────────────────────────────┴──────────────────────────┴──────────┘");
    logBlank();

    // -- Tatsaechlicher Insert ----------------------------------------------
    if ($cntPlanned > 0) {
        $stmtIns = $pdo->prepare("
            INSERT INTO `user`
                (uid, id, userid, username, name, firstname, lastname, email,
                 street, zipcode, city, country, salutation, title, status,
                 source, password, access_token, onetimetoken)
            VALUES
                (:uid, :id, :userid, :username, :name, :firstname, :lastname, :email,
                 :street, :zipcode, :city, :country, :salutation, :title, :status,
                 :source, :password, :access_token, :onetimetoken)
        ");

        $cntInserted = 0;
        foreach ($planned as $row) {
            $stmtIns->execute([
                ':uid'          => $row['uid'],
                ':id'           => $row['id'],
                ':userid'       => $row['userid'],
                ':username'     => $row['username'],
                ':name'         => $row['name'],
                ':firstname'    => $row['firstname'],
                ':lastname'     => $row['lastname'],
                ':email'        => $row['email'],
                ':street'       => $row['street'],
                ':zipcode'      => $row['zipcode'],
                ':city'         => $row['city'],
                ':country'      => $row['country'],
                ':salutation'   => $row['salutation'],
                ':title'        => $row['title'],
                ':status'       => $row['status'],
                ':source'       => $row['source'],
                ':password'     => $row['password'],
                ':access_token' => $row['access_token'],
                ':onetimetoken' => $row['onetimetoken'],
            ]);
            $cntInserted++;
        }
        logInfo("  -> {$cntInserted} Datensaetze in user eingefuegt.");
    } else {
        logInfo("  -> Keine neuen Datensaetze. Kein Insert.");
    }
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 4. User-Datensaetze, die weder in tempuser noch in frbobject (3 Wochen) sind
    // -------------------------------------------------------------------------
    logStep(4, "user ohne Match in tempuser UND frbobject (letzte 3 Wochen)");
    $t = microtime(true);

    // Email-Sets aus tempuser und frbobject einmalig in PHP laden
    $knownEmails = array_flip($pdo->query("
        SELECT LOWER(TRIM(email)) FROM `tempuser`
        WHERE email IS NOT NULL AND TRIM(email) <> ''
    ")->fetchAll(PDO::FETCH_COLUMN));

    foreach ($pdo->query("
        SELECT LOWER(TRIM(email)) FROM `frbobject`
        WHERE email IS NOT NULL AND TRIM(email) <> ''
          AND `timestamp` >= '{$cutoff}'
    ")->fetchAll(PDO::FETCH_COLUMN) as $e) {
        $knownEmails[$e] = true;
    }

    // Alle user-Datensaetze laden und PHP-seitig filtern
    $allUsers = $pdo->query("
        SELECT uid, id, email, firstname, lastname, city, zipcode, source
        FROM `user`
        WHERE email IS NOT NULL AND TRIM(email) <> ''
        ORDER BY uid
    ")->fetchAll();

    $orphans      = [];
    $deprecateIds = [];
    foreach ($allUsers as $row) {
        $en = strtolower(trim($row['email']));
        if (isset($knownEmails[$en])) continue;
        $orphans[] = $row;
        // Ausnahmen: @herzstiftung.de und schramm@objectix.de
        if (str_ends_with($en, '@herzstiftung.de') || $en === 'schramm@objectix.de') continue;
        $deprecateIds[] = (int)$row['uid'];
    }

    $cntOrphans = count($orphans);
    logInfo("  Datensaetze ohne Match: {$cntOrphans}");
    logElapsed($t);

    logBlank();
    logInfo("┌──────┬──────────────────────────────┬────────────────┬────────────────┬────────────────────┬──────────────────────┐");
    logInfo("│  uid │ E-Mail                       │ Vorname        │ Nachname       │ Ort / PLZ          │ Quelle               │");
    logInfo("├──────┼──────────────────────────────┼────────────────┼────────────────┼────────────────────┼──────────────────────┤");
    foreach ($orphans as $row) {
        $uid   = str_pad((string)($row['uid']       ?? ''), 4,  ' ', STR_PAD_LEFT);
        $email = str_pad(mb_strimwidth((string)($row['email']     ?? ''), 0, 28, '…'), 28);
        $fname = str_pad(mb_strimwidth((string)($row['firstname'] ?? ''), 0, 14, '…'), 14);
        $lname = str_pad(mb_strimwidth((string)($row['lastname']  ?? ''), 0, 14, '…'), 14);
        $loc   = str_pad(mb_strimwidth(
            trim(($row['city'] ?? '') . ' ' . ($row['zipcode'] ?? '')), 0, 18, '…'
        ), 18);
        $src   = str_pad(mb_strimwidth((string)($row['source'] ?? ''), 0, 20, '…'), 20);
        logInfo("│ {$uid} │ {$email} │ {$fname} │ {$lname} │ {$loc} │ {$src} │");
    }
    logInfo("└──────┴──────────────────────────────┴────────────────┴────────────────┴────────────────────┴──────────────────────┘");
    logBlank();

    // -- Batch-UPDATE: alle Waisen auf 'deprecated' (Ausnahmen bereits herausgefiltert)
    $cntDeprecated = 0;
    if (!empty($deprecateIds)) {
        foreach (array_chunk($deprecateIds, 500) as $chunk) {
            $in = implode(',', $chunk);
            $cntDeprecated += $pdo->exec("UPDATE `user` SET status = 'deprecated' WHERE uid IN ({$in})");
        }
        logInfo("  -> {$cntDeprecated} Datensaetze auf 'deprecated' gesetzt.");
    } else {
        logInfo("  -> Keine Datensaetze zu aktualisieren.");
    }

    // -------------------------------------------------------------------------
    // 5. Normalisierung: userid und username = email
    // -------------------------------------------------------------------------
    logStep(5, "userid/username auf email-Wert ziehen");
    $t = microtime(true);

    // NULL-sicherer Vergleich: nur Zeilen anfassen, in denen userid oder
    // username tatsaechlich vom email-Wert abweicht. Wenn email NULL ist,
    // werden userid/username ebenfalls auf NULL gezogen.
    $cntUidFixed = (int)$pdo->exec("
        UPDATE `user`
        SET userid = email
        WHERE NOT (userid <=> email)
    ");
    $cntUnameFixed = (int)$pdo->exec("
        UPDATE `user`
        SET username = email
        WHERE NOT (username <=> email)
    ");
    logInfo("  userid angepasst   : {$cntUidFixed}");
    logInfo("  username angepasst : {$cntUnameFixed}");
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 6. Finaler Abgleich: ALLE Mitglieder aus mitgliederliste-{version}
    //    muessen in user enthalten sein (per id). Fehlende werden ergaenzt.
    //    Der Address-Status-Code wird 1:1 uebernommen.
    // -------------------------------------------------------------------------
    logStep(6, "Finaler Abgleich aller Mitglieder gegen user");
    $t = microtime(true);

    $missingMembers = $pdo->query("
        SELECT m.`No_`                  AS id,
               NULLIF(TRIM(m.`E-Mail`), '') AS email,
               m.`First Name`           AS first_name,
               m.`Middle Name`          AS middle_name,
               m.`Surname`              AS surname,
               m.`Name`                 AS name1,
               m.`Name 2`               AS name2,
               m.`Address`              AS address1,
               m.`Address 2`            AS address2,
               m.`Post Code`            AS post_code,
               m.`City`                 AS city,
               m.`Country_Region Code`  AS country,
               m.`Salutation Code`      AS salutation,
               m.`Job Title`            AS title,
               m.`Address Status Code`  AS status
        FROM `{$mitglTable}` m
        LEFT JOIN `user` u ON u.id = m.`No_`
        WHERE u.id IS NULL
        ORDER BY m.`No_`
    ")->fetchAll();

    $cntMissingMembers = count($missingMembers);
    logInfo("  Fehlende Mitglieder in user: {$cntMissingMembers}");

    logBlank();
    logInfo("┌──────┬──────────────────────────────┬────────────────┬────────────────┬────────────────────┬──────────────┐");
    logInfo("│  id  │ E-Mail                       │ Vorname        │ Nachname       │ Ort / PLZ          │ Status       │");
    logInfo("├──────┼──────────────────────────────┼────────────────┼────────────────┼────────────────────┼──────────────┤");
    foreach ($missingMembers as $row) {
        $id    = str_pad((string)($row['id'] ?? ''), 4, ' ', STR_PAD_LEFT);
        $email = str_pad(mb_strimwidth((string)($row['email']      ?? '(leer)'), 0, 28, '…'), 28);
        $fname = str_pad(mb_strimwidth((string)($row['first_name'] ?? ''), 0, 14, '…'), 14);
        $lname = str_pad(mb_strimwidth((string)($row['surname']    ?? ''), 0, 14, '…'), 14);
        $loc   = str_pad(mb_strimwidth(
            trim(($row['city'] ?? '') . ' ' . ($row['post_code'] ?? '')), 0, 18, '…'
        ), 18);
        $stat  = str_pad(mb_strimwidth((string)($row['status']     ?? ''), 0, 12, '…'), 12);
        logInfo("│ {$id} │ {$email} │ {$fname} │ {$lname} │ {$loc} │ {$stat} │");
    }
    logInfo("└──────┴──────────────────────────────┴────────────────┴────────────────┴────────────────────┴──────────────┘");
    logBlank();

    if ($cntMissingMembers > 0) {
        $maxUidM = (int)$pdo->query("SELECT COALESCE(MAX(uid), 0) FROM `user`")->fetchColumn();

        $stmtM = $pdo->prepare("
            INSERT INTO `user`
                (uid, id, userid, username, name, firstname, lastname, email,
                 street, zipcode, city, country, salutation, title, status,
                 source, password, access_token, onetimetoken)
            VALUES
                (:uid, :id, :userid, :username, :name, :firstname, :lastname, :email,
                 :street, :zipcode, :city, :country, :salutation, :title, :status,
                 :source, :password, :access_token, :onetimetoken)
        ");

        $cntMInserted = 0;
        $rownumM      = 0;
        foreach ($missingMembers as $row) {
            $rownumM++;
            $email     = $row['email']; // bereits NULLIF gehandhabt
            $firstName = trim((string)($row['first_name'] ?? ''));
            $middle    = trim((string)($row['middle_name'] ?? ''));
            $lastName  = trim((string)($row['surname'] ?? ''));

            $firstFull = trim($firstName . ' ' . $middle);
            $nameFull  = trim(trim((string)($row['name1'] ?? '')) . ' ' . trim((string)($row['name2'] ?? '')));
            if ($nameFull === '') {
                $nameFull = trim($firstFull . ' ' . $lastName);
            }

            $street = trim(trim((string)($row['address2'] ?? '')) . ' ' . trim((string)($row['address1'] ?? '')));

            $stmtM->execute([
                ':uid'          => $maxUidM + $rownumM,
                ':id'           => $row['id'],
                ':userid'       => $email,
                ':username'     => $email,
                ':name'         => $nameFull  !== '' ? $nameFull  : null,
                ':firstname'    => $firstFull !== '' ? $firstFull : null,
                ':lastname'     => $lastName  !== '' ? $lastName  : null,
                ':email'        => $email,
                ':street'       => $street    !== '' ? $street    : null,
                ':zipcode'      => trim((string)($row['post_code'] ?? '')) ?: null,
                ':city'         => trim((string)($row['city']      ?? '')) ?: null,
                ':country'      => mapCountry((string)($row['country'] ?? '')),
                ':salutation'   => mapSalutation((string)($row['salutation'] ?? '')),
                ':title'        => trim((string)($row['title']  ?? '')) ?: null,
                ':status'       => trim((string)($row['status'] ?? '')) ?: null,
                ':source'       => $mitglTable . ' (nachtrag)',
                ':password'     => 'oxQWRtaW',
                ':access_token' => 'oxQWRtaW',
                ':onetimetoken' => 'oxQWRtaW',
            ]);
            $cntMInserted++;
        }
        logInfo("  -> {$cntMInserted} fehlende Mitglieder nachgetragen.");
    } else {
        logInfo("  -> Alles konsistent. Keine Mitglieder fehlen.");
    }
    logElapsed($t);

    // -------------------------------------------------------------------------
    // 7. Konsolidierung user vs. mitgliederliste-{version}
    //
    //    Regeln (vereinfacht, da alle Status-Codes uebernommen werden):
    //      a) user ohne Match in mitgliederliste   -> unangetastet
    //      b) user mit Match (id ODER email)       -> behalten
    //         (Doubletten mit gleicher id UND email: hoechste uid gewinnt)
    // -------------------------------------------------------------------------
    logStep(7, "Konsolidierung user vs. {$mitglTable}");
    $t = microtime(true);

    // 7a. Sets aus mitgliederliste-{version} (alle Eintraege, unabhaengig vom Status)
    $listIds = array_flip(array_map('strval', $pdo->query("
        SELECT `No_`
        FROM `{$mitglTable}`
        WHERE `No_` IS NOT NULL AND TRIM(`No_`) <> ''
    ")->fetchAll(PDO::FETCH_COLUMN)));

    $listEmails = array_flip($pdo->query("
        SELECT LOWER(TRIM(`E-Mail`))
        FROM `{$mitglTable}`
        WHERE `E-Mail` IS NOT NULL AND TRIM(`E-Mail`) <> ''
    ")->fetchAll(PDO::FETCH_COLUMN));

    logInfo("  Sets aus {$mitglTable}: "
          . "list_ids="    . count($listIds)
          . " list_emails=" . count($listEmails));

    // 7b. Klassifikation der user-Datensaetze
    $allUsersForCons = $pdo->query("
        SELECT uid, id, email, firstname, lastname, city, zipcode, status, source
        FROM `user`
        ORDER BY uid
    ")->fetchAll();

    $outside = []; // unangetastet
    $matched = []; // bleibt grundsaetzlich (vor Doubletten-Dedup)

    foreach ($allUsersForCons as $u) {
        $idStr = (string)($u['id'] ?? '');
        $email = ($u['email'] !== null && trim((string)$u['email']) !== '')
                    ? strtolower(trim((string)$u['email']))
                    : null;

        $matches = ($idStr !== '' && isset($listIds[$idStr]))
                || ($email !== null && isset($listEmails[$email]));

        if ($matches) {
            $matched[] = $u;
        } else {
            $outside[] = $u;
        }
    }

    logInfo("  Klassifikation: outside=" . count($outside)
          . " matched=" . count($matched));

    // 7c. Doubletten innerhalb Match: gleiche (id, email lower) -> hoechste uid behalten
    $byKey      = [];
    $singletons = [];
    foreach ($matched as $u) {
        $idStr = (string)($u['id'] ?? '');
        $email = ($u['email'] !== null && trim((string)$u['email']) !== '')
                    ? strtolower(trim((string)$u['email']))
                    : '';
        if ($idStr === '' && $email === '') {
            $singletons[] = $u; // weder id noch email -> nicht gruppierbar
            continue;
        }
        $key = $idStr . '|' . $email;
        $byKey[$key][] = $u;
    }

    $kept       = $singletons;
    $dupDeleted = [];
    foreach ($byKey as $group) {
        if (count($group) === 1) {
            $kept[] = $group[0];
            continue;
        }
        usort($group, fn($a, $b) => (int)$b['uid'] - (int)$a['uid']);
        $kept[] = $group[0];
        for ($i = 1, $n = count($group); $i < $n; $i++) {
            $dupDeleted[] = $group[$i];
        }
    }
    logInfo("  Doubletten (gleiche id+email): "
          . count($dupDeleted) . " zu loeschen, "
          . count($kept) . " als neueste behalten");

    // 7d. Loeschmenge + Anzeige (nur Doubletten)
    $toDelete    = $dupDeleted;
    $cntToDelete = count($toDelete);

    logInfo("  Loesch-Kandidaten gesamt: {$cntToDelete} (nur Doubletten)");

    logBlank();
    logInfo("┌──────┬──────┬──────────────────────────────┬────────────────┬────────────────┬────────────────────┬──────────────┐");
    logInfo("│  uid │  id  │ E-Mail                       │ Vorname        │ Nachname       │ Ort / PLZ          │ Grund        │");
    logInfo("├──────┼──────┼──────────────────────────────┼────────────────┼────────────────┼────────────────────┼──────────────┤");
    foreach ($toDelete as $row) {
        $uid    = str_pad((string)($row['uid']       ?? ''), 4, ' ', STR_PAD_LEFT);
        $id     = str_pad((string)($row['id']        ?? ''), 4, ' ', STR_PAD_LEFT);
        $email  = str_pad(mb_strimwidth((string)($row['email']     ?? ''), 0, 28, '…'), 28);
        $fname  = str_pad(mb_strimwidth((string)($row['firstname'] ?? ''), 0, 14, '…'), 14);
        $lname  = str_pad(mb_strimwidth((string)($row['lastname']  ?? ''), 0, 14, '…'), 14);
        $loc    = str_pad(mb_strimwidth(
            trim(($row['city'] ?? '') . ' ' . ($row['zipcode'] ?? '')), 0, 18, '…'
        ), 18);
        $reason = str_pad('Doublette', 12);
        logInfo("│ {$uid} │ {$id} │ {$email} │ {$fname} │ {$lname} │ {$loc} │ {$reason} │");
    }
    logInfo("└──────┴──────┴──────────────────────────────┴────────────────┴────────────────┴────────────────────┴──────────────┘");
    logBlank();

    if ($cntToDelete > 5000) {
        logInfo("  WARNUNG: {$cntToDelete} ist eine sehr grosse Loeschmenge. Bitte vor Produktiv-Lauf pruefen.");
    }

    // 7e. DELETE
    if ($cntToDelete > 0) {
        $delUids    = array_map(fn($r) => (int)$r['uid'], $toDelete);
        $cntDeleted = 0;
        $pdo->beginTransaction();
        try {
            foreach (array_chunk($delUids, 500) as $chunk) {
                $in = implode(',', $chunk);
                $cntDeleted += (int)$pdo->exec("DELETE FROM `user` WHERE uid IN ({$in})");
            }
            $pdo->commit();
            logInfo("  -> {$cntDeleted} Datensaetze aus user geloescht.");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    } else {
        logInfo("  -> Keine Datensaetze zu loeschen.");
    }

    logInfo("  Endzustand-Erwartung: outside=" . count($outside)
          . " kept=" . count($kept)
          . " deleted=" . $cntToDelete);

    logElapsed($t);

    $totalSec = round(microtime(true) - $scriptStart, 2);
    logInfo("Abgeschlossen. Gesamtdauer: {$totalSec}s");
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "FEHLER: " . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, "  in " . $e->getFile() . " Zeile " . $e->getLine() . PHP_EOL);
    if (!empty($logFh)) {
        fwrite($logFh, "\n**FEHLER:** " . $e->getMessage() . "\n");
        fclose($logFh);
    }
    exit(1);
}

if (!empty($logFh)) fclose($logFh);
