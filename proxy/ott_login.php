<?php
declare(strict_types=1);

/**
 * OTT-Login-Endpoint — ersetzt GET /users/login/ott im Java-Backend.
 *
 * Dual-Mode:
 *
 *   Browser-Redirect-Flow (mit ?callback=…):
 *     GET /proxy/ott_login.php?ott=TOKEN&callback=URL[&jwt=JWT]
 *     → validiert OTT → 302 zu callback?ott=TOKEN[&jwt=JWT]
 *     → 302 zu DEFAULT_ERROR_URL?reason=ott_invalid falls Token unbekannt
 *
 *   JSON-API-Flow (ohne ?callback, z.B. Drupal-Modul server-seitig):
 *     GET /proxy/ott_login.php?ott=TOKEN
 *     → 200 JSON {"token":"<JWT>", "id":..., "email":..., …}
 *               'token' enthält einen HS256-signierten JWT, kompatibel zur
 *               Java-loginByOTT-Antwort (JwtResponse). User-Felder zusätzlich
 *               für Konsumenten, die ohne nachgelagerten /users/details auskommen.
 *     → 404 JSON {"error":"User not found"}
 *     → 400 JSON {"error":"Missing parameter: ott"}
 *
 * Routing (mod_rewrite):
 *   RewriteRule ^users/login/ott$  /proxy/ott_login.php  [QSA,L]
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

$ott      = trim((string)($_GET['ott']      ?? ''));
$callback = trim((string)($_GET['callback'] ?? ''));
$jwt      = trim((string)($_GET['jwt']      ?? ''));

$isApiCall = ($callback === '');

Log::debug('OTT_LOGIN request', [
    'method'  => $_SERVER['REQUEST_METHOD'] ?? '?',
    'ip'      => $_SERVER['REMOTE_ADDR'] ?? '?',
    'mode'    => $isApiCall ? 'api' : 'redirect',
]);

// ------------------------------------------------------------------
// JSON-Antwort-Helper (nur im API-Mode genutzt)
// ------------------------------------------------------------------
$jsonRespond = static function (int $status, array $body) use ($requestId): never {
    header('Content-Type: application/json; charset=UTF-8');
    header('X-Request-Id: ' . $requestId);
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

/**
 * Signiert einen JWT mit HS256 (RFC 7519) — kompatibel zum Java-Backend
 * (jwt.secret in application.properties). URL-safe Base64 ohne Padding.
 *
 * Bewusst hier inline gehalten; bei Bedarf später nach lib/Jwt.php auslagern,
 * sobald weitere Proxy-Endpunkte (z.B. /users/email-Proxy) JWTs ausstellen.
 */
function jwt_sign(array $payload, string $secret): string {
    $b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $hdr = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_UNESCAPED_SLASHES));
    $bdy = $b64(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $sig = $b64(hash_hmac('sha256', $hdr . '.' . $bdy, $secret, true));
    return "$hdr.$bdy.$sig";
}

// ------------------------------------------------------------------
// Validierung
// ------------------------------------------------------------------
if ($ott === '') {
    Log::audit('WARN', 'ott_login: missing ott param');
    Monitor::send('ott_login_failed', 'WARN', ['reason' => 'missing_param', 'mode' => $isApiCall ? 'api' : 'redirect']);
    if ($isApiCall) {
        $jsonRespond(400, ['error' => 'Missing parameter: ott']);
    }
    $errorUrl = (string)Config::get('DEFAULT_ERROR_URL', 'https://www.herzstiftung.de/spenden/fehler');
    header('Location: ' . $errorUrl . '?reason=ott_missing', true, 302);
    exit;
}

// ------------------------------------------------------------------
// DB-Lookup
// ------------------------------------------------------------------
try {
    $user = Db::findUserByAccessToken($ott);
} catch (\Throwable $e) {
    Log::audit('ERROR', 'ott_login: db error', ['err' => $e->getMessage()]);
    Monitor::send('ott_login_failed', 'ERROR', ['reason' => 'db_error', 'err' => $e->getMessage()]);
    if ($isApiCall) {
        $jsonRespond(500, ['error' => 'Internal server error']);
    }
    $errorUrl = (string)Config::get('DEFAULT_ERROR_URL', 'https://www.herzstiftung.de/spenden/fehler');
    header('Location: ' . $errorUrl . '?reason=internal_error', true, 302);
    exit;
}

if ($user === null) {
    Log::audit('WARN', 'ott_login: token not found', ['ott_pii' => Monitor::hashPii($ott)]);
    Monitor::send('ott_login_failed', 'WARN', ['reason' => 'not_found', 'ott_pii' => Monitor::hashPii($ott)]);
    if ($isApiCall) {
        $jsonRespond(404, ['error' => 'User not found']);
    }
    $errorUrl = (string)Config::get('DEFAULT_ERROR_URL', 'https://www.herzstiftung.de/spenden/fehler');
    header('Location: ' . $errorUrl . '?reason=ott_invalid', true, 302);
    exit;
}

Log::audit('INFO', 'ott_login: success', [
    'user_id'   => $user['id'] ?? '',
    'email_pii' => Monitor::hashPii(Db::cleanEmail((string)($user['email'] ?? ''))),
    'mode'      => $isApiCall ? 'api' : 'redirect',
]);
Monitor::send('ott_login_ok', 'INFO', [
    'user_id'   => $user['id'] ?? '',
    'email_pii' => Monitor::hashPii(Db::cleanEmail((string)($user['email'] ?? ''))),
    'ott_pii'   => Monitor::hashPii($ott),
    'mode'      => $isApiCall ? 'api' : 'redirect',
]);

// ------------------------------------------------------------------
// Browser-Redirect-Flow
// ------------------------------------------------------------------
if (!$isApiCall) {
    $sep = (strpos($callback, '?') === false) ? '?' : '&';
    $target = $callback . $sep . 'ott=' . rawurlencode($ott);
    if ($jwt !== '') {
        $target .= '&jwt=' . rawurlencode($jwt);
    }

    Monitor::send('ott_redirect_to_callback', 'INFO', [
        'user_id'       => $user['id'] ?? '',
        'ott_pii'       => Monitor::hashPii($ott),
        'callback_host' => parse_url($callback, PHP_URL_HOST) ?: '?',
        'jwt_present'   => $jwt !== '',
    ]);

    header('Location: ' . $target, true, 302);
    exit;
}

// ------------------------------------------------------------------
// JSON-API-Flow (Drupal-Modul server-seitig)
//
// Generiert einen frischen, HS256-signierten JWT — kompatibel zur Java-
// loginByOTT-Antwort (JwtResponse). Ohne dieses 'token'-Feld findet
// Drupal's DhsAdapter::getLoginWithOtt nichts in $data['token'], setToken()
// wird nie aufgerufen, und der Bestätigungs-Flow scheitert stumm.
// ------------------------------------------------------------------
$now    = time();
$secret = (string)Config::get('JWT_SECRET', 'DHSisthebest');

$signedJwt = jwt_sign([
    'sub'    => Db::cleanEmail((string)($user['email'] ?? '')),
    'userid' => (string)($user['access_token'] ?? ''),  // matcht Java: generateToken(userDetails, accessToken)
    'iat'    => $now,
    'exp'    => $now + 86400,
    'iss'    => 'frb-proxy',
], $secret);

Monitor::send('ott_login_jwt_issued', 'INFO', [
    'user_id'  => $user['id'] ?? '',
    'ott_pii'  => Monitor::hashPii($ott),
    'jwt_iss'  => 'frb-proxy',
    'jwt_exp'  => $now + 86400,
]);

$jsonRespond(200, [
    'token'        => $signedJwt,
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