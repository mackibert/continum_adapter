<?php
declare(strict_types=1);

/**
 * OTT-Login-Endpoint — ersetzt GET /users/login/ott im Java-Backend.
 *
 * Das Drupal-DHS-Adapter-Modul ruft diesen Endpoint auf, um einen User
 * anhand seines One-Time-Tokens (OTT = access_token) zu authentifizieren
 * und dessen Profildaten für den automatischen Login zu erhalten.
 *
 * Request:
 *   GET /users/login/ott?ott=<TOKEN>
 *   Headers: Accept: application/json
 *
 * Response (200):
 *   JSON-Objekt mit User-Profil (kompatibel zur Java-UserDetails-Antwort)
 *
 * Response (404):
 *   {"error": "User not found"}
 *
 * Response (400):
 *   {"error": "Missing parameter: ott"}
 *
 * Routing (mod_rewrite):
 *   RewriteRule ^users/login/ott$ /ott_login.php [QSA,L]
 */

require_once __DIR__ . '/lib/Config.php';
require_once __DIR__ . '/lib/Log.php';
require_once __DIR__ . '/lib/Monitor.php';
require_once __DIR__ . '/lib/Db.php';

Config::load(__DIR__ . '/.env');

$requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? Log::newRequestId();
Log::init(
    (string)Config::get('DEBUG_LOG_FILE', __DIR__ . '/proxy_debug.log'),
    (string)Config::get('AUDIT_LOG_FILE', __DIR__ . '/frb_mailer.log'),
    $requestId
);
Monitor::init();

header('Content-Type: application/json; charset=UTF-8');
header('X-Request-Id: ' . $requestId);

$respond = static function (int $status, array $body) use ($requestId): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

Log::debug('OTT_LOGIN request', [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '?',
    'ip'     => $_SERVER['REMOTE_ADDR'] ?? '?',
]);

$ott = trim((string)($_GET['ott'] ?? ''));

if ($ott === '') {
    Log::audit('WARN', 'ott_login: missing ott param');
    Monitor::send('ott_login_failed', 'WARN', ['reason' => 'missing_param']);
    $respond(400, ['error' => 'Missing parameter: ott']);
}

try {
    $user = Db::findUserByAccessToken($ott);
} catch (\Throwable $e) {
    Log::audit('ERROR', 'ott_login: db error', ['err' => $e->getMessage()]);
    Monitor::send('ott_login_failed', 'ERROR', ['reason' => 'db_error', 'err' => $e->getMessage()]);
    $respond(500, ['error' => 'Internal server error']);
}

if ($user === null) {
    Log::audit('WARN', 'ott_login: token not found', ['ott_pii' => Monitor::hashPii($ott)]);
    Monitor::send('ott_login_failed', 'WARN', ['reason' => 'not_found', 'ott_pii' => Monitor::hashPii($ott)]);
    $respond(404, ['error' => 'User not found']);
}

Log::audit('INFO', 'ott_login: success', [
    'user_id'   => $user['id'] ?? '',
    'email_pii' => Monitor::hashPii(Db::cleanEmail((string)($user['email'] ?? ''))),
]);
Monitor::send('ott_login_ok', 'INFO', [
    'user_id'   => $user['id'] ?? '',
    'email_pii' => Monitor::hashPii(Db::cleanEmail((string)($user['email'] ?? ''))),
]);

// Java-Backend-kompatibles Response-Objekt (entspricht UserDetails-Serialisierung).
// Kein Passwort-Hash, kein onetimetoken im Response.
$respond(200, [
    'id'           => (int)($user['id'] ?? 0),
    'uid'          => (int)($user['uid'] ?? 0),
    'email'        => Db::cleanEmail((string)($user['email'] ?? '')),
    'userid'       => (string)($user['userid'] ?? ''),
    'username'     => (string)($user['username'] ?? ''),
    'salutation'   => (string)($user['salutation'] ?? ''),
    'title'        => (string)($user['title'] ?? ''),
    'firstname'    => (string)($user['firstname'] ?? ''),
    'lastname'     => (string)($user['lastname'] ?? ''),
    'street'       => (string)($user['street'] ?? ''),
    'streetno'     => (string)($user['streetno'] ?? ''),
    'zipcode'      => (string)($user['zipcode'] ?? ''),
    'city'         => (string)($user['city'] ?? ''),
    'country'      => (string)($user['country'] ?? ''),
    'birthdate'    => ($user['birthdate'] ?? null) !== null ? (string)$user['birthdate'] : null,
    'status'       => (string)($user['status'] ?? ''),
    'role'         => (string)($user['role'] ?? 'user'),
    'access_token' => (string)($user['access_token'] ?? ''),
    'source'       => (string)($user['source'] ?? 'frb'),
]);
