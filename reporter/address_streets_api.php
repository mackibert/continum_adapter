<?php
declare(strict_types=1);
/**
 * address_streets_api.php — Öffentlicher REST-Endpunkt für Drupal (oss_page2).
 *
 * Liefert PLZ→Ort/Straße-Daten ausschließlich aus address_database_records,
 * als Ersatz für den bisherigen Direktzugriff der Drupal-Seite auf die
 * externen Tabellen `PostCode` / `StreetCode` (Page2PLZApiController).
 *
 * Routen (per .htaccess auf dieses Skript umgeschrieben):
 *   GET /addresses/de/postal-codes/{plz}                 → {cities:[...], streets:[...]}
 *   GET /addresses/de/postal-codes/{plz}/streets          → {streets:[...]}
 *   GET /addresses/de/postal-codes/{plz}/streets?city=Köln → {streets:[...]} (ortsgefiltert)
 *
 * Direkter Query-Aufruf (ohne Rewrite, z.B. lokal) funktioniert ebenso:
 *   ?plz=50667                    → kombiniert
 *   ?plz=50667&mode=streets       → nur Straßen
 *   ?plz=50667&mode=streets&city=Köln
 *
 * Auth: gemeinsames Secret in ADDRESS_API_TOKEN (.env), als
 * "Authorization: Bearer …" oder ?token=… — analog zu BC_LOOKUP_TOKEN in
 * bc_contacts.php. Ist ADDRESS_API_TOKEN nicht gesetzt, ist der Endpunkt
 * (bewusst) gesperrt, statt unbemerkt offen zu sein.
 *
 * Antwortet IMMER mit JSON (nie HTML), auch bei Fehlern — siehe openapi-bc.yaml
 * für das erwartete Fehlerformat.
 */

define('DHS_API_REQUEST', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/address_directory.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** Token aus Authorization, X-Address-Token oder ?token= lesen. */
function addrApiBearerToken(): string
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) {
            if (strcasecmp((string)$k, 'Authorization') === 0) { $h = (string)$v; break; }
        }
    }
    if (stripos($h, 'Bearer ') === 0) return trim(substr($h, 7));
    $addressToken = (string)($_SERVER['HTTP_X_ADDRESS_TOKEN'] ?? '');
    if ($addressToken !== '') return trim($addressToken);
    return trim((string)($_GET['token'] ?? ''));
}

/** Sendet die Fehler-/Erfolgsantwort im von Drupal erwarteten Format und beendet das Skript. */
function addrApiRespond(int $httpCode, array $body): never
{
    http_response_code($httpCode);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        ?: '{"cities":[],"streets":[],"message":"encoding error"}';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    addrApiRespond(405, ['cities' => [], 'streets' => [], 'message' => 'GET erforderlich']);
}

// ── Auth ──────────────────────────────────────────────────────────────────
$want = (string)env('ADDRESS_API_TOKEN');
$got  = addrApiBearerToken();
if ($want === '' || $got === '' || !hash_equals($want, $got)) {
    addrApiRespond(401, ['cities' => [], 'streets' => [], 'message' => 'unauthorized']);
}

// ── Routing: pretty URL (PATH_INFO/REQUEST_URI) oder Query-Fallback ───────
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$plz  = '';
$streetsOnly = false;

if (preg_match('#/addresses/de/postal-codes/([^/]+)(/streets)?/?$#', $path, $m)) {
    $plz         = urldecode($m[1]);
    $streetsOnly = isset($m[2]) && $m[2] !== '';
} else {
    $plz         = (string)($_GET['plz'] ?? '');
    $streetsOnly = (($_GET['mode'] ?? '') === 'streets');
}

$plz  = addrDirectoryNormalize($plz);
$city = addrDirectoryNormalize((string)($_GET['city'] ?? ''));

try {
    $db = getDb();
    $response = addrAuditRun($db, 'api', ['postal' => $plz, 'city' => $city, 'country' => 'DE'],
        static function () use ($db, $plz, $city, $streetsOnly): array {
        $body = $streetsOnly ? ['streets' => []] : ['cities' => [], 'streets' => []];
        if (!preg_match('/^[0-9]{5}$/D', $plz)) {
            return ['status' => 'invalid', 'http' => 400, 'body' => $body + ['message' => 'Invalid postal code']];
        }
        if ($db->query('SELECT 1 FROM address_database_records WHERE directory_version < 2 LIMIT 1')->fetchColumn() !== false) {
            error_log('address_streets_api: directory migration incomplete');
            return ['status' => 'unavailable', 'http' => 503, 'body' => $body + ['message' => 'Address directory migration incomplete']];
        }
        return ['status' => 'ok', 'http' => 200, 'body' => $streetsOnly
            ? ['streets' => addrDirectoryStreets($db, $plz, $city)]
            : ['cities' => addrDirectoryCities($db, $plz), 'streets' => addrDirectoryStreets($db, $plz)]];
    });
    addrApiRespond($response['http'], $response['body']);
} catch (\Throwable $e) {
    error_log('address_streets_api: ' . $e->getMessage());
    $body = $streetsOnly ? ['streets' => []] : ['cities' => [], 'streets' => []];
    $body['message'] = 'Address lookup failed';
    addrApiRespond(500, $body);
}
