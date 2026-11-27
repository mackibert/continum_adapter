<?php
/**
 * PHP-Adapter – Einstiegspunkt / Router
 *
 * Alle HTTP-Requests landen hier (via .htaccess RewriteRule).
 * Die URL wird auf einen Handler gemappt und die Antwort als JSON zurückgegeben.
 *
 * Überblick der implementierten Endpunkte
 * ────────────────────────────────────────────────────────────────────────────
 * GET  /basket/{sid}                        → Warenkorb laden
 * GET  /basket/{sid}/complete               → Bestellung abschließen [Basic-Auth]
 * GET  /basket/{sid}/push/{itemId}/{image}  → Artikel hinzufügen
 * GET  /basket/modify/{rowId}/plus          → Menge +1
 * GET  /basket/modify/{rowId}/minus         → Menge -1
 * GET  /basket/modify/{rowId}/amount/{n}    → Menge auf n setzen
 * GET  /basket/remove/{rowId}               → Artikel löschen
 *
 * POST /shoppingsession/startsession        → Session anlegen (Body = SID-String)
 * GET  /shoppingsession                     → Session laden (?sessionid=…)
 * POST /shoppingsession_v3                  → Session + Nutzerdaten speichern
 *
 * GET  /item/grouped                        → Artikel gruppiert
 * GET  /item/grouped_fk                     → Artikel FK-Kategorie gruppiert
 *
 * GET  /event/all                           → Alle Veranstaltungen
 * GET  /event/plz                           → PLZ-Suche (?ort=…)
 * GET  /event                               → Veranstaltungen gefiltert (?location=&von=&bis=)
 *
 * * /users/*  →  Proxy zu Spring Boot (Login, Registrierung, Passwort-Reset …)
 * ────────────────────────────────────────────────────────────────────────────
 */

declare(strict_types=1);

// ─── Autoload ────────────────────────────────────────────────────────────────
spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $class) . '.php';
    if (file_exists($file)) {
        require_once $file;
    }
});

require_once __DIR__ . '/src/Logger.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/Auth.php';
require_once __DIR__ . '/src/Router.php';
require_once __DIR__ . '/src/handlers/BasketHandler.php';
require_once __DIR__ . '/src/handlers/SessionHandler.php';
require_once __DIR__ . '/src/handlers/ItemHandler.php';
require_once __DIR__ . '/src/handlers/EventHandler.php';
require_once __DIR__ . '/src/handlers/UserHandler.php';
require_once __DIR__ . '/src/handlers/ProxyHandler.php';

// MailHandler ist optional – nur laden wenn Datei vorhanden
if (file_exists(__DIR__ . '/src/MailHandler.php')) {
    require_once __DIR__ . '/src/MailHandler.php';
}

// ─── Konfiguration laden ──────────────────────────────────────────────────────
$config = require __DIR__ . '/config.php';

// ─── Globale Dienste initialisieren ──────────────────────────────────────────
$logger = new Logger($config['log_file'], $config['debug'], $config['log_max_size']);
$db     = new Database($config['db'], $logger);
$auth   = new Auth($config['auth'], $logger);

// MailHandler nur wenn Klasse geladen und mail-Konfiguration vorhanden
$mailer = null;
if (class_exists('MailHandler') && !empty($config['mail'])) {
    try {
        $mailer = new MailHandler($db, $logger, $config['mail']);
    } catch (Throwable $e) {
        $logger->warning('MailHandler konnte nicht initialisiert werden', ['error' => $e->getMessage()]);
    }
}

// ─── CORS-Header setzen ───────────────────────────────────────────────────────
header('Access-Control-Allow-Origin: ' . $config['cors_origin']);
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Content-Type: application/json; charset=UTF-8');

// Browser-Preflight sofort beantworten
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ─── Request-Kontext loggen ───────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$uri    = $_SERVER['REQUEST_URI'] ?? '/';
$path   = parse_url($uri, PHP_URL_PATH);
$query  = $_SERVER['QUERY_STRING'] ?? '';

// Unterverzeichnis-Prefix herausschneiden, damit die Routen ohne Prefix matchen.
// Liegt index.php in /php-adapter/, ist SCRIPT_NAME=/php-adapter/index.php
// → basePath=/php-adapter → /php-adapter/basket/abc → /basket/abc
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
if ($basePath !== '' && str_starts_with($path, $basePath)) {
    $path = substr($path, strlen($basePath));
}
if ($path === '' || $path === false) {
    $path = '/';
}

$logger->request($method, $path, $query);

// ─── Router aufbauen ──────────────────────────────────────────────────────────
$router = new Router($logger);

// Basket-Endpunkte
// Hinweis: Reihenfolge ist wichtig – spezifischere Patterns zuerst!
$router->add('GET',  '/basket/modify/{rowId}/plus',         [new BasketHandler($db, $logger), 'modifyPlus']);
$router->add('GET',  '/basket/modify/{rowId}/minus',        [new BasketHandler($db, $logger), 'modifyMinus']);
$router->add('GET',  '/basket/modify/{rowId}/amount/{n}',   [new BasketHandler($db, $logger), 'modifyAmount']);
$router->add('GET',  '/basket/remove/{rowId}',              [new BasketHandler($db, $logger), 'removeItem']);
$router->add('GET',  '/basket/{sid}/push/{itemId}/{image}', [new BasketHandler($db, $logger), 'pushItem']);
$router->add('GET',  '/basket/{sid}/complete',              [new BasketHandler($db, $auth, $logger, $mailer), 'completeOrder']);
$router->add('GET',  '/basket/{sid}',                       [new BasketHandler($db, $logger), 'getBasket']);

// Shopping-Session-Endpunkte
$router->add('POST', '/shoppingsession/startsession',       [new ShoppingSessionHandler($db, $logger), 'startSession']);
$router->add('GET',  '/shoppingsession',                    [new ShoppingSessionHandler($db, $logger), 'getSession']);
$router->add('POST', '/shoppingsession_v3',                 [new ShoppingSessionHandler($db, $logger), 'storeSessionV3']);

// Artikel-Endpunkte
$router->add('GET',  '/item/grouped_fk',                    [new ItemHandler($config['data_dir'], $logger), 'getGroupedFK']);
$router->add('GET',  '/item/grouped',                       [new ItemHandler($config['data_dir'], $logger), 'getGrouped']);

// Veranstaltungs-Endpunkte (spezifischer zuerst)
$router->add('GET',  '/event/all',                          [new EventHandler($config['data_dir'], $logger), 'getAll']);
$router->add('GET',  '/event/plz',                          [new EventHandler($config['data_dir'], $logger), 'getPLZ']);
$router->add('GET',  '/event',                              [new EventHandler($config['data_dir'], $logger), 'getFiltered']);

// ─── GET /diag – Selbsttest für Konfiguration und Mailversand ────────────────
// Gibt JSON-Report zurück: DB-Verbindung, MailHandler-Status, PHPMailer-Pfad,
// Templates, SMTP-Erreichbarkeit. Nur im Debug-Modus aktiv.
if ($method === 'GET' && $path === '/diag') {
    $report = ['php_version' => PHP_VERSION, 'timestamp' => date('Y-m-d H:i:s')];

    // DB
    try {
        $db->fetchOne('SELECT 1');
        $report['db'] = 'ok';
    } catch (Throwable $e) {
        $report['db'] = 'FEHLER: ' . $e->getMessage();
    }

    // MailHandler
    $report['mailer_configured'] = ($mailer !== null);
    $report['mail_config_present'] = !empty($config['mail']);

    if (!empty($config['mail'])) {
        $phpmailerPath = $config['mail']['phpmailer_path'] ?? '(nicht gesetzt)';
        $report['phpmailer_path']    = $phpmailerPath;
        $report['phpmailer_exists']  = file_exists($phpmailerPath . '/PHPMailer.php');

        $tplIntern      = $config['mail']['template_intern'] ?? '';
        $tplLiefer      = $config['mail']['template_lieferschein'] ?? '';
        $report['template_intern_exists']      = file_exists($tplIntern);
        $report['template_lieferschein_exists'] = file_exists($tplLiefer);
        $report['template_intern_path']        = $tplIntern;
        $report['template_lieferschein_path']  = $tplLiefer;

        // SMTP-Port erreichbar?
        $smtpHost = $config['mail']['smtp_host'] ?? '';
        $smtpPort = (int) ($config['mail']['smtp_port'] ?? 587);
        $sock = @fsockopen($smtpHost, $smtpPort, $errno, $errstr, 5);
        if ($sock) {
            fclose($sock);
            $report['smtp_reachable'] = true;
        } else {
            $report['smtp_reachable'] = false;
            $report['smtp_error']     = "$errno: $errstr";
        }

        // Testmail senden wenn ?testmail=1
        if (($query ?? '') === 'testmail=1' && $mailer !== null) {
            $report['test_mail_result'] = $mailer->sendOrderConfirmation('DIAG-TEST-' . time()) ? 'gesendet' : 'fehlgeschlagen';
        }
    }

    $report['springboot_url_set'] = (!empty($config['springboot_url']) && !str_contains($config['springboot_url'], 'BITTE_'));

    http_response_code(200);
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $logger->response(200, 'diag');
    exit;
}

// ─── Proxy: /users/* → Spring Boot ───────────────────────────────────────────
// Alle Login-, Registrierungs- und Nutzer-Endpunkte werden transparent
// an das Spring-Boot-Backend weitergeleitet. So kann Drupal einen einzigen
// dhs_adapter_restful_server-Wert (diesen PHP-Adapter) verwenden.
//
// Die Prüfung erfolgt VOR dem Router, da Pfade wie /users/password/token
// mehrere Ebenen haben können, die der einfache {placeholder}-Router nicht
// als Ganzes erfassen kann.
if (!empty($config['springboot_url']) && !str_contains($config['springboot_url'], 'BITTE_')) {
    if ($path === '/users' || str_starts_with($path, '/users/')) {
        $logger->info('Proxy → Spring Boot', ['path' => $path]);
        $proxy = new ProxyHandler($config['springboot_url'], $logger);
        $proxy->forward([]);
        exit;
    }
    $logger->debug('Proxy konfiguriert', ['springboot_url' => $config['springboot_url']]);
} else {
    // Nur warnen wenn der Request tatsächlich /users/* betrifft
    if ($path === '/users' || str_starts_with($path, '/users/')) {
        $logger->warning('springboot_url nicht konfiguriert – /users/* wird NICHT proxied', ['path' => $path]);
    }
}

// ─── Request dispatchen ───────────────────────────────────────────────────────
try {
    $router->dispatch($method, $path);
} catch (Throwable $e) {
    // Unerwarteter Fehler → 500 mit Debug-Info im Log
    $logger->error('Unhandled exception: ' . $e->getMessage(), [
        'file'  => $e->getFile(),
        'line'  => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);
    http_response_code(500);
    echo json_encode([
        'error'   => 'Internal Server Error',
        'message' => $config['debug'] ? $e->getMessage() : 'Interner Fehler',
    ]);
}
