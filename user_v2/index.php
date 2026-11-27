<?php
/**
 * Admin-Backend für Benutzerverwaltung
 * Professionelles PHP-Backend ohne Composer
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';

// ============================================================
// ROUTING
// ============================================================
$action = $_GET['action'] ?? 'list';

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

// Ab hier Login erforderlich
requireLogin();

switch ($action) {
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
    case 'delete':
        handleDelete();
        break;
    case 'view':
        handleView();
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
    case 'nl_reset':
        handleNlReset();
        break;
    case 'export':
        handleExport();
        break;
    case 'dashboard':
        handleDashboard();
        break;
    default:
        handleList();
}

// ============================================================
// HANDLER-FUNKTIONEN
// ============================================================

function handleLogin(): void {
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';

        $adminUser = env('ADMIN_USER', 'admin');
        $adminHash = env('ADMIN_PASS_HASH', '');

        if ($username === $adminUser && password_verify($password, $adminHash)) {
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_user'] = $username;

            // E-Mail: Erfolgreicher Login
            $mailer = new SmtpMailer();
            $mailer->sendNotification('Admin-Login erfolgreich', [
                'Benutzer'   => $username,
                'IP-Adresse' => $_SERVER['REMOTE_ADDR'] ?? 'unbekannt',
                'User-Agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unbekannt',
            ], $username);

            header('Location: index.php?action=dashboard');
            exit;
        }

        // E-Mail: Fehlgeschlagener Login-Versuch
        $mailer = new SmtpMailer();
        $mailer->sendNotification('Fehlgeschlagener Login-Versuch', [
            'Benutzername (versucht)' => $username,
            'IP-Adresse'             => $_SERVER['REMOTE_ADDR'] ?? 'unbekannt',
            'User-Agent'             => $_SERVER['HTTP_USER_AGENT'] ?? 'unbekannt',
        ], 'System');

        $error = 'Ungültige Zugangsdaten.';
    }
    renderLogin($error);
}

function handleDashboard(): void {
    $db = getDb();

    $totalUsers  = $db->query("SELECT COUNT(*) FROM user")->fetchColumn();
    $todayUsers  = $db->query("SELECT COUNT(*) FROM user WHERE DATE(timestamp) = CURDATE()")->fetchColumn();
    $newsletter  = $db->query("SELECT COUNT(*) FROM user WHERE newsletter IS NOT NULL AND newsletter != '' AND newsletter != '0'")->fetchColumn();
    $statusStats = $db->query("SELECT status, COUNT(*) as cnt FROM user GROUP BY status ORDER BY cnt DESC LIMIT 10")->fetchAll();
    $sourceStats = $db->query("SELECT source, COUNT(*) as cnt FROM user WHERE source IS NOT NULL AND source != '' GROUP BY source ORDER BY cnt DESC LIMIT 10")->fetchAll();
    $recentUsers = $db->query("SELECT uid, id, firstname, lastname, email, timestamp FROM user ORDER BY timestamp DESC LIMIT 10")->fetchAll();

    renderDashboard(compact('totalUsers', 'todayUsers', 'newsletter', 'statusStats', 'sourceStats', 'recentUsers'));
}

function handleList(): void {
    $db = getDb();
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 25;
    $offset  = ($page - 1) * $perPage;
    $sort    = $_GET['sort'] ?? 'timestamp';
    $dir     = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

    // Erlaubte Sortierfelder
    $allowedSort = ['uid', 'id', 'firstname', 'lastname', 'email', 'city', 'status', 'source', 'timestamp'];
    if (!in_array($sort, $allowedSort)) $sort = 'timestamp';

    $total = $db->query("SELECT COUNT(*) FROM user")->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));

    $stmt = $db->prepare("SELECT uid, id, firstname, lastname, email, city, status, source, timestamp FROM user ORDER BY $sort $dir LIMIT :limit OFFSET :offset");
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $users = $stmt->fetchAll();

    renderList($users, $page, $totalPages, $total, $sort, $dir);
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

    // E-Mail: Suche durchgeführt
    $mailer = new SmtpMailer();
    $mailer->sendNotification('Benutzersuche durchgeführt', [
        'Suchbegriff' => $q,
        'Suchfeld'    => $field === 'all' ? 'Alle Felder' : $field,
        'Treffer'     => $total,
        'Seite'       => "$page / $totalPages",
    ], $_SESSION['admin_user'] ?? 'admin');

    renderSearch($users, $q, $field, $page, $totalPages, $total);
}

function handleCreate(): void {
    $db = getDb();
    $errors = [];
    $data = [];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrf()) {
            $errors[] = 'Ungültiges CSRF-Token. Bitte versuchen Sie es erneut.';
        } else {
            $data = getPostData();

            // Auto-Fill beim Anlegen
            if (empty($data['userid']))  $data['userid']  = $data['email'] ?? '';
            if (empty($data['username'])) $data['username'] = $data['email'] ?? '';
            $email = $data['email'] ?? '';
            $data['access_token']  = 'oxQWRtaW' . $email . 'oxQWRtaW';
            $data['onetimetoken']  = 'oxQWRtaW' . $email . 'oxQWRtaW';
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
                $newUid = $db->lastInsertId();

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

                setFlash('success', "Benutzer erfolgreich angelegt (UID: $newUid).");
                header("Location: index.php?action=view&uid=$newUid");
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
    $db = getDb();
    $uid = (int)($_GET['uid'] ?? 0);

    if ($uid <= 0) {
        setFlash('danger', 'Ungültige UID.');
        header('Location: index.php?action=list');
        exit;
    }

    $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if (!$user) {
        setFlash('danger', 'Benutzer nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }

    // ── Auto-Korrektur beim Laden ──────────────────────────
    $autoFixes = [];

    // access_token: darf nicht leer sein
    if (empty($user['access_token'])) {
        $user['access_token'] = 'oxQWRtaW';
        $db->prepare("UPDATE user SET access_token = :val WHERE uid = :uid")
           ->execute([':val' => 'oxQWRtaW', ':uid' => $uid]);
        $autoFixes[] = 'access_token war leer → auf "oxQWRtaW" gesetzt';
    }

    // onetimetoken: darf nicht leer sein
    if (empty($user['onetimetoken'])) {
        $user['onetimetoken'] = 'oxQWRtaW';
        $db->prepare("UPDATE user SET onetimetoken = :val WHERE uid = :uid")
           ->execute([':val' => 'oxQWRtaW', ':uid' => $uid]);
        $autoFixes[] = 'onetimetoken war leer → auf "oxQWRtaW" gesetzt';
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
            $data = getPostData();
            $changes = [];

            // E-Mail-Duplikat prüfen (wenn geändert)
            if (!empty($data['email']) && $data['email'] !== $user['email']) {
                $stmt = $db->prepare("SELECT uid FROM user WHERE email = :email AND uid != :uid LIMIT 1");
                $stmt->execute([':email' => $data['email'], ':uid' => $uid]);
                if ($stmt->fetch()) {
                    $errors[] = "Die E-Mail-Adresse \"{$data['email']}\" ist bereits einem anderen Benutzer zugeordnet.";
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
                }

                setFlash('success', 'Benutzer erfolgreich aktualisiert.' . (!empty($changes) ? ' (' . count($changes) . ' Felder geändert)' : ' (Keine Änderungen)'));
                header("Location: index.php?action=view&uid=$uid");
                exit;
            }

            // Bei Fehlern: POST-Daten beibehalten
            $user = array_merge($user, $data);
        }
    }

    renderEdit($user, $errors);
}

function handleView(): void {
    $db = getDb();
    $uid = (int)($_GET['uid'] ?? 0);

    $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if (!$user) {
        setFlash('danger', 'Benutzer nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }

    // Bestellungen aus z2 laden (Verknüpfung über E-Mail)
    $orders = [];
    if (!empty($user['email'])) {
        $stmt = $db->prepare("SELECT * FROM z2 WHERE email = :email ORDER BY timestamp DESC");
        $stmt->execute([':email' => $user['email']]);
        $orders = $stmt->fetchAll();
    }

    // Newsletter-Sperren laden
    $nlEntries = [];
    if (!empty($user['email'])) {
        $stmt = $db->prepare("SELECT * FROM newsletter WHERE email = :email ORDER BY timestamp DESC");
        $stmt->execute([':email' => $user['email']]);
        $nlEntries = $stmt->fetchAll();
    }

    // E-Mail: Benutzer-Detailansicht aufgerufen
    $mailer = new SmtpMailer();
    $mailer->sendNotification("Benutzer-Detailansicht aufgerufen (UID: $uid)", [
        'UID'          => $uid,
        'Name'         => ($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''),
        'E-Mail'       => $user['email'] ?? '-',
        'Bestellungen' => count($orders),
    ], $_SESSION['admin_user'] ?? 'admin');

    renderView($user, $orders, $nlEntries);
}

function handleDelete(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        header('Location: index.php?action=list');
        exit;
    }

    $db = getDb();
    $uid = (int)($_POST['uid'] ?? 0);

    $stmt = $db->prepare("SELECT * FROM user WHERE uid = :uid");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if (!$user) {
        setFlash('danger', 'Benutzer nicht gefunden.');
        header('Location: index.php?action=list');
        exit;
    }

    // Protected User prüfen
    if (!empty($user['protected_user'])) {
        setFlash('danger', 'Geschützter Benutzer kann nicht gelöscht werden.');
        header("Location: index.php?action=view&uid=$uid");
        exit;
    }

    $db->prepare("DELETE FROM user WHERE uid = :uid")->execute([':uid' => $uid]);

    // E-Mail-Benachrichtigung
    $mailer = new SmtpMailer();
    $mailer->sendNotification("Benutzer gelöscht (UID: $uid)", [
        'UID'    => $uid,
        'ID'     => $user['id'] ?? '-',
        'Name'   => ($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''),
        'E-Mail' => $user['email'] ?? '-',
    ], $_SESSION['admin_user'] ?? 'admin');

    setFlash('success', "Benutzer (UID: $uid) wurde gelöscht.");
    header('Location: index.php?action=list');
    exit;
}

function handleNlReset(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrf()) {
        header('Location: index.php?action=list');
        exit;
    }

    $db  = getDb();
    $uid = (int)($_POST['uid'] ?? 0);

    $stmt = $db->prepare("SELECT uid, email FROM user WHERE uid = :uid");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if (!$user || empty($user['email'])) {
        setFlash('danger', 'Benutzer nicht gefunden oder keine E-Mail-Adresse.');
        header("Location: index.php?action=view&uid=$uid");
        exit;
    }

    $del = $db->prepare("DELETE FROM newsletter WHERE email = :email");
    $del->execute([':email' => $user['email']]);
    $deleted = $del->rowCount();

    setFlash('success', "NL-Sperre zurückgesetzt: $deleted Eintrag/Einträge für \"{$user['email']}\" gelöscht.");
    header("Location: index.php?action=view&uid=$uid");
    exit;
}

function handleExport(): void {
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

    $sql = "SELECT uid, firstname, lastname FROM user WHERE email = :email";
    $params = [':email' => $email];
    if ($excludeUid > 0) { $sql .= " AND uid != :euid"; $params[':euid'] = $excludeUid; }
    $sql .= " LIMIT 1";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $result = $stmt->fetch();

    echo json_encode(['exists' => (bool)$result, 'user' => $result ?: null]);
    exit;
}

// AJAX: ID-Check
function handleCheckId(): void {
    header('Content-Type: application/json');
    $db = getDb();
    $id = (int)($_GET['id'] ?? 0);
    $excludeUid = (int)($_GET['exclude_uid'] ?? 0);

    if ($id <= 0) { echo json_encode(['exists' => false]); exit; }

    $sql = "SELECT uid, firstname, lastname FROM user WHERE id = :id";
    $params = [':id' => $id];
    if ($excludeUid > 0) { $sql .= " AND uid != :euid"; $params[':euid'] = $excludeUid; }
    $sql .= " LIMIT 1";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $result = $stmt->fetch();

    echo json_encode(['exists' => (bool)$result, 'user' => $result ?: null]);
    exit;
}

// ============================================================
// HILFSFUNKTIONEN
// ============================================================

function getPostData(): array {
    $fields = [
        'id', 'firstname', 'lastname', 'email', 'salutation', 'title',
        'street', 'streetno', 'zipcode', 'city', 'country',
        'streetneu', 'housenumberneu', 'zipcodeneu', 'cityneu', 'countryneu',
        'username', 'userid', 'status', 'role', 'newsletter',
        'source', 'name', 'password', 'protected_user', 'history'
    ];
    $data = [];
    foreach ($fields as $field) {
        if (isset($_POST[$field])) {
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

// ============================================================
// VIEWS / TEMPLATES
// ============================================================

function layoutStart(string $title, string $activeNav = ''): void {
    $csrf = csrfToken();
    $flashMessages = getFlash();
    ?>
    <!DOCTYPE html>
    <html lang="de">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= e($title) ?> — Admin-Backend</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
        <style>
            :root {
                --bs-body-bg: #f8f9fb;
                --sidebar-bg: #ffffff;
                --sidebar-width: 250px;
            }
            body { background: var(--bs-body-bg); font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; }
            .sidebar {
                width: var(--sidebar-width); min-height: 100vh; background: var(--sidebar-bg);
                border-right: 1px solid #e9ecef; position: fixed; top: 0; left: 0; z-index: 100;
                padding-top: 0; box-shadow: 2px 0 8px rgba(0,0,0,0.03);
            }
            .sidebar .brand {
                padding: 1.25rem 1.5rem; border-bottom: 1px solid #e9ecef;
                font-weight: 700; font-size: 1.1rem; color: #1e40af;
            }
            .sidebar .nav-link {
                padding: 0.65rem 1.5rem; color: #4b5563; font-size: 0.9rem;
                border-left: 3px solid transparent; transition: all 0.15s;
            }
            .sidebar .nav-link:hover { background: #f1f5f9; color: #1e40af; }
            .sidebar .nav-link.active {
                background: #eff6ff; color: #1e40af; border-left-color: #2563eb; font-weight: 600;
            }
            .sidebar .nav-link i { width: 22px; text-align: center; margin-right: 8px; }
            .main-content { margin-left: var(--sidebar-width); padding: 1.5rem 2rem; }
            .top-bar {
                display: flex; justify-content: space-between; align-items: center;
                margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid #e9ecef;
            }
            .card { border: 1px solid #e9ecef; box-shadow: 0 1px 4px rgba(0,0,0,0.04); border-radius: 10px; }
            .card-header { background: #fff; border-bottom: 1px solid #e9ecef; font-weight: 600; }
            .table th { font-weight: 600; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.03em; color: #6b7280; }
            .table td { vertical-align: middle; }
            .badge-status { font-size: 0.78rem; font-weight: 500; }
            .stat-card { border-radius: 12px; transition: transform 0.15s; }
            .stat-card:hover { transform: translateY(-2px); }
            .stat-card .stat-icon { width: 48px; height: 48px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; }
            .page-link { border-radius: 6px !important; margin: 0 2px; }
            .search-highlight { background: #fef9c3; padding: 1px 3px; border-radius: 3px; }
            .form-section { background: #fff; border: 1px solid #e9ecef; border-radius: 10px; padding: 1.5rem; margin-bottom: 1.5rem; }
            .form-section h6 { color: #1e40af; font-weight: 600; margin-bottom: 1rem; padding-bottom: 0.5rem; border-bottom: 2px solid #eff6ff; }
            .duplicate-warning { background: #fff7ed; border: 1px solid #fed7aa; border-radius: 10px; padding: 1rem 1.5rem; }
            .btn-action { padding: 0.3rem 0.6rem; font-size: 0.82rem; }
            @media (max-width: 768px) {
                .sidebar { display: none; }
                .main-content { margin-left: 0; }
            }
        </style>
    </head>
    <body>

    <!-- Sidebar -->
    <div class="sidebar d-none d-md-block">
        <div class="brand"><i class="bi bi-shield-lock me-2"></i>Admin-Backend</div>
        <nav class="nav flex-column mt-3">
            <a class="nav-link <?= $activeNav === 'dashboard' ? 'active' : '' ?>" href="index.php?action=dashboard">
                <i class="bi bi-speedometer2"></i>Dashboard
            </a>
            <a class="nav-link <?= $activeNav === 'list' ? 'active' : '' ?>" href="index.php?action=list">
                <i class="bi bi-people"></i>Benutzerliste
            </a>
            <a class="nav-link <?= $activeNav === 'search' ? 'active' : '' ?>" href="#" onclick="document.getElementById('globalSearch').focus();return false;">
                <i class="bi bi-search"></i>Suche
            </a>
            <a class="nav-link <?= $activeNav === 'create' ? 'active' : '' ?>" href="index.php?action=create">
                <i class="bi bi-person-plus"></i>Neuer Benutzer
            </a>
            <a class="nav-link <?= $activeNav === 'export' ? 'active' : '' ?>" href="index.php?action=export">
                <i class="bi bi-download"></i>CSV-Export
            </a>
            <hr class="mx-3">
            <a class="nav-link text-danger" href="index.php?action=logout">
                <i class="bi bi-box-arrow-left"></i>Abmelden
            </a>
        </nav>
    </div>

    <!-- Hauptbereich -->
    <div class="main-content">
        <div class="top-bar">
            <div>
                <h4 class="mb-0"><?= e($title) ?></h4>
            </div>
            <div class="d-flex align-items-center gap-3">
                <form action="index.php" method="GET" class="d-flex" style="min-width:320px;">
                    <input type="hidden" name="action" value="search">
                    <div class="input-group">
                        <input type="text" name="q" id="globalSearch" class="form-control form-control-sm"
                               placeholder="Benutzer suchen..." value="<?= e($_GET['q'] ?? '') ?>"
                               autocomplete="off">
                        <select name="field" class="form-select form-select-sm" style="max-width:130px;">
                            <option value="all">Alle Felder</option>
                            <option value="id">ID</option>
                            <option value="email">E-Mail</option>
                            <option value="firstname">Vorname</option>
                            <option value="lastname">Nachname</option>
                            <option value="city">Stadt</option>
                            <option value="zipcode">PLZ</option>
                            <option value="username">Benutzername</option>
                            <option value="source">Quelle</option>
                            <option value="status">Status</option>
                        </select>
                        <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-search"></i></button>
                    </div>
                </form>
                <span class="text-muted small"><i class="bi bi-person-circle me-1"></i><?= e($_SESSION['admin_user'] ?? 'Admin') ?></span>
            </div>
        </div>

        <?php foreach ($flashMessages as $flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show" role="alert">
            <?= e($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endforeach; ?>
    <?php
}

function layoutEnd(): void {
    ?>
    </div><!-- /main-content -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    </body>
    </html>
    <?php
}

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
            body { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; display: flex; align-items: center; }
            .login-card { max-width: 420px; width: 100%; margin: 0 auto; border-radius: 16px; box-shadow: 0 20px 60px rgba(0,0,0,0.15); border: none; }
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
// DASHBOARD
// ============================================================

function renderDashboard(array $data): void {
    layoutStart('Dashboard', 'dashboard');
    ?>
    <div class="row g-4 mb-4">
        <div class="col-md-12">
            <div class="card stat-card">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="stat-icon bg-success bg-opacity-10 text-success"><i class="bi bi-person-plus-fill"></i></div>
                    <div>
                        <div class="text-muted small">Heute registriert</div>
                        <div class="fw-bold fs-4"><?= number_format($data['todayUsers'], 0, ',', '.') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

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
                    <td><a href="mailto:<?= e($u['email']) ?>"><?= e($u['email']) ?></a></td>
                    <td class="text-muted small"><?= e($u['timestamp']) ?></td>
                    <td><a href="index.php?action=view&uid=<?= (int)$u['uid'] ?>" class="btn btn-sm btn-outline-primary btn-action"><i class="bi bi-eye"></i></a></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    layoutEnd();
}

// ============================================================
// BENUTZERLISTE
// ============================================================

function renderList(array $users, int $page, int $totalPages, int $total, string $sort, string $dir): void {
    layoutStart('Benutzerliste', 'list');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <span class="text-muted"><?= number_format($total, 0, ',', '.') ?> Benutzer gesamt</span>
        <a href="index.php?action=create" class="btn btn-primary btn-sm"><i class="bi bi-person-plus me-1"></i>Neuer Benutzer</a>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3"><a href="<?= sortUrl('uid', $sort, $dir) ?>" class="text-decoration-none text-muted">UID<?= sortIcon('uid', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('id', $sort, $dir) ?>" class="text-decoration-none text-muted">ID<?= sortIcon('id', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('firstname', $sort, $dir) ?>" class="text-decoration-none text-muted">Vorname<?= sortIcon('firstname', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('lastname', $sort, $dir) ?>" class="text-decoration-none text-muted">Nachname<?= sortIcon('lastname', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('email', $sort, $dir) ?>" class="text-decoration-none text-muted">E-Mail<?= sortIcon('email', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('city', $sort, $dir) ?>" class="text-decoration-none text-muted">Stadt<?= sortIcon('city', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('status', $sort, $dir) ?>" class="text-decoration-none text-muted">Status<?= sortIcon('status', $sort, $dir) ?></a></th>
                        <th><a href="<?= sortUrl('timestamp', $sort, $dir) ?>" class="text-decoration-none text-muted">Erstellt<?= sortIcon('timestamp', $sort, $dir) ?></a></th>
                        <th class="text-end pe-3">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($users)): ?>
                    <tr><td colspan="9" class="text-center text-muted py-4">Keine Benutzer gefunden.</td></tr>
                <?php else: ?>
                    <?php foreach ($users as $u): ?>
                    <tr>
                        <td class="ps-3"><code><?= e($u['uid']) ?></code></td>
                        <td><?= e($u['id']) ?></td>
                        <td><?= e($u['firstname']) ?></td>
                        <td><?= e($u['lastname']) ?></td>
                        <td><small><?= e($u['email']) ?></small></td>
                        <td><?= e($u['city']) ?></td>
                        <td><span class="badge bg-secondary bg-opacity-10 text-dark badge-status"><?= e($u['status']) ?></span></td>
                        <td class="text-muted small"><?= e($u['timestamp'] ? date('d.m.Y', strtotime($u['timestamp'])) : '-') ?></td>
                        <td class="text-end pe-3">
                            <a href="index.php?action=view&uid=<?= (int)$u['uid'] ?>" class="btn btn-outline-primary btn-action" title="Ansehen"><i class="bi bi-eye"></i></a>
                            <a href="index.php?action=edit&uid=<?= (int)$u['uid'] ?>" class="btn btn-outline-warning btn-action" title="Bearbeiten"><i class="bi bi-pencil"></i></a>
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
    <?php
    layoutEnd();
}

// ============================================================
// SUCHE
// ============================================================

function renderSearch(array $users, string $q, string $field, int $page, int $totalPages, int $total): void {
    layoutStart('Suchergebnisse', 'search');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <span class="text-muted">
            <?= number_format($total, 0, ',', '.') ?> Treffer für
            <strong>&bdquo;<?= e($q) ?>&ldquo;</strong>
            <?php if ($field !== 'all'): ?> im Feld <strong><?= e($field) ?></strong><?php endif; ?>
        </span>
        <a href="index.php?action=export&q=<?= urlencode($q) ?>&field=<?= urlencode($field) ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-download me-1"></i>Ergebnisse exportieren
        </a>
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
                    <?php foreach ($users as $u): ?>
                    <tr>
                        <td class="ps-3"><code><?= e($u['uid']) ?></code></td>
                        <td><?= e($u['id']) ?></td>
                        <td><?= e($u['firstname']) ?></td>
                        <td><?= e($u['lastname']) ?></td>
                        <td><small><?= e($u['email']) ?></small></td>
                        <td><?= e($u['city']) ?></td>
                        <td><span class="badge bg-secondary bg-opacity-10 text-dark badge-status"><?= e($u['status']) ?></span></td>
                        <td><small class="text-muted"><?= e($u['source']) ?></small></td>
                        <td class="text-end pe-3">
                            <a href="index.php?action=view&uid=<?= (int)$u['uid'] ?>" class="btn btn-outline-primary btn-action"><i class="bi bi-eye"></i></a>
                            <a href="index.php?action=edit&uid=<?= (int)$u['uid'] ?>" class="btn btn-outline-warning btn-action"><i class="bi bi-pencil"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <?php renderPagination($page, $totalPages, "index.php?action=search&q=" . urlencode($q) . "&field=" . urlencode($field)); ?>
    <?php
    layoutEnd();
}

// ============================================================
// BENUTZER ANSEHEN
// ============================================================

function renderView(array $user, array $orders = [], array $nlEntries = []): void {
    layoutStart('Benutzer #' . $user['uid'], 'list');

    // Gesamtbetrag berechnen
    $totalAmount = 0;
    foreach ($orders as $o) { $totalAmount += (float)($o['betrag'] ?? 0); }
    ?>
    <div class="mb-3">
        <a href="javascript:history.back()" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Zurück</a>
        <a href="index.php?action=edit&uid=<?= (int)$user['uid'] ?>" class="btn btn-sm btn-warning"><i class="bi bi-pencil me-1"></i>Bearbeiten</a>
        <?php if (empty($user['protected_user'])): ?>
        <button class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#deleteModal"><i class="bi bi-trash me-1"></i>Löschen</button>
        <?php endif; ?>
    </div>

    <div class="row g-4">
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-person me-2"></i>Persönliche Daten</h6>
                <table class="table table-sm table-borderless mb-0">
                    <tr><td class="text-muted" style="width:140px;">UID</td><td><code><?= e($user['uid']) ?></code></td></tr>
                    <tr><td class="text-muted">ID</td><td><?= e($user['id']) ?></td></tr>
                    <tr><td class="text-muted">Anrede</td><td><?= e($user['salutation']) ?></td></tr>
                    <tr><td class="text-muted">Titel</td><td><?= e($user['title']) ?></td></tr>
                    <tr><td class="text-muted">Vorname</td><td><strong><?= e($user['firstname']) ?></strong></td></tr>
                    <tr><td class="text-muted">Nachname</td><td><strong><?= e($user['lastname']) ?></strong></td></tr>
                    <tr><td class="text-muted">Name</td><td><?= e($user['name']) ?></td></tr>
                    <tr><td class="text-muted">Geburtsdatum</td><td><?= e($user['birthdate'] ? date('d.m.Y', strtotime($user['birthdate'])) : '-') ?></td></tr>
                </table>
            </div>
        </div>
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-geo-alt me-2"></i>Adresse</h6>
                <table class="table table-sm table-borderless mb-0">
                    <tr><td class="text-muted" style="width:140px;">Straße</td><td><?= e($user['street']) ?> <?= e($user['streetno']) ?></td></tr>
                    <tr><td class="text-muted">PLZ / Stadt</td><td><?= e($user['zipcode']) ?> <?= e($user['city']) ?></td></tr>
                    <tr><td class="text-muted">Land</td><td><?= e($user['country']) ?></td></tr>
                    <?php if (!empty($user['streetneu']) || !empty($user['cityneu'])): ?>
                    <tr><td colspan="2" class="pt-3"><strong class="text-muted">Neue Adresse:</strong></td></tr>
                    <tr><td class="text-muted">Straße (neu)</td><td><?= e($user['streetneu']) ?> <?= e($user['housenumberneu']) ?></td></tr>
                    <tr><td class="text-muted">PLZ / Stadt (neu)</td><td><?= e($user['zipcodeneu']) ?> <?= e($user['cityneu']) ?></td></tr>
                    <tr><td class="text-muted">Land (neu)</td><td><?= e($user['countryneu']) ?></td></tr>
                    <?php endif; ?>
                </table>
            </div>
        </div>
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-envelope me-2"></i>Kontakt &amp; Konto</h6>
                <table class="table table-sm table-borderless mb-0">
                    <tr><td class="text-muted" style="width:140px;">E-Mail</td><td><a href="mailto:<?= e($user['email']) ?>"><?= e($user['email']) ?></a></td></tr>
                    <tr><td class="text-muted">Benutzername</td><td><?= e($user['username']) ?></td></tr>
                    <tr><td class="text-muted">User-ID</td><td><?= e($user['userid']) ?></td></tr>
                    <tr><td class="text-muted">Rolle</td><td><?= e($user['role']) ?></td></tr>
                    <tr><td class="text-muted">Status</td><td><span class="badge bg-secondary bg-opacity-10 text-dark"><?= e($user['status']) ?></span></td></tr>
                    <tr><td class="text-muted">Newsletter</td><td><?= e($user['newsletter']) ?></td></tr>
                    <tr><td class="text-muted">Geschützt</td><td><?= $user['protected_user'] ? '<span class="badge bg-danger">Ja</span>' : 'Nein' ?></td></tr>
                    <tr><td class="text-muted">Quelle</td><td><?= e($user['source']) ?></td></tr>
                </table>
            </div>
        </div>
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-clock-history me-2"></i>Weitere Informationen</h6>
                <table class="table table-sm table-borderless mb-0">
                    <tr><td class="text-muted" style="width:140px;">Erstellt</td><td><?= e($user['timestamp']) ?></td></tr>
                    <tr><td class="text-muted">Historie</td><td><small><?= nl2br(e($user['history'])) ?></small></td></tr>
                </table>
            </div>
        </div>
    </div>

    <!-- ── Bestellungen (z2) ──────────────────────────────── -->
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
            <span>
                <i class="bi bi-cart3 me-2"></i>Bestellungen
                <span class="badge bg-primary bg-opacity-10 text-primary ms-2"><?= count($orders) ?></span>
            </span>
            <?php if (!empty($orders)): ?>
            <span class="text-muted small">
                Gesamtbetrag: <strong class="text-dark"><?= number_format($totalAmount, 2, ',', '.') ?> &euro;</strong>
            </span>
            <?php endif; ?>
        </div>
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
    </div>

    <!-- ── Newsletter-Sperren ────────────────────────────────── -->
    <div class="card mt-4">
        <div class="card-header py-3 d-flex justify-content-between align-items-center">
            <span>
                <i class="bi bi-envelope-x me-2"></i>Newsletter-Sperren
                <span class="badge bg-<?= empty($nlEntries) ? 'secondary' : 'danger' ?> bg-opacity-10 text-<?= empty($nlEntries) ? 'secondary' : 'danger' ?> ms-2"><?= count($nlEntries) ?></span>
            </span>
            <?php if (!empty($nlEntries)): ?>
            <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#nlResetModal">
                <i class="bi bi-x-circle me-1"></i>NL-Sperre zurücksetzen
            </button>
            <?php endif; ?>
        </div>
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
                    <td><small><?= e($nl['message']) ?></small></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>
    </div>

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

    <!-- Löschen-Modal -->
    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header border-0">
                    <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle me-2"></i>Benutzer löschen</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Möchten Sie den Benutzer <strong><?= e($user['firstname']) ?> <?= e($user['lastname']) ?></strong> (UID: <?= e($user['uid']) ?>) wirklich unwiderruflich löschen?</p>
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
    <?php
    layoutEnd();
}

// ============================================================
// BENUTZER ERSTELLEN
// ============================================================

function renderCreate(array $data, array $errors, ?array $duplicateWarning = null): void {
    layoutStart('Neuer Benutzer', 'create');
    renderUserForm($data, $errors, 'create', $duplicateWarning);
    layoutEnd();
}

// ============================================================
// BENUTZER BEARBEITEN
// ============================================================

function renderEdit(array $user, array $errors): void {
    layoutStart('Benutzer bearbeiten #' . $user['uid'], 'list');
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
        <p class="mb-2 small">Folgende Benutzer mit gleichem Namen und ähnlicher Adresse existieren bereits:</p>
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
                <td><a href="index.php?action=view&uid=<?= (int)$dup['uid'] ?>" target="_blank" class="btn btn-outline-primary btn-action"><i class="bi bi-eye"></i></a></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="mb-0 small text-muted">Möchten Sie den Benutzer trotzdem anlegen? Dann bestätigen Sie unten.</p>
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
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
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
                        <div class="col-12">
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
                        <div class="col-6 expert-only">
                            <label class="form-label small fw-semibold">Benutzername</label>
                            <input type="text" name="username" class="form-control form-control-sm" value="<?= e($data['username'] ?? '') ?>">
                        </div>
                        <div class="col-6 expert-only">
                            <label class="form-label small fw-semibold">User-ID</label>
                            <input type="text" name="userid" class="form-control form-control-sm" value="<?= e($data['userid'] ?? '') ?>">
                        </div>
                        <div class="col-6 expert-only">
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
                        <div class="col-6 expert-only">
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
                            <label class="form-label small fw-semibold">Passwort <?= $isEdit ? '(leer = unverändert)' : '' ?></label>
                            <input type="password" name="password" class="form-control form-control-sm" autocomplete="new-password">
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
            <button type="submit" class="btn btn-primary px-4" id="submitBtn">
                <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Änderungen speichern' : ($duplicateWarning ? 'Trotzdem anlegen' : 'Benutzer anlegen') ?>
            </button>
        </div>
    </form>

    <script>
    // Live-Validierung: E-Mail-Duplikat
    (function() {
        let emailTimeout, idTimeout, dupTimeout;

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
                        fb.innerHTML = '<span class="text-danger"><i class="bi bi-exclamation-circle"></i> E-Mail bereits vergeben (UID: ' + data.user.uid + ', ' + (data.user.firstname||'') + ' ' + (data.user.lastname||'') + ')</span>';
                        emailField.classList.add('is-invalid');
                    } else {
                        fb.innerHTML = '<span class="text-success"><i class="bi bi-check-circle"></i> E-Mail verfügbar</span>';
                        emailField.classList.remove('is-invalid');
                    }
                }).catch(() => { fb.innerHTML = ''; });
        }

        function checkId(val) {
            const fb = document.getElementById('id_feedback');
            if (!val || val < 1) { fb.innerHTML = ''; return; }
            fetch('index.php?action=check_id&exclude_uid=<?= $excludeUid ?>&id=' + encodeURIComponent(val))
                .then(r => r.json())
                .then(data => {
                    if (data.exists) {
                        fb.innerHTML = '<span class="text-danger"><i class="bi bi-exclamation-circle"></i> ID bereits vergeben (UID: ' + data.user.uid + ')</span>';
                        idField.classList.add('is-invalid');
                    } else {
                        fb.innerHTML = '<span class="text-success"><i class="bi bi-check-circle"></i> ID verfügbar</span>';
                        idField.classList.remove('is-invalid');
                    }
                }).catch(() => { fb.innerHTML = ''; });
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
                        let html = '<div class="alert alert-warning py-2 mb-0"><small><i class="bi bi-exclamation-triangle me-1"></i><strong>Mögliche Duplikate:</strong></small><ul class="mb-0 mt-1" style="font-size:0.82rem;">';
                        data.duplicates.forEach(function(d) {
                            html += '<li>' + (d.firstname||'') + ' ' + (d.lastname||'') + ' — ' + (d.email||'') + ' (UID: ' + d.uid + ') <a href="index.php?action=view&uid=' + d.uid + '" target="_blank">ansehen</a></li>';
                        });
                        html += '</ul></div>';
                        box.innerHTML = html;
                        box.style.display = 'block';
                    } else {
                        box.style.display = 'none';
                    }
                }).catch(() => { box.style.display = 'none'; });
        }
    })();
    </script>
    <?php
}

// ============================================================
// PAGINATION
// ============================================================

function renderPagination(int $current, int $total, string $baseUrl): void {
    if ($total <= 1) return;
    $sep = strpos($baseUrl, '?') !== false ? '&' : '?';
    ?>
    <nav class="mt-4 d-flex justify-content-center">
        <ul class="pagination pagination-sm">
            <li class="page-item <?= $current <= 1 ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= $baseUrl . $sep ?>page=<?= $current - 1 ?>"><i class="bi bi-chevron-left"></i></a>
            </li>
            <?php
            $range = 3;
            $start = max(1, $current - $range);
            $end   = min($total, $current + $range);

            if ($start > 1): ?>
                <li class="page-item"><a class="page-link" href="<?= $baseUrl . $sep ?>page=1">1</a></li>
                <?php if ($start > 2): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
            <?php endif; ?>

            <?php for ($i = $start; $i <= $end; $i++): ?>
                <li class="page-item <?= $i === $current ? 'active' : '' ?>">
                    <a class="page-link" href="<?= $baseUrl . $sep ?>page=<?= $i ?>"><?= $i ?></a>
                </li>
            <?php endfor; ?>

            <?php if ($end < $total): ?>
                <?php if ($end < $total - 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                <li class="page-item"><a class="page-link" href="<?= $baseUrl . $sep ?>page=<?= $total ?>"><?= $total ?></a></li>
            <?php endif; ?>

            <li class="page-item <?= $current >= $total ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= $baseUrl . $sep ?>page=<?= $current + 1 ?>"><i class="bi bi-chevron-right"></i></a>
            </li>
        </ul>
    </nav>
    <div class="text-center text-muted small mt-1">Seite <?= $current ?> von <?= $total ?></div>
    <?php
}
