<?php
/**
 * Konfiguration: .env-Parser, Datenbankverbindung, Session-Handling
 */

// Lebensdauer einer Anmeldung (Sekunden). Wird für Cookie, serverseitige GC und die
// Session-Uhr im Layout (verbleibende Zeit) verwendet.
const DHS_SESSION_LIFETIME = 2592000; // 30 Tage

// Whitelist wählbarer Empfänger für den Reporting-KPI-Mailversand (E-Mail => Anzeigename)
const REPORTING_MAIL_RECIPIENTS = [
    'schramm@objectix.de'      => 'Markus Schramm',
    'Schmitt@herzstiftung.de'  => 'Schmitt',
    'merz@herzstiftung.de'     => 'Merz',
    'thevis@herzstiftung.de'   => 'Thevis',
    'janssen@herzstiftung.de'  => 'Friso Janßen',
];

// Session: bleibt aktiv bis Abmeldung oder Browser-Schließung
//
// WICHTIG: Eigenes Session-Verzeichnis verwenden. Liegen die Session-Dateien im
// gemeinsamen System-Pfad, löscht die Garbage-Collection anderer vhosts bzw. der
// Debian/Ubuntu-Cron (php_session_clean) sie mit der KURZEN gc_maxlifetime aus der
// globalen php.ini — der ini_set() unten würde davon ignoriert. Ein dediziertes,
// nur von dieser App genutztes Verzeichnis verhindert das vorzeitige Ausloggen.
if (!defined('DHS_API_REQUEST') || !DHS_API_REQUEST) {
$sessionDir = '/data/app/vhosts/adapter/sessions';
if (!is_dir($sessionDir)) {
    @mkdir($sessionDir, 0700, true);
    // Verzeichnis gegen Web-Zugriff absichern (Apache; nginx listet standardmäßig nicht).
    @file_put_contents($sessionDir . '/.htaccess', "Require all denied\nDeny from all\n");
}
if (is_dir($sessionDir) && is_writable($sessionDir)) {
    ini_set('session.save_path', $sessionDir);
}

ini_set('session.gc_maxlifetime', (string)DHS_SESSION_LIFETIME); // serverseitige Lebensdauer
ini_set('session.gc_probability', 1);        // eigene GC, da fremder Cron unseren Pfad nicht räumt
ini_set('session.gc_divisor', 1000);         // ~0,1 % der Requests räumen Sessions > 30 Tage

// Eigener Cookie-Name → keine Kollision mit PHPSESSID anderer Apps derselben Domain.
session_name('DHSADMIN');

// secure-Flag automatisch setzen, wenn über HTTPS (auch hinter Reverse-Proxy) ausgeliefert.
$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);

session_set_cookie_params([
    'lifetime' => 2592000,  // 30 Tage (Cookie bleibt nach Browser-Schließung erhalten)
    'path'     => '/',
    'secure'   => $isHttps, // nur über HTTPS senden, wenn HTTPS erkannt
    'httponly' => true,     // kein JS-Zugriff auf das Cookie
    'samesite' => 'Lax',
]);
session_start();

// Login-Zeitpunkt festhalten (für die Session-Uhr / Restlaufzeit). Für Bestands-Sessions
// wird er beim ersten Request nach diesem Update gesetzt.
if (!empty($_SESSION['admin_logged_in']) && empty($_SESSION['login_time'])) {
    $_SESSION['login_time'] = time();
}

}

// .env Datei parsen
function loadEnv(string $path): array {
    $env = [];
    if (!file_exists($path)) {
        if (defined('DHS_API_REQUEST') && DHS_API_REQUEST) throw new RuntimeException('API configuration missing');
        die('<div style="color:red;font-family:sans-serif;padding:2rem;">Fehler: .env Datei nicht gefunden unter: ' . htmlspecialchars($path) . '</div>');
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (strpos($line, '=') === false) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        // Anführungszeichen entfernen
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            $value = substr($value, 1, -1);
        }
        $env[$key] = $value;
    }
    return $env;
}

// .env laden — lokale .env als Basis, zentrale .env (parent) überschreibt bei Konflikten.
// Schlüssel die nur lokal definiert sind (z.B. CRON_LOG_DIR) bleiben erhalten.
$parentEnvPath = dirname(__DIR__) . '/.env';
$localEnvPath  = __DIR__ . '/.env';
if (file_exists($parentEnvPath) && file_exists($localEnvPath)) {
    $env = array_merge(loadEnv($localEnvPath), loadEnv($parentEnvPath));
} elseif (file_exists($parentEnvPath)) {
    $env = loadEnv($parentEnvPath);
} else {
    $env = loadEnv($localEnvPath);
}

// Hilfsfunktion für Umgebungsvariablen
function env(string $key, string $default = ''): string {
    global $env;
    return $env[$key] ?? $default;
}

function defaultMemberCredential(): string {
    $credential = env('DEFAULT_MEMBER_CREDENTIAL');
    if ($credential === '') {
        throw new RuntimeException('DEFAULT_MEMBER_CREDENTIAL fehlt in der .env.');
    }
    return $credential;
}

// Unbehandelte DB-Verbindungsfehler als lesbares HTML ausgeben
if (!defined('DHS_API_REQUEST') || !DHS_API_REQUEST) {
set_exception_handler(function (\Throwable $e): void {
    if ($e instanceof \PDOException || ($e->getPrevious() instanceof \PDOException)) {
        http_response_code(503);
        echo '<div style="color:red;font-family:sans-serif;padding:2rem;">Datenbankverbindung fehlgeschlagen: ' . htmlspecialchars($e->getMessage()) . '</div>';
        exit;
    }
    throw $e;
});

}

// Datenbankverbindung herstellen
function getDb(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $origin = env('DB_ORIGIN', 'lokal');
        $host   = env('DB_HOST_' . $origin, 'localhost');
        $port   = (int)env('DB_PORT_' . $origin, '3306');
        // fsockopen respects its timeout at the TCP level; ini_set/connect_timeout do not on macOS
        $sock = @fsockopen($host, $port, $errno, $errstr, 5);
        if ($sock === false) {
            throw new \PDOException("Datenbankserver nicht erreichbar ({$host}:{$port}): {$errstr}");
        }
        fclose($sock);
        $dsn = "mysql:host={$host};port={$port};dbname=" . env('DB_NAME_' . $origin) . ";charset=utf8mb4;connect_timeout=5";
        $pdo = new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ]);
    }
    return $pdo;
}

// KIS-Datenbankverbindung (externer Server)
function getKisDb(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            env('DB_HOST_kis', 'localhost'),
            env('DB_PORT_kis', '3306'),
            env('DB_NAME_kis')
        );
        $pdo = new PDO($dsn, env('DB_USER_kis'), env('DB_PASS_kis'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

// CSRF-Token generieren
function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// CSRF-Token prüfen
function verifyCsrf(): bool {
    return isset($_POST['csrf_token']) && hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token']);
}

function ensureAutoLoginTokenSchema(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS backend_autologin_tokens (
        id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id    INT UNSIGNED NOT NULL,
        token      VARCHAR(64)  NOT NULL UNIQUE,
        expires_at DATETIME     NOT NULL,
        used_at    DATETIME     DEFAULT NULL,
        INDEX idx_token (token),
        INDEX idx_user  (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $usedColumn = $db->query("SHOW COLUMNS FROM backend_autologin_tokens LIKE 'used_at'")->fetch();
    if (!$usedColumn) {
        $db->exec('ALTER TABLE backend_autologin_tokens ADD COLUMN used_at DATETIME DEFAULT NULL');
    }

    $db->exec("UPDATE backend_autologin_tokens
        SET expires_at = DATE_ADD(NOW(), INTERVAL 24 HOUR)
        WHERE used_at IS NULL AND expires_at > DATE_ADD(NOW(), INTERVAL 24 HOUR)");
}

// XSS-Schutz
function e(mixed $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Korrigiert doppelt kodiertes UTF-8 (Mojibake), das durch utf8_encode() auf
 * bereits-UTF-8-Strings entsteht. Sicher: gibt den Original-String zurück wenn
 * keine Doppelkodierung erkannt wird.
 */
function fixMojibake(string $s): string {
    if ($s === '') return $s;
    $decoded = mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
    return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $s;
}

// Flash-Nachrichten
function setFlash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function getFlash(): array {
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flash;
}

// Admin-Login prüfen
function isLoggedIn(): bool {
    return !empty($_SESSION['admin_logged_in']);
}

function requireLogin(): void {
    if (!isLoggedIn()) {
        header('Location: index.php?action=login');
        exit;
    }

    // Rolle "besteller" darf ausschließlich die manuelle Bestellseite sehen.
    $isBesteller = (($_SESSION['admin_role'] ?? '') === 'besteller');
    if ($isBesteller) {
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script !== 'manuelle_bestellung.php') {
            header('Location: manuelle_bestellung.php');
            exit;
        }
    }
}

// Backward-compatible: sessions ohne admin_role (Altbestand) gelten als Admin
function isAdmin(): bool {
    return ($_SESSION['admin_role'] ?? 'admin') === 'admin';
}

function isBesteller(): bool {
    return ($_SESSION['admin_role'] ?? '') === 'besteller';
}

function hasModule(string $module): bool {
    if (isAdmin()) return true;
    return in_array($module, $_SESSION['admin_modules'] ?? []);
}

function canDelete(): bool {
    if (isAdmin()) return true;
    return empty($_SESSION['admin_no_delete']);
}

function requireModule(string $module): void {
    requireLogin();
    if (!hasModule($module)) {
        setFlash('danger', 'Sie haben keinen Zugang zu diesem Bereich.');
        header('Location: index.php?action=home');
        exit;
    }
}

// ============================================================
// CRON MONITORING
// ============================================================

function getCronJobSummary(): ?array {
    $dir  = rtrim(env('CRON_LOG_DIR', ''), '/\\') . DIRECTORY_SEPARATOR;
    $file = $dir . 'jobs.log';
    if (!is_readable($file)) return null;

    $counts      = ['OK' => 0, 'WARN' => 0, 'ERROR' => 0, 'STALE' => 0, 'MISSING' => 0];
    $generatedAt = null;
    $inJobs      = false;

    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^=== Cron Job Report.*?(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $line, $m)) {
            $generatedAt = $m[1];
        }
        if (preg_match('/^-{10,}$/', $line)) { $inJobs = true; continue; }
        if (str_starts_with($line, 'Silent jobs') || str_starts_with($line, 'Stale jobs')) { $inJobs = false; }
        if ($inJobs && preg_match('/\s+(OK|WARN|ERROR|STALE|MISSING)\s/', $line, $m)) {
            $counts[$m[1]]++;
        }
    }

    return ['counts' => $counts, 'generated_at' => $generatedAt, 'mtime' => filemtime($file)];
}

// ============================================================
// SPRACHEINSTELLUNG
// ============================================================

if (file_exists(__DIR__ . '/lang.php')) {
    require_once __DIR__ . '/lang.php';
}
if (!function_exists('t')) {
    // Alle 6 Sprachen inline — funktioniert ohne externe lang/-Dateien.
    // Wenn lang/<lang>.php auf dem Server vorhanden ist, wird es bevorzugt.
    function t(string $key, array $vars = []): string {
        static $strings  = null;
        static $fallback = null;
        if ($strings === null) {
            $all = [
            'de' => [
                'nav.section.members'=>'Mitglieder','nav.section.kis'=>'KIS',
                'nav.section.orders'=>'Bestellungen','nav.section.consultation'=>'Sprechstunde',
                'nav.section.reporting'=>'Reporting','nav.section.newsletter'=>'Newsletter',
                'nav.section.epaper'=>'ePaper','nav.section.frb'=>'FundraisingBox',
                'nav.section.sync'=>'Sync','nav.section.system'=>'System',
                'nav.start'=>'Start','nav.dashboard'=>'Dashboard',
                'nav.member_list'=>'Mitgliederliste','nav.search'=>'Suche',
                'nav.new_member'=>'Neues Mitglied','nav.csv_export'=>'CSV-Export',
                'nav.member_history'=>'Deep-Dive User','nav.frb_rework'=>'FRB nachbearbeiten',
                'nav.member_mgmt'=>'Mitgliederverwaltung','nav.all_requests'=>'Alle Anfragen',
                'nav.new_requests'=>'Neue Anfragen','nav.in_progress'=>'In Bearbeitung',
                'nav.answered'=>'Beantwortet','nav.completed'=>'Abgeschlossen',
                'nav.consultation'=>'Sprechstunde','nav.reporting'=>'Reporting',
                'nav.newsletter_analysis'=>'Abmeldungsanalyse','nav.epaper_mgmt'=>'ePaper-Verwaltung',
                'nav.frb'=>'FundraisingBox','nav.frb_monitor'=>'FRB-Monitoring',
                'nav.sync_report'=>'Sync-Report','nav.mailer'=>'Mailer',
                'nav.user_mgmt'=>'Benutzerverwaltung','nav.cron'=>'CRON-Status',
                'nav.logbook'=>'Logbook','nav.tests'=>'Tests','nav.logs'=>'Logs',
                'nav.help'=>'Hilfe','nav.logout'=>'Abmelden',
                'search.placeholder'=>'Benutzer suchen...','search.all_fields'=>'Alle Felder',
                'search.field.id'=>'ID','search.field.email'=>'E-Mail',
                'search.field.firstname'=>'Vorname','search.field.lastname'=>'Nachname',
                'search.field.city'=>'Stadt','search.field.zipcode'=>'PLZ',
                'search.field.username'=>'Benutzername','search.field.source'=>'Quelle',
                'search.field.status'=>'Status',
                'ctx.edit_member'=>'Mitglied bearbeiten','ctx.member_history'=>'Deep-Dive User',
                'help.nav.start'=>'Zur Startseite wechseln','help.nav.dashboard'=>'Dashboard anzeigen',
                'help.nav.list'=>'Alle Benutzer anzeigen','help.nav.search'=>'Suchfeld für Mitglieder',
                'help.nav.create'=>'Neues Mitglied anlegen','help.nav.export'=>'Benutzerdaten als CSV herunterladen',
                'help.nav.member_mgmt'=>'Zur Mitgliederverwaltung wechseln',
                'help.ss.all'=>'Alle Sprechstunden-Anfragen anzeigen','help.ss.new'=>'Nur neue Sprechstunden-Anfragen anzeigen',
                'help.ss.in_progress'=>'Anfragen in Bearbeitung anzeigen','help.ss.answered'=>'Bereits beantwortete Anfragen anzeigen',
                'help.ss.completed'=>'Abgeschlossene Anfragen anzeigen','help.nav.consultation'=>'Zur Sprechstunde wechseln',
                'help.search.input'=>'Suchbegriff eingeben und Enter drücken',
                'help.search.field'=>'Suchfeld auswählen','help.search.submit'=>'Suche starten',
                'help.nav.logout'=>'Abmelden und Sitzung beenden',
                'users.language'=>'Sprache','users.lang.de'=>'Deutsch','users.lang.en'=>'English',
                'users.lang.fr'=>'Français','users.lang.pt'=>'Português','users.lang.es'=>'Español','users.lang.hes'=>'Hessisch',
            ],
            'en' => [
                'nav.section.members'=>'Members','nav.section.kis'=>'KIS',
                'nav.section.orders'=>'Orders','nav.section.consultation'=>'Consultation',
                'nav.section.reporting'=>'Reporting','nav.section.newsletter'=>'Newsletter',
                'nav.section.epaper'=>'ePaper','nav.section.frb'=>'FundraisingBox',
                'nav.section.sync'=>'Sync','nav.section.system'=>'System',
                'nav.start'=>'Start','nav.dashboard'=>'Dashboard',
                'nav.member_list'=>'Member List','nav.search'=>'Search',
                'nav.new_member'=>'New Member','nav.csv_export'=>'CSV Export',
                'nav.member_history'=>'Member History','nav.frb_rework'=>'Rework FRB',
                'nav.member_mgmt'=>'Member Management','nav.all_requests'=>'All Requests',
                'nav.new_requests'=>'New Requests','nav.in_progress'=>'In Progress',
                'nav.answered'=>'Answered','nav.completed'=>'Completed',
                'nav.consultation'=>'Consultation','nav.reporting'=>'Reporting',
                'nav.newsletter_analysis'=>'Unsubscribe Analysis','nav.epaper_mgmt'=>'ePaper Management',
                'nav.frb'=>'FundraisingBox','nav.frb_monitor'=>'FRB Monitoring',
                'nav.sync_report'=>'Sync Report','nav.mailer'=>'Mailer',
                'nav.user_mgmt'=>'User Management','nav.cron'=>'CRON Status',
                'nav.logbook'=>'Logbook','nav.tests'=>'Tests','nav.logs'=>'Logs',
                'nav.help'=>'Help','nav.logout'=>'Sign Out',
                'search.placeholder'=>'Search users...','search.all_fields'=>'All Fields',
                'search.field.id'=>'ID','search.field.email'=>'E-Mail',
                'search.field.firstname'=>'First Name','search.field.lastname'=>'Last Name',
                'search.field.city'=>'City','search.field.zipcode'=>'Postal Code',
                'search.field.username'=>'Username','search.field.source'=>'Source',
                'search.field.status'=>'Status',
                'ctx.edit_member'=>'Edit Member','ctx.member_history'=>'Member History',
                'help.nav.start'=>'Go to start page','help.nav.dashboard'=>'Show dashboard',
                'help.nav.list'=>'Show all users','help.nav.search'=>'Search field for members',
                'help.nav.create'=>'Create new member','help.nav.export'=>'Download user data as CSV',
                'help.nav.member_mgmt'=>'Switch to member management',
                'help.ss.all'=>'Show all consultation requests','help.ss.new'=>'Show only new consultation requests',
                'help.ss.in_progress'=>'Show requests in progress','help.ss.answered'=>'Show answered requests',
                'help.ss.completed'=>'Show completed requests','help.nav.consultation'=>'Switch to consultation',
                'help.search.input'=>'Enter search term and press Enter',
                'help.search.field'=>'Select search field','help.search.submit'=>'Start search',
                'help.nav.logout'=>'Sign out and end session',
                'users.language'=>'Language','users.lang.de'=>'Deutsch','users.lang.en'=>'English',
                'users.lang.fr'=>'Français','users.lang.pt'=>'Português','users.lang.es'=>'Español','users.lang.hes'=>'Hessisch',
            ],
            'fr' => [
                'nav.section.members'=>'Membres','nav.section.kis'=>'KIS',
                'nav.section.orders'=>'Commandes','nav.section.consultation'=>'Consultation',
                'nav.section.reporting'=>'Rapports','nav.section.newsletter'=>'Newsletter',
                'nav.section.epaper'=>'ePaper','nav.section.frb'=>'FundraisingBox',
                'nav.section.sync'=>'Sync','nav.section.system'=>'Système',
                'nav.start'=>'Accueil','nav.dashboard'=>'Tableau de bord',
                'nav.member_list'=>'Liste des membres','nav.search'=>'Recherche',
                'nav.new_member'=>'Nouveau membre','nav.csv_export'=>'Export CSV',
                'nav.member_history'=>'Historique membre','nav.frb_rework'=>'Retraiter FRB',
                'nav.member_mgmt'=>'Gestion des membres','nav.all_requests'=>'Toutes les demandes',
                'nav.new_requests'=>'Nouvelles demandes','nav.in_progress'=>'En cours',
                'nav.answered'=>'Répondues','nav.completed'=>'Terminées',
                'nav.consultation'=>'Consultation','nav.reporting'=>'Rapports',
                'nav.newsletter_analysis'=>'Analyse désabonnements','nav.epaper_mgmt'=>'Gestion ePaper',
                'nav.frb'=>'FundraisingBox','nav.frb_monitor'=>'Monitoring FRB',
                'nav.sync_report'=>'Rapport de sync','nav.mailer'=>'Messagerie',
                'nav.user_mgmt'=>'Gestion utilisateurs','nav.cron'=>'Statut CRON',
                'nav.logbook'=>'Journal','nav.tests'=>'Tests','nav.logs'=>'Journaux',
                'nav.help'=>'Aide','nav.logout'=>'Déconnexion',
                'search.placeholder'=>'Rechercher un utilisateur...','search.all_fields'=>'Tous les champs',
                'search.field.id'=>'ID','search.field.email'=>'E-Mail',
                'search.field.firstname'=>'Prénom','search.field.lastname'=>'Nom',
                'search.field.city'=>'Ville','search.field.zipcode'=>'Code postal',
                'search.field.username'=>"Nom d'utilisateur",'search.field.source'=>'Source',
                'search.field.status'=>'Statut',
                'ctx.edit_member'=>'Modifier le membre','ctx.member_history'=>'Historique membre',
                'help.nav.start'=>"Aller à la page d'accueil",'help.nav.dashboard'=>'Afficher le tableau de bord',
                'help.nav.list'=>'Afficher tous les utilisateurs','help.nav.search'=>'Champ de recherche membres',
                'help.nav.create'=>'Créer un nouveau membre','help.nav.export'=>'Télécharger les données en CSV',
                'help.nav.member_mgmt'=>'Accéder à la gestion des membres',
                'help.ss.all'=>'Afficher toutes les demandes','help.ss.new'=>'Afficher seulement les nouvelles demandes',
                'help.ss.in_progress'=>'Afficher les demandes en cours','help.ss.answered'=>'Afficher les demandes répondues',
                'help.ss.completed'=>'Afficher les demandes terminées','help.nav.consultation'=>'Accéder à la consultation',
                'help.search.input'=>'Saisir un terme et appuyer sur Entrée',
                'help.search.field'=>'Sélectionner un champ de recherche','help.search.submit'=>'Lancer la recherche',
                'help.nav.logout'=>'Se déconnecter et terminer la session',
                'users.language'=>'Langue','users.lang.de'=>'Deutsch','users.lang.en'=>'English',
                'users.lang.fr'=>'Français','users.lang.pt'=>'Português','users.lang.es'=>'Español','users.lang.hes'=>'Hessisch',
            ],
            'pt' => [
                'nav.section.members'=>'Membros','nav.section.kis'=>'KIS',
                'nav.section.orders'=>'Pedidos','nav.section.consultation'=>'Consulta',
                'nav.section.reporting'=>'Relatórios','nav.section.newsletter'=>'Newsletter',
                'nav.section.epaper'=>'ePaper','nav.section.frb'=>'FundraisingBox',
                'nav.section.sync'=>'Sync','nav.section.system'=>'Sistema',
                'nav.start'=>'Início','nav.dashboard'=>'Painel',
                'nav.member_list'=>'Lista de membros','nav.search'=>'Pesquisa',
                'nav.new_member'=>'Novo membro','nav.csv_export'=>'Exportar CSV',
                'nav.member_history'=>'Histórico do membro','nav.frb_rework'=>'Reprocessar FRB',
                'nav.member_mgmt'=>'Gestão de membros','nav.all_requests'=>'Todos os pedidos',
                'nav.new_requests'=>'Novos pedidos','nav.in_progress'=>'Em andamento',
                'nav.answered'=>'Respondidos','nav.completed'=>'Concluídos',
                'nav.consultation'=>'Consulta','nav.reporting'=>'Relatórios',
                'nav.newsletter_analysis'=>'Análise de cancelamentos','nav.epaper_mgmt'=>'Gestão ePaper',
                'nav.frb'=>'FundraisingBox','nav.frb_monitor'=>'Monitoramento FRB',
                'nav.sync_report'=>'Relatório de sync','nav.mailer'=>'Correio',
                'nav.user_mgmt'=>'Gestão de utilizadores','nav.cron'=>'Estado CRON',
                'nav.logbook'=>'Diário','nav.tests'=>'Testes','nav.logs'=>'Registos',
                'nav.help'=>'Ajuda','nav.logout'=>'Sair',
                'search.placeholder'=>'Pesquisar utilizador...','search.all_fields'=>'Todos os campos',
                'search.field.id'=>'ID','search.field.email'=>'E-Mail',
                'search.field.firstname'=>'Primeiro nome','search.field.lastname'=>'Apelido',
                'search.field.city'=>'Cidade','search.field.zipcode'=>'Código postal',
                'search.field.username'=>'Nome de utilizador','search.field.source'=>'Fonte',
                'search.field.status'=>'Estado',
                'ctx.edit_member'=>'Editar membro','ctx.member_history'=>'Histórico do membro',
                'help.nav.start'=>'Ir para a página inicial','help.nav.dashboard'=>'Mostrar painel',
                'help.nav.list'=>'Mostrar todos os utilizadores','help.nav.search'=>'Campo de pesquisa de membros',
                'help.nav.create'=>'Criar novo membro','help.nav.export'=>'Descarregar dados como CSV',
                'help.nav.member_mgmt'=>'Ir para gestão de membros',
                'help.ss.all'=>'Mostrar todos os pedidos','help.ss.new'=>'Mostrar apenas novos pedidos',
                'help.ss.in_progress'=>'Mostrar pedidos em andamento','help.ss.answered'=>'Mostrar pedidos respondidos',
                'help.ss.completed'=>'Mostrar pedidos concluídos','help.nav.consultation'=>'Ir para consulta',
                'help.search.input'=>'Introduzir termo e pressionar Enter',
                'help.search.field'=>'Selecionar campo de pesquisa','help.search.submit'=>'Iniciar pesquisa',
                'help.nav.logout'=>'Terminar sessão',
                'users.language'=>'Idioma','users.lang.de'=>'Deutsch','users.lang.en'=>'English',
                'users.lang.fr'=>'Français','users.lang.pt'=>'Português','users.lang.es'=>'Español','users.lang.hes'=>'Hessisch',
            ],
            'es' => [
                'nav.section.members'=>'Miembros','nav.section.kis'=>'KIS',
                'nav.section.orders'=>'Pedidos','nav.section.consultation'=>'Consulta',
                'nav.section.reporting'=>'Informes','nav.section.newsletter'=>'Newsletter',
                'nav.section.epaper'=>'ePaper','nav.section.frb'=>'FundraisingBox',
                'nav.section.sync'=>'Sync','nav.section.system'=>'Sistema',
                'nav.start'=>'Inicio','nav.dashboard'=>'Panel',
                'nav.member_list'=>'Lista de miembros','nav.search'=>'Búsqueda',
                'nav.new_member'=>'Nuevo miembro','nav.csv_export'=>'Exportar CSV',
                'nav.member_history'=>'Historial del miembro','nav.frb_rework'=>'Reelaborar FRB',
                'nav.member_mgmt'=>'Gestión de miembros','nav.all_requests'=>'Todas las solicitudes',
                'nav.new_requests'=>'Nuevas solicitudes','nav.in_progress'=>'En proceso',
                'nav.answered'=>'Respondidas','nav.completed'=>'Completadas',
                'nav.consultation'=>'Consulta','nav.reporting'=>'Informes',
                'nav.newsletter_analysis'=>'Análisis de bajas','nav.epaper_mgmt'=>'Gestión ePaper',
                'nav.frb'=>'FundraisingBox','nav.frb_monitor'=>'Monitoreo FRB',
                'nav.sync_report'=>'Informe de sync','nav.mailer'=>'Correo',
                'nav.user_mgmt'=>'Gestión de usuarios','nav.cron'=>'Estado CRON',
                'nav.logbook'=>'Diario','nav.tests'=>'Pruebas','nav.logs'=>'Registros',
                'nav.help'=>'Ayuda','nav.logout'=>'Cerrar sesión',
                'search.placeholder'=>'Buscar usuario...','search.all_fields'=>'Todos los campos',
                'search.field.id'=>'ID','search.field.email'=>'E-Mail',
                'search.field.firstname'=>'Nombre','search.field.lastname'=>'Apellido',
                'search.field.city'=>'Ciudad','search.field.zipcode'=>'Código postal',
                'search.field.username'=>'Nombre de usuario','search.field.source'=>'Fuente',
                'search.field.status'=>'Estado',
                'ctx.edit_member'=>'Editar miembro','ctx.member_history'=>'Historial del miembro',
                'help.nav.start'=>'Ir a la página de inicio','help.nav.dashboard'=>'Mostrar panel',
                'help.nav.list'=>'Mostrar todos los usuarios','help.nav.search'=>'Campo de búsqueda de miembros',
                'help.nav.create'=>'Crear nuevo miembro','help.nav.export'=>'Descargar datos como CSV',
                'help.nav.member_mgmt'=>'Ir a gestión de miembros',
                'help.ss.all'=>'Mostrar todas las solicitudes','help.ss.new'=>'Mostrar solo nuevas solicitudes',
                'help.ss.in_progress'=>'Mostrar solicitudes en proceso','help.ss.answered'=>'Mostrar solicitudes respondidas',
                'help.ss.completed'=>'Mostrar solicitudes completadas','help.nav.consultation'=>'Ir a consulta',
                'help.search.input'=>'Introducir término y pulsar Enter',
                'help.search.field'=>'Seleccionar campo de búsqueda','help.search.submit'=>'Iniciar búsqueda',
                'help.nav.logout'=>'Cerrar sesión y terminar',
                'users.language'=>'Idioma','users.lang.de'=>'Deutsch','users.lang.en'=>'English',
                'users.lang.fr'=>'Français','users.lang.pt'=>'Português','users.lang.es'=>'Español','users.lang.hes'=>'Hessisch',
            ],
            'hes' => [
                'nav.section.members'=>'Leit','nav.section.kis'=>'KIS',
                'nav.section.orders'=>'Bestellunge','nav.section.consultation'=>'Schwatzschtund',
                'nav.section.reporting'=>'Berischde','nav.section.newsletter'=>'Newsleddäre',
                'nav.section.epaper'=>'ePapier','nav.section.frb'=>'Spendenbox',
                'nav.section.sync'=>'Abschtimme','nav.section.system'=>'Sischtem',
                'nav.start'=>'Aafang','nav.dashboard'=>'Überblick',
                'nav.member_list'=>'Leitslischt','nav.search'=>'Suchse',
                'nav.new_member'=>'Neie Leit','nav.csv_export'=>'Nausschmeiße',
                'nav.member_history'=>'Geschischde','nav.frb_rework'=>'FRB nochemache',
                'nav.member_mgmt'=>'Leiteverwaldung','nav.all_requests'=>'Alles zamme',
                'nav.new_requests'=>'Neie Sache','nav.in_progress'=>'Am Mache',
                'nav.answered'=>'Beantwort','nav.completed'=>'Erledischt',
                'nav.consultation'=>'Schwatzschtund','nav.reporting'=>'Berischde',
                'nav.newsletter_analysis'=>'Absageanalyse','nav.epaper_mgmt'=>'ePapier-Verwaldung',
                'nav.frb'=>'Spendenbox','nav.frb_monitor'=>'Spendenüberwachung',
                'nav.sync_report'=>'Abschtimmbericht','nav.mailer'=>'Briefversender',
                'nav.user_mgmt'=>'Benutzerverwaldung','nav.cron'=>'CRON-Stand',
                'nav.logbook'=>'Tagesbuch','nav.tests'=>'Prüfunge','nav.logs'=>'Protokolle',
                'nav.help'=>'Helf mir','nav.logout'=>'Abhaue',
                'search.placeholder'=>'Leit suche...','search.all_fields'=>'Alles',
                'search.field.id'=>'ID','search.field.email'=>'E-Mail',
                'search.field.firstname'=>'Vörname','search.field.lastname'=>'Nochname',
                'search.field.city'=>'Ort','search.field.zipcode'=>'PLZ',
                'search.field.username'=>'Benutzername','search.field.source'=>'Quelle',
                'search.field.status'=>'Stand',
                'ctx.edit_member'=>'Leit ändern','ctx.member_history'=>'Geschischde',
                'help.nav.start'=>'Uff die Haaptseite gehn','help.nav.dashboard'=>'Überblick zeige',
                'help.nav.list'=>'Alle Leit zeige','help.nav.search'=>'Suchfeld fer Leit',
                'help.nav.create'=>'Neie Leit aabringe','help.nav.export'=>'Dade als CSV nausschmeiße',
                'help.nav.member_mgmt'=>'Zor Leiteverwaldung wechsle',
                'help.ss.all'=>'Alles zeige','help.ss.new'=>'Nor neie Sache zeige',
                'help.ss.in_progress'=>'Sache am Mache zeige','help.ss.answered'=>'Beantwortde Sache zeige',
                'help.ss.completed'=>'Erledischde Sache zeige','help.nav.consultation'=>'Zor Schwatzschtund wechsle',
                'help.search.input'=>'Suchwort eingebe un Enter drücke',
                'help.search.field'=>'Suchfeld auswähle','help.search.submit'=>'Suche losschicke',
                'help.nav.logout'=>'Abhaue un Sitzung beende',
                'users.language'=>'Sprooch','users.lang.de'=>'Deutsch','users.lang.en'=>'English',
                'users.lang.fr'=>'Français','users.lang.pt'=>'Português','users.lang.es'=>'Español','users.lang.hes'=>'Hessisch',
            ],
            ];
            $valid = array_keys($all);
            $lang  = preg_replace('/[^a-z]/', '', $_SESSION['lang'] ?? 'de');
            if (!in_array($lang, $valid, true)) $lang = 'de';

            // Externe Datei bevorzugen wenn vorhanden
            $langFile = __DIR__ . '/lang/' . $lang . '.php';
            if (file_exists($langFile)) {
                $strings = require $langFile;
                if ($lang !== 'de') {
                    $deFile   = __DIR__ . '/lang/de.php';
                    $fallback = file_exists($deFile) ? (require $deFile) : $all['de'];
                }
            } else {
                $strings  = $all[$lang];
                $fallback = $lang !== 'de' ? $all['de'] : null;
            }
        }
        $text = $strings[$key] ?? ($fallback[$key] ?? $key);
        foreach ($vars as $k => $v) { $text = str_replace(':' . $k, $v, $text); }
        return $text;
    }
}

// Sprache einmalig pro Session aus der DB laden
if (!isset($_SESSION['lang'])) {
    $adminUser = $_SESSION['admin_user'] ?? '';
    if ($adminUser !== '') {
        try {
            $stmt = getDb()->prepare("SELECT language FROM backend_user WHERE username = :u LIMIT 1");
            $stmt->execute([':u' => $adminUser]);
            $row = $stmt->fetch();
            $_SESSION['lang'] = ($row && !empty($row['language'])) ? $row['language'] : 'de';
        } catch (Throwable) {
            $_SESSION['lang'] = 'de';
        }
    } else {
        $_SESSION['lang'] = 'de';
    }
}

// ============================================================
// BRUTE-FORCE LOGIN PROTECTION
// ============================================================

function ensureLoginBruteProtection(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        username     VARCHAR(100) NOT NULL,
        ip_address   VARCHAR(45)  NOT NULL DEFAULT '',
        user_agent   VARCHAR(512) DEFAULT NULL,
        attempted_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_la_username (username),
        INDEX idx_la_ts       (attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS login_lockouts (
        username     VARCHAR(100) NOT NULL PRIMARY KEY,
        locked_until DATETIME     NOT NULL,
        level        TINYINT      NOT NULL DEFAULT 1,
        lock_started TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function getLoginLockout(PDO $db, string $username): ?array {
    $stmt = $db->prepare("SELECT * FROM login_lockouts WHERE username = :u LIMIT 1");
    $stmt->execute([':u' => $username]);
    return $stmt->fetch() ?: null;
}

function clearLoginLockout(PDO $db, string $username): void {
    $db->prepare("DELETE FROM login_lockouts WHERE username = :u")->execute([':u' => $username]);
}

function recordFailedLogin(PDO $db, string $username, string $ip, string $ua): void {
    $db->prepare("INSERT INTO login_attempts (username, ip_address, user_agent) VALUES (:u, :ip, :ua)")
       ->execute([':u' => $username, ':ip' => $ip, ':ua' => $ua]);

    $lockout = getLoginLockout($db, $username);

    // Count attempts in current phase: since lock_started (if any), else last 30 min
    if ($lockout) {
        $countStmt = $db->prepare("SELECT COUNT(*) FROM login_attempts WHERE username = :u AND attempted_at >= :since");
        $countStmt->execute([':u' => $username, ':since' => $lockout['lock_started']]);
    } else {
        $countStmt = $db->prepare("SELECT COUNT(*) FROM login_attempts WHERE username = :u AND attempted_at > DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
        $countStmt->execute([':u' => $username]);
    }
    $count = (int)$countStmt->fetchColumn();

    if ($count < 3) return;

    $currentLevel = $lockout ? (int)$lockout['level'] : 0;
    $newLevel     = $currentLevel >= 1 ? 2 : 1;
    $duration     = $newLevel === 1 ? '5 MINUTE' : '24 HOUR';

    $db->prepare("INSERT INTO login_lockouts (username, locked_until, level, lock_started)
        VALUES (:u, DATE_ADD(NOW(), INTERVAL {$duration}), :lvl, NOW())
        ON DUPLICATE KEY UPDATE
            locked_until = DATE_ADD(NOW(), INTERVAL {$duration}),
            level        = VALUES(level),
            lock_started = NOW()")
       ->execute([':u' => $username, ':lvl' => $newLevel]);

    sendLockoutNotification($db, $username, $newLevel);
}

function sendLockoutNotification(PDO $db, string $username, int $level): void {
    $levelLabel = $level >= 2 ? 'Stufe 2 — 24 Stunden' : 'Stufe 1 — 5 Minuten';
    $duration   = $level >= 2 ? '24 Stunden' : '5 Minuten';

    $stmt = $db->prepare("SELECT ip_address, user_agent, attempted_at FROM login_attempts
        WHERE username = :u ORDER BY attempted_at DESC LIMIT 20");
    $stmt->execute([':u' => $username]);
    $attempts = $stmt->fetchAll();

    $rows = '';
    foreach ($attempts as $i => $a) {
        $bg   = $i === 0 ? 'background:#fef2f2;' : '';
        $rows .= '<tr style="' . $bg . '">
            <td style="padding:5px 10px;border-bottom:1px solid #e5e7eb;">' . htmlspecialchars($a['attempted_at']) . '</td>
            <td style="padding:5px 10px;border-bottom:1px solid #e5e7eb;">' . htmlspecialchars($a['ip_address']) . '</td>
            <td style="padding:5px 10px;border-bottom:1px solid #e5e7eb;font-size:11px;color:#6b7280;">' . htmlspecialchars(mb_substr($a['user_agent'] ?? '', 0, 100)) . '</td>
        </tr>';
    }

    $uEsc    = htmlspecialchars($username);
    $subject = 'Sicherheitswarnung: Login-Sperre fuer "' . $username . '" (' . $levelLabel . ')';
    $html    = <<<HTML
<!DOCTYPE html><html><head><meta charset="UTF-8"></head>
<body style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#f5f5f5;margin:0;padding:20px;">
<div style="max-width:620px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.1);">
  <div style="background:#dc2626;padding:24px;">
    <h2 style="color:#fff;margin:0;font-size:18px;">&#9888; Login-Sperre aktiviert</h2>
    <p style="color:#fecaca;margin:6px 0 0;font-size:13px;">DHS Admin-Backend &bull; {$levelLabel}</p>
  </div>
  <div style="padding:24px;">
    <p>Für den Benutzer <strong style="font-family:monospace;">{$uEsc}</strong> wurde nach wiederholten Fehlversuchen eine Zugangssperre aktiviert.</p>
    <p style="margin:0;"><strong>Sperre:</strong> {$duration}</p>
    <h4 style="margin:20px 0 8px;font-size:14px;">Protokoll der letzten Anmeldeversuche:</h4>
    <table style="border-collapse:collapse;width:100%;font-size:13px;">
      <thead>
        <tr style="background:#f1f5f9;">
          <th style="padding:6px 10px;text-align:left;border-bottom:2px solid #e2e8f0;">Zeitstempel</th>
          <th style="padding:6px 10px;text-align:left;border-bottom:2px solid #e2e8f0;">IP-Adresse</th>
          <th style="padding:6px 10px;text-align:left;border-bottom:2px solid #e2e8f0;">User-Agent</th>
        </tr>
      </thead>
      <tbody>{$rows}</tbody>
    </table>
    <p style="margin:20px 0 0;font-size:13px;color:#6b7280;">Die Sperre kann im Admin-Backend unter <em>Benutzerverwaltung</em> zurückgesetzt werden.</p>
  </div>
  <div style="background:#f1f5f9;padding:14px 24px;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;">
    Deutsche Herzstiftung e.V. &bull; Admin-Backend &bull; Sicherheitsprotokoll
  </div>
</div>
</body></html>
HTML;

    $mailer = new SmtpMailer();
    $mailer->send('reporter@objectix.de', $subject, $html);
}
