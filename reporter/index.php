<?php
/**
 * Admin-Backend für Benutzerverwaltung
 * Professionelles PHP-Backend ohne Composer
 */
/*
$config = require '/data/app/admin_backend_key.php';

$expectedKey = $config['access_key'];
$providedKey = $_SERVER['HTTP_X_ACCESS_KEY'] ?? '';

if (!hash_equals($expectedKey, $providedKey)) {
    echo "Y" . $providedKey;
    http_response_code(403);
    exit('403 Forbidden');
}
*/
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/member_input.php';

function memberTokenUuidV4(): string {
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
}

/** Preserve issued tokens; only missing tokens receive a fresh value. */
function memberFillMissingTokens(array $user): array {
    foreach (['access_token', 'onetimetoken'] as $field) {
        if (empty($user[$field])) $user[$field] = memberTokenUuidV4();
    }
    return $user;
}
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/address_directory.php';
require_once __DIR__ . '/bc_member_lookup.php';

// ============================================================
// ROUTING
// ============================================================
$action = $_GET['action'] ?? 'home';

// Login-Handling
if ($action === 'login') {
    handleLogin();
    exit;
}
if ($action === 'logout') {
    $logoutUser = $_SESSION['admin_user'] ?? 'unbekannt';

    // E-Mail: Logout
    $mailer = new SmtpMailer();
    $mailer->sendNotification('Admin-Logout', [
        'Benutzer'   => $logoutUser,
        'IP-Adresse' => $_SERVER['REMOTE_ADDR'] ?? 'unbekannt',
    ], $logoutUser);

    $_SESSION = [];
    session_destroy();
    header('Location: index.php?action=login');
    exit;
}

// Öffentlicher API-Endpunkt: An-/Abmeldungen loggen (API-Key geschützt)
if ($action === 'log_access') {
    handleLogAccess();
    exit;
}

// Magic-Link Auto-Login (Einmal-Token aus Zugangsdaten-Mail)
if ($action === 'autologin') {
    handleAutoLogin();
    exit;
}

// Smoke-Test-Ergebnisse speichern (API-Key geschützt, kein Login nötig)
if ($action === 'smoke_save') {
    handleSmokeSave();
    exit;
}

// Ab hier Login erforderlich
requireLogin();

// Mitglieder-Aktionen erfordern Modulzugang
$mitgliederActions = ['list','search','create','edit','delete','view','fix_member','check_duplicate','check_email','check_id','nl_reset','export','dashboard','login_activity_members','validate_address','apply_bc_address','send_token'];
if (in_array($action, $mitgliederActions) && !hasModule('mitglieder')) {
    setFlash('danger', 'Sie haben keinen Zugang zur Mitgliederverwaltung.');
    header('Location: index.php?action=home');
    exit;
}

switch ($action) {
    case 'home':
        handleHome();
        break;
    case 'list':
        handleList();
        break;
    case 'search':
        handleSearch();
        break;
    case 'create':
        handleCreate();
        break;
    case 'edit':
        handleEdit();
        break;
    case 'change_password':
        handleChangePassword();
        break;
    case 'delete':
        handleDelete();
        break;
    case 'view':
        handleView();
        break;
    case 'fix_member':
        handleFix();
        break;
    case 'check_duplicate':
        handleCheckDuplicate();
        break;
    case 'check_email':
        handleCheckEmail();
        break;
    case 'check_id':
        handleCheckId();
        break;
    case 'validate_address':
        handleValidateAddress();
        break;
    case 'validate_address_intern':
        http_response_code(410);
        header('Content-Type: application/json; charset=utf-8');
        echo addrJsonEncode(['ok'=>false,'error'=>'Die separate interne Adressprüfung wurde entfernt. Bitte Adresse prüfen verwenden.']);
        exit;
    case 'apply_bc_address':
        handleApplyBcAddress();
        break;
    case 'nl_reset':
        handleNlReset();
        break;
    case 'export':
        handleExport();
        break;
    case 'dashboard':
        handleDashboard();
        break;
    case 'login_activity_members':
        handleLoginActivityMembers();
        break;
    case 'send_token':
        handleSendToken();
        break;
    case 'mailer_entries':
        handleMailerEntries();
        break;
    case 'member_mail_logs':
        handleMemberMailLogs();
        break;
    case 'drupal_version':
        handleDrupalVersion();
        break;
    case 'smoke_run':
        handleSmokeRun();
        break;
    case 'smtp_ack':
        handleSmtpAck();
        break;
    case 'set_setting':
        handleSetSetting();
        break;
    default:
        handleList();
}

// ============================================================
// HANDLER-FUNKTIONEN
// ============================================================

// ---- Einstellungen (AJAX) ----------------------------------------
function handleSetSetting(): void {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { echo json_encode(['ok' => false]); exit; }
    $setting = $_POST['setting'] ?? '';
    $value   = (int)($_POST['value'] ?? 0) ? 1 : 0;
    if ($setting === 'show_all_attributes') {
        $_SESSION['show_all_attributes'] = $value;
        $adminId = $_SESSION['admin_id'] ?? null;
        if ($adminId) {
            try {
                getDb()->prepare("UPDATE backend_user SET show_all_attributes = :v WHERE id = :id")
                       ->execute([':v' => $value, ':id' => (int)$adminId]);
            } catch (\Throwable) {}
        }
    }
    echo json_encode(['ok' => true]);
    exit;
}

// ---- Smoke-Tests -----------------------------------------------

function handleSmokeSave(): void {
    header('Content-Type: application/json; charset=utf-8');

    $apiKey = env('API_KEY', '');
    if (!$apiKey || ($_SERVER['HTTP_X_API_KEY'] ?? '') !== $apiKey) {
        http_response_code(401);
        echo json_encode(['error' => 'unauthorized']);
        return;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'method not allowed']);
        return;
    }

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid json']);
        return;
    }

    try {
        $db = getDb();
        ensureSmokeTable($db);
        $id = insertSmokeRun($db, $data);
        echo json_encode(['ok' => true, 'id' => $id]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
}

function handleSmokeRun(): void {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiges CSRF-Token.');
        header('Location: index.php?action=dashboard');
        return;
    }

    // Browserloser Smoke-Check (PHP/cURL) — kein Chromium/Playwright nötig,
    // läuft damit auch auf Servern ohne Browser-Libs. Gleiches Ergebnisformat.
    require_once __DIR__ . '/smoke_web.php';
    $payload = smokeWebRun('manual');

    try {
        $db = getDb();
        ensureSmokeTable($db);
        insertSmokeRun($db, $payload);
    } catch (Throwable $e) {}

    // Ergebnis zusätzlich als Datei ablegen (Kompatibilität mit bisheriger Anzeige)
    $jsonFile = __DIR__ . '/test-results/smoke-latest.json';
    if (!is_dir(dirname($jsonFile))) @mkdir(dirname($jsonFile), 0775, true);
    @file_put_contents($jsonFile, json_encode($payload, JSON_UNESCAPED_UNICODE));

    $failed = (int)($payload['failed'] ?? 0);
    setFlash(
        $failed === 0 ? 'success' : 'warning',
        $failed === 0
            ? 'Smoke-Tests erfolgreich — alle Seiten erreichbar.'
            : "Smoke-Tests abgeschlossen — $failed von " . (int)($payload['total_tests'] ?? 0) . ' fehlgeschlagen.'
    );
    header('Location: index.php?action=dashboard');
}

function normalizeMailerSubject(?string $value): string {
    $text = (string)($value ?? '');
    if ($text === '') {
        return '';
    }

    // Ensure UTF-8 for output and JSON serialization.
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252,ISO-8859-1,UTF-8');
    }

    // Repair common mojibake patterns like "fÃ¼r" -> "für".
    if (str_contains($text, 'Ã') || str_contains($text, 'Â') || str_contains($text, 'â')) {
        $map = [
            'Ã„' => 'Ä',
            'Ã–' => 'Ö',
            'Ãœ' => 'Ü',
            'Ã¤' => 'ä',
            'Ã¶' => 'ö',
            'Ã¼' => 'ü',
            'ÃŸ' => 'ß',
            'â‚¬' => '€',
            'â€“' => '–',
            'â€”' => '—',
            'â€ž' => '„',
            'â€œ' => '“',
            'â€' => '”',
            'â€˜' => '‘',
            'â€™' => '’',
            'Â '  => ' ',
        ];
        $fixed = strtr($text, $map);
        if ($fixed !== '') {
            return $fixed;
        }
    }

    return $text;
}

function ensureSmokeTable(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS smoke_test_results (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        run_at       DATETIME        NOT NULL,
        triggered_by VARCHAR(50)     NOT NULL DEFAULT 'schedule',
        total_tests  TINYINT UNSIGNED NOT NULL DEFAULT 0,
        passed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
        failed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
        duration_ms  INT UNSIGNED    NOT NULL DEFAULT 0,
        results      LONGTEXT,
        INDEX idx_run_at (run_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function insertSmokeRun(PDO $db, array $data): int {
    $stmt = $db->prepare(
        "INSERT INTO smoke_test_results
         (run_at, triggered_by, total_tests, passed, failed, duration_ms, results)
         VALUES (:run_at, :by, :total, :passed, :failed, :ms, :results)"
    );
    $stmt->execute([
        ':run_at'  => date('Y-m-d H:i:s', strtotime($data['run_at'] ?? 'now')),
        ':by'      => substr($data['triggered_by'] ?? 'schedule', 0, 50),
        ':total'   => (int)($data['total_tests'] ?? 0),
        ':passed'  => (int)($data['passed'] ?? 0),
        ':failed'  => (int)($data['failed'] ?? 0),
        ':ms'      => (int)($data['duration_ms'] ?? 0),
        ':results' => json_encode($data['results'] ?? []),
    ]);
    return (int)$db->lastInsertId();
}

// ---- Ende Smoke-Tests ------------------------------------------

function handleLogin(): void {
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';
        $ip       = substr($_SERVER['REMOTE_ADDR']     ?? '', 0, 45);
        $ua       = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);

        // 1) .env-Admin hat immer Vorrang — kein DB-Zugriff nötig
        $adminUser = env('ADMIN_USER');
        $adminHash = env('ADMIN_PASS_HASH', '');

        if ($username === $adminUser && password_verify($password, $adminHash)) {
            try { clearLoginLockout(getDb(), $username); } catch (\Throwable $e) {}
            session_regenerate_id(true);
            $_SESSION['admin_logged_in']       = true;
            $_SESSION['admin_user']            = $username;
            $_SESSION['admin_role']            = 'admin';
            $_SESSION['admin_modules']         = ['mitglieder', 'sprechstunde', 'reporting'];
            $_SESSION['admin_id']              = null;
            $_SESSION['admin_no_delete']       = false;
            $_SESSION['show_all_attributes']   = 0;
            $_SESSION['show_development']     = 0;

            $mailer = new SmtpMailer();
            $mailer->sendNotification('Admin-Login erfolgreich', [
                'Benutzer'   => $username,
                'IP-Adresse' => $ip ?: 'unbekannt',
                'User-Agent' => $ua ?: 'unbekannt',
            ], $username);

            header('Location: index.php?action=home');
            exit;
        }

        // 2) Brute-force: Sperre prüfen (nur für DB-Nutzer)
        try {
            $bpDb = getDb();
            ensureLoginBruteProtection($bpDb);
            $lockout = getLoginLockout($bpDb, $username);
            if ($lockout && strtotime($lockout['locked_until']) > time()) {
                $until = date('d.m.Y H:i', strtotime($lockout['locked_until']));
                $error = (int)$lockout['level'] >= 2
                    ? "Ihr Konto ist wegen zu vieler Fehlversuche für 24 Stunden gesperrt. Zugang möglich ab {$until} Uhr."
                    : "Zu viele Fehlversuche. Bitte warten Sie bis {$until} Uhr.";
                renderLogin($error);
                return;
            }
        } catch (\Throwable $e) {
            // DB nicht erreichbar — Schutz überspringen
        }

        // 3) Datenbanknutzer (Tabelle muss noch nicht existieren)
        try {
            $db   = getDb();
            $stmt = $db->prepare("SELECT * FROM backend_user WHERE username = :u AND is_active = 1 LIMIT 1");
            $stmt->execute([':u' => $username]);
            $dbUser = $stmt->fetch();

            if ($dbUser && password_verify($password, $dbUser['password'])) {
                try { clearLoginLockout($db, $username); } catch (\Throwable $e) {}
                session_regenerate_id(true);
                $modules = json_decode($dbUser['modules'] ?? '[]', true) ?: [];
                $_SESSION['admin_logged_in']     = true;
                $_SESSION['admin_user']          = $username;
                $_SESSION['admin_role']          = $dbUser['role'];
                $_SESSION['admin_modules']       = $modules;
                $_SESSION['admin_id']            = $dbUser['id'];
                $_SESSION['admin_email']         = $dbUser['email'];
                $_SESSION['admin_no_delete']     = !empty($dbUser['no_delete']);
                $_SESSION['show_all_attributes'] = (int)($dbUser['show_all_attributes'] ?? 0);
                $_SESSION['show_development']    = (int)($dbUser['show_development'] ?? 0);

                $db->prepare("UPDATE backend_user SET last_login = NOW() WHERE id = :id")
                   ->execute([':id' => $dbUser['id']]);

                $mailer = new SmtpMailer();
                $mailer->sendNotification('Login erfolgreich', [
                    'Benutzer'   => $username,
                    'IP-Adresse' => $ip ?: 'unbekannt',
                    'User-Agent' => $ua ?: 'unbekannt',
                ], $username);

                $target = ($dbUser['role'] ?? '') === 'besteller'
                    ? 'manuelle_bestellung.php'
                    : 'index.php?action=home';
                header('Location: ' . $target);
                exit;
            }
        } catch (\Throwable $e) {
            // DB nicht erreichbar oder backend_user-Tabelle fehlt — kein Fehler
        }

        // 4) Fehlgeschlagen — Versuch aufzeichnen, ggf. Sperre setzen
        try { recordFailedLogin(getDb(), $username, $ip, $ua); } catch (\Throwable $e) {}

        $mailer = new SmtpMailer();
        $mailer->sendNotification('Fehlgeschlagener Login-Versuch', [
            'Benutzername (versucht)' => $username,
            'IP-Adresse'             => $ip ?: 'unbekannt',
            'User-Agent'             => $ua ?: 'unbekannt',
        ], 'System');

        $error = 'Ungültige Zugangsdaten.';
    }
    renderLogin($error);
}

function handleHome(): void {
    renderHome();
}

function handleLoginActivityMembers(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $periods = ['hour' => '1 HOUR', 'day' => '1 DAY', 'week' => '1 WEEK', 'month' => '1 MONTH'];
    $period = (string)($_GET['period'] ?? '');
    if (!isset($periods[$period])) {
        http_response_code(400);
        echo json_encode(['error' => 'Ungültiger Zeitraum.'], JSON_UNESCAPED_UNICODE);
        return;
    }

    try {
        $stmt = getDb()->query("SELECT u.uid, u.id, u.firstname, u.lastname, u.email,
                SUM(CASE WHEN a.action LIKE '(Login)%erfolgreich' THEN 1 ELSE 0 END) AS logins,
                SUM(CASE WHEN a.action = '(Logout) erfolgreich' THEN 1 ELSE 0 END) AS logouts,
                MAX(a.ts) AS last_activity
            FROM useraction a
            INNER JOIN user u ON LOWER(TRIM(u.email)) = LOWER(SUBSTRING_INDEX(TRIM(a.email), '___', 1))
            WHERE a.ts >= NOW() - INTERVAL {$periods[$period]}
              AND (a.action LIKE '(Login)%erfolgreich' OR a.action = '(Logout) erfolgreich')
            GROUP BY u.uid, u.id, u.firstname, u.lastname, u.email
            ORDER BY last_activity DESC, u.lastname, u.firstname
            LIMIT 300");
        echo json_encode(['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        http_response_code(500);
        echo json_encode(['error' => 'Mitgliederliste konnte nicht geladen werden.'], JSON_UNESCAPED_UNICODE);
    }
}

function handleDashboard(): void {
    $db = getDb();

    $totalUsers   = $db->query("SELECT COUNT(*) FROM user")->fetchColumn();
    $activeUsers  = $db->query("SELECT COUNT(*) FROM user WHERE LOWER(status) = 'ok'")->fetchColumn();
    $newsletter  = $db->query("SELECT COUNT(*) FROM user WHERE newsletter IS NOT NULL AND newsletter != '' AND newsletter != '0'")->fetchColumn();
    $statusStats = $db->query("SELECT status, COUNT(*) as cnt FROM user GROUP BY status ORDER BY cnt DESC LIMIT 10")->fetchAll();
    $sourceStats = $db->query("SELECT source, COUNT(*) as cnt FROM user WHERE source IS NOT NULL AND source != '' GROUP BY source ORDER BY cnt DESC LIMIT 10")->fetchAll();
    $recentUsers = $db->query("SELECT uid, id, firstname, lastname, email, timestamp FROM user ORDER BY timestamp DESC LIMIT 10")->fetchAll();

    $loginActivity = [
        'hour' => ['label' => 'Letzte Stunde', 'logins' => 0, 'logouts' => 0],
        'day' => ['label' => 'Letzter Tag', 'logins' => 0, 'logouts' => 0],
        'week' => ['label' => 'Letzte Woche', 'logins' => 0, 'logouts' => 0],
        'month' => ['label' => 'Letzter Monat', 'logins' => 0, 'logouts' => 0],
    ];
    try {
        $activity = $db->query("SELECT
            SUM(CASE WHEN action LIKE '(Login)%erfolgreich' AND ts >= NOW() - INTERVAL 1 HOUR THEN 1 ELSE 0 END) AS logins_hour,
            SUM(CASE WHEN action = '(Logout) erfolgreich' AND ts >= NOW() - INTERVAL 1 HOUR THEN 1 ELSE 0 END) AS logouts_hour,
            SUM(CASE WHEN action LIKE '(Login)%erfolgreich' AND ts >= NOW() - INTERVAL 1 DAY THEN 1 ELSE 0 END) AS logins_day,
            SUM(CASE WHEN action = '(Logout) erfolgreich' AND ts >= NOW() - INTERVAL 1 DAY THEN 1 ELSE 0 END) AS logouts_day,
            SUM(CASE WHEN action LIKE '(Login)%erfolgreich' AND ts >= NOW() - INTERVAL 1 WEEK THEN 1 ELSE 0 END) AS logins_week,
            SUM(CASE WHEN action = '(Logout) erfolgreich' AND ts >= NOW() - INTERVAL 1 WEEK THEN 1 ELSE 0 END) AS logouts_week,
            SUM(CASE WHEN action LIKE '(Login)%erfolgreich' AND ts >= NOW() - INTERVAL 1 MONTH THEN 1 ELSE 0 END) AS logins_month,
            SUM(CASE WHEN action = '(Logout) erfolgreich' AND ts >= NOW() - INTERVAL 1 MONTH THEN 1 ELSE 0 END) AS logouts_month
            FROM useraction")->fetch(PDO::FETCH_ASSOC) ?: [];

        foreach (['hour', 'day', 'week', 'month'] as $period) {
            $loginActivity[$period]['logins'] = (int)($activity['logins_' . $period] ?? 0);
            $loginActivity[$period]['logouts'] = (int)($activity['logouts_' . $period] ?? 0);
        }
    } catch (Throwable) {}

    try {
        $recentCancels = $db->query("
            SELECT n.firstname, n.lastname, n.email, n.timestamp,
                   u.id AS user_id, u.firstname AS user_firstname, u.lastname AS user_lastname
            FROM newsletter n
            LEFT JOIN user u ON u.email = n.email
            WHERE n.remove = 'cancel'
            ORDER BY n.timestamp DESC
            LIMIT 10
        ")->fetchAll();
    } catch (Throwable $e) {
        $recentCancels = [];
    }

    $recentMails  = [];
    $maxMailerId  = 0;
    $mailerToday  = 0;
    try {
        $recentMails = $db->query(
            "SELECT id, timestamp, address, subject FROM mailer ORDER BY id DESC LIMIT 8"
        )->fetchAll();
        $maxMailerId = !empty($recentMails) ? (int)$recentMails[0]['id'] : 0;
        $mailerToday = (int)$db->query(
            "SELECT COUNT(*) FROM mailer WHERE timestamp >= CURDATE() AND timestamp < CURDATE() + INTERVAL 1 DAY"
        )->fetchColumn();
    } catch (Throwable $e) {}

    $smokeRuns = [];
    try {
        ensureSmokeTable($db);
        $smokeRuns = $db->query(
            "SELECT id, run_at, triggered_by, total_tests, passed, failed, duration_ms, results
             FROM smoke_test_results ORDER BY run_at DESC LIMIT 10"
        )->fetchAll();
    } catch (Throwable $e) {}

    $smtpErrors = [];
    try {
        ensureSmtpAck($db);
        $smtpErrors = $db->query(
            "SELECT id, timestamp, address, subject, smtp_response FROM mailer
             WHERE smtp_response IS NOT NULL AND smtp_response != ''
               AND (smtp_response NOT LIKE '%250%' OR smtp_response LIKE '%FEHLER%')
               AND smtp_ack = 0
             ORDER BY id DESC LIMIT 50"
        )->fetchAll();
    } catch (Throwable $e) {}

    $latestTicket = null;
    if (hasModule('tickets')) {
        try {
            $latestTicket = $db->query("
                SELECT id, subject, from_name, from_email, status, member_name, received_at
                FROM ticket ORDER BY received_at DESC LIMIT 1
            ")->fetch() ?: null;
        } catch (Throwable $e) {}
    }

    renderDashboard(compact('totalUsers', 'activeUsers', 'newsletter', 'statusStats', 'sourceStats', 'recentUsers', 'recentCancels', 'recentMails', 'maxMailerId', 'mailerToday', 'smokeRuns', 'smtpErrors', 'latestTicket', 'loginActivity'));
}

function handleList(): void {
    $db = getDb();

    // ── Mitglieder ────────────────────────────────────────────────────────────
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 25;
    $offset  = ($page - 1) * $perPage;
    $sort    = $_GET['sort'] ?? 'timestamp';
    $dir     = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

    $allowedSort = ['uid', 'id', 'firstname', 'lastname', 'email', 'city', 'status', 'source', 'timestamp'];
    if (!in_array($sort, $allowedSort)) $sort = 'timestamp';

    // Mitglieder-Filter:
    //   1. Bestätigte Mitglieder mit Mitglieds-ID (KIS)
    //   2. Neue User (< 21 Tage) mit Mitglieds-Registrierung in frbobject
    //   3. User deren E-Mail in frbobject mit Mitgliedsmerkmal vorkommt
    $memberWhere = "
        (u.id IS NOT NULL AND u.id != '' AND u.id != '0')
        OR (
            u.timestamp >= DATE_SUB(NOW(), INTERVAL 21 DAY)
            AND EXISTS (
                SELECT 1 FROM frbobject f
                WHERE f.email COLLATE utf8mb4_unicode_ci = u.email COLLATE utf8mb4_unicode_ci
                AND f.source_name = 'mitgliedsregistrierung'
            )
        )
        OR EXISTS (
            SELECT 1 FROM frbobject f
            WHERE f.email COLLATE utf8mb4_unicode_ci = u.email COLLATE utf8mb4_unicode_ci
            AND f.mitglied != ''
        )
    ";

    // Nur Mitglieder: per BC-Status-Abgleich als „kein Mitglied" markierte ausblenden.
    $memberWhere = "($memberWhere) AND (u.status IS NULL OR LOWER(TRIM(u.status)) <> 'kein mitglied')";

    $total = (int)$db->query("SELECT COUNT(*) FROM user u WHERE $memberWhere")->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));

    $stmt = $db->prepare(
        "SELECT uid, id, firstname, lastname, email, city, status, source, timestamp
         FROM user u WHERE $memberWhere
         ORDER BY $sort $dir LIMIT :limit OFFSET :offset"
    );
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $users = $stmt->fetchAll();

    // Login-Fehlerversuche je Mitglieds-E-Mail
    $laMap = [];
    if (!empty($users)) {
        $laEmails = array_column($users, 'email');
        $laPh = implode(',', array_fill(0, count($laEmails), '?'));
        try {
            $laStmt = $db->prepare(
                "SELECT username, COUNT(*) AS cnt, MAX(attempted_at) AS last_at
                 FROM login_attempts WHERE username IN ($laPh) GROUP BY username"
            );
            $laStmt->execute($laEmails);
            foreach ($laStmt->fetchAll() as $la) {
                $laMap[$la['username']] = $la;
            }
        } catch (Throwable $e) {}
    }

    // ── Spender (aus frbobject, dedupliziert nach E-Mail) ─────────────────────
    $spenderPage    = max(1, (int)($_GET['spender_page'] ?? 1));
    $spenderPerPage = 25;
    $spenderOffset  = ($spenderPage - 1) * $spenderPerPage;

    $spenderTotal = (int)$db->query(
        "SELECT COUNT(DISTINCT email) FROM frbobject
         WHERE source_name != 'mitgliedsregistrierung'"
    )->fetchColumn();
    $spenderTotalPages = max(1, (int)ceil($spenderTotal / $spenderPerPage));

    // Schritt 1: Reine Aggregation ohne korrelierte Subquery (nutzt idx_frb_source_ts)
    $spenderStmt = $db->prepare(
        "SELECT
            MAX(f_outer.id)          AS id,
            f_outer.email,
            MAX(f_outer.first_name)  AS first_name,
            MAX(f_outer.last_name)   AS last_name,
            MAX(f_outer.source_name) AS source_name,
            SUM(f_outer.amount)      AS total_amount,
            MAX(f_outer.timestamp)   AS last_date,
            COUNT(*)                 AS tx_count
         FROM frbobject f_outer
         WHERE f_outer.source_name != 'mitgliedsregistrierung'
         GROUP BY f_outer.email
         ORDER BY last_date DESC
         LIMIT :limit OFFSET :offset"
    );
    $spenderStmt->bindValue(':limit', $spenderPerPage, PDO::PARAM_INT);
    $spenderStmt->bindValue(':offset', $spenderOffset, PDO::PARAM_INT);
    $spenderStmt->execute();
    $spender = $spenderStmt->fetchAll();

    // Schritt 2: Member-Check nur für die gerade geladenen 25 E-Mails
    if (!empty($spender)) {
        $emails       = array_column($spender, 'email');
        $placeholders = implode(',', array_fill(0, count($emails), '?'));
        $memberStmt   = $db->prepare("
            SELECT DISTINCT um.email COLLATE utf8mb4_unicode_ci
            FROM user um
            WHERE um.email COLLATE utf8mb4_unicode_ci IN ($placeholders)
              AND (
                  (um.id IS NOT NULL AND um.id != '' AND um.id != '0')
                  OR (
                      um.timestamp >= DATE_SUB(NOW(), INTERVAL 21 DAY)
                      AND EXISTS (
                          SELECT 1 FROM frbobject fm
                          WHERE fm.email COLLATE utf8mb4_unicode_ci = um.email COLLATE utf8mb4_unicode_ci
                            AND fm.source_name = 'mitgliedsregistrierung'
                      )
                  )
                  OR EXISTS (
                      SELECT 1 FROM frbobject fm2
                      WHERE fm2.email COLLATE utf8mb4_unicode_ci = um.email COLLATE utf8mb4_unicode_ci
                        AND fm2.mitglied != ''
                  )
              )
        ");
        $memberStmt->execute($emails);
        $memberEmails = array_flip($memberStmt->fetchAll(PDO::FETCH_COLUMN));
        foreach ($spender as &$s) {
            $s['is_member'] = isset($memberEmails[$s['email']]) ? 1 : 0;
        }
        unset($s);
    }

    renderList($users, $page, $totalPages, $total, $sort, $dir, $spender, $spenderPage, $spenderTotalPages, $spenderTotal, $laMap);
}

function handleSearch(): void {
    $db = getDb();
    $q       = trim($_GET['q'] ?? '');
    $field   = $_GET['field'] ?? 'all';
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 25;
    $offset  = ($page - 1) * $perPage;

    if ($q === '') {
        header('Location: index.php?action=list');
        exit;
    }

    $allowedFields = ['all', 'id', 'email', 'firstname', 'lastname', 'city', 'zipcode', 'username', 'userid', 'source', 'status'];
    if (!in_array($field, $allowedFields)) $field = 'all';

    $searchTerm = "%$q%";

    if ($field === 'all') {
        $where = "(firstname LIKE :q1 OR lastname LIKE :q2 OR email LIKE :q3 OR city LIKE :q4 OR username LIKE :q5 OR userid LIKE :q6 OR CAST(id AS CHAR) LIKE :q7 OR zipcode LIKE :q8 OR source LIKE :q9)";
        $params = [];
        for ($i = 1; $i <= 9; $i++) {
            $params[":q$i"] = $searchTerm;
        }
    } elseif ($field === 'id') {
        $where = "CAST(id AS CHAR) LIKE :q1";
        $params = [':q1' => $searchTerm];
    } else {
        $where = "$field LIKE :q1";
        $params = [':q1' => $searchTerm];
    }

    // Nur Mitglieder: per BC-Status-Abgleich als „kein Mitglied" markierte ausblenden.
    $where = "($where) AND (status IS NULL OR LOWER(TRIM(status)) <> 'kein mitglied')";

    // Gesamt zählen
    $countStmt = $db->prepare("SELECT COUNT(*) FROM user WHERE $where");
    $countStmt->execute($params);
    $total = $countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));

    // Ergebnisse holen
    $sql = "SELECT uid, id, firstname, lastname, email, city, status, source, timestamp FROM user WHERE $where ORDER BY timestamp DESC LIMIT $perPage OFFSET $offset";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll();

    // KIS-Suche und implizite Synchronisation
    $kisRows         = [];
    $kisSyncCount    = 0;
    $kisOrphanEmails = []; // KIS-Emails ohne User-Datensatz (DB-weit geprüft)
    if (hasModule('kis')) {
        $kisRows = kisSearchRows($q);

        if (!empty($kisRows)) {
            // Automatische ID-Synchronisation für gefundene User
            if (!empty($users)) {
                $kisEmailMap = [];
                foreach ($kisRows as $kr) {
                    if (!empty($kr['E-Mail'])) {
                        $kisEmailMap[strtolower($kr['E-Mail'])] = $kr;
                    }
                }
                foreach ($users as &$u) {
                    $uEmail = strtolower($u['email'] ?? '');
                    if (!isset($kisEmailMap[$uEmail])) continue;
                    $kisNo  = trim((string)($kisEmailMap[$uEmail]['No_'] ?? ''));
                    $userId = trim((string)($u['id'] ?? ''));
                    if ($kisNo !== '' && $kisNo !== $userId) {
                        try {
                            $db->prepare("UPDATE user SET id = :id WHERE uid = :uid")
                               ->execute([':id' => $kisNo, ':uid' => $u['uid']]);
                            $u['id'] = $kisNo;
                            $kisSyncCount++;
                        } catch (Throwable) {}
                    }
                }
                unset($u);
            }

            // Orphan-Check: welche KIS-Emails haben keinen User-Datensatz?
            $kisEmailsRaw = array_filter(array_map(
                fn($kr) => strtolower(trim($kr['E-Mail'] ?? '')), $kisRows
            ));
            if (!empty($kisEmailsRaw)) {
                $ph   = implode(',', array_fill(0, count($kisEmailsRaw), '?'));
                $stmt = $db->prepare("SELECT LOWER(email) FROM user WHERE LOWER(email) IN ($ph)");
                $stmt->execute(array_values($kisEmailsRaw));
                $foundEmails = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
                foreach ($kisEmailsRaw as $kEmail) {
                    if ($kEmail !== '' && !isset($foundEmails[$kEmail])) {
                        $kisOrphanEmails[$kEmail] = true;
                    }
                }
            }
        }
    }

    // Newsletter-Suche (email, firstname, lastname)
    $nlRows = [];
    $nlSearchFields = ['all', 'email', 'firstname', 'lastname'];
    if (in_array($field, $nlSearchFields)) {
        try {
            if ($field === 'all') {
                $nlStmt = $db->prepare(
                    "SELECT n.id, n.email, n.firstname, n.lastname, n.timestamp, n.remove,
                            u.uid AS user_uid, u.id AS user_id
                     FROM newsletter n
                     LEFT JOIN user u ON LOWER(TRIM(u.email)) = LOWER(TRIM(n.email))
                     WHERE (n.email LIKE :q1 OR n.firstname LIKE :q2 OR n.lastname LIKE :q3)
                     ORDER BY n.timestamp DESC LIMIT 100"
                );
                $nlStmt->execute([':q1' => $searchTerm, ':q2' => $searchTerm, ':q3' => $searchTerm]);
            } else {
                $nlCol  = in_array($field, ['firstname', 'lastname']) ? $field : 'email';
                $nlStmt = $db->prepare(
                    "SELECT n.id, n.email, n.firstname, n.lastname, n.timestamp, n.remove,
                            u.uid AS user_uid, u.id AS user_id
                     FROM newsletter n
                     LEFT JOIN user u ON LOWER(TRIM(u.email)) = LOWER(TRIM(n.email))
                     WHERE n.{$nlCol} LIKE :q1
                     ORDER BY n.timestamp DESC LIMIT 100"
                );
                $nlStmt->execute([':q1' => $searchTerm]);
            }
            $nlRows = $nlStmt->fetchAll();
        } catch (Throwable) {
            $nlRows = [];
        }
    }

    // BC starts in a separate request after local results have rendered.
    $bcLookup = null;

    renderSearch($users, $q, $field, $page, $totalPages, $total, $kisRows, $kisSyncCount, $kisOrphanEmails, $nlRows, $bcLookup);
}

/**
 * Vergleicht einen BC-Contact mit dem lokalen user-Datensatz und meldet, welche
 * Felder in BC abweichen. Nutzt dieselbe Feld-Zuordnung wie der Massen-Abgleich.
 * @return array{local:bool,uid:?int,fields:array,bc_modified:?string}
 */
function bcSearchFreshness(PDO $db, array $contact): array {
    $out = ['local' => false, 'uid' => null, 'fields' => [], 'bc_modified' => null];
    $mod = trim((string)($contact['systemModifiedAt'] ?? $contact['lastDateModified'] ?? ''));
    if ($mod !== '' && ($t = strtotime($mod))) $out['bc_modified'] = date('d.m.Y H:i', $t);

    $m     = bcMapContactToUser($contact);
    $email = $m['email'];
    $no    = $m['id'];

    $existing = false;
    if (!empty($email)) {
        $s = $db->prepare("SELECT * FROM user WHERE email = :e LIMIT 1");
        $s->execute([':e' => $email]);
        $existing = $s->fetch();
    }
    if ($existing === false && $no !== null && $no !== '') {
        $s = $db->prepare("SELECT * FROM user WHERE id = :id LIMIT 1");
        $s->execute([':id' => $no]);
        $existing = $s->fetch();
    }
    if ($existing === false) return $out;   // nur in BC vorhanden

    $out['local'] = true;
    $out['uid']   = (int)$existing['uid'];
    foreach (['id', 'salutation', 'firstname', 'lastname', 'name', 'email', 'street', 'zipcode', 'city', 'country'] as $col) {
        $new = $m[$col] ?? null;
        if ($new === null || $new === '') continue;
        if ((string)$new !== (string)($existing[$col] ?? '')) $out['fields'][] = $col;
    }
    return $out;
}

function handleCreate(): void {
    $db = getDb();
    $errors = [];
    $data = [];
    $createAndAllow = ($_POST['create_and_allow'] ?? '') === '1';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrf()) {
            $errors[] = 'Ungültiges CSRF-Token. Bitte versuchen Sie es erneut.';
        } else {
            $data = getPostData($errors);
            $errors = array_merge($errors, memberDataErrors($data));
            if ($errors) {
                renderCreate($data, $errors);
                return;
            }

            if ($createAndAllow && !filter_var($data['email'] ?? '', FILTER_VALIDATE_EMAIL)) $errors[] = 'Für die Freischaltung ist eine gültige E-Mail-Adresse erforderlich.';
            if ($createAndAllow) {
                require_once __DIR__.'/lib/adapter_activation.php';
                $data['password'] = adapterActivationPassword();
            }

            // Auto-Fill beim Anlegen
            if (empty($data['userid']))  $data['userid']  = $data['email'] ?? '';
            if (empty($data['username'])) $data['username'] = $data['email'] ?? '';
            $email = $data['email'] ?? '';
            $data['access_token']  = memberTokenUuidV4();
            $data['onetimetoken']  = memberTokenUuidV4();
            $data['status']        = 'ok';
            $data['source']        = 'Manually created';
            $data['timestamp']     = date('Y-m-d H:i:s');
            $data['name']          = trim(($data['firstname'] ?? '') . ' ' . ($data['lastname'] ?? ''));

            // Pflichtfelder prüfen
            if (empty($data['email'])) {
                $errors[] = 'E-Mail-Adresse ist ein Pflichtfeld.';
            }

            // E-Mail-Duplikat prüfen
            if (!empty($data['email'])) {
                $stmt = $db->prepare("SELECT uid, firstname, lastname, email FROM user WHERE email = :email LIMIT 1");
                $stmt->execute([':email' => $data['email']]);
                if ($existing = $stmt->fetch()) {
                    $errors[] = "Die E-Mail-Adresse \"{$data['email']}\" ist bereits vergeben (UID: {$existing['uid']}, Name: {$existing['firstname']} {$existing['lastname']}).";
                }
            }

            // ID-Duplikat prüfen
            if (!empty($data['id'])) {
                $stmt = $db->prepare("SELECT uid, firstname, lastname FROM user WHERE id = :id LIMIT 1");
                $stmt->execute([':id' => (int)$data['id']]);
                if ($existing = $stmt->fetch()) {
                    $errors[] = "Die ID \"{$data['id']}\" ist bereits vergeben (UID: {$existing['uid']}, Name: {$existing['firstname']} {$existing['lastname']}).";
                }
            }

            // Duplikat-Warnung: Name + Anschrift prüfen (nur Warnung, kein Fehler)
            $duplicateWarning = null;
            if (!empty($data['firstname']) && !empty($data['lastname'])) {
                $checkSql = "SELECT uid, id, firstname, lastname, street, streetno, zipcode, city, email FROM user WHERE firstname = :fn AND lastname = :ln";
                $checkParams = [':fn' => $data['firstname'], ':ln' => $data['lastname']];

                $conditions = [];
                if (!empty($data['street'])) {
                    $conditions[] = "street = :st";
                    $checkParams[':st'] = $data['street'];
                }
                if (!empty($data['zipcode'])) {
                    $conditions[] = "zipcode = :zc";
                    $checkParams[':zc'] = $data['zipcode'];
                }
                if (!empty($data['city'])) {
                    $conditions[] = "city = :ct";
                    $checkParams[':ct'] = $data['city'];
                }

                if (!empty($conditions)) {
                    $checkSql .= " AND (" . implode(" AND ", $conditions) . ")";
                }
                $checkSql .= " LIMIT 5";

                $stmt = $db->prepare($checkSql);
                $stmt->execute($checkParams);
                $duplicates = $stmt->fetchAll();

                if (!empty($duplicates) && empty($_POST['confirm_duplicate'])) {
                    $duplicateWarning = $duplicates;
                }
            }

            // Speichern wenn keine Fehler und kein Duplikat-Hinweis (oder bestätigt)
            if (empty($errors) && $duplicateWarning === null) {
                try {
                $db->beginTransaction();
                // Erste freie UID (kleinste Lücke in der Sequenz) ermitteln
                $gapStmt = $db->query(
                    "SELECT MIN(uid) AS first_free FROM (SELECT 1 AS uid UNION SELECT uid + 1 FROM user) AS candidates WHERE uid NOT IN (SELECT uid FROM user)"
                );
                $data['uid'] = (int)($gapStmt->fetchColumn() ?? 1);

                $fields = array_keys($data);
                $placeholders = array_map(fn($f) => ":$f", $fields);
                $sql = "INSERT INTO user (" . implode(',', $fields) . ") VALUES (" . implode(',', $placeholders) . ")";
                $stmt = $db->prepare($sql);
                foreach ($data as $key => $value) {
                    $stmt->bindValue(":$key", $value === '' ? null : $value);
                }
                $stmt->execute();
                $newUid = $data['uid'];
                if ($createAndAllow) {
                    $activationPassword=adapterActivationPrepare($db,$data['email'],'Bei manueller Anlage freigeschaltet',(string)($_SESSION['admin_user']??'admin'));
                }
                $db->commit();
                } catch (Throwable $error) {
                    if ($db->inTransaction()) $db->rollBack();
                    error_log('Manual creation failed: '.get_class($error));
                    $errors[] = 'Anlage konnte nicht abgeschlossen werden. Bitte Datenbank und Freischaltungstabelle prüfen.';
                    renderCreate($data, $errors);
                    return;
                }

                logUserHistory($db, $data['email'] ?? null, 'create', [
                    'uid'  => (int)$newUid,
                    'id'   => $data['id'] ?? null,
                    'by'   => $_SESSION['admin_user'] ?? 'admin',
                    'name' => trim(($data['firstname'] ?? '') . ' ' . ($data['lastname'] ?? '')),
                ]);

                // E-Mail-Benachrichtigung
                $mailer = new SmtpMailer();
                $mailer->sendNotification('Neuer Benutzer angelegt', [
                    'UID'       => $newUid,
                    'ID'        => $data['id'] ?? '-',
                    'Name'      => ($data['firstname'] ?? '') . ' ' . ($data['lastname'] ?? ''),
                    'E-Mail'    => $data['email'] ?? '-',
                    'Stadt'     => $data['city'] ?? '-',
                    'Status'    => $data['status'] ?? '-',
                ], $_SESSION['admin_user'] ?? 'admin');

                $activationMailFailure = '';
                $activationMailSent = !$createAndAllow || adapterActivationSend($data['email'], $activationPassword, null, $activationMailFailure);
                unset($activationPassword);
                setFlash($activationMailSent ? 'success' : 'warning', $createAndAllow
                    ? ($activationMailSent ? "Kontakt angelegt und freigeschaltet; neues Passwort per E-Mail versendet (UID: $newUid)."
                        : "Kontakt angelegt und freigeschaltet (UID: $newUid), aber Passwort-E-Mail konnte nicht versendet werden. {$activationMailFailure} Nicht erneut freischalten, bevor die Ursache geprüft wurde.")
                    : "Mitglied erfolgreich angelegt (UID: $newUid).");
                header("Location: " . memberUrl('view', $data));
                exit;
            }

            // Duplikat-Warnung anzeigen
            if ($duplicateWarning !== null) {
                renderCreate($data, $errors, $duplicateWarning);
                return;
            }
        }
    }

    renderCreate($data, $errors);
}

function handleEdit(): void {
    $db   = getDb();
    $user = null;

    $lookupId    = trim($_GET['id']    ?? '');
    $lookupEmail = trim($_GET['email'] ?? '');
    $lookupUid   = (int)($_GET['uid']  ?? 0);

    if ($lookupUid > 0 && $lookupId !== '' && $lookupEmail !== '') {
        $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid AND id = :id AND email = :email LIMIT 1");
        $stmt->execute([':uid' => $lookupUid, ':id' => $lookupId, ':email' => $lookupEmail]);
        $user = $stmt->fetch();
    }
    if (!$user && $lookupUid > 0 && $lookupId !== '') {
        $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid AND id = :id LIMIT 1");
        $stmt->execute([':uid' => $lookupUid, ':id' => $lookupId]);
        $user = $stmt->fetch();
    }
    if (!$user && $lookupId !== '' && $lookupEmail !== '') {
        $stmt = $db->prepare("SELECT * FROM user WHERE id = :id AND email = :email LIMIT 1");
        $stmt->execute([':id' => $lookupId, ':email' => $lookupEmail]);
        $user = $stmt->fetch();
    }
    if (!$user && $lookupUid > 0) {
        $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid LIMIT 1");
        $stmt->execute([':uid' => $lookupUid]);
        $user = $stmt->fetch();
    }

    if (!$user) {
        setFlash('danger', 'Mitglied nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }
    $uid = (int)$user['uid'];

    // ── Auto-Korrektur beim Laden ──────────────────────────
    $autoFixes = [];

    // Bereits vergebene Tokens erhalten; nur fehlende Werte ergänzen.
    if (empty($user['access_token']) || empty($user['onetimetoken'])) {
        $user = memberFillMissingTokens($user);
        $db->prepare('UPDATE user SET access_token = :access_token, onetimetoken = :onetimetoken WHERE uid = :uid')
           ->execute([':access_token' => $user['access_token'], ':onetimetoken' => $user['onetimetoken'], ':uid' => $uid]);
        $autoFixes[] = 'Fehlende Tokens als UUIDv4 ergänzt';
    }

    // uid > 0: wenn 0, dann max(uid) + 1 setzen
    if ((int)$user['uid'] === 0) {
        $maxUid = (int)$db->query("SELECT MAX(uid) FROM user")->fetchColumn();
        $newUid = $maxUid + 1;
        $db->prepare("UPDATE user SET uid = :newuid WHERE uid = 0 AND id = :id LIMIT 1")
           ->execute([':newuid' => $newUid, ':id' => $user['id']]);
        $user['uid'] = $newUid;
        $uid = $newUid;
        $autoFixes[] = "uid war 0 → auf $newUid gesetzt";
    }

    // Benachrichtigung über Auto-Korrekturen
    if (!empty($autoFixes)) {
        $mailer = new SmtpMailer();
        $mailer->sendNotification("Auto-Korrektur beim Bearbeiten (UID: $uid)", [
            'UID'         => $uid,
            'Name'        => ($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''),
            'Korrekturen' => implode('; ', $autoFixes),
        ], $_SESSION['admin_user'] ?? 'admin');

        setFlash('info', 'Automatische Korrekturen durchgeführt: ' . implode(', ', $autoFixes));
    }
    // ── Ende Auto-Korrektur ────────────────────────────────

    $errors = [];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrf()) {
            $errors[] = 'Ungültiges CSRF-Token.';
        } else {
            $data = getPostData($errors);
            $errors = array_merge($errors, memberDataErrors($data));
            if ($errors) {
                renderEdit(array_merge($user, $data), $errors);
                return;
            }
            $changes = [];

            // E-Mail-Duplikat prüfen (wenn geändert)
            if (!empty($data['email']) && $data['email'] !== $user['email']) {
                $stmt = $db->prepare("SELECT uid FROM user WHERE email = :email AND uid != :uid LIMIT 1");
                $stmt->execute([':email' => $data['email'], ':uid' => $uid]);
                if ($stmt->fetch()) {
                    $errors[] = "Die E-Mail-Adresse \"{$data['email']}\" ist bereits einem anderen Mitglied zugeordnet.";
                }
            }

            // ID-Duplikat prüfen (wenn geändert)
            if (!empty($data['id']) && (int)$data['id'] !== (int)$user['id']) {
                $stmt = $db->prepare("SELECT uid FROM user WHERE id = :id AND uid != :uid LIMIT 1");
                $stmt->execute([':id' => (int)$data['id'], ':uid' => $uid]);
                if ($stmt->fetch()) {
                    $errors[] = "Die ID \"{$data['id']}\" ist bereits vergeben.";
                }
            }

            if (empty($errors)) {
                // Änderungen ermitteln
                foreach ($data as $key => $value) {
                    if (array_key_exists($key, $user) && (string)($user[$key] ?? '') !== (string)$value) {
                        $changes[$key] = ['alt' => $user[$key], 'neu' => $value];
                    }
                }

                // UPDATE ausführen
                $sets = [];
                $params = [':uid' => $uid];
                foreach ($data as $key => $value) {
                    $sets[] = "$key = :$key";
                    $params[":$key"] = $value === '' ? null : $value;
                }
                $sql = "UPDATE user SET " . implode(', ', $sets) . " WHERE uid = :uid";
                $stmt = $db->prepare($sql);
                $stmt->execute($params);

                // E-Mail-Benachrichtigung
                if (!empty($changes)) {
                    logUserHistory($db, $data['email'] ?? $user['email'] ?? null, 'edit', [
                        'uid'     => $uid,
                        'by'      => $_SESSION['admin_user'] ?? 'admin',
                        'changes' => array_map(static fn($c) => ['alt' => (string)($c['alt'] ?? ''), 'neu' => (string)($c['neu'] ?? '')], $changes),
                    ]);
                    $mailer = new SmtpMailer();
                    $details = [
                        'UID'  => $uid,
                        'Name' => ($data['firstname'] ?? '') . ' ' . ($data['lastname'] ?? ''),
                    ];
                    foreach ($changes as $field => $vals) {
                        $details["$field (alt)"] = $vals['alt'] ?? '(leer)';
                        $details["$field (neu)"] = $vals['neu'] ?? '(leer)';
                    }
                    $mailer->sendNotification("Benutzer bearbeitet (UID: $uid)", $details, $_SESSION['admin_user'] ?? 'admin');

                    // Wallet-Push bei Änderung pass-relevanter Felder
                    $walletFields = ['firstname', 'lastname', 'id', 'timestamp'];
                    if (!empty(array_intersect_key($changes, array_flip($walletFields)))) {
                        require_once __DIR__ . '/wallet/wallet_helpers.php';
                        walletPushForUser($uid);
                    }
                }

                setFlash('success', 'Mitglied erfolgreich aktualisiert.' . (!empty($changes) ? ' (' . count($changes) . ' Felder geändert)' : ' (Keine Änderungen)'));
                header("Location: " . memberUrl('view', array_merge($user, $data)));
                exit;
            }

            // Bei Fehlern: POST-Daten beibehalten
            $user = array_merge($user, $data);
        }
    }

    renderEdit($user, $errors);
}

function handleChangePassword(): void {
    requireLogin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        setFlash('danger', 'Ungültige Anfrage.');
        header('Location: index.php?action=list');
        exit;
    }
    $uid         = (int)($_POST['uid'] ?? 0);
    $newPassword = $_POST['new_password'] ?? '';
    $confirm     = $_POST['confirm_password'] ?? '';

    if ($uid <= 0) {
        setFlash('danger', 'Ungültige UID.');
        header('Location: index.php?action=list');
        exit;
    }
    if ($newPassword === '') {
        setFlash('danger', 'Das neue Passwort darf nicht leer sein.');
        header("Location: index.php?action=edit&uid=$uid");
        exit;
    }
    if ($newPassword !== $confirm) {
        setFlash('danger', 'Die Passwörter stimmen nicht überein.');
        header("Location: index.php?action=edit&uid=$uid");
        exit;
    }

    $db = getDb();
    $stmt = $db->prepare("SELECT uid, firstname, lastname, email FROM user WHERE uid = :uid LIMIT 1");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();
    if (!$user) {
        setFlash('danger', 'Mitglied nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }

    $db->prepare("UPDATE user SET password = :pw WHERE uid = :uid")
       ->execute([':pw' => $newPassword, ':uid' => $uid]);

    logUserHistory($db, $user['email'] ?? null, 'password', [
        'uid' => $uid,
        'by'  => $_SESSION['admin_user'] ?? 'admin',
    ]);

    $mailer = new SmtpMailer();
    $mailer->sendNotification("Passwort geändert (UID: $uid)", [
        'UID'  => $uid,
        'Name' => ($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''),
    ], $_SESSION['admin_user'] ?? 'admin');

    setFlash('success', 'Passwort erfolgreich geändert.');
    header("Location: index.php?action=edit&uid=$uid");
    exit;
}

// ============================================================
// HELPERS — Mitglied-Validierung
// ============================================================

// ---- Adressprüfung gegen die gemeinsame Adressdatenbank ----------------------
function handleValidateAddress(): void {
    header('Content-Type: application/json; charset=utf-8');
    if (!hasModule('mitglieder')) {
        echo addrJsonEncode(['ok' => false, 'error' => 'Kein Zugang.']);
        exit;
    }
    if (!verifyCsrf()) {
        echo addrJsonEncode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']);
        exit;
    }
    try {
        $in = [
            'address'    => trim((string)($_POST['address']    ?? '')),
            'address2'   => trim((string)($_POST['address2']   ?? '')),
            'postCode'   => trim((string)($_POST['postCode']   ?? '')),
            'city'       => trim((string)($_POST['city']       ?? '')),
            'regionCode' => trim((string)($_POST['regionCode'] ?? '')),
            '_member_uid' => (string)($_POST['member_uid'] ?? ''),
        ];
        if ($in['address'] === '' && $in['city'] === '' && $in['postCode'] === '') {
            throw new RuntimeException('Keine Adressdaten vorhanden.');
        }
        echo addrJsonEncode(addrDirectoryValidate(getDb(), $in));
    } catch (\Throwable $e) {
        echo addrJsonEncode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ---- Adresse aus Business Central (bc_records) -------------------------------

/**
 * Sucht den zum Mitglied passenden BC-Contact (lokal gespeichert in bc_records)
 * anhand der E-Mail. Gibt den dekodierten Datensatz oder null zurück.
 */
function bcFindContactForUser(PDO $db, array $user): ?array {
    $email = trim((string)($user['email'] ?? ''));
    $last  = trim((string)($user['lastname'] ?? ''));
    $first = trim((string)($user['firstname'] ?? ''));
    $zip   = trim((string)($user['zipcode'] ?? ''));

    // 1) Primär: exakte E-Mail-Übereinstimmung (indizierte Spalte c_email)
    if ($email !== '') {
        foreach (bcQueryContacts($db, 'c_email', $email, 5) as $rec) {
            if (is_array($rec) && strcasecmp(trim((string)($rec['eMail'] ?? '')), $email) === 0) {
                $rec['_match'] = 'email';
                return $rec;
            }
        }
    }

    // 2) Fallback: Nachname + PLZ (indizierte Spalte c_postcode + Namensprüfung in PHP)
    if ($last !== '' && $zip !== '') {
        foreach (bcQueryContacts($db, 'c_postcode', $zip, 100) as $rec) {
            if (!is_array($rec)) continue;
            if (trim((string)($rec['postCode'] ?? '')) !== $zip) continue;
            $hay = mb_strtolower(($rec['name'] ?? '') . ' ' . ($rec['name2'] ?? '') . ' ' . ($rec['searchName'] ?? ''));
            $lastOk  = mb_strpos($hay, mb_strtolower($last)) !== false;
            $firstOk = $first === '' || mb_strpos($hay, mb_strtolower($first)) !== false;
            if ($lastOk && $firstOk) {
                $rec['_match'] = 'name';
                return $rec;
            }
        }
    }
    return null;
}

/**
 * Liefert dekodierte BC-Contacts, deren indizierte Spalte ($col: 'c_email' oder
 * 'c_postcode') exakt dem Wert entspricht — über den Index, also schnell.
 * Existiert die Spalte noch nicht (DB ohne Migration aus bcEnsureSearchIndexes),
 * fällt es auf eine raw_json-LIKE-Suche zurück (langsam, aber funktionsfähig).
 * $col und $limit sind ausschließlich intern gesetzt (keine Nutzereingabe).
 */
function bcQueryContacts(PDO $db, string $col, string $value, int $limit): array {
    // Bewusst NUR über den Index. Kein raw_json-LIKE-Fallback mehr: ein
    // Full-Scan auf MEDIUMTEXT bei jedem Mitglieder-View hat die App lahmgelegt.
    // Fehlt die indizierte Spalte (Index noch nicht via bc_contacts.php?build_index=1
    // gebaut), liefern wir [] → kein BC-Block, aber auch keine Last.
    try {
        $stmt = $db->prepare(
            "SELECT raw_json FROM bc_records
             WHERE entity = 'contacts' AND {$col} = :v
             ORDER BY (last_modified IS NULL), last_modified DESC LIMIT {$limit}"
        );
        $stmt->execute([':v' => $value]);
        return array_map(static fn($j) => json_decode((string)$j, true), $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (\Throwable) {
        return [];
    }
}

/**
 * Zerlegt eine Adresszeile in [Straße, Hausnummer]. Erkennt eine Hausnummer am
 * Ende (Ziffern + optional Buchstabe/Bereich). Ohne Treffer → alles in Straße.
 */
function splitStreetNo(string $line): array {
    $line = trim($line);
    if ($line === '') return ['', ''];
    if (preg_match('/^(.*?)[\s,]+(\d+\s*[A-Za-z]?(?:\s*[-\/]\s*\d+\s*[A-Za-z]?)?)\s*$/u', $line, $m)) {
        return [trim($m[1]), trim($m[2])];
    }
    return [$line, ''];
}

/**
 * Mappt einen BC-Contact auf die Adressfelder der user-Tabelle.
 * Hausnummer wird abgesplittet und DHS-konform normalisiert ("12a" → "12 A").
 */
function bcContactToUserAddress(array $bc): array {
    [$street, $no] = splitStreetNo(trim((string)($bc['address'] ?? '')));
    $no   = addrNormalizeHouseNo($no);
    $addr2 = trim((string)($bc['address2'] ?? ''));
    if ($street === '' && $addr2 !== '') { $street = $addr2; $addr2 = ''; }
    $out = [
        'street'   => $street,
        'streetno' => $no,
        'zipcode'  => trim((string)($bc['postCode'] ?? '')),
        'city'     => trim((string)($bc['city'] ?? '')),
    ];
    $country = trim((string)($bc['countryRegionCode'] ?? ''));
    if ($country !== '') $out['country'] = $country;
    return $out;
}

/** „Übernehmen": BC-Adresse in die Mitgliedsdaten schreiben (POST + CSRF). */
function handleApplyBcAddress(): void {
    $db = getDb();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        setFlash('danger', 'Ungültige Anfrage.');
        header('Location: index.php?action=list');
        exit;
    }
    $uid = (int)($_POST['uid'] ?? 0);
    $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid LIMIT 1");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();
    if (!$user) {
        setFlash('danger', 'Mitglied nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }

    $bc = bcFindContactForUser($db, $user);
    if ($bc === null) {
        setFlash('warning', 'Keine passende BC-Adresse gefunden.');
        header('Location: ' . memberUrl('view', $user));
        exit;
    }

    $newData = bcContactToUserAddress($bc);

    // Nur tatsächlich geänderte Felder schreiben
    $changes = [];
    foreach ($newData as $k => $v) {
        if ((string)($user[$k] ?? '') !== (string)$v) {
            $changes[$k] = ['alt' => $user[$k] ?? '', 'neu' => $v];
        }
    }

    if (empty($changes)) {
        setFlash('info', 'Die BC-Adresse stimmt bereits mit den Mitgliedsdaten überein.');
        header('Location: ' . memberUrl('view', $user));
        exit;
    }

    $sets = [];
    $params = [':uid' => $uid];
    foreach ($newData as $k => $v) {
        $sets[] = "$k = :$k";
        $params[":$k"] = $v === '' ? null : $v;
    }
    $db->prepare("UPDATE user SET " . implode(', ', $sets) . " WHERE uid = :uid")->execute($params);

    logUserHistory($db, $user['email'] ?? null, 'bc_address', [
        'uid'     => $uid,
        'by'      => $_SESSION['admin_user'] ?? 'admin',
        'source'  => 'BC ' . (string)($bc['no'] ?? '?'),
        'changes' => array_map(static fn($c) => ['alt' => (string)($c['alt'] ?? ''), 'neu' => (string)($c['neu'] ?? '')], $changes),
    ]);

    // Benachrichtigung (wie bei der manuellen Bearbeitung)
    $details = ['UID' => $uid, 'Quelle' => 'Business Central (' . (string)($bc['no'] ?? '?') . ')'];
    foreach ($changes as $field => $vals) {
        $details["$field (alt)"] = $vals['alt'] !== '' ? $vals['alt'] : '(leer)';
        $details["$field (neu)"] = $vals['neu'] !== '' ? $vals['neu'] : '(leer)';
    }
    try {
        (new SmtpMailer())->sendNotification("BC-Adresse übernommen (UID: $uid)", $details, $_SESSION['admin_user'] ?? 'admin');
    } catch (\Throwable) { /* Versand darf das Speichern nicht blockieren */ }

    setFlash('success', 'BC-Adresse übernommen und gespeichert (' . count($changes) . ' Felder geändert).');
    header('Location: ' . memberUrl('view', $user));
    exit;
}

function ensureAccessLog(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS user_access_log (
        id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id      VARCHAR(64)  NOT NULL,
        action       VARCHAR(16)  NOT NULL,
        ip_address   VARCHAR(45)  DEFAULT NULL,
        user_agent   VARCHAR(512) DEFAULT NULL,
        created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_access_log_uid (user_id),
        INDEX idx_user_access_log_ts  (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ensureSmtpAck(PDO $db): void {
    try {
        $db->exec("ALTER TABLE mailer ADD COLUMN IF NOT EXISTS smtp_ack TINYINT(1) NOT NULL DEFAULT 0");
    } catch (Throwable $e) {}
}

function handleSmtpAck(): void {
    header('Content-Type: application/json');
    requireLogin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        exit;
    }
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['ok' => false]);
        exit;
    }
    $db = getDb();
    ensureSmtpAck($db);
    $db->prepare("UPDATE mailer SET smtp_ack = 1 WHERE id = :id")->execute([':id' => $id]);
    echo json_encode(['ok' => true]);
    exit;
}

function handleLogAccess(): void {
    header('Content-Type: application/json');

    $expected = env('API_KEY', '');
    $provided = $_SERVER['HTTP_X_API_KEY']
        ?? $_POST['api_key']
        ?? $_GET['api_key']
        ?? '';

    if (!$expected || !hash_equals($expected, $provided)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        return;
    }

    $userId = trim($_POST['user_id'] ?? '');
    $act    = trim($_POST['action']  ?? '');

    if ($userId === '' || !in_array($act, ['login', 'logout'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid params — user_id and action (login|logout) required']);
        return;
    }

    $ip = substr(trim($_POST['ip'] ?? $_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ua = substr(trim($_POST['user_agent'] ?? $_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512);

    try {
        $db = getDb();
        ensureAccessLog($db);
        $stmt = $db->prepare("INSERT INTO user_access_log (user_id, action, ip_address, user_agent) VALUES (:uid, :act, :ip, :ua)");
        $stmt->execute([':uid' => $userId, ':act' => $act, ':ip' => $ip ?: null, ':ua' => $ua ?: null]);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'DB error']);
    }
}

function handleAutoLogin(): void {
    $token = trim($_GET['token'] ?? '');
    if ($token === '') {
        header('Location: index.php?action=login');
        exit;
    }

    try {
        $db   = getDb();
        ensureAutoLoginTokenSchema($db);
        $stmt = $db->prepare("SELECT t.*, u.username, u.role, u.modules, u.email, u.no_delete, u.id AS user_id
            FROM backend_autologin_tokens t
            JOIN backend_user u ON u.id = t.user_id
            WHERE t.token = :tok AND t.expires_at > NOW() AND t.used_at IS NULL AND u.is_active = 1
            LIMIT 1");
        $stmt->execute([':tok' => $token]);
        $row = $stmt->fetch();

        if (!$row) {
            setFlash('danger', 'Der Anmeldelink ist ungültig oder abgelaufen. Bitte melden Sie sich mit Ihren Zugangsdaten an.');
            header('Location: index.php?action=login');
            exit;
        }

        $consume = $db->prepare('UPDATE backend_autologin_tokens SET used_at = NOW() WHERE id = :id AND used_at IS NULL AND expires_at > NOW()');
        $consume->execute([':id' => $row['id']]);
        if ($consume->rowCount() !== 1) {
            setFlash('danger', 'Der Anmeldelink wurde bereits verwendet oder ist abgelaufen. Bitte melden Sie sich manuell an.');
            header('Location: index.php?action=login');
            exit;
        }

        $db->prepare("UPDATE backend_user SET last_login = NOW() WHERE id = :id")
           ->execute([':id' => $row['user_id']]);

        session_regenerate_id(true);
        $modules = json_decode($row['modules'] ?? '[]', true) ?: [];
        $_SESSION['admin_logged_in']     = true;
        $_SESSION['admin_user']          = $row['username'];
        $_SESSION['admin_role']          = $row['role'];
        $_SESSION['admin_modules']       = $modules;
        $_SESSION['admin_id']            = $row['user_id'];
        $_SESSION['admin_email']         = $row['email'];
        $_SESSION['admin_no_delete']     = !empty($row['no_delete']);
        $_SESSION['show_all_attributes'] = (int)($row['show_all_attributes'] ?? 0);
        $_SESSION['show_development']    = (int)($row['show_development'] ?? 0);

        $target = ($row['role'] ?? '') === 'besteller'
            ? 'manuelle_bestellung.php'
            : 'index.php?action=home';
        header('Location: ' . $target);
        exit;
    } catch (\PDOException $e) {
        setFlash('danger', 'Anmeldung fehlgeschlagen. Bitte melden Sie sich manuell an.');
        header('Location: index.php?action=login');
        exit;
    }
}

function memberUrl(string $action, array $user): string {
    return 'index.php?action=' . $action
        . '&uid='   . (int)($user['uid']   ?? 0)
        . '&id='    . urlencode($user['id']    ?? '')
        . '&email=' . urlencode($user['email'] ?? '');
}

function firstFreeUid(PDO $db): int {
    $uids = $db->query("SELECT uid FROM user WHERE uid > 0 ORDER BY uid ASC")->fetchAll(PDO::FETCH_COLUMN);
    $free = 1;
    foreach ($uids as $u) {
        if ($u > $free) break;
        if ((int)$u === $free) $free++;
    }
    return $free;
}

function tryAdapterDb(): ?PDO {
    try {
        $origin = env('DB_ORIGIN_REPORTING', 'ionos');
        $name   = env('DB_NAME_' . $origin);
        if (!$name) return null;
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            env('DB_HOST_' . $origin, 'localhost'),
            env('DB_PORT_' . $origin, '3306'),
            $name
        );
        return new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        return null;
    }
}

function getCurrentAdminUser(): array {
    $username = $_SESSION['admin_user'] ?? '';
    if ($username === env('ADMIN_USER')) {
        return ['show_plaintext_passwords' => 1, 'role' => 'admin'];
    }
    try {
        $stmt = getDb()->prepare("SELECT * FROM backend_user WHERE username = :u LIMIT 1");
        $stmt->execute([':u' => $username]);
        return $stmt->fetch() ?: ['show_plaintext_passwords' => 0];
    } catch (Throwable $e) {
        return ['show_plaintext_passwords' => 0];
    }
}

function validateMember(array $user, PDO $db): array {
    $issues  = [];
    $fixable = [];

    // uid > 0
    if ((int)($user['uid'] ?? 0) <= 0) {
        $freeUid = firstFreeUid($db);
        $issues[] = ['type' => 'error', 'msg' => "UID ist {$user['uid']} (ungültig). Erste freie UID: <strong>$freeUid</strong>.", 'fix' => 'uid'];
        $fixable[] = 'uid';
    }

    // Anrede gesetzt
    if (empty(trim($user['salutation'] ?? ''))) {
        $issues[] = ['type' => 'warning', 'msg' => 'Anrede ist nicht gesetzt.', 'fix' => null];
    }

    // Land gesetzt
    if (empty(trim($user['country'] ?? ''))) {
        $issues[] = ['type' => 'warning', 'msg' => 'Land ist nicht gesetzt.', 'fix' => null];
    }

    // E-Mail-Eindeutigkeit
    if (!empty($user['email'])) {
        $stmt = $db->prepare("SELECT uid, id, firstname, lastname, email, status FROM user WHERE email = :e AND uid != :uid");
        $stmt->execute([':e' => $user['email'], ':uid' => (int)$user['uid']]);
        $dupes = $stmt->fetchAll();
        if (!empty($dupes)) {
            $issues[] = ['type' => 'error', 'msg' => 'E-Mail-Adresse ist nicht eindeutig — ' . count($dupes) . ' weiterer Datensatz vorhanden.', 'fix' => null, 'dupes' => $dupes];
        }
    }

    // Beide Tokens müssen gesetzt sein; unterschiedliche Werte sind beabsichtigt.
    $at = $user['access_token']  ?? '';
    $ot = $user['onetimetoken']  ?? '';
    if (empty($at) || empty($ot)) {
        $issues[] = ['type' => 'error', 'msg' => 'access_token oder onetimetoken fehlt.', 'fix' => 'tokens'];
        $fixable[] = 'tokens';
    }

    // username und userid gleich E-Mail
    $email = $user['email'] ?? '';
    if (!empty($email) && (($user['username'] ?? '') !== $email || ($user['userid'] ?? '') !== $email)) {
        $issues[] = ['type' => 'warning', 'msg' => 'Benutzername oder User-ID stimmen nicht mit der E-Mail überein.', 'fix' => 'username_userid'];
        $fixable[] = 'username_userid';
    }

    return ['issues' => $issues, 'fixable' => $fixable];
}

function handleSendToken(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        echo json_encode([
            'ok' => false,
            'error' => 'CSRF',
            'detail' => 'Ungültiges CSRF-Token.',
        ]);
        exit;
    }

    // id kann in Legacy-Datensätzen 0 sein (z. B. alte/inkonsistente Importe).
    $memberIdRaw  = trim((string)($_POST['id']  ?? ''));
    $memberUidRaw = trim((string)($_POST['uid'] ?? ''));

    if ($memberUidRaw === '' || !preg_match('/^\d+$/', $memberUidRaw)) {
        echo json_encode([
            'ok' => false,
            'error' => 'Missing params',
            'detail' => 'Parameter uid fehlt oder ist ungültig.',
            'diagnostic' => [
                'id' => $memberIdRaw,
                'uid' => $memberUidRaw,
            ],
        ]);
        exit;
    }

    if ($memberIdRaw === '' || !preg_match('/^\d+$/', $memberIdRaw)) {
        echo json_encode([
            'ok' => false,
            'error' => 'Missing params',
            'detail' => 'Parameter id fehlt oder ist ungültig.',
            'diagnostic' => [
                'id' => $memberIdRaw,
                'uid' => $memberUidRaw,
            ],
        ]);
        exit;
    }

    $memberId  = (int)$memberIdRaw;
    $memberUid = (int)$memberUidRaw;

    if ($memberId <= 0) {
        echo json_encode([
            'ok' => false,
            'error' => 'Ungültige Mitglieds-ID für Zugangslink',
            'detail' => 'Der Tokenversand benötigt eine Mitglieds-ID größer als 0.',
            'diagnostic' => [
                'id' => $memberId,
                'uid' => $memberUid,
            ],
        ]);
        exit;
    }

    // Der externe Versand darf erst nach dem Commit das neue Token auslesen.
    $memberEmail   = '';
    $memberStatus  = '';
    try {
        $db = getDb();
        require_once __DIR__ . '/lib/member_access_link.php';
        $memberRow = memberPrepareAccessLink($db, $memberUid, $memberId, 'memberTokenUuidV4');
        $memberEmail = (string)($memberRow['email'] ?? '');
        $memberStatus = (string)($memberRow['status'] ?? '');
    } catch (Throwable $error) {
        error_log('Access-link token preparation failed: ' . get_class($error) . ' (uid=' . $memberUid . ')');
        echo json_encode([
            'ok' => false,
            'error' => 'Zugangslink wurde nicht versendet',
            'detail' => $error instanceof PDOException
                ? 'Das neue Einmal-Token konnte nicht gespeichert werden. Bitte Server-Fehlerprotokoll prüfen.'
                : $error->getMessage(),
            'diagnostic' => [
                'id' => $memberId,
                'uid' => $memberUid,
                'email' => $memberEmail,
                'status' => $memberStatus,
                'adapter_url' => null,
            ],
        ]);
        exit;
    }

    // Der Token-Adapter liest das soeben gespeicherte user.onetimetoken.
    $url = 'https://adapter-neu.herzstiftung.de/tokentool/sendtoken.php?id=' . $memberId . '&uid=' . $memberUid;
    $res         = false;
    $statusCode  = 0;
    $httpStatus  = '(kein HTTP-Status)';
    $transportErr = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'DHS-Admin/1.0 (sendAccessLink)',
        ]);
        $res        = curl_exec($ch);
        $statusCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($res === false) { $transportErr = curl_error($ch) ?: 'cURL-Transportfehler'; }
        curl_close($ch);
        $httpStatus = 'HTTP ' . $statusCode;
    } else {
        // Fallback ohne cURL
        $ctx = stream_context_create(['http' => [
            'timeout' => 25,
            'ignore_errors' => true,
        ]]);
        $res = @file_get_contents($url, false, $ctx);
        $httpStatus = $http_response_header[0] ?? '(kein HTTP-Status)';
        if (preg_match('/\s(\d{3})\b/', $httpStatus, $m)) { $statusCode = (int)$m[1]; }
        if ($res === false) {
            $lastErr = error_get_last();
            $transportErr = $lastErr['message'] ?? 'Unbekannter Netzwerkfehler';
        }
    }

    try {
        $verifiedAccessLinkToken = memberVerifyAccessLinkToken($db, $memberUid, $memberRow['access_link_token_hash']);
    } catch (Throwable $error) {
        error_log('Access-link post-send token verification failed (uid=' . $memberUid . ', type=' . get_class($error) . ')');
        echo json_encode([
            'ok' => false,
            'error' => 'Tokenprüfung nach Versand fehlgeschlagen',
            'detail' => $error instanceof PDOException ? 'Der gespeicherte Tokenwert konnte nach dem Versand nicht geprüft werden.' : $error->getMessage(),
            'hint' => 'Die Mail kann bereits versendet worden sein. Bitte Seite neu laden und den Versanddienst prüfen. Keine automatische Wiederholung.',
            'diagnostic' => ['id' => $memberId, 'uid' => $memberUid, 'adapter_url' => $url, 'http_status' => $httpStatus],
        ]);
        exit;
    }

    if ($res === false) {
        echo json_encode([
            'ok' => false,
            'error' => 'Request failed',
            'detail' => $transportErr,
            'hint' => 'Das neue Einmal-Token ist bereits gespeichert. Versandstatus unklar; keine automatische Wiederholung. Netzwerk/Adapter und Mailprotokoll prüfen.',
            'diagnostic' => [
                'adapter_url' => $url,
                'http_status' => trim($httpStatus),
                'status_code' => $statusCode,
                'id' => $memberId,
                'uid' => $memberUid,
                'email' => $memberEmail,
                'status' => $memberStatus,
            ],
        ]);
        exit;
    }

    $responseText = trim((string)$res);
    $httpOk = ($statusCode >= 200 && $statusCode < 300);
    $looksLikeError = (bool)preg_match('/\b(error|fehler|failed|invalid|missing|exception|not\s+found|nicht\s+eindeutig)\b/i', $responseText);
    // Eine leere/whitespace-Antwort ist KEIN Erfolg: der Adapter hat dann nichts bestätigt
    // (häufige Ursache für „kein Fehler, aber keine Mail"). Als Fehlschlag behandeln.
    $emptyResponse = ($responseText === '');

    if (!$httpOk || $looksLikeError || $emptyResponse) {
        $shortResp = mb_substr($responseText, 0, 600);
        $responseHeaders = [];
        if (isset($http_response_header) && is_array($http_response_header)) {
            $responseHeaders = array_values($http_response_header);
        }
        echo json_encode([
            'ok' => false,
            'error' => 'Adapter konnte keinen neuen Zugangslink versenden',
            'detail' => $emptyResponse
                ? 'Adapter antwortete mit HTTP ' . $statusCode . ', aber leerem Inhalt — kein Versand bestätigt.'
                : ($httpOk
                    ? 'Adapter antwortete mit Fehltext.'
                    : 'Adapter antwortete mit HTTP-Fehler.'),
            'hint' => 'Das neue Einmal-Token bleibt gespeichert. Bitte Adapter-Antwort und Mailprotokoll prüfen. Bei „nicht eindeutig“ muss die E-Mail-Adresse im Mitgliederbestand geklärt werden.',
            'diagnostic' => [
                'adapter_url' => $url,
                'http_status' => trim($httpStatus),
                'status_code' => $statusCode,
                'id' => $memberId,
                'uid' => $memberUid,
                'email' => $memberEmail,
                'status' => $memberStatus,
                'response_length' => mb_strlen($responseText),
                'response_excerpt' => $shortResp,
                'response_headers' => $responseHeaders,
            ],
        ]);
        exit;
    }

    // Versandversuch im Backend-Mailerprotokoll markieren.
    if ($memberEmail !== '') {
        $smtpResp = "source: sendAccessLink | " . ($_SESSION['admin_user'] ?? 'admin') . "\n"
                  . "http_status: " . trim($httpStatus) . "\n"
                  . "response: " . trim($res);
        try {
            // Einen kürzlich vom Adapter angelegten Mailer-Eintrag mit smtp_response stempeln.
            // Eng begrenzt auf die letzten 5 Minuten, damit keine älteren, unzugehörigen
            // Mails an dieselbe Adresse versehentlich überschrieben werden.
            $upd = $db->prepare(
                "UPDATE mailer SET smtp_response = :smtp
                 WHERE address = :email
                   AND (smtp_response IS NULL OR smtp_response = '')
                   AND timestamp >= (NOW() - INTERVAL 5 MINUTE)
                 ORDER BY timestamp DESC LIMIT 1"
            );
            $upd->execute([':smtp' => $smtpResp, ':email' => $memberEmail]);

            // Fallback: Es existiert kein Adapter-Mailer-Eintrag → eigenen anlegen.
            // Eindeutige Prüfsumme (inkl. uid + Mikrozeit), damit JEDER Versand-Versuch
            // protokolliert wird — sonst verwirft INSERT IGNORE Wiederholungen still.
            if ($upd->rowCount() === 0) {
                $subject  = 'Zugangslink';
                $content  = '[via adapter-neu.herzstiftung.de/tokentool/sendtoken.php]';
                $checksum = hash('sha256', $memberEmail . '|' . $memberUid . '|' . microtime(true) . '|' . random_int(0, PHP_INT_MAX));
                $db->prepare(
                    "INSERT IGNORE INTO mailer (address, subject, content, checksum, timestamp, smtp_response)
                     VALUES (:addr, :subj, :body, :chk, NOW(), :smtp)"
                )->execute([
                    ':addr' => $memberEmail,
                    ':subj' => $subject,
                    ':body' => $content,
                    ':chk'  => $checksum,
                    ':smtp' => $smtpResp,
                ]);
            }
        } catch (Throwable) {}
    }

    echo json_encode([
        'ok' => true,
        'onetimetoken' => $verifiedAccessLinkToken,
        'response' => $res,
        'diagnostic' => [
            'http_status' => trim($httpStatus),
            'id' => $memberId,
            'uid' => $memberUid,
            'email' => $memberEmail,
        ],
    ]);
    exit;
}

function handleMemberMailLogs(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!hasModule('mitglieder')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Kein Zugang zur Mitgliederverwaltung.']);
        exit;
    }
    $uid = filter_var($_GET['uid'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($uid === false) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Ungültige Mitglieds-UID.']);
        exit;
    }
    try {
        $stmt = getDb()->prepare('SELECT email FROM user WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $uid]);
        $email = $stmt->fetchColumn();
        if ($email === false) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Mitglied nicht gefunden.']);
            exit;
        }
        require_once __DIR__ . '/lib/member_mail_logs.php';
        echo json_encode(memberMailLogsFromDb(getDb(), trim((string)$email)), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    } catch (InvalidArgumentException $error) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $error->getMessage()]);
    } catch (Throwable $error) {
        error_log('Member mail log lookup failed: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Mail-Log-Datenbank konnte nicht abgefragt werden. Cron-Import und Tabellen prüfen (php mail_logs_import.php --init). Details im Server-Fehlerprotokoll.']);
    }
    exit;
}

function handleMailerEntries(): void {
    header('Content-Type: application/json');
    requireLogin();
    $email = trim($_GET['email'] ?? '');
    if (!$email) {
        echo json_encode([]);
        exit;
    }
    $db = getDb();
    try {
        $stmt = $db->prepare("SELECT id, timestamp, address, subject, content, smtp_response FROM mailer WHERE address = :email ORDER BY timestamp DESC LIMIT 50");
        $stmt->execute([':email' => $email]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['subject'] = normalizeMailerSubject($row['subject'] ?? '');
            $row['smtp_accepted'] = smtpRespIsOk((string)($row['smtp_response'] ?? ''));
        }
        unset($row);
        echo json_encode($rows);
    } catch (Throwable $e) {
        echo json_encode([]);
    }
    exit;
}

function handleView(): void {
    $db   = getDb();
    $user = null;

    $lookupId    = trim($_GET['id']    ?? '');
    $lookupEmail = trim($_GET['email'] ?? '');
    $lookupUid   = (int)($_GET['uid']  ?? 0);

    if ($lookupUid > 0 && $lookupId !== '' && $lookupEmail !== '') {
        $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid AND id = :id AND email = :email LIMIT 1");
        $stmt->execute([':uid' => $lookupUid, ':id' => $lookupId, ':email' => $lookupEmail]);
        $user = $stmt->fetch();
    }
    if (!$user && $lookupUid > 0 && $lookupId !== '') {
        $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid AND id = :id LIMIT 1");
        $stmt->execute([':uid' => $lookupUid, ':id' => $lookupId]);
        $user = $stmt->fetch();
    }
    if (!$user && $lookupId !== '' && $lookupEmail !== '') {
        $stmt = $db->prepare("SELECT * FROM user WHERE id = :id AND email = :email LIMIT 1");
        $stmt->execute([':id' => $lookupId, ':email' => $lookupEmail]);
        $user = $stmt->fetch();
    }
    if (!$user && $lookupUid > 0) {
        $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid LIMIT 1");
        $stmt->execute([':uid' => $lookupUid]);
        $user = $stmt->fetch();
    }
    if (!$user && $lookupId !== '') {
        $stmt = $db->prepare("SELECT * FROM user WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $lookupId]);
        $user = $stmt->fetch();
    }

    if (!$user) {
        setFlash('danger', 'Mitglied nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }

    // Bestellungen aus z2 laden
    $orders = [];
    try {
        $stmt = $db->prepare("SELECT * FROM z2 WHERE email = :email ORDER BY timestamp DESC");
        $stmt->execute([':email' => $user['email'] ?? '']);
        $orders = $stmt->fetchAll();
    } catch (Throwable $e) {}

    // Newsletter-Sperren laden
    $nlEntries = [];
    try {
        $stmt = $db->prepare("SELECT * FROM newsletter WHERE email = :email ORDER BY timestamp DESC");
        $stmt->execute([':email' => $user['email'] ?? '']);
        $nlEntries = $stmt->fetchAll();
    } catch (Throwable $e) {}

    // FRB-Objekte aus Adapter-DB laden
    $frbEntries = [];
    if (!empty($user['email'])) {
        $adb = tryAdapterDb();
        if ($adb) {
            try {
                $stmt = $adb->prepare("SELECT * FROM frbobject WHERE email = :email ORDER BY id DESC");
                $stmt->execute([':email' => $user['email']]);
                $frbEntries = $stmt->fetchAll();
            } catch (Throwable $e) {}
        }
    }

    // Mailer-Einträge laden
    $mailerEntries = [];
    try {
        $stmt = $db->prepare("SELECT id, timestamp, address, subject, content, smtp_response FROM mailer WHERE address = :email ORDER BY timestamp DESC LIMIT 50");
        $stmt->execute([':email' => $user['email'] ?? '']);
        $mailerEntries = $stmt->fetchAll();
        foreach ($mailerEntries as &$entry) {
            $entry['subject'] = normalizeMailerSubject($entry['subject'] ?? '');
        }
        unset($entry);
    } catch (Throwable $e) {}

    // An-/Abmeldungen laden
    $accessLog = [];
    try {
        ensureAccessLog($db);
        $stmt = $db->prepare("SELECT id, action, ip_address, user_agent, created_at FROM user_access_log WHERE user_id = :uid ORDER BY created_at DESC LIMIT 200");
        $stmt->execute([':uid' => $user['id']]);
        $accessLog = $stmt->fetchAll();
    } catch (Throwable $e) {}

    // Sprechstunden-Anfragen laden
    $ssEntries = [];
    try {
        $stmt = $db->prepare(
            "SELECT id, title, issue, status, created_at, taken_at, completed_at
             FROM consultation WHERE userid = :uid ORDER BY created_at DESC"
        );
        $stmt->execute([':uid' => $user['id']]);
        $ssEntries = $stmt->fetchAll();
    } catch (Throwable $e) {}

    // Shopping-Sessions laden
    $shopSessions = [];
    try {
        $stmt = $db->prepare(
            "SELECT * FROM shoppingsession WHERE memberid = :mid ORDER BY id DESC LIMIT 50"
        );
        $stmt->execute([':mid' => $user['id'] ?? '']);
        $shopSessions = $stmt->fetchAll();
    } catch (Throwable $e) {}

    // Materialanforderungen laden
    $matEntries = [];
    try {
        $stmt = $db->prepare(
            "SELECT * FROM aktionspartner_bestellung WHERE email = :email ORDER BY id DESC LIMIT 50"
        );
        $stmt->execute([':email' => $user['email'] ?? '']);
        $matEntries = $stmt->fetchAll();
    } catch (Throwable $e) {}

    // Sync-Diff laden
    $syncDiff = [];
    try {
        $stmt = $db->prepare(
            "SELECT * FROM user_sync_diff WHERE email = :email ORDER BY run_at DESC, id DESC LIMIT 300"
        );
        $stmt->execute([':email' => $user['email'] ?? '']);
        $syncDiff = $stmt->fetchAll();
    } catch (Throwable $e) {}

    // Änderungshistorie (user_history) laden
    $historyEntries = [];
    try {
        $stmt = $db->prepare("SELECT id, email, timestamp, action, activity FROM user_history WHERE email = :email ORDER BY timestamp DESC, id DESC LIMIT 200");
        $stmt->execute([':email' => $user['email'] ?? '']);
        $historyEntries = $stmt->fetchAll();
    } catch (Throwable $e) {}

    // Vollständigen BC-Contact live nachschlagen (für „Lokal öffnen" aus der Suche)
    $bcContactFull = null;
    try {
        $bcEmail = trim((string)($user['email'] ?? ''));
        $bcId    = trim((string)($user['id'] ?? ''));
        if ($bcEmail !== '' || $bcId !== '') {
            $bcL = bcmlLookup($bcEmail !== '' ? $bcEmail : null, $bcId !== '' ? $bcId : null);
            if (!empty($bcL['found']) && !empty($bcL['contact'])) $bcContactFull = $bcL['contact'];
        }
    } catch (Throwable $e) {}

    // Status bei jedem Aufruf live an BC (gobMember) angleichen. In BC & nicht
    // gobMember → 'kein Mitglied'; wieder gobMember & lokal 'kein Mitglied' → 'ok'.
    // Andere Status bleiben unberührt. Nur bei tatsächlicher Änderung: DB + History.
    if ($bcContactFull !== null) {
        try {
            $flag = bcmlContactFlag($bcContactFull, bcmlMemberConfig());
            if (!empty($flag['configured'])) {
                $cur = trim((string)($user['status'] ?? ''));
                $new = null;
                if (empty($flag['truthy']) && strtolower($cur) !== 'kein mitglied')      $new = 'kein Mitglied';
                elseif (!empty($flag['truthy']) && strtolower($cur) === 'kein mitglied')  $new = 'ok';
                if ($new !== null) {
                    $db->prepare("UPDATE user SET status = :s WHERE uid = :uid LIMIT 1")
                       ->execute([':s' => $new, ':uid' => (int)$user['uid']]);
                    logUserHistory($db, $user['email'] ?? null, 'bc_status', [
                        'uid'    => (int)$user['uid'], 'from' => $cur, 'to' => $new,
                        'reason' => empty($flag['truthy']) ? 'nicht gobMember in BC' : 'gobMember in BC',
                        'by'     => $_SESSION['admin_user'] ?? 'BC-Status (Aufruf)',
                    ]);
                    $user['status'] = $new;   // Seite spiegelt den neuen Stand
                }
            }
        } catch (Throwable $e) {}
    }

    // Validierung
    $validation = validateMember($user, $db);

    // Passwort-Sichtbarkeit für aktuellen Admin-User
    $adminUser    = getCurrentAdminUser();
    $showPassword = !empty($adminUser['show_plaintext_passwords']);

    // KIS-Datensatz laden (keine automatische ID-Synchronisation mehr)
    $kisRecord = null;
    $kisSyncId = null; // gesetzt wenn KIS-No_ von user.id abweicht
    if (hasModule('kis') && !empty($user['email'])) {
        $kisRecord = kisFindByEmail($user['email']);
        if ($kisRecord !== null) {
            $kisNo  = trim((string)($kisRecord['No_'] ?? ''));
            $userId = trim((string)($user['id'] ?? ''));
            if ($kisNo !== '' && $kisNo !== $userId) {
                $kisSyncId = $kisNo;
            }
        }
    }

    // Mitglied-Prüfung: ID gesetzt, oder junger Registrierungs-frb, oder frb mit mitglied-Merkmal
    $isMember = (!empty($user['id']) && $user['id'] !== '0')
        || (
            strtotime($user['timestamp'] ?? '') >= strtotime('-21 days')
            && !empty(array_filter($frbEntries, fn($f) => ($f['source_name'] ?? '') === 'mitgliedsregistrierung'))
        )
        || !empty(array_filter($frbEntries, fn($f) => ($f['mitglied'] ?? '') !== ''));

    renderView($user, $orders, $nlEntries, $validation['issues'], $validation['fixable'], $frbEntries, $showPassword, $mailerEntries, $accessLog, $kisRecord, $ssEntries, $isMember, $syncDiff, $shopSessions, $matEntries, $kisSyncId, $historyEntries, $bcContactFull);
}

function handleFix(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        header('Location: index.php?action=list');
        exit;
    }

    $db  = getDb();
    $uid = (int)($_POST['uid'] ?? 0);

    $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if (!$user) {
        setFlash('danger', 'Mitglied nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }

    $applied = [];

    // Fix: uid <= 0 → erste freie UID
    if ((int)$user['uid'] <= 0) {
        $freeUid = firstFreeUid($db);
        $db->prepare("UPDATE user SET uid = :u WHERE uid = :old")->execute([':u' => $freeUid, ':old' => $user['uid']]);
        $applied[] = "UID auf $freeUid gesetzt";
        $uid = $freeUid;
    }

    // Nur fehlende Tokens ergänzen; vorhandene Zugangsdaten nicht zurücksetzen.
    if (empty($user['access_token']) || empty($user['onetimetoken'])) {
        $user = memberFillMissingTokens($user);
        $db->prepare('UPDATE user SET access_token = :access_token, onetimetoken = :onetimetoken WHERE uid = :uid')
           ->execute([':access_token' => $user['access_token'], ':onetimetoken' => $user['onetimetoken'], ':uid' => $uid]);
        $applied[] = 'Fehlende Tokens als UUIDv4 ergänzt';
    }

    // Fix: username und userid → E-Mail
    $email = $user['email'] ?? '';
    if (!empty($email) && (($user['username'] ?? '') !== $email || ($user['userid'] ?? '') !== $email)) {
        $db->prepare("UPDATE user SET username = :e1, userid = :e2 WHERE uid = :uid")
           ->execute([':e1' => $email, ':e2' => $email, ':uid' => $uid]);
        $applied[] = "Benutzername und User-ID auf E-Mail-Adresse gesetzt";
    }

    // Fix: id → KIS No_
    if (($_POST['fix_type'] ?? '') === 'sync_id') {
        $kisId = trim($_POST['kis_id'] ?? '');
        if ($kisId !== '') {
            $db->prepare("UPDATE user SET id = :id WHERE uid = :uid")
               ->execute([':id' => $kisId, ':uid' => $uid]);
            $applied[] = "Mitglieds-ID aus KIS übernommen: {$kisId}";
        }
    }

    if (!empty($applied)) {
        setFlash('success', 'Korrekturen angewendet: ' . implode('; ', $applied) . '.');
    } else {
        setFlash('info', 'Keine Korrekturen nötig.');
    }

    header("Location: " . memberUrl('view', $user));
    exit;
}

function handleDelete(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        header('Location: index.php?action=list');
        exit;
    }
    if (!canDelete()) {
        setFlash('danger', 'Sie haben keine Berechtigung, Datensätze zu löschen.');
        header('Location: index.php?action=list');
        exit;
    }

    $db = getDb();
    $uid = (int)($_POST['uid'] ?? 0);

    $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if (!$user) {
        setFlash('danger', 'Mitglied nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }

    // Protected User prüfen
    if (!empty($user['protected_user'])) {
        setFlash('danger', 'Geschütztes Mitglied kann nicht gelöscht werden.');
        header("Location: " . memberUrl('view', $user));
        exit;
    }

    $db->prepare("DELETE FROM user WHERE uid = :uid")->execute([':uid' => $uid]);

    // E-Mail-Benachrichtigung
    $mailer = new SmtpMailer();
    $mailer->sendNotification("Mitglied gelöscht (UID: $uid)", [
        'UID'    => $uid,
        'ID'     => $user['id'] ?? '-',
        'Name'   => ($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''),
        'E-Mail' => $user['email'] ?? '-',
    ], $_SESSION['admin_user'] ?? 'admin');

    setFlash('success', "Mitglied (UID: $uid) wurde gelöscht.");
    header('Location: index.php?action=list');
    exit;
}

function handleNlReset(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        header('Location: index.php?action=list');
        exit;
    }
    if (!canDelete()) {
        setFlash('danger', 'Sie haben keine Berechtigung, Datensätze zu löschen.');
        header('Location: index.php?action=list');
        exit;
    }

    $db  = getDb();
    $uid = (int)($_POST['uid'] ?? 0);

    $stmt = $db->prepare("SELECT uid, id, email FROM user WHERE uid = :uid");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if (!$user || empty($user['email'])) {
        setFlash('danger', 'Mitglied nicht gefunden oder keine E-Mail-Adresse.');
        header('Location: index.php?action=list');
        exit;
    }

    $del = $db->prepare("DELETE FROM newsletter WHERE email = :email");
    $del->execute([':email' => $user['email']]);
    $deleted = $del->rowCount();

    setFlash('success', "NL-Sperre zurückgesetzt: $deleted Eintrag/Einträge für \"{$user['email']}\" gelöscht.");
    header("Location: " . memberUrl('view', $user));
    exit;
}

function handleExport(): void {
    if (!hasModule('export')) {
        http_response_code(403);
        exit('Zugriff verweigert.');
    }
    $db = getDb();
    $q     = trim($_GET['q'] ?? '');
    $field = $_GET['field'] ?? 'all';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="user_export_' . date('Y-m-d_His') . '.csv"');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF"); // BOM for Excel

    $headers = ['UID','ID','Anrede','Titel','Vorname','Nachname','E-Mail','Straße','Hausnr.','PLZ','Stadt','Land','Status','Quelle','Erstellt'];
    fputcsv($output, $headers, ';');

    if (!empty($q)) {
        $searchTerm = "%$q%";
        $sql = "SELECT * FROM user WHERE firstname LIKE :q1 OR lastname LIKE :q2 OR email LIKE :q3 ORDER BY timestamp DESC";
        $stmt = $db->prepare($sql);
        $stmt->execute([':q1' => $searchTerm, ':q2' => $searchTerm, ':q3' => $searchTerm]);
    } else {
        $stmt = $db->query("SELECT * FROM user ORDER BY timestamp DESC");
    }

    while ($row = $stmt->fetch()) {
        fputcsv($output, [
            $row['uid'], $row['id'], $row['salutation'], $row['title'],
            $row['firstname'], $row['lastname'], $row['email'],
            $row['street'], $row['streetno'], $row['zipcode'], $row['city'],
            $row['country'], $row['status'], $row['source'], $row['timestamp']
        ], ';');
    }

    fclose($output);

    // Benachrichtigung
    $mailer = new SmtpMailer();
    $mailer->sendNotification('CSV-Export durchgeführt', [
        'Suchbegriff' => $q ?: '(Alle)',
        'Zeitpunkt'   => date('d.m.Y H:i:s'),
    ], $_SESSION['admin_user'] ?? 'admin');
    exit;
}

// AJAX: Duplikat-Check Name + Adresse
function handleCheckDuplicate(): void {
    header('Content-Type: application/json');
    $db = getDb();
    $fn   = trim($_GET['firstname'] ?? '');
    $ln   = trim($_GET['lastname'] ?? '');
    $st   = trim($_GET['street'] ?? '');
    $zc   = trim($_GET['zipcode'] ?? '');
    $city = trim($_GET['city'] ?? '');
    $excludeUid = (int)($_GET['exclude_uid'] ?? 0);

    if (empty($fn) && empty($ln)) {
        echo json_encode(['found' => false]);
        exit;
    }

    $sql = "SELECT uid, id, firstname, lastname, street, streetno, zipcode, city, email FROM user WHERE firstname = :fn AND lastname = :ln";
    $params = [':fn' => $fn, ':ln' => $ln];

    $conditions = [];
    if (!empty($st))   { $conditions[] = "(street = :st OR streetneu = :st2)"; $params[':st'] = $st; $params[':st2'] = $st; }
    if (!empty($zc))   { $conditions[] = "(zipcode = :zc OR zipcodeneu = :zc2)"; $params[':zc'] = $zc; $params[':zc2'] = $zc; }
    if (!empty($city)) { $conditions[] = "(city = :ct OR cityneu = :ct2)"; $params[':ct'] = $city; $params[':ct2'] = $city; }

    if (!empty($conditions)) {
        $sql .= " AND " . implode(" AND ", $conditions);
    }

    if ($excludeUid > 0) {
        $sql .= " AND uid != :euid";
        $params[':euid'] = $excludeUid;
    }

    $sql .= " LIMIT 5";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $results = $stmt->fetchAll();

    echo json_encode(['found' => !empty($results), 'duplicates' => $results]);
    exit;
}

// AJAX: E-Mail-Check
function handleCheckEmail(): void {
    header('Content-Type: application/json');
    $db = getDb();
    $email = trim($_GET['email'] ?? '');
    $excludeUid = (int)($_GET['exclude_uid'] ?? 0);

    if (empty($email)) { echo json_encode(['exists' => false]); exit; }

    // BC als erste Quelle: existiert der Kontakt/das Mitglied in Business Central?
    $bc = bcmlLookup($email, null);

    $sql = "SELECT uid, firstname, lastname FROM user WHERE email = :email";
    $params = [':email' => $email];
    if ($excludeUid > 0) { $sql .= " AND uid != :euid"; $params[':euid'] = $excludeUid; }
    $sql .= " LIMIT 1";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $result = $stmt->fetch();

    echo json_encode(['exists' => (bool)$result, 'user' => $result ?: null, 'bc' => $bc]);
    exit;
}

// AJAX: ID-Check
function handleCheckId(): void {
    header('Content-Type: application/json');
    $db = getDb();
    $id = (int)($_GET['id'] ?? 0);
    $excludeUid = (int)($_GET['exclude_uid'] ?? 0);

    if ($id <= 0) { echo json_encode(['exists' => false]); exit; }

    // BC als erste Quelle: existiert die Mitgliedsnummer (Contact 'no') in Business Central?
    $bc = bcmlLookup(null, (string)$id);

    $sql = "SELECT uid, firstname, lastname FROM user WHERE id = :id";
    $params = [':id' => $id];
    if ($excludeUid > 0) { $sql .= " AND uid != :euid"; $params[':euid'] = $excludeUid; }
    $sql .= " LIMIT 1";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $result = $stmt->fetch();

    echo json_encode(['exists' => (bool)$result, 'user' => $result ?: null, 'bc' => $bc]);
    exit;
}

// ============================================================
// HILFSFUNKTIONEN
// ============================================================

function getPostData(array &$errors): array {
    $fields = [
        'id', 'firstname', 'lastname', 'email', 'salutation', 'title',
        'street', 'streetno', 'zipcode', 'city', 'country',
        'streetneu', 'housenumberneu', 'zipcodeneu', 'cityneu', 'countryneu',
        'username', 'userid', 'status', 'role', 'newsletter',
        'source', 'name', 'protected_user', 'history'
    ];
    $data = [];
    foreach ($fields as $field) {
        if (isset($_POST[$field])) {
            if (!is_string($_POST[$field])) {
                $errors[] = $field . ': Text erforderlich.';
                continue;
            }
            $data[$field] = trim($_POST[$field]);
        }
    }
    return $data;
}

function sortUrl(string $field, string $currentSort, string $currentDir): string {
    $dir = ($field === $currentSort && $currentDir === 'ASC') ? 'DESC' : 'ASC';
    return "index.php?action=list&sort=$field&dir=$dir";
}

function sortIcon(string $field, string $currentSort, string $currentDir): string {
    if ($field !== $currentSort) return '<span class="text-muted ms-1">&updownarrow;</span>';
    return $currentDir === 'ASC'
        ? '<span class="text-primary ms-1">&uarr;</span>'
        : '<span class="text-primary ms-1">&darr;</span>';
}

function userStatusBadge(string $status): string {
    $isOk = strtolower(trim($status)) === 'ok';
    $cls  = $isOk ? 'bg-success bg-opacity-10 text-success' : 'bg-danger bg-opacity-10 text-danger';
    return '<span class="badge ' . $cls . ' badge-status">' . e($status) . '</span>';
}

// Erkennt Erfolg in smtp_response unabhängig vom Format:
// - "250 2.0.0 Ok ..."             (altes Format, direkter Code)
// - "user@example.com: 250 Ok ..."  (SmtpMailer/PHPMailer-Format mit Empfänger-Präfix)
// - Fehlerformat: "...: FEHLER: Erwartet 250, erhalten: 550 ..."
function smtpRespIsOk(string $resp): bool {
    return mailerSmtpCode($resp) === 250;
}

// ============================================================
// VIEWS / TEMPLATES
// ============================================================

// layoutStart() und layoutEnd() → layout.php

// ============================================================
// LOGIN
// ============================================================

function renderLogin(string $error): void {
    ?>
    <!DOCTYPE html>
    <html lang="de">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Login — Admin-Backend</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
        <style>
            body {
                background: linear-gradient(135deg, #C8001A 0%, #fff6f7 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                font-family: 'Lufthansa', 'Lufthansa Head', 'Segoe UI', system-ui, -apple-system, sans-serif;
            }
            .login-card {
                max-width: 420px;
                width: 100%;
                margin: 0 auto;
                border-radius: 16px;
                box-shadow: 0 20px 60px rgba(200,0,26,0.15);
                border: 1px solid #f3bfc5;
            }
            .bg-primary.bg-opacity-10 {
                background: #ffe5e8 !important;
            }
            .bi-shield-lock.text-primary {
                color: #C8001A !important;
            }
            .fw-bold, h4, .btn-primary {
                font-family: 'Lufthansa', 'Lufthansa Head', 'Segoe UI', system-ui, -apple-system, sans-serif;
            }
            .btn-primary {
                background: #C8001A;
                border-color: #C8001A;
            }
            .btn-primary:hover, .btn-primary:focus {
                background: #a71a2a;
                border-color: #a71a2a;
            }
            @font-face {
                font-family: 'Lufthansa';
                src: url('https://db.onlinewebfonts.com/t/7b2e2e2e2e2e2e2e2e2e2e2e2e2e2e2e.woff2') format('woff2');
                font-weight: 400;
                font-style: normal;
            }
            @font-face {
                font-family: 'Lufthansa';
                src: url('https://db.onlinewebfonts.com/t/7b2e2e2e2e2e2e2e2e2e2e2e2e2e2e2e.woff2') format('woff2');
                font-weight: 700;
                font-style: normal;
            }
        </style>
        </style>
    </head>
    <body>
        <div class="card login-card">
            <div class="card-body p-5">
                <div class="text-center mb-4">
                    <div class="bg-primary bg-opacity-10 d-inline-flex p-3 rounded-circle mb-3">
                        <i class="bi bi-shield-lock text-primary" style="font-size:2rem;"></i>
                    </div>
                    <h4 class="fw-bold">Admin-Backend</h4>
                    <p class="text-muted small">Bitte melden Sie sich an</p>
                </div>
                <?php if ($error): ?>
                <div class="alert alert-danger py-2"><small><?= e($error) ?></small></div>
                <?php endif; ?>
                <form method="POST" action="index.php?action=login">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Benutzername</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-person"></i></span>
                            <input type="text" name="username" class="form-control" required autofocus>
                        </div>
                    </div>
                    <div class="mb-4">
                        <label class="form-label small fw-semibold">Passwort</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-lock"></i></span>
                            <input type="password" name="password" class="form-control" required>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary w-100 py-2">
                        <i class="bi bi-box-arrow-in-right me-2"></i>Anmelden
                    </button>
                </form>
            </div>
        </div>
    </body>
    </html>
    <?php
}

// ============================================================
// HOME — MODUL-ÜBERSICHT
// ============================================================

/**
 * Branch + Commit dieses Adapter-Checkouts. Bevorzugt git-CLI, Fallback: .git-Dateien
 * (funktioniert auch ohne shell_exec/git, solange ein .git-Verzeichnis vorliegt).
 * @return array{ok:bool,branch:?string,commit:?string,subject:?string}
 */
function homeAdapterGit(): array {
    $root = __DIR__;
    $out  = ['ok' => false, 'branch' => null, 'commit' => null, 'subject' => null];

    if (function_exists('shell_exec')) {
        $cd = 'cd ' . escapeshellarg($root) . ' && ';
        $b  = @shell_exec($cd . 'git rev-parse --abbrev-ref HEAD 2>/dev/null');
        $c  = @shell_exec($cd . 'git rev-parse --short HEAD 2>/dev/null');
        $s  = @shell_exec($cd . 'git log -1 --format=%s 2>/dev/null');
        if ($b && $c) {
            return ['ok' => true, 'branch' => trim($b), 'commit' => trim($c), 'subject' => trim((string)$s) ?: null];
        }
    }

    $head = @file_get_contents($root . '/.git/HEAD');
    if ($head !== false) {
        $head = trim($head);
        if (str_starts_with($head, 'ref:')) {
            $ref    = trim(substr($head, 4));                       // refs/heads/xxx
            $branch = preg_replace('#^refs/heads/#', '', $ref);
            $commit = @file_get_contents($root . '/.git/' . $ref);
            if ($commit === false) {                               // packed-refs
                $packed = @file_get_contents($root . '/.git/packed-refs');
                if ($packed && preg_match('/^([0-9a-f]{40})\s+' . preg_quote($ref, '/') . '$/m', $packed, $mm)) {
                    $commit = $mm[1];
                }
            }
            if ($commit) return ['ok' => true, 'branch' => $branch, 'commit' => substr(trim($commit), 0, 7), 'subject' => null];
        } elseif (preg_match('/^[0-9a-f]{40}$/', $head)) {
            return ['ok' => true, 'branch' => '(detached)', 'commit' => substr($head, 0, 7), 'subject' => null];
        }
    }
    return $out;
}

/**
 * AJAX: Version (Branch/Commit) des Drupal-Servers über DRUPAL_VERSION_URL (serverseitig
 * per curl, 60s gecacht). Erwartet vom Endpunkt JSON {branch, commit}.
 */
function handleDrupalVersion(): void {
    header('Content-Type: application/json');
    requireLogin();

    $url = trim((string)env('DRUPAL_VERSION_URL', ''));
    if ($url === '') { echo json_encode(['ok' => false, 'error' => 'DRUPAL_VERSION_URL nicht konfiguriert']); exit; }

    $cacheFile = __DIR__ . '/data/drupal_version_cache.json';
    if (is_readable($cacheFile) && (time() - filemtime($cacheFile) < 60)) {
        $c = json_decode((string)file_get_contents($cacheFile), true);
        if (is_array($c)) { echo json_encode($c); exit; }
    }

    $res = ['ok' => false, 'branch' => null, 'commit' => null, 'error' => null];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        if ($body !== false && $code >= 200 && $code < 300) {
            $j = json_decode((string)$body, true);
            if (is_array($j) && (isset($j['commit']) || isset($j['branch']))) {
                $res = ['ok' => true, 'branch' => $j['branch'] ?? null, 'commit' => $j['commit'] ?? null, 'error' => null];
            } else {
                $res['error'] = 'Ungültige Antwort vom Drupal-Endpunkt';
            }
        } else {
            $res['error'] = $cerr !== '' ? $cerr : ('HTTP ' . $code);
        }
    } else {
        $res['error'] = 'curl nicht verfügbar';
    }

    @mkdir(dirname($cacheFile), 0775, true);
    @file_put_contents($cacheFile, json_encode($res), LOCK_EX);
    echo json_encode($res);
    exit;
}

/** Status-Panel der Start-Seite: Subsystem-Ampeln, Git-Versionsstände, Mailer-Live-Feed. */
function renderHomeStatusPanel(array $adapterGit, array $mailSeed): void {
    $isAdmin = isAdmin();
    $core = ['db'=>'Datenbank','mailer'=>'Mailer','frb'=>'FundraisingBox','bc'=>'Business Central','ssl'=>'SSL','smoke'=>'Smoke-Tests'];
    $kpi    = $mailSeed['kpi'] ?? ['today'=>0,'week'=>0,'month'=>0,'total'=>0];
    $spark  = $mailSeed['spark'] ?? [0,0,0,0,0];
    $lastTs = $mailSeed['lastTs'] ?? null;
    $lastRel = '';
    if ($lastTs) {
        $d = time() - strtotime((string)$lastTs);
        $lastRel = $d < 60 ? 'gerade eben' : ($d < 3600 ? 'vor '.floor($d/60).' Min.' : ($d < 86400 ? 'vor '.floor($d/3600).' Std.' : date('d.m. H:i', strtotime((string)$lastTs))));
    }
    ?>
    <style>
    .home-panel .card-header { padding:.5rem .9rem; }
    .home-ampel-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:.5rem .9rem; }
    .home-ampel { display:flex; align-items:center; gap:.55rem; padding:.4rem .2rem; }
    .home-ampel .lbl { font-size:.88rem; font-weight:600; color:#1e293b; }
    .home-ampel .val { font-size:.75rem; margin-left:auto; }
    .dot { display:inline-block; width:11px; height:11px; border-radius:50%; background:#cbd5e1; flex-shrink:0; }
    .dot-ok { background:#22c55e; } .dot-warn { background:#f59e0b; }
    .dot-crit { background:#ef4444; animation:homepulse 1.3s ease-in-out infinite; } .dot-unknown { background:#94a3b8; }
    @keyframes homepulse { 0%,100%{opacity:1;} 50%{opacity:.3;} }
    .home-ver-row { display:flex; align-items:center; justify-content:space-between; padding:.5rem 0; border-bottom:1px solid #f1f3f5; }
    .home-ver-row:last-child { border-bottom:0; }
    .home-ver-name { font-weight:600; font-size:.9rem; color:#334155; display:inline-flex; align-items:center; gap:.45rem; }
    .home-branch { background:#eef2ff; color:#4338ca; border-radius:6px; padding:.05rem .45rem; font-size:.78rem; font-weight:600; }
    .home-ver-val code { font-size:.8rem; color:#475569; }
    .home-lm-tile { padding:.35rem 0; }
    .home-lm-tile .num { font-size:1.5rem; font-weight:700; line-height:1; }
    .home-lm-tile .cap { font-size:.72rem; color:#8a9099; margin-top:.2rem; }
    .home-lm-tile .sub { font-size:.68rem; color:#9aa0a8; margin-top:.15rem; }
    .home-spark { display:flex; align-items:flex-end; justify-content:center; gap:2px; height:20px; margin-top:.35rem; }
    .home-spark > div { width:8px; border-radius:2px; background:#2563eb; }
    </style>

    <div class="home-panel">
    <div class="row g-3">
        <!-- Systemstatus -->
        <div class="col-12 col-lg-7">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span class="fw-semibold small"><i class="bi bi-activity me-1 text-primary"></i>Systemstatus
                        <span id="home-health-overall" class="badge bg-secondary ms-1" style="font-size:.68rem;">…</span></span>
                    <?php if ($isAdmin): ?><a href="monitor.php" class="btn btn-sm btn-outline-primary py-0" style="font-size:.78rem;"><i class="bi bi-arrow-right me-1"></i>Monitoring</a><?php endif; ?>
                </div>
                <div class="card-body py-2">
                    <div class="home-ampel-grid" id="home-ampeln">
                        <?php foreach ($core as $k => $label): ?>
                        <div class="home-ampel" id="home-amp-<?= e($k) ?>">
                            <span class="dot dot-unknown"></span>
                            <span class="lbl"><?= e($label) ?></span>
                            <span class="val text-muted">…</span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!$isAdmin): ?><div class="text-muted small mt-2"><i class="bi bi-lock me-1"></i>Detaillierte Ampeln nur für Admins.</div><?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Versionsstände -->
        <div class="col-12 col-lg-5">
            <div class="card h-100">
                <div class="card-header"><span class="fw-semibold small"><i class="bi bi-git me-1 text-primary"></i>Versionsstände</span></div>
                <div class="card-body py-2">
                    <div class="home-ver-row">
                        <span class="home-ver-name"><i class="bi bi-hdd-network"></i>Adapter</span>
                        <span class="home-ver-val">
                            <?php if ($adapterGit['ok']): ?>
                                <span class="home-branch"><?= e((string)$adapterGit['branch']) ?></span>
                                <code title="<?= e((string)($adapterGit['subject'] ?? '')) ?>"><?= e((string)$adapterGit['commit']) ?></code>
                            <?php else: ?><span class="text-muted">unbekannt</span><?php endif; ?>
                        </span>
                    </div>
                    <div class="home-ver-row">
                        <span class="home-ver-name"><i class="bi bi-globe2"></i>Drupal-Server</span>
                        <span class="home-ver-val" id="home-drupal-ver"><span class="text-muted">lädt …</span></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if (hasModule('mailer')): ?>
    <!-- Mailer — Live-Monitor (KPI-Übersicht) -->
    <div class="card mt-3">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small"><i class="bi bi-speedometer2 me-1 text-primary"></i>Mailer — Live-Monitor
                <span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#22c55e;vertical-align:middle;margin-left:5px;animation:dashpulse 1.4s ease-in-out infinite;"></span></span>
            <a href="mailer_monitor.php" class="btn btn-sm btn-outline-primary py-0" style="font-size:.8rem;"><i class="bi bi-arrow-right me-1"></i>Vollansicht</a>
        </div>
        <div class="card-body py-2">
            <div class="row g-2 text-center">
                <div class="col-6 col-md-3"><div class="home-lm-tile">
                    <div class="num text-primary" id="home-kpi-today"><?= (int)$kpi['today'] ?></div>
                    <div class="cap"><i class="bi bi-calendar-day me-1"></i>Heute</div>
                    <?php $max5 = max(1, max($spark)); ?>
                    <div class="home-spark">
                        <?php foreach ($spark as $i => $v): $hgt = max(2, (int)round(($v / $max5) * 18)); $op = 0.3 + ($i / 5) * 0.7; ?>
                            <div style="height:<?= $hgt ?>px;opacity:<?= $op ?>;" title="<?= (int)$v ?> Mails"></div>
                        <?php endforeach; ?>
                    </div>
                </div></div>
                <div class="col-6 col-md-3"><div class="home-lm-tile">
                    <div class="num text-info"><?= number_format($kpi['week'], 0, ',', '.') ?></div>
                    <div class="cap"><i class="bi bi-calendar-week me-1"></i>7 Tage</div>
                    <div class="sub">Ø <?= $kpi['week'] > 0 ? number_format($kpi['week'] / 7, 1, ',', '.') : '0' ?>/Tag</div>
                </div></div>
                <div class="col-6 col-md-3"><div class="home-lm-tile">
                    <div class="num text-success"><?= number_format($kpi['month'], 0, ',', '.') ?></div>
                    <div class="cap"><i class="bi bi-calendar-month me-1"></i>30 Tage</div>
                    <div class="sub">Ø <?= $kpi['month'] > 0 ? number_format($kpi['month'] / 30, 1, ',', '.') : '0' ?>/Tag</div>
                </div></div>
                <div class="col-6 col-md-3"><div class="home-lm-tile">
                    <div class="num text-secondary"><?= number_format($kpi['total'], 0, ',', '.') ?></div>
                    <div class="cap"><i class="bi bi-envelope-fill me-1"></i>Gesamt</div>
                    <?php if ($lastRel !== ''): ?><div class="sub">Letzte: <?= e($lastRel) ?></div><?php endif; ?>
                </div></div>
            </div>
        </div>
    </div>

    <!-- Mailer Live-Feed (Mail-Animation) -->
    <div class="card mt-3">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small">
                <i class="bi bi-envelope-fill me-1 text-primary"></i>Mailer
                <span id="home-live-dot" style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#22c55e;vertical-align:middle;margin-left:5px;animation:dashpulse 1.4s ease-in-out infinite;"></span>
                <span id="home-mail-today" class="badge bg-primary bg-opacity-10 text-primary ms-1" style="font-size:.7rem;<?= $mailSeed['mailerToday'] > 0 ? '' : 'display:none;' ?>"><?= (int)$mailSeed['mailerToday'] ?> heute</span>
            </span>
            <a href="mailer_monitor.php" class="btn btn-sm btn-outline-primary py-0" style="font-size:.8rem;"><i class="bi bi-arrow-right me-1"></i>Vollansicht</a>
        </div>
        <div style="max-height:280px;overflow-y:auto;">
        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
            <thead class="table-light sticky-top"><tr>
                <th class="ps-3" style="width:100px;">Zeit</th><th style="width:80px;">Typ</th><th>Empfänger</th><th>Betreff</th>
            </tr></thead>
            <tbody id="home-mail-body">
            <?php if (empty($mailSeed['recentMails'])): ?>
                <tr><td colspan="4" class="text-center text-muted py-3 ps-3">Noch keine Mails.</td></tr>
            <?php else: foreach ($mailSeed['recentMails'] as $m):
                $cat = (function(string $s): string {
                    if (str_contains($s, 'Spende')) return 'spende';
                    if (str_contains($s, 'Mitgliedschaft')) return 'mitglied';
                    if (str_contains($s, 'Admin-Backend')) return 'admin';
                    return 'sonstige';
                })((string)$m['subject']);
                $badgeCls = match($cat) { 'spende'=>'bg-success bg-opacity-10 text-success','mitglied'=>'bg-primary bg-opacity-10 text-primary','admin'=>'bg-secondary bg-opacity-10 text-secondary', default=>'bg-light text-muted' };
                $badgeLabel = match($cat) { 'spende'=>'Spende','mitglied'=>'Mitglied','admin'=>'Admin', default=>'Sonstige' };
                $local = explode('@', (string)$m['address'])[0] ?? $m['address'];
                $domain = explode('@', (string)$m['address'])[1] ?? '';
                $len = mb_strlen($local);
                $masked = $len > 2 ? mb_substr($local,0,2).str_repeat('•',max(1,$len-3)).mb_substr($local,-1).'@'.$domain : (string)$m['address'];
                $diff = time() - strtotime((string)$m['timestamp']);
            ?>
                <tr data-id="<?= (int)$m['id'] ?>" data-cat="<?= e($cat) ?>">
                    <td class="ps-3 text-muted text-nowrap" title="<?= e((string)$m['timestamp']) ?>"><?php
                        if ($diff < 60) echo 'gerade eben'; elseif ($diff < 3600) echo 'vor '.floor($diff/60).' Min.';
                        elseif ($diff < 86400) echo 'vor '.floor($diff/3600).' Std.'; else echo date('d.m. H:i', strtotime((string)$m['timestamp']));
                    ?></td>
                    <td><span class="badge <?= $badgeCls ?>" style="font-size:.7rem;"><?= $badgeLabel ?></span></td>
                    <td class="text-truncate" style="max-width:160px;" title="<?= e((string)$m['address']) ?>"><?= e($masked) ?></td>
                    <td class="text-truncate" style="max-width:240px;" title="<?= e((string)$m['subject']) ?>"><?= e((string)$m['subject']) ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
        </div>
    </div>
    <style>
    @keyframes dashpulse { 0%,100%{opacity:1;transform:scale(1);} 50%{opacity:.35;transform:scale(1.55);} }
    @keyframes dash-slide-in { from{opacity:0;background:#dbeafe;} to{opacity:1;background:transparent;} }
    .dash-row-new { animation:dash-slide-in .7s ease-out forwards; }
    </style>
    <?php endif; ?>
    </div>

    <script>
    (function () {
        function esc(s){ return String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }

        // ── Subsystem-Ampeln aus monitor.php?action=health ──
        (function () {
            const CORE = ['db','mailer','frb','bc','ssl','smoke'];
            const WORD = { ok:'OK', warn:'Warnung', crit:'Kritisch', unknown:'—' };
            const OVL  = { ok:'bg-success', warn:'bg-warning text-dark', crit:'bg-danger', unknown:'bg-secondary' };
            const OVLW = { ok:'Alles OK', warn:'Warnungen', crit:'Kritisch', unknown:'unbekannt' };
            fetch('monitor.php?action=health', { credentials:'same-origin' })
                .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(h => {
                    const ov = h.overall || 'unknown';
                    const ob = document.getElementById('home-health-overall');
                    if (ob) { ob.className = 'badge ms-1 ' + (OVL[ov] || OVL.unknown); ob.textContent = OVLW[ov] || ov; }
                    const tiles = h.tiles || {};
                    CORE.forEach(k => {
                        const el = document.getElementById('home-amp-' + k); if (!el) return;
                        const st = (tiles[k] && tiles[k].status) ? tiles[k].status : 'unknown';
                        el.querySelector('.dot').className = 'dot dot-' + st;
                        const v = el.querySelector('.val');
                        v.textContent = WORD[st] || st;
                        v.className = 'val ' + (st === 'crit' ? 'text-danger' : st === 'warn' ? 'text-warning' : st === 'ok' ? 'text-success' : 'text-muted');
                    });
                })
                .catch(() => {
                    const ob = document.getElementById('home-health-overall');
                    if (ob) { ob.className = 'badge bg-secondary ms-1'; ob.textContent = 'n/v'; }
                    document.querySelectorAll('#home-ampeln .val').forEach(v => { v.textContent = '—'; });
                });
        })();

        // ── Drupal-Version aus index.php?action=drupal_version ──
        (function () {
            const el = document.getElementById('home-drupal-ver'); if (!el) return;
            fetch('index.php?action=drupal_version', { credentials:'same-origin' })
                .then(r => r.json())
                .then(d => {
                    if (d && d.ok) {
                        el.innerHTML = '<span class="home-branch">' + esc(d.branch || '?') + '</span> <code>' + esc(String(d.commit || '').slice(0,7)) + '</code>';
                    } else {
                        el.innerHTML = '<span class="text-muted" title="' + esc((d && d.error) || '') + '">nicht verfügbar</span>';
                    }
                })
                .catch(() => { el.innerHTML = '<span class="text-muted">nicht verfügbar</span>'; });
        })();

        // ── Mailer Live-Feed (Polling) ──
        (function () {
            const body = document.getElementById('home-mail-body'); if (!body) return;
            let maxId = <?= (int)$mailSeed['maxMailerId'] ?>;
            function catOf(s){ if(s.includes('Spende'))return'spende'; if(s.includes('Mitgliedschaft'))return'mitglied'; if(s.includes('Admin-Backend'))return'admin'; return'sonstige'; }
            function catBadge(s){ const c=catOf(s); const cls={spende:'bg-success bg-opacity-10 text-success',mitglied:'bg-primary bg-opacity-10 text-primary',admin:'bg-secondary bg-opacity-10 text-secondary'}[c]??'bg-light text-muted'; const l={spende:'Spende',mitglied:'Mitglied',admin:'Admin'}[c]??'Sonstige'; return '<span class="badge '+cls+'" style="font-size:.7rem;">'+l+'</span>'; }
            function maskEmail(e){ const [l,d]=e.split('@'); if(!d||l.length<=2)return e; return l.slice(0,2)+'•'.repeat(Math.max(1,l.length-3))+l.slice(-1)+'@'+d; }
            function relTime(ts){ const df=(Date.now()-new Date(ts).getTime())/1000; if(df<60)return'gerade eben'; if(df<3600)return'vor '+Math.floor(df/60)+' Min.'; if(df<86400)return'vor '+Math.floor(df/3600)+' Std.'; return new Date(ts).toLocaleString('de-DE',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}); }
            async function poll(){
                try {
                    const res = await fetch('mailer_monitor.php?action=feed&since_id='+maxId+'&limit=10', { credentials:'same-origin' });
                    const data = await res.json();
                    if (!data.ok || !data.rows.length) return;
                    const empty = body.querySelector('td[colspan]'); if (empty) empty.closest('tr').remove();
                    data.rows.forEach(m => {
                        const tr = document.createElement('tr');
                        tr.dataset.id = m.id; tr.dataset.cat = catOf(m.subject); tr.classList.add('dash-row-new');
                        tr.innerHTML = '<td class="ps-3 text-muted text-nowrap" title="'+esc(m.timestamp)+'">'+relTime(m.timestamp)+'</td>'
                            + '<td>'+catBadge(m.subject)+'</td>'
                            + '<td class="text-truncate" style="max-width:160px;" title="'+esc(m.address)+'">'+maskEmail(m.address)+'</td>'
                            + '<td class="text-truncate" style="max-width:240px;" title="'+esc(m.subject)+'">'+esc(m.subject)+'</td>';
                        body.prepend(tr);
                    });
                    maxId = data.max_id;
                    const badge = document.getElementById('home-mail-today');
                    if (badge) { const cur = parseInt(badge.textContent) || 0; badge.textContent = (cur + data.rows.length) + ' heute'; badge.style.display = ''; }
                    const kpiToday = document.getElementById('home-kpi-today');
                    if (kpiToday) { kpiToday.textContent = (parseInt(kpiToday.textContent) || 0) + data.rows.length; }
                    const rows = body.querySelectorAll('tr'); for (let i = 20; i < rows.length; i++) rows[i].remove();
                } catch (e) { const dot = document.getElementById('home-live-dot'); if (dot) dot.style.background = '#ef4444'; }
            }
            setInterval(poll, 5000);
            setInterval(() => { document.querySelectorAll('#home-mail-body td[title]').forEach(td => { const ts = td.getAttribute('title'); if (ts && ts.match(/^\d{4}-/)) td.textContent = relTime(ts); }); }, 60000);
        })();
    })();
    </script>
    <?php
}

/**
 * Zustellwege als statisches Architektur-Diagramm (PHP-generiertes SVG):
 * Mail-Quellen (Warenkorb, Sprechstunde, …) → zentraler Mailer → Postfach.
 * Hub-and-Spoke; zeigt die Wege durchs System, keine Mengen.
 */
function renderMailFlowTopology(string $lastAddress = ''): void {
    $sources = [
        ['Warenkorb',      'Bestellung · Website', '#3b82f6'],
        ['Sprechstunde',   'Beratung · Cron',      '#14b8a6'],
        ['Mitgliedschaft', 'Antrag · Website',     '#22c55e'],
        ['Passwort',       'Login · Website',      '#f59e0b'],
        ['Admin-Backend',  'Benachrichtigung',     '#334155'],
    ];
    $W = 1050; $H = 440;
    $cardX = 40; $cardW = 240; $cardH = 62; $top = 22;
    $n = count($sources);
    $gap = $n > 1 ? ($H - 2 * $top - $n * $cardH) / ($n - 1) : 0;
    $mailX = 425; $mailW = 150; $mailH = 84; $mailY = ($H - $mailH) / 2;
    $recX = 758;  $recW = 262;

    $x0 = $cardX + $cardW;    // rechte Kante der Quellenkarten
    $x1 = $mailX;             // linke Kante des Mailers
    $xm = ($x0 + $x1) / 2;

    $links = ''; $cards = '';
    foreach ($sources as $i => [$title, $sub, $color]) {
        $y  = $top + $i * ($cardH + $gap);
        $cy = $y + $cardH / 2;
        $y1 = $mailY + $mailH * (($i + 1) / ($n + 1));   // fächert an der Mailer-Kante ein
        $links .= sprintf('<path d="M%.1f %.1f C%.1f %.1f %.1f %.1f %.1f %.1f" fill="none" stroke="%s" stroke-opacity="0.5" stroke-width="2.5"/>',
            $x0, $cy, $xm, $cy, $xm, $y1, $x1, $y1, $color);
        $cards .= sprintf(
            '<g filter="url(#mfSh)">'
          . '<rect x="%d" y="%.1f" width="%d" height="%d" rx="12" fill="#ffffff" stroke="#e9ecef"/>'
          . '<rect x="%d" y="%.1f" width="5" height="%d" rx="2.5" fill="%s"/>'
          . '<text x="%d" y="%.1f" font-size="15" font-weight="700" fill="#1e293b">%s</text>'
          . '<text x="%d" y="%.1f" font-size="11" fill="#94a3b8">%s</text>'
          . '</g>',
            $cardX, $y, $cardW, $cardH,
            $cardX + 8, $y + 10, $cardH - 20, $color,
            $cardX + 24, $y + 27, e($title),
            $cardX + 24, $y + 45, e($sub));
    }

    $mcx = $mailX + $mailW / 2;
    $rcy = $mailY + $mailH / 2;            // vertikale Mitte (220)
    $ex  = $recX + 22; $ey = $rcy - 12;    // Briefsymbol-Ecke

    $svg  = '<div style="overflow-x:auto"><svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" style="max-width:' . $W . 'px;min-width:660px" font-family="system-ui,-apple-system,sans-serif">';
    $svg .= '<defs>'
          . '<linearGradient id="mfMailer" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3b82f6"/><stop offset="1" stop-color="#4338ca"/></linearGradient>'
          . '<filter id="mfSh" x="-20%" y="-40%" width="140%" height="180%"><feDropShadow dx="0" dy="2" stdDeviation="3" flood-color="#0f172a" flood-opacity="0.10"/></filter>'
          . '<marker id="mfArr" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path d="M0 0 L10 5 L0 10 z" fill="#3b82f6"/></marker>'
          . '</defs>';
    $svg .= $links . $cards;
    // Mailer (Zentrum)
    $svg .= sprintf('<g filter="url(#mfSh)"><rect x="%d" y="%.1f" width="%d" height="%d" rx="16" fill="url(#mfMailer)"/>'
          . '<text x="%.1f" y="%.1f" text-anchor="middle" font-size="18" font-weight="800" letter-spacing="1.5" fill="#ffffff">MAILER</text>'
          . '<text x="%.1f" y="%.1f" text-anchor="middle" font-size="11" fill="#dbeafe">core · DhsMailer</text></g>',
            $mailX, $mailY, $mailW, $mailH, $mcx, $mailY + 38, $mcx, $mailY + 58);
    // Pfeil Mailer → Empfänger
    $svg .= sprintf('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="#3b82f6" stroke-width="2.5" marker-end="url(#mfArr)"/>',
            $mailX + $mailW, $rcy, $recX - 8, $rcy);
    // Empfänger / Postfach — Titel = letzte E-Mail-Adresse (sonst „Empfänger")
    $recTitle = $lastAddress !== '' ? mb_strimwidth($lastAddress, 0, 30, '…', 'UTF-8') : 'Empfänger';
    $recFont  = $lastAddress !== '' ? '12.5' : '15';
    $tip      = $lastAddress !== '' ? '<title>' . e($lastAddress) . '</title>' : '';
    $svg .= sprintf('<g filter="url(#mfSh)">%s<rect x="%d" y="%.1f" width="%d" height="%d" rx="14" fill="#ffffff" stroke="#e9ecef"/>'
          . '<rect x="%d" y="%.1f" width="34" height="24" rx="3" fill="#eff6ff" stroke="#3b82f6" stroke-width="2"/>'
          . '<path d="M%d %.1f L%d %.1f L%d %.1f" fill="none" stroke="#3b82f6" stroke-width="2"/>'
          . '<text x="%d" y="%.1f" font-size="%s" font-weight="700" fill="#1e293b">%s</text>'
          . '<text x="%d" y="%.1f" font-size="11" fill="#94a3b8">Postfach</text></g>',
            $tip,
            $recX, $mailY, $recW, $mailH,
            $ex, $ey,
            $ex, $ey, $ex + 17, $ey + 13, $ex + 34, $ey,
            $recX + 70, $rcy - 4, $recFont, e($recTitle),
            $recX + 70, $rcy + 14);
    $svg .= '</svg></div>';
    echo $svg;
}

function renderHome(): void {
    layoutStart('Start', 'home');
    $name = trim(($_SESSION['admin_user'] ?? 'Admin'));

    // ── Server-seitige Daten fürs Status-Panel ──
    $adapterGit = homeAdapterGit();
    $mailSeed   = [
        'recentMails' => [], 'mailerToday' => 0, 'maxMailerId' => 0,
        'kpi' => ['today' => 0, 'week' => 0, 'month' => 0, 'total' => 0], 'lastTs' => null, 'spark' => [0,0,0,0,0],
    ];
    $lastMailAddr = '';   // letzte Empfängeradresse für das Zustellwege-Diagramm
    if (hasModule('mailer')) {
        try {
            $db = getDb();
            // KPIs für den Live-Monitor (analog mailer_monitor.php)
            $krow = $db->query("
                SELECT SUM(DATE(timestamp)=CURDATE())                    AS today,
                       SUM(timestamp >= DATE_SUB(NOW(), INTERVAL 7  DAY)) AS week,
                       SUM(timestamp >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS month,
                       COUNT(*)                                           AS total,
                       MAX(timestamp)                                     AS lastts,
                       COALESCE(MAX(id),0)                                AS maxid
                FROM mailer
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
            $mailSeed['kpi'] = [
                'today' => (int)($krow['today'] ?? 0), 'week'  => (int)($krow['week']  ?? 0),
                'month' => (int)($krow['month'] ?? 0), 'total' => (int)($krow['total'] ?? 0),
            ];
            $mailSeed['mailerToday'] = $mailSeed['kpi']['today'];
            $mailSeed['maxMailerId'] = (int)($krow['maxid'] ?? 0);
            $mailSeed['lastTs']      = $krow['lastts'] ?? null;

            // Sparkline: Mails der letzten 5 Tage
            $byDay = [];
            foreach ($db->query("SELECT DATE(timestamp) d, COUNT(*) c FROM mailer WHERE timestamp >= DATE_SUB(CURDATE(), INTERVAL 4 DAY) GROUP BY DATE(timestamp)") as $r) {
                $byDay[$r['d']] = (int)$r['c'];
            }
            for ($i = 4; $i >= 0; $i--) { $mailSeed['spark'][4 - $i] = $byDay[date('Y-m-d', strtotime("-$i day"))] ?? 0; }

            $st = $db->query("SELECT id, timestamp, address, subject FROM mailer ORDER BY id DESC LIMIT 10");
            $mailSeed['recentMails'] = $st->fetchAll(PDO::FETCH_ASSOC);
            $lastMailAddr = (string)($mailSeed['recentMails'][0]['address'] ?? '');
        } catch (Throwable $e) { /* Panel bleibt leer, Seite lädt trotzdem */ }
    }
    ?>
    <div class="mb-4">
        <h5 class="fw-bold mb-1">Willkommen, <?= e($name) ?></h5>
        <p class="text-muted mb-0">Status-Übersicht der wichtigsten Systeme.</p>
    </div>

    <?php renderHomeStatusPanel($adapterGit, $mailSeed); ?>

    <div class="card border-0 shadow-sm mt-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                <h6 class="fw-bold mb-0"><i class="bi bi-diagram-3 me-1 text-primary"></i>Zustellwege — von der Quelle bis ins Postfach</h6>
                <span class="d-inline-flex align-items-center gap-1 small" style="color:#16a34a;font-weight:500;">
                    <span style="width:8px;height:8px;border-radius:50%;background:#22c55e;display:inline-block;"></span>live &amp; automatisch
                </span>
            </div>
            <?php renderMailFlowTopology($lastMailAddr ?? ''); ?>
        </div>
    </div>

    <div class="mb-2 mt-4"><span class="text-muted small text-uppercase fw-semibold" style="letter-spacing:.05em;">Module</span></div>

    <div class="row g-4">

        <?php if (hasModule('mitglieder')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="history.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(99,102,241,.1);color:#6366f1;">
                    <i class="bi bi-clock-history"></i>
                </div>
                <div class="tile-title">Mitglieds-Historie</div>
                <div class="tile-desc">Chronologische Änderungshistorie eines Mitglieds über alle Snapshot-Tabellen.</div>
            </a>
        </div>
        <div class="col-sm-6 col-lg-4">
            <a href="index.php?action=dashboard" class="module-tile">
                <div class="tile-icon bg-primary bg-opacity-10 text-primary mx-auto">
                    <i class="bi bi-people-fill"></i>
                </div>
                <div class="tile-title">Mitglieder</div>
                <div class="tile-desc">Mitgliederverwaltung, Suche, Anlage und Export aller Mitgliedsdaten.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('bestellungen')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="bestellungen.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(234,88,12,.08);color:#ea580c;">
                    <i class="bi bi-cart-fill"></i>
                </div>
                <div class="tile-title">Bestellungen</div>
                <div class="tile-desc">Bestellungen aus dem KIS-System einsehen, suchen und Navision-Übertragungsstatus prüfen.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (isAdmin() || hasModule('beauftragte')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="beauftragte.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(14,165,233,.08);color:#0ea5e9;">
                    <i class="bi bi-person-badge"></i>
                </div>
                <div class="tile-title">Beauftragte</div>
                <div class="tile-desc">Beauftragte verwalten, suchen und Stammdaten aus der BA-Tabelle bearbeiten.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (isAdmin() || hasModule('aktionspartner')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="aktionspartner.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(16,185,129,.08);color:#10b981;">
                    <i class="bi bi-people-fill"></i>
                </div>
                <div class="tile-title">Aktionspartner</div>
                <div class="tile-desc">Aktionspartner verwalten, suchen und Stammdaten aus der AP-Tabelle bearbeiten.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('kis')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="kis.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(220,38,38,0.08);color:#dc2626;">
                    <i class="bi bi-database-fill"></i>
                </div>
                <div class="tile-title">KIS</div>
                <div class="tile-desc">Mitgliederliste aus dem KIS-System anzeigen und durchsuchen.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('sprechstunde')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="sprechstunde.php" class="module-tile">
                <div class="tile-icon bg-success bg-opacity-10 text-success mx-auto">
                    <i class="bi bi-chat-dots-fill"></i>
                </div>
                <div class="tile-title">Sprechstunde</div>
                <div class="tile-desc">Medizinische Beratungsanfragen annehmen, beantworten und verwalten.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('epaper')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="epaper.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(200,0,26,.08);color:#C8001A;">
                    <i class="bi bi-file-earmark-richtext-fill"></i>
                </div>
                <div class="tile-title">ePaper</div>
                <div class="tile-desc">ePaper-Versionen hochladen, verwalten und freigeben.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('reporting')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="reporting.php" class="module-tile">
                <div class="tile-icon bg-warning bg-opacity-10 text-warning mx-auto">
                    <i class="bi bi-bar-chart-line-fill"></i>
                </div>
                <div class="tile-title">Reporting</div>
                <div class="tile-desc">Auswertungen, Statistiken und Berichte über Mitglieder und Aktivitäten.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('newsletter')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="newsletter.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(200,0,26,.08);color:#C8001A;">
                    <i class="bi bi-envelope-open-fill"></i>
                </div>
                <div class="tile-title">Newsletter-Analyse</div>
                <div class="tile-desc">Monatliche Abmeldungen auswerten und mit Newsletteraussendungen korrelieren.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('fundraisingbox')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="fundraisingbox.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(13,202,240,0.10);color:#0dcaf0;">
                    <i class="bi bi-cash-coin"></i>
                </div>
                <div class="tile-title">FundraisingBox</div>
                <div class="tile-desc">Transaktionen synchronisieren, Spenden und Mitgliedschaften verwalten und abgleichen.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('bc')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="bc_contacts.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(59,130,246,0.10);color:#2563eb;">
                    <i class="bi bi-address-book-fill"></i>
                </div>
                <div class="tile-title">Business Central</div>
                <div class="tile-desc">BC-Daten durchsuchen, synchronisieren und Street-Directory-Lookups prüfen.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (hasModule('address_database')): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="address_database.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(59,130,246,0.10);color:#2563eb;">
                    <i class="bi bi-database"></i>
                </div>
                <div class="tile-title">Adressdatenbank</div>
                <div class="tile-desc">Lokaler BC-Adressbestand mit Vollimport, stündlichem Delta und täglichem Löschabgleich.</div>
            </a>
        </div>
        <?php endif; ?>

        <?php if (isAdmin()): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="users.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(15,23,42,0.07);color:#0f172a;">
                    <i class="bi bi-shield-person-fill"></i>
                </div>
                <div class="tile-title">Benutzerverwaltung</div>
                <div class="tile-desc">App-Nutzer anlegen, Rollen und Modulzugänge verwalten.</div>
            </a>
        </div>

        <?php
        $cronSum = getCronJobSummary();
        $cOk      = $cronSum['counts']['OK']      ?? 0;
        $cWarn    = $cronSum['counts']['WARN']     ?? 0;
        $cError   = $cronSum['counts']['ERROR']    ?? 0;
        $cStale   = $cronSum['counts']['STALE']    ?? 0;
        $cMissing = $cronSum['counts']['MISSING']  ?? 0;
        $cronBad  = $cError + $cMissing;
        $tileColor = $cronBad > 0 ? '#dc2626' : ($cWarn + $cStale > 0 ? '#ca8a04' : '#16a34a');
        $tileBg    = $cronBad > 0 ? 'rgba(220,38,38,0.08)' : ($cWarn + $cStale > 0 ? 'rgba(202,138,4,0.08)' : 'rgba(22,163,74,0.08)');
        $tileIcon  = $cronBad > 0 ? 'bi-exclamation-octagon-fill' : ($cWarn + $cStale > 0 ? 'bi-exclamation-triangle-fill' : 'bi-check2-circle');
        ?>
        <div class="col-sm-6 col-lg-4">
            <a href="cron.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:<?= $tileBg ?>;color:<?= $tileColor ?>;">
                    <i class="bi <?= $tileIcon ?>"></i>
                </div>
                <div class="tile-title">CRON-Status</div>
                <?php if ($cronSum): ?>
                <div class="tile-desc d-flex justify-content-center gap-2 flex-wrap mt-1">
                    <?php if ($cError):   ?><span class="badge bg-danger"><?= $cError ?> ERROR</span><?php endif; ?>
                    <?php if ($cMissing): ?><span class="badge bg-dark"><?= $cMissing ?> MISSING</span><?php endif; ?>
                    <?php if ($cWarn):    ?><span class="badge bg-warning text-dark"><?= $cWarn ?> WARN</span><?php endif; ?>
                    <?php if ($cStale):   ?><span class="badge bg-secondary"><?= $cStale ?> STALE</span><?php endif; ?>
                    <?php if ($cOk):      ?><span class="badge bg-success bg-opacity-75"><?= $cOk ?> OK</span><?php endif; ?>
                </div>
                <div class="tile-desc mt-1" style="font-size:11px;">
                    Stand: <?= $cronSum['generated_at'] ? date('d.m. H:i', strtotime($cronSum['generated_at'])) : '—' ?>
                </div>
                <?php else: ?>
                <div class="tile-desc">Cron-Jobs überwachen und Logs auswerten.</div>
                <?php endif; ?>
            </a>
        </div>

        <div class="col-sm-6 col-lg-4">
            <a href="logbook.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(99,102,241,.08);color:#6366f1;">
                    <i class="bi bi-journal-text"></i>
                </div>
                <div class="tile-title">Logbook</div>
                <div class="tile-desc">Systemprotokolle nach Job und Meldung durchsuchen und auswerten.</div>
            </a>
        </div>

        <?php endif; ?>

        <?php if (isLoggedIn()): ?>
        <div class="col-sm-6 col-lg-4">
            <a href="logs.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(16,185,129,.08);color:#10b981;">
                    <i class="bi bi-terminal-fill"></i>
                </div>
                <div class="tile-title">Logs</div>
                <div class="tile-desc">Live-Ansicht von Logdateien — Fehler, Warnungen und Statusmeldungen in Echtzeit verfolgen.</div>
            </a>
        </div>
        <?php endif; ?>

        <!-- Hilfe — immer sichtbar -->
        <div class="col-sm-6 col-lg-4">
            <a href="help.php" class="module-tile">
                <div class="tile-icon mx-auto" style="background:rgba(99,102,241,.1);color:#6366f1;">
                    <i class="bi bi-question-circle-fill"></i>
                </div>
                <div class="tile-title">Hilfe</div>
                <div class="tile-desc">Benutzerhandbuch, FAQ<?= isAdmin() ? ' und technische Dokumentation' : '' ?> zu allen Modulen.</div>
            </a>
        </div>

    </div>
    <?php
    layoutEnd();
}

// ============================================================
// DASHBOARD
// ============================================================

function renderDashboard(array $data): void {
    layoutStart('Dashboard', 'dashboard');
    ?>
    <div class="row g-4 mb-4">
        <div class="col-md-12">
            <div class="card stat-card">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="stat-icon bg-success bg-opacity-10 text-success"><i class="bi bi-person-check-fill"></i></div>
                    <div>
                        <div class="text-muted small">Zugangsberechtigte Mitglieder</div>
                        <div class="fw-bold fs-4"><?= number_format($data['activeUsers'], 0, ',', '.') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header py-3">
            <i class="bi bi-box-arrow-in-right me-2"></i>Anmeldungen und Abmeldungen
            <span class="text-muted small ms-2">erfolgreiche Vorgänge</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead><tr><th class="ps-3">Zeitraum</th><th class="text-end">Logins</th><th class="text-end pe-3">Logouts</th></tr></thead>
                <tbody>
                <?php foreach ($data['loginActivity'] as $periodKey => $period): ?>
                    <tr class="login-activity-row" data-period="<?= e($periodKey) ?>" tabindex="0" role="button" title="Mitglieder mit erfolgreichen Logins oder Logouts anzeigen" style="cursor:pointer">
                        <th scope="row" class="ps-3 fw-normal"><?= e($period['label']) ?></th>
                        <td class="text-end fw-semibold"><?= number_format($period['logins'], 0, ',', '.') ?></td>
                        <td class="text-end pe-3 fw-semibold"><?= number_format($period['logouts'], 0, ',', '.') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="modal fade" id="loginActivityModal" tabindex="-1" aria-labelledby="loginActivityModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="loginActivityModalTitle">Mitgliederaktivität</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
                </div>
                <div class="modal-body" id="loginActivityModalBody">Lädt…</div>
            </div>
        </div>
    </div>
    <script>
    (function () {
        var rows = document.querySelectorAll('.login-activity-row');
        var modalElement = document.getElementById('loginActivityModal');
        var modalBody = document.getElementById('loginActivityModalBody');
        var title = document.getElementById('loginActivityModalTitle');
        var labels = {hour: 'Letzte Stunde', day: 'Letzter Tag', week: 'Letzte Woche', month: 'Letzter Monat'};

        function openActivityRow(row) {
            var period = row.dataset.period;
            title.textContent = 'Mitgliederaktivität: ' + (labels[period] || 'Zeitraum');
            modalBody.textContent = 'Lädt…';
            bootstrap.Modal.getOrCreateInstance(modalElement).show();
            fetch('index.php?action=login_activity_members&period=' + encodeURIComponent(period))
                .then(function (response) {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.json();
                })
                .then(function (data) {
                    var members = data.rows || [];
                    if (!members.length) {
                        modalBody.textContent = 'Keine passenden Mitglieder in diesem Zeitraum.';
                        return;
                    }
                    var table = document.createElement('table');
                    table.className = 'table table-sm table-striped align-middle mb-0';
                    table.innerHTML = '<thead><tr><th>Mitglied</th><th class="text-end">ID</th><th class="text-end">Logins</th><th class="text-end">Logouts</th><th>Letzte Aktivität</th></tr></thead>';
                    var tbody = document.createElement('tbody');
                    members.forEach(function (member) {
                        var tr = document.createElement('tr');
                        var name = [member.firstname, member.lastname].filter(Boolean).join(' ') || 'Unbekannt';
                        [name + (member.email ? ' · ' + member.email : ''), member.id || '', member.logins || 0, member.logouts || 0, member.last_activity || ''].forEach(function (value, index) {
                            var td = document.createElement('td');
                            td.textContent = value;
                            if (index > 0 && index < 4) td.className = 'text-end';
                            if (index === 4) td.className = 'text-nowrap';
                            tr.appendChild(td);
                        });
                        tbody.appendChild(tr);
                    });
                    table.appendChild(tbody);
                    modalBody.replaceChildren(table);
                })
                .catch(function () {
                    modalBody.textContent = 'Mitgliederliste konnte nicht geladen werden.';
                });
        }

        rows.forEach(function (row) {
            row.addEventListener('click', function () { openActivityRow(row); });
            row.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    openActivityRow(row);
                }
            });
        });
    })();
    </script>

    <?php if (hasModule('tickets')): ?>
    <div class="alert d-flex justify-content-between align-items-center mb-4 py-2 <?= $data['latestTicket'] ? 'alert-light border' : 'alert-light border text-muted' ?>">
        <span>
            <i class="bi bi-ticket-detailed-fill me-2 text-danger"></i>
            <strong>Letzte Anfrage:</strong>
            <?php if ($data['latestTicket']): $lt = $data['latestTicket']; ?>
                <?= e($lt['subject']) ?> — von <?= e($lt['member_name'] ?: ($lt['from_name'] ?: $lt['from_email'])) ?>
                <span class="text-muted small ms-1">(<?= e($lt['received_at']) ?>)</span>
            <?php else: ?>
                <span class="text-muted">noch keine Anfragen eingegangen</span>
            <?php endif; ?>
        </span>
        <?php if ($data['latestTicket']): ?>
        <a href="tickets.php?action=view&id=<?= (int)$data['latestTicket']['id'] ?>" class="btn btn-sm btn-outline-danger">Öffnen</a>
        <?php else: ?>
        <a href="tickets.php" class="btn btn-sm btn-outline-secondary">Tickets öffnen</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
            <span><i class="bi bi-clock-history me-2"></i>Zuletzt registriert</span>
            <a href="index.php?action=list" class="btn btn-sm btn-outline-primary">Alle anzeigen</a>
        </div>
        <div class="card-body p-0">
            <table class="table table-hover table-sm mb-0">
                <thead><tr><th class="ps-3">UID</th><th>ID</th><th>Name</th><th>E-Mail</th><th>Erstellt</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($data['recentUsers'] as $u): ?>
                <tr>
                    <td class="ps-3"><code><?= e($u['uid']) ?></code></td>
                    <td><?= e($u['id']) ?></td>
                    <td><?= e($u['firstname']) ?> <?= e($u['lastname']) ?></td>
                    <td><a href="mailto:<?= e($u['email']) ?>" data-email="<?= e($u['email']) ?>"><?= e($u['email']) ?></a></td>
                    <td class="text-muted small"><?= e($u['timestamp']) ?></td>
                    <td><a href="index.php?action=view&uid=<?= (int)$u['uid'] ?>&id=<?= urlencode($u['id']) ?>&email=<?= urlencode($u['email']) ?>" class="btn btn-sm btn-outline-primary btn-action">Details</a></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if (!empty($data['recentCancels'])): ?>
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
            <span><i class="bi bi-person-dash-fill me-2" style="color:#C8001A;"></i>Letzte Newsletter-Abmeldungen</span>
            <?php if (hasModule('newsletter')): ?>
            <a href="newsletter.php" class="btn btn-sm btn-outline-danger">Analyse öffnen</a>
            <?php endif; ?>
        </div>
        <div class="card-body p-0">
            <table class="table table-hover table-sm mb-0">
                <thead><tr><th class="ps-3">Name</th><th>E-Mail</th><th>Abgemeldet</th><th class="pe-3"></th></tr></thead>
                <tbody>
                <?php foreach ($data['recentCancels'] as $c):
                    $hasUser  = !empty($c['user_id']);
                    $name     = $hasUser
                        ? trim($c['user_firstname'] . ' ' . $c['user_lastname'])
                        : trim($c['firstname'] . ' ' . $c['lastname']);
                    $detailUrl = 'index.php?action=view&uid=' . (int)($c['uid'] ?? 0) . '&id=' . urlencode($c['user_id']) . '&email=' . urlencode($c['email']);
                ?>
                <tr>
                    <td class="ps-3">
                        <?php if ($name !== ''): ?>
                            <?= e($name) ?>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                        <?php if ($hasUser): ?>
                            <span class="badge bg-success bg-opacity-10 text-success ms-1" style="font-size:.68rem;">Mitglied</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($c['email']) ?></td>
                    <td class="text-muted small"><?= e($c['timestamp']) ?></td>
                    <td class="pe-3">
                        <?php if ($hasUser): ?>
                            <a href="<?= $detailUrl ?>" class="btn btn-sm btn-outline-primary btn-action">Details</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
            <span><i class="bi bi-globe2 me-2"></i>Smoke-Tests herzstiftung.de</span>
            <form method="POST" action="index.php?action=smoke_run" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <button type="submit" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-play-fill me-1"></i>Jetzt ausführen
                </button>
            </form>
        </div>
        <?php if (empty($data['smokeRuns'])): ?>
        <div class="card-body text-center text-muted py-4">
            <i class="bi bi-hourglass me-1"></i>Noch keine Testergebnisse vorhanden.
        </div>
        <?php else: ?>
        <div class="card-body p-0">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Zeitpunkt</th>
                        <th>Ausgelöst</th>
                        <th>Ergebnis</th>
                        <th>Dauer</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($data['smokeRuns'] as $run):
                    $cases     = json_decode($run['results'] ?? '[]', true) ?: [];
                    $allPassed = (int)$run['failed'] === 0;
                    $detailId  = 'smoke-' . (int)$run['id'];
                ?>
                <tr>
                    <td class="ps-3 text-muted small"><?= e($run['run_at']) ?></td>
                    <td>
                        <span class="badge bg-secondary bg-opacity-10 text-secondary">
                            <?= e($run['triggered_by']) ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($allPassed): ?>
                            <span class="badge text-bg-success">
                                <i class="bi bi-check-circle me-1"></i><?= (int)$run['passed'] ?>/<?= (int)$run['total_tests'] ?> OK
                            </span>
                        <?php else: ?>
                            <span class="badge text-bg-danger">
                                <i class="bi bi-x-circle me-1"></i><?= (int)$run['failed'] ?> Fehler
                            </span>
                            <span class="badge text-bg-success ms-1"><?= (int)$run['passed'] ?> OK</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-muted small"><?= number_format($run['duration_ms'] / 1000, 1, ',', '.') ?>s</td>
                    <td class="pe-3 text-end">
                        <?php if (!empty($cases)): ?>
                        <button class="btn btn-sm btn-link p-0 text-muted text-decoration-none"
                                data-bs-toggle="collapse"
                                data-bs-target="#<?= $detailId ?>">
                            <i class="bi bi-chevron-down"></i>
                        </button>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php if (!empty($cases)): ?>
                <tr class="collapse" id="<?= $detailId ?>">
                    <td colspan="5" class="px-4 pb-3 pt-1 bg-light">
                        <table class="table table-sm mb-0">
                            <tbody>
                            <?php foreach ($cases as $c): ?>
                            <tr>
                                <td style="width:1.4rem;">
                                    <?php if (($c['status'] ?? '') === 'pass'): ?>
                                        <i class="bi bi-check-circle-fill text-success"></i>
                                    <?php else: ?>
                                        <i class="bi bi-x-circle-fill text-danger"></i>
                                    <?php endif; ?>
                                </td>
                                <td class="small"><?= e($c['name'] ?? '') ?></td>
                                <td class="text-muted small text-end" style="width:4rem;">
                                    <?= number_format(($c['duration_ms'] ?? 0) / 1000, 1, ',', '.') ?>s
                                </td>
                                <td class="small text-danger">
                                    <?php if (!empty($c['error'])): ?>
                                        <code><?= e($c['error']) ?></code>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </td>
                </tr>
                <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <?php if (hasModule('mailer')): ?>
    <!-- ── Mailer Live-Feed ─────────────────────────────────────────────── -->
    <div class="card mt-4">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small">
                <i class="bi bi-envelope-fill me-1 text-primary"></i>Mailer
                <span id="dash-live-dot" style="display:inline-block;width:7px;height:7px;
                    border-radius:50%;background:#22c55e;vertical-align:middle;margin-left:5px;
                    animation:dashpulse 1.4s ease-in-out infinite;"></span>
                <?php if ($data['mailerToday'] > 0): ?>
                <span class="badge bg-primary bg-opacity-10 text-primary ms-1" style="font-size:.7rem;">
                    <?= $data['mailerToday'] ?> heute
                </span>
                <?php endif; ?>
            </span>
            <a href="mailer_monitor.php" class="btn btn-sm btn-outline-primary py-0" style="font-size:.8rem;">
                <i class="bi bi-arrow-right me-1"></i>Vollansicht
            </a>
        </div>
        <div style="max-height:280px;overflow-y:auto;">
        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
            <thead class="table-light sticky-top">
                <tr>
                    <th class="ps-3" style="width:100px;">Zeit</th>
                    <th style="width:80px;">Typ</th>
                    <th>Empfänger</th>
                    <th>Betreff</th>
                </tr>
            </thead>
            <tbody id="dash-mail-body">
            <?php if (empty($data['recentMails'])): ?>
                <tr><td colspan="4" class="text-center text-muted py-3 ps-3">Noch keine Mails.</td></tr>
            <?php else: ?>
                <?php foreach ($data['recentMails'] as $m):
                    $cat = (function(string $s): string {
                        if (str_contains($s, 'Spende'))        return 'spende';
                        if (str_contains($s, 'Mitgliedschaft')) return 'mitglied';
                        if (str_contains($s, 'Admin-Backend')) return 'admin';
                        return 'sonstige';
                    })($m['subject']);
                    $badgeCls = match($cat) {
                        'spende'   => 'bg-success bg-opacity-10 text-success',
                        'mitglied' => 'bg-primary bg-opacity-10 text-primary',
                        'admin'    => 'bg-secondary bg-opacity-10 text-secondary',
                        default    => 'bg-light text-muted',
                    };
                    $badgeLabel = match($cat) {
                        'spende'   => 'Spende',
                        'mitglied' => 'Mitglied',
                        'admin'    => 'Admin',
                        default    => 'Sonstige',
                    };
                    $local  = explode('@', $m['address'])[0] ?? $m['address'];
                    $domain = explode('@', $m['address'])[1] ?? '';
                    $len    = mb_strlen($local);
                    $masked = $len > 2
                        ? mb_substr($local,0,2).str_repeat('•',max(1,$len-3)).mb_substr($local,-1).'@'.$domain
                        : $m['address'];
                ?>
                <tr data-id="<?= (int)$m['id'] ?>" data-cat="<?= e($cat) ?>">
                    <td class="ps-3 text-muted text-nowrap" title="<?= e($m['timestamp']) ?>">
                        <?php
                        $diff = time() - strtotime($m['timestamp']);
                        if ($diff < 60)    echo 'gerade eben';
                        elseif ($diff < 3600)  echo 'vor '.floor($diff/60).' Min.';
                        elseif ($diff < 86400) echo 'vor '.floor($diff/3600).' Std.';
                        else echo date('d.m. H:i', strtotime($m['timestamp']));
                        ?>
                    </td>
                    <td><span class="badge <?= $badgeCls ?>" style="font-size:.7rem;"><?= $badgeLabel ?></span></td>
                    <td class="text-truncate" style="max-width:160px;" title="<?= e($m['address']) ?>">
                        <?= e($masked) ?>
                    </td>
                    <td class="text-truncate" style="max-width:240px;" title="<?= e($m['subject']) ?>">
                        <?= e($m['subject']) ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>

    <style>
    @keyframes dashpulse {
        0%,100% { opacity:1; transform:scale(1); }
        50%      { opacity:.35; transform:scale(1.55); }
    }
    @keyframes dash-slide-in {
        from { opacity:0; background:#dbeafe; }
        to   { opacity:1; background:transparent; }
    }
    .dash-row-new { animation:dash-slide-in .7s ease-out forwards; }
    </style>

    <script>
    (function () {
        let maxId = <?= (int)($data['maxMailerId'] ?? 0) ?>;

        function catOf(s) {
            if (s.includes('Spende'))        return 'spende';
            if (s.includes('Mitgliedschaft')) return 'mitglied';
            if (s.includes('Admin-Backend')) return 'admin';
            return 'sonstige';
        }
        function catBadge(s) {
            const cat = catOf(s);
            const cls = {spende:'bg-success bg-opacity-10 text-success',
                         mitglied:'bg-primary bg-opacity-10 text-primary',
                         admin:'bg-secondary bg-opacity-10 text-secondary'}[cat] ?? 'bg-light text-muted';
            const lbl = {spende:'Spende',mitglied:'Mitglied',admin:'Admin'}[cat] ?? 'Sonstige';
            return `<span class="badge ${cls}" style="font-size:.7rem;">${lbl}</span>`;
        }
        function maskEmail(email) {
            const [local, domain] = email.split('@');
            if (!domain || local.length <= 2) return email;
            return local.slice(0,2) + '•'.repeat(Math.max(1,local.length-3)) + local.slice(-1) + '@' + domain;
        }
        function relTime(ts) {
            const diff = (Date.now() - new Date(ts).getTime()) / 1000;
            if (diff < 60)    return 'gerade eben';
            if (diff < 3600)  return `vor ${Math.floor(diff/60)} Min.`;
            if (diff < 86400) return `vor ${Math.floor(diff/3600)} Std.`;
            const d = new Date(ts);
            return d.toLocaleString('de-DE',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'});
        }
        function esc(s) {
            return String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        }

        async function poll() {
            try {
                const res  = await fetch(`mailer_monitor.php?action=feed&since_id=${maxId}&limit=10`);
                const data = await res.json();
                if (!data.ok || !data.rows.length) return;

                const body  = document.getElementById('dash-mail-body');
                const empty = body.querySelector('td[colspan]');
                if (empty) empty.closest('tr').remove();

                data.rows.forEach(m => {
                    const tr = document.createElement('tr');
                    tr.dataset.id  = m.id;
                    tr.dataset.cat = catOf(m.subject);
                    tr.classList.add('dash-row-new');
                    tr.innerHTML = `
                        <td class="ps-3 text-muted text-nowrap" title="${esc(m.timestamp)}">${relTime(m.timestamp)}</td>
                        <td>${catBadge(m.subject)}</td>
                        <td class="text-truncate" style="max-width:160px;" title="${esc(m.address)}">${maskEmail(m.address)}</td>
                        <td class="text-truncate" style="max-width:240px;" title="${esc(m.subject)}">${esc(m.subject)}</td>`;
                    body.prepend(tr);
                });

                maxId = data.max_id;

                // Heute-Badge aktualisieren
                const badge = document.querySelector('#dash-live-dot + .badge');
                if (badge) {
                    const cur = parseInt(badge.textContent) || 0;
                    badge.textContent = (cur + data.rows.length) + ' heute';
                }

                // Max. 20 Zeilen im Dashboard-Widget
                const rows = body.querySelectorAll('tr');
                if (rows.length > 20) {
                    for (let i = 20; i < rows.length; i++) rows[i].remove();
                }
            } catch (e) {
                document.getElementById('dash-live-dot').style.background = '#ef4444';
            }
        }

        setInterval(poll, 5000);

        // Zeiten alle 60s aktualisieren
        setInterval(() => {
            document.querySelectorAll('#dash-mail-body td[title]').forEach(td => {
                const ts = td.getAttribute('title');
                if (ts && ts.match(/^\d{4}-/)) td.textContent = relTime(ts);
            });
        }, 60000);
    })();
    </script>
    <?php endif; ?>

    <?php if (!empty($data['smtpErrors'])): ?>
    <!-- ── SMTP-Fehler ─────────────────────────────────────────────────────── -->
    <div class="card mt-4" id="smtp-errors-card">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small">
                <i class="bi bi-exclamation-triangle-fill me-1 text-danger"></i>SMTP-Fehler
                <span class="badge bg-danger bg-opacity-10 text-danger ms-1" style="font-size:.7rem;" id="smtp-error-count"><?= count($data['smtpErrors']) ?></span>
                <span class="text-muted fw-normal ms-1" style="font-size:.75rem;">— nicht bearbeitet</span>
            </span>
        </div>
        <div style="max-height:340px;overflow-y:auto;">
        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
            <thead class="table-light sticky-top">
                <tr>
                    <th class="ps-3" style="width:120px;">Zeit</th>
                    <th style="width:170px;">Empfänger</th>
                    <th>Betreff</th>
                    <th>SMTP-Antwort</th>
                    <th style="width:44px;"></th>
                </tr>
            </thead>
            <tbody id="smtp-error-body">
            <?php foreach ($data['smtpErrors'] as $se): ?>
            <tr id="smtp-err-<?= (int)$se['id'] ?>">
                <td class="ps-3 text-muted text-nowrap"><?= e($se['timestamp'] ? date('d.m.Y H:i', strtotime($se['timestamp'])) : '-') ?></td>
                <td class="text-truncate" style="max-width:170px;" title="<?= e($se['address']) ?>"><?= e($se['address']) ?></td>
                <td class="text-truncate" style="max-width:200px;" title="<?= e($se['subject']) ?>"><?= e($se['subject']) ?></td>
                <td><code class="text-danger"><?= e($se['smtp_response']) ?></code></td>
                <td class="text-end pe-2">
                    <button class="btn btn-outline-success btn-sm py-0 px-1 smtp-ack-btn" data-id="<?= (int)$se['id'] ?>" title="Als bearbeitet markieren">
                        <i class="bi bi-check-lg"></i>
                    </button>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

    <script>
    (function () {
        document.getElementById('smtp-error-body').addEventListener('click', function (e) {
            var btn = e.target.closest('.smtp-ack-btn');
            if (!btn) return;
            var id = btn.dataset.id;
            btn.disabled = true;
            btn.innerHTML = '<i class="bi bi-hourglass-split"></i>';
            fetch('index.php?action=smtp_ack', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: 'csrf_token=<?= csrfToken() ?>&id=' + encodeURIComponent(id)
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.ok) {
                    var row = document.getElementById('smtp-err-' + id);
                    if (row) {
                        row.style.transition = 'opacity .3s';
                        row.style.opacity = '0';
                        setTimeout(function () {
                            row.remove();
                            var remaining = document.querySelectorAll('#smtp-error-body tr').length;
                            document.getElementById('smtp-error-count').textContent = remaining;
                            if (!remaining) document.getElementById('smtp-errors-card').style.display = 'none';
                        }, 300);
                    }
                } else {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check-lg"></i>';
                }
            })
            .catch(function () {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-check-lg"></i>';
            });
        });
    })();
    </script>
    <?php endif; ?>

    <?php
    layoutEnd();
}

// ============================================================
// BENUTZERLISTE
// ============================================================

function renderList(array $users, int $page, int $totalPages, int $total, string $sort, string $dir, array $spender = [], int $spenderPage = 1, int $spenderTotalPages = 1, int $spenderTotal = 0, array $laMap = []): void {
    layoutStart('Mitgliederliste', 'list');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <span class="text-muted"><?= number_format($total, 0, ',', '.') ?> Mitglieder gesamt</span>
        <a href="index.php?action=create" class="btn btn-primary btn-sm"><i class="bi bi-person-plus me-1"></i>Neues Mitglied</a>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3" style="width:28px;"></th>
                        <th><a href="<?= sortUrl('uid', $sort, $dir) ?>" class="text-decoration-none text-muted">UID<?= sortIcon('uid', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('id', $sort, $dir) ?>" class="text-decoration-none text-muted">ID<?= sortIcon('id', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('firstname', $sort, $dir) ?>" class="text-decoration-none text-muted">Vorname<?= sortIcon('firstname', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('lastname', $sort, $dir) ?>" class="text-decoration-none text-muted">Nachname<?= sortIcon('lastname', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('email', $sort, $dir) ?>" class="text-decoration-none text-muted">E-Mail<?= sortIcon('email', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('city', $sort, $dir) ?>" class="text-decoration-none text-muted">Stadt<?= sortIcon('city', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('status', $sort, $dir) ?>" class="text-decoration-none text-muted">Status<?= sortIcon('status', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('timestamp', $sort, $dir) ?>" class="text-decoration-none text-muted">Erstellt<?= sortIcon('timestamp', $sort, $dir) ?></a></th>
                        <th class="text-center" title="Fehlgeschlagene Login-Versuche">Fehlanmeld.</th>
                        <th class="text-end pe-3">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($users)): ?>
                    <tr><td colspan="11" class="text-center text-muted py-4">Keine Mitglieder gefunden.</td></tr>
                <?php else: ?>
                    <?php foreach ($users as $u):
                        $uIsOk = strtolower(trim($u['status'] ?? '')) === 'ok';
                    ?>
                    <tr class="list-row" style="cursor:pointer;<?= $uIsOk ? '' : 'opacity:.5;' ?>"
                        data-href="index.php?action=view&uid=<?= (int)$u['uid'] ?>&id=<?= urlencode($u['id']) ?>&email=<?= urlencode($u['email']) ?>">
                        <td class="ps-3 text-center">
                            <i class="bi bi-patch-check-fill <?= $uIsOk ? 'text-success' : 'text-secondary' ?>" title="Mitglied" style="font-size:.95rem;"></i>
                        </td>
                        <td><code><?= e($u['uid']) ?></code></td>
                        <td><?= e($u['id']) ?></td>
                        <td><?= e($u['firstname']) ?></td>
                        <td><?= e($u['lastname']) ?></td>
                        <td><small data-email="<?= e($u['email']) ?>"><?= e($u['email']) ?></small></td>
                        <td><?= e($u['city']) ?></td>
                        <td><?= userStatusBadge($u['status'] ?? '') ?></td>
                        <td class="text-muted small"><?= e($u['timestamp'] ? date('d.m.Y', strtotime($u['timestamp'])) : '-') ?></td>
                        <?php $la = $laMap[$u['email']] ?? null; ?>
                        <td class="text-center">
                            <?php if ($la && (int)$la['cnt'] > 0): ?>
                            <span class="badge bg-warning text-dark"
                                  title="Zuletzt: <?= e($la['last_at']) ?>"><?= (int)$la['cnt'] ?></span>
                            <?php else: ?><span class="text-muted" style="font-size:.8rem;">—</span><?php endif; ?>
                        </td>
                        <td class="text-end pe-3">
                            <a href="index.php?action=view&uid=<?= (int)$u['uid'] ?>&id=<?= urlencode($u['id']) ?>&email=<?= urlencode($u['email']) ?>" class="btn btn-outline-primary btn-action" title="Ansehen">Details</a>
                            <a href="<?= memberUrl('edit', $u) ?>" class="btn btn-outline-warning btn-action">Bearbeiten</a>
                            <a href="history.php?q=<?= urlencode($u['email']) ?>&field=email" class="btn btn-outline-info btn-action" title="Deep-Dive User"><i class="bi bi-diagram-3"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <?php renderPagination($page, $totalPages, "index.php?action=list&sort=$sort&dir=$dir"); ?>

    <!-- ── Spender ────────────────────────────────────────────────────────── -->
    <div class="card mt-5">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-spender" aria-expanded="true">
            <span class="fw-semibold">
                <i class="bi bi-heart-fill me-2 text-danger"></i>Spender
                <span class="badge bg-danger bg-opacity-10 text-danger ms-2"><?= number_format($spenderTotal, 0, ',', '.') ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse show" id="section-spender">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3" style="width:28px;"></th>
                        <th class="ps-3">Name</th>
                        <th>E-Mail</th>
                        <th>Quelle</th>
                        <th class="text-end">Gesamt</th>
                        <th>Transaktionen</th>
                        <th>Letzte Aktivität</th>
                        <th class="text-end pe-3">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($spender)): ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">Keine Spender-Einträge gefunden.</td></tr>
                <?php else: ?>
                    <?php foreach ($spender as $s):
                        $sName = trim(($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? ''));
                        $sSearchUrl = 'index.php?action=search&q=' . urlencode($s['email']) . '&field=email';
                        $sIsMember  = !empty($s['is_member']);
                    ?>
                    <tr>
                        <td class="ps-3 text-center">
                            <?php if ($sIsMember): ?>
                                <i class="bi bi-patch-check-fill text-success" title="Auch Mitglied" style="font-size:.95rem;"></i>
                            <?php else: ?>
                                <i class="bi bi-heart-fill text-danger" title="Nur Spender" style="font-size:.95rem;"></i>
                            <?php endif; ?>
                        </td>
                        <td class="ps-3"><?= e($sName ?: '–') ?></td>
                        <td><small><?= e($s['email']) ?></small></td>
                        <td><span class="badge bg-secondary bg-opacity-10 text-dark" style="font-size:.75rem;"><?= e($s['source_name'] ?? '–') ?></span></td>
                        <td class="text-end fw-semibold"><?= number_format((float)($s['total_amount'] ?? 0), 2, ',', '.') ?> €</td>
                        <td class="text-center text-muted small"><?= (int)$s['tx_count'] ?></td>
                        <td class="text-muted small text-nowrap"><?= e($s['last_date'] ? date('d.m.Y', strtotime($s['last_date'])) : '–') ?></td>
                        <td class="text-end pe-3">
                            <a href="<?= $sSearchUrl ?>" class="btn btn-outline-primary btn-action" title="In Mitgliederliste suchen">
                                <i class="bi bi-search"></i>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php renderPagination($spenderPage, $spenderTotalPages, "index.php?action=list&sort=$sort&dir=$dir", 'spender_page'); ?>
        </div><!-- /collapse spender -->
    </div>

    <script>
    document.querySelectorAll('tr.list-row').forEach(function(row) {
        row.addEventListener('click', function(e) {
            if (e.target.closest('a,button')) return;
            window.location.href = row.dataset.href;
        });
    });
    </script>
    <?php if (false): /* mailer/SMTP blocks belong in renderDashboard only */ ?>
    <?php if (hasModule('mailer')): ?>
    <!-- ── Mailer Live-Feed ─────────────────────────────────────────────── -->
    <div class="card mt-4">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small">
                <i class="bi bi-envelope-fill me-1 text-primary"></i>Mailer
                <span id="dash-live-dot" style="display:inline-block;width:7px;height:7px;
                    border-radius:50%;background:#22c55e;vertical-align:middle;margin-left:5px;
                    animation:dashpulse 1.4s ease-in-out infinite;"></span>
                <?php if ($data['mailerToday'] > 0): ?>
                <span class="badge bg-primary bg-opacity-10 text-primary ms-1" style="font-size:.7rem;">
                    <?= $data['mailerToday'] ?> heute
                </span>
                <?php endif; ?>
            </span>
            <a href="mailer_monitor.php" class="btn btn-sm btn-outline-primary py-0" style="font-size:.8rem;">
                <i class="bi bi-arrow-right me-1"></i>Vollansicht
            </a>
        </div>
        <div style="max-height:280px;overflow-y:auto;">
        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
            <thead class="table-light sticky-top">
                <tr>
                    <th class="ps-3" style="width:100px;">Zeit</th>
                    <th style="width:80px;">Typ</th>
                    <th>Empfänger</th>
                    <th>Betreff</th>
                </tr>
            </thead>
            <tbody id="dash-mail-body">
            <?php if (empty($data['recentMails'])): ?>
                <tr><td colspan="4" class="text-center text-muted py-3 ps-3">Noch keine Mails.</td></tr>
            <?php else: ?>
                <?php foreach ($data['recentMails'] as $m):
                    $cat = (function(string $s): string {
                        if (str_contains($s, 'Spende'))        return 'spende';
                        if (str_contains($s, 'Mitgliedschaft')) return 'mitglied';
                        if (str_contains($s, 'Admin-Backend')) return 'admin';
                        return 'sonstige';
                    })($m['subject']);
                    $badgeCls = match($cat) {
                        'spende'   => 'bg-success bg-opacity-10 text-success',
                        'mitglied' => 'bg-primary bg-opacity-10 text-primary',
                        'admin'    => 'bg-secondary bg-opacity-10 text-secondary',
                        default    => 'bg-light text-muted',
                    };
                    $badgeLabel = match($cat) {
                        'spende'   => 'Spende',
                        'mitglied' => 'Mitglied',
                        'admin'    => 'Admin',
                        default    => 'Sonstige',
                    };
                    $local  = explode('@', $m['address'])[0] ?? $m['address'];
                    $domain = explode('@', $m['address'])[1] ?? '';
                    $len    = mb_strlen($local);
                    $masked = $len > 2
                        ? mb_substr($local,0,2).str_repeat('•',max(1,$len-3)).mb_substr($local,-1).'@'.$domain
                        : $m['address'];
                ?>
                <tr data-id="<?= (int)$m['id'] ?>" data-cat="<?= e($cat) ?>">
                    <td class="ps-3 text-muted text-nowrap" title="<?= e($m['timestamp']) ?>">
                        <?php
                        $diff = time() - strtotime($m['timestamp']);
                        if ($diff < 60)    echo 'gerade eben';
                        elseif ($diff < 3600)  echo 'vor '.floor($diff/60).' Min.';
                        elseif ($diff < 86400) echo 'vor '.floor($diff/3600).' Std.';
                        else echo date('d.m. H:i', strtotime($m['timestamp']));
                        ?>
                    </td>
                    <td><span class="badge <?= $badgeCls ?>" style="font-size:.7rem;"><?= $badgeLabel ?></span></td>
                    <td class="text-truncate" style="max-width:160px;" title="<?= e($m['address']) ?>">
                        <?= e($masked) ?>
                    </td>
                    <td class="text-truncate" style="max-width:240px;" title="<?= e($m['subject']) ?>">
                        <?= e($m['subject']) ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>

    <style>
    @keyframes dashpulse {
        0%,100% { opacity:1; transform:scale(1); }
        50%      { opacity:.35; transform:scale(1.55); }
    }
    @keyframes dash-slide-in {
        from { opacity:0; background:#dbeafe; }
        to   { opacity:1; background:transparent; }
    }
    .dash-row-new { animation:dash-slide-in .7s ease-out forwards; }
    </style>

    <script>
    (function () {
        let maxId = <?= (int)($data['maxMailerId'] ?? 0) ?>;

        function catOf(s) {
            if (s.includes('Spende'))        return 'spende';
            if (s.includes('Mitgliedschaft')) return 'mitglied';
            if (s.includes('Admin-Backend')) return 'admin';
            return 'sonstige';
        }
        function catBadge(s) {
            const cat = catOf(s);
            const cls = {spende:'bg-success bg-opacity-10 text-success',
                         mitglied:'bg-primary bg-opacity-10 text-primary',
                         admin:'bg-secondary bg-opacity-10 text-secondary'}[cat] ?? 'bg-light text-muted';
            const lbl = {spende:'Spende',mitglied:'Mitglied',admin:'Admin'}[cat] ?? 'Sonstige';
            return `<span class="badge ${cls}" style="font-size:.7rem;">${lbl}</span>`;
        }
        function maskEmail(email) {
            const [local, domain] = email.split('@');
            if (!domain || local.length <= 2) return email;
            return local.slice(0,2) + '•'.repeat(Math.max(1,local.length-3)) + local.slice(-1) + '@' + domain;
        }
        function relTime(ts) {
            const diff = (Date.now() - new Date(ts).getTime()) / 1000;
            if (diff < 60)    return 'gerade eben';
            if (diff < 3600)  return `vor ${Math.floor(diff/60)} Min.`;
            if (diff < 86400) return `vor ${Math.floor(diff/3600)} Std.`;
            const d = new Date(ts);
            return d.toLocaleString('de-DE',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'});
        }
        function esc(s) {
            return String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        }

        async function poll() {
            try {
                const res  = await fetch(`mailer_monitor.php?action=feed&since_id=${maxId}&limit=10`);
                const data = await res.json();
                if (!data.ok || !data.rows.length) return;

                const body  = document.getElementById('dash-mail-body');
                const empty = body.querySelector('td[colspan]');
                if (empty) empty.closest('tr').remove();

                data.rows.forEach(m => {
                    const tr = document.createElement('tr');
                    tr.dataset.id  = m.id;
                    tr.dataset.cat = catOf(m.subject);
                    tr.classList.add('dash-row-new');
                    tr.innerHTML = `
                        <td class="ps-3 text-muted text-nowrap" title="${esc(m.timestamp)}">${relTime(m.timestamp)}</td>
                        <td>${catBadge(m.subject)}</td>
                        <td class="text-truncate" style="max-width:160px;" title="${esc(m.address)}">${maskEmail(m.address)}</td>
                        <td class="text-truncate" style="max-width:240px;" title="${esc(m.subject)}">${esc(m.subject)}</td>`;
                    body.prepend(tr);
                });

                maxId = data.max_id;

                // Heute-Badge aktualisieren
                const badge = document.querySelector('#dash-live-dot + .badge');
                if (badge) {
                    const cur = parseInt(badge.textContent) || 0;
                    badge.textContent = (cur + data.rows.length) + ' heute';
                }

                // Max. 20 Zeilen im Dashboard-Widget
                const rows = body.querySelectorAll('tr');
                if (rows.length > 20) {
                    for (let i = 20; i < rows.length; i++) rows[i].remove();
                }
            } catch (e) {
                document.getElementById('dash-live-dot').style.background = '#ef4444';
            }
        }

        setInterval(poll, 5000);

        // Zeiten alle 60s aktualisieren
        setInterval(() => {
            document.querySelectorAll('#dash-mail-body td[title]').forEach(td => {
                const ts = td.getAttribute('title');
                if (ts && ts.match(/^\d{4}-/)) td.textContent = relTime(ts);
            });
        }, 60000);
    })();
    </script>
    <?php endif; ?>

    <?php if (!empty($data['smtpErrors'])): ?>
    <!-- ── SMTP-Fehler ─────────────────────────────────────────────────────── -->
    <div class="card mt-4" id="smtp-errors-card">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small">
                <i class="bi bi-exclamation-triangle-fill me-1 text-danger"></i>SMTP-Fehler
                <span class="badge bg-danger bg-opacity-10 text-danger ms-1" style="font-size:.7rem;" id="smtp-error-count"><?= count($data['smtpErrors']) ?></span>
                <span class="text-muted fw-normal ms-1" style="font-size:.75rem;">— nicht bearbeitet</span>
            </span>
        </div>
        <div style="max-height:340px;overflow-y:auto;">
        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
            <thead class="table-light sticky-top">
                <tr>
                    <th class="ps-3" style="width:120px;">Zeit</th>
                    <th style="width:170px;">Empfänger</th>
                    <th>Betreff</th>
                    <th>SMTP-Antwort</th>
                    <th style="width:44px;"></th>
                </tr>
            </thead>
            <tbody id="smtp-error-body">
            <?php foreach ($data['smtpErrors'] as $se): ?>
            <tr id="smtp-err-<?= (int)$se['id'] ?>">
                <td class="ps-3 text-muted text-nowrap"><?= e($se['timestamp'] ? date('d.m.Y H:i', strtotime($se['timestamp'])) : '-') ?></td>
                <td class="text-truncate" style="max-width:170px;" title="<?= e($se['address']) ?>"><?= e($se['address']) ?></td>
                <td class="text-truncate" style="max-width:200px;" title="<?= e($se['subject']) ?>"><?= e($se['subject']) ?></td>
                <td><code class="text-danger"><?= e($se['smtp_response']) ?></code></td>
                <td class="text-end pe-2">
                    <button class="btn btn-outline-success btn-sm py-0 px-1 smtp-ack-btn" data-id="<?= (int)$se['id'] ?>" title="Als bearbeitet markieren">
                        <i class="bi bi-check-lg"></i>
                    </button>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

    <script>
    (function () {
        document.getElementById('smtp-error-body').addEventListener('click', function (e) {
            var btn = e.target.closest('.smtp-ack-btn');
            if (!btn) return;
            var id = btn.dataset.id;
            btn.disabled = true;
            btn.innerHTML = '<i class="bi bi-hourglass-split"></i>';
            fetch('index.php?action=smtp_ack', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: 'csrf_token=<?= csrfToken() ?>&id=' + encodeURIComponent(id)
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.ok) {
                    var row = document.getElementById('smtp-err-' + id);
                    if (row) {
                        row.style.transition = 'opacity .3s';
                        row.style.opacity = '0';
                        setTimeout(function () {
                            row.remove();
                            var remaining = document.querySelectorAll('#smtp-error-body tr').length;
                            document.getElementById('smtp-error-count').textContent = remaining;
                            if (!remaining) document.getElementById('smtp-errors-card').style.display = 'none';
                        }, 300);
                    }
                } else {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check-lg"></i>';
                }
            })
            .catch(function () {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-check-lg"></i>';
            });
        });
    })();
    </script>
    <?php endif; ?>
    <?php endif; /* close if(false) wrapper */ ?>

    <?php
    layoutEnd();
}

// ============================================================
// SUCHE
// ============================================================

function renderSearch(array $users, string $q, string $field, int $page, int $totalPages, int $total, array $kisRows = [], int $kisSyncCount = 0, array $kisOrphanEmails = [], array $nlRows = [], ?array $bc = null): void {
    layoutStart('Suchergebnisse', 'search');
    require __DIR__.'/bc_search_async_view.php';
    if ($bc !== null && array_key_exists('records', $bc)) {
        require __DIR__.'/bc_contact_search_view.php';
        $bc=null; // The legacy single-contact panel does not apply to a result list.
    }
    ?>
    <?php if ($bc !== null): ?>
    <?php
        $bcContact = $bc['contact'] ?? null;
        $bcFound   = !empty($bc['found']);
        $bcOk      = !empty($bc['ok']);
        $bcAllowed = !empty($bc['allowed']);
        $bcNo      = $bcContact['no'] ?? '';
        $bcMail    = $bcContact['eMail'] ?? '';
        $bcName    = trim(($bcContact['name'] ?? '') . ' ' . ($bcContact['name2'] ?? ''));
        if ($bcName === '') $bcName = trim(($bcContact['firstName'] ?? '') . ' ' . ($bcContact['surname'] ?? ''));
        $bcCity    = trim(($bcContact['postCode'] ?? '') . ' ' . ($bcContact['city'] ?? ''));
    ?>
    <div class="card mb-3 border-primary-subtle">
        <div class="card-body py-2 px-3">
            <div class="d-flex align-items-center gap-2 mb-1">
                <i class="bi bi-cloud-arrow-down" style="color:#0d6efd;"></i>
                <strong style="font-size:.82rem;text-transform:uppercase;letter-spacing:.04em;color:#0d6efd;">Business Central (Live)</strong>
                <?php if ($bcFound): ?>
                    <span class="badge <?= $bcAllowed ? 'bg-success' : 'bg-secondary' ?>" style="font-size:.7rem;">
                        <?= $bcAllowed ? 'Mitglied' : 'Kontakt (kein Mitglieds-Flag)' ?>
                    </span>
                <?php elseif ($bcOk): ?>
                    <span class="badge bg-light text-muted border" style="font-size:.7rem;">kein BC-Treffer</span>
                <?php else: ?>
                    <span class="badge bg-warning-subtle text-warning-emphasis border" style="font-size:.7rem;" title="<?= e($bc['error'] ?? '') ?>">BC nicht erreichbar</span>
                <?php endif; ?>
            </div>
            <?php if ($bcFound): ?>
            <div class="d-flex flex-wrap gap-3 align-items-center" style="font-size:.85rem;">
                <span><span class="text-muted">Nr.:</span> <code><?= e($bcNo) ?></code></span>
                <span><span class="text-muted">Name:</span> <?= e($bcName ?: '—') ?></span>
                <span><span class="text-muted">E-Mail:</span> <?= e($bcMail ?: '—') ?></span>
                <span><span class="text-muted">Ort:</span> <?= e($bcCity ?: '—') ?></span>
                <?php if ($bcNo !== ''): ?>
                <a href="index.php?action=view&id=<?= urlencode($bcNo) ?>&email=<?= urlencode($bcMail) ?>" class="btn btn-outline-primary btn-sm py-0">Lokal öffnen</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php
                $fresh = $bc['freshness'] ?? null;
                if ($fresh !== null):
            ?>
            <div class="mt-1" style="font-size:.8rem;">
                <?php if (!empty($fresh['fields'])): ?>
                    <span class="badge bg-warning-subtle text-warning-emphasis border" style="font-size:.7rem;">BC weicht ab</span>
                    <span class="text-muted">Abweichende Felder ggü. lokal<?= $fresh['bc_modified'] ? ' (BC geändert: ' . e($fresh['bc_modified']) . ')' : '' ?>:</span>
                    <strong><?= e(implode(', ', $fresh['fields'])) ?></strong>
                <?php elseif (!empty($fresh['local'])): ?>
                    <span class="badge bg-success-subtle text-success-emphasis border" style="font-size:.7rem;">aktuell</span>
                    <span class="text-muted">Lokaler Datensatz stimmt mit BC überein<?= $fresh['bc_modified'] ? ' (BC geändert: ' . e($fresh['bc_modified']) . ')' : '' ?>.</span>
                <?php else: ?>
                    <span class="badge bg-info-subtle text-info-emphasis border" style="font-size:.7rem;">nur in BC</span>
                    <span class="text-muted">Noch kein lokaler Datensatz vorhanden.</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <span class="text-muted">
            <?= number_format($total, 0, ',', '.') ?> Treffer für
            <strong>&bdquo;<?= e($q) ?>&ldquo;</strong>
            <?php if ($field !== 'all'): ?> im Feld <strong><?= e($field) ?></strong><?php endif; ?>
        </span>
        <?php if (isAdmin()): ?>
        <a href="index.php?action=export&q=<?= urlencode($q) ?>&field=<?= urlencode($field) ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-download me-1"></i>Ergebnisse exportieren
        </a>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">UID</th><th>ID</th><th>Vorname</th><th>Nachname</th>
                        <th>E-Mail</th><th>Stadt</th><th>Status</th><th>Quelle</th><th class="text-end pe-3">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($users)): ?>
                    <tr><td colspan="9" class="text-center text-muted py-4">Keine Treffer gefunden.</td></tr>
                <?php else: ?>
                    <?php foreach ($users as $u):
                        $uIsOk = strtolower(trim($u['status'] ?? '')) === 'ok';
                    ?>
                    <tr style="<?= $uIsOk ? '' : 'opacity:.5;' ?>"<?php if (canDelete()): ?>
                        data-merge-uid="<?= (int)$u['uid'] ?>" data-merge-id="<?= e(trim((string)$u['id'])) ?>"
                        data-merge-label="<?= e('UID ' . $u['uid'] . ' / ID ' . $u['id'] . ' · ' . trim(($u['firstname'] ?? '') . ' ' . ($u['lastname'] ?? '')) . ' · ' . ($u['email'] ?? '')) ?>"<?php endif; ?>>
                        <td class="ps-3"><code><?= e($u['uid']) ?></code> <span class="badge bg-secondary" data-merge-marker></span></td>
                        <td><?= e($u['id']) ?></td>
                        <td><?= e($u['firstname']) ?></td>
                        <td><?= e($u['lastname']) ?></td>
                        <td><small data-email="<?= e($u['email']) ?>"><?= e($u['email']) ?></small></td>
                        <td><?= e($u['city']) ?></td>
                        <td><?= userStatusBadge($u['status'] ?? '') ?></td>
                        <td><small class="text-muted"><?= e($u['source']) ?></small></td>
                        <td class="text-end pe-3">
                            <a href="<?= memberUrl('view', $u) ?>" class="btn btn-outline-primary btn-action">Details</a>
                            <a href="<?= memberUrl('edit', $u) ?>" class="btn btn-outline-warning btn-action">Bearbeiten</a>
                            <a href="history.php?q=<?= urlencode($u['email']) ?>&field=email" class="btn btn-outline-info btn-action" title="Deep-Dive User"><i class="bi bi-diagram-3"></i></a>
                            <?php if (canDelete()): ?><button type="button" class="btn btn-outline-secondary btn-action" data-merge-trigger aria-label="UID <?= (int)$u['uid'] ?> für Merge markieren">Merge</button><?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <?php require __DIR__ . '/lib/member_merge_search_view.php'; ?>
    <?php renderPagination($page, $totalPages, "index.php?action=search&q=" . urlencode($q) . "&field=" . urlencode($field)); ?>

    <?php if ($kisSyncCount > 0): ?>
    <div class="alert alert-info d-flex align-items-center gap-2 mt-3 py-2" style="font-size:.85rem;">
        <i class="bi bi-arrow-left-right"></i>
        <span><?= $kisSyncCount ?> Mitglieds-ID<?= $kisSyncCount !== 1 ? 's' : '' ?> automatisch aus KIS synchronisiert.</span>
    </div>
    <?php endif; ?>

    <?php if (!empty($kisRows) && hasModule('kis')): ?>
    <div class="mt-4">
        <h6 class="text-muted mb-2" style="font-size:.82rem;text-transform:uppercase;letter-spacing:.05em;">
            <i class="bi bi-database-fill me-1" style="color:#dc2626;"></i>
            KIS-Mitgliederliste <span class="badge bg-secondary ms-1" style="font-size:.7rem;"><?= count($kisRows) ?></span>
        </h6>
        <div class="card">
            <div class="card-body p-0">
                <div class="table-responsive">
                <table class="table table-hover table-sm mb-0" style="font-size:.84rem;">
                    <thead>
                        <tr>
                            <th class="ps-3">Mitglieds-Nr.</th>
                            <th>Vorname</th><th>Nachname</th>
                            <th>E-Mail</th><th>PLZ</th><th>Stadt</th><th>Land</th>
                            <th>Status</th>
                            <th class="text-end pe-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($kisRows as $kr):
                        $krEmail   = strtolower(trim($kr['E-Mail'] ?? ''));
                        $isOrphan  = $krEmail !== '' && isset($kisOrphanEmails[$krEmail]);
                        $kisStatus = trim((string)($kr['Status'] ?? ''));
                        $statusIsOk = strtoupper($kisStatus) === 'OK' || $kisStatus === '';
                    ?>
                    <tr<?= $isOrphan ? ' class="table-warning"' : '' ?>>
                        <td class="ps-3 fw-semibold text-muted"><small><?= e($kr['No_'] ?? '') ?></small></td>
                        <td><?= e($kr['First Name'] ?? '') ?></td>
                        <td><?= e($kr['Surname'] ?? '') ?></td>
                        <td>
                            <?php if (!empty($kr['E-Mail'])): ?>
                            <small data-email="<?= e($kr['E-Mail']) ?>"><?= e($kr['E-Mail']) ?></small>
                            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                        </td>
                        <td><small><?= e($kr['Post Code'] ?? '') ?></small></td>
                        <td><?= e($kr['City'] ?? '') ?></td>
                        <td><small><?= e($kr['Country_Region Code'] ?? '') ?></small></td>
                        <td>
                            <?php if ($kisStatus !== ''): ?>
                            <span class="badge <?= strtoupper($kisStatus) === 'OK' ? 'bg-success' : 'bg-secondary' ?>" style="font-size:.7rem;"><?= e($kisStatus) ?></span>
                            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                        </td>
                        <td class="text-end pe-3">
                            <?php if (!$isOrphan): ?>
                            <span class="badge bg-success bg-opacity-10 text-success border border-success" style="font-size:.7rem;">In Mitglieder</span>
                            <?php else: ?>
                                <?php if ($statusIsOk): ?>
                                <span class="badge bg-danger" style="font-size:.7rem;"><i class="bi bi-exclamation-triangle-fill me-1"></i>Dringend prüfen</span>
                                <?php else: ?>
                                <span class="badge bg-success bg-opacity-75 text-white" style="font-size:.7rem;">Status "<?= e($kisStatus) ?>" wird nicht berücksichtigt</span>
                                <?php endif; ?>
                            <?php endif; ?>
                            <a href="kis.php?action=view&no=<?= urlencode($kr['No_'] ?? '') ?>" class="btn btn-outline-secondary btn-action ms-1" style="font-size:.75rem;padding:.15rem .45rem;">KIS</a>
                        </td>
                    </tr>
                    <?php if ($isOrphan): ?>
                    <tr>
                        <td colspan="9" class="p-0">
                            <?php if ($statusIsOk): ?>
                            <div class="alert alert-danger mb-0 py-2 px-3 rounded-0 border-0 border-start border-danger border-4" style="font-size:.82rem;">
                                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                                <strong>Dringend prüfen:</strong> Diese Person ist in der KIS-Mitgliederliste (Status: <strong><?= $kisStatus !== '' ? e($kisStatus) : 'OK' ?></strong>), hat aber keinen Datensatz in der Mitgliederverwaltung.
                                <?php if (!empty($kr['E-Mail'])): ?>
                                <a href="index.php?action=create&email=<?= urlencode($kr['E-Mail']) ?>" class="btn btn-danger btn-sm ms-2 py-0">Jetzt anlegen</a>
                                <?php endif; ?>
                            </div>
                            <?php else: ?>
                            <div class="alert alert-success mb-0 py-2 px-3 rounded-0 border-0 border-start border-success border-4" style="font-size:.82rem;">
                                <i class="bi bi-info-circle me-2"></i>
                                Der Status <strong>&bdquo;<?= e($kisStatus) ?>&ldquo;</strong> wird nicht berücksichtigt — kein Handlungsbedarf.
                            </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($nlRows)): ?>
    <div class="mt-4">
        <h6 class="text-muted mb-2" style="font-size:.82rem;text-transform:uppercase;letter-spacing:.05em;">
            <i class="bi bi-envelope-at-fill me-1" style="color:#0d6efd;"></i>
            Newsletter-Tabelle
            <span class="badge bg-secondary ms-1" style="font-size:.7rem;"><?= count($nlRows) ?></span>
        </h6>
        <div class="card">
            <div class="card-body p-0">
                <div class="table-responsive">
                <table class="table table-hover table-sm mb-0" style="font-size:.84rem;">
                    <thead>
                        <tr>
                            <th class="ps-3">E-Mail</th>
                            <th>Vorname</th><th>Nachname</th>
                            <th>Zeitstempel</th><th>Remove</th>
                            <th>Nachricht</th>
                            <th class="text-end pe-3">Benutzer</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($nlRows as $nr):
                        $hasUser = ($nr['user_uid'] ?? null) !== null;
                        $remove  = trim((string)($nr['remove'] ?? ''));
                        $isCancelled = in_array($remove, ['1', 'cancel'], true);
                    ?>
                    <tr<?= !$hasUser ? ' class="table-warning"' : '' ?>>
                        <td class="ps-3">
                            <small><?= e($nr['email'] ?? '') ?></small>
                        </td>
                        <td><?= e($nr['firstname'] ?? '') ?></td>
                        <td><?= e($nr['lastname'] ?? '') ?></td>
                        <td class="text-muted"><small><?= e($nr['timestamp'] ? date('d.m.Y H:i', strtotime($nr['timestamp'])) : '–') ?></small></td>
                        <td>
                            <?php if ($isCancelled): ?>
                            <span class="badge bg-danger bg-opacity-75" style="font-size:.7rem;"><?= e($remove) ?></span>
                            <?php elseif ($remove !== ''): ?>
                            <span class="badge bg-secondary" style="font-size:.7rem;"><?= e($remove) ?></span>
                            <?php else: ?>
                            <span class="badge bg-success bg-opacity-10 text-success" style="font-size:.7rem;">aktiv</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php
                                $msg = (string)($nr['message'] ?? '');
                                $preview = mb_strlen($msg) > 40 ? mb_substr($msg, 0, 40) . '…' : $msg;
                            ?>
                            <small class="text-muted"><?= e($preview) ?></small>
                            <?php if (mb_strlen($msg) > 40): ?>
                                <i class="bi bi-info-circle ms-1 text-secondary nl-msg-pop"
                                   style="cursor:pointer;font-size:.8rem"
                                   data-bs-toggle="popover"
                                   data-bs-trigger="hover focus"
                                   data-bs-placement="left"
                                   data-bs-html="false"
                                   title="Nachricht"
                                   data-bs-content="<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>"></i>
                            <?php endif; ?>
                        </td>
                        <td class="text-end pe-3">
                            <?php if ($hasUser): ?>
                            <a href="index.php?action=view&uid=<?= (int)$nr['user_uid'] ?>"
                               class="btn btn-outline-primary btn-action" style="font-size:.75rem;padding:.15rem .45rem;">
                                Profil
                            </a>
                            <?php else: ?>
                            <span class="badge bg-warning text-dark" style="font-size:.7rem;">
                                <i class="bi bi-person-x me-1"></i>Kein Benutzer
                            </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script>
    document.querySelectorAll('.nl-msg-pop').forEach(function (el) { new bootstrap.Popover(el); });
    </script>

    <?php
    layoutEnd();
}

// ============================================================
// BENUTZER ANSEHEN
// ============================================================

/**
 * Erkennt einen Hex-String, der UTF-8-kodierten JSON-Text enthält, und gibt ihn
 * als hübsch formatiertes JSON zurück. Kein Hex-JSON → null (keine False-Positives
 * bei reinen Zahlen/Tokens, da nur gültiges JSON akzeptiert wird).
 */
function uhDecodeHexJson(string $s): ?string {
    $s = trim($s);
    if ($s === '' || (strlen($s) % 2) !== 0 || strlen($s) < 8 || !ctype_xdigit($s)) return null;
    $bin = @hex2bin($s);
    if ($bin === false || !mb_check_encoding($bin, 'UTF-8')) return null;
    $j = json_decode($bin, true);
    return is_array($j) ? json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
}

/** Bereitet einen Änderungswert für die Anzeige auf: Hex→JSON als aufklappbares <pre>. */
function uhRenderValue(string $v): string {
    if ($v === '') return '∅';
    $pretty = uhDecodeHexJson($v);
    if ($pretty !== null) {
        return '<details><summary class="text-muted small" style="cursor:pointer">JSON aufbereitet</summary>'
             . '<pre class="mt-1 mb-0 small" style="max-height:220px;overflow:auto;white-space:pre-wrap;word-break:break-word;">'
             . e($pretty) . '</pre></details>';
    }
    return e($v);
}

function renderView(array $user, array $orders = [], array $nlEntries = [], array $issues = [], array $fixable = [], array $frbEntries = [], bool $showPassword = false, array $mailerEntries = [], array $accessLog = [], ?array $kisRecord = null, array $ssEntries = [], bool $isMember = false, array $syncDiff = [], array $shopSessions = [], array $matEntries = [], ?string $kisSyncId = null, array $historyEntries = [], ?array $bcContact = null): void {
    $headLabel = strtolower(trim($user['status'] ?? '')) === 'kein mitglied' ? 'Kontakt' : 'Mitglied';
    layoutStart($headLabel . ' #' . $user['uid'], 'list');

    $contactAccess=null;
    if (hasModule('mitglieder') && filter_var(trim((string)($user['email']??'')), FILTER_VALIDATE_EMAIL)) {
        require_once __DIR__.'/adapter_access.php';
        try { $contactAccess=adapterAccessAllowed(getDb(), (string)$user['email']); }
        catch (Throwable $error) { error_log('Contact access lookup failed: '.get_class($error)); }
    }

    // Gesamtbetrag berechnen
    $totalAmount = 0;
    foreach ($orders as $o) { $totalAmount += (float)($o['betrag'] ?? 0); }
    ?>
    <?php if ($contactAccess === true): ?>
    <div class="alert alert-warning rounded-0 border-0 border-start border-4 border-warning mb-3 fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2" role="status">
        <span><i class="bi bi-person-check me-2" aria-hidden="true"></i>Dieser Zugang ist manuell freigeschaltet</span>
        <a href="adapter_access_admin.php" class="alert-link ms-auto">Zur Freischaltseite <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></a>
    </div>
    <?php endif; ?>
    <div class="mb-3">
        <a href="javascript:history.back()" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Zurück</a>
        <a href="<?= memberUrl('edit', $user) ?>" class="btn btn-sm btn-warning"><i class="bi bi-pencil me-1"></i>Bearbeiten</a>
        <a href="history.php?q=<?= urlencode($user['email']) ?>&field=email" class="btn btn-sm btn-outline-info"><i class="bi bi-diagram-3 me-1"></i>Deep-Dive</a>
        <?php if ($contactAccess === false): ?>
            <form method="post" action="adapter_access_admin.php" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="allow">
                <input type="hidden" name="email" value="<?= e($user['email']) ?>">
                <input type="hidden" name="member_uid" value="<?= (int)$user['uid'] ?>">
                <input type="hidden" name="reason" value="Direkt aus der Kontaktansicht freigeschaltet">
                <button class="btn btn-sm btn-success" title="Neues Passwort erstellen, per E-Mail senden und Login ohne NAV-/BC-Mitgliedschaft erlauben"><i class="bi bi-person-check me-1"></i>E-Mail freischalten</button>
            </form>
        <?php endif; ?>
        <?php if (canDelete() && empty($user['protected_user'])): ?>
        <button class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#deleteModal"><i class="bi bi-trash me-1"></i>Löschen</button>
        <?php endif; ?>
        <?php if ($contactAccess === true || strtolower(trim($user['status'] ?? '')) !== 'kein mitglied'): ?>
        <button id="btn-send-token" class="btn btn-sm btn-success"
                onclick="sendAccessLink(<?= (int)$user['id'] ?>, <?= (int)$user['uid'] ?>, '<?= e($user['email']) ?>')">
            <i class="bi bi-link-45deg me-1"></i>Zugangslink senden
        </button>
        <?php endif; ?>
        <?php if ($isMember && in_array(strtolower(trim($user['status'] ?? '')), ['ok', 'frb_register']) && isAdmin()): ?>
        <a href="wallet.php?uid=<?= (int)$user['uid'] ?>" class="btn btn-sm btn-dark" title="Apple Wallet Pass herunterladen">
            <i class="bi bi-wallet2 me-1"></i>Apple Wallet
        </a>
        <?php endif; ?>
    </div>

    <?php
    if (!defined('DHS_MEMBER_LOGIN_LOG_VIEW')) define('DHS_MEMBER_LOGIN_LOG_VIEW', true);
    require __DIR__.'/member_login_logs_view.php';
    ?>

    <?php /* ── Business Central: vollständiger Live-Datensatz ──── */ ?>
    <?php if ($bcContact !== null): ?>
    <div class="card mb-4 border-primary-subtle">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-bc" aria-expanded="false">
            <span>
                <i class="bi bi-cloud-arrow-down me-2 text-primary"></i>Business Central (vollständiger Datensatz)
                <?php $bcNoHead = trim((string)($bcContact['no'] ?? '')); ?>
                <?php if ($bcNoHead !== ''): ?><span class="badge bg-primary bg-opacity-10 text-primary ms-2">Nr. <?= e($bcNoHead) ?></span><?php endif; ?>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse" id="section-bc">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <tbody>
                <?php foreach ($bcContact as $bk => $bv): ?>
                    <?php
                        if (is_bool($bv))        $disp = $bv ? 'true' : 'false';
                        elseif (is_array($bv))   $disp = (string)json_encode($bv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        elseif ($bv === null)    $disp = '';
                        else                     $disp = (string)$bv;
                        $isEmpty = ($disp === '');
                    ?>
                    <tr>
                        <td class="text-muted ps-3" style="width:240px;font-size:.82rem;"><?= e((string)$bk) ?></td>
                        <td class="pe-3" style="font-size:.88rem;word-break:break-word;<?= $isEmpty ? 'color:#adb5bd;' : '' ?>"><?= $isEmpty ? '—' : e($disp) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        </div>
    </div>
    <?php endif; ?>

    <?php /* ── Validierungs-Panel (nur für Admins) ─────────────── */ ?>
    <?php if (isAdmin()): ?>
    <?php if (empty($issues)): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 py-2 mb-4" role="alert">
        <i class="bi bi-check-circle-fill"></i>
        <span>Datensatz ist vollständig und konsistent.</span>
    </div>
    <?php else: ?>
    <div class="card mb-4 border-warning">
        <div class="card-header bg-warning bg-opacity-10 text-warning fw-bold py-2">
            <i class="bi bi-exclamation-triangle me-2"></i>Datensatz-Check — <?= count($issues) ?> Hinweis<?= count($issues) !== 1 ? 'e' : '' ?> gefunden
        </div>
        <div class="card-body py-2 px-3">
            <?php foreach ($issues as $issue): ?>
            <div class="d-flex align-items-start gap-2 py-1">
                <?php if ($issue['type'] === 'error'): ?>
                <i class="bi bi-x-circle-fill text-danger mt-1 flex-shrink-0"></i>
                <?php else: ?>
                <i class="bi bi-exclamation-circle text-warning mt-1 flex-shrink-0"></i>
                <?php endif; ?>
                <div>
                    <span class="small"><?= $issue['msg'] ?></span>
                    <?php if (!empty($issue['dupes'])): ?>
                    <table class="table table-sm table-bordered mt-1 mb-0" style="font-size:.8rem;">
                        <thead><tr><th>UID</th><th>ID</th><th>Name</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($issue['dupes'] as $d): ?>
                        <tr>
                            <td><a href="<?= memberUrl('view', $d) ?>"><?= e($d['uid']) ?></a></td>
                            <td><?= e($d['id']) ?></td>
                            <td><?= e($d['firstname']) ?> <?= e($d['lastname']) ?></td>
                            <td><?= e($d['status']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if (!empty($fixable)): ?>
        <div class="card-footer bg-transparent py-2">
            <form method="POST" action="index.php?action=fix_member">
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="hidden" name="uid" value="<?= (int)$user['uid'] ?>">
                <button type="submit" class="btn btn-sm btn-warning">
                    <i class="bi bi-wrench me-1"></i>Korrekturen anwenden (<?= count($fixable) ?> automatisch behebbar)
                </button>
            </form>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($kisSyncId !== null): ?>
    <div class="alert alert-info d-flex align-items-center gap-3 mb-4 py-2" role="alert">
        <i class="bi bi-arrow-left-right flex-shrink-0"></i>
        <div class="flex-grow-1 small">
            <strong>KIS-Abgleich:</strong>
            Aktuelle ID <code><?= e($user['id'] ?: '(leer)') ?></code>
            &rarr; KIS-No_ <code><?= e($kisSyncId) ?></code>
        </div>
        <form method="POST" action="index.php?action=fix_member" class="d-inline flex-shrink-0">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="uid"       value="<?= (int)$user['uid'] ?>">
            <input type="hidden" name="fix_type"  value="sync_id">
            <input type="hidden" name="kis_id"    value="<?= e($kisSyncId) ?>">
            <button type="submit" class="btn btn-sm btn-info text-white">
                <i class="bi bi-check2 me-1"></i>ID übernehmen
            </button>
        </form>
    </div>
    <?php endif; ?>

    <div class="row g-4">
        <?php /* ── Persönliche Daten ─── */ ?>
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-person me-2"></i>Persönliche Daten</h6>
                <table class="table table-sm table-borderless mb-0">
                    <tr><td class="text-muted" style="width:140px;">UID</td><td><code><?= e($user['uid']) ?></code></td></tr>
                    <tr><td class="text-muted">ID</td><td><?= e($user['id']) ?></td></tr>
                    <tr><td class="text-muted">Anrede</td><td><?= e($user['salutation']) ?: '<span class="text-danger small">nicht gesetzt</span>' ?></td></tr>
                    <tr><td class="text-muted">Titel</td><td><?= e($user['title']) ?></td></tr>
                    <tr><td class="text-muted">Vorname</td><td><strong><?= e($user['firstname']) ?></strong></td></tr>
                    <tr><td class="text-muted">Nachname</td><td><strong><?= e($user['lastname']) ?></strong></td></tr>
                    <tr><td class="text-muted">Name</td><td><?= e($user['name']) ?></td></tr>
                    <tr><td class="text-muted">Geburtsdatum</td><td><?= e(!empty($user['birthdate']) ? date('d.m.Y', strtotime($user['birthdate'])) : '—') ?></td></tr>
                    <tr><td class="text-muted">Quelle</td><td><?= e($user['source']) ?></td></tr>
                    <tr><td class="text-muted">Geschützt</td><td><?= !empty($user['protected_user']) ? '<span class="badge bg-danger">Ja</span>' : 'Nein' ?></td></tr>
                </table>
            </div>
        </div>

        <?php /* ── Adresse ─── */ ?>
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-geo-alt me-2"></i>Adresse</h6>
                <table class="table table-sm table-borderless mb-0">
                    <tr><td class="text-muted" style="width:140px;">Straße</td><td><?= e($user['street']) ?> <?= e($user['streetno']) ?></td></tr>
                    <tr><td class="text-muted">PLZ / Stadt</td><td><?= e($user['zipcode']) ?> <?= e($user['city']) ?></td></tr>
                    <tr><td class="text-muted">Land</td><td><?= e($user['country']) ?: '<span class="text-danger small">nicht gesetzt</span>' ?></td></tr>
                    <?php if (!empty($user['streetneu']) || !empty($user['cityneu'])): ?>
                    <tr><td colspan="2" class="pt-3 pb-0"><strong class="small text-muted text-uppercase">Neue Adresse</strong></td></tr>
                    <tr><td class="text-muted">Straße (neu)</td><td><?= e($user['streetneu']) ?> <?= e($user['housenumberneu']) ?></td></tr>
                    <tr><td class="text-muted">PLZ / Stadt (neu)</td><td><?= e($user['zipcodeneu']) ?> <?= e($user['cityneu']) ?></td></tr>
                    <tr><td class="text-muted">Land (neu)</td><td><?= e($user['countryneu']) ?></td></tr>
                    <?php endif; ?>
                </table>

                <?php
                /* ── Adresse aus Business Central (lokal, per E-Mail gematcht) ── */
                $bcContact = bcFindContactForUser(getDb(), $user);
                if ($bcContact !== null):
                    $bcStreet  = trim(($bcContact['address'] ?? '') . ' ' . ($bcContact['address2'] ?? ''));
                    $bcZipCity = trim(($bcContact['postCode'] ?? '') . ' ' . ($bcContact['city'] ?? ''));
                    $bcCountry = trim((string)($bcContact['countryRegionCode'] ?? ''));
                ?>
                <div class="mt-3 pt-3 border-top">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <strong class="small text-muted text-uppercase d-block mb-1">
                                <i class="bi bi-box-arrow-in-down me-1"></i>Adresse aus Business Central
                                <?php if (($bcContact['_match'] ?? '') === 'email'): ?>
                                    <span class="badge bg-success bg-opacity-10 text-success ms-1" title="Eindeutig über E-Mail gefunden">E-Mail</span>
                                <?php else: ?>
                                    <span class="badge bg-warning bg-opacity-25 text-dark ms-1" title="Heuristisch über Nachname + PLZ gefunden – bitte prüfen">Name + PLZ</span>
                                <?php endif; ?>
                            </strong>
                            <div class="small">
                                <?= $bcStreet !== '' ? e($bcStreet) : '<span class="text-muted">— keine Straße —</span>' ?><br>
                                <?= e($bcZipCity) ?><?php if ($bcCountry !== ''): ?><br><?= e($bcCountry) ?><?php endif; ?>
                            </div>
                        </div>
                        <form method="post" action="index.php?action=apply_bc_address" class="m-0 flex-shrink-0"
                              onsubmit="return confirm('BC-Adresse in die Mitgliedsdaten übernehmen und speichern?');">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                            <input type="hidden" name="uid" value="<?= (int)($user['uid'] ?? 0) ?>">
                            <button type="submit" class="btn btn-sm btn-success">
                                <i class="bi bi-check2-square me-1"></i>Übernehmen
                            </button>
                        </form>
                    </div>
                    <div class="form-text mt-1">
                    </div>
                </div>
                <?php else: ?>
                <div class="mt-3 pt-3 border-top">
                    <strong class="small text-muted text-uppercase d-block mb-1">
                        <i class="bi bi-box-arrow-in-down me-1"></i>Adresse aus Business Central
                    </strong>
                    <div class="small text-muted">
                        <i class="bi bi-search me-1"></i>Kein passender BC-Contact gefunden
                        (Zuordnung über E-Mail bzw. Nachname + PLZ — erfordert einen BC-Vollabruf
                        und den einmaligen <a href="bc_contacts.php">Suchindex-Aufbau</a>).
                    </div>
                </div>
                <?php endif; ?>

                <div class="mt-2">
                    <button type="button" class="btn btn-sm btn-outline-primary addr-check-btn"
                            data-street="<?= e(trim(($user['street'] ?? '') . ' ' . ($user['streetno'] ?? ''))) ?>"
                            data-zip="<?= e($user['zipcode'] ?? '') ?>"
                            data-city="<?= e($user['city'] ?? '') ?>"
                            data-country="<?= e($user['country'] ?? '') ?>">
                        <i class="bi bi-geo-alt-fill me-1"></i>Adresse prüfen
                    </button>
                    <div class="addr-check-result mt-2"></div>
                </div>
                <?php if (!empty($user['streetneu']) || !empty($user['cityneu'])): ?>
                <div class="mt-2">
                    <button type="button" class="btn btn-sm btn-outline-primary addr-check-btn"
                            data-street="<?= e(trim(($user['streetneu'] ?? '') . ' ' . ($user['housenumberneu'] ?? ''))) ?>"
                            data-zip="<?= e($user['zipcodeneu'] ?? '') ?>"
                            data-city="<?= e($user['cityneu'] ?? '') ?>"
                            data-country="<?= e($user['countryneu'] ?? '') ?>">
                        <i class="bi bi-geo-alt me-1"></i>Neue Adresse prüfen
                    </button>
                    <div class="addr-check-result mt-2"></div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <script>
        (function () {
            const ADDR_CSRF = <?= json_encode(csrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
            const esc = s => { const d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; };
            const toRegion = c => {
                c = (c || '').trim();
                if (!c) return 'DE';
                if (c.length === 2) return c.toUpperCase();
                const m = { 'deutschland':'DE','germany':'DE','österreich':'AT','austria':'AT','schweiz':'CH','switzerland':'CH' };
                return m[c.toLowerCase()] || c;
            };
            function render(orig, d) {
                const fields = [['address','Straße'],['postCode','PLZ'],['city','Ort'],['regionCode','Land']];
                let rows = '', anyChange = false;
                fields.forEach(([k, label]) => {
                    const o = (orig[k] || '').trim();
                    const c = (d.corrected[k] || '').trim();
                    if (o === '' && c === '') return;
                    const changed = c !== '' && o.toLowerCase() !== c.toLowerCase();
                    if (changed) anyChange = true;
                    rows += '<tr class="' + (changed ? 'table-warning' : '') + '">'
                        + '<th class="text-nowrap pe-3" style="width:22%">' + label + '</th>'
                        + '<td style="width:39%">' + esc(o || '—') + '</td>'
                        + '<td style="width:39%">' + (changed ? '<strong>' + esc(c || '—') + '</strong>' : esc(c || o || '—')) + '</td>'
                        + '</tr>';
                });
                const badge = d.hasIssues
                    ? '<span class="badge bg-warning text-dark"><i class="bi bi-exclamation-triangle me-1"></i>Nicht eindeutig bestätigt</span>'
                    : '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Im Verzeichnis gefunden</span>';
                let html = '<div class="mb-2">' + badge + '</div>';
                html += '<div class="small mb-2">' + esc(d.message || '') + ' Hausnummern werden nicht auf Existenz geprüft.</div>';
                if (d.formattedAddress) html += '<div class="small text-muted mb-2"><i class="bi bi-geo-alt me-1"></i>' + esc(d.formattedAddress) + '</div>';
                html += '<table class="table table-sm align-middle mb-1"><thead><tr><th></th><th>Original</th><th>Vorschlag</th></tr></thead><tbody>' + rows + '</tbody></table>';
                if (!anyChange && !d.hasIssues) html += '<div class="small text-success"><i class="bi bi-check2 me-1"></i>Keine Korrektur nötig.</div>';
                return html;
            }
            document.querySelectorAll('.addr-check-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    const out = btn.parentElement.querySelector('.addr-check-result');
                    const addr = {
                        address: btn.dataset.street || '',
                        address2: '',
                        postCode: btn.dataset.zip || '',
                        city: btn.dataset.city || '',
                        regionCode: toRegion(btn.dataset.country),
                        member_uid: '<?= (int)$user['uid'] ?>'
                    };
                    const original = btn.innerHTML;
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Prüfe …';
                    out.innerHTML = '';
                    const body = new URLSearchParams(Object.assign({ csrf_token: ADDR_CSRF }, addr));
                    fetch('index.php?action=validate_address', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body
                    }).then(r => r.text()).then(text => {
                        let d;
                        try { d = JSON.parse(text); }
                        catch (e) {
                            const snippet = (text || '(leere Antwort)').slice(0, 600);
                            out.innerHTML = '<div class="alert alert-danger py-2 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Unerwartete Server-Antwort (kein JSON):'
                                + '<pre class="mb-0 mt-1 small" style="white-space:pre-wrap;max-height:200px;overflow:auto">' + esc(snippet) + '</pre></div>';
                            return;
                        }
                        if (!d.ok) { out.innerHTML = '<div class="alert alert-danger py-2 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>' + esc(d.error || 'Fehler') + '</div>'; return; }
                        out.innerHTML = render(addr, d);
                    }).catch(err => { out.innerHTML = '<div class="alert alert-danger py-2 mb-0">' + esc(String(err)) + '</div>'; })
                      .finally(() => { btn.disabled = false; btn.innerHTML = original; });
                });
            });

        })();
        </script>

        <?php /* ── Kontakt & Konto ─── */ ?>
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-envelope me-2"></i>Kontakt &amp; Konto</h6>
                <table class="table table-sm table-borderless mb-0">
                    <tr><td class="text-muted" style="width:140px;">E-Mail</td><td><a href="mailto:<?= e($user['email']) ?>" data-email="<?= e($user['email']) ?>"><?= e($user['email']) ?></a></td></tr>
                    <tr><td class="text-muted">Status</td><td><span class="badge bg-secondary bg-opacity-10 text-dark"><?= e($user['status']) ?></span></td></tr>
                    <tr><td class="text-muted">Newsletter</td><td><?= e($user['newsletter']) ?></td></tr>
                    <tr>
                        <td class="text-muted">Passwort</td>
                        <td>
                        <?php if (isAdmin()): ?>
                            <code class="user-select-all text-danger"><?= e($user['password']) ?></code>
                            <small class="text-muted ms-1">(Hash)</small>
                        <?php else:
                            $pwVal = trim($user['password'] ?? '');
                            $defaultCredential = $pwVal !== '' ? env('DEFAULT_MEMBER_CREDENTIAL') : '';
                            if ($pwVal === '' || ($defaultCredential !== '' && $pwVal === $defaultCredential)): ?>
                            <span class="badge bg-warning text-dark">Initial</span>
                            <?php elseif ($defaultCredential === ''):
                                error_log('Passwortstatus nicht bestimmbar: DEFAULT_MEMBER_CREDENTIAL fehlt.'); ?>
                            <span class="badge bg-warning text-dark">Status unbekannt (Konfiguration fehlt)</span>
                            <?php else: ?>
                            <span class="badge bg-success">Gesetzt</span>
                            <?php endif; ?>
                        <?php endif; ?>
                        </td>
                    </tr>
                </table>
            </div>
        </div>

        <?php /* ── Tokens & System ─── */ ?>
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-key me-2"></i>Tokens &amp; System</h6>
                <table class="table table-sm table-borderless mb-0">
                    <tr>
                        <td class="text-muted" style="width:140px;">access_token</td>
                        <td>
                            <?php if (empty($user['access_token'])): ?>
                                <span class="text-danger small">nicht gesetzt</span>
                            <?php else: ?>
                                <code class="small"><?= e($user['access_token']) ?></code>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="text-muted">onetimetoken</td>
                        <td>
                            <?php if (empty($user['onetimetoken'])): ?>
                                <span class="text-danger small">nicht gesetzt</span>
                            <?php else: ?>
                                <code class="small" id="member-onetimetoken"><?= e($user['onetimetoken']) ?></code>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr><td class="text-muted">Erstellt</td><td><?= e($user['timestamp']) ?></td></tr>
                    <tr><td class="text-muted">Historie</td><td><small><?= nl2br(e($user['history'])) ?></small></td></tr>
                </table>
            </div>
        </div>
    </div>

    <!-- ── Bestellungen (z2) ──────────────────────────────── -->
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-orders" aria-expanded="false">
            <span>
                <i class="bi bi-cart3 me-2"></i>Bestellungen
                <span class="badge bg-primary bg-opacity-10 text-primary ms-2"><?= count($orders) ?></span>
                <?php if (!empty($orders)): ?>
                <span class="text-muted small ms-3">Gesamt <?= number_format($totalAmount, 2, ',', '.') ?> &euro;</span>
                <?php endif; ?>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse" id="section-orders">
        <?php if (empty($orders)): ?>
        <div class="card-body text-center text-muted py-4">
            <i class="bi bi-inbox" style="font-size:2rem;"></i>
            <p class="mb-0 mt-2">Keine Bestellungen vorhanden.</p>
        </div>
        <?php else: ?>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Best.-ID</th>
                        <th>Datum</th>
                        <th>Medium</th>
                        <th>Codierung</th>
                        <th>Identifikation</th>
                        <th>Firma/Privat</th>
                        <th class="text-end">Betrag</th>
                        <th>Zahlung</th>
                        <th>Bearbeitet</th>
                        <th>Transferred</th>
                        <th class="text-end pe-3">Details</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($orders as $idx => $o): ?>
                <tr>
                    <td class="ps-3"><code><?= e($o['id']) ?></code></td>
                    <td class="text-nowrap"><?= e($o['timestamp'] ? date('d.m.Y H:i', strtotime($o['timestamp'])) : '-') ?></td>
                    <td><?= e($o['medium']) ?></td>
                    <td><small><?= e($o['mediumcodierung']) ?></small></td>
                    <td><small><?= e($o['identifikation']) ?></small></td>
                    <td><span class="badge bg-secondary bg-opacity-10 text-dark badge-status"><?= e($o['firmaprivat']) ?></span></td>
                    <td class="text-end fw-semibold"><?= number_format((float)($o['betrag'] ?? 0), 2, ',', '.') ?> &euro;</td>
                    <td><?= e($o['zahlungsmethode']) ?></td>
                    <td>
                        <?php if (!empty($o['bearbeitet'])): ?>
                            <span class="badge bg-success bg-opacity-10 text-success badge-status"><?= e($o['bearbeitet']) ?></span>
                        <?php else: ?>
                            <span class="badge bg-warning bg-opacity-10 text-warning badge-status">offen</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($o['transferred'])): ?>
                            <span class="badge bg-info bg-opacity-10 text-info badge-status"><?= e($o['transferred']) ?></span>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end pe-3">
                        <button class="btn btn-outline-primary btn-action" type="button"
                                data-bs-toggle="collapse" data-bs-target="#orderDetail<?= $idx ?>">
                            <i class="bi bi-chevron-down"></i>
                        </button>
                    </td>
                </tr>
                <tr class="collapse" id="orderDetail<?= $idx ?>">
                    <td colspan="11" class="bg-light px-4 py-3">
                        <div class="row g-4">
                            <div class="col-md-4">
                                <small class="text-muted d-block fw-semibold mb-1">Besteller</small>
                                <small>
                                    <?= e($o['anrede']) ?> <?= e($o['titel']) ?><br>
                                    <?= e($o['vorname']) ?> <?= e($o['nachname']) ?><br>
                                    <?php if (!empty($o['institution'])): ?><?= e($o['institution']) ?><br><?php endif; ?>
                                    <?php if (!empty($o['adresszusatz'])): ?><?= e($o['adresszusatz']) ?><br><?php endif; ?>
                                    <?= e($o['strasse']) ?><br>
                                    <?= e($o['plz']) ?> <?= e($o['ort']) ?><br>
                                    <?= e($o['land']) ?>
                                </small>
                            </div>
                            <div class="col-md-4">
                                <small class="text-muted d-block fw-semibold mb-1">Zahlungsdaten</small>
                                <small>
                                    <strong>Methode:</strong> <?= e($o['zahlungsmethode']) ?><br>
                                    <?php if (!empty($o['kontoinhaber'])): ?><strong>Inhaber:</strong> <?= e($o['kontoinhaber']) ?><br><?php endif; ?>
                                    <?php if (!empty($o['bank'])): ?><strong>Bank:</strong> <?= e($o['bank']) ?><br><?php endif; ?>
                                    <?php if (!empty($o['konto'])): ?><strong>Konto:</strong> <?= e($o['konto']) ?><br><?php endif; ?>
                                    <?php if (!empty($o['blz'])): ?><strong>BLZ:</strong> <?= e($o['blz']) ?><br><?php endif; ?>
                                </small>
                            </div>
                            <div class="col-md-4">
                                <small class="text-muted d-block fw-semibold mb-1">Weitere Infos</small>
                                <small>
                                    <strong>Anzahl Privat:</strong> <?= e($o['anzahlprivate']) ?><br>
                                    <strong>MNR:</strong> <?= e($o['mnr']) ?><br>
                                    <strong>Mitglied:</strong> <?= e($o['mitgliedchecked']) ?><br>
                                    <?php if (!empty($o['weitere_bestellungen'])): ?><strong>Weitere:</strong> <?= e($o['weitere_bestellungen']) ?><br><?php endif; ?>
                                </small>
                                <?php if (!empty($o['strasse_alt']) || !empty($o['city_alt'])): ?>
                                <small class="text-muted d-block fw-semibold mt-2 mb-1">Alte Adresse</small>
                                <small>
                                    <?= e($o['strasse_alt']) ?> <?= e($o['hausnummer_alt']) ?><br>
                                    <?= e($o['plz_alt']) ?> <?= e($o['ort_alt'] ?? $o['city_alt'] ?? '') ?><br>
                                    <?= e($o['land_alt']) ?>
                                </small>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>
        </div><!-- /collapse orders -->
    </div>

    <!-- ── Newsletter-Sperren ────────────────────────────────── -->
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-nl" aria-expanded="false">
            <span>
                <i class="bi bi-envelope-x me-2"></i>Newsletter-Sperren
                <span class="badge bg-<?= empty($nlEntries) ? 'secondary' : 'danger' ?> bg-opacity-10 text-<?= empty($nlEntries) ? 'secondary' : 'danger' ?> ms-2"><?= count($nlEntries) ?></span>
            </span>
            <span class="d-flex align-items-center gap-2">
            <?php if (!empty($nlEntries) && canDelete()): ?>
            <button class="btn btn-sm btn-outline-danger" onclick="event.stopPropagation()"
                    data-bs-toggle="modal" data-bs-target="#nlResetModal">
                <i class="bi bi-x-circle me-1"></i>NL-Sperre zurücksetzen
            </button>
            <?php endif; ?>
            <i class="bi bi-chevron-down"></i>
            </span>
        </div>
        <div class="collapse" id="section-nl">
        <?php if (empty($nlEntries)): ?>
        <div class="card-body text-center text-muted py-4">
            <i class="bi bi-check-circle" style="font-size:2rem;"></i>
            <p class="mb-0 mt-2">Keine Newsletter-Sperren vorhanden.</p>
        </div>
        <?php else: ?>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Vorname</th>
                        <th>Nachname</th>
                        <th>E-Mail</th>
                        <th>Remove</th>
                        <th>Company</th>
                        <th>Zeitstempel</th>
                        <th>Nachricht</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($nlEntries as $nl): ?>
                <tr>
                    <td class="ps-3"><?= e($nl['firstname']) ?></td>
                    <td><?= e($nl['lastname']) ?></td>
                    <td><?= e($nl['email']) ?></td>
                    <td><?= e($nl['remove']) ?></td>
                    <td><?= e($nl['company']) ?></td>
                    <td class="text-muted small text-nowrap"><?= e($nl['timestamp'] ? date('d.m.Y H:i', strtotime($nl['timestamp'])) : '-') ?></td>
                    <td>
                        <?php
                            $msg = (string)($nl['message'] ?? '');
                            $preview = mb_strlen($msg) > 40 ? mb_substr($msg, 0, 40) . '…' : $msg;
                        ?>
                        <small class="text-muted"><?= e($preview) ?></small>
                        <?php if (mb_strlen($msg) > 40): ?>
                            <i class="bi bi-info-circle ms-1 text-secondary"
                               style="cursor:pointer;font-size:.8rem"
                               data-bs-toggle="popover"
                               data-bs-trigger="hover focus"
                               data-bs-placement="left"
                               data-bs-html="false"
                               title="Nachricht"
                               data-bs-content="<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>"></i>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>
        </div><!-- /collapse nl -->
    </div>

    <?php /* ── FundraisingBox-Einträge ─────────────────────── */ ?>
    <?php if (!empty($frbEntries)): ?>
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-frb" aria-expanded="false">
            <span>
                <i class="bi bi-cash-coin me-2"></i>FundraisingBox (frbobject)
                <span class="badge bg-info bg-opacity-10 text-info ms-2"><?= count($frbEntries) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse" id="section-frb">
        <div class="card-body p-0">
            <div class="table-responsive">
            <?php foreach ($frbEntries as $fidx => $frb): ?>
            <?php $frbCols = array_keys($frb); ?>
            <table class="table table-sm table-borderless mb-0 <?= $fidx > 0 ? 'border-top' : '' ?>">
                <tbody>
                <?php foreach ($frbCols as $col): ?>
                <?php if ($frb[$col] === null || $frb[$col] === '') continue; ?>
                <tr>
                    <td class="text-muted ps-3" style="width:180px;font-size:.82rem;"><?= e($col) ?></td>
                    <td class="pe-3" style="font-size:.88rem;">
                        <?php if ($col === 'raw_json'): ?>
                            <details><summary class="small text-muted" style="cursor:pointer">JSON anzeigen</summary><pre class="mt-1 small" style="max-height:200px;overflow:auto;"><?= e(json_encode(json_decode($frb[$col]), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre></details>
                        <?php else: ?>
                            <?= e($frb[$col]) ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endforeach; ?>
            </div>
        </div>
        </div><!-- /collapse frb -->
    </div>
    <?php endif; ?>

    <!-- ── An-/Abmeldungen ──────────────────────────────── -->
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-accesslog" aria-expanded="false">
            <span>
                <i class="bi bi-box-arrow-in-right me-2"></i>An-/Abmeldungen
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= count($accessLog) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse" id="section-accesslog">
        <?php if (empty($accessLog)): ?>
        <div class="card-body text-center text-muted py-4">
            <i class="bi bi-clock-history" style="font-size:2rem;"></i>
            <p class="mb-0 mt-2">Keine An-/Abmeldungen erfasst.</p>
        </div>
        <?php else: ?>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3" style="width:155px;">Zeitpunkt</th>
                        <th style="width:100px;">Aktion</th>
                        <th style="width:130px;">IP-Adresse</th>
                        <th>Browser / Client</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($accessLog as $log): ?>
                <tr>
                    <td class="ps-3 text-nowrap text-muted small"><?= e($log['created_at'] ? date('d.m.Y H:i:s', strtotime($log['created_at'])) : '-') ?></td>
                    <td>
                        <?php if ($log['action'] === 'login'): ?>
                        <span class="badge bg-success bg-opacity-10 text-success"><i class="bi bi-box-arrow-in-right me-1"></i>Anmeldung</span>
                        <?php else: ?>
                        <span class="badge bg-secondary bg-opacity-10 text-secondary"><i class="bi bi-box-arrow-right me-1"></i>Abmeldung</span>
                        <?php endif; ?>
                    </td>
                    <td class="small text-muted text-nowrap"><?= e($log['ip_address'] ?? '—') ?></td>
                    <td class="small text-muted" style="max-width:360px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= e($log['user_agent'] ?? '') ?>"><?= e($log['user_agent'] ?? '—') ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>
        </div><!-- /collapse accesslog -->
    </div>

    <!-- ── Änderungshistorie (user_history) ──────────────── -->
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-userhistory" aria-expanded="false">
            <span>
                <i class="bi bi-clock-history me-2"></i>Änderungshistorie
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= count($historyEntries) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse" id="section-userhistory">
        <?php if (empty($historyEntries)): ?>
        <div class="card-body text-center text-muted py-4">
            <i class="bi bi-clock-history" style="font-size:2rem;"></i>
            <p class="mb-0 mt-2">Keine Änderungen erfasst.</p>
        </div>
        <?php else: ?>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3" style="width:150px;">Zeitpunkt</th>
                        <th style="width:120px;">Aktion</th>
                        <th style="width:150px;">Bearbeiter</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $uhLabels = [
                    'create'     => ['Angelegt',   'success'],
                    'edit'       => ['Bearbeitet', 'primary'],
                    'password'   => ['Passwort',   'warning'],
                    'merge'      => ['Zusammengeführt', 'info'],
                    'bc_address' => ['BC-Adresse', 'info'],
                    'bc_insert'  => ['BC-Neu',     'success'],
                    'bc_update'  => ['BC-Update',  'primary'],
                    'bc_status'  => ['BC-Status',  'secondary'],
                ];
                foreach ($historyEntries as $h):
                    $act = (string)($h['action'] ?? '');
                    [$lbl, $c] = $uhLabels[$act] ?? [$act !== '' ? $act : '—', 'secondary'];
                    $raw  = (string)($h['activity'] ?? '');
                    $data = json_decode($raw, true);
                    if (!is_array($data)) {                 // evtl. hex-kodiertes JSON (Legacy)
                        $hx = uhDecodeHexJson($raw);
                        if ($hx !== null) $data = json_decode($hx, true);
                    }
                    $by   = is_array($data) ? (string)($data['by'] ?? '') : '';
                    $detail = '';
                    if (is_array($data)) {
                        if (!empty($data['changes']) && is_array($data['changes'])) {
                            $parts = [];
                            foreach ($data['changes'] as $f => $ch) {
                                $alt = is_array($ch) ? (string)($ch['alt'] ?? '') : '';
                                $neu = is_array($ch) ? (string)($ch['neu'] ?? '') : (string)$ch;
                                $parts[] = '<code>' . e((string)$f) . '</code>: ' . uhRenderValue($alt) . ' → ' . uhRenderValue($neu);
                            }
                            $detail = implode('<br>', $parts);
                        } elseif ($act === 'bc_status') {
                            $detail = e((string)($data['from'] ?? '∅')) . ' → <strong>' . e((string)($data['to'] ?? '')) . '</strong>'
                                    . (!empty($data['reason']) ? ' <span class="text-muted">(' . e((string)$data['reason']) . ')</span>' : '');
                        }
                        if (!empty($data['source'])) {
                            $detail .= ($detail !== '' ? '<br>' : '') . '<span class="text-muted small">Quelle: ' . e((string)$data['source']) . '</span>';
                        }
                        if ($detail === '') {   // unbekannte Struktur → komplettes JSON aufbereitet
                            $detail = '<details><summary class="text-muted small" style="cursor:pointer">JSON aufbereitet</summary>'
                                    . '<pre class="mt-1 mb-0 small" style="max-height:220px;overflow:auto;white-space:pre-wrap;word-break:break-word;">'
                                    . e((string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre></details>';
                        }
                    } elseif ($raw !== '') {
                        $detail = uhRenderValue($raw);   // kein JSON: ggf. Hex aufbereiten, sonst roh
                    }
                    if ($detail === '') $detail = '<span class="text-muted">—</span>';
                ?>
                <tr>
                    <td class="ps-3 text-nowrap text-muted small"><?= e(!empty($h['timestamp']) ? date('d.m.Y H:i:s', strtotime((string)$h['timestamp'])) : '—') ?></td>
                    <td><span class="badge bg-<?= $c ?> bg-opacity-10 text-<?= $c ?>"><?= e($lbl) ?></span></td>
                    <td class="small text-muted"><?= e($by !== '' ? $by : '—') ?></td>
                    <td class="small"><?= $detail ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>
        </div><!-- /collapse userhistory -->
    </div>

    <!-- ── E-Mails (mailer) ──────────────────────────────── -->
    <div class="card mt-4" id="mailer-section">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-mailer" aria-expanded="false">
            <span>
                <i class="bi bi-send me-2"></i>Gesendete E-Mails
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2" id="mailer-count"><?= count($mailerEntries) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse" id="section-mailer">
        <div id="mailer-body">
        <?php if (empty($mailerEntries)): ?>
        <div class="card-body text-center text-muted py-4">
            <i class="bi bi-envelope" style="font-size:2rem;"></i>
            <p class="mb-0 mt-2">Keine E-Mails vorhanden.</p>
        </div>
        <?php else: ?>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3" style="width:155px;">Datum</th>
                        <th>Betreff</th>
                        <th>SMTP-Antwort</th>
                        <th style="width:56px;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $_mDbN    = htmlspecialchars(getDb()->query("SELECT DATABASE()")->fetchColumn(), ENT_NOQUOTES, 'UTF-8');
                $_mEmail  = htmlspecialchars($user['email'] ?? '', ENT_NOQUOTES, 'UTF-8');
                $_mTotal  = count($mailerEntries);
                $_mSql    = "SELECT id, timestamp, address, subject,\n"
                          . "       content, smtp_response\n"
                          . "FROM   mailer\n"
                          . "WHERE  address = '{$_mEmail}'\n"
                          . "ORDER  BY timestamp DESC\n"
                          . "LIMIT  50";
                foreach ($mailerEntries as $idx => $ml):
                    $smtpOk = !empty($ml['smtp_response']) && smtpRespIsOk($ml['smtp_response']);
                    $smtpBadge = !empty($ml['smtp_response'])
                        ? '<span class="badge ' . ($smtpOk ? 'text-bg-success' : 'text-bg-danger') . ' font-monospace" title="' . e($ml['smtp_response']) . '">'
                          . e(substr(trim($ml['smtp_response']), 0, 60)) . '</span>'
                        : '<span class="text-muted">—</span>';
                    $popHtml = '<small>'
                        . '<b>Schema:</b> <code>' . $_mDbN . '</code>'
                        . '<hr style="margin:.4rem 0"><b>Abfrage:</b><pre>' . $_mSql . '</pre>'
                        . '<hr style="margin:.4rem 0"><span class="text-muted" style="font-size:.75em">'
                        . 'Datensatz: ID&nbsp;' . (int)$ml['id'] . ' &middot; Nr.&nbsp;' . ($idx + 1) . ' von ' . $_mTotal
                        . '</span></small>';
                    $popAttr = htmlspecialchars($popHtml, ENT_QUOTES, 'UTF-8');
                ?>
                <tr onclick="toggleMail(this,'mp-<?= $idx ?>')" style="cursor:pointer" class="mail-row">
                    <td class="ps-3 text-nowrap text-muted small"><?= e($ml['timestamp'] ? date('d.m.Y H:i', strtotime($ml['timestamp'])) : '-') ?></td>
                    <td class="small"><?= e($ml['subject']) ?></td>
                    <td class="small"><?= $smtpBadge ?></td>
                    <td class="text-end pe-2">
                        <i class="bi bi-info-circle text-muted me-1"
                           style="font-size:.78rem;cursor:help;vertical-align:middle"
                           tabindex="0"
                           onclick="event.stopPropagation()"
                           data-bs-toggle="popover"
                           data-bs-trigger="hover focus"
                           data-bs-placement="left"
                           data-bs-html="true"
                           data-bs-custom-class="sql-tip"
                           data-bs-title="SQL-Quelle"
                           data-bs-delay='{"show":200,"hide":100}'
                           data-bs-content="<?= $popAttr ?>"></i>
                        <i class="bi bi-chevron-down mail-chevron" style="transition:transform .2s"></i>
                    </td>
                </tr>
                <tr id="mp-<?= $idx ?>" style="display:none">
                    <td colspan="4" class="p-0">
                        <iframe srcdoc="<?= htmlspecialchars($ml['content'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                style="width:100%;border:0;min-height:200px;display:block;"
                                onload="autoResizeIframe(this)"></iframe>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>
        </div>
        <div class="card-body border-top">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <h6 class="mb-0"><i class="bi bi-journal-text me-2"></i>Mailserver-Versandprotokoll</h6>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="member-mail-logs-refresh">Logs aktualisieren</button>
            </div>
            <p class="small text-muted mb-2">Empfängerbezogene Mailserver-Logs aus der Datenbank (Cron-Import von mail.log, mail.info, mail.warn, mail.err inklusive Rotation). Der Webserver benötigt keine Leserechte auf /var/log. „Übergeben“ bestätigt die Annahme durch den nächsten Mailserver, nicht den Eingang im Postfach.</p>
            <div id="member-mail-logs-result" aria-live="polite" class="small text-muted">Die importierten Logs werden beim Öffnen dieses Bereichs geladen.</div>
        </div>
        </div><!-- /collapse mailer -->
    </div>

    <style>
    .section-toggle .bi-chevron-down { transition: transform .2s ease; }
    .section-toggle[aria-expanded="true"] .bi-chevron-down { transform: rotate(180deg); }
    .sql-tip { max-width: 480px !important; }
    .sql-tip .popover-body { font-size: .78rem; }
    .sql-tip pre { font-family: 'SFMono-Regular', Consolas, monospace; font-size: .71rem; background: #f5f6f7; border: 1px solid #e2e4e7; padding: .3rem .5rem; border-radius: 4px; margin: .3rem 0 0; white-space: pre; overflow-x: auto; }
    </style>

    <script>
    var memberMailLogsLoaded = false;
    var memberMailLogsLoading = false;
    function loadMemberMailLogs() {
        if (memberMailLogsLoading) return;
        memberMailLogsLoading = true;
        var button = document.getElementById('member-mail-logs-refresh');
        var result = document.getElementById('member-mail-logs-result');
        button.disabled = true;
        result.classList.remove('text-danger');
        result.textContent = 'Importierte Mail-Logs werden abgefragt …';
        fetch('index.php?action=member_mail_logs&uid=<?= (int)$user['uid'] ?>', {cache: 'no-store'})
        .then(function(response) {
            return response.json().then(function(data) {
                if (!response.ok || !data.ok) throw new Error(data.error || 'Mail-Log-Abfrage fehlgeschlagen.');
                return data;
            });
        })
        .then(function(data) {
            memberMailLogsLoaded = true;
            var warnings = data.warnings.map(function(warning) {
                return '<div class="alert alert-warning py-2 mb-2">' + escH(warning) + '</div>';
            }).join('');
            var labels = {sent: 'Übergeben', failed: 'Abgewiesen', deferred: 'Verzögert', info: 'Info'};
            var colors = {sent: 'success', failed: 'danger', deferred: 'warning', info: 'secondary'};
            var rows = data.entries.map(function(entry) {
                return '<tr><td><span class="badge text-bg-' + colors[entry.status] + '">' + labels[entry.status] + '</span></td>' +
                    '<td class="text-nowrap">' + escH(entry.files.join(', ')) + '</td>' +
                    '<td><code>' + escH(entry.queue || '—') + '</code></td>' +
                    '<td><pre class="mb-0 small" style="white-space:pre-wrap;overflow-wrap:anywhere">' + escH(entry.line) + '</pre></td></tr>';
            }).join('');
            result.innerHTML = warnings + '<p class="small text-muted">' + data.entries.length + ' Einträge für ' + escH(data.email) +
                ' · Letzter Cron-Import: ' + escH(data.imported_at || 'noch keiner') +
                ' · Quellen der Treffer: ' + escH(data.files.join(', ') || 'keine') + '</p>' +
                (rows ? '<div class="table-responsive" style="max-height:480px;overflow:auto"><table class="table table-sm"><thead><tr><th>Status</th><th>Quelle</th><th>Queue-ID</th><th>Logmeldung (neueste zuerst)</th></tr></thead><tbody>' +
                    rows + '</tbody></table></div>' : '<p class="mb-0">Keine passenden Einträge im importierten Bestand gefunden. Neue Meldungen erscheinen nach dem nächsten Cron-Import. Versand über einen externen Mailserver erscheint nicht zwingend in den lokalen Logs.</p>');
        })
        .catch(function(error) {
            result.textContent = error.message;
            result.classList.add('text-danger');
        })
        .finally(function() {
            memberMailLogsLoading = false;
            button.disabled = false;
        });
    }
    document.getElementById('member-mail-logs-refresh').addEventListener('click', loadMemberMailLogs);
    document.getElementById('section-mailer').addEventListener('shown.bs.collapse', function() {
        if (!memberMailLogsLoaded) loadMemberMailLogs();
    });

    function sendAccessLink(memberId, memberUid, memberEmail) {
        var btn = document.getElementById('btn-send-token');
        btn.disabled = true;
        btn.innerHTML = '<i class="bi bi-hourglass-split me-1"></i>Sende…';

        function buildErrorMessage(data) {
            if (!data || typeof data !== 'object') return 'Unbekannter Fehler beim Senden des Zugangslinks.';
            var parts = [];
            parts.push(data.error ? String(data.error) : 'Versand fehlgeschlagen');
            if (data.detail) parts.push(String(data.detail));
            if (data.hint) parts.push('Hinweis: ' + String(data.hint));
            if (data.diagnostic && typeof data.diagnostic === 'object') {
                if (data.diagnostic.http_status) parts.push('HTTP: ' + data.diagnostic.http_status);
                if (data.diagnostic.status_code) parts.push('Status-Code: ' + data.diagnostic.status_code);
                if (data.diagnostic.adapter_url) parts.push('Adapter-URL: ' + data.diagnostic.adapter_url);
                if (data.diagnostic.id !== undefined && data.diagnostic.uid !== undefined) {
                    parts.push('Mitglied id/uid: ' + data.diagnostic.id + '/' + data.diagnostic.uid);
                }
                if (data.diagnostic.email) parts.push('E-Mail: ' + data.diagnostic.email);
                if (data.diagnostic.status) parts.push('Status: ' + data.diagnostic.status);
                if (data.diagnostic.response_length !== undefined) {
                    parts.push('Antwort-Länge: ' + data.diagnostic.response_length);
                }
                if (data.diagnostic.response_excerpt) {
                    parts.push('Antwort: ' + String(data.diagnostic.response_excerpt).substring(0, 280));
                }
                if (Array.isArray(data.diagnostic.response_headers) && data.diagnostic.response_headers.length) {
                    parts.push('Header: ' + String(data.diagnostic.response_headers[0]).substring(0, 160));
                }
            }
            return parts.join('\n');
        }

        fetch('index.php?action=send_token', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'csrf_token=<?= csrfToken() ?>&id=' + memberId + '&uid=' + memberUid
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.ok) {
                var tokenDisplay = document.getElementById('member-onetimetoken');
                if (tokenDisplay && data.onetimetoken) tokenDisplay.textContent = data.onetimetoken;
                btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Gesendet';
                btn.classList.replace('btn-success', 'btn-outline-success');
                reloadMailerSection(memberEmail);
                loadMemberMailLogs();
            } else {
                btn.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>Fehler';
                btn.classList.replace('btn-success', 'btn-outline-danger');
                btn.disabled = false;
                window.alert(buildErrorMessage(data));
            }
        })
        .catch(function(err) {
            btn.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>Fehler';
            btn.classList.replace('btn-success', 'btn-outline-danger');
            btn.disabled = false;
            window.alert('Netzwerkfehler beim Senden des Zugangslinks.\n' + (err && err.message ? err.message : 'Unbekannter Fehler'));
        });
    }

    function toggleMail(triggerRow, previewId) {
        var preview = document.getElementById(previewId);
        var chevron = triggerRow.querySelector('.mail-chevron');
        var open = preview.style.display !== 'none';
        if (!open) {
            var td = preview.querySelector('td[data-mail-content]');
            if (td && !td.querySelector('iframe')) {
                var iframe = document.createElement('iframe');
                iframe.style.cssText = 'width:100%;border:0;min-height:200px;display:block;';
                iframe.onload = function() { autoResizeIframe(iframe); };
                iframe.srcdoc = td.getAttribute('data-mail-content');
                td.appendChild(iframe);
            }
        }
        preview.style.display = open ? 'none' : 'table-row';
        if (chevron) chevron.style.transform = open ? '' : 'rotate(180deg)';
    }

    function autoResizeIframe(iframe) {
        try { iframe.style.height = (iframe.contentWindow.document.body.scrollHeight + 32) + 'px'; } catch(e) {}
    }

    function reloadMailerSection(email) {
        fetch('index.php?action=mailer_entries&email=' + encodeURIComponent(email))
        .then(function(r) { return r.json(); })
        .then(function(entries) {
            var count = entries.length;
            document.getElementById('mailer-count').textContent = count;
            var body = document.getElementById('mailer-body');
            if (!count) {
                body.innerHTML = '<div class="card-body text-center text-muted py-4"><i class="bi bi-envelope" style="font-size:2rem;"></i><p class="mb-0 mt-2">Keine E-Mails vorhanden.</p></div>';
                return;
            }
            var rows = entries.map(function(ml, idx) {
                var pid = 'mp-dyn-' + idx;
                var smtp = ml.smtp_response || '';
                var smtpOk = ml.smtp_accepted === true;
                var smtpBadge = smtp
                    ? '<span class="badge ' + (smtpOk ? 'text-bg-success' : 'text-bg-danger') + ' font-monospace" title="' + escH(smtp) + '">' + escH(smtp.substring(0, 60)) + '</span>'
                    : '<span class="text-muted">—</span>';
                var popHtml = buildMailPopAttr(ml, idx, entries.length, email);
                return '<tr onclick="toggleMail(this,\'' + pid + '\')" style="cursor:pointer" class="mail-row">' +
                    '<td class="ps-3 text-nowrap text-muted small">' + escH(ml.timestamp ? ml.timestamp.substring(0,16).replace('T',' ') : '-') + '</td>' +
                    '<td class="small">' + escH(ml.subject || '') + '</td>' +
                    '<td class="small">' + smtpBadge + '</td>' +
                    '<td class="text-end pe-2">' +
                        '<i class="bi bi-info-circle text-muted me-1" style="font-size:.78rem;cursor:help;vertical-align:middle" tabindex="0" onclick="event.stopPropagation()" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-placement="left" data-bs-html="true" data-bs-custom-class="sql-tip" data-bs-title="SQL-Quelle" data-bs-delay="200" data-bs-content="' + popHtml + '"></i>' +
                        '<i class="bi bi-chevron-down mail-chevron" style="transition:transform .2s"></i>' +
                    '</td>' +
                    '</tr>' +
                    '<tr id="' + pid + '" style="display:none">' +
                    '<td colspan="4" class="p-0" data-mail-content="' + escH(ml.content || '') + '"></td>' +
                    '</tr>';
            }).join('');
            body.innerHTML = '<div class="card-body p-0"><div class="table-responsive"><table class="table table-hover table-sm mb-0"><thead><tr><th class="ps-3" style="width:155px;">Datum</th><th>Betreff</th><th>SMTP-Antwort</th><th style="width:56px;"></th></tr></thead><tbody>' + rows + '</tbody></table></div></div>';
            body.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) { new bootstrap.Popover(el); });
        })
        .catch(function() {});
    }

    function escH(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    var _mDbName = <?= json_encode(getDb()->query("SELECT DATABASE()")->fetchColumn(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;

    function buildMailPopAttr(ml, idx, total, email) {
        var sql = 'SELECT id, timestamp, address, subject,\n'
                + '       content, smtp_response\n'
                + 'FROM   mailer\n'
                + "WHERE  address = '" + escH(email) + "'\n"
                + 'ORDER  BY timestamp DESC\n'
                + 'LIMIT  50';
        var html = '<small>'
            + '<b>Schema:</b> <code>' + escH(_mDbName) + '</code>'
            + '<hr style="margin:.4rem 0"><b>Abfrage:</b><pre>' + escH(sql) + '</pre>'
            + '<hr style="margin:.4rem 0"><span class="text-muted" style="font-size:.75em">'
            + 'Datensatz: ID ' + escH(String(ml.id || '?')) + ' · Nr. ' + (idx + 1) + ' von ' + total
            + '</span></small>';
        return escH(html);
    }

    document.querySelectorAll('#mailer-section [data-bs-toggle="popover"], #section-nl [data-bs-toggle="popover"]').forEach(function (el) {
        new bootstrap.Popover(el);
    });
    </script>

    <!-- NL-Reset-Modal -->
    <?php if (!empty($nlEntries)): ?>
    <div class="modal fade" id="nlResetModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header border-0">
                    <h5 class="modal-title text-danger"><i class="bi bi-envelope-x me-2"></i>NL-Sperre zurücksetzen</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Alle <strong><?= count($nlEntries) ?> Newsletter-Einträge</strong> für <strong><?= e($user['email']) ?></strong> werden unwiderruflich gelöscht.</p>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="index.php?action=nl_reset" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="uid" value="<?= (int)$user['uid'] ?>">
                        <button type="submit" class="btn btn-danger"><i class="bi bi-x-circle me-1"></i>Sperre löschen</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── Sprechstunden-Anfragen ──────────────────────────── -->
    <?php if (!empty($ssEntries)): ?>
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-ss" aria-expanded="true">
            <span>
                <i class="bi bi-chat-left-heart me-2"></i>Sprechstunden-Anfragen
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= count($ssEntries) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse show" id="section-ss">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3" style="width:145px;">Eingegangen</th>
                        <th>Titel / Thema</th>
                        <th style="width:140px;">Status</th>
                        <th style="width:145px;">Bearbeitet</th>
                        <?php if (hasModule('sprechstunde')): ?><th style="width:80px;"></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($ssEntries as $ss):
                    $ssBadgeCls = match($ss['status'] ?? '') {
                        'new'         => 'bg-primary',
                        'in_progress' => 'bg-warning text-dark',
                        'answered'    => 'bg-success',
                        'completed'   => 'bg-secondary',
                        default       => 'bg-light text-dark border',
                    };
                    $ssLabel = match($ss['status'] ?? '') {
                        'new'         => 'Neu',
                        'in_progress' => 'In Bearbeitung',
                        'answered'    => 'Beantwortet',
                        'completed'   => 'Abgeschlossen',
                        default       => e($ss['status'] ?? '–'),
                    };
                    $ssActivity = $ss['completed_at'] ?? $ss['taken_at'] ?? null;
                ?>
                <tr>
                    <td class="ps-3 text-muted small text-nowrap"><?= e($ss['created_at'] ?? '–') ?></td>
                    <td>
                        <div class="fw-semibold small"><?= e($ss['title'] ?? '–') ?></div>
                        <?php if (!empty($ss['issue'])): ?>
                        <div class="text-muted" style="font-size:.78rem;"><?= e($ss['issue']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge <?= $ssBadgeCls ?>"><?= $ssLabel ?></span></td>
                    <td class="text-muted small text-nowrap"><?= $ssActivity ? e($ssActivity) : '–' ?></td>
                    <?php if (hasModule('sprechstunde')): ?>
                    <td>
                        <a href="sprechstunde.php?action=view&id=<?= (int)$ss['id'] ?>"
                           class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:.78rem;">
                            <i class="bi bi-box-arrow-up-right me-1"></i>Öffnen
                        </a>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        </div><!-- /collapse ss -->
    </div>
    <?php endif; ?>

    <!-- ── Shopping-Sessions ─────────────────────────────────────────── -->
    <?php if (!empty($shopSessions)): ?>
    <?php $ssCols = array_keys($shopSessions[0]); ?>
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-shopsessions" aria-expanded="true">
            <span>
                <i class="bi bi-bag me-2"></i>Shopping-Sessions
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= count($shopSessions) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse show" id="section-shopsessions">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0" style="font-size:.82rem;">
                <thead class="table-light">
                    <tr><?php foreach ($ssCols as $col): ?><th><?= e($col) ?></th><?php endforeach; ?></tr>
                </thead>
                <tbody>
                <?php foreach ($shopSessions as $ss): ?>
                <tr>
                    <?php foreach ($ssCols as $col): ?>
                    <td class="text-nowrap"><?= e((string)($ss[$col] ?? '')) ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── Materialanforderungen ─────────────────────────────────────── -->
    <?php if (!empty($matEntries)): ?>
    <?php
        $_mCols    = array_keys($matEntries[0]);
        $_mDateCol = null;
        foreach (['timestamp','created_at','bestelldatum','datum','date'] as $_try) {
            if (in_array($_try, $_mCols, true)) { $_mDateCol = $_try; break; }
        }
        $_mStatCol = null;
        foreach (['status','bestellstatus','state'] as $_try) {
            if (in_array($_try, $_mCols, true)) { $_mStatCol = $_try; break; }
        }
        $_mItemCol = null;
        foreach (['artikel','bezeichnung','name','produkt','bestellung','item'] as $_try) {
            if (in_array($_try, $_mCols, true)) { $_mItemCol = $_try; break; }
        }
    ?>
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-mat-member" aria-expanded="true">
            <span>
                <i class="bi bi-box-seam me-2"></i>Materialanforderungen
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= count($matEntries) ?></span>
            </span>
            <div class="d-flex gap-2 align-items-center" onclick="event.stopPropagation()">
                <a href="materialanforderungen.php?email=<?= urlencode($user['email'] ?? '') ?>"
                   class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:.75rem;">
                    <i class="bi bi-box-arrow-up-right me-1"></i>Alle anzeigen
                </a>
                <i class="bi bi-chevron-down"></i>
            </div>
        </div>
        <div class="collapse show" id="section-mat-member">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0" style="font-size:.82rem;">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3" style="width:55px;">ID</th>
                        <?php if ($_mDateCol): ?><th style="width:110px;">Datum</th><?php endif; ?>
                        <?php if ($_mItemCol): ?><th>Artikel</th><?php endif; ?>
                        <?php if ($_mStatCol): ?><th style="width:110px;">Status</th><?php endif; ?>
                        <th style="width:70px;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($matEntries as $_me):
                    $_meId  = (int)($_me['id'] ?? 0);
                    $_meUrl = 'materialanforderungen.php?action=view&id=' . $_meId
                            . '&back=' . urlencode('index.php?action=view&uid=' . (int)($user['uid'] ?? 0) . '&id=' . urlencode($user['id'] ?? '') . '&email=' . urlencode($user['email'] ?? ''));
                ?>
                <tr style="cursor:pointer" onclick="window.location.href='<?= $_meUrl ?>'">
                    <td class="ps-3"><code><?= $_meId ?></code></td>
                    <?php if ($_mDateCol): ?>
                    <td class="text-muted text-nowrap"><?= e($_me[$_mDateCol] ? date('d.m.Y', strtotime((string)$_me[$_mDateCol])) : '–') ?></td>
                    <?php endif; ?>
                    <?php if ($_mItemCol): ?>
                    <td><?= e(mb_strimwidth((string)($_me[$_mItemCol] ?? ''), 0, 70, '…')) ?></td>
                    <?php endif; ?>
                    <?php if ($_mStatCol): ?>
                    <td><?php
                        $_sv = (string)($_me[$_mStatCol] ?? '');
                        $_lc = strtolower($_sv);
                        $_bc = match(true) {
                            in_array($_lc, ['ok','done','erledigt','versendet','sent'], true) => 'bg-success',
                            in_array($_lc, ['offen','new','neu','pending'], true)             => 'bg-primary',
                            in_array($_lc, ['fehler','error','storniert'], true)              => 'bg-danger',
                            default                                                            => 'bg-secondary',
                        };
                        echo $_sv !== '' ? '<span class="badge '.$_bc.'">'.e($_sv).'</span>' : '<span class="text-muted">—</span>';
                    ?></td>
                    <?php endif; ?>
                    <td class="text-end pe-2">
                        <a href="<?= $_meUrl ?>" class="btn btn-outline-primary btn-sm py-0 px-1"
                           style="font-size:.72rem;" onclick="event.stopPropagation()">
                            <i class="bi bi-eye"></i>
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($kisRecord !== null): ?>
    <!-- KIS-Datensatz -->
    <div class="card mt-5 mb-4 border-0 shadow-sm">
        <div class="card-header py-2 d-flex align-items-center justify-content-between"
             style="background:rgba(220,38,38,.07);font-size:.9rem;">
            <span class="fw-semibold">
                <i class="bi bi-database-fill me-2" style="color:#dc2626;"></i>KIS-Datensatz
                <code class="ms-2 text-muted" style="font-size:.8rem;"><?= e($kisRecord['No_'] ?? '') ?></code>
            </span>
            <a href="kis.php?action=view&no=<?= urlencode($kisRecord['No_'] ?? '') ?>"
               class="btn btn-sm btn-outline-danger py-0" style="font-size:.78rem;">
                In KIS öffnen <i class="bi bi-box-arrow-up-right ms-1"></i>
            </a>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <dl style="display:grid;grid-template-columns:max-content 1fr;gap:.25rem .75rem;font-size:.85rem;">
                    <?php foreach (['No_', 'Salutation Code', 'First Name', 'Surname', 'E-Mail', 'Phone No_', 'Job Title'] as $kc):
                        if (!array_key_exists($kc, $kisRecord)) continue;
                        $kv = (string)($kisRecord[$kc] ?? '');
                    ?>
                    <dt class="text-muted fw-semibold" style="white-space:nowrap;"><?= e(kisLbl($kc)) ?></dt>
                    <dd class="mb-0" style="word-break:break-all;">
                        <?= $kv !== '' ? e($kv) : '<em class="text-muted">—</em>' ?>
                    </dd>
                    <?php endforeach; ?>
                    </dl>
                </div>
                <div class="col-md-6">
                    <dl style="display:grid;grid-template-columns:max-content 1fr;gap:.25rem .75rem;font-size:.85rem;">
                    <?php foreach (['Address', 'Address 2', 'Post Code', 'City', 'Country_Region Code', 'Address Status Code'] as $kc):
                        if (!array_key_exists($kc, $kisRecord)) continue;
                        $kv = (string)($kisRecord[$kc] ?? '');
                    ?>
                    <dt class="text-muted fw-semibold" style="white-space:nowrap;"><?= e(kisLbl($kc)) ?></dt>
                    <dd class="mb-0" style="word-break:break-all;">
                        <?= $kv !== '' ? e($kv) : '<em class="text-muted">—</em>' ?>
                    </dd>
                    <?php endforeach; ?>
                    </dl>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php
    // Sync-Diff: nach run_id gruppieren
    $syncRuns = [];
    foreach ($syncDiff as $row) {
        $rid = $row['run_id'];
        if (!isset($syncRuns[$rid])) {
            $syncRuns[$rid] = ['run_at' => $row['run_at'], 'change_type' => $row['change_type'], 'rows' => []];
        }
        $syncRuns[$rid]['rows'][] = $row;
    }
    $syncFieldLabels = [
        'firstname' => 'Vorname', 'lastname' => 'Nachname', 'name' => 'Name',
        'salutation' => 'Anrede', 'title' => 'Titel', 'email' => 'E-Mail',
        'id' => 'Mitglieds-ID', 'username' => 'Benutzername', 'userid' => 'User-ID',
        'street' => 'Straße', 'streetno' => 'Hausnummer', 'zipcode' => 'PLZ',
        'city' => 'Stadt', 'country' => 'Land',
        'streetneu' => 'Neue Straße', 'housenumberneu' => 'Neue Hausnummer',
        'zipcodeneu' => 'Neue PLZ', 'cityneu' => 'Neue Stadt', 'countryneu' => 'Neues Land',
        'status' => 'Status', 'role' => 'Rolle', 'newsletter' => 'Newsletter',
        'source' => 'Quelle', 'protected_user' => 'Geschützt', 'history' => 'Historie',
        'password' => 'Passwort', 'access_token' => 'Zugangscode',
        'onetimetoken' => 'Einmaltoken', 'timestamp' => 'Erstellt am',
    ];
    ?>
    <?php if (!empty($syncRuns)): ?>
    <div class="card mt-4 mb-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center section-toggle"
             style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#section-syncdiff" aria-expanded="false">
            <span class="fw-semibold">
                <i class="bi bi-arrow-repeat me-2 text-primary"></i>Synchronisations-Verlauf
                <span class="badge bg-secondary ms-2"><?= count($syncRuns) ?></span>
            </span>
            <i class="bi bi-chevron-down"></i>
        </div>
        <div class="collapse" id="section-syncdiff">
        <div class="card-body p-0">
        <?php $isFirst = true; foreach ($syncRuns as $runId => $run): ?>
        <div class="<?= $isFirst ? '' : 'border-top' ?> px-3 py-3">
            <div class="d-flex align-items-center gap-2 mb-2">
                <span class="text-muted small"><i class="bi bi-clock me-1"></i><?= e(date('d.m.Y H:i', strtotime($run['run_at']))) ?></span>
                <code class="text-muted" style="font-size:.75rem;"><?= e($runId) ?></code>
                <?php
                $ct = $run['change_type'];
                $ctBadge = match($ct) {
                    'NEW'      => ['success', 'bi-plus-circle-fill',  'Neu angelegt'],
                    'DELETED'  => ['danger',  'bi-trash-fill',         'Gelöscht'],
                    default    => ['warning', 'bi-pencil-fill',        'Geändert'],
                };
                ?>
                <span class="badge text-bg-<?= $ctBadge[0] ?>">
                    <i class="bi <?= $ctBadge[1] ?> me-1"></i><?= $ctBadge[2] ?>
                </span>
            </div>
            <?php if ($ct === 'MODIFIED' && !empty(array_filter($run['rows'], fn($r) => $r['field_name'] !== null))): ?>
            <table class="table table-sm table-bordered mb-0" style="font-size:.82rem;">
                <thead class="table-light">
                    <tr><th style="width:22%">Feld</th><th style="width:39%">Vorher</th><th style="width:39%">Nachher</th></tr>
                </thead>
                <tbody>
                <?php foreach ($run['rows'] as $r):
                    if ($r['field_name'] === null) continue;
                    $label = $syncFieldLabels[$r['field_name']] ?? $r['field_name'];
                    $oldVal = $r['old_value'] ?? '';
                    $newVal = $r['new_value'] ?? '';
                    $changed = $oldVal !== $newVal;
                ?>
                <tr <?= $changed ? 'class="table-warning"' : '' ?>>
                    <td class="fw-semibold text-nowrap"><?= e($label) ?></td>
                    <td class="text-danger font-monospace" style="word-break:break-all;"><?= $oldVal !== '' ? e($oldVal) : '<span class="text-muted fst-italic">–</span>' ?></td>
                    <td class="text-success font-monospace" style="word-break:break-all;"><?= $newVal !== '' ? e($newVal) : '<span class="text-muted fst-italic">–</span>' ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php elseif ($ct === 'NEW'): ?>
            <p class="mb-0 small text-muted"><i class="bi bi-info-circle me-1"></i>Datensatz wurde in diesem Lauf neu angelegt.</p>
            <?php elseif ($ct === 'DELETED'): ?>
            <p class="mb-0 small text-danger"><i class="bi bi-exclamation-circle me-1"></i>Datensatz wurde in diesem Lauf als gelöscht markiert.</p>
            <?php endif; ?>
        </div>
        <?php $isFirst = false; endforeach; ?>
        </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if (canDelete() && empty($user['protected_user'])): ?>
    <!-- Löschen-Modal -->
    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header border-0">
                    <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle me-2"></i>Mitglied löschen</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Möchten Sie das Mitglied <strong><?= e($user['firstname']) ?> <?= e($user['lastname']) ?></strong> (UID: <?= e($user['uid']) ?>) wirklich unwiderruflich löschen?</p>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <form method="POST" action="index.php?action=delete" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="uid" value="<?= (int)$user['uid'] ?>">
                        <button type="submit" class="btn btn-danger"><i class="bi bi-trash me-1"></i>Endgültig löschen</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; // canDelete && !protected ?>
    <?php
    layoutEnd();
}

// ============================================================
// BENUTZER ERSTELLEN
// ============================================================

function renderCreate(array $data, array $errors, ?array $duplicateWarning = null): void {
    layoutStart('Neues Mitglied', 'create');
    renderUserForm($data, $errors, 'create', $duplicateWarning);
    layoutEnd();
}

// ============================================================
// BENUTZER BEARBEITEN
// ============================================================

function renderEdit(array $user, array $errors): void {
    layoutStart('Mitglied bearbeiten #' . $user['uid'], 'list');
    renderUserForm($user, $errors, 'edit');
    layoutEnd();
}

// ============================================================
// BENUTZER-FORMULAR (Create + Edit)
// ============================================================

function renderUserForm(array $data, array $errors, string $mode, ?array $duplicateWarning = null): void {
    $isEdit = ($mode === 'edit');
    $actionUrl = $isEdit ? "index.php?action=edit&uid=" . (int)($data['uid'] ?? 0) : "index.php?action=create";
    $excludeUid = $isEdit ? (int)($data['uid'] ?? 0) : 0;
    ?>

    <?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
        <strong><i class="bi bi-exclamation-triangle me-1"></i>Fehler:</strong>
        <ul class="mb-0 mt-1">
        <?php foreach ($errors as $err): ?>
            <li><?= e($err) ?></li>
        <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <?php if ($duplicateWarning): ?>
    <div class="duplicate-warning mb-4">
        <h6 class="text-warning fw-bold mb-2"><i class="bi bi-exclamation-triangle-fill me-2"></i>Mögliche Duplikate gefunden!</h6>
        <p class="mb-2 small">Folgende Mitglieder mit gleichem Namen und ähnlicher Adresse existieren bereits:</p>
        <table class="table table-sm table-bordered bg-white mb-3" style="font-size:0.85rem;">
            <thead><tr><th>UID</th><th>ID</th><th>Name</th><th>Adresse</th><th>E-Mail</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($duplicateWarning as $dup): ?>
            <tr>
                <td><code><?= e($dup['uid']) ?></code></td>
                <td><?= e($dup['id']) ?></td>
                <td><?= e($dup['firstname']) ?> <?= e($dup['lastname']) ?></td>
                <td><?= e($dup['street']) ?> <?= e($dup['streetno']) ?>, <?= e($dup['zipcode']) ?> <?= e($dup['city']) ?></td>
                <td><?= e($dup['email']) ?></td>
                <td><a href="<?= memberUrl('view', $dup) ?>" target="_blank" class="btn btn-outline-primary btn-action">Details</a></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="mb-0 small text-muted">Möchten Sie das Mitglied trotzdem anlegen? Dann bestätigen Sie unten.</p>
    </div>
    <?php endif; ?>

    <?php if (!$isEdit): ?>
    <div class="d-flex justify-content-end align-items-center mb-3 gap-2">
        <span class="small text-muted fw-semibold">Ansicht:</span>
        <div class="btn-group btn-group-sm" role="group">
            <input type="radio" class="btn-check" name="formMode" id="modeNormal" value="normal" autocomplete="off">
            <label class="btn btn-outline-secondary" for="modeNormal"><i class="bi bi-person me-1"></i>Normal</label>
            <input type="radio" class="btn-check" name="formMode" id="modeExpert" value="expert" autocomplete="off">
            <label class="btn btn-outline-secondary" for="modeExpert"><i class="bi bi-sliders2 me-1"></i>Experte</label>
        </div>
    </div>
    <?php endif; ?>

    <form method="POST" action="<?= e($actionUrl) ?>" id="userForm">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <?php if ($duplicateWarning): ?>
        <input type="hidden" name="confirm_duplicate" value="1">
        <?php endif; ?>

        <div class="row g-4">
            <!-- Persönliche Daten -->
            <div class="col-md-6">
                <div class="form-section">
                    <h6><i class="bi bi-person me-2"></i>Persönliche Daten</h6>
                    <div class="row g-3">
                        <?php if ($isEdit): ?>
                        <div class="col-12 adv-attr">
                            <label class="form-label small fw-semibold">UID</label>
                            <input type="text" class="form-control form-control-sm bg-light" value="<?= e($data['uid'] ?? '') ?>" readonly>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">ID <span class="text-danger">*</span></label>
                            <input type="number" name="id" class="form-control form-control-sm" value="<?= e($data['id'] ?? '') ?>"
                                   id="field_id" data-check-url="index.php?action=check_id&exclude_uid=<?= $excludeUid ?>">
                            <div id="id_feedback" class="form-text"></div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Anrede</label>
                            <select name="salutation" class="form-select form-select-sm">
                                <option value="">— Bitte wählen —</option>
                                <option value="Herr" <?= ($data['salutation'] ?? '') === 'Herr' ? 'selected' : '' ?>>Herr</option>
                                <option value="Frau" <?= ($data['salutation'] ?? '') === 'Frau' ? 'selected' : '' ?>>Frau</option>
                                <option value="Divers" <?= ($data['salutation'] ?? '') === 'Divers' ? 'selected' : '' ?>>Divers</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Titel</label>
                            <input type="text" name="title" class="form-control form-control-sm" value="<?= e($data['title'] ?? '') ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Name</label>
                            <input type="text" name="name" class="form-control form-control-sm" value="<?= e($data['name'] ?? '') ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Vorname</label>
                            <input type="text" name="firstname" class="form-control form-control-sm" value="<?= e($data['firstname'] ?? '') ?>"
                                   id="field_firstname">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Nachname</label>
                            <input type="text" name="lastname" class="form-control form-control-sm" value="<?= e($data['lastname'] ?? '') ?>"
                                   id="field_lastname">
                        </div>
                        <?php else: ?>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">ID <span class="text-danger">*</span></label>
                            <input type="number" name="id" class="form-control form-control-sm" value="<?= e($data['id'] ?? '') ?>"
                                   id="field_id" data-check-url="index.php?action=check_id&exclude_uid=<?= $excludeUid ?>">
                            <div id="id_feedback" class="form-text"></div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Anrede</label>
                            <select name="salutation" class="form-select form-select-sm">
                                <option value="">— Bitte wählen —</option>
                                <option value="Herr" <?= ($data['salutation'] ?? '') === 'Herr' ? 'selected' : '' ?>>Herr</option>
                                <option value="Frau" <?= ($data['salutation'] ?? '') === 'Frau' ? 'selected' : '' ?>>Frau</option>
                                <option value="Divers" <?= ($data['salutation'] ?? '') === 'Divers' ? 'selected' : '' ?>>Divers</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Titel</label>
                            <input type="text" name="title" class="form-control form-control-sm" value="<?= e($data['title'] ?? '') ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Vorname</label>
                            <input type="text" name="firstname" class="form-control form-control-sm" value="<?= e($data['firstname'] ?? '') ?>"
                                   id="field_firstname">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Nachname</label>
                            <input type="text" name="lastname" class="form-control form-control-sm" value="<?= e($data['lastname'] ?? '') ?>"
                                   id="field_lastname">
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Kontakt -->
            <div class="col-md-6">
                <div class="form-section">
                    <h6><i class="bi bi-envelope me-2"></i>Kontaktdaten</h6>
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small fw-semibold">E-Mail <span class="text-danger">*</span></label>
                            <input type="email" name="email" class="form-control form-control-sm" value="<?= e($data['email'] ?? '') ?>" required
                                   id="field_email" data-check-url="index.php?action=check_email&exclude_uid=<?= $excludeUid ?>">
                            <div id="email_feedback" class="form-text"></div>
                        </div>
                        <div class="col-6 expert-only<?= $isEdit ? ' adv-attr' : '' ?>">
                            <label class="form-label small fw-semibold">Benutzername</label>
                            <input type="text" name="username" class="form-control form-control-sm" value="<?= e($data['username'] ?? '') ?>">
                        </div>
                        <div class="col-6 expert-only<?= $isEdit ? ' adv-attr' : '' ?>">
                            <label class="form-label small fw-semibold">User-ID</label>
                            <input type="text" name="userid" class="form-control form-control-sm" value="<?= e($data['userid'] ?? '') ?>">
                        </div>
                        <div class="col-6 expert-only<?= $isEdit ? ' adv-attr' : '' ?>">
                            <label class="form-label small fw-semibold">Rolle</label>
                            <input type="text" name="role" class="form-control form-control-sm" value="<?= e($data['role'] ?? '') ?>">
                        </div>
                        <div class="col-6 expert-only">
                            <label class="form-label small fw-semibold">Status</label>
                            <input type="text" name="status" class="form-control form-control-sm" value="<?= e($data['status'] ?? '') ?>">
                        </div>
                        <div class="col-6 expert-only">
                            <label class="form-label small fw-semibold">Newsletter</label>
                            <select name="newsletter" class="form-select form-select-sm">
                                <option value="">Nein</option>
                                <option value="1" <?= ($data['newsletter'] ?? '') == '1' ? 'selected' : '' ?>>Ja</option>
                            </select>
                        </div>
                        <div class="col-6 expert-only<?= $isEdit ? ' adv-attr' : '' ?>">
                            <label class="form-label small fw-semibold">Quelle</label>
                            <input type="text" name="source" class="form-control form-control-sm" value="<?= e($data['source'] ?? '') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Adresse -->
            <div class="col-md-6">
                <div class="form-section">
                    <h6><i class="bi bi-geo-alt me-2"></i>Adresse</h6>
                    <div class="row g-3">
                        <div class="col-8">
                            <label class="form-label small fw-semibold">Straße</label>
                            <input type="text" name="street" class="form-control form-control-sm" value="<?= e($data['street'] ?? '') ?>"
                                   id="field_street">
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold">Hausnr.</label>
                            <input type="text" name="streetno" class="form-control form-control-sm" value="<?= e($data['streetno'] ?? '') ?>">
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold">PLZ</label>
                            <input type="text" name="zipcode" class="form-control form-control-sm" value="<?= e($data['zipcode'] ?? '') ?>"
                                   id="field_zipcode">
                        </div>
                        <div class="col-8">
                            <label class="form-label small fw-semibold">Stadt</label>
                            <input type="text" name="city" class="form-control form-control-sm" value="<?= e($data['city'] ?? '') ?>"
                                   id="field_city">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Land</label>
                            <input type="text" name="country" class="form-control form-control-sm" value="<?= e($data['country'] ?? '') ?>">
                        </div>
                    </div>
                    <div id="duplicate_warning" class="mt-3" style="display:none;"></div>
                </div>
            </div>

            <!-- Neue Adresse -->
            <div class="col-md-6 expert-only">
                <div class="form-section">
                    <h6><i class="bi bi-geo me-2"></i>Neue Adresse (optional)</h6>
                    <div class="row g-3">
                        <div class="col-8">
                            <label class="form-label small fw-semibold">Straße (neu)</label>
                            <input type="text" name="streetneu" class="form-control form-control-sm" value="<?= e($data['streetneu'] ?? '') ?>">
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold">Hausnr. (neu)</label>
                            <input type="text" name="housenumberneu" class="form-control form-control-sm" value="<?= e($data['housenumberneu'] ?? '') ?>">
                        </div>
                        <div class="col-4">
                            <label class="form-label small fw-semibold">PLZ (neu)</label>
                            <input type="text" name="zipcodeneu" class="form-control form-control-sm" value="<?= e($data['zipcodeneu'] ?? '') ?>">
                        </div>
                        <div class="col-8">
                            <label class="form-label small fw-semibold">Stadt (neu)</label>
                            <input type="text" name="cityneu" class="form-control form-control-sm" value="<?= e($data['cityneu'] ?? '') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Land (neu)</label>
                            <input type="text" name="countryneu" class="form-control form-control-sm" value="<?= e($data['countryneu'] ?? '') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Sicherheit & Weiteres -->
            <div class="col-12">
                <div class="form-section">
                    <h6><i class="bi bi-shield-lock me-2"></i>Sicherheit &amp; Weiteres</h6>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Passwort</label>
                            <?php if ($isEdit): ?>
                            <div>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#changePasswordModal">
                                    <i class="bi bi-key me-1"></i>Passwort ändern
                                </button>
                            </div>
                            <?php else: ?>
                            <input type="password" name="password" class="form-control form-control-sm" autocomplete="new-password">
                            <?php endif; ?>
                        </div>
                        <div class="col-md-4 expert-only">
                            <label class="form-label small fw-semibold">Geschützter Benutzer</label>
                            <select name="protected_user" class="form-select form-select-sm">
                                <option value="">Nein</option>
                                <option value="1" <?= ($data['protected_user'] ?? '') == '1' ? 'selected' : '' ?>>Ja</option>
                            </select>
                        </div>
                        <div class="col-md-4 expert-only">
                            <label class="form-label small fw-semibold">Historie</label>
                            <textarea name="history" class="form-control form-control-sm" rows="1"><?= e($data['history'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mt-4 mb-4">
            <a href="<?= $isEdit ? 'index.php?action=view&uid=' . (int)($data['uid'] ?? 0) : 'index.php?action=list' ?>" class="btn btn-outline-secondary">
                <i class="bi bi-x-lg me-1"></i>Abbrechen
            </a>
            <?php if (!$isEdit): ?>
            <input type="hidden" name="create_and_allow" id="createAndAllow" value="<?= ($_POST['create_and_allow'] ?? '') === '1' ? '1' : '0' ?>">
            <button type="submit" name="create_and_allow" value="1" class="btn btn-success px-4" onclick="document.getElementById('createAndAllow').value='1'">
                <i class="bi bi-person-check me-1"></i>Anlegen und freischalten
            </button>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary px-4" id="submitBtn" onclick="if(document.getElementById('createAndAllow')) document.getElementById('createAndAllow').value='0'">
                <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Änderungen speichern' : ($duplicateWarning ? 'Trotzdem anlegen' : 'Mitglied anlegen') ?>
            </button>
        </div>
    </form>

    <?php if ($isEdit): ?>
    <!-- Modal: Passwort ändern -->
    <div class="modal fade" id="changePasswordModal" tabindex="-1" aria-labelledby="changePasswordModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="index.php?action=change_password" id="changePasswordForm">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="uid" value="<?= (int)($data['uid'] ?? 0) ?>">
                    <div class="modal-header">
                        <h5 class="modal-title" id="changePasswordModalLabel">
                            <i class="bi bi-key me-2"></i>Passwort ändern
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Neues Passwort <span class="text-danger">*</span></label>
                            <input type="password" name="new_password" id="pwNew" class="form-control" autocomplete="new-password" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Passwort bestätigen <span class="text-danger">*</span></label>
                            <input type="password" name="confirm_password" id="pwConfirm" class="form-control" autocomplete="new-password" required>
                            <div id="pwMismatch" class="form-text text-danger" style="display:none;">Passwörter stimmen nicht überein.</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Abbrechen</button>
                        <button type="submit" class="btn btn-primary" id="pwSaveBtn">
                            <i class="bi bi-check-lg me-1"></i>Passwort speichern
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script>
    (function() {
        const pwNew = document.getElementById('pwNew');
        const pwConfirm = document.getElementById('pwConfirm');
        const pwMismatch = document.getElementById('pwMismatch');
        const pwSaveBtn = document.getElementById('pwSaveBtn');
        function checkPw() {
            const mismatch = pwNew.value && pwConfirm.value && pwNew.value !== pwConfirm.value;
            pwMismatch.style.display = mismatch ? '' : 'none';
            pwSaveBtn.disabled = mismatch;
        }
        pwNew.addEventListener('input', checkPw);
        pwConfirm.addEventListener('input', checkPw);
        document.getElementById('changePasswordForm').addEventListener('submit', function(e) {
            if (pwNew.value !== pwConfirm.value) { e.preventDefault(); }
        });
    })();
    </script>
    <?php endif; ?>

    <script>
    // Live-Validierung: E-Mail-Duplikat
    (function() {
        let emailTimeout, idTimeout, dupTimeout;

        function showFieldFeedback(element, message, invalid) {
            const span = document.createElement('span');
            span.className = invalid ? 'text-danger' : 'text-success';
            const icon = document.createElement('i');
            icon.className = invalid ? 'bi bi-exclamation-circle' : 'bi bi-check-circle';
            span.append(icon, document.createTextNode(' ' + message));
            element.replaceChildren(span);
        }

        const emailField = document.getElementById('field_email');
        if (emailField) {
            emailField.addEventListener('input', function() {
                clearTimeout(emailTimeout);
                emailTimeout = setTimeout(() => checkEmail(this.value), 400);
            });
        }

        const idField = document.getElementById('field_id');
        if (idField) {
            idField.addEventListener('input', function() {
                clearTimeout(idTimeout);
                idTimeout = setTimeout(() => checkId(this.value), 400);
            });
        }

        // Duplikat-Check: Name + Adresse
        ['field_firstname','field_lastname','field_street','field_zipcode','field_city'].forEach(function(id) {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('input', function() {
                    clearTimeout(dupTimeout);
                    dupTimeout = setTimeout(checkDuplicate, 600);
                });
            }
        });

        function checkEmail(val) {
            const fb = document.getElementById('email_feedback');
            if (!val || val.length < 3) { fb.innerHTML = ''; return; }
            fetch('index.php?action=check_email&exclude_uid=<?= $excludeUid ?>&email=' + encodeURIComponent(val))
                .then(r => r.json())
                .then(data => {
                    if (data.exists) {
                        showFieldFeedback(fb, 'E-Mail bereits vergeben (UID: ' + data.user.uid + ', ' + (data.user.firstname||'') + ' ' + (data.user.lastname||'') + ')', true);
                        emailField.classList.add('is-invalid');
                    } else {
                        showFieldFeedback(fb, 'E-Mail verfügbar', false);
                        emailField.classList.remove('is-invalid');
                    }
                }).catch(error => {
                    console.error('E-Mail-Prüfung fehlgeschlagen', error);
                    showFieldFeedback(fb, 'E-Mail-Prüfung fehlgeschlagen.', true);
                });
        }

        function checkId(val) {
            const fb = document.getElementById('id_feedback');
            if (!val || val < 1) { fb.innerHTML = ''; return; }
            fetch('index.php?action=check_id&exclude_uid=<?= $excludeUid ?>&id=' + encodeURIComponent(val))
                .then(r => r.json())
                .then(data => {
                    if (data.exists) {
                        showFieldFeedback(fb, 'ID bereits vergeben (UID: ' + data.user.uid + ')', true);
                        idField.classList.add('is-invalid');
                    } else {
                        showFieldFeedback(fb, 'ID verfügbar', false);
                        idField.classList.remove('is-invalid');
                    }
                }).catch(error => {
                    console.error('ID-Prüfung fehlgeschlagen', error);
                    showFieldFeedback(fb, 'ID-Prüfung fehlgeschlagen.', true);
                });
        }

        // Normal/Experte-Modus Toggle
        <?php if (!$isEdit): ?>
        (function() {
            const STORAGE_KEY = 'userFormMode';
            const normalRadio = document.getElementById('modeNormal');
            const expertRadio = document.getElementById('modeExpert');

            function applyMode(mode) {
                document.querySelectorAll('.expert-only').forEach(function(el) {
                    el.style.display = mode === 'expert' ? '' : 'none';
                });
                if (mode === 'expert') {
                    expertRadio.checked = true;
                } else {
                    normalRadio.checked = true;
                }
                localStorage.setItem(STORAGE_KEY, mode);
            }

            const savedMode = localStorage.getItem(STORAGE_KEY) || 'normal';
            applyMode(savedMode);

            [normalRadio, expertRadio].forEach(function(radio) {
                radio.addEventListener('change', function() {
                    applyMode(this.value);
                });
            });
        })();
        <?php endif; ?>

        function checkDuplicate() {
            const fn = (document.getElementById('field_firstname') || {}).value || '';
            const ln = (document.getElementById('field_lastname') || {}).value || '';
            const st = (document.getElementById('field_street') || {}).value || '';
            const zc = (document.getElementById('field_zipcode') || {}).value || '';
            const ct = (document.getElementById('field_city') || {}).value || '';
            const box = document.getElementById('duplicate_warning');

            if (!fn || !ln) { box.style.display = 'none'; return; }

            const params = new URLSearchParams({
                action: 'check_duplicate', exclude_uid: '<?= $excludeUid ?>',
                firstname: fn, lastname: ln, street: st, zipcode: zc, city: ct
            });

            fetch('index.php?' + params.toString())
                .then(r => r.json())
                .then(data => {
                    if (data.found && data.duplicates.length > 0) {
                        box.innerHTML = '<div class="alert alert-warning py-2 mb-0"><small><i class="bi bi-exclamation-triangle me-1"></i><strong>Mögliche Duplikate:</strong></small><ul class="mb-0 mt-1" style="font-size:0.82rem;"></ul></div>';
                        const list = box.querySelector('ul');
                        data.duplicates.forEach(function(d) {
                            const item = document.createElement('li');
                            item.textContent = (d.firstname||'') + ' ' + (d.lastname||'') + ' — ' + (d.email||'') + ' ';
                            const link = document.createElement('a');
                            link.href = 'index.php?' + new URLSearchParams({action: 'view', id: d.id || '', email: d.email || ''});
                            link.target = '_blank';
                            link.rel = 'noopener';
                            link.textContent = 'ansehen';
                            item.append(link);
                            list.append(item);
                        });
                        box.style.display = 'block';
                    } else {
                        box.style.display = 'none';
                    }
                }).catch(error => {
                    console.error('Duplikat-Prüfung fehlgeschlagen', error);
                    box.textContent = 'Duplikat-Prüfung fehlgeschlagen.';
                    box.style.display = 'block';
                });
        }
    })();
    </script>

    <?php if (!$isEdit): ?>
    <!-- Adressprüfung bei Neuanlage: Vorschlags-Dialog -->
    <div class="modal fade" id="addrSuggestModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-geo-alt me-2"></i>Adresse prüfen</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted mb-2">
                        <i class="bi bi-exclamation-triangle text-warning me-1"></i>
                        Die eingegebene Anschrift weicht von der geprüften Adresse ab. Welche soll gespeichert werden?
                    </p>
                    <div id="addrSuggestBody"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" id="addrKeepBtn">Meine Adresse behalten</button>
                    <button type="button" class="btn btn-success" id="addrApplyBtn">
                        <i class="bi bi-check2-square me-1"></i>Vorschlag übernehmen
                    </button>
                </div>
            </div>
        </div>
    </div>
    <script>
    (function () {
        const form = document.getElementById('userForm');
        if (!form) return;
        const modalEl = document.getElementById('addrSuggestModal');
        const modal   = (modalEl && window.bootstrap) ? new bootstrap.Modal(modalEl) : null;
        const submitBtn = document.getElementById('submitBtn');
        let addrConfirmed = false;
        let pendingCorrected = null;

        const esc = s => { const d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; };
        const val = sel => { const el = form.querySelector(sel); return el ? el.value.trim() : ''; };
        const setVal = (sel, v) => { const el = form.querySelector(sel); if (el) el.value = v; };
        function toRegion(c) {
            c = (c || '').trim();
            if (!c) return 'DE';
            if (c.length === 2) return c.toUpperCase();
            const m = { 'deutschland':'DE','germany':'DE','österreich':'AT','austria':'AT','schweiz':'CH','switzerland':'CH' };
            return m[c.toLowerCase()] || c;
        }
        function splitStreetNo(line) {
            line = (line || '').trim();
            const m = line.match(/^(.*?)[\s,]+(\d+\s*[A-Za-z]?(?:\s*[-\/]\s*\d+\s*[A-Za-z]?)?)\s*$/);
            return m ? [m[1].trim(), m[2].trim()] : [line, ''];
        }
        function renderSuggest(orig, d) {
            const c = d.corrected || {};
            const fields = [['address','Straße + Nr.'], ['postCode','PLZ'], ['city','Ort'], ['regionCode','Land']];
            let rows = '';
            fields.forEach(pair => {
                const k = pair[0], label = pair[1];
                const o = (orig[k] || '').trim(), n = (c[k] || '').trim();
                if (o === '' && n === '') return;
                const changed = n !== '' && o.toLowerCase() !== n.toLowerCase();
                rows += '<tr class="' + (changed ? 'table-warning' : '') + '">'
                    + '<th class="text-nowrap pe-3" style="width:24%">' + label + '</th>'
                    + '<td style="width:38%">' + esc(o || '—') + '</td>'
                    + '<td style="width:38%">' + (changed ? '<strong>' + esc(n || '—') + '</strong>' : esc(n || o || '—')) + '</td>'
                    + '</tr>';
            });
            let html = '<table class="table table-sm align-middle mb-2"><thead><tr><th></th><th>Eingegeben</th><th>Vorschlag</th></tr></thead><tbody>' + rows + '</tbody></table>';
            html += '<div class="small mb-2">' + esc(d.message || '') + ' Hausnummern werden nicht auf Existenz geprüft.</div>';
            if (d.formattedAddress) html += '<div class="small text-muted"><i class="bi bi-geo-alt me-1"></i>' + esc(d.formattedAddress) + '</div>';
            document.getElementById('addrSuggestBody').innerHTML = html;
        }

        form.addEventListener('submit', function (e) {
            if (addrConfirmed) return; // Entscheidung gefallen → durchlassen
            const street  = (val('#field_street') + ' ' + val('[name=streetno]')).trim();
            const zip     = val('#field_zipcode');
            const city    = val('#field_city');
            const country = val('[name=country]');
            if (!street && !zip && !city) return; // keine Adresse → normal anlegen

            e.preventDefault();
            const origBtn = submitBtn ? submitBtn.innerHTML : '';
            if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Adresse wird geprüft …'; }

            const body = new URLSearchParams({
                csrf_token: <?= json_encode(csrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
                address: street, address2: '', postCode: zip, city: city, regionCode: toRegion(country),
                member_uid: '<?= (int)$excludeUid ?>'
            });
            fetch('index.php?action=validate_address', {
                method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body
            }).then(r => r.json()).then(d => {
                if (!d || !d.ok) throw new Error(d?.error || 'Adressprüfung fehlgeschlagen.');
                const c = d.corrected || {};
                const orig = { address: street, postCode: zip, city: city, regionCode: toRegion(country) };
                const keys = ['address', 'postCode', 'city', 'regionCode'];
                const anyChange = keys.some(k => (c[k] || '').trim() !== '' && (orig[k] || '').trim().toLowerCase() !== (c[k] || '').trim().toLowerCase());
                if (!anyChange) {
                    if (d.hasIssues && !confirm((d.message || 'Adresse nicht eindeutig im Verzeichnis bestätigt.')
                        + '\n\nHausnummern werden nicht auf Existenz geprüft. Mit der Eingabe fortfahren?')) {
                        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = origBtn; }
                        return;
                    }
                    addrConfirmed = true; form.submit(); return;
                }
                pendingCorrected = c;
                renderSuggest(orig, d);
                if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = origBtn; }
                if (modal) modal.show(); else { addrConfirmed = true; form.submit(); }
            }).catch(error => {
                if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = origBtn; }
                if (confirm('Adressprüfung nicht verfügbar: ' + String(error.message || error)
                    + '\n\nMit der ungeprüften Eingabe fortfahren?')) {
                    addrConfirmed = true; form.submit();
                }
            });
        });

        const applyBtn = document.getElementById('addrApplyBtn');
        if (applyBtn) applyBtn.addEventListener('click', function () {
            const c = pendingCorrected || {};
            if (c.address) { const sp = splitStreetNo(c.address); setVal('#field_street', sp[0]); setVal('[name=streetno]', sp[1]); }
            if (c.postCode)   setVal('#field_zipcode', c.postCode);
            if (c.city)       setVal('#field_city', c.city);
            if (c.regionCode) setVal('[name=country]', c.regionCode);
            addrConfirmed = true;
            if (modal) modal.hide();
            form.submit();
        });
        const keepBtn = document.getElementById('addrKeepBtn');
        if (keepBtn) keepBtn.addEventListener('click', function () {
            addrConfirmed = true;
            if (modal) modal.hide();
            form.submit();
        });
    })();
    </script>
    <?php endif; ?>
    <?php
}

// ============================================================
// PAGINATION
// ============================================================

function renderPagination(int $current, int $total, string $baseUrl, string $pageParam = 'page'): void {
    if ($total <= 1) return;
    $sep = strpos($baseUrl, '?') !== false ? '&' : '?';
    ?>
    <nav class="mt-4 d-flex justify-content-center">
        <ul class="pagination pagination-sm">
            <li class="page-item <?= $current <= 1 ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= $baseUrl . $sep . $pageParam ?>=<?= $current - 1 ?>"><i class="bi bi-chevron-left"></i></a>
            </li>
            <?php
            $range = 3;
            $start = max(1, $current - $range);
            $end   = min($total, $current + $range);

            if ($start > 1): ?>
                <li class="page-item"><a class="page-link" href="<?= $baseUrl . $sep . $pageParam ?>=1">1</a></li>
                <?php if ($start > 2): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
            <?php endif; ?>

            <?php for ($i = $start; $i <= $end; $i++): ?>
                <li class="page-item <?= $i === $current ? 'active' : '' ?>">
                    <a class="page-link" href="<?= $baseUrl . $sep . $pageParam ?>=<?= $i ?>"><?= $i ?></a>
                </li>
            <?php endfor; ?>

            <?php if ($end < $total): ?>
                <?php if ($end < $total - 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                <li class="page-item"><a class="page-link" href="<?= $baseUrl . $sep . $pageParam ?>=<?= $total ?>"><?= $total ?></a></li>
            <?php endif; ?>

            <li class="page-item <?= $current >= $total ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= $baseUrl . $sep ?>page=<?= $current + 1 ?>"><i class="bi bi-chevron-right"></i></a>
            </li>
        </ul>
    </nav>
    <div class="text-center text-muted small mt-1">Seite <?= $current ?> von <?= $total ?></div>
    <?php
}

// ============================================================
// KIS-INTEGRATION (Mitglieder ↔ KIS)
// ============================================================

function kisFindByEmail(string $email): ?array
{
    if ($email === '') return null;
    try {
        $db   = getKisDb();
        $stmt = $db->prepare(
            "SELECT * FROM `mitgliederliste` WHERE `E-Mail` = :email LIMIT 1"
        );
        $stmt->execute([':email' => $email]);
        return $stmt->fetch() ?: null;
    } catch (Throwable) {
        return null;
    }
}

function kisSearchRows(string $q): array
{
    if ($q === '') return [];
    try {
        $db   = getKisDb();
        $like = '%' . $q . '%';
        $likeL = '%' . strtolower($q) . '%';
        $stmt = $db->prepare(
            "SELECT *
             FROM `mitgliederliste`
             WHERE `No_` LIKE :q
                OR LOWER(`First Name`) LIKE :ql
                OR LOWER(`Surname`) LIKE :ql
                OR LOWER(`E-Mail`) LIKE :ql
                OR LOWER(`City`) LIKE :ql
                OR `Post Code` LIKE :q
             LIMIT 100"
        );
        $stmt->execute([':q' => $like, ':ql' => $likeL]);
        return $stmt->fetchAll();
    } catch (Throwable) {
        return [];
    }
}

function kisLbl(string $col): string
{
    static $map = [
        'No_'                 => 'Mitglieds-Nr.',
        'Name'                => 'Name',
        'Name 2'              => 'Name 2',
        'First Name'          => 'Vorname',
        'Middle Name'         => 'Zweiter Vorname',
        'Surname'             => 'Nachname',
        'Salutation Code'     => 'Anrede',
        'Job Title'           => 'Berufsbezeichnung',
        'Address'             => 'Straße',
        'Address 2'           => 'Straße 2',
        'Post Code'           => 'PLZ',
        'City'                => 'Stadt',
        'Country_Region Code' => 'Land',
        'Phone No_'           => 'Telefon',
        'E-Mail'              => 'E-Mail',
        'Address Status Code' => 'Adress-Status',
    ];
    return $map[$col] ?? $col;
}
