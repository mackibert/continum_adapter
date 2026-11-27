<?php
/**
 * mailer_bootstrap.php — gemeinsame Basis des konsolidierten Mailers.
 *
 * Bindet die Kernklassen ein und stellt sicher, dass env() existiert (in den
 * Reporter-Kontexten ist env() vorhanden, im mailservice-Kontext evtl. nicht —
 * dieser Fallback macht den Kern überall lauffähig).
 */

if (!function_exists('env')) {
    function env(string $key, ?string $default = null): ?string
    {
        $v = getenv($key);
        if ($v === false && isset($_ENV[$key]))    { $v = $_ENV[$key]; }
        if ($v === false && isset($_SERVER[$key]))  { $v = $_SERVER[$key]; }
        return ($v === false || $v === null || $v === '') ? $default : $v;
    }
}

require_once __DIR__ . '/SmtpMailer.php';
require_once __DIR__ . '/MailLogger.php';

/**
 * CORS mit fester Whitelist (übernommen aus templates/mailer.php — das einzige
 * Altskript mit echter Whitelist; die anderen spiegelten beliebige Origins).
 *
 * Gibt true zurück, wenn die Anfrage ein OPTIONS-Preflight war; der Aufrufer
 * sollte dann mit exit; beenden.
 */
function mailer_cors(): bool
{
    $allowed = [
        'https://herzstiftung.de',
        'https://www.herzstiftung.de',
        'https://beauftragte-herzstiftung-dev.datafarm.de',
        'https://beauftragte-herzstiftung-stage.datafarm.de',
        'https://www.beauftragte-herzstiftung.de',
        'https://beauftragte-herzstiftung.de',
        'https://adapter.herzstiftung.de',
        'https://adapter-neu.herzstiftung.de',
        'https://adapter-alternate.herzstiftung.de',
        'https://stage.herzstiftung.de',
        'https://dev.herzstiftung.de',
        'http://localhost:3000',
        'http://localhost:8080',
        'http://localhost:4200',
    ];

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        $reqHeaders = $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? 'Content-Type, Authorization';
        header('Access-Control-Allow-Headers: ' . $reqHeaders);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Max-Age: 86400');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        return true;
    }
    return false;
}
