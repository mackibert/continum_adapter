<?php
declare(strict_types=1);

/**
 * mailer_bootstrap.php — gemeinsame Basis des konsolidierten Mailers (core/).
 *
 * - stellt env() bereit (falls nicht schon vorhanden)
 * - lädt die zentrale .env (Single Source of Truth) in die Prozessumgebung
 * - lädt die Kernklassen
 * - bietet mailer_db() (mysqli auf die Adapter-DB) und mailer_cors()
 *
 * Einbindung:  require_once '/data/app/vhosts/adapter/core/mailer_bootstrap.php';
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

// ── env() ─────────────────────────────────────────────────────────────────────
if (!function_exists('env')) {
    function env(string $key, ?string $default = null): ?string
    {
        $v = dhsEnvValue($key, $default);
        return ($v === null || $v === '') ? $default : $v;
    }
}

dhsLoadRootEnv();

// ── Kernklassen ────────────────────────────────────────────────────────────────
require_once __DIR__ . '/SmtpMailer.php';
require_once __DIR__ . '/MailLogger.php';
require_once __DIR__ . '/TemplateEngine.php';
require_once __DIR__ . '/DhsMailer.php';

// ── DB-Verbindung (Adapter-DB, wo die mailer-Tabelle liegt) ────────────────────
if (!function_exists('mailer_db')) {
    function mailer_db(): \mysqli
    {
        static $db = null;
        if ($db instanceof \mysqli) {
            return $db;
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = mysqli_connect(
            (string) env('DB_ADAPTER_HOST', env('DB_HOST', 'localhost')),
            (string) env('DB_ADAPTER_USER', env('DB_USER', '')),
            (string) env('DB_ADAPTER_PASS', env('DB_PASS', '')),
            (string) env('DB_ADAPTER_NAME', env('DB_NAME', ''))
        );
        if (!$db) {
            throw new \RuntimeException('mailer_db: Verbindung fehlgeschlagen: ' . mysqli_connect_error());
        }
        @mysqli_set_charset($db, 'utf8mb4');
        return $db;
    }
}

// ── CORS mit fester Whitelist ───────────────────────────────────────────────────
if (!function_exists('mailer_cors')) {
    function mailer_cors(): bool
    {
        $allowed = [
            'https://herzstiftung.de',
            'https://www.herzstiftung.de',
            'https://adapter.herzstiftung.de',
            'https://adapter-neu.herzstiftung.de',
            'https://stage.herzstiftung.de',
            'https://dev.herzstiftung.de',
            'http://localhost:3000',
            'http://localhost:8080',
            'http://localhost:4200',
        ];
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && in_array($origin, $allowed, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Headers: ' . ($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? 'Content-Type, Authorization, X-Api-Key'));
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
}
