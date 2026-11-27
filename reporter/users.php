<?php
/**
 * Benutzerverwaltung — App-Nutzer, Rollen und Modulzugänge
 * Nur für Administratoren zugänglich.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';

requireLogin();
if (!isAdmin()) {
    setFlash('danger', 'Zugang verweigert. Nur Administratoren dürfen diesen Bereich nutzen.');
    header('Location: index.php?action=home');
    exit;
}

usersEnsureTable();

function appModules(): array {
    return [
        'mitglieder'      => ['label' => 'Mitglieder',         'icon' => 'bi-people-fill',                'color' => 'primary'],
        'history'         => ['label' => 'Deep-Dive',          'icon' => 'bi-clock-history',              'color' => 'dark'],
        'export'          => ['label' => 'CSV-Export',         'icon' => 'bi-download',                   'color' => 'secondary'],
        'adressdaten'     => ['label' => 'Adressprüfung',      'icon' => 'bi-mailbox2',                   'color' => 'info'],
        'address_database' => ['label' => 'Adressdatenbank',   'icon' => 'bi-database',                   'color' => 'info'],
        'sprechstunde'    => ['label' => 'Sprechstunde',       'icon' => 'bi-chat-dots-fill',             'color' => 'success'],
        'tickets'         => ['label' => 'Tickets',            'icon' => 'bi-ticket-detailed-fill',       'color' => 'danger'],
        'reporting'       => ['label' => 'Reporting',          'icon' => 'bi-bar-chart-line-fill',        'color' => 'warning'],
        'management'      => ['label' => 'Management-Board',   'icon' => 'bi-speedometer2',               'color' => 'success'],
        'fundraisingbox'  => ['label' => 'FundraisingBox',     'icon' => 'bi-cash-coin',                  'color' => 'info'],
        'kis'             => ['label' => 'KIS',                'icon' => 'bi-database-fill',              'color' => 'danger'],
        'bestellungen'    => ['label' => 'Bestellungen',       'icon' => 'bi-cart-fill',                  'color' => 'warning'],
        'bc'              => ['label' => 'BC (Business Central)','icon' => 'bi-address-book',              'color' => 'info'],
        'newsletter'      => ['label' => 'Newsletter-Analyse', 'icon' => 'bi-envelope-open-fill',         'color' => 'danger'],
        'epaper'          => ['label' => 'ePaper',             'icon' => 'bi-file-earmark-richtext-fill', 'color' => 'danger'],
        'sync_report'     => ['label' => 'Sync-Report',        'icon' => 'bi-arrow-repeat',               'color' => 'primary'],
        'mailer'          => ['label' => 'Mailer',             'icon' => 'bi-envelope-fill',              'color' => 'primary'],
        'veranstaltungen' => ['label' => 'Veranstaltungen', 'icon' => 'bi-calendar-event', 'color' => 'primary'],
        'adapter_services' => ['label' => 'Adapter-Services', 'icon' => 'bi-plug', 'color' => 'primary'],
        'restful_services' => ['label' => 'RESTful Services', 'icon' => 'bi-arrow-down-up', 'color' => 'success'],
        'restful_services' => ['label' => 'RESTful Services', 'icon' => 'bi-arrow-down-up', 'color' => 'success'],
        'ssl'             => ['label' => 'SSL-Monitor',        'icon' => 'bi-shield-lock-fill',           'color' => 'success'],
        'tests'           => ['label' => 'Tests',              'icon' => 'bi-check2-square',              'color' => 'secondary'],
        'ct'              => ['label' => 'CT',                 'icon' => 'bi-clipboard2-pulse',           'color' => 'success'],
        'logs'            => ['label' => 'Logs',               'icon' => 'bi-terminal-fill',              'color' => 'dark'],
        'development'     => ['label' => 'Development',        'icon' => 'bi-kanban',                     'color' => 'primary'],
        'dokumentation'   => ['label' => 'Dokumentation',      'icon' => 'bi-journal-richtext',           'color' => 'secondary'],
    ];
}

$action = $_GET['action'] ?? 'list';
switch ($action) {
    case 'create':           handleUserCreate();    break;
    case 'store':            handleUserStore();     break;
    case 'edit':             handleUserEdit();      break;
    case 'update':           handleUserUpdate();    break;
    case 'delete':           handleUserDelete();    break;
    case 'send_credentials': handleUserSendCreds(); break;
    case 'unlock_user':      handleUserUnlock();    break;
    default:                 handleUserList();
}

// ============================================================
// DB SETUP
// ============================================================

function usersEnsureTable(): void {
    $db = getDb();
    $db->exec("CREATE TABLE IF NOT EXISTS backend_user (
        id                       INT AUTO_INCREMENT PRIMARY KEY,
        username                 VARCHAR(100) NOT NULL UNIQUE,
        password                 VARCHAR(255) NOT NULL,
        email                    VARCHAR(255) NOT NULL,
        firstname                VARCHAR(100) DEFAULT '',
        lastname                 VARCHAR(100) DEFAULT '',
        role                     ENUM('admin','user') NOT NULL DEFAULT 'user',
        modules                  TEXT,
        is_active                TINYINT(1) NOT NULL DEFAULT 1,
        show_plaintext_passwords TINYINT(1) NOT NULL DEFAULT 0,
        no_delete                TINYINT(1) NOT NULL DEFAULT 0,
        last_login               DATETIME,
        created_at               TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at               TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("ALTER TABLE backend_user MODIFY role ENUM('admin','user','besteller') NOT NULL DEFAULT 'user'");
    // Migration: add column if table was created before this feature
    $cols = $db->query("SHOW COLUMNS FROM backend_user LIKE 'show_plaintext_passwords'")->fetchAll();
    if (empty($cols)) {
        $db->exec("ALTER TABLE backend_user ADD COLUMN show_plaintext_passwords TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active");
    }
    $cols2 = $db->query("SHOW COLUMNS FROM backend_user LIKE 'no_delete'")->fetchAll();
    if (empty($cols2)) {
        $db->exec("ALTER TABLE backend_user ADD COLUMN no_delete TINYINT(1) NOT NULL DEFAULT 0 AFTER show_plaintext_passwords");
    }
    $cols3 = $db->query("SHOW COLUMNS FROM backend_user LIKE 'language'")->fetchAll();
    if (empty($cols3)) {
        $db->exec("ALTER TABLE backend_user ADD COLUMN language VARCHAR(5) NOT NULL DEFAULT 'de' AFTER no_delete");
    }
    $cols4 = $db->query("SHOW COLUMNS FROM backend_user LIKE 'show_all_attributes'")->fetchAll();
    if (empty($cols4)) {
        $db->exec("ALTER TABLE backend_user ADD COLUMN show_all_attributes TINYINT(1) NOT NULL DEFAULT 0 AFTER language");
    }
    $cols5 = $db->query("SHOW COLUMNS FROM backend_user LIKE 'show_development'")->fetchAll();
    if (empty($cols5)) {
        $db->exec("ALTER TABLE backend_user ADD COLUMN show_development TINYINT(1) NOT NULL DEFAULT 0 AFTER show_all_attributes");
    }
}

// ============================================================
// HELPERS
// ============================================================

function generatePassword(int $length = 12): string {
    $lower   = 'abcdefghijkmnpqrstuvwxyz';
    $upper   = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $digits  = '23456789';
    $special = '!@#$%&*';
    $all     = $lower . $upper . $digits . $special;
    $pw      = $lower[random_int(0, strlen($lower) - 1)]
             . $upper[random_int(0, strlen($upper) - 1)]
             . $digits[random_int(0, strlen($digits) - 1)]
             . $special[random_int(0, strlen($special) - 1)];
    for ($i = 4; $i < $length; $i++) {
        $pw .= $all[random_int(0, strlen($all) - 1)];
    }
    $arr = str_split($pw);
    shuffle($arr);
    return implode('', $arr);
}

function buildPermissionsEmail(array $user, array $oldPerm, array $newPerm): string {
    $name     = htmlspecialchars(trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')) ?: $user['username']);
    $baseUrl  = 'http://app01-live/reporter';
    $allMods  = appModules();

    $roleLabels = ['admin' => 'Administrator', 'user' => 'Benutzer', 'besteller' => 'Besteller'];
    $yn         = fn(bool $v) => $v ? 'Ja' : 'Nein';

    // Zeilen für die Änderungstabelle
    $rows = '';
    $addRow = function(string $label, string $old, string $new) use (&$rows) {
        $changed = $old !== $new;
        $bg      = $changed ? '#fefce8' : '#ffffff';
        $mark    = $changed ? ' <span style="color:#b45309;font-size:11px;">&#x25B6; geändert</span>' : '';
        $rows   .= "<tr style=\"background:{$bg};\">
          <td style=\"padding:8px 14px;font-weight:600;border:1px solid #e2e8f0;width:38%;\">{$label}{$mark}</td>
          <td style=\"padding:8px 14px;border:1px solid #e2e8f0;color:#6b7280;text-decoration:" . ($changed ? 'line-through' : 'none') . ";\">{$old}</td>
          <td style=\"padding:8px 14px;border:1px solid #e2e8f0;font-weight:" . ($changed ? '600' : 'normal') . ";\">{$new}</td>
        </tr>";
    };

    $addRow('Rolle',  $roleLabels[$oldPerm['role']] ?? $oldPerm['role'],  $roleLabels[$newPerm['role']] ?? $newPerm['role']);
    $addRow('Zugang', $yn($oldPerm['is_active']), $yn($newPerm['is_active']));

    // Module-Liste aufbauen
    $modLabel = function(array $mods) use ($allMods): string {
        if (empty($mods)) return '–';
        $labels = array_map(fn($k) => $allMods[$k]['label'] ?? $k, $mods);
        return implode(', ', $labels);
    };
    $addRow('Module', $modLabel($oldPerm['modules']), $modLabel($newPerm['modules']));

    $moduleList = '';
    if ($newPerm['role'] === 'admin') {
        $moduleList = '<p style="margin:16px 0 4px;font-size:13px;color:#374151;">Als <strong>Administrator</strong> haben Sie Zugang zu allen Bereichen.</p>';
    } elseif ($newPerm['role'] === 'besteller') {
        $moduleList = '<p style="margin:16px 0 4px;font-size:13px;color:#374151;">Als <strong>Besteller</strong> ist nur die manuelle Bestellung freigeschaltet.</p>';
    } else {
        $items = '';
        foreach ($allMods as $key => $def) {
            $has   = in_array($key, $newPerm['modules']);
            $color = $has ? '#16a34a' : '#9ca3af';
            $icon  = $has ? '&#10003;' : '&#10007;';
            $items .= "<li style=\"padding:3px 0;color:{$color};\">{$icon}&nbsp;&nbsp;" . htmlspecialchars($def['label']) . "</li>";
        }
        $moduleList = "<p style=\"margin:16px 0 6px;font-size:13px;color:#374151;\"><strong>Ihre aktuellen Berechtigungen:</strong></p>
            <ul style=\"list-style:none;margin:0;padding:0;font-size:13px;\">{$items}</ul>";
    }

    return <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#f5f5f5;margin:0;padding:20px;">
<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,0.10);">
  <div style="background:#1e40af;padding:24px;">
    <h2 style="color:#fff;margin:0;font-size:20px;">Admin-Backend — Berechtigungen geändert</h2>
    <p style="color:#bfdbfe;margin:6px 0 0;font-size:13px;">Deutsche Herzstiftung e.V.</p>
  </div>
  <div style="padding:28px;">
    <p style="margin:0 0 16px;">Guten Tag <strong>{$name}</strong>,</p>
    <p style="margin:0 0 20px;color:#374151;">Ihre Berechtigungen im DHS Admin-Backend wurden aktualisiert.</p>
    <table style="border-collapse:collapse;width:100%;margin-bottom:8px;font-size:14px;">
      <thead>
        <tr style="background:#f1f5f9;">
          <th style="padding:8px 14px;border:1px solid #e2e8f0;text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#64748b;">Bereich</th>
          <th style="padding:8px 14px;border:1px solid #e2e8f0;text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#64748b;">Vorher</th>
          <th style="padding:8px 14px;border:1px solid #e2e8f0;text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#64748b;">Jetzt</th>
        </tr>
      </thead>
      <tbody>{$rows}</tbody>
    </table>
    {$moduleList}
    <p style="margin:24px 0 0;">
      <a href="{$baseUrl}" style="display:inline-block;background:#1e40af;color:#fff;padding:11px 22px;border-radius:7px;text-decoration:none;font-weight:600;">Zum Admin-Backend →</a>
    </p>
  </div>
  <div style="background:#f1f5f9;padding:14px 28px;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;">
    Deutsche Herzstiftung e.V. &bull; Admin-Backend &bull; Diese E-Mail wurde automatisch generiert.
  </div>
</div>
</body>
</html>
HTML;
}

function buildCredentialsEmail(array $user, string $password, string $token = ''): string {
    $name     = htmlspecialchars(trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')) ?: $user['username']);
    $username = htmlspecialchars($user['username']);
    $pw       = htmlspecialchars($password);
    $baseUrl  = 'http://app01-live/reporter';
    $loginUrl = $token !== ''
        ? $baseUrl . '/index.php?action=autologin&token=' . urlencode($token)
        : $baseUrl;

    $note = $token === ''
        ? '<p style="margin:20px 0 0;font-size:13px;color:#6b7280;">Bitte ändern Sie Ihr Passwort nach der ersten Anmeldung.</p>'
        : '';

    return <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#f5f5f5;margin:0;padding:20px;">
<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,0.10);">
  <div style="background:#1e40af;padding:24px;">
    <h2 style="color:#fff;margin:0;font-size:20px;">Admin-Backend — Zugangsdaten</h2>
    <p style="color:#bfdbfe;margin:6px 0 0;font-size:13px;">Deutsche Herzstiftung e.V.</p>
  </div>
  <div style="padding:28px;">
    <p style="margin:0 0 16px;">Guten Tag <strong>{$name}</strong>,</p>
    <p style="margin:0 0 20px;color:#374151;">hier sind Ihre Zugangsdaten für das DHS Admin-Backend:</p>
    <table style="border-collapse:collapse;width:100%;margin-bottom:24px;font-size:15px;">
      <tr>
        <td style="padding:10px 14px;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;width:40%;">Benutzername</td>
        <td style="padding:10px 14px;border:1px solid #e2e8f0;font-family:monospace;background:#fff;">{$username}</td>
      </tr>
      <tr>
        <td style="padding:10px 14px;background:#f8fafc;font-weight:600;border:1px solid #e2e8f0;">Passwort</td>
        <td style="padding:10px 14px;border:1px solid #e2e8f0;font-family:monospace;background:#fff;">{$pw}</td>
      </tr>
    </table>
    <p>
      <a href="{$loginUrl}" style="display:inline-block;background:#1e40af;color:#fff;padding:11px 22px;border-radius:7px;text-decoration:none;font-weight:600;">Direkt anmelden →</a>
    </p>
    {$note}
  </div>
  <div style="background:#f1f5f9;padding:14px 28px;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;">
    Deutsche Herzstiftung e.V. &bull; Admin-Backend &bull; Diese E-Mail wurde automatisch generiert.
  </div>
</div>
</body>
</html>
HTML;
}

function validateUserForm(array $post, bool $isEdit = false, int $editId = 0): array {
    $errors = [];
    $db     = getDb();

    $username = trim($post['username'] ?? '');
    if (strlen($username) < 3 || strlen($username) > 50) {
        $errors[] = 'Benutzername muss 3–50 Zeichen lang sein.';
    } elseif (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
        $errors[] = 'Benutzername darf nur Buchstaben, Zahlen, _ und - enthalten.';
    } elseif ($username === env('ADMIN_USER')) {
        $errors[] = 'Dieser Benutzername ist reserviert.';
    } else {
        $stmt = $db->prepare("SELECT id FROM backend_user WHERE username = :u AND id != :id LIMIT 1");
        $stmt->execute([':u' => $username, ':id' => $editId]);
        if ($stmt->fetch()) { $errors[] = 'Benutzername ist bereits vergeben.'; }
    }

    $email = trim($post['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Keine gültige E-Mail-Adresse.';
    }

    $password = $post['password'] ?? '';
    if (!$isEdit && strlen($password) < 6) {
        $errors[] = 'Passwort muss mindestens 6 Zeichen lang sein.';
    } elseif ($isEdit && $password !== '' && strlen($password) < 6) {
        $errors[] = 'Neues Passwort muss mindestens 6 Zeichen lang sein.';
    }

    $role = $post['role'] ?? '';
    if (!in_array($role, ['admin', 'user', 'besteller'], true)) { $errors[] = 'Ungültige Rolle.'; }

    return $errors;
}

function extractModules(array $post): array {
    $valid   = array_keys(appModules());
    $modules = $post['modules'] ?? [];
    if (!is_array($modules)) $modules = [];
    return array_values(array_filter($modules, fn($m) => in_array($m, $valid)));
}

// ============================================================
// HANDLER
// ============================================================

function handleUserList(): void {
    $db = getDb();
    ensureLoginBruteProtection($db);

    $users = $db->query("
        SELECT u.*, ll.locked_until, ll.level AS lockout_level
        FROM backend_user u
        LEFT JOIN login_lockouts ll ON ll.username = u.username AND ll.locked_until > NOW()
        ORDER BY u.created_at DESC
    ")->fetchAll();

    // Active lockouts for non-backend users (e.g. env admin)
    $knownNames  = array_column($users, 'username');
    $allLockouts = $db->query("SELECT * FROM login_lockouts WHERE locked_until > NOW() ORDER BY locked_until DESC")->fetchAll();
    $extraLocks  = array_filter($allLockouts, fn($l) => !in_array($l['username'], $knownNames, true));

    renderUserList($users, array_values($extraLocks));
}

function handleUserUnlock(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $username = trim($_POST['username'] ?? '');
    if ($username !== '') {
        try {
            clearLoginLockout(getDb(), $username);
            setFlash('success', 'Zugangssperre für «' . e($username) . '» wurde aufgehoben.');
        } catch (\PDOException $e) {
            setFlash('danger', 'Fehler beim Aufheben der Sperre.');
        }
    }
    header('Location: users.php');
    exit;
}

function handleUserCreate(): void {
    renderUserForm();
}

function handleUserStore(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $post   = $_POST;
    $errors = validateUserForm($post);

    if ($errors) {
        foreach ($errors as $e) { setFlash('danger', $e); }
        renderUserForm(null, $post);
        return;
    }

    $modules     = extractModules($post);
    $role        = $post['role'];
    $hash        = password_hash($post['password'], PASSWORD_BCRYPT);
    $active      = isset($post['is_active']) ? 1 : 0;
    $showPw      = isset($post['show_plaintext_passwords']) ? 1 : 0;
    $noDelete    = isset($post['no_delete']) ? 1 : 0;
    $showAllAttr = isset($post['show_all_attributes']) ? 1 : 0;
    $showDevelopment = isset($post['show_development']) ? 1 : 0;
    $modJson     = $role === 'admin' ? json_encode(array_keys(appModules())) : json_encode($modules);
    $validLangs  = ['de', 'en', 'fr', 'pt', 'es', 'hes'];
    $language    = in_array($post['language'] ?? 'de', $validLangs, true) ? $post['language'] : 'de';

    getDb()->prepare("INSERT INTO backend_user (username,password,email,firstname,lastname,role,modules,is_active,show_plaintext_passwords,no_delete,language,show_all_attributes,show_development) VALUES (:u,:p,:e,:f,:l,:r,:m,:a,:s,:nd,:lang,:saa,:sd)")
           ->execute([
               ':u'    => trim($post['username']),
               ':p'    => $hash,
               ':e'    => trim($post['email']),
               ':f'    => trim($post['firstname'] ?? ''),
               ':l'    => trim($post['lastname'] ?? ''),
               ':r'    => $role,
               ':m'    => $modJson,
               ':a'    => $active,
               ':s'    => $showPw,
               ':nd'   => $noDelete,
               ':lang' => $language,
               ':saa'  => $showAllAttr,
               ':sd'   => $showDevelopment,
           ]);

    setFlash('success', 'Benutzer «' . e(trim($post['username'])) . '» wurde angelegt.');
    header('Location: users.php');
    exit;
}

function handleUserEdit(): void {
    $id   = (int)($_GET['id'] ?? 0);
    $db   = getDb();
    $stmt = $db->prepare("SELECT * FROM backend_user WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $user = $stmt->fetch();

    if (!$user) { setFlash('danger', 'Benutzer nicht gefunden.'); header('Location: users.php'); exit; }
    renderUserForm($user);
}

function handleUserUpdate(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id     = (int)($_POST['id'] ?? 0);
    $post   = $_POST;
    $errors = validateUserForm($post, true, $id);

    $db = getDb();

    if ($errors) {
        foreach ($errors as $e) { setFlash('danger', $e); }
        $stmt = $db->prepare("SELECT * FROM backend_user WHERE id = :id");
        $stmt->execute([':id' => $id]);
        renderUserForm($stmt->fetch() ?: null, $post);
        return;
    }

    // Zustand VOR dem Update laden (für Vergleich)
    $stmt = $db->prepare("SELECT * FROM backend_user WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $before = $stmt->fetch();

    $modules     = extractModules($post);
    $role        = $post['role'];
    $active      = isset($post['is_active']) ? 1 : 0;
    $showPw      = isset($post['show_plaintext_passwords']) ? 1 : 0;
    $noDelete    = isset($post['no_delete']) ? 1 : 0;
    $showAllAttr = isset($post['show_all_attributes']) ? 1 : 0;
    $showDevelopment = isset($post['show_development']) ? 1 : 0;
    $modJson     = $role === 'admin' ? json_encode(array_keys(appModules())) : json_encode($modules);
    $validLangs  = ['de', 'en', 'fr', 'pt', 'es', 'hes'];
    $language    = in_array($post['language'] ?? 'de', $validLangs, true) ? $post['language'] : 'de';

    $fields  = ['username=:u','email=:e','firstname=:f','lastname=:l','role=:r','modules=:m','is_active=:a','show_plaintext_passwords=:s','no_delete=:nd','language=:lang','show_all_attributes=:saa','show_development=:sd','updated_at=NOW()'];
    $params  = [':u'=>trim($post['username']),':e'=>trim($post['email']),':f'=>trim($post['firstname']??''),
                ':l'=>trim($post['lastname']??''),':r'=>$role,':m'=>$modJson,':a'=>$active,':s'=>$showPw,
                ':nd'=>$noDelete,':lang'=>$language,':saa'=>$showAllAttr,':sd'=>$showDevelopment,':id'=>$id];

    if ($post['password'] !== '') {
        $fields[]     = 'password=:p';
        $params[':p'] = password_hash($post['password'], PASSWORD_BCRYPT);
    }

    $db->prepare("UPDATE backend_user SET " . implode(',', $fields) . " WHERE id=:id")->execute($params);

    // Berechtigungsänderung erkennen und Mail senden
    if ($before) {
        $oldMods = json_decode($before['modules'] ?? '[]', true) ?: [];
        sort($oldMods);
        $newMods = $role === 'admin' ? array_keys(appModules()) : $modules;
        sort($newMods);

        $oldPerm = ['role' => $before['role'], 'is_active' => (bool)$before['is_active'], 'modules' => $oldMods];
        $newPerm = ['role' => $role,           'is_active' => (bool)$active,              'modules' => $newMods];

        $permChanged = $oldPerm['role']      !== $newPerm['role']
                    || $oldPerm['is_active'] !== $newPerm['is_active']
                    || $oldMods              !== $newMods;

        $email = trim($post['email']);
        if ($permChanged && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                $mailer  = new SmtpMailer();
                $html    = buildPermissionsEmail(
                    ['firstname' => trim($post['firstname'] ?? ''), 'lastname' => trim($post['lastname'] ?? ''), 'username' => trim($post['username'])],
                    $oldPerm,
                    $newPerm
                );
                $permSubj = 'Ihre Berechtigungen wurden aktualisiert — Admin-Backend';
                $mailer->send($email, $permSubj, $html);
                logMailerEntry(getDb(), $email, $permSubj, $html, $mailer->getSmtpLogText(),
                    'users/updatePermissions | ' . ($_SESSION['admin_user'] ?? 'admin'));
            } catch (Throwable) {
                // Mail-Fehler darf Update nicht blockieren
            }
        }
    }

    // Wenn der Admin sein eigenes Profil bearbeitet, Session-Werte aktualisieren
    if (trim($post['username']) === ($_SESSION['admin_user'] ?? '')) {
        $_SESSION['lang']                = $language;
        $_SESSION['show_all_attributes'] = $showAllAttr;
        $_SESSION['show_development']     = $showDevelopment;
    }

    setFlash('success', 'Benutzer wurde aktualisiert.');
    header('Location: users.php');
    exit;
}

function handleUserDelete(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $id = (int)($_POST['id'] ?? 0);
    getDb()->prepare("DELETE FROM backend_user WHERE id = :id")->execute([':id' => $id]);
    setFlash('success', 'Benutzer wurde gelöscht.');
    header('Location: users.php');
    exit;
}

function handleUserSendCreds(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id   = (int)($_POST['id'] ?? 0);
    $db   = getDb();
    $stmt = $db->prepare("SELECT * FROM backend_user WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $user = $stmt->fetch();

    if (!$user) { setFlash('danger', 'Benutzer nicht gefunden.'); header('Location: users.php'); exit; }

    $plain = generatePassword();
    $hash  = password_hash($plain, PASSWORD_BCRYPT);
    $db->prepare("UPDATE backend_user SET password=:p, updated_at=NOW() WHERE id=:id")
       ->execute([':p' => $hash, ':id' => $id]);

    $token = bin2hex(random_bytes(32));
    ensureAutoLoginTokenSchema($db);
    $db->prepare("INSERT INTO backend_autologin_tokens (user_id, token, expires_at) VALUES (:uid, :tok, DATE_ADD(NOW(), INTERVAL 24 HOUR))")
       ->execute([':uid' => $user['id'], ':tok' => $token]);

    $mailer  = new SmtpMailer();
    $html    = buildCredentialsEmail($user, $plain, $token);
    $subject = 'Ihre Zugangsdaten — Admin-Backend';
    $ok      = $mailer->send($user['email'], $subject, $html);
    logMailerEntry($db, $user['email'], $subject, $html, $mailer->getSmtpLogText(),
        'users/sendCredentials | ' . ($_SESSION['admin_user'] ?? 'admin'));

    setFlash($ok ? 'success' : 'danger',
        $ok ? 'Zugangsdaten wurden an ' . e($user['email']) . ' gesendet.' : 'E-Mail konnte nicht zugestellt werden. Passwort wurde trotzdem gesetzt.');
    header('Location: users.php');
    exit;
}

// ============================================================
// VIEWS
// ============================================================

function renderUserList(array $users, array $extraLocks = []): void {
    layoutStart('Benutzerverwaltung', 'users', 'users');
    $csrf = csrfToken();

    // Extra-Sperren (z.B. env-Admin) als Warnung oben anzeigen
    foreach ($extraLocks as $lock): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 py-2 mb-3" role="alert">
        <i class="bi bi-shield-lock-fill"></i>
        <span>
            Benutzer <strong><?= e($lock['username']) ?></strong> ist gesperrt bis
            <strong><?= date('d.m.Y H:i', strtotime($lock['locked_until'])) ?> Uhr</strong>
            (Stufe <?= (int)$lock['level'] ?>).
        </span>
        <form method="POST" action="users.php?action=unlock_user" class="ms-auto d-inline">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="username"   value="<?= e($lock['username']) ?>">
            <button type="submit" class="btn btn-sm btn-danger">
                <i class="bi bi-lock-fill me-1"></i>Sperre aufheben
            </button>
        </form>
    </div>
    <?php endforeach; ?>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <p class="text-muted mb-0"><?= count($users) ?> Benutzer</p>
        <a href="users.php?action=create" class="btn btn-primary btn-sm">
            <i class="bi bi-person-plus me-1"></i>Neuer Benutzer
        </a>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Benutzer</th>
                        <th>E-Mail</th>
                        <th>Rolle</th>
                        <th>Module</th>
                        <th>Letzter Login</th>
                        <th>Status</th>
                        <th title="Passwörter im Klartext"><i class="bi bi-eye-slash"></i></th>
                        <th class="pe-3 text-end">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $envAdminName = env('ADMIN_USER');
                $isEnvAdmin   = ($_SESSION['admin_user'] ?? '') === $envAdminName;
                ?>
                <?php if ($isEnvAdmin): ?>
                    <tr class="table-secondary">
                        <td class="ps-3">
                            <div class="fw-semibold"><?= e($envAdminName) ?></div>
                            <small class="text-muted">System-Administrator</small>
                        </td>
                        <td><small class="text-muted">aus .env</small></td>
                        <td><span class="badge bg-danger">Admin</span> <span class="badge bg-secondary ms-1">System</span></td>
                        <td><span class="text-muted small"><i class="bi bi-infinity me-1"></i>Alle</span></td>
                        <td class="text-muted small">—</td>
                        <td><span class="badge bg-success bg-opacity-75">Aktiv</span></td>
                        <td class="text-center">—</td>
                        <td class="pe-3 text-end text-muted small"><i class="bi bi-lock me-1"></i>schreibgeschützt</td>
                    </tr>
                <?php endif; ?>
                <?php if (empty($users)): ?>
                    <tr><td colspan="7" class="text-center text-muted py-5">Noch keine Benutzer angelegt.</td></tr>
                <?php else: ?>
                    <?php foreach ($users as $u): ?>
                    <tr>
                        <td class="ps-3">
                            <div class="fw-semibold"><?= e($u['username']) ?></div>
                            <?php $fullName = trim($u['firstname'] . ' ' . $u['lastname']); ?>
                            <?php if ($fullName): ?><small class="text-muted"><?= e($fullName) ?></small><?php endif; ?>
                        </td>
                        <td><small><?= e($u['email']) ?></small></td>
                        <td>
                            <?php if ($u['role'] === 'admin'): ?>
                                <span class="badge bg-danger">Admin</span>
                            <?php elseif ($u['role'] === 'besteller'): ?>
                                <span class="badge bg-success">Besteller</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">User</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($u['role'] === 'admin'): ?>
                                <span class="text-muted small"><i class="bi bi-infinity me-1"></i>Alle</span>
                            <?php elseif ($u['role'] === 'besteller'): ?>
                                <span class="text-muted small"><i class="bi bi-bag-check me-1"></i>Nur Bestellseite</span>
                            <?php else: ?>
                                <?php $mods = json_decode($u['modules'] ?? '[]', true) ?: []; ?>
                                <?php foreach ($mods as $m): ?>
                                    <?php $def = appModules()[$m] ?? null; ?>
                                    <?php if ($def): ?>
                                    <span class="badge bg-<?= $def['color'] ?> bg-opacity-75 me-1"><?= $def['label'] ?></span>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <?php if (empty($mods)): ?><span class="text-muted small">—</span><?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td class="text-muted small">
                            <?= $u['last_login'] ? date('d.m.Y H:i', strtotime($u['last_login'])) : '—' ?>
                        </td>
                        <td>
                            <?php if ($u['is_active']): ?>
                                <span class="badge bg-success bg-opacity-75">Aktiv</span>
                            <?php else: ?>
                                <span class="badge bg-danger bg-opacity-75">Inaktiv</span>
                            <?php endif; ?>
                            <?php if (!empty($u['locked_until'])): ?>
                                <?php $lvl = (int)($u['lockout_level'] ?? 1); ?>
                                <span class="badge bg-danger ms-1"
                                      title="Gesperrt bis <?= date('d.m.Y H:i', strtotime($u['locked_until'])) ?> Uhr (Stufe <?= $lvl ?>)">
                                    <i class="bi bi-lock-fill"></i>
                                    <?= $lvl >= 2 ? '24h' : '5min' ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <?php if ($u['show_plaintext_passwords']): ?>
                                <i class="bi bi-eye text-warning" title="Passwörter im Klartext aktiviert"></i>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="pe-3 text-end">
                            <a href="users.php?action=edit&id=<?= (int)$u['id'] ?>" class="btn btn-outline-primary btn-sm btn-action" title="Bearbeiten">
                                <i class="bi bi-pencil"></i>
                            </a>

                            <!-- Sperre aufheben (nur wenn gesperrt) -->
                            <?php if (!empty($u['locked_until'])): ?>
                            <form method="POST" action="users.php?action=unlock_user" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="username"   value="<?= e($u['username']) ?>">
                                <button type="submit" class="btn btn-warning btn-sm btn-action" title="Sperre aufheben">
                                    <i class="bi bi-lock-fill"></i>
                                </button>
                            </form>
                            <?php endif; ?>

                            <!-- Zugangsdaten senden -->
                            <form method="POST" action="users.php?action=send_credentials" class="d-inline"
                                  onsubmit="return confirm('Neues Passwort generieren und an <?= e(addslashes($u['email'])) ?> senden?')">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button type="submit" class="btn btn-outline-success btn-sm btn-action" title="Zugangsdaten senden">
                                    <i class="bi bi-envelope-arrow-up"></i>
                                </button>
                            </form>

                            <!-- Löschen -->
                            <form method="POST" action="users.php?action=delete" class="d-inline"
                                  onsubmit="return confirm('Benutzer «<?= e(addslashes($u['username'])) ?>» wirklich löschen?')">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm btn-action" title="Löschen">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    layoutEnd();
}

function renderUserForm(?array $user = null, ?array $post = null): void {
    $isEdit  = $user !== null;
    $csrf    = csrfToken();
    $title   = $isEdit ? 'Benutzer bearbeiten' : 'Neuer Benutzer';
    $val     = $post ?? $user ?? [];
    $modules = appModules();

    $selModules = [];
    if (isset($val['modules'])) {
        if (is_string($val['modules'])) {
            $selModules = json_decode($val['modules'], true) ?: [];
        } elseif (is_array($val['modules'])) {
            $selModules = $val['modules'];
        }
    }

    layoutStart($title, 'users', 'users');
    ?>
    <nav class="mb-3">
        <ol class="breadcrumb small">
            <li class="breadcrumb-item"><a href="users.php">Benutzerverwaltung</a></li>
            <li class="breadcrumb-item active"><?= e($title) ?></li>
        </ol>
    </nav>

    <form method="POST" action="users.php?action=<?= $isEdit ? 'update' : 'store' ?>">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <?php if ($isEdit): ?>
        <input type="hidden" name="id" value="<?= (int)$user['id'] ?>">
        <?php endif; ?>

        <div class="row g-4">
            <!-- Linke Spalte: Stammdaten -->
            <div class="col-lg-7">
                <div class="form-section">
                    <h6><i class="bi bi-person me-2"></i>Stammdaten</h6>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Benutzername <span class="text-danger">*</span></label>
                            <input type="text" name="username" class="form-control" required
                                   value="<?= e($val['username'] ?? '') ?>"
                                   pattern="[a-zA-Z0-9_\-]{3,50}" title="3–50 Zeichen, nur a-z A-Z 0-9 _ -"
                                   <?= $isEdit ? 'readonly' : '' ?>>
                            <?php if ($isEdit): ?>
                            <div class="form-text">Benutzername kann nicht geändert werden.</div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">E-Mail <span class="text-danger">*</span></label>
                            <input type="email" name="email" class="form-control" required value="<?= e($val['email'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Vorname</label>
                            <input type="text" name="firstname" class="form-control" value="<?= e($val['firstname'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Nachname</label>
                            <input type="text" name="lastname" class="form-control" value="<?= e($val['lastname'] ?? '') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">
                                Passwort <?= $isEdit ? '' : '<span class="text-danger">*</span>' ?>
                            </label>
                            <div class="input-group">
                                <input type="text" name="password" id="passwordField" class="form-control font-monospace"
                                       placeholder="<?= $isEdit ? 'Leer lassen = unverändertes Passwort' : 'Min. 6 Zeichen' ?>"
                                       <?= $isEdit ? '' : 'required' ?>>
                                <button type="button" class="btn btn-outline-secondary" onclick="generatePw()">
                                    <i class="bi bi-shuffle me-1"></i>Generieren
                                </button>
                            </div>
                            <?php if ($isEdit): ?>
                            <div class="form-text">Leer lassen, um das bestehende Passwort zu behalten.</div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Rolle <span class="text-danger">*</span></label>
                            <select name="role" id="roleSelect" class="form-select" required onchange="toggleModules()">
                                <option value="user" <?= ($val['role'] ?? 'user') === 'user' ? 'selected' : '' ?>>Benutzer</option>
                                <option value="besteller" <?= ($val['role'] ?? '') === 'besteller' ? 'selected' : '' ?>>Besteller</option>
                                <option value="admin" <?= ($val['role'] ?? '') === 'admin' ? 'selected' : '' ?>>Administrator</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold"><?= t('users.language') ?></label>
                            <select name="language" class="form-select">
                                <?php foreach (['de', 'en', 'fr', 'pt', 'es', 'hes'] as $lCode): ?>
                                <option value="<?= $lCode ?>" <?= ($val['language'] ?? 'de') === $lCode ? 'selected' : '' ?>>
                                    <?= e(t('users.lang.' . $lCode)) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Benutzerflags</label>
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th style="width:90px">An/Aus</th><th>Flag</th></tr></thead>
                                <tbody>
                                <?php foreach ([
                                    ['name' => 'is_active', 'id' => 'isActive', 'label' => 'Aktiv', 'default' => 1],
                                    ['name' => 'show_plaintext_passwords', 'id' => 'showPw', 'label' => 'Passwörter im Klartext', 'default' => 0],
                                    ['name' => 'no_delete', 'id' => 'noDelete', 'label' => 'Löschen ausblenden', 'default' => 0],
                                    ['name' => 'show_all_attributes', 'id' => 'showAllAttr', 'label' => 'Alle Attribute zeigen', 'default' => 0],
                                    ['name' => 'show_development', 'id' => 'showDevelopment', 'label' => 'Development-Hinweise anzeigen', 'default' => 0],
                                ] as $flag): ?>
                                <tr><td><div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="<?= $flag['name'] ?>" id="<?= $flag['id'] ?>" value="1" <?= ($val[$flag['name']] ?? $flag['default']) ? 'checked' : '' ?>></div></td><td><label class="form-check-label fw-semibold" for="<?= $flag['id'] ?>"><?= e($flag['label']) ?></label></td></tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Rechte Spalte: Module -->
            <div class="col-lg-5">
                <div class="form-section" id="modulesSection">
                    <h6><i class="bi bi-grid me-2"></i>Modul-Zugänge</h6>
                    <div id="adminNote" class="alert alert-info small mb-3 d-none">
                        <i class="bi bi-infinity me-1"></i>
                        Administratoren haben automatisch Zugang zu allen Modulen.
                    </div>
                    <div id="bestellerNote" class="alert alert-success small mb-3 d-none">
                        <i class="bi bi-bag-check me-1"></i>
                        Besteller haben ausschließlich Zugriff auf die manuelle Bestellung.
                    </div>
                    <div id="moduleCheckboxes">
                        <?php foreach ($modules as $key => $def): ?>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="modules[]"
                                   id="mod_<?= $key ?>" value="<?= $key ?>"
                                   <?= in_array($key, $selModules) ? 'checked' : '' ?>>
                            <label class="form-check-label d-flex align-items-center gap-2" for="mod_<?= $key ?>">
                                <span class="badge bg-<?= $def['color'] ?> p-2 rounded">
                                    <i class="bi <?= $def['icon'] ?> fs-6"></i>
                                </span>
                                <span class="fw-semibold"><?= $def['label'] ?></span>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── Navigation-Vorschau ─────────────────────────────────────────── -->
        <div class="form-section mt-4">
            <h6 class="mb-1"><i class="bi bi-layout-sidebar me-2"></i>Navigation-Vorschau</h6>
            <p class="text-muted small mb-3">Zeigt die linke Sidebar exakt so, wie dieser Benutzer sie nach dem Login sieht. Aktualisiert sich live mit den Berechtigungen oben.</p>
            <div id="navPreview" style="
                width:240px;background:#f8f9fb;border:1px solid #e2e8f0;border-radius:10px;
                font-size:.81rem;max-height:65vh;overflow-y:auto;
            ">
                <div style="font-weight:700;padding:.55rem 1rem;border-bottom:1px solid #e9ecef;font-size:.84rem;position:sticky;top:0;background:#f8f9fb;z-index:1;">
                    <i class="bi bi-shield-lock me-2"></i>Admin-Backend
                </div>
                <nav style="padding:.4rem 0;">
                    <a class="npv-link" href="#"><i class="bi bi-grid-1x2-fill"></i>Start</a>
                    <hr class="mx-3 my-1">

                    <div class="npv-group" data-npv-mod="veranstaltungen"><div class="npv-lbl">Veranstaltungen</div><a class="npv-link" href="#"><i class="bi bi-calendar-event"></i>Veranstaltungen</a></div>
                    <div class="npv-group" data-npv-mod="mitglieder">
                        <div class="npv-lbl">Mitglieder</div>
                        <a class="npv-link" href="#"><i class="bi bi-person-check"></i>E-Mail Freischaltung</a>
                        <a class="npv-link" href="#"><i class="bi bi-speedometer2"></i>Dashboard</a>
                        <a class="npv-link" href="#"><i class="bi bi-people"></i>Mitgliederliste</a>
                        <a class="npv-link" href="#"><i class="bi bi-search"></i>Suche</a>
                        <a class="npv-link" href="#"><i class="bi bi-person-plus"></i>Neues Mitglied</a>
                        <a class="npv-link" href="#"><i class="bi bi-download"></i>CSV-Export</a>
                        <a class="npv-link" href="#"><i class="bi bi-clock-history"></i>Chronik</a>
                        <a class="npv-link" href="#"><i class="bi bi-exclamation-circle-fill"></i>FRB-Nachbearbeitung</a>
                        <a class="npv-link" data-npv-mod="export" href="#"><i class="bi bi-download"></i>CSV-Export</a>
                        <a class="npv-link" data-npv-mod="history" href="#"><i class="bi bi-clock-history"></i>Deep-Dive</a>
                        <a class="npv-link" data-npv-admin href="#"><i class="bi bi-bar-chart-steps"></i>Mitglieder-Übersicht</a>
                        <a class="npv-link" data-npv-admin href="#"><i class="bi bi-hospital"></i>Klinikmitgliedschaften</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" id="npvHistoryStandalone" data-npv-mod="history">
                        <div class="npv-lbl">Deep-Dive</div>
                        <a class="npv-link" href="#"><i class="bi bi-clock-history"></i>Deep-Dive</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-admin>
                        <div class="npv-lbl">Doubletten</div>
                        <a class="npv-link" href="#"><i class="bi bi-copy"></i>Doublettenbereinigung</a>
                        <a class="npv-link" href="#"><i class="bi bi-table"></i>Sicht 2</a>
                        <a class="npv-link" href="#"><i class="bi bi-layout-three-columns"></i>Self-Service</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="kis">
                        <div class="npv-lbl">KIS</div>
                        <a class="npv-link" href="#"><i class="bi bi-database-fill"></i>Mitgliederliste</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="bestellungen">
                        <div class="npv-lbl">Bestellungen</div>
                        <a class="npv-link" href="#"><i class="bi bi-cart-fill"></i>Bestellungen</a>
                        <a class="npv-link" href="#"><i class="bi bi-layers-half"></i>Deep-Dive</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-admin>
                        <div class="npv-lbl">Beauftragte</div>
                        <a class="npv-link" href="#"><i class="bi bi-person-badge"></i>Beauftragte</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-admin>
                        <div class="npv-lbl">Aktionspartner</div>
                        <a class="npv-link" href="#"><i class="bi bi-people-fill"></i>Aktionspartner</a>
                        <a class="npv-link" href="#"><i class="bi bi-box-seam"></i>Materialanforderungen</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="sprechstunde">
                        <div class="npv-lbl">Sprechstunde</div>
                        <a class="npv-link" href="#"><i class="bi bi-list-ul"></i>Alle Anfragen</a>
                        <a class="npv-link" href="#"><i class="bi bi-inbox"></i>Neue Anfragen</a>
                        <a class="npv-link" href="#"><i class="bi bi-hourglass-split"></i>In Bearbeitung</a>
                        <a class="npv-link" href="#"><i class="bi bi-envelope-check"></i>Beantwortet</a>
                        <a class="npv-link" href="#"><i class="bi bi-check-circle"></i>Abgeschlossen</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="tickets">
                        <div class="npv-lbl">Tickets</div>
                        <a class="npv-link" href="#"><i class="bi bi-list-ul"></i>Alle Anfragen</a>
                        <a class="npv-link" href="#"><i class="bi bi-inbox"></i>Neue Anfragen</a>
                        <a class="npv-link" href="#"><i class="bi bi-hourglass-split"></i>In Bearbeitung</a>
                        <a class="npv-link" href="#"><i class="bi bi-envelope-check"></i>Beantwortet</a>
                        <a class="npv-link" href="#"><i class="bi bi-file-earmark-text"></i>Standard-Antworten</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="reporting">
                        <div class="npv-lbl">Reporting</div>
                        <a class="npv-link" href="#"><i class="bi bi-bar-chart-line"></i>Reporting</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="newsletter">
                        <div class="npv-lbl">Newsletter</div>
                        <a class="npv-link" href="#"><i class="bi bi-envelope-open-fill"></i>Newsletter-Analyse</a>
                        <a class="npv-link" href="#"><i class="bi bi-person-dash-fill"></i>Manuell abmelden</a>
                        <a class="npv-link" href="#"><i class="bi bi-search"></i>Status prüfen</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="epaper">
                        <div class="npv-lbl">ePaper</div>
                        <a class="npv-link" href="#"><i class="bi bi-file-earmark-richtext-fill"></i>ePaper-Verwaltung</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="fundraisingbox">
                        <div class="npv-lbl">FundraisingBox</div>
                        <a class="npv-link" href="#"><i class="bi bi-cash-coin"></i>FundraisingBox</a>
                        <a class="npv-link" href="#"><i class="bi bi-activity"></i>FRB-Monitor</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="sync_report">
                        <div class="npv-lbl">Sync-Report</div>
                        <a class="npv-link" href="#"><i class="bi bi-arrow-repeat"></i>Sync-Report</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="ct">
                        <div class="npv-lbl">CT</div>
                        <a class="npv-link" href="#"><i class="bi bi-clipboard2-pulse"></i>CT</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <!-- System: Header erscheint bei mailer- ODER ssl-Modul ODER Admin -->
                    <div class="npv-lbl" id="npvSystemLabel">System</div>
                    <div class="npv-group" data-npv-mod="mailer">
                        <a class="npv-link" href="#"><i class="bi bi-envelope-fill"></i>Mailer</a>
                    </div>
                    <div class="npv-group" data-npv-mod="ssl">
                        <a class="npv-link" href="#"><i class="bi bi-shield-lock-fill"></i>SSL-Monitor</a>
                    </div>
                    <!-- Admin-only Einträge im System-Bereich -->
                    <div class="npv-group" data-npv-admin>
                        <a class="npv-link" href="#"><i class="bi bi-shield-person"></i>Benutzerverwaltung</a>
                        <a class="npv-link" href="#"><i class="bi bi-clock-history"></i>Cron</a>
                        <a class="npv-link" href="#"><i class="bi bi-journal-text"></i>Logbuch</a>
                        <a class="npv-link" href="#"><i class="bi bi-check2-square"></i>Tests</a>
                        <a class="npv-link" href="#"><i class="bi bi-database-check"></i>DB-Check</a>
                        <a class="npv-link" href="#"><i class="bi bi-envelope-paper-fill"></i>Tagesstatus</a>
                        <hr class="mx-3 my-1">
                    </div>
                    <!-- System-HR für user mit mailer/ssl aber ohne admin -->
                    <div class="npv-group npv-system-hr">
                        <hr class="mx-3 my-1">
                    </div>

                    <div class="npv-group" data-npv-mod="logs">
                        <div class="npv-lbl">Logs</div>
                        <a class="npv-link" href="#"><i class="bi bi-terminal-fill"></i>Logs</a>
                        <a class="npv-link" href="#"><i class="bi bi-cpu-fill"></i>Log-Analyse</a>
                        <hr class="mx-3 my-1">
                    </div>

                    <a class="npv-link" href="#"><i class="bi bi-question-circle"></i>Hilfe</a>
                </nav>
            </div>
        </div>

        <style>
        .npv-link {
            display: flex; align-items: center; gap: 7px;
            padding: .26rem .8rem; margin: 1px 5px;
            color: #1a1d23; text-decoration: none;
            border-radius: 6px; transition: background .1s;
        }
        .npv-link:hover { background: #eef2ff; color: #4f46e5; }
        .npv-link i { width: 18px; text-align: center; font-size: .87rem; flex-shrink: 0; }
        .npv-lbl {
            font-size: .63rem; font-weight: 700; text-transform: uppercase;
            letter-spacing: .08em; color: #6b7280;
            padding: .25rem .9rem .1rem; margin-top: .1rem;
        }
        </style>

        <div class="d-flex gap-2 mt-2">
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Speichern' : 'Benutzer anlegen' ?>
            </button>
            <a href="users.php" class="btn btn-outline-secondary">Abbrechen</a>
        </div>
    </form>

    <script>
    function updateNavPreview() {
        const role = document.getElementById('roleSelect').value;
        const isAdmin = role === 'admin';
        const isBesteller = role === 'besteller';
        const mods = new Set(
            [...document.querySelectorAll('#moduleCheckboxes input:checked')].map(cb => cb.value)
        );
        const has = m => isAdmin || mods.has(m);

        document.querySelectorAll('#navPreview [data-npv-mod]').forEach(el => {
            el.style.display = isBesteller && el.dataset.npvMod !== 'bestellungen' ? 'none' : (has(el.dataset.npvMod) ? '' : 'none');
        });
        document.querySelectorAll('#navPreview [data-npv-admin]').forEach(el => {
            el.style.display = isAdmin ? '' : 'none';
        });
        // System-Label erscheint bei mailer- ODER ssl-Modul ODER Admin
        const sysLabel = document.getElementById('npvSystemLabel');
        if (sysLabel) {
            sysLabel.style.display = (isAdmin || mods.has('mailer') || mods.has('ssl')) ? '' : 'none';
        }
        // System-HR nur zeigen wenn mailer/ssl vorhanden aber kein Admin
        // (Admin hat bereits HR über den admin-only Block)
        document.querySelectorAll('.npv-system-hr').forEach(el => {
            el.style.display = (!isAdmin && (mods.has('mailer') || mods.has('ssl'))) ? '' : 'none';
        });
        // Standalone Deep-Dive nur zeigen wenn history vorhanden aber mitglieder NICHT
        const standaloneDd = document.getElementById('npvHistoryStandalone');
        if (standaloneDd) {
            standaloneDd.style.display = (has('history') && !has('mitglieder')) ? '' : 'none';
        }
    }

    function toggleModules() {
        const role = document.getElementById('roleSelect').value;
        const isAdmin = role === 'admin';
        const isBesteller = role === 'besteller';
        document.getElementById('adminNote').classList.toggle('d-none', !isAdmin);
        document.getElementById('bestellerNote').classList.toggle('d-none', !isBesteller);
        document.querySelectorAll('#moduleCheckboxes input').forEach(cb => {
            cb.disabled = isAdmin || isBesteller;
            if (isAdmin) cb.checked = true;
            if (isBesteller) cb.checked = false;
        });
        updateNavPreview();
    }

    document.querySelectorAll('#moduleCheckboxes input').forEach(cb => {
        cb.addEventListener('change', updateNavPreview);
    });

    function generatePw() {
        const lower   = 'abcdefghijkmnpqrstuvwxyz';
        const upper   = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        const digits  = '23456789';
        const special = '!@#$%&*';
        const all     = lower + upper + digits + special;
        let pw = lower[Math.floor(Math.random()*lower.length)]
               + upper[Math.floor(Math.random()*upper.length)]
               + digits[Math.floor(Math.random()*digits.length)]
               + special[Math.floor(Math.random()*special.length)];
        for (let i = 4; i < 12; i++) pw += all[Math.floor(Math.random()*all.length)];
        pw = pw.split('').sort(() => Math.random() - 0.5).join('');
        document.getElementById('passwordField').value = pw;
    }

    // Init
    toggleModules();
    updateNavPreview();
    </script>
    <?php
    layoutEnd();
}
