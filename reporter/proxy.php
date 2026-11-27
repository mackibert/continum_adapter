<?php
/**
 * DHS Reporter – Apache Reverse-Proxy
 *
 * Lege diese Datei (+ proxy.htaccess als .htaccess) in ein beliebiges
 * Apache-Verzeichnis. Der DHS-Reporter PHP-Server muss lokal laufen:
 *
 *   php -S 127.0.0.1:8080 /pfad/zu/DHS-Reporter/index.php
 *
 * WICHTIG: 127.0.0.1 statt localhost verwenden – localhost löst je nach
 * System auf IPv6 (::1) auf, der Built-in Server bindet aber nur IPv4.
 *
 * Zugriff dann über: https://dein-server.de/dhs-reporter/
 */

define('BACKEND_URL', 'http://127.0.0.1:8080');

// ── Pfad berechnen ─────────────────────────────────────────────────────────
// Basis ermitteln über __DIR__ vs DOCUMENT_ROOT (zuverlässiger als SCRIPT_NAME,
// das der PHP Built-in Server falsch setzt):
//   proxy.php in /var/www/html/dhs-reporter/ → base = /dhs-reporter
//   proxy.php direkt im DOCUMENT_ROOT        → base = ''

$docRoot = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/');
$base    = ($docRoot !== '' && str_starts_with(__DIR__, $docRoot))
    ? substr(__DIR__, strlen($docRoot))
    : '';
$base = rtrim($base, '/');

$requestUri = $_SERVER['REQUEST_URI'];

$forwardPath = ($base !== '' && str_starts_with($requestUri, $base))
    ? substr($requestUri, strlen($base))
    : $requestUri;

if (!str_starts_with($forwardPath, '/')) {
    $forwardPath = '/' . $forwardPath;
}

$target = BACKEND_URL . $forwardPath;

// ── Request-Body ───────────────────────────────────────────────────────────
$body = file_get_contents('php://input') ?: '';

// ── Request-Header sammeln ─────────────────────────────────────────────────
$skipRequest = ['host', 'connection', 'keep-alive', 'accept-encoding', 'content-length'];
$reqHeaders  = [];
foreach (getallheaders() as $name => $value) {
    if (!in_array(strtolower($name), $skipRequest, true)) {
        $reqHeaders[] = "$name: $value";
    }
}

// ── Anfrage weiterleiten ───────────────────────────────────────────────────
if (extension_loaded('curl')) {
    $ch = curl_init($target);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $_SERVER['REQUEST_METHOD'],
        CURLOPT_HTTPHEADER     => $reqHeaders,
        CURLOPT_POSTFIELDS     => $body !== '' ? $body : null,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hLen = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    // curl_close() ist seit PHP 8.5 deprecated und seit 8.0 ein No-op

    if ($raw === false) {
        http_response_code(502);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Backend nicht erreichbar: ' . $err]);
        exit;
    }

    http_response_code($code);

    $skip         = ['transfer-encoding', 'connection', 'keep-alive', 'content-length'];
    $multiVal     = ['set-cookie', 'link', 'vary'];
    $contentType  = '';
    foreach (explode("\r\n", substr($raw, 0, $hLen)) as $line) {
        if (!str_contains($line, ':')) continue;
        [$name, $val] = explode(':', $line, 2);
        $lower = strtolower(trim($name));
        if ($lower === 'content-type') $contentType = strtolower(trim($val));
        if (in_array($lower, $skip, true)) continue;
        // Set-Cookie u.ä. dürfen mehrfach vorkommen → nicht ersetzen
        $replace = !in_array($lower, $multiVal, true);
        header("$name:$val", $replace);
    }

    $responseBody = substr($raw, $hLen);
    if ($base !== '' && str_contains($contentType, 'text/html')) {
        $responseBody = str_replace('<head>', '<head><base href="' . $base . '/">', $responseBody);
    }
    echo $responseBody;

} else {
    // Fallback: file_get_contents / stream
    $opts = [
        'method'          => $_SERVER['REQUEST_METHOD'],
        'header'          => implode("\r\n", $reqHeaders),
        'content'         => $body,
        'follow_location' => false,
        'ignore_errors'   => true,
        'timeout'         => 30,
    ];
    $ctx      = stream_context_create(['http' => $opts]);
    $response = @file_get_contents($target, false, $ctx);

    if ($response === false) {
        http_response_code(502);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Backend nicht erreichbar']);
        exit;
    }

    $skip        = ['transfer-encoding', 'connection', 'keep-alive', 'content-length'];
    $multiVal    = ['set-cookie', 'link', 'vary'];
    $contentType = '';
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            http_response_code((int) $m[1]);
        } elseif (str_contains($line, ':')) {
            [$name, $val] = explode(':', $line, 2);
            $lower = strtolower(trim($name));
            if ($lower === 'content-type') $contentType = strtolower(trim($val));
            if (in_array($lower, $skip, true)) continue;
            $replace = !in_array($lower, $multiVal, true);
            header($line, $replace);
        }
    }

    if ($base !== '' && str_contains($contentType, 'text/html')) {
        $response = str_replace('<head>', '<head><base href="' . $base . '/">', $response);
    }
    echo $response;
}
