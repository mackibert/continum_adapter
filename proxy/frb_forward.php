<?php
declare(strict_types=1);

/**
 * FRB-Proxy / DHS-Adapter — Entry Point
 *
 * Ersetzt die Java-Endpoints im UserController:
 *   GET /users/frb/donation/{token}        → ?target=donation
 *   GET /users/frb/donation_dshf/{token}   → ?target=donation_dshf
 *   GET /users/frb/register/{token}        → ?target=member
 *
 * Erwartete Parameter:
 *   target      — 'donation' | 'donation_dshf' | 'member' (Pflicht)
 *   token       — FRB Transaction-Token (Pflicht)
 *   amount      — Spendenbetrag (Pflicht, default 0 falls ungültig)
 *
 * Donation:
 *   successURL  — Redirect bei Erfolg
 *   jwt         — vom Frontend mitgegeben (informativ)
 *   usage       — Verwendungszweck (für DSHF: wird zu anmerkungen)
 *
 * Member:
 *   callback    — Redirect-URL, ott=<access_token> wird injiziert
 *   email       — E-Mail (informativ)
 *
 * Optional:
 *   debug       — Wenn = APP_DEBUG_SECRET aus .env, wird Debug-Buffer
 *                 statt Redirect ausgegeben (kein 1/0 mehr — Secret nötig).
 */

require_once __DIR__ . '/lib/Config.php';
require_once __DIR__ . '/lib/Log.php';
require_once __DIR__ . '/lib/Monitor.php';
require_once __DIR__ . '/lib/Db.php';
require_once __DIR__ . '/lib/Jwt.php';
require_once __DIR__ . '/lib/Frb.php';
require_once __DIR__ . '/lib/SmtpMailer.php';
require_once __DIR__ . '/lib/Mail.php';
require_once __DIR__ . '/lib/GobXml.php';
require_once __DIR__ . '/lib/Handler.php';

// ----------------------------------------------------------------------
// Bootstrap
// ----------------------------------------------------------------------
Config::load(__DIR__ . '/.env');

$requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? ($_GET['trace_id'] ?? Log::newRequestId());

Log::init(
    (string)Config::get('DEBUG_LOG_FILE', __DIR__ . '/proxy_debug.log'),
    (string)Config::get('AUDIT_LOG_FILE', __DIR__ . '/frb_mailer.log'),
    $requestId
);
Monitor::init();

// ----------------------------------------------------------------------
// Globale Sicherheitsnetze: keine Stack Traces an User
// ----------------------------------------------------------------------
$emergencyRedirect = static function (string $reason) {
    $url = (string)Config::get('DEFAULT_ERROR_URL', 'https://www.herzstiftung.de/spenden/fehler');
    $sep = (strpos($url, '?') === false) ? '?' : '&';
    if (!headers_sent()) {
        header('Location: ' . $url . $sep . 'reason=' . rawurlencode($reason), true, 302);
    }
    exit;
};

set_exception_handler(static function (\Throwable $e) use ($emergencyRedirect) {
    Log::audit('ERROR', 'uncaught exception', [
        'err'  => $e->getMessage(),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ]);
    Monitor::send('internal_error', 'ERROR', [
        'error' => $e->getMessage(),
        'where' => basename($e->getFile()) . ':' . $e->getLine(),
    ]);
    $emergencyRedirect('internal_error');
});

register_shutdown_function(static function () use ($emergencyRedirect) {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        Log::audit('ERROR', 'fatal error', ['msg' => $err['message'], 'file' => basename((string)$err['file'])]);
        $emergencyRedirect('fatal_error');
    }
});

// ----------------------------------------------------------------------
// Helper: kontrollierter Fehler-Redirect (nie eine 4xx/5xx-Seite zeigen)
// ----------------------------------------------------------------------
$debugMode = isset($_GET['debug'])
    && Config::get('APP_DEBUG_SECRET') !== null
    && hash_equals((string)Config::get('APP_DEBUG_SECRET'), (string)$_GET['debug']);

$fallbackRedirect = static function (string $url, string $reason) use ($debugMode): never {
    Log::audit('REDIR', 'fallback', ['reason' => $reason, 'url' => $url]);
    Monitor::send('redirect_fallback', 'WARN', [
        'reason'   => $reason,
        'duration' => Log::elapsedMs(),
    ]);
    $sep = (strpos($url, '?') === false) ? '?' : '&';
    $finalUrl = $url . $sep . 'reason=' . rawurlencode($reason);
    if ($debugMode) {
        header('Content-Type: text/html; charset=UTF-8');
        echo "<pre style='background:#111;color:#0f0;padding:20px;font:13px monospace;white-space:pre-wrap;'>\n";
        echo "*** DEBUG MODE — would redirect to: " . htmlspecialchars($finalUrl) . " ***\n\n";
        foreach (Log::getBuffer() as $line) {
            echo htmlspecialchars($line) . "\n";
        }
        echo "</pre>";
        exit;
    }
    header('Location: ' . $finalUrl, true, 302);
    exit;
};

$successRedirect = static function (string $url) use ($debugMode): never {
    Log::audit('REDIR', 'success', ['url' => $url]);
    Monitor::send('redirect_sent', 'INFO', [
        'url_host' => parse_url($url, PHP_URL_HOST) ?: '',
        'url_path' => parse_url($url, PHP_URL_PATH) ?: '',
        'duration' => Log::elapsedMs(),
    ]);
    if ($debugMode) {
        header('Content-Type: text/html; charset=UTF-8');
        echo "<pre style='background:#111;color:#0f0;padding:20px;font:13px monospace;white-space:pre-wrap;'>\n";
        echo "*** DEBUG MODE — would redirect to: " . htmlspecialchars($url) . " ***\n\n";
        foreach (Log::getBuffer() as $line) {
            echo htmlspecialchars($line) . "\n";
        }
        echo "</pre>";
        exit;
    }
    header('Location: ' . $url, true, 302);
    exit;
};

$defaultErrorUrl = (string)Config::get('DEFAULT_ERROR_URL', 'https://www.herzstiftung.de/spenden/fehler');
$defaultSuccessUrl = (string)Config::get('DEFAULT_SUCCESS_URL', 'https://herzstiftung.de/registrieren/bestaetigung?callback=/node/6#fbForm');

// ----------------------------------------------------------------------
// Request-Logging
// ----------------------------------------------------------------------
Log::debug('REQUEST', [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '?',
    'uri'    => $_SERVER['REQUEST_URI'] ?? '?',
    'ip'     => $_SERVER['REMOTE_ADDR'] ?? '?',
    'ua'     => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 100),
]);
Log::audit('INFO', 'request_received', [
    'target' => $_GET['target'] ?? '?',
    'amount' => $_GET['amount'] ?? '?',
]);
Monitor::send('request_received', 'INFO', [
    'target' => $_GET['target'] ?? '',
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
]);

// ----------------------------------------------------------------------
// Pflicht-Parameter
// ----------------------------------------------------------------------
$target = trim((string)($_GET['target'] ?? ''));
$tokenRaw = trim((string)($_GET['token'] ?? ''));
$amount = trim((string)($_GET['amount'] ?? '0'));

if ($target === '') {
    $fallbackRedirect($defaultErrorUrl, 'missing_target');
}
if (!in_array($target, ['donation', 'donation_dshf', 'member'], true)) {
    $fallbackRedirect($defaultErrorUrl, 'invalid_target');
}
if ($tokenRaw === '') {
    $fallbackRedirect($defaultErrorUrl, 'missing_token');
}
if (!is_numeric($amount) || (float)$amount < 0) {
    Log::debug('amount invalid → 0', $amount);
    $amount = '0';
}

// Token aufräumen: '?' im Token splitten
$tokenClean = $tokenRaw;
$extraParams = [];
if (strpos($tokenRaw, '?') !== false) {
    [$tokenClean, $rest] = explode('?', $tokenRaw, 2);
    parse_str($rest, $extraParams);
    Log::debug('token had embedded query', $extraParams);
}

// ----------------------------------------------------------------------
// FRB Pre-Validation — fängt den Java-Bug ab (data.get(0) auf leerem Array)
// ----------------------------------------------------------------------
if (!function_exists('curl_init')) {
    Log::audit('ERROR', 'php-curl extension missing');
    $fallbackRedirect($defaultErrorUrl, 'config_error');
}

$frbResult = Frb::fetchByToken($tokenClean);

Monitor::send(
    $frbResult['ok'] ? 'frb_validation_ok' : 'frb_validation_failed',
    $frbResult['ok'] ? 'INFO' : 'WARN',
    [
        'reason'     => $frbResult['reason'],
        'http_code'  => $frbResult['httpCode'],
        'data_count' => $frbResult['dataCount'],
    ]
);

if (!$frbResult['ok']) {
    Log::audit('WARN', 'frb validation failed', [
        'reason' => $frbResult['reason'],
        'http'   => $frbResult['httpCode'],
    ]);
    // Bei `token_invalid` (leeres data-Array) → harter Abbruch.
    // Bei `frb_unreachable` → ebenfalls Abbruch (anders als zuvor: ohne
    // Java-Backend gibt es keinen sinnvollen Fallback mehr).
    $fallbackRedirect($defaultErrorUrl, $frbResult['reason']);
}

$frbRecord = $frbResult['firstRecord'];
Log::audit('INFO', 'frb validation ok', [
    'tx_id'       => $frbRecord['transaction_id'] ?? '',
    'source_name' => $frbRecord['source_name'] ?? '',
    'email_pii'   => Monitor::hashPii((string)($frbRecord['email'] ?? '')),
]);

// ----------------------------------------------------------------------
// Verarbeitung
// ----------------------------------------------------------------------
$params = array_merge([
    'amount'     => $amount,
    'successURL' => trim((string)($_GET['successURL'] ?? '')),
    'callback'   => trim((string)($_GET['callback'] ?? '')),
    'jwt'        => trim((string)($_GET['jwt'] ?? '')),
    'usage'      => trim((string)($_GET['usage'] ?? '')),
    'email'      => trim((string)($_GET['email'] ?? '')),
], $extraParams);

try {
    $result = match ($target) {
        'donation'      => Handler::processDonation($frbRecord, $params),
        'donation_dshf' => Handler::processDonationDshf($frbRecord, $params),
        'member'        => Handler::processMember($frbRecord, $params),
    };
} catch (\Throwable $e) {
    Log::audit('ERROR', 'handler exception', [
        'err'  => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    Monitor::send('internal_error', 'ERROR', [
        'error' => $e->getMessage(),
        'where' => basename($e->getFile()) . ':' . $e->getLine(),
    ]);
    $fallbackRedirect($defaultErrorUrl, 'internal_error');
}

// ----------------------------------------------------------------------
// Abschluss
// ----------------------------------------------------------------------
Monitor::send('request_completed', 'INFO', [
    'target'   => $target,
    'duration' => Log::elapsedMs(),
]);

$redirectUrl = $result['redirect_url'] ?? '';
if (!preg_match('~^https?://~i', $redirectUrl)) {
    $redirectUrl = $defaultSuccessUrl;
}

// JWT zusätzlich als Custom-Header — nützlich für Server-Side-Clients oder
// JS-Frontends, die die Redirect-Antwort vor dem Folgen abfangen.
// Browser ignorieren benutzerdefinierte Header bei 302, aber das Setzen
// schadet nicht.
if (!empty($result['jwt'])) {
    header('X-JWT: ' . $result['jwt']);
}

// fastcgi_finish_request: Response sofort zurück, danach asynchron weiter
if (function_exists('fastcgi_finish_request')) {
    if (!$debugMode) {
        header('Location: ' . $redirectUrl, true, 302);
        fastcgi_finish_request();
        // Hier könnten weitere Background-Tasks laufen
        exit;
    }
}

$successRedirect($redirectUrl);
