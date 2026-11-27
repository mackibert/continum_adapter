<?php
// ======================================================
// DEBUG-VERSION – schreibt alles in eine Logdatei
// ======================================================

// ------------------------------------------------------
// KONFIGURATION / DEFAULTS
// ------------------------------------------------------
// Fallback-URL, wenn weder successURL noch callback gesetzt sind
// (z. B. wenn der User direkt über den Einstieg kommt)
const DEFAULT_SUCCESS_URL = 'https://www.herzstiftung.de/spenden/danke';

// Fallback-URL bei Backend-Fehlern (5xx) oder kaputten Redirect-Zielen
const DEFAULT_ERROR_URL   = 'https://www.herzstiftung.de/spenden/fehler';

// Defaults für einzelne Felder, falls das Backend strikt ist
const DEFAULT_AMOUNT      = '0';
const DEFAULT_TITLE       = '';          // leer = nicht übergeben
const DEFAULT_HOUSENUMBER = '';          // leer = nicht übergeben

// ------------------------------------------------------
// FRB PRE-VALIDATION
// ------------------------------------------------------
// Der eigentliche Java-Backend-Bug: processFRBData() ruft data.get(0) auf,
// ohne zu prüfen, ob das Array leer ist. Wenn FRB für einen unbekannten/
// verbrauchten Token {"data": []} zurückgibt, crasht das Backend mit
// "Ein Laufzeitfehler ist aufgetreten" (JSONException: JSONArray[0] not found).
//
// Workaround: Wir rufen die FRB-API direkt aus dem Proxy, BEVOR wir das
// Java-Backend behelligen. Wenn FRB keine Daten liefert, leiten wir den
// Nutzer sofort mit einer sinnvollen Fehlerbegründung um.
//
// Credentials stammen aus UserController.java (getDataFromFRB).
const FRB_PREVALIDATE_ENABLED = true;
const FRB_API_URL             = 'https://api.fundraisingbox.com/v1/transactions.json';
const FRB_API_USER            = 'lzsqhdxnwe16j5x4ss4cf7refmg4i4dl';
const FRB_API_PASS            = 'X';
const FRB_API_TIMEOUT         = 8;       // Sekunden

$debugLog = [];
$debugStartTime = microtime(true);
$debugLogFile = __DIR__ . '/proxy_debug.log';

function dbg($label, $value = '---') {
    global $debugLog, $debugStartTime, $debugLogFile;
    $elapsed = round((microtime(true) - $debugStartTime) * 1000, 2);
    $entry = "[+{$elapsed}ms] {$label}";
    if ($value !== '---') {
        $entry .= ": " . (is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
    $debugLog[] = $entry;
    file_put_contents($debugLogFile, date('Y-m-d H:i:s') . " " . $entry . "\n", FILE_APPEND | LOCK_EX);
}

// Log-Trenner für neuen Request
file_put_contents($debugLogFile,
    "\n" . str_repeat('=', 80) . "\n"
    . "=== NEW REQUEST at " . date('Y-m-d H:i:s T') . " ===\n"
    . str_repeat('=', 80) . "\n",
    FILE_APPEND | LOCK_EX
);

function dumpDebugAndExit($httpCode = null) {
    global $debugLog;
    if ($httpCode) {
        http_response_code($httpCode);
    }
    echo "<pre style='background:#111;color:#0f0;padding:20px;font-size:13px;white-space:pre-wrap;'>\n";
    echo "========== PROXY DEBUG LOG ==========\n\n";
    foreach ($debugLog as $line) {
        echo htmlspecialchars($line) . "\n";
    }
    echo "\n========== END DEBUG LOG ==========\n";
    echo "</pre>";
    exit;
}

/**
 * Baut einen Query-String aus einem assoziativen Array.
 *
 * WICHTIG: Das Spring-Backend hat die Parameter als @RequestParam ohne
 * required=false deklariert. Fehlende Parameter werfen beim Binding eine
 * MissingServletRequestParameterException (→ "Ein unerwarteter Fehler").
 * Deshalb werden Keys, die in $alwaysInclude stehen, IMMER gesendet –
 * auch mit leerem Wert. Nur null-Werte werden ausgelassen.
 *
 * @param array $params          Key => Value Paare
 * @param array $alwaysInclude   Keys, die auch mit leerem String geschickt werden müssen
 */
function buildQueryString(array $params, array $alwaysInclude = []): string {
    $parts = [];
    $always = array_flip($alwaysInclude);
    foreach ($params as $key => $value) {
        if ($value === null) continue;
        // Leere Strings nur auslassen, wenn der Key NICHT als pflicht-präsent markiert ist
        if (is_string($value) && trim($value) === '' && !isset($always[$key])) continue;
        $parts[] = rawurlencode($key) . '=' . rawurlencode((string)$value);
    }
    return $parts ? '?' . implode('&', $parts) : '';
}

/**
 * Hängt einen `reason`-Query-Parameter an eine URL, ohne bestehende Query-Strings
 * zu zerstören. Nützlich für /spenden/fehler?reason=token_invalid etc.
 */
function urlWithReason(string $url, string $reason): string {
    if ($reason === '') return $url;
    $sep = (strpos($url, '?') === false) ? '?' : '&';
    return $url . $sep . 'reason=' . rawurlencode($reason);
}

/**
 * Redirectet auf eine Fallback-URL und beendet das Skript.
 * Wird verwendet, wenn wir sonst im "Invalid redirect URL"-Fehler landen würden.
 * Der $reason wird sowohl ins Log geschrieben als auch (optional) als
 * Query-Parameter an die Ziel-URL angehängt, damit die Fehlerseite
 * differenzieren kann (z. B. "token_invalid" vs. "backend_down").
 */
function fallbackRedirect(string $url, string $reason, bool $appendReasonToUrl = true): void {
    dbg("FALLBACK REDIRECT", "reason={$reason}, url={$url}");
    $finalUrl = $appendReasonToUrl ? urlWithReason($url, $reason) : $url;
    if (isset($_GET['debug']) && $_GET['debug'] == '1') {
        dbg("  [DEBUG MODE] would redirect to", $finalUrl);
        dumpDebugAndExit(200);
    }
    header('Location: ' . $finalUrl, true, 302);
    exit;
}

/**
 * Ruft die FRB-API direkt auf und prüft, ob zu dem Token überhaupt
 * Transaktionsdaten vorliegen. Gibt ein Array zurück:
 *   [
 *     'ok'           => bool,    // true = Token valide und Daten vorhanden
 *     'reason'       => string,  // Kurzer Grund bei ok=false
 *     'httpCode'     => int,
 *     'dataCount'    => int,     // Anzahl Einträge in data[]
 *     'errorMessage' => string,  // Nur bei Netzwerk-/Parse-Fehlern
 *   ]
 *
 * WICHTIG: Diese Methode ruft nur einen GET-Endpoint auf (transactions.json).
 * Sie verbraucht keinen One-Time-Token – FRB betrachtet das Lesen von
 * Transaktionen als idempotente Operation. Verifikation erfolgt durch
 * Beobachtung: Mehrfach-Aufrufe derselben transaction_id liefern immer
 * dieselben Daten.
 */
function preValidateFRBToken(string $token): array {
    $url = FRB_API_URL . '?criteria[token]=' . rawurlencode($token);
    dbg("  FRB PREVALIDATE: calling", $url);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, FRB_API_TIMEOUT);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
    curl_setopt($ch, CURLOPT_USERPWD, FRB_API_USER . ':' . FRB_API_PASS);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);

    $t0       = microtime(true);
    $response = curl_exec($ch);
    $duration = round((microtime(true) - $t0) * 1000, 2);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    dbg("  FRB PREVALIDATE: HTTP Code", $httpCode);
    dbg("  FRB PREVALIDATE: duration", "{$duration}ms");

    if ($response === false) {
        dbg("  FRB PREVALIDATE: cURL failed", $curlErr);
        return [
            'ok'           => false,
            'reason'       => 'frb_unreachable',
            'httpCode'     => 0,
            'dataCount'    => 0,
            'errorMessage' => $curlErr,
        ];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        dbg("  FRB PREVALIDATE: non-2xx response", substr($response, 0, 500));
        return [
            'ok'           => false,
            'reason'       => 'frb_http_' . $httpCode,
            'httpCode'     => $httpCode,
            'dataCount'    => 0,
            'errorMessage' => "FRB returned HTTP {$httpCode}",
        ];
    }

    $parsed = json_decode($response, true);
    if (!is_array($parsed)) {
        dbg("  FRB PREVALIDATE: JSON parse failed", substr($response, 0, 500));
        return [
            'ok'           => false,
            'reason'       => 'frb_bad_json',
            'httpCode'     => $httpCode,
            'dataCount'    => 0,
            'errorMessage' => 'Could not parse FRB response as JSON',
        ];
    }

    $data      = $parsed['data'] ?? null;
    $dataCount = (is_array($data)) ? count($data) : 0;
    dbg("  FRB PREVALIDATE: data array count", $dataCount);

    if ($dataCount === 0) {
        // Das ist der genau-eine Fall, der den Java-500er auslöst.
        dbg("  FRB PREVALIDATE: EMPTY DATA → would crash Java-Backend");
        return [
            'ok'           => false,
            'reason'       => 'token_invalid',
            'httpCode'     => $httpCode,
            'dataCount'    => 0,
            'errorMessage' => '',
        ];
    }

    // Optional: erstes Record ins Log schreiben (gekürzt)
    $firstSummary = [];
    if (isset($data[0]) && is_array($data[0])) {
        $first = $data[0];
        $firstSummary = [
            'transaction_id' => $first['transaction_id'] ?? null,
            'email'          => $first['email']          ?? null,
            'source_name'    => $first['source_name']    ?? null,
            'amount'         => $first['amount']         ?? null,
            'created_at'     => $first['created_at']     ?? null,
        ];
    }
    dbg("  FRB PREVALIDATE: first record summary", $firstSummary);

    return [
        'ok'           => true,
        'reason'       => '',
        'httpCode'     => $httpCode,
        'dataCount'    => $dataCount,
        'errorMessage' => '',
    ];
}

// ======================================================
// START
// ======================================================
dbg("=== PROXY SCRIPT START ===");
dbg("PHP Version", phpversion());
dbg("Server Time", date('Y-m-d H:i:s T'));
dbg("Request Method", $_SERVER['REQUEST_METHOD'] ?? 'unknown');
dbg("Request URI", $_SERVER['REQUEST_URI'] ?? 'unknown');
dbg("Query String (raw)", $_SERVER['QUERY_STRING'] ?? 'empty');
dbg("HTTP Host", $_SERVER['HTTP_HOST'] ?? 'unknown');
dbg("Remote Addr", $_SERVER['REMOTE_ADDR'] ?? 'unknown');
dbg("User Agent", $_SERVER['HTTP_USER_AGENT'] ?? 'unknown');

// Alle GET-Parameter loggen
dbg("=== ALL \$_GET PARAMETERS ===");
foreach ($_GET as $k => $v) {
    dbg("  \$_GET['{$k}']", $v);
}
dbg("  (Total GET params)", count($_GET));

// ======================================================
// Pflichtparameter prüfen
// ======================================================
dbg("=== CHECKING REQUIRED PARAMS ===");
$required = ['target', 'token', 'amount'];
foreach ($required as $param) {
    $present = isset($_GET[$param]) && trim($_GET[$param]) !== '';
    $val = isset($_GET[$param]) ? $_GET[$param] : '(NOT SET)';
    dbg("  Required '{$param}'", "present=" . ($present ? 'YES' : 'NO') . ", value='{$val}'");
    if (!$present) {
        dbg("FATAL: Missing mandatory parameter", $param);
        // statt 400-Seite: freundlicher Redirect zur Fehler-URL
        fallbackRedirect(DEFAULT_ERROR_URL, "missing_param_{$param}");
    }
}
dbg("All required params present");

// ======================================================
// Roh-Parameter auslesen (mit Defaults)
// ======================================================
dbg("=== RAW PARAMETER VALUES ===");
$target      = trim($_GET['target']);
$tokenRaw    = trim($_GET['token']);
$emailRaw    = trim($_GET['email']       ?? '');
$amountRaw   = trim($_GET['amount']);
$successRaw  = trim($_GET['successURL']  ?? '');
$callbackRaw = trim($_GET['callback']    ?? '');
$titleRaw    = trim($_GET['title']       ?? DEFAULT_TITLE);
$jwtRaw      = trim($_GET['jwt']         ?? '');
$usageRaw    = trim($_GET['usage']       ?? '');
$houseRaw    = trim($_GET['housenumber'] ?? DEFAULT_HOUSENUMBER);

// --- amount validieren / defaulten ---
if (!is_numeric($amountRaw) || (float)$amountRaw < 0) {
    dbg("  WARNING: amount '{$amountRaw}' not numeric – using DEFAULT_AMOUNT", DEFAULT_AMOUNT);
    $amountRaw = DEFAULT_AMOUNT;
}

// --- email validieren (nur bei target=member relevant) ---
if ($target === 'member') {
    if ($emailRaw === '' || !filter_var($emailRaw, FILTER_VALIDATE_EMAIL)) {
        dbg("FATAL: invalid/missing email for target=member", $emailRaw);
        fallbackRedirect(DEFAULT_ERROR_URL, "invalid_email");
    }
}

dbg("  target", $target);
dbg("  tokenRaw", $tokenRaw);
dbg("  tokenRaw (hex)", bin2hex($tokenRaw));
dbg("  tokenRaw (strlen)", strlen($tokenRaw));
dbg("  emailRaw", $emailRaw);
dbg("  amountRaw", $amountRaw);
dbg("  successRaw", $successRaw);
dbg("  callbackRaw", $callbackRaw);
dbg("  titleRaw", $titleRaw);
dbg("  jwtRaw", $jwtRaw ? substr($jwtRaw, 0, 50) . '...[truncated]' : '(empty)');
dbg("  usageRaw", $usageRaw);
dbg("  houseRaw", $houseRaw);

// ======================================================
// Token bereinigen
// ======================================================
dbg("=== TOKEN CLEANUP ===");
$tokenClean = $tokenRaw;
$extraQuery = '';
$extraParsed = [];
$hasQuestionMark = strpos($tokenRaw, '?') !== false;
dbg("  Token contains '?'", $hasQuestionMark ? 'YES at pos ' . strpos($tokenRaw, '?') : 'NO');

if ($hasQuestionMark) {
    list($tokenClean, $rest) = explode('?', $tokenRaw, 2);
    dbg("  tokenClean (before '?')", $tokenClean);
    dbg("  rest (after '?')", $rest);
    if ($rest !== '') {
        parse_str($rest, $extraParsed);
        dbg("  extraQuery parsed", $extraParsed);
    }
} else {
    dbg("  Token clean (no '?' found)", $tokenClean);
}

dbg("  FINAL tokenClean", $tokenClean);
dbg("  FINAL tokenClean rawurlencode'd", rawurlencode($tokenClean));
dbg("  FINAL extraQuery (parsed)", $extraParsed ?: '(empty)');

// ======================================================
// PRE-VALIDATION: FRB direkt fragen, ob der Token Daten hat
// ======================================================
// Hintergrund: Das Java-Backend (UserController.processFRBData Zeile 2000)
// ruft data.get(0) ohne Längen-Prüfung auf. Bei leerem data-Array crasht
// es mit HTTP 500 "Ein Laufzeitfehler ist aufgetreten". Wir fangen das
// hier ab, indem wir FRB selbst anfragen und bei fehlenden Daten sofort
// umleiten – ohne das Java-Backend überhaupt zu behelligen.
if (FRB_PREVALIDATE_ENABLED) {
    dbg("=== FRB PRE-VALIDATION ===");
    $frbCheck = preValidateFRBToken($tokenClean);

    if (!$frbCheck['ok']) {
        dbg("  FRB PRE-VALIDATION FAILED", $frbCheck);

        // Bei einem leeren data-Array ist der Token ungültig/verbraucht.
        // Bei Netzwerk-/Auth-Fehlern ist FRB selbst nicht erreichbar –
        // in diesem Fall versuchen wir trotzdem, das Java-Backend zu
        // kontaktieren (es könnte einen Fallback haben oder der Fehler
        // war transient).
        if ($frbCheck['reason'] === 'token_invalid') {
            // Harter Abbruch: kein Java-Call, direkt Fehler-Redirect.
            fallbackRedirect(DEFAULT_ERROR_URL, 'token_invalid');
        } else {
            dbg("  FRB unreachable/error – will still try Java backend as fallback");
            // Kein Abbruch, Flow läuft weiter zum Java-Backend-Call.
        }
    } else {
        dbg("  FRB PRE-VALIDATION OK", "dataCount={$frbCheck['dataCount']}");
    }
} else {
    dbg("FRB PRE-VALIDATION DISABLED (FRB_PREVALIDATE_ENABLED=false)");
}

// ======================================================
// Ziel-URL bauen
// ======================================================
dbg("=== BUILDING TARGET URL ===");
$targetUrl  = null;
$successURL = $successRaw;

if ($target === 'donation') {
    dbg("  Target type", "DONATION");

    // Parameter zusammenstellen.
    // $alwaysInclude: Spring-@RequestParam, die IMMER präsent sein müssen (auch leer).
    $params = array_merge([
        'amount'      => $amountRaw,
        'successURL'  => $successRaw,
        'jwt'         => $jwtRaw,
        'usage'       => $usageRaw,
        'housenumber' => $houseRaw,
    ], $extraParsed);
    $alwaysInclude = ['amount', 'successURL', 'jwt', 'usage', 'housenumber'];

    $targetUrl = "http://localhost:8082/users/frb/donation/"
        . rawurlencode($tokenClean)
        . buildQueryString($params, $alwaysInclude);

    dbg("  URL components (alle Pflichtfelder präsent, auch leer)", $params);

} elseif ($target === 'member') {
    dbg("  Target type", "MEMBER");

    $params = array_merge([
        'email'       => $emailRaw,
        'amount'      => $amountRaw,
        'callback'    => $callbackRaw,
        'housenumber' => $houseRaw,
        'title'       => $titleRaw,
    ], $extraParsed);
    $alwaysInclude = ['email', 'amount', 'callback', 'housenumber', 'title'];

    $targetUrl = "http://localhost:8082/users/frb/register/"
        . rawurlencode($tokenClean)
        . buildQueryString($params, $alwaysInclude);

    // Für späteren Redirect: callback hat Priorität, sonst successURL, sonst Default
    if ($callbackRaw !== '') {
        $successURL = $callbackRaw;
        dbg("  successURL overridden with callbackRaw", $successURL);
    }

    dbg("  URL components (alle Pflichtfelder präsent, auch leer)", $params);

} else {
    dbg("FATAL: Invalid target value", $target);
    fallbackRedirect(DEFAULT_ERROR_URL, "invalid_target");
}

// Finaler Fallback für successURL
if ($successURL === '') {
    $successURL = DEFAULT_SUCCESS_URL;
    dbg("  successURL was empty – using DEFAULT_SUCCESS_URL", $successURL);
}

dbg("  FINAL targetUrl", $targetUrl);
dbg("  FINAL targetUrl (strlen)", strlen($targetUrl));
dbg("  successURL for later redirect", $successURL);

// ======================================================
// cURL-Request ausführen
// ======================================================
dbg("=== CURL REQUEST ===");
dbg("  Initializing cURL to", $targetUrl);

$ch = curl_init($targetUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);  // NICHT folgen – OTT darf nicht verbraucht werden!
curl_setopt($ch, CURLOPT_MAXREDIRS, 0);
curl_setopt($ch, CURLOPT_TIMEOUT, 30);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

// Header des Backends mitloggen
$responseHeaders = [];
curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($curl, $header) use (&$responseHeaders) {
    $len = strlen($header);
    $trimmed = trim($header);
    if ($trimmed !== '') {
        $responseHeaders[] = $trimmed;
    }
    return $len;
});

dbg("  cURL options set: FOLLOWLOCATION=false, TIMEOUT=30");
dbg("  Executing cURL...");

$curlStartTime = microtime(true);
$response = curl_exec($ch);
$curlDuration = round((microtime(true) - $curlStartTime) * 1000, 2);
dbg("  cURL execution time", "{$curlDuration}ms");

if ($response === false) {
    $curlError  = curl_error($ch);
    $curlErrno  = curl_errno($ch);
    dbg("FATAL: cURL failed");
    dbg("  curl_error()", $curlError);
    dbg("  curl_errno()", $curlErrno);
    curl_close($ch);
    // Backend unerreichbar → Fehler-URL
    fallbackRedirect(DEFAULT_ERROR_URL, "backend_unreachable");
}

$httpCode         = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$redirectUrl_curl = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
$totalTime        = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
$primaryIp        = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
$contentType      = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);

dbg("  cURL SUCCESS");
dbg("  HTTP Code", $httpCode);
dbg("  Redirect URL (from curl_getinfo)", $redirectUrl_curl ?: '(none)');
dbg("  Total time (curl)", $totalTime . "s");
dbg("  Primary IP", $primaryIp);
dbg("  Content-Type", $contentType);
dbg("  Response body length", strlen($response));
dbg("  Response body (first 2000 chars)", substr($response, 0, 2000));

dbg("  === RESPONSE HEADERS FROM BACKEND ===");
foreach ($responseHeaders as $i => $h) {
    dbg("    [{$i}]", $h);
}

curl_close($ch);

// ======================================================
// Redirect-Ziel bestimmen
// ======================================================
dbg("=== DETERMINING REDIRECT URL ===");
dbg("  Backend HTTP Code", $httpCode);

$redirectUrl = null;

// Fall 0: Backend-Fehler (5xx) → direkt auf Fehler-URL
if ($httpCode >= 500) {
    dbg("  Backend returned 5xx ({$httpCode}) – using DEFAULT_ERROR_URL");
    $redirectUrl = urlWithReason(DEFAULT_ERROR_URL, 'backend_error');
}

// Fall 1: Backend hat einen Redirect zurückgegeben (3xx)
if (empty($redirectUrl) && $httpCode >= 300 && $httpCode < 400) {
    dbg("  Backend returned a redirect ({$httpCode})");

    // Location-Header aus den gesammelten Response-Headers extrahieren
    foreach ($responseHeaders as $h) {
        if (stripos($h, 'Location:') === 0) {
            $redirectUrl = trim(substr($h, 9));
            dbg("  DECISION: Using Location header from backend {$httpCode} response", $redirectUrl);
            break;
        }
    }

    // Fallback: curl_getinfo REDIRECT_URL
    if (empty($redirectUrl) && !empty($redirectUrl_curl)) {
        $redirectUrl = $redirectUrl_curl;
        dbg("  DECISION: Using CURLINFO_REDIRECT_URL as fallback", $redirectUrl);
    }

    if (empty($redirectUrl)) {
        dbg("  WARNING: Backend returned {$httpCode} but no Location header found!");
    }
}

// Fall 2: 4xx vom Backend → ebenfalls auf Fehler-URL
if (empty($redirectUrl) && $httpCode >= 400 && $httpCode < 500) {
    dbg("  Backend returned 4xx ({$httpCode}) – using DEFAULT_ERROR_URL");
    $redirectUrl = urlWithReason(DEFAULT_ERROR_URL, 'backend_4xx');
}

// Fall 3: 2xx oder alles andere → successURL verwenden
if (empty($redirectUrl)) {
    $redirectUrl = $successURL;
    dbg("  DECISION: No redirect from backend (HTTP {$httpCode}), using successURL/callback", $redirectUrl);

    // Dekodierungs-Check
    $isEncoded = preg_match('~^https?%3A%2F%2F~i', $redirectUrl);
    dbg("  successURL appears URL-encoded?", $isEncoded ? 'YES' : 'NO');
    if ($isEncoded) {
        $beforeDecode = $redirectUrl;
        $redirectUrl = urldecode($redirectUrl);
        dbg("  Decoded from", $beforeDecode);
        dbg("  Decoded to", $redirectUrl);
    }
}

dbg("  FINAL redirectUrl", $redirectUrl);
dbg("  redirectUrl strlen", strlen($redirectUrl));

// Sicherheitscheck – falls am Ende trotz allem nichts Brauchbares rauskommt,
// NICHT mehr mit 400 abbrechen, sondern auf DEFAULT_ERROR_URL gehen
$isAbsoluteUrl = preg_match('~^https?://~i', $redirectUrl);
dbg("  Is absolute http(s) URL?", $isAbsoluteUrl ? 'YES' : 'NO');

if (!$isAbsoluteUrl) {
    dbg("WARN: redirectUrl is NOT a valid absolute URL – using DEFAULT_ERROR_URL");
    dbg("  redirectUrl hex dump", bin2hex((string)$redirectUrl));
    $redirectUrl = urlWithReason(DEFAULT_ERROR_URL, 'invalid_redirect');
}

// ======================================================
// Parse redirect URL für Details
// ======================================================
dbg("=== REDIRECT URL ANALYSIS ===");
$parsed = parse_url($redirectUrl);
dbg("  parse_url() result", $parsed);
if (isset($parsed['query'])) {
    parse_str($parsed['query'], $queryParams);
    dbg("  Query parameters in redirect URL", $queryParams);
}

// ======================================================
// REDIRECT AUSFÜHREN
// ======================================================
dbg("=== ABOUT TO REDIRECT ===");
dbg("  Sending: Location: " . $redirectUrl);
dbg("  HTTP response code: 302");

// DEBUG-MODUS: &debug=1 an die URL hängen
if (isset($_GET['debug']) && $_GET['debug'] == '1') {
    dbg("  *** DEBUG MODE ACTIVE – NOT REDIRECTING, SHOWING LOG ***");
    dumpDebugAndExit(200);
} else {
    dbg("  Redirecting now...");
    dbg("=== REQUEST COMPLETE – REDIRECTING ===");
    header('Location: ' . $redirectUrl, true, 302);
    exit;
}
