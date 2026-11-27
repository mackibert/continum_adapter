<?php
declare(strict_types=1);

/**
 * Db: PDO-Wrapper für die DHS-Adapter-MySQL-Datenbank.
 *
 * Verifiziert gegen das reale Schema (siehe `describe user; describe useraction;
 * describe frbobject;`).
 *
 * **Eigenheiten des Schemas, auf die wir reagieren:**
 *
 *  - `user.id`, `user.uid` und `frbobject.id` sind `NOT NULL` ohne
 *    auto_increment. Das Java-Backend nutzt Hibernates `SequenceStyleGenerator`
 *    über die `hibernate_sequence`-Tabelle (single row, Spalte `next_val`).
 *    Wir lesen aus derselben Tabelle (`Db::nextId()`) — siehe dort für Details
 *    zur Synchronisation und zum Verhalten bei `increment_size > 1`.
 *
 *  - `useraction.id` HAT auto_increment → einfach lassen.
 *
 *  - `useraction.action varchar(256)` und `useraction.email varchar(128)` —
 *    Werte werden auf die Maximallänge abgeschnitten, sonst Truncation-Warning.
 *
 *  - `user.timestamp` und `useraction.ts` haben CURRENT_TIMESTAMP-Default,
 *    werden nicht im INSERT angegeben.
 *
 *  - `user.birthdate datetime` — leere Werte als NULL, nicht als leerer String.
 */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $host = (string)Config::get('DB_HOST', '127.0.0.1');
        $port = (string)Config::get('DB_PORT', '3306');
        $name = (string)Config::get('DB_NAME', '');
        $user = (string)Config::get('DB_USER', '');
        $pass = (string)Config::get('DB_PASS', '');
        $timeout = Config::int('DB_TIMEOUT', 5);

        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        self::$pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => $timeout,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4",
        ]);
        return self::$pdo;
    }

    /**
     * Liefert die nächste freie ID aus der zentralen Hibernate-Sequenz-Tabelle.
     *
     * Verwendung: Das Java-Backend benutzt Hibernates `SequenceStyleGenerator`
     * über die Tabelle `hibernate_sequence` (single-row, Spalte `next_val`).
     * Damit Proxy und Adapter NICHT mit kollidierenden IDs auf die gleiche
     * Tabelle schreiben, müssen wir aus derselben Sequenz lesen und
     * inkrementieren — atomar in einer Transaction mit `FOR UPDATE`.
     *
     * Verhalten:
     *  1. BEGIN
     *  2. SELECT next_val FROM hibernate_sequence FOR UPDATE  (locked read)
     *  3. UPDATE hibernate_sequence SET next_val = next_val + 1
     *  4. COMMIT
     *  5. return alter Wert (= unsere neue ID)
     *
     * **Wichtig zu Hibernate-`increment_size`:** Wenn das Java-Backend
     * `pooled`/`pooled-lo` mit increment_size>1 nutzt, kann es während eines
     * aktiven Hibernate-Blocks zu Kollisionen kommen. Sollte das passieren:
     *  - Im Java-Backend `@SequenceGenerator(allocationSize=1)` setzen,
     *    ODER
     *  - In dieser Methode den Sprung ebenfalls machen (Konfig-Wert ergänzen).
     *
     * Fallback: Falls die Tabelle leer ist (kann bei einer frischen DB
     * passieren), wird sie mit `MAX(id)+1` aus der Ziel-Tabelle initialisiert.
     */
    public static function nextId(string $table): int
    {
        $allowed = ['user', 'frbobject'];
        if (!in_array($table, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid table for ID sequence: {$table}");
        }

        $pdo = self::pdo();
        $alreadyInTx = $pdo->inTransaction();
        if (!$alreadyInTx) {
            $pdo->beginTransaction();
        }
        try {
            $row = $pdo->query("SELECT next_val FROM hibernate_sequence FOR UPDATE")->fetchColumn();

            if ($row === false || $row === null) {
                // Tabelle leer → mit max(id)+1 aus den Zieltabellen initialisieren.
                // Wir nehmen das Maximum aus user UND frbobject, damit der
                // Sequenz-Wert für beide Tabellen keine vergebenen IDs überschreibt.
                $maxUser = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `user`")->fetchColumn();
                $maxFrb  = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `frbobject`")->fetchColumn();
                $seed = max($maxUser, $maxFrb) + 1;
                $pdo->exec("INSERT INTO hibernate_sequence (next_val) VALUES (" . ($seed + 1) . ")");
                Log::audit('WARN', 'hibernate_sequence was empty — seeded', ['seed' => $seed]);
                if (!$alreadyInTx) {
                    $pdo->commit();
                }
                return $seed;
            }

            $next = (int)$row;
            $pdo->exec("UPDATE hibernate_sequence SET next_val = next_val + 1");
            if (!$alreadyInTx) {
                $pdo->commit();
            }
            return $next;
        } catch (\Throwable $e) {
            if (!$alreadyInTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Persistiert eine Mail in der `mailer`-Tabelle.
     *
     * Verhalten bei Duplikat (gleicher checksum):
     *   ON DUPLICATE KEY UPDATE → smtp_response und timestamp werden überschrieben.
     *   Damit überlebt nur der letzte Versuch in der DB. Sinnvoll, wenn der
     *   erste Versuch gescheitert ist und der zweite durchgeht.
     *
     * @return int  Insert-ID, oder 0 bei Update bzw. Skip.
     */
    public static function insertMailer(
        string $address,
        string $subject,
        string $content,
        string $smtpResponse,
        string $checksum,
        string $source = '',
        string $origin = '',
        string $fromEmail = '',
        string $fromName = '',
        string $status = '',
        int $smtpCode = 0,
        int $elapsedMs = 0,
        string $template = ''
    ): int {
        $pdo = self::pdo();   // ← falls dein Accessor anders heißt, hier anpassen

        $sql = "INSERT INTO mailer (address, subject, content, smtp_response, checksum,
                    source, origin, from_email, from_name, status, smtp_code, elapsed_ms, template)
                VALUES (:address, :subject, :content, :smtp_response, :checksum,
                    :source, :origin, :from_email, :from_name, :status, :smtp_code, :elapsed_ms, :template)
                ON DUPLICATE KEY UPDATE
                smtp_response = VALUES(smtp_response),
                status        = VALUES(status),
                smtp_code     = VALUES(smtp_code),
                elapsed_ms    = VALUES(elapsed_ms),
                `timestamp`   = CURRENT_TIMESTAMP";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':address'       => $address,
            ':subject'       => $subject,
            ':content'       => $content,
            ':smtp_response' => $smtpResponse,
            ':checksum'      => $checksum,
            ':source'        => $source,
            ':origin'        => $origin,
            ':from_email'    => $fromEmail,
            ':from_name'     => $fromName,
            ':status'        => $status,
            ':smtp_code'     => $smtpCode,
            ':elapsed_ms'    => $elapsedMs,
            ':template'      => $template,
        ]);

        return (int)$pdo->lastInsertId();
    }

    /**
     * Sucht User per E-Mail (clean) ODER Mitgliedsnummer.
     * Java: `userRepository.findAllByEmailOrMitgliedsnummer`.
     *
     * Die User-Tabelle speichert E-Mail oft als `name@domain.tld___MITGLIEDSNR`,
     * deshalb das LIKE auf den Prefix.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function findUsersByEmailOrMembership(string $cleanEmail): array
    {
        $sql = "SELECT * FROM user
                WHERE email = :e
                   OR email LIKE :elike
                   OR userid = :uid
                   OR username = :uname
                LIMIT 5";
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute([
            ':e'     => $cleanEmail,
            ':elike' => $cleanEmail . '___%',
            ':uid'   => $cleanEmail,
            ':uname' => $cleanEmail,
        ]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Legt einen neuen User an. Generiert id + uid selbst, da die Spalten
     * NOT NULL ohne auto_increment sind.
     *
     * @param array<string,mixed> $u
     * @return int Die generierte id (== uid)
     */
    public static function insertUser(array $u): int
    {
        $newId = self::nextId('user');
        $sql = "INSERT INTO user (
                    id, uid,
                    email, userid, username,
                    salutation, title, firstname, lastname,
                    street, streetno, zipcode, city, country, birthdate,
                    password, access_token, onetimetoken, status, role,
                    protected_user, source
                ) VALUES (
                    :id, :uid,
                    :email, :userid, :username,
                    :salutation, :title, :firstname, :lastname,
                    :street, :streetno, :zipcode, :city, :country, :birthdate,
                    :password, :access_token, :onetimetoken, :status, :role,
                    :protected_user, :source
                )";
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute([
            ':id'             => $newId,
            ':uid'            => $newId,
            ':email'          => self::truncate((string)($u['email'] ?? ''), 255),
            ':userid'         => self::truncate((string)($u['userid'] ?? ($u['email'] ?? '')), 255),
            ':username'       => self::truncate((string)($u['username'] ?? ($u['email'] ?? '')), 255),
            ':salutation'     => self::truncate((string)($u['salutation'] ?? ''), 255),
            ':title'          => self::truncate((string)($u['title'] ?? ''), 255),
            ':firstname'      => self::truncate((string)($u['firstname'] ?? ''), 255),
            ':lastname'       => self::truncate((string)($u['lastname'] ?? ''), 255),
            ':street'         => self::truncate((string)($u['street'] ?? ''), 255),
            ':streetno'       => self::truncate((string)($u['streetno'] ?? ''), 255),
            ':zipcode'        => self::truncate((string)($u['zipcode'] ?? ''), 255),
            ':city'           => self::truncate((string)($u['city'] ?? ''), 255),
            ':country'        => self::truncate((string)($u['country'] ?? ''), 255),
            ':birthdate'      => self::asDateTimeOrNull((string)($u['birthdate'] ?? '')),
            ':password'       => self::truncate((string)($u['password'] ?? ''), 255),
            ':access_token'   => self::truncate((string)($u['access_token'] ?? ''), 255),
            ':onetimetoken'   => self::truncate((string)($u['access_token'] ?? ''), 255),
            ':status'         => self::truncate((string)($u['status'] ?? ''), 255),
            ':role'           => self::truncate((string)($u['role'] ?? 'user'), 255),
            ':protected_user' => '0',
            ':source'         => self::truncate((string)($u['source'] ?? 'frb'), 255),
        ]);
        return $newId;
    }

    /**
     * Sucht einen User anhand seines access_token (OTT).
     *
     * @return array<string,mixed>|null
     */
    public static function findUserByAccessToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $stmt = self::pdo()->prepare(
            "SELECT * FROM user WHERE access_token = :t LIMIT 1"
        );
        $stmt->execute([':t' => $token]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public static function updateUserAccessToken(int $userId, string $token): void
    {
        $stmt = self::pdo()->prepare("UPDATE user SET access_token = :t, onetimetoken = :t2 WHERE id = :id");
        $stmt->execute([':t' => $token, ':t2' => $token, ':id' => $userId]);
    }

    /**
     * Schreibt ein FRBObject in die frbobject-Tabelle.
     * `frbobject.id` ist NOT NULL ohne auto_increment → ID selbst generieren.
     * Es gibt keine `user_id`-Spalte; Verknüpfung erfolgt über `email`.
     *
     * @param array<string,mixed> $f
     * @return int Die generierte frbobject.id
     */
    public static function insertFrbObject(array $f): int
    {
        $newId = self::nextId('frbobject');

        $sql = "INSERT INTO frbobject (
                    id,
                    transaction_id, source_name, type, token,
                    salutation, first_name, last_name, title,
                    address, post_code, city, country, birthday,
                    company_name, phone, email,
                    fb_type_id, fb_source_id, fb_donation_id, fb_project_id,
                    fb_recurring_payment_id, type_promotion_code,
                    bank_iban, bank_account_owner, bank_bic, bank_country,
                    bank_account_number, bank_name, bank_number,
                    mandate_reference_id, mandate_signature_date, mandate_transaction_type,
                    sepa_mandate_link, sepa_mandate_reference_id,
                    amount, currency, rhythm, receipt_status,
                    hausnummer, mitglied, nachricht, anmerkungen,
                    wants_newsletter, created_at, timestamp
                ) VALUES (
                    :id,
                    :transaction_id, :source_name, :type, :token,
                    :salutation, :first_name, :last_name, :title,
                    :address, :post_code, :city, :country, :birthday,
                    :company_name, :phone, :email,
                    :fb_type_id, :fb_source_id, :fb_donation_id, :fb_project_id,
                    :fb_recurring_payment_id, :type_promotion_code,
                    :bank_iban, :bank_account_owner, :bank_bic, :bank_country,
                    :bank_account_number, :bank_name, :bank_number,
                    :mandate_reference_id, :mandate_signature_date, :mandate_transaction_type,
                    :sepa_mandate_link, :sepa_mandate_reference_id,
                    :amount, :currency, :rhythm, :receipt_status,
                    :hausnummer, :mitglied, :nachricht, :anmerkungen,
                    :wants_newsletter, :created_at, :ts
                )";
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute([
            ':id'                       => $newId,
            ':transaction_id'           => self::truncate((string)($f['transaction_id'] ?? ''), 255),
            ':source_name'              => self::truncate((string)($f['source_name'] ?? ''), 255),
            ':type'                     => self::truncate((string)($f['type'] ?? ''), 32),
            ':token'                    => self::truncate((string)($f['token'] ?? ''), 255),
            ':salutation'               => self::truncate((string)($f['salutation'] ?? ''), 255),
            ':first_name'               => self::truncate((string)($f['first_name'] ?? ''), 255),
            ':last_name'                => self::truncate((string)($f['last_name'] ?? ''), 255),
            ':title'                    => self::truncate((string)($f['title'] ?? ''), 255),
            ':address'                  => self::truncate((string)($f['address'] ?? ''), 255),
            ':post_code'                => self::truncate((string)($f['post_code'] ?? ''), 255),
            ':city'                     => self::truncate((string)($f['city'] ?? ''), 255),
            ':country'                  => self::truncate((string)($f['country'] ?? ''), 255),
            ':birthday'                 => self::truncate((string)($f['birthday'] ?? ''), 255),
            ':company_name'             => self::truncate((string)($f['company_name'] ?? ''), 255),
            ':phone'                    => self::truncate((string)($f['phone'] ?? ''), 255),
            ':email'                    => self::truncate((string)($f['email'] ?? ''), 255),
            ':fb_type_id'               => self::truncate((string)($f['fb_type_id'] ?? ''), 32),
            ':fb_source_id'             => self::truncate((string)($f['fb_source_id'] ?? ''), 32),
            ':fb_donation_id'           => self::truncate((string)($f['fb_donation_id'] ?? ''), 255),
            ':fb_project_id'            => self::truncate((string)($f['fb_project_id'] ?? ''), 255),
            ':fb_recurring_payment_id'  => self::truncate((string)($f['fb_recurring_payment_id'] ?? ''), 255),
            ':type_promotion_code'      => self::truncate((string)($f['type_promotion_code'] ?? ''), 255),
            ':bank_iban'                => self::truncate((string)($f['bank_iban'] ?? ''), 255),
            ':bank_account_owner'       => self::truncate((string)($f['bank_account_owner'] ?? ''), 255),
            ':bank_bic'                 => self::truncate((string)($f['bank_bic'] ?? ''), 255),
            ':bank_country'             => self::truncate((string)($f['bank_country'] ?? ''), 255),
            ':bank_account_number'      => self::truncate((string)($f['bank_account_number'] ?? ''), 255),
            ':bank_name'                => self::truncate((string)($f['bank_name'] ?? ''), 255),
            ':bank_number'              => self::truncate((string)($f['bank_number'] ?? ''), 255),
            ':mandate_reference_id'     => self::truncate((string)($f['mandate_reference_id'] ?? ''), 255),
            ':mandate_signature_date'   => self::truncate((string)($f['mandate_signature_date'] ?? ''), 255),
            ':mandate_transaction_type' => self::truncate((string)($f['mandate_transaction_type'] ?? ''), 255),
            ':sepa_mandate_link'        => self::truncate((string)($f['sepa_mandate_link'] ?? ''), 255),
            ':sepa_mandate_reference_id'=> self::truncate((string)($f['sepa_mandate_reference_id'] ?? ''), 255),
            ':amount'                   => self::truncate((string)($f['amount'] ?? ''), 255),
            ':currency'                 => self::truncate((string)($f['currency'] ?? ''), 255),
            ':rhythm'                   => self::truncate((string)($f['rhythm'] ?? ''), 255),
            ':receipt_status'           => self::truncate((string)($f['receipt_status'] ?? ''), 255),
            ':hausnummer'               => self::truncate((string)($f['hausnummer'] ?? ''), 32),
            ':mitglied'                 => self::truncate((string)($f['mitglied'] ?? ''), 255),
            ':nachricht'                => (string)($f['nachricht'] ?? ''),     // TEXT, kein Limit
            ':anmerkungen'              => (string)($f['anmerkungen'] ?? ''),    // TEXT, kein Limit
            ':wants_newsletter'         => self::truncate((string)($f['wants_newsletter'] ?? ''), 255),
            ':created_at'               => self::truncate((string)($f['created_at_raw'] ?? ''), 255),
            ':ts'                       => self::asDateOrNull((string)($f['timestamp'] ?? '')),
        ]);
        return $newId;
    }

    /**
     * Schreibt einen Useraction-Eintrag.
     * email max 128 Zeichen, action max 256 Zeichen, memberid max 10 Zeichen.
     */
    public static function insertUseraction(string $cleanEmail, string $action, ?string $memberid = null): void
    {
        $sql = "INSERT INTO useraction (email, action, memberid) VALUES (:e, :a, :m)";
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute([
            ':e' => self::truncate($cleanEmail, 128),
            ':a' => self::truncate($action, 256),
            ':m' => $memberid !== null ? self::truncate($memberid, 10) : null,
        ]);
    }

    public static function cleanEmail(string $email): string
    {
        $parts = explode('___', $email, 2);
        return $parts[0];
    }

    /**
     * Wenn der gegebene String aussieht wie ein gültiges Datum, wird er als
     * MySQL-DATETIME zurückgegeben, sonst NULL. Verhindert Truncation-Errors.
     */
    private static function asDateTimeOrNull(string $v): ?string
    {
        $v = trim($v);
        if ($v === '' || $v === '-' || $v === '0000-00-00') {
            return null;
        }
        $ts = strtotime($v);
        if ($ts === false) {
            return null;
        }
        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * Wie asDateTimeOrNull, aber nur das DATE-Format yyyy-mm-dd.
     */
    private static function asDateOrNull(string $v): ?string
    {
        $v = trim($v);
        if ($v === '' || $v === '-' || $v === '0000-00-00') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return $v;
        }
        $ts = strtotime($v);
        return $ts === false ? null : date('Y-m-d', $ts);
    }

    private static function truncate(string $v, int $max): string
    {
        return mb_strlen($v, 'UTF-8') <= $max ? $v : mb_substr($v, 0, $max, 'UTF-8');
    }
}
