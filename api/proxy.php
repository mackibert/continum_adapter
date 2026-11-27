<?php
declare(strict_types=1);

// Ziel (lokaler Spring Boot)
$backendBase = 'http://127.0.0.1:8082';

// Welche Pfade dürfen durch?
$prefix = '/api';                 // Aufruf: /proxy.php/api/...
$incomingUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($incomingUri, PHP_URL_PATH) ?? '/';

// Pfad hinter /proxy.php extrahieren
// Beispiel: /proxy.php/api/foo -> /api/foo
$script = $_SERVER['SCRIPT_NAME'] ?? '/proxy.php';
$rest = substr($path, strlen($script));        // z.B. /api/foo
if ($rest === false || $rest === '') $rest = '/';

if (!str_starts_with($rest, $prefix)) {
  http_response_code(400);
  header('Content-Type: text/plain; charset=utf-8');
  echo "Bad request: only $prefix/* is allowed";
  exit;
}

// Ziel-URL zusammensetzen (inkl. Querystring)
$query = $_SERVER['QUERY_STRING'] ?? '';
$targetUrl = $backendBase . $rest . ($query ? ('?' . $query) : '');

// Methode + Body übernehmen
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = file_get_contents('php://input');

// Header übernehmen (gefiltert)
$reqHeaders = [];
foreach (getallheaders() ?: [] as $k => $v) {
  $lk = strtolower($k);
  // Hop-by-hop Header rausfiltern
  if (in_array($lk, ['host','connection','content-length','accept-encoding'], true)) continue;
  $reqHeaders[] = $k . ': ' . $v;
}
// Forwarded Infos hinzufügen
$reqHeaders[] = 'X-Forwarded-Proto: https';
$reqHeaders[] = 'X-Forwarded-Host: ' . ($_SERVER['HTTP_HOST'] ?? '');
$reqHeaders[] = 'X-Forwarded-For: ' . ($_SERVER['REMOTE_ADDR'] ?? '');

$ch = curl_init($targetUrl);
curl_setopt_array($ch, [
  CURLOPT_CUSTOMREQUEST => $method,
  CURLOPT_HTTPHEADER => $reqHeaders,
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HEADER => true,              // wir wollen Response-Header weiterreichen
  CURLOPT_POSTFIELDS => $body,
  CURLOPT_TIMEOUT => 60,
]);

$resp = curl_exec($ch);
if ($resp === false) {
  http_response_code(502);
  header('Content-Type: text/plain; charset=utf-8');
  echo "Proxy error: " . curl_error($ch);
  exit;
}

$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);

$rawHeaders = substr($resp, 0, $headerSize);
$respBody = substr($resp, $headerSize);

// Status setzen
http_response_code($status);

// Response-Header weiterreichen (gefiltert)
foreach (explode("\r\n", trim($rawHeaders)) as $line) {
  if ($line === '' || str_starts_with($line, 'HTTP/')) continue;
  $lk = strtolower($line);
  // Hop-by-hop raus
  if (str_starts_with($lk, 'transfer-encoding:')) continue;
  if (str_starts_with($lk, 'connection:')) continue;
  header($line, false);
}

echo $respBody;
