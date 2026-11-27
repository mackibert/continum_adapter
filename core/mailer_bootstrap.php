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

const MAILER_CENTRAL_ENV = '/data/app/vhosts/adapter/.env';

// ── env() ─────────────────────────────────────────────────────────────────────
if (!function_exists('env')) {
    function env(string $key, ?string $default = null): ?string
    {
        $v = getenv($key);
        if ($v === false && isset($_ENV[$key]))    { $v = $_ENV[$key]; }
        if ($v === false && isset($_SERVER[$key]))  { $v = $_SERVER[$key]; }
        return ($v === false || $v === null || $v === '') ? $default : $v;
    }
}

// ── Zentrale .env laden (nur fehlende Keys; System-Env hat Vorrang) ────────────
(static function (): void {
    static $loaded = false;
    if ($loaded) { return; }
    $loaded = true;
    $path = MAILER_CENTRAL_ENV;
    if (!is_file($path) || !is_readable($path)) {
        error_log('[core/mailer] zentrale .env nicht lesbar: ' . $path);
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (strlen($v) >= 2 && (($v[0] === '"' && $v[-1] === '"') || ($v[0] === "'" && $v[-1] === "'"))) {
            $v = substr($v, 1, -1);
        }
        if ($k !== '' && getenv($k) === false) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
        }
    }
})();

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
