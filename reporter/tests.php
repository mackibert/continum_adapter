<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
requireModule('tests');

function testsDb(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            env('DB_HOST_' . $origin, 'localhost'),
            env('DB_PORT_' . $origin, '3306'),
            env('DB_NAME_' . $origin)
        ),
        env('DB_USER_' . $origin), env('DB_PASS_' . $origin),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    return $pdo;
}

const TEST_SYNC_FIELDS = ['id', 'email', 'firstname', 'lastname', 'street', 'city', 'zipcode'];

// ── SMTP-Output parsen ────────────────────────────────────────────────────────
function parseSmtpOutput(string $raw): array {
    // ANSI-Codes entfernen
    $clean    = preg_replace('/\033\[[0-9;]*m/', '', $raw);
    $lines    = explode("\n", $clean);
    $sections = [];
    $secIdx   = -1;
    $stepIdx  = -1;
    $passed   = 0;
    $failed   = 0;

    foreach ($lines as $line) {
        $t = trim($line);

        // Sektion: ── Titel
        if (preg_match('/^──\s+(.+)/u', $t, $m)) {
            $sections[] = ['title' => trim($m[1]), 'steps' => []];
            $secIdx++;
            $stepIdx = -1;
            continue;
        }

        // Zusammenfassung — immer auswerten, unabhängig von $secIdx
        if (preg_match('/(\d+)\s+bestanden/',      $line, $m)) $passed = (int)$m[1];
        if (preg_match('/(\d+)\s+fehlgeschlagen/', $line, $m)) $failed = (int)$m[1];

        if ($secIdx < 0) continue;

        // ✓ Erfolg
        if (preg_match('/^\s*✓\s+(.+)/u', $line, $m)) {
            $sections[$secIdx]['steps'][] = ['type' => 'ok',   'text' => trim($m[1]), 'detail' => ''];
            $stepIdx = count($sections[$secIdx]['steps']) - 1;
            continue;
        }
        // ✗ Fehler
        if (preg_match('/^\s*✗\s+(.+)/u', $line, $m)) {
            $sections[$secIdx]['steps'][] = ['type' => 'fail', 'text' => trim($m[1]), 'detail' => ''];
            $stepIdx = count($sections[$secIdx]['steps']) - 1;
            continue;
        }
        // Detail-Zeile: → Grund (eingerückt, folgt auf ✗)
        if ($stepIdx >= 0 && preg_match('/^\s{4,}→\s+(.+)/u', $line, $m)) {
            $sections[$secIdx]['steps'][$stepIdx]['detail'] = trim($m[1]);
            continue;
        }
        // ⚠ Warnung
        if (preg_match('/⚠\s*(.+)/u', $line, $m)) {
            $sections[$secIdx]['steps'][] = ['type' => 'warn', 'text' => trim($m[1]), 'detail' => ''];
            $stepIdx = count($sections[$secIdx]['steps']) - 1;
            continue;
        }
        // Übersprungen
        if (str_contains($line, 'übersprungen')) {
            $sections[$secIdx]['steps'][] = ['type' => 'skip', 'text' => trim($line), 'detail' => ''];
            $stepIdx = -1;
            continue;
        }
    }

    return ['sections' => $sections, 'passed' => $passed, 'failed' => $failed];
}

// ── Screenshot-Auslieferung (Sprechstunde-Test) ───────────────────────────────
// Streamt eine einzelne PNG-Datei aus test-results/sprechstunde/. Auth ist durch
// requireModule('tests') oben bereits sichergestellt; Dateiname wird streng validiert.
if (isset($_GET['shot'])) {
    $name = basename((string)$_GET['shot']);
    $file = __DIR__ . '/test-results/sprechstunde/' . $name;
    if (!preg_match('/^\d{2}_[a-z0-9_-]+\.png$/i', $name) || !is_file($file)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/png');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: no-store');
    readfile($file);
    exit;
}

// ── JSON-Endpoints ────────────────────────────────────────────────────────────
if (isset($_GET['json'])) {
    header('Content-Type: application/json');

    // 5 zufällige Datensätze aus tempuser
    if ($_GET['json'] === 'fetch_sample') {
        try {
            $db     = testsDb();
            $fields = implode(', ', TEST_SYNC_FIELDS);
            $stmt   = $db->query("SELECT {$fields} FROM tempuser ORDER BY RAND() LIMIT 5");
            echo json_encode(['ok' => true, 'records' => $stmt->fetchAll()]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // Einzelnen Datensatz aus user per id holen
    if ($_GET['json'] === 'compare') {
        $id = trim($_GET['id'] ?? '');
        if (!preg_match('/^\d+$/', $id)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Ungültige ID']);
            exit;
        }
        try {
            $db     = testsDb();
            $fields = implode(', ', TEST_SYNC_FIELDS);
            $stmt   = $db->prepare("SELECT {$fields} FROM user WHERE id = ? ORDER BY timestamp DESC LIMIT 1");
            $stmt->execute([$id]);
            echo json_encode(['ok' => true, 'user' => $stmt->fetch() ?: null]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // test_smtp.php ausführen und Output strukturiert zurückgeben
    if ($_GET['json'] === 'smtp_test') {
        if (!function_exists('exec')) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'exec() ist auf diesem Server deaktiviert.']);
            exit;
        }
        $args = '';
        if (!empty($_GET['skip_send'])) $args .= ' --skip-send';
        if (!empty($_GET['skip_db']))   $args .= ' --skip-db';

        // PHP_BINARY ermitteln — FPM-Binary ausschließen, CLI-Pfade durchsuchen
        $phpBin = PHP_BINARY;
        $isFpm  = str_contains($phpBin, 'fpm') || !is_executable($phpBin);
        if ($isFpm) {
            $phpBin = '';
            $candidates = [
                '/usr/bin/php8.4', '/usr/bin/php8.3', '/usr/bin/php8.2', '/usr/bin/php8.1',
                '/usr/bin/php', '/usr/local/bin/php',
                '/opt/homebrew/bin/php', '/opt/homebrew/opt/php/bin/php',
                '/usr/local/opt/php/bin/php',
            ];
            foreach ($candidates as $p) {
                if (is_executable($p) && !str_contains($p, 'fpm')) {
                    $phpBin = $p;
                    break;
                }
            }
            if ($phpBin === '') {
                // Letzter Ausweg: `which php` via Shell
                $found = trim(shell_exec('which php 2>/dev/null') ?: '');
                if ($found !== '' && is_executable($found) && !str_contains($found, 'fpm')) {
                    $phpBin = $found;
                }
            }
        }

        $script  = escapeshellarg(__DIR__ . '/test_smtp.php');
        $cmd     = escapeshellarg($phpBin) . ' ' . $script . $args . ' 2>&1';
        $lines   = [];
        $retCode = -1;
        exec($cmd, $lines, $retCode);

        $raw                 = implode("\n", $lines);
        $parsed              = parseSmtpOutput($raw);
        $parsed['ok']        = true;
        $parsed['exit_code'] = $retCode;
        $parsed['raw']       = $raw;
        $parsed['php_bin']   = $phpBin;
        echo json_encode($parsed);
        exit;
    }

    // Tokens & Passwort in user prüfen
    if ($_GET['json'] === 'token_check') {
        if (!isAdmin()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Nur für Admins.']);
            exit;
        }
        try {
            $db = testsDb();
                        $defaultCredential = defaultMemberCredential();

                        $statsStmt = $db->prepare("
                SELECT
                  COUNT(*)                                                                 AS total,
                  SUM(password IS NULL OR password = '')                                  AS pw_missing,
                                    SUM(password IS NOT NULL AND password != '' AND password = :pw_default)  AS pw_default,
                                    SUM(password IS NOT NULL AND password != '' AND password != :pw_custom) AS pw_custom,
                                    SUM(access_token  IS NULL OR access_token  != :token_bad)              AS token_bad,
                                    SUM(onetimetoken  IS NULL OR onetimetoken  != :otp_bad)              AS otp_bad,
                  SUM(
                    (password IS NOT NULL AND password != '') AND
                                        access_token  = :token_ok AND
                                        onetimetoken  = :otp_ok
                  )                                                                        AS all_ok
                FROM user
                        ");
                        $statsStmt->execute([
                                ':pw_default' => $defaultCredential, ':pw_custom' => $defaultCredential,
                                ':token_bad' => $defaultCredential, ':otp_bad' => $defaultCredential,
                                ':token_ok' => $defaultCredential, ':otp_ok' => $defaultCredential,
                        ]);
                        $stats = $statsStmt->fetch();

                        $issuesStmt = $db->prepare("
                SELECT
                  uid, id,
                  CONCAT(COALESCE(firstname,''), ' ', COALESCE(lastname,'')) AS name,
                  email,
                  (password IS NULL OR password = '')                  AS pw_missing,
                                    (password IS NOT NULL AND password = :pw_default)     AS pw_default,
                                    (access_token  IS NULL OR access_token  != :token_bad) AS token_bad,
                                    (onetimetoken  IS NULL OR onetimetoken  != :otp_bad) AS otp_bad
                FROM user
                WHERE (password IS NULL OR password = '')
                                     OR (access_token  IS NULL OR access_token  != :token_where)
                                     OR (onetimetoken  IS NULL OR onetimetoken  != :otp_where)
                ORDER BY uid DESC
                LIMIT 200
                        ");
                        $issuesStmt->execute([
                                ':pw_default' => $defaultCredential, ':token_bad' => $defaultCredential,
                                ':otp_bad' => $defaultCredential, ':token_where' => $defaultCredential,
                                ':otp_where' => $defaultCredential,
                        ]);
                        $issues = $issuesStmt->fetchAll();

            echo json_encode(['ok' => true, 'stats' => $stats, 'issues' => $issues]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // Doubletten in user prüfen
    if ($_GET['json'] === 'duplicate_check') {
        try {
            $db = testsDb();

            // Hilfsfunktion: Doubletten-Gruppen für ein Feld laden
            $loadGroups = function(string $field) use ($db): array {
                // Gruppen mit count > 1
                $stmt = $db->query("
                    SELECT `{$field}` AS val, COUNT(*) AS cnt
                    FROM user
                    WHERE `{$field}` IS NOT NULL AND `{$field}` != ''
                    GROUP BY `{$field}`
                    HAVING cnt > 1
                    ORDER BY cnt DESC, `{$field}`
                    LIMIT 50
                ");
                $groups = $stmt->fetchAll();
                if (empty($groups)) return [];

                // Datensätze aller betroffenen Gruppen in einer Abfrage
                $vals  = array_column($groups, 'val');
                $ph    = implode(',', array_fill(0, count($vals), '?'));
                $rows  = $db->prepare("
                    SELECT uid, id, firstname, lastname, name, salutation, title,
                           email, street, streetno, zipcode, city, country,
                           status, role, newsletter, source, protected_user, timestamp,
                           `{$field}` AS match_val
                    FROM user
                    WHERE `{$field}` IN ({$ph})
                    ORDER BY `{$field}`, uid
                ");
                $rows->execute($vals);
                $byVal = [];
                foreach ($rows->fetchAll() as $r) {
                    $byVal[$r['match_val']][] = $r;
                }

                $result = [];
                foreach ($groups as $g) {
                    $result[] = [
                        'value'   => $g['val'],
                        'count'   => (int)$g['cnt'],
                        'records' => $byVal[$g['val']] ?? [],
                    ];
                }
                return $result;
            };

            $byEmail = $loadGroups('email');
            $byId    = $loadGroups('id');

            $totalUser = (int)$db->query("SELECT COUNT(*) FROM user")->fetchColumn();

            echo json_encode([
                'ok'         => true,
                'total_user' => $totalUser,
                'by_email'   => [
                    'group_count'  => count($byEmail),
                    'record_count' => array_sum(array_column($byEmail, 'count')),
                    'groups'       => $byEmail,
                ],
                'by_id'      => [
                    'group_count'  => count($byId),
                    'record_count' => array_sum(array_column($byId, 'count')),
                    'groups'       => $byId,
                ],
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // Datensatz aus user löschen (nur POST, nur Admin)
    if ($_GET['json'] === 'delete_user') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Zugriff verweigert.']);
            exit;
        }
        if (!isAdmin()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Nur Administratoren dürfen Datensätze löschen.']);
            exit;
        }
        $uid = (int)($_POST['uid'] ?? 0);
        if ($uid <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Ungültige UID.']);
            exit;
        }
        try {
            $db   = testsDb();
            $stmt = $db->prepare("SELECT uid, protected_user FROM user WHERE uid = ? LIMIT 1");
            $stmt->execute([$uid]);
            $row  = $stmt->fetch();
            if (!$row) {
                echo json_encode(['ok' => false, 'error' => 'Datensatz nicht gefunden.']);
                exit;
            }
            if (!empty($row['protected_user'])) {
                echo json_encode(['ok' => false, 'error' => 'Datensatz ist geschützt und kann nicht gelöscht werden.']);
                exit;
            }
            $db->prepare("DELETE FROM user WHERE uid = ?")->execute([$uid]);
            echo json_encode(['ok' => true]);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // Smoke-Tests browserlos (PHP/cURL) ausführen — kein Chromium/Playwright nötig
    if ($_GET['json'] === 'smoke_run') {
        require_once __DIR__ . '/smoke_web.php';
        set_time_limit(120);
        $dir     = __DIR__;
        $payload = smokeWebRun('manual');
        $retCode = (int)($payload['failed'] ?? 0) === 0 ? 0 : 1;

        // Ergebnis auch als Datei ablegen (Kompatibilität mit bisheriger Anzeige)
        $jsonFile = $dir . '/test-results/smoke-latest.json';
        if (!is_dir(dirname($jsonFile))) @mkdir(dirname($jsonFile), 0775, true);
        @file_put_contents($jsonFile, json_encode($payload, JSON_UNESCAPED_UNICODE));

        // In DB speichern (nutzt getDb() aus config.php)
        try {
            $db = getDb();
            $db->exec("CREATE TABLE IF NOT EXISTS smoke_test_results (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                run_at       DATETIME         NOT NULL,
                triggered_by VARCHAR(50)      NOT NULL DEFAULT 'schedule',
                total_tests  TINYINT UNSIGNED NOT NULL DEFAULT 0,
                passed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                failed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                duration_ms  INT UNSIGNED     NOT NULL DEFAULT 0,
                results      LONGTEXT,
                INDEX idx_run_at (run_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $stmt = $db->prepare(
                "INSERT INTO smoke_test_results (run_at, triggered_by, total_tests, passed, failed, duration_ms, results)
                 VALUES (:run_at, :by, :total, :passed, :failed, :ms, :results)"
            );
            $stmt->execute([
                ':run_at'  => date('Y-m-d H:i:s', strtotime($payload['run_at'] ?? 'now')),
                ':by'      => substr($payload['triggered_by'] ?? 'manual', 0, 50),
                ':total'   => (int)($payload['total_tests'] ?? 0),
                ':passed'  => (int)($payload['passed'] ?? 0),
                ':failed'  => (int)($payload['failed'] ?? 0),
                ':ms'      => (int)($payload['duration_ms'] ?? 0),
                ':results' => json_encode($payload['results'] ?? []),
            ]);
        } catch (Throwable $e) {}

        $payload['ok']        = true;
        $payload['exit_code'] = $retCode;
        echo json_encode($payload);
        exit;
    }

    // Login-Test via Playwright ausführen
    if ($_GET['json'] === 'login_run') {
        if (!function_exists('exec')) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'exec() ist auf diesem Server deaktiviert.']);
            exit;
        }
        $dir          = __DIR__;
        $browsersPath = $dir . '/playwright-browsers';
        $nodeSetup    = 'export NVM_DIR="$HOME/.nvm"; [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"; export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"';
        // Browser-Download beim ersten Lauf kann 1-2 Min dauern
        set_time_limit(300);
        // PLAYWRIGHT_BROWSERS_PATH im Projektordner → kein ~/ nötig, deploybar
        $cmd = sprintf(
            '%s; cd %s && { [ -f node_modules/.bin/playwright ] || npm install --silent 2>&1; } && PLAYWRIGHT_BROWSERS_PATH=%s node ./node_modules/.bin/playwright install chromium 2>&1 && PLAYWRIGHT_BROWSERS_PATH=%s SMOKE_TRIGGERED_BY=manual SMOKE_REPORT_URL= node ./node_modules/.bin/playwright test --config=playwright.login.config.js 2>&1',
            $nodeSetup,
            escapeshellarg($dir),
            escapeshellarg($browsersPath),
            escapeshellarg($browsersPath)
        );
        $lines   = [];
        $retCode = -1;
        exec($cmd, $lines, $retCode);

        $jsonFile = $dir . '/test-results/login-latest.json';
        $payload  = file_exists($jsonFile) ? json_decode(file_get_contents($jsonFile), true) : null;

        if (!is_array($payload)) {
            echo json_encode(['ok' => false, 'error' => 'Playwright-Output nicht lesbar.', 'raw' => implode("\n", $lines), 'exit_code' => $retCode]);
            exit;
        }

        try {
            $db = getDb();
            $db->exec("CREATE TABLE IF NOT EXISTS login_test_results (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                run_at       DATETIME         NOT NULL,
                triggered_by VARCHAR(50)      NOT NULL DEFAULT 'manual',
                total_tests  TINYINT UNSIGNED NOT NULL DEFAULT 0,
                passed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                failed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                duration_ms  INT UNSIGNED     NOT NULL DEFAULT 0,
                results      LONGTEXT,
                INDEX idx_run_at (run_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $stmt = $db->prepare(
                "INSERT INTO login_test_results (run_at, triggered_by, total_tests, passed, failed, duration_ms, results)
                 VALUES (:run_at, :by, :total, :passed, :failed, :ms, :results)"
            );
            $stmt->execute([
                ':run_at'  => date('Y-m-d H:i:s', strtotime($payload['run_at'] ?? 'now')),
                ':by'      => substr($payload['triggered_by'] ?? 'manual', 0, 50),
                ':total'   => (int)($payload['total_tests'] ?? 0),
                ':passed'  => (int)($payload['passed'] ?? 0),
                ':failed'  => (int)($payload['failed'] ?? 0),
                ':ms'      => (int)($payload['duration_ms'] ?? 0),
                ':results' => json_encode($payload['results'] ?? []),
            ]);
        } catch (Throwable $e) {}

        $payload['ok']        = true;
        $payload['exit_code'] = $retCode;
        echo json_encode($payload);
        exit;
    }

    // Admin-Login-Test via Playwright ausführen
    if ($_GET['json'] === 'admin_run') {
        if (!function_exists('exec')) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'exec() ist auf diesem Server deaktiviert.']);
            exit;
        }
        $dir          = __DIR__;
        $browsersPath = $dir . '/playwright-browsers';
        $nodeSetup    = 'export NVM_DIR="$HOME/.nvm"; [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"; export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"';
        set_time_limit(300);
        $cmd = sprintf(
            '%s; cd %s && { [ -f node_modules/.bin/playwright ] || npm install --silent 2>&1; } && PLAYWRIGHT_BROWSERS_PATH=%s node ./node_modules/.bin/playwright install chromium 2>&1 && PLAYWRIGHT_BROWSERS_PATH=%s SMOKE_TRIGGERED_BY=manual SMOKE_REPORT_URL= node ./node_modules/.bin/playwright test --config=playwright.admin.config.js 2>&1',
            $nodeSetup,
            escapeshellarg($dir),
            escapeshellarg($browsersPath),
            escapeshellarg($browsersPath)
        );
        $lines   = [];
        $retCode = -1;
        exec($cmd, $lines, $retCode);

        $jsonFile = $dir . '/test-results/admin-login-latest.json';
        $payload  = file_exists($jsonFile) ? json_decode(file_get_contents($jsonFile), true) : null;

        if (!is_array($payload)) {
            echo json_encode(['ok' => false, 'error' => 'Playwright-Output nicht lesbar.', 'raw' => implode("\n", $lines), 'exit_code' => $retCode]);
            exit;
        }

        try {
            $db = getDb();
            $db->exec("CREATE TABLE IF NOT EXISTS admin_test_results (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                run_at       DATETIME         NOT NULL,
                triggered_by VARCHAR(50)      NOT NULL DEFAULT 'manual',
                total_tests  TINYINT UNSIGNED NOT NULL DEFAULT 0,
                passed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                failed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                duration_ms  INT UNSIGNED     NOT NULL DEFAULT 0,
                results      LONGTEXT,
                INDEX idx_run_at (run_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->prepare(
                "INSERT INTO admin_test_results (run_at, triggered_by, total_tests, passed, failed, duration_ms, results)
                 VALUES (:run_at, :by, :total, :passed, :failed, :ms, :results)"
            )->execute([
                ':run_at'  => date('Y-m-d H:i:s', strtotime($payload['run_at'] ?? 'now')),
                ':by'      => substr($payload['triggered_by'] ?? 'manual', 0, 50),
                ':total'   => (int)($payload['total_tests'] ?? 0),
                ':passed'  => (int)($payload['passed'] ?? 0),
                ':failed'  => (int)($payload['failed'] ?? 0),
                ':ms'      => (int)($payload['duration_ms'] ?? 0),
                ':results' => json_encode($payload['results'] ?? []),
            ]);
        } catch (Throwable $e) {}

        $payload['ok']        = true;
        $payload['exit_code'] = $retCode;
        echo json_encode($payload);
        exit;
    }

    // UID-Dedup-Test via Playwright ausführen
    if ($_GET['json'] === 'dedup_run') {
        if (!function_exists('exec')) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'exec() ist auf diesem Server deaktiviert.']);
            exit;
        }
        $dir          = __DIR__;
        $browsersPath = $dir . '/playwright-browsers';
        $nodeSetup    = 'export NVM_DIR="$HOME/.nvm"; [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"; export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"';
        set_time_limit(300);
        $cmd = sprintf(
            '%s; cd %s && { [ -f node_modules/.bin/playwright ] || npm install --silent 2>&1; } && PLAYWRIGHT_BROWSERS_PATH=%s node ./node_modules/.bin/playwright install chromium 2>&1 && PLAYWRIGHT_BROWSERS_PATH=%s SMOKE_TRIGGERED_BY=manual SMOKE_REPORT_URL= node ./node_modules/.bin/playwright test --config=playwright.dedup.config.js 2>&1',
            $nodeSetup,
            escapeshellarg($dir),
            escapeshellarg($browsersPath),
            escapeshellarg($browsersPath)
        );
        $lines   = [];
        $retCode = -1;
        exec($cmd, $lines, $retCode);

        $jsonFile = $dir . '/test-results/uid-dedup-latest.json';
        $payload  = file_exists($jsonFile) ? json_decode(file_get_contents($jsonFile), true) : null;

        if (!is_array($payload)) {
            echo json_encode(['ok' => false, 'error' => 'Playwright-Output nicht lesbar.', 'raw' => implode("\n", $lines), 'exit_code' => $retCode]);
            exit;
        }

        try {
            $db = getDb();
            $db->exec("CREATE TABLE IF NOT EXISTS dedup_test_results (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                run_at       DATETIME         NOT NULL,
                triggered_by VARCHAR(50)      NOT NULL DEFAULT 'manual',
                total_tests  TINYINT UNSIGNED NOT NULL DEFAULT 0,
                passed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                failed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                duration_ms  INT UNSIGNED     NOT NULL DEFAULT 0,
                results      LONGTEXT,
                INDEX idx_run_at (run_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->prepare(
                "INSERT INTO dedup_test_results (run_at, triggered_by, total_tests, passed, failed, duration_ms, results)
                 VALUES (:run_at, :by, :total, :passed, :failed, :ms, :results)"
            )->execute([
                ':run_at'  => date('Y-m-d H:i:s', strtotime($payload['run_at'] ?? 'now')),
                ':by'      => substr($payload['triggered_by'] ?? 'manual', 0, 50),
                ':total'   => (int)($payload['total_tests'] ?? 0),
                ':passed'  => (int)($payload['passed'] ?? 0),
                ':failed'  => (int)($payload['failed'] ?? 0),
                ':ms'      => (int)($payload['duration_ms'] ?? 0),
                ':results' => json_encode($payload['results'] ?? []),
            ]);
        } catch (Throwable $e) {}

        $payload['ok']        = true;
        $payload['exit_code'] = $retCode;
        echo json_encode($payload);
        exit;
    }

    // Sprechstunde-Deep-Test via Playwright ausführen
    if ($_GET['json'] === 'sprech_run') {
        if (!function_exists('exec')) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'exec() ist auf diesem Server deaktiviert.']);
            exit;
        }
        // Nur bei ausdrücklichem Opt-in wird die Anfrage WIRKLICH abgesendet.
        $doSubmit  = !empty($_GET['submit']) && $_GET['submit'] === '1';
        $submitEnv = $doSubmit ? '1' : '0';

        $dir          = __DIR__;
        $browsersPath = $dir . '/playwright-browsers';
        $nodeSetup    = 'export NVM_DIR="$HOME/.nvm"; [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"; export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"';
        set_time_limit(300);
        $cmd = sprintf(
            '%s; cd %s && { [ -f node_modules/.bin/playwright ] || npm install --silent 2>&1; } && PLAYWRIGHT_BROWSERS_PATH=%s node ./node_modules/.bin/playwright install chromium 2>&1 && PLAYWRIGHT_BROWSERS_PATH=%s SMOKE_TRIGGERED_BY=manual SPRECH_SUBMIT=%s SMOKE_REPORT_URL= node ./node_modules/.bin/playwright test --config=playwright.sprechstunde.config.js 2>&1',
            $nodeSetup,
            escapeshellarg($dir),
            escapeshellarg($browsersPath),
            escapeshellarg($browsersPath),
            escapeshellarg($submitEnv)
        );
        // Alte Screenshots des vorigen Laufs entfernen, damit nur der aktuelle Satz erscheint.
        $shotDir = $dir . '/test-results/sprechstunde';
        if (is_dir($shotDir)) {
            foreach (glob($shotDir . '/*.png') ?: [] as $old) { @unlink($old); }
        }
        // Altes Ergebnis vor dem Lauf entfernen → verhindert „stiller Erfolg" mit veralteter JSON.
        $jsonFile = $dir . '/test-results/sprechstunde-latest.json';
        @unlink($jsonFile);

        $startTs = time();
        $lines   = [];
        $retCode = -1;
        exec($cmd, $lines, $retCode);

        // Nur ein FRISCH erzeugtes Ergebnis akzeptieren (mtime >= Startzeit).
        $fresh   = is_file($jsonFile) && filemtime($jsonFile) >= $startTs;
        $payload = $fresh ? json_decode((string)file_get_contents($jsonFile), true) : null;

        if (!is_array($payload)) {
            $raw = trim(implode("\n", $lines));
            if (preg_match('/not found|No such file|ENOENT|command not found|cannot find module|is not recognized/i', $raw)) {
                $hint = 'Node.js/Playwright ist auf diesem Server nicht (vollständig) verfügbar. '
                      . 'Der Sprechstunde-Test benötigt Node.js + Chromium (Playwright) auf dem Host — '
                      . 'auf reinen PHP-Hostings läuft er nicht.';
            } elseif ($retCode !== 0) {
                $hint = 'Playwright wurde nicht erfolgreich ausgeführt (Exit-Code ' . $retCode . ').';
            } else {
                $hint = 'Es wurde kein frisches Testergebnis erzeugt (keine aktuelle sprechstunde-latest.json).';
            }
            echo json_encode([
                'ok'        => false,
                'error'     => $hint,
                'raw'       => $raw !== '' ? $raw : '(keine Ausgabe vom Testlauf)',
                'exit_code' => $retCode,
            ]);
            exit;
        }

        try {
            $db = getDb();
            $db->exec("CREATE TABLE IF NOT EXISTS sprech_test_results (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                run_at       DATETIME         NOT NULL,
                triggered_by VARCHAR(50)      NOT NULL DEFAULT 'manual',
                total_tests  TINYINT UNSIGNED NOT NULL DEFAULT 0,
                passed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                failed       TINYINT UNSIGNED NOT NULL DEFAULT 0,
                duration_ms  INT UNSIGNED     NOT NULL DEFAULT 0,
                results      LONGTEXT,
                INDEX idx_run_at (run_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->prepare(
                "INSERT INTO sprech_test_results (run_at, triggered_by, total_tests, passed, failed, duration_ms, results)
                 VALUES (:run_at, :by, :total, :passed, :failed, :ms, :results)"
            )->execute([
                ':run_at'  => date('Y-m-d H:i:s', strtotime($payload['run_at'] ?? 'now')),
                ':by'      => substr(($doSubmit ? 'manual+send' : 'manual'), 0, 50),
                ':total'   => (int)($payload['total_tests'] ?? 0),
                ':passed'  => (int)($payload['passed'] ?? 0),
                ':failed'  => (int)($payload['failed'] ?? 0),
                ':ms'      => (int)($payload['duration_ms'] ?? 0),
                ':results' => json_encode($payload['results'] ?? []),
            ]);
        } catch (Throwable $e) {}

        $payload['ok']        = true;
        $payload['submitted'] = $doSubmit;
        $payload['exit_code'] = $retCode;

        // Aktuelle Screenshots (sortiert) für die Anzeige mitgeben.
        $shots = [];
        foreach (glob($shotDir . '/*.png') ?: [] as $f) { $shots[] = basename($f); }
        natsort($shots);
        $payload['screenshots'] = array_values($shots);

        echo json_encode($payload);
        exit;
    }

    // Verlauf für Playwright-Suites abrufen
    if ($_GET['json'] === 'history') {
        $suite  = $_GET['suite'] ?? '';
        $tables = [
            'smoke' => 'smoke_test_results',
            'login' => 'login_test_results',
            'admin' => 'admin_test_results',
            'dedup' => 'dedup_test_results',
            'sprech' => 'sprech_test_results',
        ];
        if (!array_key_exists($suite, $tables)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Unbekannte Suite.']);
            exit;
        }
        try {
            $db   = getDb();
            $tbl  = $tables[$suite];
            $rows = $db->query(
                "SELECT id, run_at, triggered_by, total_tests, passed, failed, duration_ms, results
                   FROM {$tbl} ORDER BY run_at DESC LIMIT 20"
            )->fetchAll();
            foreach ($rows as &$r) {
                $r['results'] = json_decode($r['results'] ?? '[]', true) ?? [];
            }
            echo json_encode(['ok' => true, 'runs' => $rows]);
        } catch (Throwable) {
            echo json_encode(['ok' => true, 'runs' => []]);
        }
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unbekannte Aktion']);
    exit;
}

layoutStart('Tests', 'tests', 'tests');
?>
<script>const CSRF_TOKEN = '<?= csrfToken() ?>';</script>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0 fw-bold"><i class="bi bi-check2-square me-2"></i>Tests</h5>
</div>

<ul class="nav nav-tabs mb-4" id="testTabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link active" id="tab-playwright-btn" data-bs-toggle="tab" data-bs-target="#tab-playwright" type="button" role="tab">
            <i class="bi bi-play-btn me-1"></i>Playwright
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-system-btn" data-bs-toggle="tab" data-bs-target="#tab-system" type="button" role="tab">
            <i class="bi bi-database me-1"></i>System &amp; Datenbank
        </button>
    </li>
</ul>

<div class="tab-content">

<div class="tab-pane fade" id="tab-system" role="tabpanel">

<!-- ── Test 1: Sync-Result ────────────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-arrow-repeat me-2"></i>Sync-Result — Datenbankabgleich</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">tempuser ↔ user</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Wählt <strong>5 zufällige Datensätze</strong> aus <code>tempuser</code> und vergleicht diese
            mit dem aktuellen Eintrag in <code>user</code> (gleiche <code>id</code>).<br>
            Verglichene Felder:
            <code>id</code>, <code>email</code>, <code>firstname</code>, <code>lastname</code>,
            <code>street</code>, <code>city</code>, <code>zipcode</code>
        </p>

        <button id="btn-sync-result" class="btn btn-primary" onclick="runSyncResult()">
            <i class="bi bi-play-fill me-1"></i>Sync-Result starten
        </button>

        <div id="runner-area" style="display:none;" class="mt-4">
            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-semibold text-muted" id="progress-label">Vorbereitung…</span>
                    <span class="small fw-semibold text-muted" id="progress-pct">0 %</span>
                </div>
                <div class="progress" style="height:10px;">
                    <div id="progress-bar"
                         class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                         role="progressbar" style="width:0%;transition:width .35s ease;"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
            </div>
            <div class="small text-uppercase fw-semibold text-muted mb-1" style="letter-spacing:.05em;">Protokoll</div>
            <div id="step-log" class="rounded border p-3"
                 style="background:#f6f8fa;font-family:'Menlo','Consolas','Courier New',monospace;
                        font-size:11.5px;line-height:1.85;max-height:240px;overflow-y:auto;"></div>
        </div>
    </div>
</div>

<div id="results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — Sync-Result</h6>
        <div id="summary-badges" class="d-flex gap-2"></div>
    </div>
    <div id="results-content"></div>
</div>

<!-- ── Test 2: Mailserver ─────────────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-envelope-check me-2"></i>Mailserver — SMTP-Test</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">test_smtp.php</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Führt <code>test_smtp.php</code> aus und prüft:
            <strong>.env-Konfiguration</strong>,
            <strong>Mail-Templates &amp; Platzhalter</strong>,
            <strong>SMTP TCP/TLS-Verbindung</strong>,
            <strong>Mail-Versand</strong> und
            <strong>Mailer-DB-Tabelle</strong>.
        </p>

        <div class="d-flex align-items-center gap-3 flex-wrap">
            <button id="btn-smtp-test" class="btn btn-primary" onclick="runSmtpTest()">
                <i class="bi bi-play-fill me-1"></i>Mailserver testen
            </button>
            <div class="form-check mb-0">
                <input type="checkbox" id="chk-skip-send" class="form-check-input" checked>
                <label for="chk-skip-send" class="form-check-label small text-muted">
                    Mail-Versand überspringen <span class="text-muted">(kein echter Versand)</span>
                </label>
            </div>
        </div>

        <div id="smtp-runner-area" style="display:none;" class="mt-4">
            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-semibold text-muted" id="smtp-progress-label">—</span>
                    <span class="small fw-semibold text-muted" id="smtp-progress-pct">0 %</span>
                </div>
                <div class="progress" style="height:10px;">
                    <div id="smtp-progress-bar"
                         class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                         role="progressbar" style="width:0%;transition:width .35s ease;"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
            </div>
            <div class="small text-uppercase fw-semibold text-muted mb-1" style="letter-spacing:.05em;">Protokoll</div>
            <div id="smtp-step-log" class="rounded border p-3"
                 style="background:#f6f8fa;font-family:'Menlo','Consolas','Courier New',monospace;
                        font-size:11.5px;line-height:1.85;max-height:280px;overflow-y:auto;"></div>
        </div>
    </div>
</div>

<div id="smtp-results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — Mailserver</h6>
        <div id="smtp-summary-badges" class="d-flex gap-2 flex-wrap"></div>
    </div>
    <div id="smtp-results-content"></div>
</div>

<!-- ── Test 3: Tokens & Passwort ──────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-key me-2"></i>Tokens &amp; Passwort — Datenbankprüfung</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">user</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Prüft alle Datensätze in <code>user</code> auf drei Kriterien:
        </p>
        <ul class="text-muted small mb-3">
            <li><strong>Passwort gesetzt</strong> — weder <code>NULL</code> noch leer (konfigurierter Initialwert oder individuell)</li>
            <li><strong>access_token</strong> entspricht dem konfigurierten Initialwert</li>
            <li><strong>onetimetoken</strong> entspricht dem konfigurierten Initialwert</li>
        </ul>

        <button id="btn-token-check" class="btn btn-primary" onclick="runTokenCheck()">
            <i class="bi bi-play-fill me-1"></i>Prüfung starten
        </button>

        <div id="token-runner-area" style="display:none;" class="mt-4">
            <div class="small text-uppercase fw-semibold text-muted mb-1" style="letter-spacing:.05em;">Protokoll</div>
            <div id="token-log" class="rounded border p-3"
                 style="background:#f6f8fa;font-family:'Menlo','Consolas','Courier New',monospace;
                        font-size:11.5px;line-height:1.85;max-height:200px;overflow-y:auto;"></div>
        </div>
    </div>
</div>

<div id="token-results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — Tokens &amp; Passwort</h6>
        <div id="token-summary-badges" class="d-flex gap-2 flex-wrap"></div>
    </div>
    <div id="token-results-content"></div>
</div>

<!-- ── Test 4: Doubletten ────────────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-copy me-2"></i>Doubletten — Duplikat-Erkennung</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">user</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Sucht in <code>user</code> nach Datensätzen, die denselben Wert in einem der folgenden
            Felder teilen:
        </p>
        <ul class="text-muted small mb-3">
            <li><strong>E-Mail</strong> — identische <code>email</code>-Adresse</li>
            <li><strong>Mitgliedsnummer</strong> — identischer <code>id</code>-Wert</li>
        </ul>

        <button id="btn-dup-check" class="btn btn-primary" onclick="runDupCheck()">
            <i class="bi bi-play-fill me-1"></i>Prüfung starten
        </button>

        <div id="dup-runner-area" style="display:none;" class="mt-4">
            <div class="small text-uppercase fw-semibold text-muted mb-1" style="letter-spacing:.05em;">Protokoll</div>
            <div id="dup-log" class="rounded border p-3"
                 style="background:#f6f8fa;font-family:'Menlo','Consolas','Courier New',monospace;
                        font-size:11.5px;line-height:1.85;max-height:180px;overflow-y:auto;"></div>
        </div>
    </div>
</div>

<div id="dup-results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — Doubletten</h6>
        <div id="dup-summary-badges" class="d-flex gap-2 flex-wrap"></div>
    </div>
    <div id="dup-results-content"></div>
</div>

</div><!-- /tab-system -->

<div class="tab-pane fade show active" id="tab-playwright" role="tabpanel">

<!-- ── Test 5: Smoke-Tests ───────────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-globe2 me-2"></i>Smoke-Tests — herzstiftung.de</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">playwright</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Prüft die Erreichbarkeit der wichtigsten Seiten auf <strong>herzstiftung.de</strong>
            via Playwright/Chromium — HTTP-Status 200, Seitentitel und Grundstruktur (Header, Footer).
        </p>
        <ul class="list-unstyled text-muted small mb-3 d-flex flex-wrap gap-3">
            <li><i class="bi bi-globe me-1"></i>Startseite</li>
            <li><i class="bi bi-person-plus me-1"></i>Mitgliedschaft</li>
            <li><i class="bi bi-heart me-1"></i>Spendenseite</li>
            <li><i class="bi bi-search me-1"></i>Suchseite</li>
            <li><i class="bi bi-calendar-event me-1"></i>Veranstaltungen</li>
        </ul>
        <button id="btn-smoke-test" class="btn btn-primary" onclick="runSmokeTest()">
            <i class="bi bi-play-fill me-1"></i>Smoke-Tests starten
        </button>
        <div id="smoke-runner-area" style="display:none;" class="mt-4">
            <div class="mb-2">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-semibold text-muted" id="smoke-progress-label">—</span>
                    <span class="small fw-semibold text-muted" id="smoke-progress-pct">0 %</span>
                </div>
                <div class="progress" style="height:10px;">
                    <div id="smoke-progress-bar"
                         class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                         role="progressbar" style="width:0%;transition:width .5s ease;"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="smoke-results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — Smoke-Tests</h6>
        <div id="smoke-summary-badges" class="d-flex gap-2 flex-wrap"></div>
    </div>
    <div id="smoke-results-content"></div>
</div>

<div id="history-wrap-smoke" style="display:none;" class="mb-4">
    <div class="card border-0 shadow-sm">
        <div class="card-header py-2 d-flex align-items-center gap-2" style="background:#f8f9fa;">
            <i class="bi bi-clock-history text-secondary" style="font-size:.85rem;"></i>
            <span class="fw-semibold small">Verlauf — Smoke-Tests</span>
            <span class="badge bg-secondary ms-auto" id="history-badge-smoke" style="font-size:.7rem;"></span>
        </div>
        <div id="history-content-smoke"></div>
    </div>
</div>

<!-- ── Test 6: Login-Test ────────────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-person-lock me-2"></i>Login-Test — Mitglieder-Portal herzstiftung.de</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">playwright</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Testet das Mitglieder-Login auf <strong>herzstiftung.de</strong> via Playwright/Chromium
            — Seitenaufbau, fehlerhafte Anmeldung (HTTP 200) und erfolgreiche Anmeldung (HTTP 303 + Logout-Button).
        </p>
        <ul class="list-unstyled text-muted small mb-3 d-flex flex-wrap gap-3">
            <li><i class="bi bi-globe me-1"></i>Login-Seite lädt korrekt</li>
            <li><i class="bi bi-x-circle me-1"></i>Fehlerhafte Anmeldung → HTTP 200</li>
            <li><i class="bi bi-check-circle me-1"></i>Erfolgreiche Anmeldung → HTTP 303</li>
        </ul>
        <button id="btn-login-test" class="btn btn-primary" onclick="runLoginTest()">
            <i class="bi bi-play-fill me-1"></i>Login-Test starten
        </button>
        <div id="login-runner-area" style="display:none;" class="mt-4">
            <div class="mb-2">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-semibold text-muted" id="login-progress-label">—</span>
                    <span class="small fw-semibold text-muted" id="login-progress-pct">0 %</span>
                </div>
                <div class="progress" style="height:10px;">
                    <div id="login-progress-bar"
                         class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                         role="progressbar" style="width:0%;transition:width .5s ease;"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="login-results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — Login-Test</h6>
        <div id="login-summary-badges" class="d-flex gap-2 flex-wrap"></div>
    </div>
    <div id="login-results-content"></div>
</div>

<div id="history-wrap-login" style="display:none;" class="mb-4">
    <div class="card border-0 shadow-sm">
        <div class="card-header py-2 d-flex align-items-center gap-2" style="background:#f8f9fa;">
            <i class="bi bi-clock-history text-secondary" style="font-size:.85rem;"></i>
            <span class="fw-semibold small">Verlauf — Login-Test herzstiftung.de</span>
            <span class="badge bg-secondary ms-auto" id="history-badge-login" style="font-size:.7rem;"></span>
        </div>
        <div id="history-content-login"></div>
    </div>
</div>

<!-- ── Test 7: Admin-Backend Login ──────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-shield-check me-2"></i>Admin-Backend — Login-Test</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">playwright · lokal</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Testet das Login an <strong>diesem Admin-Backend</strong> via Playwright/Chromium
            — Redirect zur Login-Seite, erfolgreicher und fehlgeschlagener Login.
        </p>
        <ul class="list-unstyled text-muted small mb-3 d-flex flex-wrap gap-3">
            <li><i class="bi bi-arrow-right-circle me-1"></i>Redirect zur Login-Seite</li>
            <li><i class="bi bi-check-circle me-1"></i>Erfolgreicher Login → Logout-Link</li>
            <li><i class="bi bi-x-circle me-1"></i>Fehlgeschlagener Login → Fehlermeldung</li>
        </ul>
        <button id="btn-admin-test" class="btn btn-primary" onclick="runAdminTest()">
            <i class="bi bi-play-fill me-1"></i>Admin-Test starten
        </button>
        <div id="admin-runner-area" style="display:none;" class="mt-4">
            <div class="mb-2">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-semibold text-muted" id="admin-progress-label">—</span>
                    <span class="small fw-semibold text-muted" id="admin-progress-pct">0 %</span>
                </div>
                <div class="progress" style="height:10px;">
                    <div id="admin-progress-bar"
                         class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                         role="progressbar" style="width:0%;transition:width .5s ease;"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="admin-results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — Admin-Backend Login-Test</h6>
        <div id="admin-summary-badges" class="d-flex gap-2 flex-wrap"></div>
    </div>
    <div id="admin-results-content"></div>
</div>

<div id="history-wrap-admin" style="display:none;" class="mb-4">
    <div class="card border-0 shadow-sm">
        <div class="card-header py-2 d-flex align-items-center gap-2" style="background:#f8f9fa;">
            <i class="bi bi-clock-history text-secondary" style="font-size:.85rem;"></i>
            <span class="fw-semibold small">Verlauf — Admin-Backend Login-Test</span>
            <span class="badge bg-secondary ms-auto" id="history-badge-admin" style="font-size:.7rem;"></span>
        </div>
        <div id="history-content-admin"></div>
    </div>
</div>

<!-- ── Test 8: UID-Deduplizierung ────────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-fingerprint me-2"></i>UID-Deduplizierung — Playwright-Test</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">playwright · lokal</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            Testet <code>uid_resequence.php</code> via Playwright/Chromium
            — Statistik-Karten, Dry-Run-Vorschau, Auth- &amp; CSRF-Schutz
            und DB-Verifikation (alle UIDs eindeutig).
        </p>
        <ul class="list-unstyled text-muted small mb-3 d-flex flex-wrap gap-3">
            <li><i class="bi bi-bar-chart me-1"></i>Statistik-Karten sichtbar</li>
            <li><i class="bi bi-eye me-1"></i>Dry-Run-Vorschau korrekt</li>
            <li><i class="bi bi-lock me-1"></i>Auth- &amp; CSRF-Schutz</li>
            <li><i class="bi bi-check2-all me-1"></i>Alle UIDs eindeutig (DB-Check)</li>
        </ul>
        <button id="btn-dedup-test" class="btn btn-primary" onclick="runDedupTest()">
            <i class="bi bi-play-fill me-1"></i>UID-Dedup-Test starten
        </button>
        <div id="dedup-runner-area" style="display:none;" class="mt-4">
            <div class="mb-2">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-semibold text-muted" id="dedup-progress-label">—</span>
                    <span class="small fw-semibold text-muted" id="dedup-progress-pct">0 %</span>
                </div>
                <div class="progress" style="height:10px;">
                    <div id="dedup-progress-bar"
                         class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                         role="progressbar" style="width:0%;transition:width .5s ease;"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="dedup-results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — UID-Deduplizierung</h6>
        <div id="dedup-summary-badges" class="d-flex gap-2 flex-wrap"></div>
    </div>
    <div id="dedup-results-content"></div>
</div>

<div id="history-wrap-dedup" style="display:none;" class="mb-4">
    <div class="card border-0 shadow-sm">
        <div class="card-header py-2 d-flex align-items-center gap-2" style="background:#f8f9fa;">
            <i class="bi bi-clock-history text-secondary" style="font-size:.85rem;"></i>
            <span class="fw-semibold small">Verlauf — UID-Deduplizierung</span>
            <span class="badge bg-secondary ms-auto" id="history-badge-dedup" style="font-size:.7rem;"></span>
        </div>
        <div id="history-content-dedup"></div>
    </div>
</div>

<!-- ── Test 9: Sprechstunde (Deep-Test) ──────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-chat-heart me-2"></i>Sprechstunde — Deep-Test herzstiftung.de</span>
        <span class="badge bg-secondary font-monospace" style="font-size:11px;">playwright</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3">
            End-to-End-Test der <strong>Online-Sprechstunde</strong> via Playwright/Chromium:
            Overlays (Cookiebot/Eye-Able) schließen, Mitglied-Login prüfen (Login → Logout),
            Formular ausfüllen (Frage, Geburtsdatum, Größe, Gewicht) inkl. Pflicht-Einwilligungen,
            „Zur Zusammenfassung" und optional „Formular senden".
        </p>
        <ul class="list-unstyled text-muted small mb-3 d-flex flex-wrap gap-3">
            <li><i class="bi bi-window-x me-1"></i>Overlays geschlossen</li>
            <li><i class="bi bi-person-check me-1"></i>Login → „Logout" sichtbar</li>
            <li><i class="bi bi-pencil-square me-1"></i>Formular ausgefüllt</li>
            <li><i class="bi bi-card-checklist me-1"></i>Zusammenfassung erreicht</li>
        </ul>

        <div class="d-flex align-items-center gap-3 flex-wrap">
            <button id="btn-sprech-test" class="btn btn-primary" onclick="runSprechTest()">
                <i class="bi bi-play-fill me-1"></i>Sprechstunde-Test starten
            </button>
            <div class="form-check mb-0">
                <input type="checkbox" id="chk-sprech-submit" class="form-check-input">
                <label for="chk-sprech-submit" class="form-check-label small text-muted">
                    Formular wirklich absenden
                    <span class="text-danger">(erzeugt eine echte Anfrage!)</span>
                </label>
            </div>
        </div>

        <div id="sprech-runner-area" style="display:none;" class="mt-4">
            <div class="mb-2">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small fw-semibold text-muted" id="sprech-progress-label">—</span>
                    <span class="small fw-semibold text-muted" id="sprech-progress-pct">0 %</span>
                </div>
                <div class="progress" style="height:10px;">
                    <div id="sprech-progress-bar"
                         class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                         role="progressbar" style="width:0%;transition:width .5s ease;"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="sprech-results-area" style="display:none;" class="mb-4">
    <div class="d-flex align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Ergebnisse — Sprechstunde-Test</h6>
        <div id="sprech-summary-badges" class="d-flex gap-2 flex-wrap"></div>
    </div>
    <div id="sprech-results-content"></div>
</div>

<div id="history-wrap-sprech" style="display:none;" class="mb-4">
    <div class="card border-0 shadow-sm">
        <div class="card-header py-2 d-flex align-items-center gap-2" style="background:#f8f9fa;">
            <i class="bi bi-clock-history text-secondary" style="font-size:.85rem;"></i>
            <span class="fw-semibold small">Verlauf — Sprechstunde-Test</span>
            <span class="badge bg-secondary ms-auto" id="history-badge-sprech" style="font-size:.7rem;"></span>
        </div>
        <div id="history-content-sprech"></div>
    </div>
</div>

</div><!-- /tab-playwright -->
</div><!-- /tab-content -->

<?php layoutEnd(<<<'JS'

// ─── Gemeinsame Hilfsfunktionen ──────────────────────────────────────────────
function escH(v) {
    if (v == null) return '–';
    return String(v)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
        .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}
function now() {
    return new Date().toLocaleTimeString('de-DE', {hour12: false});
}

// ════════════════════════════════════════════════════════════════════════════
// TEST 1 — Sync-Result
// ════════════════════════════════════════════════════════════════════════════
const SYNC_FIELDS  = ['id', 'email', 'firstname', 'lastname', 'street', 'city', 'zipcode'];
const FIELD_LABELS = { id:'ID', email:'E-Mail', firstname:'Vorname', lastname:'Nachname', street:'Straße', city:'Stadt', zipcode:'PLZ' };
const TOTAL_STEPS  = 6; // 1 × fetch + 5 × compare
let syncRunning = false;

function logStep(msg, type = 'info') {
    const colors = { success:'#198754', error:'#dc3545', warn:'#ca8a04', info:'#2563eb' };
    const icons  = { success:'✓', error:'✕', warn:'⚠', info:'→' };
    const el = document.createElement('div');
    el.style.color = colors[type] || colors.info;
    el.innerHTML =
        `<span style="color:#9ca3af;margin-right:8px;user-select:none;">[${now()}]</span>` +
        `<span style="display:inline-block;width:14px;margin-right:6px;">${icons[type] ?? '·'}</span>` +
        escH(msg);
    const log = document.getElementById('step-log');
    log.appendChild(el);
    log.scrollTop = log.scrollHeight;
}

function setProgress(step, label, colorClass = 'bg-primary') {
    const pct = Math.round((step / TOTAL_STEPS) * 100);
    const bar = document.getElementById('progress-bar');
    bar.style.width = pct + '%';
    bar.setAttribute('aria-valuenow', pct);
    bar.className = `progress-bar progress-bar-striped progress-bar-animated ${colorClass}`;
    if (pct >= 100) bar.classList.remove('progress-bar-striped', 'progress-bar-animated');
    document.getElementById('progress-label').textContent = label;
    document.getElementById('progress-pct').textContent   = pct + ' %';
}

async function runSyncResult() {
    if (syncRunning) return;
    syncRunning = true;
    const btn = document.getElementById('btn-sync-result');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('step-log').innerHTML          = '';
    document.getElementById('results-area').style.display  = 'none';
    document.getElementById('results-content').innerHTML   = '';
    document.getElementById('summary-badges').innerHTML    = '';
    document.getElementById('runner-area').style.display   = 'block';

    setProgress(0, 'Starte Test…');
    logStep('Test gestartet');

    setProgress(0, 'Lade Stichproben aus tempuser…');
    logStep('Lade 5 zufällige Datensätze aus tempuser…');

    let sample;
    try {
        const r = await fetch('tests.php?json=fetch_sample');
        const d = await r.json();
        if (!d.ok) throw new Error(d.error ?? 'Unbekannter Fehler');
        sample = d.records;
        logStep(`5 Datensätze geladen — IDs: ${sample.map(x => x.id).join(', ')}`, 'success');
        setProgress(1, 'Stichproben geladen');
    } catch (err) {
        logStep('Fehler beim Laden: ' + err.message, 'error');
        return finishSyncTest(btn);
    }

    const results = [];
    for (let i = 0; i < sample.length; i++) {
        const rec  = sample[i];
        const step = i + 1;
        setProgress(step, `Vergleiche ${step}/${sample.length} (ID: ${rec.id})…`);
        logStep(`Vergleiche Datensatz ${step}/5 — ID: ${rec.id}…`);

        let userRec = null;
        try {
            const r = await fetch(`tests.php?json=compare&id=${encodeURIComponent(rec.id)}`);
            const d = await r.json();
            if (!d.ok) throw new Error(d.error ?? 'Unbekannter Fehler');
            userRec = d.user;
        } catch (err) {
            logStep(`Fehler bei ID ${rec.id}: ${err.message}`, 'error');
        }

        const diffs = [];
        if (userRec) {
            for (const f of SYNC_FIELDS) {
                if (String(rec[f] ?? '').trim() !== String(userRec[f] ?? '').trim())
                    diffs.push({ field: f, tempuser: rec[f] ?? null, user: userRec[f] ?? null });
            }
        }
        results.push({ id: rec.id, tempuser: rec, user: userRec, diffs });

        if      (!userRec)          logStep(`ID ${rec.id}: Kein Eintrag in user gefunden`, 'warn');
        else if (!diffs.length)     logStep(`ID ${rec.id}: Alle ${SYNC_FIELDS.length} Felder stimmen überein`, 'success');
        else                        logStep(`ID ${rec.id}: ${diffs.length} Abweichung(en) — ${diffs.map(d => d.field).join(', ')}`, 'warn');

        await new Promise(r => setTimeout(r, 120));
    }

    const perfect = results.filter(r =>  r.user && !r.diffs.length).length;
    const diffed  = results.filter(r =>  r.user &&  r.diffs.length).length;
    const missing = results.filter(r => !r.user).length;
    const allOk   = perfect === results.length;

    setProgress(TOTAL_STEPS, 'Test abgeschlossen', allOk ? 'bg-success' : diffed ? 'bg-warning' : 'bg-danger');
    logStep(`Abgeschlossen — ${perfect}/5 ohne Abweichungen${diffed ? `, ${diffed} mit Abweichungen` : ''}${missing ? `, ${missing} nicht gefunden` : ''}`, allOk ? 'success' : 'warn');

    renderSyncResults(results, { perfect, diffed, missing });
    finishSyncTest(btn);
}

function finishSyncTest(btn) {
    syncRunning = false;
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut starten';
}

function renderSyncResults(results, { perfect, diffed, missing }) {
    const sb = document.getElementById('summary-badges');
    sb.innerHTML =
        (perfect > 0 ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>${perfect} Übereinstimmend</span>` : '') +
        (diffed  > 0 ? `<span class="badge bg-danger  px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${diffed} mit Abweichungen</span>` : '') +
        (missing > 0 ? `<span class="badge bg-warning text-dark px-3 py-2"><i class="bi bi-question-circle-fill me-1"></i>${missing} nicht gefunden</span>` : '');

    let html = '';
    for (const r of results) {
        const notFound = !r.user;
        const allMatch = !notFound && !r.diffs.length;
        const headerBg  = notFound ? '#fff8e1' : allMatch ? '#f0fdf4' : '#fff1f2';
        const headerBrd = notFound ? '#fde68a' : allMatch ? '#bbf7d0' : '#fecdd3';
        const badgeCls  = notFound ? 'bg-warning text-dark' : allMatch ? 'bg-success' : 'bg-danger';
        const badgeTxt  = notFound ? 'Nicht gefunden'       : allMatch ? 'Übereinstimmung' : `${r.diffs.length} Abweichung(en)`;
        const diffSet   = new Set((r.diffs || []).map(d => d.field));

        html += `<div class="rounded border mb-3 overflow-hidden">
            <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom"
                 style="background:${headerBg};border-color:${headerBrd}!important;">
                <span class="fw-semibold font-monospace small">Datensatz ID&nbsp;${escH(String(r.id))}</span>
                <span class="badge ${badgeCls}">${badgeTxt}</span>
            </div>`;
        if (notFound) {
            html += `<div class="px-3 py-3 text-muted small"><i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>Kein Eintrag in <code>user</code> mit <code>id = ${escH(String(r.id))}</code> gefunden.</div>`;
        } else {
            html += `<div class="table-responsive"><table class="table table-sm mb-0 align-middle" style="font-size:12.5px;">
                <thead class="table-light"><tr><th style="width:100px">Feld</th><th>tempuser</th><th>user</th><th style="width:46px;text-align:center;">✓/✕</th></tr></thead><tbody>`;
            for (const f of SYNC_FIELDS) {
                const isDiff = diffSet.has(f);
                html += `<tr class="${isDiff ? 'table-danger' : 'table-success'}">
                    <td class="fw-semibold text-muted">${escH(FIELD_LABELS[f] ?? f)}</td>
                    <td class="${isDiff ? 'fw-semibold' : ''}">${escH(r.tempuser[f] ?? null)}</td>
                    <td class="${isDiff ? 'fw-semibold' : ''}">${escH(r.user[f]     ?? null)}</td>
                    <td style="text-align:center;">${isDiff ? '<i class="bi bi-x-circle-fill text-danger"></i>' : '<i class="bi bi-check-circle-fill text-success"></i>'}</td>
                </tr>`;
            }
            html += `</tbody></table></div>`;
        }
        html += '</div>';
    }
    document.getElementById('results-content').innerHTML = html;
    document.getElementById('results-area').style.display = 'block';
    document.getElementById('results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

// ════════════════════════════════════════════════════════════════════════════
// TEST 2 — Mailserver (test_smtp.php)
// ════════════════════════════════════════════════════════════════════════════
let smtpRunning = false;

function smtpLog(msg, type = 'info') {
    const colors = { ok:'#198754', fail:'#dc3545', warn:'#ca8a04', skip:'#9ca3af',
                     section:'#1e40af', detail:'#6b7280', info:'#2563eb', error:'#dc3545' };
    const icons  = { ok:'✓', fail:'✕', warn:'⚠', skip:'·', detail:'·', info:'→', error:'✕' };
    const el     = document.createElement('div');
    const isSec  = type === 'section';
    el.style.cssText = `color:${colors[type] ?? colors.info};${isSec ? 'margin-top:6px;font-weight:700;' : ''}`;
    el.innerHTML = isSec
        ? `<span style="color:#9ca3af;margin-right:8px;user-select:none;">[${now()}]</span>${escH(msg)}`
        : `<span style="color:#9ca3af;margin-right:8px;user-select:none;">[${now()}]</span>` +
          `<span style="display:inline-block;width:14px;margin-right:6px;">${icons[type] ?? '·'}</span>${escH(msg)}`;
    const log = document.getElementById('smtp-step-log');
    log.appendChild(el);
    log.scrollTop = log.scrollHeight;
}

function setSmtpProgress(pct, label, colorClass = 'bg-primary') {
    const bar = document.getElementById('smtp-progress-bar');
    if (pct < 0) {
        // Indeterminate während PHP läuft
        bar.style.width = '100%';
        bar.className   = 'progress-bar progress-bar-striped progress-bar-animated bg-primary';
        document.getElementById('smtp-progress-pct').textContent = '…';
    } else {
        bar.style.width = pct + '%';
        bar.className   = `progress-bar ${colorClass}${pct < 100 ? ' progress-bar-striped progress-bar-animated' : ''}`;
        document.getElementById('smtp-progress-pct').textContent = pct + ' %';
    }
    document.getElementById('smtp-progress-label').textContent = label;
}

async function runSmtpTest() {
    if (smtpRunning) return;
    smtpRunning = true;
    const btn      = document.getElementById('btn-smtp-test');
    const skipSend = document.getElementById('chk-skip-send').checked;

    btn.disabled  = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('smtp-step-log').innerHTML            = '';
    document.getElementById('smtp-results-area').style.display    = 'none';
    document.getElementById('smtp-results-content').innerHTML     = '';
    document.getElementById('smtp-summary-badges').innerHTML      = '';
    document.getElementById('smtp-runner-area').style.display     = 'block';

    setSmtpProgress(-1, 'test_smtp.php wird ausgeführt…');
    smtpLog('SMTP-Test gestartet' + (skipSend ? ' (Mail-Versand übersprungen)' : ' (inkl. echtem Versand)'));

    let data;
    try {
        const url  = 'tests.php?json=smtp_test' + (skipSend ? '&skip_send=1' : '');
        const resp = await fetch(url);
        data = await resp.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');
    } catch (err) {
        smtpLog('Fehler beim Ausführen: ' + err.message, 'error');
        setSmtpProgress(100, 'Fehler', 'bg-danger');
        return finishSmtpTest(btn);
    }

    // Diagnose-Info loggen
    if (data.php_bin) smtpLog('PHP: ' + data.php_bin, 'info');
    if (typeof data.exit_code === 'number') smtpLog('Exit-Code: ' + data.exit_code, data.exit_code === 0 ? 'ok' : 'warn');

    if (!data.raw || data.raw.trim() === '') {
        smtpLog('Kein Output vom Subprocess — PHP_BINARY nicht ausführbar?', 'error');
        setSmtpProgress(100, 'Kein Output', 'bg-danger');
        renderSmtpResults(data);
        return finishSmtpTest(btn);
    }

    if (data.sections.length === 0 && data.raw) {
        smtpLog('Output vorhanden, aber kein strukturiertes Ergebnis erkannt — Rohdaten werden angezeigt', 'warn');
    }

    // Sektionen animiert durchlaufen
    const total = data.sections.length;
    for (let si = 0; si < total; si++) {
        const sec = data.sections[si];
        const pct = Math.round(((si + 1) / total) * 100);
        setSmtpProgress(Math.round((si / total) * 100), sec.title);
        smtpLog('── ' + sec.title, 'section');

        for (const step of sec.steps) {
            smtpLog(step.text, step.type);
            if (step.detail) smtpLog('  → ' + step.detail, 'detail');
            await new Promise(r => setTimeout(r, 75));
        }
        setSmtpProgress(pct, sec.title);
        await new Promise(r => setTimeout(r, 130));
    }

    const allOk = data.failed === 0;
    setSmtpProgress(100, `Abgeschlossen — ${data.passed} bestanden, ${data.failed} fehlgeschlagen`,
        allOk ? 'bg-success' : 'bg-danger');
    smtpLog(`${data.passed} Tests bestanden${data.failed ? `, ${data.failed} fehlgeschlagen` : ''}`,
        allOk ? 'success' : 'error');

    renderSmtpResults(data);
    finishSmtpTest(btn);
}

function finishSmtpTest(btn) {
    smtpRunning   = false;
    btn.disabled  = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut starten';
}

function renderSmtpResults(data) {
    const sb = document.getElementById('smtp-summary-badges');
    sb.innerHTML =
        (data.passed > 0 ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>${data.passed} bestanden</span>` : '') +
        (data.failed > 0 ? `<span class="badge bg-danger  px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${data.failed} fehlgeschlagen</span>` : '') +
        (data.exit_code > 0 ? `<span class="badge bg-warning text-dark px-3 py-2"><i class="bi bi-exclamation-triangle me-1"></i>Exit ${data.exit_code}</span>` : '');

    let html = '';

    // Sektionskarten
    for (const sec of data.sections) {
        const failCnt = sec.steps.filter(s => s.type === 'fail').length;
        const warnCnt = sec.steps.filter(s => s.type === 'warn').length;
        const okCnt   = sec.steps.filter(s => s.type === 'ok').length;
        const headerBg  = failCnt ? '#fff1f2' : warnCnt ? '#fffbeb' : '#f0fdf4';
        const headerBrd = failCnt ? '#fecdd3' : warnCnt ? '#fde68a' : '#bbf7d0';
        const badgeCls  = failCnt ? 'bg-danger' : warnCnt ? 'bg-warning text-dark' : 'bg-success';
        const badgeTxt  = failCnt ? `${failCnt} Fehler` : warnCnt ? `${warnCnt} Warnungen` : `${okCnt} ✓`;

        html += `<div class="border rounded mb-3 overflow-hidden">
            <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom"
                 style="background:${headerBg};border-color:${headerBrd}!important;">
                <span class="fw-semibold small">${escH(sec.title)}</span>
                <span class="badge ${badgeCls}">${badgeTxt}</span>
            </div>
            <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle" style="font-size:12.5px;"><tbody>`;

        for (const step of sec.steps) {
            const rowCls = step.type === 'ok'   ? 'table-success'
                         : step.type === 'fail' ? 'table-danger'
                         : step.type === 'warn' ? 'table-warning'
                         : '';
            const icon   = step.type === 'ok'   ? '<i class="bi bi-check-circle-fill text-success"></i>'
                         : step.type === 'fail' ? '<i class="bi bi-x-circle-fill text-danger"></i>'
                         : step.type === 'warn' ? '<i class="bi bi-exclamation-triangle-fill text-warning"></i>'
                         : step.type === 'skip' ? '<i class="bi bi-skip-forward-fill text-muted"></i>'
                         : '<i class="bi bi-dot text-muted"></i>';
            html += `<tr class="${rowCls}">
                <td style="width:26px;text-align:center;">${icon}</td>
                <td>${escH(step.text)}${step.detail
                    ? `<div class="text-muted mt-1 font-monospace" style="font-size:11px;">→ ${escH(step.detail)}</div>`
                    : ''}</td>
            </tr>`;
        }
        html += `</tbody></table></div></div>`;
    }

    // Rohdaten — immer als aufklappbarer Block; prominent wenn keine Sektionen erkannt
    if (data.raw) {
        const noSecs  = data.sections.length === 0;
        const rawId   = 'smtp-raw-' + Date.now();
        html += `<div class="border rounded mb-3 overflow-hidden${noSecs ? ' border-warning' : ''}">
            <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom"
                 style="background:${noSecs ? '#fffbeb' : '#f8f9fa'};">
                <span class="fw-semibold small text-muted">
                    <i class="bi bi-terminal me-1"></i>Rohdaten (test_smtp.php)
                    ${data.php_bin ? `<span class="font-monospace ms-2" style="font-size:10px;">${escH(data.php_bin)}</span>` : ''}
                </span>
                <button class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:11px;"
                        onclick="document.getElementById('${rawId}').classList.toggle('d-none')">
                    ${noSecs ? 'Anzeigen' : '<i class="bi bi-chevron-down"></i>'}
                </button>
            </div>
            <div id="${rawId}" class="${noSecs ? '' : 'd-none'}">
                <pre style="margin:0;padding:.75rem;font-size:11px;line-height:1.7;
                            max-height:320px;overflow-y:auto;background:#1e1e1e;color:#d4d4d4;
                            border-radius:0 0 4px 4px;white-space:pre-wrap;">${escH(data.raw)}</pre>
            </div>
        </div>`;
    }

    document.getElementById('smtp-results-content').innerHTML = html;
    document.getElementById('smtp-results-area').style.display = 'block';
    document.getElementById('smtp-results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}


// ════════════════════════════════════════════════════════════════════════════
// TEST 3 — Tokens & Passwort
// ════════════════════════════════════════════════════════════════════════════
let tokenCheckRunning = false;

function tokenLog(msg, type = 'info') {
    const colors = { success:'#198754', error:'#dc3545', warn:'#ca8a04', info:'#2563eb' };
    const icons  = { success:'✓', error:'✕', warn:'⚠', info:'→' };
    const el = document.createElement('div');
    el.style.color = colors[type] || colors.info;
    el.innerHTML =
        `<span style="color:#9ca3af;margin-right:8px;user-select:none;">[${now()}]</span>` +
        `<span style="display:inline-block;width:14px;margin-right:6px;">${icons[type] ?? '·'}</span>` +
        escH(msg);
    const log = document.getElementById('token-log');
    log.appendChild(el);
    log.scrollTop = log.scrollHeight;
}

async function runTokenCheck() {
    if (tokenCheckRunning) return;
    tokenCheckRunning = true;
    const btn = document.getElementById('btn-token-check');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('token-log').innerHTML              = '';
    document.getElementById('token-results-area').style.display = 'none';
    document.getElementById('token-results-content').innerHTML  = '';
    document.getElementById('token-summary-badges').innerHTML   = '';
    document.getElementById('token-runner-area').style.display  = 'block';

    tokenLog('Token- und Passwort-Prüfung gestartet…');

    let data;
    try {
        const r = await fetch('tests.php?json=token_check');
        data = await r.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');
    } catch (err) {
        tokenLog('Fehler: ' + err.message, 'error');
        return finishTokenCheck(btn);
    }

    const s = data.stats;
    tokenLog(`${s.total} Datensätze geprüft`, 'info');
    tokenLog(`${s.all_ok} vollständig korrekt`, +s.all_ok === +s.total ? 'success' : 'info');
    if (+s.pw_missing)  tokenLog(`${s.pw_missing} ohne Passwort (NULL / leer)`, 'warn');
    if (+s.pw_default)  tokenLog(`${s.pw_default} mit konfiguriertem Initialpasswort`, 'info');
    if (+s.pw_custom)   tokenLog(`${s.pw_custom} mit individuellem Passwort`, 'success');
    if (+s.token_bad)   tokenLog(`${s.token_bad} mit falschem access_token`, 'warn');
    if (+s.otp_bad)     tokenLog(`${s.otp_bad} mit falschem onetimetoken`, 'warn');

    const issueCount = data.issues.length;
    if (issueCount === 0) {
        tokenLog('Alle Datensätze bestehen die Prüfung ✓', 'success');
    } else {
        tokenLog(`${issueCount} Datensatz/Datensätze mit Problemen gefunden`, 'warn');
    }

    renderTokenResults(data);
    finishTokenCheck(btn);
}

function finishTokenCheck(btn) {
    tokenCheckRunning = false;
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut prüfen';
}

function renderTokenResults(data) {
    const s    = data.stats;
    const sb   = document.getElementById('token-summary-badges');
    const issues = data.issues;

    sb.innerHTML =
        `<span class="badge bg-secondary px-3 py-2"><i class="bi bi-database me-1"></i>${s.total} gesamt</span>` +
        (+s.all_ok > 0 ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>${s.all_ok} korrekt</span>` : '') +
        (issues.length > 0 ? `<span class="badge bg-danger px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${issues.length} Probleme</span>` : '');

    let html = '';

    // ── Statistik-Übersicht ──────────────────────────────────────────────────
    html += `<div class="border rounded mb-3 overflow-hidden">
        <div class="px-3 py-2 border-bottom fw-semibold small" style="background:#f8f9fa;">
            <i class="bi bi-bar-chart-fill me-2 text-primary"></i>Übersicht
        </div>
        <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle" style="font-size:12.5px;">
        <tbody>
            <tr>
                <td style="width:220px;" class="text-muted">Passwort gesetzt (gesamt)</td>
                <td class="fw-semibold">${+s.total - +s.pw_missing} / ${s.total}</td>
                <td style="width:26px;">${+s.pw_missing === 0 ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-exclamation-triangle-fill text-warning"></i>'}</td>
            </tr>
            <tr>
                <td class="text-muted">— davon konfigurierter Initialwert</td>
                <td>${s.pw_default}</td>
                <td></td>
            </tr>
            <tr>
                <td class="text-muted">— davon individuell</td>
                <td>${s.pw_custom}</td>
                <td></td>
            </tr>
            <tr>
                <td class="text-muted"><code>access_token</code> = Initialwert</td>
                <td class="fw-semibold">${+s.total - +s.token_bad} / ${s.total}</td>
                <td>${+s.token_bad === 0 ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-exclamation-triangle-fill text-warning"></i>'}</td>
            </tr>
            <tr>
                <td class="text-muted"><code>onetimetoken</code> = Initialwert</td>
                <td class="fw-semibold">${+s.total - +s.otp_bad} / ${s.total}</td>
                <td>${+s.otp_bad === 0 ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-exclamation-triangle-fill text-warning"></i>'}</td>
            </tr>
        </tbody></table></div>
    </div>`;

    // ── Problematische Datensätze ────────────────────────────────────────────
    if (issues.length > 0) {
        html += `<div class="border border-danger rounded overflow-hidden">
            <div class="px-3 py-2 border-bottom fw-semibold small d-flex justify-content-between"
                 style="background:#fff1f2;border-color:#fecdd3!important;">
                <span><i class="bi bi-exclamation-triangle-fill text-danger me-2"></i>Datensätze mit Problemen</span>
                <span class="badge bg-danger">${issues.length}${issues.length === 200 ? ' (max.)' : ''}</span>
            </div>
            <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle" style="font-size:12px;">
            <thead class="table-light">
                <tr>
                    <th style="width:60px;">UID</th>
                    <th style="width:80px;">ID</th>
                    <th>Name</th>
                    <th>E-Mail</th>
                    <th style="width:100px;text-align:center;">Passwort</th>
                    <th style="width:110px;text-align:center;">access_token</th>
                    <th style="width:110px;text-align:center;">onetimetoken</th>
                </tr>
            </thead><tbody>`;

        for (const row of issues) {
            const pwIcon = +row.pw_missing
                ? '<i class="bi bi-x-circle-fill text-danger" title="fehlt"></i>'
                : +row.pw_default
                    ? '<i class="bi bi-check-circle text-secondary" title="Default"></i> <span class="text-muted" style="font-size:10px;">default</span>'
                    : '<i class="bi bi-check-circle-fill text-success" title="individuell"></i>';
            const tokIcon = +row.token_bad
                ? '<i class="bi bi-x-circle-fill text-danger" title="ungültig"></i> <span class="text-danger" style="font-size:10px;">ungültig</span>'
                : '<i class="bi bi-check-circle-fill text-success"></i>';
            const otpIcon = +row.otp_bad
                ? '<i class="bi bi-x-circle-fill text-danger" title="ungültig"></i> <span class="text-danger" style="font-size:10px;">ungültig</span>'
                : '<i class="bi bi-check-circle-fill text-success"></i>';

            const rowCls = (+row.pw_missing || +row.token_bad || +row.otp_bad) ? '' : '';
            html += `<tr>
                <td class="font-monospace text-muted">${escH(row.uid)}</td>
                <td class="font-monospace">${escH(row.id)}</td>
                <td>${escH(row.name.trim() || '–')}</td>
                <td class="text-truncate" style="max-width:180px;">${escH(row.email)}</td>
                <td style="text-align:center;">${pwIcon}</td>
                <td style="text-align:center;">${tokIcon}</td>
                <td style="text-align:center;">${otpIcon}</td>
            </tr>`;
        }

        html += `</tbody></table></div></div>`;
    } else {
        html += `<div class="alert alert-success d-flex align-items-center gap-2 py-2">
            <i class="bi bi-check-circle-fill"></i>
            <span>Alle Datensätze haben ein gesetztes Passwort sowie korrekte Tokens.</span>
        </div>`;
    }

    document.getElementById('token-results-content').innerHTML = html;
    document.getElementById('token-results-area').style.display = 'block';
    document.getElementById('token-results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}


// ════════════════════════════════════════════════════════════════════════════
// TEST 4 — Doubletten
// ════════════════════════════════════════════════════════════════════════════
let dupCheckRunning = false;

function dupLog(msg, type = 'info') {
    const colors = { success:'#198754', error:'#dc3545', warn:'#ca8a04', info:'#2563eb' };
    const icons  = { success:'✓', error:'✕', warn:'⚠', info:'→' };
    const el = document.createElement('div');
    el.style.color = colors[type] || colors.info;
    el.innerHTML =
        `<span style="color:#9ca3af;margin-right:8px;user-select:none;">[${now()}]</span>` +
        `<span style="display:inline-block;width:14px;margin-right:6px;">${icons[type] ?? '·'}</span>` +
        escH(msg);
    const log = document.getElementById('dup-log');
    log.appendChild(el);
    log.scrollTop = log.scrollHeight;
}

async function runDupCheck() {
    if (dupCheckRunning) return;
    dupCheckRunning = true;
    const btn = document.getElementById('btn-dup-check');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('dup-log').innerHTML              = '';
    document.getElementById('dup-results-area').style.display = 'none';
    document.getElementById('dup-results-content').innerHTML  = '';
    document.getElementById('dup-summary-badges').innerHTML   = '';
    document.getElementById('dup-runner-area').style.display  = 'block';

    dupLog('Doubletten-Prüfung gestartet…');

    let data;
    try {
        const r = await fetch('tests.php?json=duplicate_check');
        data = await r.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');
    } catch (err) {
        dupLog('Fehler: ' + err.message, 'error');
        return finishDupCheck(btn);
    }

    dupLog(`${data.total_user} Datensätze geprüft`, 'info');

    const emailGroups = data.by_email.group_count;
    const idGroups    = data.by_id.group_count;

    if (emailGroups === 0) {
        dupLog('E-Mail: keine Doubletten gefunden', 'success');
    } else {
        dupLog(`E-Mail: ${emailGroups} Gruppe(n) mit insgesamt ${data.by_email.record_count} betroffenen Datensätzen`, 'warn');
    }
    if (idGroups === 0) {
        dupLog('Mitgliedsnummer: keine Doubletten gefunden', 'success');
    } else {
        dupLog(`Mitgliedsnummer: ${idGroups} Gruppe(n) mit insgesamt ${data.by_id.record_count} betroffenen Datensätzen`, 'warn');
    }

    renderDupResults(data);
    finishDupCheck(btn);
}

function finishDupCheck(btn) {
    dupCheckRunning = false;
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut prüfen';
}

// Felder für den Nebeneinander-Vergleich
const DUP_FIELDS = [
    { key: 'uid',            label: 'UID'              },
    { key: 'id',             label: 'Mitgliedsnummer'  },
    { key: 'salutation',     label: 'Anrede'           },
    { key: 'title',          label: 'Titel'            },
    { key: 'firstname',      label: 'Vorname'          },
    { key: 'lastname',       label: 'Nachname'         },
    { key: 'name',           label: 'Name'             },
    { key: 'email',          label: 'E-Mail'           },
    { key: 'street',         label: 'Straße'           },
    { key: 'streetno',       label: 'Hausnr.'          },
    { key: 'zipcode',        label: 'PLZ'              },
    { key: 'city',           label: 'Stadt'            },
    { key: 'country',        label: 'Land'             },
    { key: 'status',         label: 'Status'           },
    { key: 'role',           label: 'Rolle'            },
    { key: 'newsletter',     label: 'Newsletter'       },
    { key: 'source',         label: 'Quelle'           },
    { key: 'protected_user', label: 'Geschützt'        },
    { key: 'timestamp',      label: 'Erstellt'         },
];

function renderDupSection(label, icon, fieldLabel, categoryData) {
    const groups = categoryData.groups;
    const clean  = groups.length === 0;
    const hdrBg  = clean ? '#f0fdf4' : '#fff1f2';
    const hdrBrd = clean ? '#bbf7d0' : '#fecdd3';
    const badge  = clean
        ? '<span class="badge bg-success">Keine Doubletten</span>'
        : `<span class="badge bg-danger">${groups.length} Gruppe(n) · ${categoryData.record_count} Datensätze</span>`;

    let html = `<div class="border rounded mb-3 overflow-hidden">
        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom fw-semibold small"
             style="background:${hdrBg};border-color:${hdrBrd}!important;">
            <span><i class="bi ${icon} me-2"></i>${label}</span>
            ${badge}
        </div>`;

    if (clean) {
        html += `<div class="px-3 py-3 text-muted small">
            <i class="bi bi-check-circle-fill text-success me-2"></i>
            Alle <code>${fieldLabel}</code>-Werte sind eindeutig.
        </div>`;
    } else {
        for (const g of groups) {
            const recs = g.records;
            // Spaltenbreite: gleichmäßig aufgeteilt
            const colW = Math.floor(90 / recs.length);

            // Kopfzeile der Gruppe
            html += `<div class="border-bottom" style="border-color:#fecdd3!important;">
                <div class="px-3 py-2 d-flex align-items-center gap-2"
                     style="background:#fff8f8;font-size:12.5px;">
                    <i class="bi bi-exclamation-diamond-fill text-danger"></i>
                    <span class="fw-semibold font-monospace">${escH(g.value)}</span>
                    <span class="badge bg-danger bg-opacity-75">${g.count}×</span>
                </div>
                <div class="table-responsive">
                <table class="table table-sm mb-0" style="font-size:11.5px;table-layout:fixed;">
                <colgroup>
                    <col style="width:120px;">
                    ${recs.map(() => `<col style="width:${colW}%;">`).join('')}
                </colgroup>
                <thead>
                    <tr style="background:#f8f9fa;">
                        <th class="text-muted fw-normal ps-3" style="font-size:11px;">Feld</th>
                        ${recs.map((r, i) => `<th class="fw-semibold" style="font-size:11px;">
                            <span class="text-muted">UID</span>&nbsp;${escH(r.uid)}
                            ${r.protected_user ? '<i class="bi bi-shield-fill text-warning ms-1" title="Geschützt"></i>' : ''}
                        </th>`).join('')}
                    </tr>
                </thead>
                <tbody>`;

            for (const f of DUP_FIELDS) {
                const vals = recs.map(r => String(r[f.key] ?? ''));
                const allSame = vals.every(v => v === vals[0]);
                const rowBg   = allSame ? '' : 'background:#fefce8;';
                html += `<tr style="${rowBg}">
                    <td class="text-muted ps-3 text-nowrap" style="font-size:11px;">${escH(f.label)}</td>
                    ${recs.map(r => {
                        const v = r[f.key] ?? '–';
                        return `<td class="${allSame ? 'text-muted' : 'fw-semibold'}" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="${escH(String(v))}">${escH(String(v))}</td>`;
                    }).join('')}
                </tr>`;
            }

            // Aktions-Zeile mit Lösch- und Bearbeiten-Buttons
            html += `<tr style="background:#f8f9fa;border-top:2px solid #e2e8f0;">
                <td class="ps-3 text-muted" style="font-size:11px;">Aktion</td>
                ${recs.map(r => {
                    const isProtected = !!+r.protected_user;
                    const delBtn = isProtected
                        ? `<button class="btn btn-sm btn-outline-secondary py-0 px-2 me-1" disabled title="Geschützt">
                               <i class="bi bi-trash"></i>
                           </button>`
                        : `<button class="btn btn-sm btn-danger py-0 px-2 me-1"
                                   onclick="deleteDupUser(${+r.uid}, this)"
                                   title="Datensatz UID ${+r.uid} löschen">
                               <i class="bi bi-trash"></i>
                           </button>`;
                    return `<td class="py-2">
                        ${delBtn}
                        <a href="index.php?action=view&uid=${+r.uid}" target="_blank"
                           class="btn btn-sm btn-outline-secondary py-0 px-2" title="Ansehen">
                            <i class="bi bi-box-arrow-up-right"></i>
                        </a>
                    </td>`;
                }).join('')}
            </tr>`;

            html += `</tbody></table></div></div>`;
        }
        if (categoryData.group_count === 50) {
            html += `<div class="px-3 py-2 text-muted small border-top">
                <i class="bi bi-info-circle me-1"></i>Anzeige auf 50 Gruppen begrenzt.
            </div>`;
        }
    }

    return html + '</div>';
}

async function deleteDupUser(uid, btn) {
    if (!confirm(`Datensatz UID ${uid} wirklich löschen?\nDieser Vorgang kann nicht rückgängig gemacht werden.`)) return;

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

    try {
        const fd = new FormData();
        fd.append('csrf_token', CSRF_TOKEN);
        fd.append('uid', uid);
        const r    = await fetch('tests.php?json=delete_user', { method: 'POST', body: fd });
        const data = await r.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');

        // Zeile (td-Elternkette) ausblenden und ggf. Gruppe entfernen
        const td  = btn.closest('td');
        const tr  = td?.closest('tr');
        const col = td ? Array.from(tr.querySelectorAll('td')).indexOf(td) : -1;

        if (col > 0) {
            const table = tr.closest('table');
            // Spalte in allen Zeilen entfernen
            table.querySelectorAll('tr').forEach(row => {
                const cells = row.querySelectorAll('th, td');
                if (cells[col]) cells[col].remove();
            });
            // colgroup-Spalte entfernen
            const cols = table.querySelectorAll('colgroup col');
            if (cols[col]) cols[col].remove();
        }

        dupLog(`UID ${uid} gelöscht.`, 'success');
    } catch (err) {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-trash"></i>';
        dupLog(`Fehler beim Löschen: ${err.message}`, 'error');
        alert('Fehler: ' + err.message);
    }
}

function renderDupResults(data) {
    const totalIssues = data.by_email.group_count + data.by_id.group_count;
    const sb = document.getElementById('dup-summary-badges');
    sb.innerHTML =
        `<span class="badge bg-secondary px-3 py-2"><i class="bi bi-database me-1"></i>${data.total_user} Datensätze</span>` +
        (totalIssues === 0
            ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>Keine Doubletten</span>`
            : `<span class="badge bg-danger px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${totalIssues} Doubletten-Gruppe(n)</span>`
        );

    const html =
        renderDupSection('E-Mail-Doubletten',          'bi-envelope',    'email', data.by_email) +
        renderDupSection('Mitgliedsnummer-Doubletten', 'bi-person-badge', 'id',   data.by_id);

    document.getElementById('dup-results-content').innerHTML = html;
    document.getElementById('dup-results-area').style.display = 'block';
    document.getElementById('dup-results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

// ════════════════════════════════════════════════════════════════════════════
// TEST 5 — Smoke-Tests herzstiftung.de
// ════════════════════════════════════════════════════════════════════════════
let smokeRunning = false;

function setSmokeProgress(pct, label, colorClass = 'bg-primary') {
    const bar = document.getElementById('smoke-progress-bar');
    if (pct < 0) {
        bar.style.width   = '100%';
        bar.className     = 'progress-bar progress-bar-striped progress-bar-animated bg-primary';
        document.getElementById('smoke-progress-pct').textContent = '…';
    } else {
        bar.style.width   = pct + '%';
        bar.className     = `progress-bar ${colorClass}${pct < 100 ? ' progress-bar-striped progress-bar-animated' : ''}`;
        document.getElementById('smoke-progress-pct').textContent = pct + ' %';
    }
    document.getElementById('smoke-progress-label').textContent = label;
}

async function runSmokeTest() {
    if (smokeRunning) return;
    smokeRunning = true;
    const btn = document.getElementById('btn-smoke-test');
    btn.disabled  = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('smoke-results-area').style.display = 'none';
    document.getElementById('smoke-results-content').innerHTML  = '';
    document.getElementById('smoke-summary-badges').innerHTML   = '';
    document.getElementById('smoke-runner-area').style.display  = 'block';

    setSmokeProgress(-1, 'Playwright wird ausgeführt (beim ersten Mal: Browser-Download ~1 Min)…');

    let data;
    try {
        const resp = await fetch('tests.php?json=smoke_run');
        data = await resp.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');
    } catch (err) {
        setSmokeProgress(100, 'Fehler beim Ausführen', 'bg-danger');
        document.getElementById('smoke-results-content').innerHTML =
            `<div class="alert alert-danger"><i class="bi bi-x-circle me-1"></i>${escH(err.message)}</div>`;
        document.getElementById('smoke-results-area').style.display = 'block';
        return finishSmokeTest(btn);
    }

    const allOk = data.failed === 0;
    setSmokeProgress(100,
        `Abgeschlossen — ${data.passed}/${data.total_tests} OK · ${(data.duration_ms / 1000).toFixed(1)}s`,
        allOk ? 'bg-success' : 'bg-danger');

    renderSmokeResults(data);
    finishSmokeTest(btn);
}

function finishSmokeTest(btn) {
    smokeRunning  = false;
    btn.disabled  = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut starten';
    loadHistory('smoke');
}

function renderSmokeResults(data) {
    const sb = document.getElementById('smoke-summary-badges');
    sb.innerHTML =
        (data.passed > 0 ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>${data.passed} bestanden</span>` : '') +
        (data.failed > 0 ? `<span class="badge bg-danger  px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${data.failed} fehlgeschlagen</span>` : '') +
        `<span class="badge bg-secondary px-3 py-2"><i class="bi bi-stopwatch me-1"></i>${(data.duration_ms / 1000).toFixed(1)}s</span>`;

    const rows = (data.results || []).map(r => {
        const isOk  = r.status === 'pass';
        const icon  = isOk ? '<i class="bi bi-check-circle-fill text-success"></i>'
                           : '<i class="bi bi-x-circle-fill text-danger"></i>';
        const err   = r.error
            ? `<div class="font-monospace text-danger mt-1" style="font-size:11px;">→ ${escH(r.error)}</div>` : '';
        return `<tr class="${isOk ? 'table-success' : 'table-danger'}">
            <td style="width:26px;text-align:center;">${icon}</td>
            <td class="small">${escH(r.name)}${err}</td>
            <td class="small text-muted text-end pe-3" style="width:4rem;">${(r.duration_ms / 1000).toFixed(1)}s</td>
        </tr>`;
    }).join('');

    document.getElementById('smoke-results-content').innerHTML = `
        <div class="border rounded overflow-hidden">
            <table class="table table-sm mb-0 align-middle" style="font-size:12.5px;"><tbody>${rows}</tbody></table>
        </div>`;

    document.getElementById('smoke-results-area').style.display = 'block';
    document.getElementById('smoke-results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

// ════════════════════════════════════════════════════════════════════════════
// TEST 6 — Login-Test herzstiftung.de Mitglieder-Portal
// ════════════════════════════════════════════════════════════════════════════
let loginRunning = false;

function setLoginProgress(pct, label, colorClass = 'bg-primary') {
    const bar = document.getElementById('login-progress-bar');
    if (pct < 0) {
        bar.style.width   = '100%';
        bar.className     = 'progress-bar progress-bar-striped progress-bar-animated bg-primary';
        document.getElementById('login-progress-pct').textContent = '…';
    } else {
        bar.style.width   = pct + '%';
        bar.className     = `progress-bar ${colorClass}${pct < 100 ? ' progress-bar-striped progress-bar-animated' : ''}`;
        document.getElementById('login-progress-pct').textContent = pct + ' %';
    }
    document.getElementById('login-progress-label').textContent = label;
}

async function runLoginTest() {
    if (loginRunning) return;
    loginRunning = true;
    const btn = document.getElementById('btn-login-test');
    btn.disabled  = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('login-results-area').style.display = 'none';
    document.getElementById('login-results-content').innerHTML  = '';
    document.getElementById('login-summary-badges').innerHTML   = '';
    document.getElementById('login-runner-area').style.display  = 'block';

    setLoginProgress(-1, 'Playwright wird ausgeführt (beim ersten Mal: Browser-Download ~1 Min)…');

    let data;
    try {
        const resp = await fetch('tests.php?json=login_run');
        data = await resp.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');
    } catch (err) {
        setLoginProgress(100, 'Fehler beim Ausführen', 'bg-danger');
        const rawBlock = data?.raw
            ? `<pre style="margin:.75rem 0 0;padding:.75rem;font-size:11px;line-height:1.6;
                           background:#1e1e1e;color:#d4d4d4;border-radius:4px;
                           white-space:pre-wrap;max-height:300px;overflow-y:auto;">${escH(data.raw)}</pre>`
            : '';
        document.getElementById('login-results-content').innerHTML =
            `<div class="alert alert-danger mb-0"><i class="bi bi-x-circle me-1"></i>${escH(err.message)}${rawBlock}</div>`;
        document.getElementById('login-results-area').style.display = 'block';
        return finishLoginTest(btn);
    }

    const allOk = data.failed === 0;
    setLoginProgress(100,
        `Abgeschlossen — ${data.passed}/${data.total_tests} OK · ${(data.duration_ms / 1000).toFixed(1)}s`,
        allOk ? 'bg-success' : 'bg-danger');

    renderLoginResults(data);
    finishLoginTest(btn);
}

function finishLoginTest(btn) {
    loginRunning  = false;
    btn.disabled  = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut starten';
    loadHistory('login');
}

function renderLoginResults(data) {
    const sb = document.getElementById('login-summary-badges');
    sb.innerHTML =
        (data.passed > 0 ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>${data.passed} bestanden</span>` : '') +
        (data.failed > 0 ? `<span class="badge bg-danger  px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${data.failed} fehlgeschlagen</span>` : '') +
        `<span class="badge bg-secondary px-3 py-2"><i class="bi bi-stopwatch me-1"></i>${(data.duration_ms / 1000).toFixed(1)}s</span>`;

    const rows = (data.results || []).map(r => {
        const isOk = r.status === 'pass';
        const icon = isOk ? '<i class="bi bi-check-circle-fill text-success"></i>'
                          : '<i class="bi bi-x-circle-fill text-danger"></i>';
        const err  = r.error
            ? `<div class="font-monospace text-danger mt-1" style="font-size:11px;">→ ${escH(r.error)}</div>` : '';
        return `<tr class="${isOk ? 'table-success' : 'table-danger'}">
            <td style="width:26px;text-align:center;">${icon}</td>
            <td class="small">${escH(r.name)}${err}</td>
            <td class="small text-muted text-end pe-3" style="width:4rem;">${(r.duration_ms / 1000).toFixed(1)}s</td>
        </tr>`;
    }).join('');

    document.getElementById('login-results-content').innerHTML = `
        <div class="border rounded overflow-hidden">
            <table class="table table-sm mb-0 align-middle" style="font-size:12.5px;"><tbody>${rows}</tbody></table>
        </div>`;

    document.getElementById('login-results-area').style.display = 'block';
    document.getElementById('login-results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}


// ════════════════════════════════════════════════════════════════════════════
// HISTORY — gemeinsame Lade- & Render-Funktion für alle Playwright-Suites
// ════════════════════════════════════════════════════════════════════════════
async function loadHistory(suite) {
    const wrapId    = 'history-wrap-' + suite;
    const contentId = 'history-content-' + suite;
    const badgeId   = 'history-badge-' + suite;
    try {
        const r    = await fetch('tests.php?json=history&suite=' + encodeURIComponent(suite));
        const data = await r.json();
        if (!data.ok || !data.runs || data.runs.length === 0) return;
        document.getElementById(wrapId).style.display = 'block';
        renderHistoryTable(data.runs, contentId, badgeId);
    } catch {}
}

function renderHistoryTable(runs, contentId, badgeId) {
    const badge = document.getElementById(badgeId);
    if (badge) badge.textContent = runs.length + (runs.length === 20 ? ' (max.)' : '') + ' Läufe';

    let html = '<div class="table-responsive"><table class="table table-sm table-hover mb-0 align-middle" style="font-size:12.5px;">'
        + '<thead class="table-light"><tr>'
        + '<th class="ps-3" style="width:130px;">Zeit</th>'
        + '<th style="width:80px;">Auslöser</th>'
        + '<th>Ergebnis</th>'
        + '<th class="pe-3 text-end" style="width:62px;">Dauer</th>'
        + '</tr></thead><tbody>';

    for (const r of runs) {
        const allOk    = r.failed === 0;
        const rowCls   = allOk ? '' : 'table-danger';
        const ts       = (r.run_at || '').substring(0, 16).replace('T', ' ');
        const badges   = allOk
            ? `<span class="badge bg-success me-1">${r.passed}/${r.total_tests} ✓</span>`
            : `<span class="badge bg-success me-1">${r.passed} ✓</span><span class="badge bg-danger">${r.failed} ✕</span>`;
        const detailId = 'hd-' + r.id;
        const detailRows = (r.results || []).map(t => {
            const ok     = t.status === 'pass';
            const errTxt = t.error
                ? `<span class="font-monospace text-danger ms-2" style="font-size:10px;">→ ${escH(t.error)}</span>`
                : '';
            return `<tr style="background:#f9fafb;">
                <td class="ps-4" colspan="4" style="font-size:11.5px;">
                    ${ok ? '<i class="bi bi-check-circle-fill text-success me-1"></i>' : '<i class="bi bi-x-circle-fill text-danger me-1"></i>'}
                    ${escH(t.name)}${errTxt}
                    <span class="text-muted ms-2" style="font-size:10px;">${(t.duration_ms / 1000).toFixed(1)}s</span>
                </td>
            </tr>`;
        }).join('');

        html += `<tr class="${rowCls}" style="cursor:pointer;"
                     onclick="document.getElementById('${detailId}').classList.toggle('d-none')"
                     title="Klicken für Details">
            <td class="ps-3 font-monospace text-muted" style="font-size:11px;">${escH(ts)}</td>
            <td class="small text-muted">${escH(r.triggered_by || '—')}</td>
            <td>${badges}</td>
            <td class="pe-3 small text-muted text-end">${(r.duration_ms / 1000).toFixed(1)}s</td>
        </tr>
        <tr id="${detailId}" class="d-none">
            <td colspan="4" class="p-0">
                <table class="table table-sm mb-0">${detailRows}</table>
            </td>
        </tr>`;
    }
    html += '</tbody></table></div>';
    document.getElementById(contentId).innerHTML = html;
}

// ════════════════════════════════════════════════════════════════════════════
// TEST 7 — Admin-Backend Login-Test
// ════════════════════════════════════════════════════════════════════════════
let adminRunning = false;

function setAdminProgress(pct, label, colorClass = 'bg-primary') {
    const bar = document.getElementById('admin-progress-bar');
    if (pct < 0) {
        bar.style.width = '100%';
        bar.className   = 'progress-bar progress-bar-striped progress-bar-animated bg-primary';
        document.getElementById('admin-progress-pct').textContent = '…';
    } else {
        bar.style.width = pct + '%';
        bar.className   = `progress-bar ${colorClass}${pct < 100 ? ' progress-bar-striped progress-bar-animated' : ''}`;
        document.getElementById('admin-progress-pct').textContent = pct + ' %';
    }
    document.getElementById('admin-progress-label').textContent = label;
}

async function runAdminTest() {
    if (adminRunning) return;
    adminRunning = true;
    const btn = document.getElementById('btn-admin-test');
    btn.disabled  = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('admin-results-area').style.display = 'none';
    document.getElementById('admin-results-content').innerHTML  = '';
    document.getElementById('admin-summary-badges').innerHTML   = '';
    document.getElementById('admin-runner-area').style.display  = 'block';

    setAdminProgress(-1, 'Playwright wird ausgeführt…');

    let data;
    try {
        const resp = await fetch('tests.php?json=admin_run');
        data = await resp.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');
    } catch (err) {
        setAdminProgress(100, 'Fehler beim Ausführen', 'bg-danger');
        document.getElementById('admin-results-content').innerHTML =
            `<div class="alert alert-danger"><i class="bi bi-x-circle me-1"></i>${escH(err.message)}</div>`;
        document.getElementById('admin-results-area').style.display = 'block';
        return finishAdminTest(btn);
    }

    const allOk = data.failed === 0;
    setAdminProgress(100,
        `Abgeschlossen — ${data.passed}/${data.total_tests} OK · ${(data.duration_ms / 1000).toFixed(1)}s`,
        allOk ? 'bg-success' : 'bg-danger');

    renderAdminResults(data);
    finishAdminTest(btn);
}

function finishAdminTest(btn) {
    adminRunning  = false;
    btn.disabled  = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut starten';
    loadHistory('admin');
}

function renderAdminResults(data) {
    const sb = document.getElementById('admin-summary-badges');
    sb.innerHTML =
        (data.passed > 0 ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>${data.passed} bestanden</span>` : '') +
        (data.failed > 0 ? `<span class="badge bg-danger  px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${data.failed} fehlgeschlagen</span>` : '') +
        `<span class="badge bg-secondary px-3 py-2"><i class="bi bi-stopwatch me-1"></i>${(data.duration_ms / 1000).toFixed(1)}s</span>`;

    const rows = (data.results || []).map(r => {
        const isOk = r.status === 'pass';
        const icon = isOk ? '<i class="bi bi-check-circle-fill text-success"></i>'
                          : '<i class="bi bi-x-circle-fill text-danger"></i>';
        const err  = r.error
            ? `<div class="font-monospace text-danger mt-1" style="font-size:11px;">→ ${escH(r.error)}</div>` : '';
        return `<tr class="${isOk ? 'table-success' : 'table-danger'}">
            <td style="width:26px;text-align:center;">${icon}</td>
            <td class="small">${escH(r.name)}${err}</td>
            <td class="small text-muted text-end pe-3" style="width:4rem;">${(r.duration_ms / 1000).toFixed(1)}s</td>
        </tr>`;
    }).join('');

    document.getElementById('admin-results-content').innerHTML = `
        <div class="border rounded overflow-hidden">
            <table class="table table-sm mb-0 align-middle" style="font-size:12.5px;"><tbody>${rows}</tbody></table>
        </div>`;

    document.getElementById('admin-results-area').style.display = 'block';
    document.getElementById('admin-results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

// ════════════════════════════════════════════════════════════════════════════
// TEST 8 — UID-Deduplizierung Playwright-Test
// ════════════════════════════════════════════════════════════════════════════
let dedupRunning = false;

function setDedupProgress(pct, label, colorClass = 'bg-primary') {
    const bar = document.getElementById('dedup-progress-bar');
    if (pct < 0) {
        bar.style.width = '100%';
        bar.className   = 'progress-bar progress-bar-striped progress-bar-animated bg-primary';
        document.getElementById('dedup-progress-pct').textContent = '…';
    } else {
        bar.style.width = pct + '%';
        bar.className   = `progress-bar ${colorClass}${pct < 100 ? ' progress-bar-striped progress-bar-animated' : ''}`;
        document.getElementById('dedup-progress-pct').textContent = pct + ' %';
    }
    document.getElementById('dedup-progress-label').textContent = label;
}

async function runDedupTest() {
    if (dedupRunning) return;
    dedupRunning = true;
    const btn = document.getElementById('btn-dedup-test');
    btn.disabled  = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('dedup-results-area').style.display = 'none';
    document.getElementById('dedup-results-content').innerHTML  = '';
    document.getElementById('dedup-summary-badges').innerHTML   = '';
    document.getElementById('dedup-runner-area').style.display  = 'block';

    setDedupProgress(-1, 'Playwright wird ausgeführt…');

    let data;
    try {
        const resp = await fetch('tests.php?json=dedup_run');
        data = await resp.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');
    } catch (err) {
        setDedupProgress(100, 'Fehler beim Ausführen', 'bg-danger');
        document.getElementById('dedup-results-content').innerHTML =
            `<div class="alert alert-danger"><i class="bi bi-x-circle me-1"></i>${escH(err.message)}</div>`;
        document.getElementById('dedup-results-area').style.display = 'block';
        return finishDedupTest(btn);
    }

    const allOk = data.failed === 0;
    setDedupProgress(100,
        `Abgeschlossen — ${data.passed}/${data.total_tests} OK · ${(data.duration_ms / 1000).toFixed(1)}s`,
        allOk ? 'bg-success' : 'bg-danger');

    renderDedupResults(data);
    finishDedupTest(btn);
}

function finishDedupTest(btn) {
    dedupRunning  = false;
    btn.disabled  = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut starten';
    loadHistory('dedup');
}

function renderDedupResults(data) {
    const sb = document.getElementById('dedup-summary-badges');
    sb.innerHTML =
        (data.passed > 0 ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>${data.passed} bestanden</span>` : '') +
        (data.failed > 0 ? `<span class="badge bg-danger  px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${data.failed} fehlgeschlagen</span>` : '') +
        `<span class="badge bg-secondary px-3 py-2"><i class="bi bi-stopwatch me-1"></i>${(data.duration_ms / 1000).toFixed(1)}s</span>`;

    const rows = (data.results || []).map(r => {
        const isOk = r.status === 'pass';
        const icon = isOk ? '<i class="bi bi-check-circle-fill text-success"></i>'
                          : '<i class="bi bi-x-circle-fill text-danger"></i>';
        const err  = r.error
            ? `<div class="font-monospace text-danger mt-1" style="font-size:11px;">→ ${escH(r.error)}</div>` : '';
        return `<tr class="${isOk ? 'table-success' : 'table-danger'}">
            <td style="width:26px;text-align:center;">${icon}</td>
            <td class="small">${escH(r.name)}${err}</td>
            <td class="small text-muted text-end pe-3" style="width:4rem;">${(r.duration_ms / 1000).toFixed(1)}s</td>
        </tr>`;
    }).join('');

    document.getElementById('dedup-results-content').innerHTML = `
        <div class="border rounded overflow-hidden">
            <table class="table table-sm mb-0 align-middle" style="font-size:12.5px;"><tbody>${rows}</tbody></table>
        </div>`;

    document.getElementById('dedup-results-area').style.display = 'block';
    document.getElementById('dedup-results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

// ════════════════════════════════════════════════════════════════════════════
// SPRECHSTUNDE-DEEP-TEST (Playwright)
// ════════════════════════════════════════════════════════════════════════════
let sprechRunning = false;

function setSprechProgress(pct, label, colorClass = 'bg-primary') {
    const bar = document.getElementById('sprech-progress-bar');
    if (pct < 0) {
        bar.style.width = '100%';
        bar.className   = 'progress-bar progress-bar-striped progress-bar-animated bg-primary';
        document.getElementById('sprech-progress-pct').textContent = '…';
    } else {
        bar.style.width = pct + '%';
        bar.className   = `progress-bar ${colorClass}${pct < 100 ? ' progress-bar-striped progress-bar-animated' : ''}`;
        document.getElementById('sprech-progress-pct').textContent = pct + ' %';
    }
    document.getElementById('sprech-progress-label').textContent = label;
}

async function runSprechTest() {
    if (sprechRunning) return;
    const doSubmit = document.getElementById('chk-sprech-submit').checked;
    if (doSubmit && !confirm('Der Test sendet eine ECHTE Sprechstunden-Anfrage („Automatischer Testlauf“) ab. Fortfahren?')) {
        return;
    }
    sprechRunning = true;
    const btn = document.getElementById('btn-sprech-test');
    btn.disabled  = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Läuft…';

    document.getElementById('sprech-results-area').style.display = 'none';
    document.getElementById('sprech-results-content').innerHTML  = '';
    document.getElementById('sprech-summary-badges').innerHTML   = '';
    document.getElementById('sprech-runner-area').style.display  = 'block';

    setSprechProgress(-1, 'Playwright wird ausgeführt (beim ersten Mal: Browser-Download ~1 Min)…');

    let data;
    try {
        const resp = await fetch('tests.php?json=sprech_run' + (doSubmit ? '&submit=1' : ''));
        data = await resp.json();
        if (!data.ok) throw new Error(data.error ?? 'Unbekannter Fehler');
    } catch (err) {
        setSprechProgress(100, 'Fehler beim Ausführen', 'bg-danger');
        const rawBlock = data?.raw
            ? `<pre style="margin:.75rem 0 0;padding:.75rem;font-size:11px;line-height:1.6;
                           background:#1e1e1e;color:#d4d4d4;border-radius:4px;
                           white-space:pre-wrap;max-height:300px;overflow-y:auto;">${escH(data.raw)}</pre>`
            : '';
        document.getElementById('sprech-results-content').innerHTML =
            `<div class="alert alert-danger mb-0"><i class="bi bi-x-circle me-1"></i>${escH(err.message)}${rawBlock}</div>`;
        document.getElementById('sprech-results-area').style.display = 'block';
        return finishSprechTest(btn);
    }

    const allOk = data.failed === 0;
    setSprechProgress(100,
        `Abgeschlossen — ${data.passed}/${data.total_tests} OK · ${(data.duration_ms / 1000).toFixed(1)}s`,
        allOk ? 'bg-success' : 'bg-danger');

    renderSprechResults(data);
    finishSprechTest(btn);
}

function finishSprechTest(btn) {
    sprechRunning = false;
    btn.disabled  = false;
    btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Erneut starten';
    loadHistory('sprech');
}

function renderSprechResults(data) {
    const sb = document.getElementById('sprech-summary-badges');
    sb.innerHTML =
        (data.passed > 0 ? `<span class="badge bg-success px-3 py-2"><i class="bi bi-check-circle-fill me-1"></i>${data.passed} bestanden</span>` : '') +
        (data.failed > 0 ? `<span class="badge bg-danger  px-3 py-2"><i class="bi bi-x-circle-fill me-1"></i>${data.failed} fehlgeschlagen</span>` : '') +
        (data.submitted ? `<span class="badge bg-warning text-dark px-3 py-2"><i class="bi bi-send-fill me-1"></i>Anfrage gesendet</span>`
                        : `<span class="badge bg-secondary px-3 py-2"><i class="bi bi-eye me-1"></i>nur Vorschau</span>`) +
        `<span class="badge bg-secondary px-3 py-2"><i class="bi bi-stopwatch me-1"></i>${(data.duration_ms / 1000).toFixed(1)}s</span>`;

    const rows = (data.results || []).map(r => {
        const isOk = r.status === 'pass';
        const icon = isOk ? '<i class="bi bi-check-circle-fill text-success"></i>'
                          : '<i class="bi bi-x-circle-fill text-danger"></i>';
        const err  = r.error
            ? `<div class="font-monospace text-danger mt-1" style="font-size:11px;">→ ${escH(r.error)}</div>` : '';
        return `<tr class="${isOk ? 'table-success' : 'table-danger'}">
            <td style="width:26px;text-align:center;">${icon}</td>
            <td class="small">${escH(r.name)}${err}</td>
            <td class="small text-muted text-end pe-3" style="width:4rem;">${(r.duration_ms / 1000).toFixed(1)}s</td>
        </tr>`;
    }).join('');

    // Screenshot-Galerie
    const shots = data.screenshots || [];
    const shotLabel = f => f.replace(/\.png$/i, '').replace(/^(\d+)_/, '$1. ').replace(/[-_]/g, ' ');
    const gallery = shots.length ? `
        <div class="mt-3">
            <div class="small text-uppercase fw-semibold text-muted mb-2" style="letter-spacing:.05em;">
                <i class="bi bi-images me-1"></i>Screenshots
            </div>
            <div class="d-flex flex-wrap gap-3">
                ${shots.map(f => {
                    const url = 'tests.php?shot=' + encodeURIComponent(f);
                    return `<figure class="mb-0" style="width:210px;">
                        <a href="${url}" target="_blank" rel="noopener" title="${escH(shotLabel(f))}">
                            <img src="${url}" alt="${escH(shotLabel(f))}"
                                 class="rounded border" loading="lazy"
                                 style="width:210px;height:135px;object-fit:cover;object-position:top;">
                        </a>
                        <figcaption class="small text-muted mt-1 text-center">${escH(shotLabel(f))}</figcaption>
                    </figure>`;
                }).join('')}
            </div>
        </div>` : '';

    document.getElementById('sprech-results-content').innerHTML = `
        <div class="border rounded overflow-hidden">
            <table class="table table-sm mb-0 align-middle" style="font-size:12.5px;"><tbody>${rows}</tbody></table>
        </div>${gallery}`;

    document.getElementById('sprech-results-area').style.display = 'block';
    document.getElementById('sprech-results-area').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

// Verlauf aller Playwright-Suites beim Seitenaufruf laden
document.addEventListener('DOMContentLoaded', () => {
    loadHistory('smoke');
    loadHistory('login');
    loadHistory('admin');
    loadHistory('dedup');
    loadHistory('sprech');
});

JS); ?>
