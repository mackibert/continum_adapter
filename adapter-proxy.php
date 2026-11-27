<?php
/**
 * adapter-proxy.php — schlanker Reverse-Proxy vom öffentlichen PWA-Webspace
 * auf den nur intern erreichbaren dhs-adapter (Spring Boot, app01-live:8083).
 *
 * Der Browser ruft ausschließlich same-origin `/adapter/<pfad>` auf; die
 * .htaccess leitet das hierher um (?p=<pfad>). Der interne Host steht NUR in
 * diesem Skript, nie im Client-Bundle.
 *
 * WICHTIG — Sicherheit:
 *  - KEIN offener Proxy: nur die unten gelisteten Pfade/Methoden werden
 *    weitergeleitet (Allowlist). Damit bleibt der interne Adapter geschützt.
 *  - Nur über HTTPS betreiben (es laufen Passwörter/JWT durch).
 *  - Ziel-Host ist fest verdrahtet → kein SSRF über den p-Parameter.
 */

declare(strict_types=1);

// Interner Adapter (ohne Pfad-Präfix). Bei Bedarf via Umgebungsvariable
// überschreibbar, sonst der bekannte interne Host:Port.
$ADAPTER_BASE = getenv('ADAPTER_INTERNAL_BASE') ?: 'http://app01-live:8083';

// Optional erzwingen, dass nur über HTTPS zugegriffen wird. Hinter einem
// TLS-terminierenden Load-Balancer greift X-Forwarded-Proto. Bei Bedarf
// aktivieren:
// $https = !empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
// if (!$https) { http_response_code(400); header('Content-Type: application/json');
//   echo '{"error":"https_required"}'; exit; }

$path   = (string) ($_GET['p'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ── Allowlist: exakt die Endpunkte, die der Client aufruft ──
$ALLOW = [
    'GET' => [
        '#^event/all$#',
        '#^event$#',            // Suche (?location=&von=&bis=&umkreis=)
        '#^users/details$#',    // JWT
        '#^users/mails$#',      // JWT — Mails des Mitglieds
        '#^users/orders$#',     // JWT — Bestellungen des Mitglieds
        // ── Publikations-Shop (contractbutler „warenkorb-system") ──
        '#^item$#',             // Katalog (ItemTO[])
        '#^basket/[^/]+$#',     // Warenkorb anzeigen
        '#^basket/[^/]+/complete$#', // Bestellung abschließen
    ],
    'POST' => [
        '#^users/login$#',
        '#^users/logout$#',     // JWT
        '#^users/requestPasswordReset$#',
        '#^users/changerequest$#', // Datenänderungswunsch → HTML-Mail an Geschäftsstelle
        '#^newsletter/application$#',
        '#^khsnewsletter/application$#',
        '#^push/subscribe$#',
        '#^push/unsubscribe$#',
        // ── Publikations-Shop ──
        '#^basket/add$#',       // Position in den Korb
        '#^shoppingsession_v3$#', // Versandadresse/Session
    ],
];

// SICHERHEIT: /shoppingitems (Katalog-Vollimport, löscht alle Items!) und
// /shoppingitems/backend/bb sind bewusst NICHT gelistet — niemals proxen.

$allowed = false;
foreach ($ALLOW[$method] ?? [] as $pattern) {
    if (preg_match($pattern, $path)) {
        $allowed = true;
        break;
    }
}
if (!$allowed) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"error":"not_found"}';
    exit;
}

// ── Ziel-URL inkl. durchgereichter Query (ohne unseren p-Parameter) ──
$query = $_GET;
unset($query['p']);
$url = rtrim($ADAPTER_BASE, '/') . '/' . $path;
if (!empty($query)) {
    $url .= '?' . http_build_query($query);
}

// ── Header aufbauen: nur den JWT weiterreichen ──
$headers = ['Accept: application/json'];
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($auth !== '') {
    $headers[] = 'Authorization: ' . $auth;
}

$ch = curl_init($url);
$opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT        => 12,
    CURLOPT_FOLLOWLOCATION => false,
];

if ($method === 'POST') {
    $body = file_get_contents('php://input');
    $opts[CURLOPT_POSTFIELDS] = $body === false ? '' : $body;
    $headers[] = 'Content-Type: application/json';
}
$opts[CURLOPT_HTTPHEADER] = $headers;
curl_setopt_array($ch, $opts);

$responseBody = curl_exec($ch);
if ($responseBody === false) {
    $err = curl_error($ch);
    curl_close($ch);
    http_response_code(502);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'upstream_unreachable', 'detail' => $err]);
    exit;
}

$status = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 502;
$ctype  = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'application/json';
curl_close($ch);

http_response_code((int) $status);
header('Content-Type: ' . $ctype);
echo $responseBody;
