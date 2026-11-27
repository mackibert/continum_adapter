<?php
/**
 * FundraisingBox API — portiert aus frb-backend (NestJS)
 * Auth: PHP-Session | DB: MySQL (DHSADAPTER_TEST)
 * Tabellen: reporter_transactions, reporter_persons, user, frbobject
 */
require_once __DIR__ . '/config.php';
requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ── MySQL DB ──────────────────────────────────────────────────────────────────
// Einzige DB-Verbindung: DHSADAPTER_TEST (ionos-Origin)
// Legt reporter_transactions + reporter_persons automatisch an.

function getAdapterDb(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $dsn    = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST_' . $origin, 'localhost'),
        env('DB_PORT_' . $origin, '3306'),
        env('DB_NAME_' . $origin)
    );
    try {
        $pdo = new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("CREATE TABLE IF NOT EXISTS reporter_transactions (
            id                 INT AUTO_INCREMENT PRIMARY KEY,
            transaction_id     VARCHAR(100) UNIQUE,
            salutation         VARCHAR(50),
            first_name         VARCHAR(100),
            last_name          VARCHAR(100),
            title              VARCHAR(100),
            email              VARCHAR(255),
            address            TEXT,
            hausnummer         VARCHAR(50),
            post_code          VARCHAR(20),
            city               VARCHAR(100),
            country            VARCHAR(100),
            phone              VARCHAR(100),
            birthday           VARCHAR(50),
            company_name       VARCHAR(255),
            amount             VARCHAR(50),
            rhythm             VARCHAR(50),
            receipt_status     VARCHAR(100),
            source_name        VARCHAR(255),
            fb_type_id         VARCHAR(100),
            fb_source_id       VARCHAR(100),
            bank_iban          VARCHAR(50),
            bank_bic           VARCHAR(50),
            bank_account_owner VARCHAR(255),
            bank_country       VARCHAR(50),
            nachricht          TEXT,
            mitglied           VARCHAR(100),
            anmerkungen        TEXT,
            by_recurring       TINYINT(1) DEFAULT 0,
            created_at         VARCHAR(20),
            fetched_at         VARCHAR(50),
            raw_json           LONGTEXT,
            INDEX idx_rt_email   (email),
            INDEX idx_rt_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS reporter_persons (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            person_id   VARCHAR(100),
            email       VARCHAR(255),
            first_name  VARCHAR(100),
            last_name   VARCHAR(100),
            salutation  VARCHAR(50),
            title       VARCHAR(100),
            address     TEXT,
            post_code   VARCHAR(20),
            city        VARCHAR(100),
            country     VARCHAR(100),
            phone       VARCHAR(100),
            birthday    VARCHAR(50),
            fetched_at  VARCHAR(50),
            raw_json    LONGTEXT,
            INDEX idx_rp_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) {
        jsonError(500, 'DB nicht verfügbar: ' . $e->getMessage());
    }
    return $pdo;
}

// ── FRB REST API ──────────────────────────────────────────────────────────────

function frbApiGet(string $path, array $params = []): array {
    $apiUrl    = rtrim(env('FRB_API_URL', 'https://api.fundraisingbox.com/v1'), '/');
    $apiKey    = env('FRB_API_KEY', '');
    $apiSecret = env('FRB_API_SECRET', '');
    if ($apiKey === '' || $apiSecret === '' || $apiSecret === 'X') {
        jsonError(503, 'FundraisingBox-Zugangsdaten fehlen oder sind nur Platzhalter.');
    }
    $url       = $apiUrl . '/' . ltrim($path, '/');
    if ($params) $url .= '?' . http_build_query($params);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $apiKey . ':' . $apiSecret,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($body === false)   jsonError(504, 'FundraisingBox API nicht erreichbar: ' . $curlErr);
    if ($httpCode === 401) jsonError(401, 'FRB API: Authentifizierung fehlgeschlagen — API-Key prüfen');
    if ($httpCode >= 400)  jsonError($httpCode, 'FRB API Fehler: HTTP ' . $httpCode);

    $data = json_decode($body, true);
    if ($data === null) jsonError(502, 'FRB API: Ungültige JSON-Antwort');
    return $data;
}

// ── JSON helpers ──────────────────────────────────────────────────────────────

function jsonResponse(mixed $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function jsonError(int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Parsing ───────────────────────────────────────────────────────────────────

function parseFrbTransaction(array $raw): array {
    $sg = fn($key, $fb = '-') => $raw[$key] ?? $fb;

    $p = [
        'transaction_id'     => $raw['transaction_id'] ?? null,
        'salutation'         => $sg('salutation'),
        'first_name'         => $sg('first_name'),
        'last_name'          => $sg('last_name'),
        'title'              => $raw['title'] ?? '',
        'email'              => $sg('email'),
        'address'            => $sg('address'),
        'post_code'          => $sg('post_code'),
        'city'               => $sg('city'),
        'country'            => $sg('country'),
        'phone'              => $sg('phone'),
        'birthday'           => $sg('birthday'),
        'company_name'       => $raw['company_name'] ?? '',
        'amount'             => $sg('amount'),
        'rhythm'             => $raw['interval'] ?? '-',
        'receipt_status'     => $sg('receipt_status'),
        'source_name'        => $sg('source_name'),
        'fb_type_id'         => $sg('fb_type_id'),
        'fb_source_id'       => $sg('fb_source_id'),
        'bank_iban'          => $sg('bank_iban'),
        'bank_bic'           => $sg('bank_bic'),
        'bank_account_owner' => $sg('bank_account_owner'),
        'bank_country'       => $sg('bank_country'),
        'by_recurring'       => ($raw['by_recurring'] ?? false) ? 1 : 0,
        'created_at'         => isset($raw['created_at']) ? substr($raw['created_at'], 0, 10) : null,
        'hausnummer'         => '',
        'nachricht'          => '',
        'mitglied'           => '',
        'anmerkungen'        => '',
    ];

    $meta = $raw['meta_info'] ?? null;
    if (is_array($meta) && !array_is_list($meta)) {
        if (($meta['item_name'] ?? '') === 'Mitgliedschaft' && !empty($meta['message'])) {
            $p['nachricht'] = $meta['message'];
        }
        if (!empty($meta['raw_title'])) {
            $p['title'] = $meta['raw_title'];
        }
    }

    foreach ($raw['fb_donation_custom_fields'] ?? [] as $field) {
        if (!$field) continue;
        if (($field['name'] ?? '') === 'Kinderherzstiftung' && ($field['value'] ?? '') === '1') $p['mitglied'] = 'Kinderherzstiftung';
        if (($field['name'] ?? '') === 'Herzstiftung') $p['mitglied'] = 'Herzstiftung';
        if (($field['name'] ?? '') === 'Informationen' && !empty($field['value'])) $p['nachricht'] .= ' Informationen: ' . $field['value'];
        if (($field['id']   ?? '') === '6053'           && !empty($field['value'])) $p['nachricht'] .= ' Verwendungszweck: ' . $field['value'];
    }

    foreach ($raw['fb_person_custom_fields'] ?? [] as $field) {
        if (!$field) continue;
        if (($field['id'] ?? '') === '10304' && !empty($field['value'])) $p['hausnummer'] = $field['value'];
    }

    $p['nachricht'] = trim($p['nachricht']);
    $p['raw_json']  = json_encode($raw, JSON_UNESCAPED_UNICODE);
    return $p;
}

function parseFrbPerson(array $raw): array {
    return [
        'person_id'  => isset($raw['id']) ? (string)$raw['id'] : ($raw['person_id'] ?? null),
        'email'      => $raw['email']      ?? null,
        'first_name' => $raw['first_name'] ?? null,
        'last_name'  => $raw['last_name']  ?? null,
        'salutation' => $raw['salutation'] ?? null,
        'title'      => $raw['title']      ?? null,
        'address'    => $raw['address']    ?? null,
        'post_code'  => $raw['post_code']  ?? null,
        'city'       => $raw['city']       ?? null,
        'country'    => $raw['country']    ?? null,
        'phone'      => $raw['phone']      ?? null,
        'birthday'   => $raw['birthday']   ?? null,
        'raw_json'   => json_encode($raw, JSON_UNESCAPED_UNICODE),
    ];
}

// ── Upsert helpers ────────────────────────────────────────────────────────────

function upsertTransaction(PDO $db, array $p): string {
    $p['fetched_at'] = date('c');
    $chk = $db->prepare('SELECT id FROM reporter_transactions WHERE transaction_id = ?');
    $chk->execute([$p['transaction_id']]);

    if ($chk->fetch()) {
        $db->prepare(
            'UPDATE reporter_transactions SET salutation=?,first_name=?,last_name=?,title=?,email=?,
             address=?,hausnummer=?,post_code=?,city=?,country=?,phone=?,birthday=?,company_name=?,
             amount=?,rhythm=?,receipt_status=?,source_name=?,fb_type_id=?,fb_source_id=?,bank_iban=?,
             bank_bic=?,bank_account_owner=?,bank_country=?,nachricht=?,mitglied=?,anmerkungen=?,
             by_recurring=?,created_at=?,fetched_at=?,raw_json=? WHERE transaction_id=?'
        )->execute([
            $p['salutation'],$p['first_name'],$p['last_name'],$p['title'],$p['email'],
            $p['address'],$p['hausnummer'],$p['post_code'],$p['city'],$p['country'],
            $p['phone'],$p['birthday'],$p['company_name'],$p['amount'],$p['rhythm'],
            $p['receipt_status'],$p['source_name'],$p['fb_type_id'],$p['fb_source_id'],
            $p['bank_iban'],$p['bank_bic'],$p['bank_account_owner'],$p['bank_country'],
            $p['nachricht'],$p['mitglied'],$p['anmerkungen'],$p['by_recurring'],
            $p['created_at'],$p['fetched_at'],$p['raw_json'],$p['transaction_id'],
        ]);
        return 'updated';
    }

    $db->prepare(
        'INSERT INTO reporter_transactions (transaction_id,salutation,first_name,last_name,title,email,
         address,hausnummer,post_code,city,country,phone,birthday,company_name,amount,rhythm,
         receipt_status,source_name,fb_type_id,fb_source_id,bank_iban,bank_bic,bank_account_owner,
         bank_country,nachricht,mitglied,anmerkungen,by_recurring,created_at,fetched_at,raw_json)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $p['transaction_id'],$p['salutation'],$p['first_name'],$p['last_name'],$p['title'],
        $p['email'],$p['address'],$p['hausnummer'],$p['post_code'],$p['city'],$p['country'],
        $p['phone'],$p['birthday'],$p['company_name'],$p['amount'],$p['rhythm'],
        $p['receipt_status'],$p['source_name'],$p['fb_type_id'],$p['fb_source_id'],
        $p['bank_iban'],$p['bank_bic'],$p['bank_account_owner'],$p['bank_country'],
        $p['nachricht'],$p['mitglied'],$p['anmerkungen'],$p['by_recurring'],
        $p['created_at'],$p['fetched_at'],$p['raw_json'],
    ]);
    return 'created';
}

function upsertPerson(PDO $db, array $p): void {
    $p['fetched_at'] = date('c');
    $chk = $db->prepare('SELECT id FROM reporter_persons WHERE email = ? AND person_id = ?');
    $chk->execute([$p['email'], $p['person_id']]);

    if ($row = $chk->fetch()) {
        $db->prepare(
            'UPDATE reporter_persons SET first_name=?,last_name=?,salutation=?,title=?,address=?,
             post_code=?,city=?,country=?,phone=?,birthday=?,fetched_at=?,raw_json=? WHERE id=?'
        )->execute([
            $p['first_name'],$p['last_name'],$p['salutation'],$p['title'],$p['address'],
            $p['post_code'],$p['city'],$p['country'],$p['phone'],$p['birthday'],
            $p['fetched_at'],$p['raw_json'],$row['id'],
        ]);
    } else {
        $db->prepare(
            'INSERT INTO reporter_persons (person_id,email,first_name,last_name,salutation,title,
             address,post_code,city,country,phone,birthday,fetched_at,raw_json)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $p['person_id'],$p['email'],$p['first_name'],$p['last_name'],$p['salutation'],
            $p['title'],$p['address'],$p['post_code'],$p['city'],$p['country'],
            $p['phone'],$p['birthday'],$p['fetched_at'],$p['raw_json'],
        ]);
    }
}

// ── Sync helpers ──────────────────────────────────────────────────────────────

function syncByDateRange(string $from, string $to, int $maxPages = 50): array {
    $db = getAdapterDb();
    $synced = $skipped = 0;
    // FRB-API: flache Filter date_min/date_max (kein criteria[...]), page ist
    // 1-basiert, max. 100 Datensätze/Seite, Abbruch über das hasMore-Flag.
    for ($page = 1; $page <= $maxPages; $page++) {
        $resp = frbApiGet('transactions.json', [
            'date_min' => $from,
            'date_max' => $to,
            'page'     => $page,
            'perPage'  => 100,
        ]);
        $items = $resp['data'] ?? [];
        foreach ($items as $raw) {
            $result = upsertTransaction($db, parseFrbTransaction($raw));
            if ($result !== 'skipped') {
                $synced++;
            } else {
                $skipped++;
            }
        }
        if (empty($items) || empty($resp['hasMore'])) break;
    }
    return ['synced' => $synced, 'skipped' => $skipped];
}

function syncAll(int $maxPages = 50): array {
    $db = getAdapterDb();
    $created = $updated = 0;
    for ($page = 0; $page < $maxPages; $page++) {
        $resp  = frbApiGet('transactions.json', ['page' => $page, 'perPage' => 200]);
        $items = $resp['data'] ?? [];
        if (empty($items)) break;
        $pageCreated = 0;
        foreach ($items as $raw) {
            $result = upsertTransaction($db, parseFrbTransaction($raw));
            if ($result === 'created') { $created++; $pageCreated++; } else $updated++;
        }
        // API returns newest-first; if entire page was already known, stop paginating
        if ($pageCreated === 0) break;
    }
    return ['synced' => $created + $updated, 'created' => $created, 'updated' => $updated, 'skipped' => 0];
}

function frbobjectInsertValues(array $t): array {
    return [
        $t['transaction_id'] ?? null, $t['email'] ?? null,
        $t['first_name'] ?? null,     $t['last_name'] ?? null,
        $t['salutation'] ?? null,     $t['title'] ?? null,
        $t['address'] ?? null,        $t['hausnummer'] ?? null,
        $t['post_code'] ?? null,      $t['city'] ?? null,
        $t['country'] ?? null,        $t['phone'] ?? null,
        $t['birthday'] ?? null,       $t['company_name'] ?? null,
        $t['amount'] ?? null,         $t['rhythm'] ?? null,
        $t['receipt_status'] ?? null, $t['source_name'] ?? null,
        $t['fb_type_id'] ?? null,     $t['fb_source_id'] ?? null,
        $t['bank_iban'] ?? null,      $t['bank_bic'] ?? null,
        $t['bank_account_owner'] ?? null, $t['bank_country'] ?? null,
        $t['nachricht'] ?? null,      $t['mitglied'] ?? null,
        $t['anmerkungen'] ?? null,    $t['created_at'] ?? null,
        $t['created_at'] ?? null,
    ];
}

const FRBOBJECT_INSERT_SQL = 'INSERT INTO frbobject (transaction_id,email,first_name,last_name,
    salutation,title,address,hausnummer,post_code,city,country,phone,birthday,company_name,
    amount,rhythm,receipt_status,source_name,fb_type_id,fb_source_id,bank_iban,bank_bic,
    bank_account_owner,bank_country,nachricht,mitglied,anmerkungen,created_at,timestamp)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';

// ── Route dispatch ────────────────────────────────────────────────────────────

$route  = trim($_GET['route'] ?? '');
$method = $_SERVER['REQUEST_METHOD'];

// ─── frb_sync_daterange ───────────────────────────────────────────────────────
if ($route === 'frb_sync_daterange') {
    $from = $_GET['from'] ?? '';
    $to   = $_GET['to']   ?? '';
    if (!$from || !$to) jsonError(400, '"from" und "to" sind erforderlich');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))
        jsonError(400, 'Datumsformat muss YYYY-MM-DD sein');
    $pages  = min((int)($_GET['maxPages'] ?? 50), 200);
    $result = syncByDateRange($from, $to, $pages);
    jsonResponse(['message' => "Sync {$from} – {$to} abgeschlossen", ...$result]);
}

// ─── frb_sync_all ────────────────────────────────────────────────────────────
if ($route === 'frb_sync_all') {
    $pages  = min((int)($_GET['maxPages'] ?? 50), 200);
    $result = syncAll($pages);
    jsonResponse(['message' => 'Vollständiger Sync abgeschlossen', ...$result]);
}

// ─── frb_sync_transaction ────────────────────────────────────────────────────
if ($route === 'frb_sync_transaction') {
    $id = trim($_GET['id'] ?? '');
    if (!$id) jsonError(400, '"id" fehlt');

    // FRB kennt zwei Kennungen: die numerische interne "id" und die
    // Transaktions-Referenz "transaction_id" (Format FB-T-xxxx). Je nach
    // Eingabeformat das passende Kriterium wählen, sonst greift die Suche ins Leere.
    $isRef    = (stripos($id, 'FB-') === 0) || !ctype_digit($id);
    $criteria = $isRef ? 'transaction_id' : 'id';
    $resp     = frbApiGet('transactions.json', ["criteria[{$criteria}]" => $id]);
    $items    = $resp['data'] ?? [];

    // Sicherheitsnetz: Ignoriert die FRB-API ein Kriterium, liefert sie eine
    // ungefilterte Liste. Niemals blind $items[0] übernehmen, sondern das
    // Ergebnis explizit gegen die Eingabe prüfen.
    $match = null;
    foreach ($items as $it) {
        if ((string)($it['transaction_id'] ?? '') === $id
            || (string)($it['id'] ?? '') === $id) { $match = $it; break; }
    }
    if (!$match) jsonResponse(['error' => "Keine Transaktion mit ID {$id} gefunden"]);

    $db = getAdapterDb();
    $p  = parseFrbTransaction($match);
    upsertTransaction($db, $p);
    $s = $db->prepare('SELECT * FROM reporter_transactions WHERE transaction_id = ?');
    $s->execute([$p['transaction_id']]);
    jsonResponse($s->fetch() ?: ['error' => 'Nicht gefunden']);
}

// ─── frb_sync_token ──────────────────────────────────────────────────────────
if ($route === 'frb_sync_token') {
    $token = trim($_GET['token'] ?? '');
    if (!$token) jsonError(400, '"token" fehlt');
    $resp  = frbApiGet('transactions.json', ['criteria[token]' => $token]);
    $items = $resp['data'] ?? [];
    if (empty($items)) jsonResponse(['error' => "Keine Transaktion mit Token {$token} gefunden"]);
    $db = getAdapterDb();
    $p  = parseFrbTransaction($items[0]);
    upsertTransaction($db, $p);
    $s = $db->prepare('SELECT * FROM reporter_transactions WHERE transaction_id = ?');
    $s->execute([$p['transaction_id']]);
    jsonResponse($s->fetch() ?: ['error' => 'Nicht gefunden']);
}

// ─── frb_sync_persons ────────────────────────────────────────────────────────
if ($route === 'frb_sync_persons') {
    $email = trim($_GET['email'] ?? '');
    if (!$email) jsonError(400, '"email" fehlt');
    $resp  = frbApiGet('persons.json', ['email' => $email]);
    $items = $resp['data'] ?? [];
    $db    = getAdapterDb();
    foreach ($items as $raw) upsertPerson($db, parseFrbPerson($raw));
    $s = $db->prepare('SELECT * FROM reporter_persons WHERE email = ?');
    $s->execute([$email]);
    $persons = $s->fetchAll();
    jsonResponse(['message' => count($persons) . ' Person(en) für ' . $email . ' synchronisiert', 'data' => $persons]);
}

// ─── frb_local_transactions ───────────────────────────────────────────────────
if ($route === 'frb_local_transactions') {
    $db       = getAdapterDb();
    $from     = $_GET['from']  ?? null;
    $to       = $_GET['to']    ?? null;
    $email    = trim((string)($_GET['email']    ?? ''));
    $lastName = trim((string)($_GET['lastName'] ?? ''));
    $source   = trim((string)($_GET['source']   ?? ''));
    $tid      = $_GET['transactionId'] ?? null;
    $page     = max(0, (int)($_GET['page']  ?? 0));
    $limit    = min(500, max(1, (int)($_GET['limit'] ?? 50)));

    $where = [];
    $binds = [];
    if ($from)            { $where[] = 'created_at >= ?';    $binds[] = $from; }
    if ($to)              { $where[] = 'created_at <= ?';    $binds[] = $to; }
    if ($email !== '')    { $where[] = 'email LIKE ?';       $binds[] = '%' . $email . '%'; }
    if ($lastName !== '') { $where[] = 'last_name LIKE ?';   $binds[] = '%' . $lastName . '%'; }
    if ($source !== '')   { $where[] = 'source_name LIKE ?'; $binds[] = '%' . $source . '%'; }
    if ($tid)             { $where[] = 'transaction_id = ?'; $binds[] = $tid; }

    $wc   = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $cntS = $db->prepare("SELECT COUNT(*) FROM reporter_transactions {$wc}");
    $cntS->execute($binds);
    $total = (int)$cntS->fetchColumn();

    $dataS = $db->prepare("SELECT * FROM reporter_transactions {$wc} ORDER BY created_at DESC LIMIT ? OFFSET ?");
    $dataS->execute([...$binds, $limit, $page * $limit]);
    jsonResponse(['data' => $dataS->fetchAll(), 'total' => $total]);
}

// ─── frb_local_persons ────────────────────────────────────────────────────────
if ($route === 'frb_local_persons') {
    $db    = getAdapterDb();
    $email = trim($_GET['email'] ?? '');
    if ($email) {
        $s = $db->prepare('SELECT * FROM reporter_persons WHERE email = ?');
        $s->execute([$email]);
    } else {
        $s = $db->query('SELECT * FROM reporter_persons ORDER BY last_name');
    }
    $data = $s->fetchAll();
    jsonResponse(['data' => $data, 'total' => count($data)]);
}

// ─── import_status ───────────────────────────────────────────────────────────
if ($route === 'import_status') {
    try {
        $db = getAdapterDb();
        $safeCount = function(PDO $db, string $table): int {
            $tables = $db->query("SHOW TABLES LIKE '{$table}'")->fetchAll();
            if (empty($tables)) return 0;
            return (int)$db->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        };
        jsonResponse([
            'users'                => $safeCount($db, 'user'),
            'frbobjects'           => $safeCount($db, 'frbobject'),
            'reporter_transactions'=> $safeCount($db, 'reporter_transactions'),
            'reporter_persons'     => $safeCount($db, 'reporter_persons'),
        ]);
    } catch (PDOException $e) {
        jsonError(500, 'DB-Fehler: ' . $e->getMessage());
    }
}

// ─── import_reimport ─────────────────────────────────────────────────────────
if ($route === 'import_reimport') {
    $db = getAdapterDb();
    $db->exec('DELETE FROM reporter_transactions');
    $db->exec('DELETE FROM reporter_persons');
    $result = syncAll(100);
    jsonResponse(['message' => 'Reimport abgeschlossen', 'transactions' => $result['synced'], 'persons' => 0]);
}

// ─── import_users ────────────────────────────────────────────────────────────
if ($route === 'import_users') {
    $email = trim($_GET['email'] ?? '');
    $name  = trim($_GET['name']  ?? '');
    $id    = (int)($_GET['id']   ?? 0);
    if (!$email && !$name && !$id) jsonError(400, 'Mindestens ein Suchfeld erforderlich');

    $where = [];
    $binds = [];
    if ($email) { $where[] = 'email LIKE ?'; $binds[] = '%' . $email . '%'; }
    if ($name)  {
        $where[] = '(firstname LIKE ? OR lastname LIKE ? OR name LIKE ?)';
        $binds[] = '%'.$name.'%'; $binds[] = '%'.$name.'%'; $binds[] = '%'.$name.'%';
    }
    if ($id)    { $where[] = 'id = ?'; $binds[] = $id; }

    try {
        $s = getAdapterDb()->prepare('SELECT * FROM user WHERE ' . implode(' AND ', $where) . ' ORDER BY lastname ASC LIMIT 200');
        $s->execute($binds);
        $data = $s->fetchAll();
        jsonResponse(['data' => $data, 'total' => count($data)]);
    } catch (PDOException $e) {
        jsonError(500, 'DB-Fehler: ' . $e->getMessage());
    }
}

// ─── import_frbobjects ────────────────────────────────────────────────────────
if ($route === 'import_frbobjects') {
    $email = trim($_GET['email'] ?? '');
    $tid   = trim($_GET['transactionId'] ?? '');
    if (!$email && !$tid) jsonError(400, 'E-Mail oder Transaktions-ID erforderlich');

    $where = [];
    $binds = [];
    if ($email) { $where[] = 'email LIKE ?'; $binds[] = '%' . $email . '%'; }
    if ($tid)   { $where[] = 'transaction_id = ?'; $binds[] = $tid; }

    try {
        $s = getAdapterDb()->prepare('SELECT * FROM frbobject WHERE ' . implode(' AND ', $where) . ' ORDER BY timestamp DESC LIMIT 200');
        $s->execute($binds);
        $data = $s->fetchAll();
        jsonResponse(['data' => $data, 'total' => count($data)]);
    } catch (PDOException $e) {
        jsonError(500, 'DB-Fehler: ' . $e->getMessage());
    }
}

// ─── import_reconcile ─────────────────────────────────────────────────────────
if ($route === 'import_reconcile') {
    try {
        $db = getAdapterDb();

        $total   = (int)$db->query('SELECT COUNT(*) FROM reporter_transactions')->fetchColumn();
        $missing = (int)$db->query(
            'SELECT COUNT(*) FROM reporter_transactions t
             LEFT JOIN frbobject f ON f.transaction_id = t.transaction_id
             WHERE f.transaction_id IS NULL'
        )->fetchColumn();

        $rows = $db->query(
            'SELECT t.transaction_id, t.email, t.first_name, t.last_name, t.created_at
             FROM reporter_transactions t
             LEFT JOIN frbobject f ON f.transaction_id = t.transaction_id
             WHERE f.transaction_id IS NULL
             ORDER BY t.created_at DESC'
        )->fetchAll();

        jsonResponse(['total' => $total, 'matched' => $total - $missing, 'missing' => $missing, 'rows' => $rows]);
    } catch (Exception $e) {
        jsonError(500, 'Fehler: ' . $e->getMessage());
    }
}

// ─── import_reconcile_detail ──────────────────────────────────────────────────
if ($route === 'import_reconcile_detail') {
    $tid = trim($_GET['transactionId'] ?? '');
    if (!$tid) jsonError(400, 'transactionId fehlt');
    try {
        $db = getAdapterDb();

        $s = $db->prepare('SELECT * FROM reporter_transactions WHERE transaction_id = ? LIMIT 1');
        $s->execute([$tid]);
        $transaction = $s->fetch() ?: null;

        $email = $transaction['email'] ?? null;
        if (!$email) {
            $s = $db->prepare('SELECT email FROM frbobject WHERE transaction_id = ? LIMIT 1');
            $s->execute([$tid]);
            $email = $s->fetchColumn() ?: null;
        }

        $transactions = $transaction ? [$transaction] : [];
        $frbobjects = $users = $persons = [];

        if ($email) {
            $s = $db->prepare('SELECT * FROM reporter_transactions WHERE LOWER(email) = LOWER(?) ORDER BY created_at DESC');
            $s->execute([$email]);
            $transactions = $s->fetchAll();

            $s = $db->prepare('SELECT * FROM frbobject WHERE LOWER(email) = LOWER(?) ORDER BY timestamp DESC LIMIT 50');
            $s->execute([$email]);
            $frbobjects = $s->fetchAll();

            $s = $db->prepare('SELECT * FROM user WHERE LOWER(email) = LOWER(?) LIMIT 10');
            $s->execute([$email]);
            $users = $s->fetchAll();

            $s = $db->prepare('SELECT * FROM reporter_persons WHERE LOWER(email) = LOWER(?)');
            $s->execute([$email]);
            $persons = $s->fetchAll();
        }

        jsonResponse(['transaction' => $transaction, 'transactions' => $transactions, 'frbobjects' => $frbobjects, 'users' => $users, 'persons' => $persons]);
    } catch (Exception $e) {
        jsonError(500, 'Fehler: ' . $e->getMessage());
    }
}

// ─── import_reconcile_create ──────────────────────────────────────────────────
if ($route === 'import_reconcile_create') {
    if ($method !== 'POST') jsonError(405, 'Method not allowed');
    $tid = trim($_GET['transactionId'] ?? '');
    if (!$tid) jsonError(400, 'transactionId fehlt');
    try {
        $db = getAdapterDb();

        $s = $db->prepare('SELECT * FROM reporter_transactions WHERE transaction_id = ? LIMIT 1');
        $s->execute([$tid]);
        $t = $s->fetch();
        if (!$t) jsonResponse(['created' => false]);

        $chk = $db->prepare('SELECT id FROM frbobject WHERE transaction_id = ? LIMIT 1');
        $chk->execute([$tid]);
        if ($chk->fetch()) jsonResponse(['created' => false]);

        $db->prepare(FRBOBJECT_INSERT_SQL)->execute(frbobjectInsertValues($t));
        jsonResponse(['created' => true]);
    } catch (Exception $e) {
        jsonError(500, 'Fehler: ' . $e->getMessage());
    }
}

// ─── import_sync_latest ───────────────────────────────────────────────────────
if ($route === 'import_sync_latest') {
    $db  = getAdapterDb();
    $row = $db->query('SELECT MAX(created_at) as last_date FROM reporter_transactions')->fetch();
    $lastDate = $row['last_date'] ?? null;
    $from     = $lastDate
        ? date('Y-m-d', strtotime($lastDate . ' -1 day'))
        : date('Y-m-d', strtotime('-7 days'));
    $to       = date('Y-m-d');
    $result   = syncByDateRange($from, $to);
    jsonResponse([...$result, 'from' => $from, 'to' => $to]);
}

// ─── import_import_missing_email ──────────────────────────────────────────────
if ($route === 'import_import_missing_email') {
    if ($method !== 'POST') jsonError(405, 'Method not allowed');
    $email = trim($_GET['email'] ?? '');
    if (!$email) jsonError(400, '"email" fehlt');

    $db       = getAdapterDb();
    $imported = $skipped = $page = 0;

    while (true) {
        $resp  = frbApiGet('transactions.json', ['criteria[email]' => $email, 'page' => $page, 'perPage' => 200]);
        $items = $resp['data'] ?? [];
        if (empty($items)) break;

        foreach ($items as $raw) {
            $p = parseFrbTransaction($raw);
            if (!$p['transaction_id']) { $skipped++; continue; }
            $chk = $db->prepare('SELECT id FROM frbobject WHERE transaction_id = ? LIMIT 1');
            $chk->execute([$p['transaction_id']]);
            if ($chk->fetch()) { $skipped++; continue; }
            try {
                $db->prepare(FRBOBJECT_INSERT_SQL)->execute(frbobjectInsertValues($p));
                $imported++;
            } catch (Exception) { $skipped++; }
        }
        if (count($items) < 200) break;
        $page++;
    }
    jsonResponse(['email' => $email, 'imported' => $imported, 'skipped' => $skipped]);
}

// ─── import_import_missing ────────────────────────────────────────────────────
if ($route === 'import_import_missing') {
    if ($method !== 'POST') jsonError(405, 'Method not allowed');
    set_time_limit(300);

    $db = getAdapterDb();

    $missing = $db->query(
        'SELECT DISTINCT t.email FROM reporter_transactions t
         LEFT JOIN frbobject f ON f.transaction_id = t.transaction_id
         WHERE f.transaction_id IS NULL AND t.email IS NOT NULL AND t.email != ""'
    )->fetchAll(PDO::FETCH_COLUMN);

    $results = [];
    $totalImported = $totalSkipped = 0;

    foreach ($missing as $email) {
        $imported = $skipped = $page = 0;
        while (true) {
            $resp  = frbApiGet('transactions.json', ['criteria[email]' => $email, 'page' => $page, 'perPage' => 200]);
            $items = $resp['data'] ?? [];
            if (empty($items)) break;
            foreach ($items as $raw) {
                $p = parseFrbTransaction($raw);
                if (!$p['transaction_id']) { $skipped++; continue; }
                $chk = $db->prepare('SELECT id FROM frbobject WHERE transaction_id = ? LIMIT 1');
                $chk->execute([$p['transaction_id']]);
                if ($chk->fetch()) { $skipped++; continue; }
                try { $db->prepare(FRBOBJECT_INSERT_SQL)->execute(frbobjectInsertValues($p)); $imported++; }
                catch (Exception) { $skipped++; }
            }
            if (count($items) < 200) break;
            $page++;
        }
        $results[]      = ['email' => $email, 'imported' => $imported, 'skipped' => $skipped];
        $totalImported += $imported;
        $totalSkipped  += $skipped;
    }
    jsonResponse(['processed' => count($missing), 'totalImported' => $totalImported, 'totalSkipped' => $totalSkipped, 'results' => $results]);
}

// ─── frb_sync_recent ─────────────────────────────────────────────────────────
if ($route === 'frb_sync_recent') {
    $limit = min(200, max(1, (int)($_GET['limit'] ?? 10)));
    $db    = getAdapterDb();
    $resp  = frbApiGet('transactions.json', ['page' => 0, 'perPage' => $limit]);
    $items = $resp['data'] ?? [];
    $created = $updated = 0;
    foreach ($items as $raw) {
        $result = upsertTransaction($db, parseFrbTransaction($raw));
        if ($result === 'created') $created++; else $updated++;
    }
    jsonResponse([
        'message' => "Letzte {$limit} Transaktionen abgerufen",
        'fetched'  => count($items),
        'created'  => $created,
        'updated'  => $updated,
    ]);
}

// ─── frb_sync_page ───────────────────────────────────────────────────────────
if ($route === 'frb_sync_page') {
    $startPage = max(0, (int)($_GET['page']    ?? 0));
    $perPage   = min(200, max(1, (int)($_GET['perPage'] ?? 20)));
    $pages     = min(10,  max(1, (int)($_GET['pages']   ?? 1)));

    $db = getAdapterDb();
    $created = $updated = $fetched = 0;
    $hasMore = false;

    for ($p = $startPage; $p < $startPage + $pages; $p++) {
        $resp  = frbApiGet('transactions.json', ['page' => $p, 'perPage' => $perPage]);
        $items = $resp['data'] ?? [];
        foreach ($items as $raw) {
            $result = upsertTransaction($db, parseFrbTransaction($raw));
            if ($result === 'created') $created++; else $updated++;
            $fetched++;
        }
        if (count($items) < $perPage) { $hasMore = false; break; }
        $hasMore = true;
    }

    jsonResponse([
        'fetched'   => $fetched,
        'created'   => $created,
        'updated'   => $updated,
        'nextPage'  => $startPage + $pages,
        'hasMore'   => $hasMore,
    ]);
}

// ─── import_frb_no_user ───────────────────────────────────────────────────────
if ($route === 'import_frb_no_user') {
    $from  = trim($_GET['from']  ?? '');
    $to    = trim($_GET['to']    ?? '');
    $email = trim($_GET['email'] ?? '');

    $where = ['u.email IS NULL'];
    $binds = [];

    if ($from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $where[] = 'f.timestamp >= ?'; $binds[] = $from;
    }
    if ($to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $where[] = 'f.timestamp <= ?'; $binds[] = $to;
    }
    if ($email) {
        $where[] = 'LOWER(f.email) LIKE LOWER(?)'; $binds[] = '%' . $email . '%';
    }

    $wc   = 'WHERE ' . implode(' AND ', $where);
    $join = 'LEFT JOIN user u ON LOWER(u.email) = LOWER(f.email) AND u.timestamp >= f.timestamp AND u.timestamp < DATE_ADD(f.timestamp, INTERVAL 1 DAY)';

    try {
        $db = getAdapterDb();

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM frbobject f {$join} {$wc}");
        $cntStmt->execute($binds);
        $total = (int)$cntStmt->fetchColumn();

        $dataStmt = $db->prepare("SELECT f.* FROM frbobject f {$join} {$wc} ORDER BY f.timestamp DESC LIMIT 500");
        $dataStmt->execute($binds);
        $rows = $dataStmt->fetchAll();

        jsonResponse(['total' => $total, 'data' => $rows]);
    } catch (PDOException $e) {
        jsonError(500, 'DB-Fehler: ' . $e->getMessage());
    }
}

// ─── frb_local_objects ───────────────────────────────────────────────────────
if ($route === 'frb_local_objects') {
    $db      = getAdapterDb();
    $q       = trim($_GET['q'] ?? '');
    $from    = $_GET['from'] ?? '';
    $to      = $_GET['to']   ?? '';
    $type    = $_GET['type'] ?? null;   // exakter fb_type_id-Filter (vom Chart)
    $page    = max(1, (int)($_GET['page']    ?? 1));
    $perPage = min(200, max(10, (int)($_GET['perPage'] ?? 50)));

    $where = ['1=1']; $params = [];
    if ($q !== '') {
        $like = '%' . $q . '%';
        $cols = ['email','first_name','last_name','transaction_id','company_name',
                 'source_name','fb_type_id','address','city','amount','mitglied','anmerkungen'];
        $where[] = '(' . implode(' OR ', array_map(fn($c) => "$c LIKE ?", $cols)) . ')';
        foreach ($cols as $_) $params[] = $like;
    }
    if ($type !== null) {
        if ($type === '(leer)') {
            $where[] = "(fb_type_id IS NULL OR TRIM(fb_type_id) = '')";
        } else {
            $where[] = 'fb_type_id = ?';
            $params[] = $type;
        }
    }
    if ($from !== '') { $where[] = 'DATE(created_at) >= ?'; $params[] = $from; }
    if ($to   !== '') { $where[] = 'DATE(created_at) <= ?'; $params[] = $to; }
    $wStr = implode(' AND ', $where);

    try {
        $cntStmt = $db->prepare("SELECT COUNT(*) FROM frbobject WHERE $wStr");
        $cntStmt->execute($params);
        $total = (int)$cntStmt->fetchColumn();

        $offset   = ($page - 1) * $perPage;
        $dataStmt = $db->prepare("SELECT * FROM frbobject WHERE $wStr ORDER BY created_at DESC LIMIT $perPage OFFSET $offset");
        $dataStmt->execute($params);
        $data = $dataStmt->fetchAll();

        // Type distribution — date-filtered only, not query-filtered
        $cWhere = ['1=1']; $cParams = [];
        if ($from !== '') { $cWhere[] = 'DATE(created_at) >= ?'; $cParams[] = $from; }
        if ($to   !== '') { $cWhere[] = 'DATE(created_at) <= ?'; $cParams[] = $to; }
        $cStmt = $db->prepare(
            "SELECT COALESCE(NULLIF(TRIM(fb_type_id),''), '(leer)') AS type, COUNT(*) AS cnt
             FROM frbobject WHERE " . implode(' AND ', $cWhere) .
            " GROUP BY fb_type_id ORDER BY cnt DESC"
        );
        $cStmt->execute($cParams);
        $chart = $cStmt->fetchAll();

        jsonResponse(['total' => $total, 'data' => $data, 'chart' => $chart,
                      'page' => $page, 'perPage' => $perPage, 'pages' => (int)ceil($total / $perPage)]);
    } catch (PDOException $e) {
        jsonError(500, 'DB-Fehler: ' . $e->getMessage());
    }
}

// ─── import_user_from_transaction ─────────────────────────────────────────────
if ($route === 'import_user_from_transaction') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError(405, 'POST erforderlich.');
    $tid = trim($_POST['transactionId'] ?? '');
    if ($tid === '') jsonError(400, 'transactionId fehlt.');

    try {
        $frb = getAdapterDb();  // Lesen: reporter_transactions
        $db  = getDb();         // Schreiben: user (Haupt-DB)

        $st = $frb->prepare('SELECT * FROM reporter_transactions WHERE transaction_id = ? LIMIT 1');
        $st->execute([$tid]);
        $t = $st->fetch();
        if (!$t) jsonError(404, 'Transaktion nicht gefunden.');

        $isMembership = trim($t['mitglied'] ?? '') !== ''
                     || stripos($t['source_name'] ?? '', 'mitglied') !== false;
        if (!$isMembership) {
            jsonResponse(['ok' => false, 'reason' => 'not_membership', 'message' => 'Keine Mitgliedschaftstransaktion.']);
            exit;
        }

        $email = strtolower(trim($t['email'] ?? ''));
        if ($email === '') jsonError(400, 'Transaktion enthält keine E-Mail-Adresse.');

        $chk = $db->prepare('SELECT uid FROM user WHERE LOWER(TRIM(email)) = ? LIMIT 1');
        $chk->execute([$email]);
        if ($chk->fetchColumn()) {
            jsonResponse(['ok' => false, 'reason' => 'already_exists', 'message' => 'E-Mail bereits in user-Tabelle vorhanden.']);
            exit;
        }

        $newUid = (int)($db->query(
            'SELECT MIN(uid) FROM (SELECT 1 AS uid UNION SELECT uid+1 FROM user) AS c WHERE uid NOT IN (SELECT uid FROM user)'
        )->fetchColumn() ?? 1);

        $fn   = trim($t['first_name'] ?? '');
        $ln   = trim($t['last_name']  ?? '');
        $em   = trim($t['email'] ?? '');
        $defaultCredential = defaultMemberCredential();
        $data = [
            'uid'          => $newUid,
            'id'           => 0,
            'firstname'    => $fn,
            'lastname'     => $ln,
            'name'         => trim("$fn $ln"),
            'salutation'   => trim($t['salutation'] ?? ''),
            'title'        => trim($t['title']      ?? ''),
            'email'        => $em,
            'userid'       => $em,
            'username'     => $em,
            'street'       => trim($t['address']    ?? ''),
            'streetno'     => trim($t['hausnummer'] ?? ''),
            'zipcode'      => trim($t['post_code']  ?? ''),
            'city'         => trim($t['city']       ?? ''),
            'country'      => trim($t['country']    ?? ''),
            'status'       => 'ok',
            'source'       => 'FRB Import',
            'password'     => $defaultCredential,
            'access_token' => $defaultCredential,
            'onetimetoken' => $defaultCredential,
            'timestamp'    => date('Y-m-d H:i:s'),
        ];

        $fields = array_keys($data);
        $ins = $db->prepare(
            'INSERT INTO user (' . implode(',', $fields) . ') VALUES (' . implode(',', array_fill(0, count($fields), '?')) . ')'
        );
        $ins->execute(array_map(fn($v) => $v === '' ? null : $v, array_values($data)));

        jsonResponse(['ok' => true, 'uid' => $newUid, 'email' => $em, 'name' => $data['name']]);
    } catch (Throwable $e) {
        jsonError(500, $e->getMessage());
    }
    exit;
}

// ─── import_user_from_frbobject ───────────────────────────────────────────────
if ($route === 'import_user_from_frbobject') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError(405, 'POST erforderlich.');
    $tid = trim($_POST['transactionId'] ?? '');
    if ($tid === '') jsonError(400, 'transactionId fehlt.');

    try {
        $frb = getAdapterDb();  // Lesen: frbobject
        $db  = getDb();         // Schreiben: user (Haupt-DB)

        $st = $frb->prepare('SELECT * FROM frbobject WHERE transaction_id = ? LIMIT 1');
        $st->execute([$tid]);
        $t = $st->fetch();
        if (!$t) jsonError(404, 'frbobject-Eintrag nicht gefunden.');

        $isMembership = trim($t['mitglied'] ?? '') !== ''
                     || stripos($t['source_name'] ?? '', 'mitglied') !== false;
        if (!$isMembership) {
            jsonResponse(['ok' => false, 'reason' => 'not_membership', 'message' => 'Keine Mitgliedschaftstransaktion.']);
            exit;
        }

        $email = strtolower(trim($t['email'] ?? ''));
        if ($email === '') jsonError(400, 'Eintrag enthält keine E-Mail-Adresse.');

        $chk = $db->prepare('SELECT uid FROM user WHERE LOWER(TRIM(email)) = ? LIMIT 1');
        $chk->execute([$email]);
        if ($chk->fetchColumn()) {
            jsonResponse(['ok' => false, 'reason' => 'already_exists', 'message' => 'E-Mail bereits in user-Tabelle vorhanden.']);
            exit;
        }

        $newUid = (int)($db->query(
            'SELECT MIN(uid) FROM (SELECT 1 AS uid UNION SELECT uid+1 FROM user) AS c WHERE uid NOT IN (SELECT uid FROM user)'
        )->fetchColumn() ?? 1);

        $fn   = trim($t['first_name'] ?? '');
        $ln   = trim($t['last_name']  ?? '');
        $em   = trim($t['email'] ?? '');
        $defaultCredential = defaultMemberCredential();
        $data = [
            'uid'          => $newUid,
            'id'           => 0,
            'firstname'    => $fn,
            'lastname'     => $ln,
            'name'         => trim("$fn $ln"),
            'salutation'   => trim($t['salutation'] ?? ''),
            'email'        => $em,
            'userid'       => $em,
            'username'     => $em,
            'street'       => trim($t['address']    ?? ''),
            'streetno'     => trim($t['hausnummer'] ?? ''),
            'zipcode'      => trim($t['post_code']  ?? ''),
            'city'         => trim($t['city']       ?? ''),
            'country'      => trim($t['country']    ?? ''),
            'status'       => 'ok',
            'source'       => 'FRB Import',
            'password'     => $defaultCredential,
            'access_token' => $defaultCredential,
            'onetimetoken' => $defaultCredential,
            'timestamp'    => date('Y-m-d H:i:s'),
        ];

        $fields = array_keys($data);
        $ins = $db->prepare(
            'INSERT INTO user (' . implode(',', $fields) . ') VALUES (' . implode(',', array_fill(0, count($fields), '?')) . ')'
        );
        $ins->execute(array_map(fn($v) => $v === '' ? null : $v, array_values($data)));

        jsonResponse(['ok' => true, 'uid' => $newUid, 'email' => $em, 'name' => $data['name']]);
    } catch (Throwable $e) {
        jsonError(500, $e->getMessage());
    }
    exit;
}

// ─── frb_not_in_user ─────────────────────────────────────────────────────────
if ($route === 'frb_not_in_user') {
    try {
        $weeks = max(1, min(52, (int)($_GET['weeks'] ?? 4)));

        // User-E-Mails aus Haupt-DB laden
        $userEmails = [];
        $st = getDb()->query(
            "SELECT LOWER(TRIM(email)) FROM user
             WHERE email IS NOT NULL AND TRIM(email) != '' AND TRIM(email) != '0'"
        );
        while ($em = $st->fetchColumn()) {
            if ($em !== '') $userEmails[$em] = true;
        }

        // frbobject-Datensätze der letzten N Wochen aus Adapter-DB laden
        $from = date('Y-m-d', strtotime("-{$weeks} weeks"));
        $st = getAdapterDb()->prepare(
            "SELECT transaction_id, email, first_name, last_name, salutation,
                    source_name, mitglied, amount, rhythm, fb_type_id,
                    address, hausnummer, post_code, city, country,
                    created_at, timestamp
             FROM frbobject
             WHERE created_at >= ?
             ORDER BY created_at DESC
             LIMIT 2000"
        );
        $st->execute([$from]);
        $rows = $st->fetchAll();

        // PHP-seitiger Abgleich: kein User-Match wenn E-Mail leer oder nicht in user
        $result = [];
        foreach ($rows as $row) {
            $em = strtolower(trim($row['email'] ?? ''));
            if ($em === '' || !isset($userEmails[$em])) {
                $result[] = $row;
            }
        }

        jsonResponse([
            'data'  => $result,
            'total' => count($result),
            'weeks' => $weeks,
            'from'  => $from,
        ]);
    } catch (Throwable $e) {
        jsonError(500, $e->getMessage());
    }
    exit;
}

// ─── frb_enrich_rows ─────────────────────────────────────────────────────────
if ($route === 'frb_enrich_rows') {
    try {
        $input  = json_decode(file_get_contents('php://input'), true) ?? [];
        $emails = array_values(array_unique(array_filter(
            array_map(fn($e) => strtolower(trim($e['email'] ?? '')), $input)
        )));

        if (empty($emails)) { jsonResponse([]); exit; }

        $ph = implode(',', array_fill(0, count($emails), '?'));

        // User-Existenz (Haupt-DB)
        $inUser = [];
        try {
            $st = getDb()->prepare(
                "SELECT LOWER(TRIM(email)) FROM user WHERE LOWER(TRIM(email)) IN ($ph)"
            );
            $st->execute($emails);
            $inUser = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable) {}

        // Mail gesendet (Adapter-DB)
        $mailSent = [];
        try {
            $st = getAdapterDb()->prepare(
                "SELECT LOWER(TRIM(address)) AS addr, MAX(timestamp) AS ts
                 FROM mailer
                 WHERE LOWER(TRIM(address)) IN ($ph)
                 GROUP BY LOWER(TRIM(address))"
            );
            $st->execute($emails);
            foreach ($st->fetchAll() as $row) {
                $mailSent[$row['addr']] = $row['ts'];
            }
        } catch (Throwable) {}

        $result = [];
        foreach ($emails as $em) {
            $result[$em] = [
                'in_user'   => isset($inUser[$em]),
                'mail_sent' => $mailSent[$em] ?? null,
            ];
        }
        jsonResponse($result);
    } catch (Throwable $e) {
        jsonError(500, $e->getMessage());
    }
    exit;
}

jsonError(404, 'Unbekannte Route: ' . htmlspecialchars($route));
