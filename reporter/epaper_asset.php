<?php
/**
 * Static ePaper gateway: uploaded files are only streamed, never executed.
 */
$route = $_SERVER['PATH_INFO'] ?? '';
$preview = str_starts_with($route, '/preview/');
define('DHS_API_REQUEST', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/epaper_security.php';

header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: sandbox allow-scripts; object-src 'none'; base-uri 'none'");
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
// Sandboxed HTML has an opaque origin; its static asset fetches need CORS.
header('Access-Control-Allow-Origin: *');

$requestPath = rawurldecode(explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0]);
if (preg_match('~(?:^|/)\.\.?(?:/|$)|//|[\\\\\x00-\x1f\x7f]~', $requestPath)) {
    http_response_code(404);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
try {
    $dirs = epStorageDirectories();
    if ($preview) {
        if (!preg_match('~^/preview/([a-z0-9][a-z0-9-]{0,80})/([0-9]{10}-[a-f0-9]{64})/(.*)$~D', $route, $match)
            || !epPreviewTokenIsValid($dirs, $match[1], $match[2])) {
            http_response_code(403);
            exit;
        }
        $base = $dirs['admin'] . '/' . $match[1];
        $relative = $match[3];
    } elseif (str_starts_with($route, '/published/')) {
        $base = $dirs['published'];
        $relative = substr($route, strlen('/published/'));
    } else {
        http_response_code(404);
        exit;
    }
} catch (RuntimeException $e) {
    error_log('ePaper delivery: ' . $e->getMessage());
    http_response_code(503);
    exit('ePaper-Speicher nicht verfügbar.');
}

$asset = epResolveAsset($base, $relative);
if ($asset === null) {
    http_response_code(404);
    exit;
}
if (isset($asset['redirect'])) {
    header('Location: ' . rawurlencode(basename($route)) . '/', true, 308);
    exit;
}
$stream = fopen($asset['path'], 'rb');
if ($stream === false) {
    error_log('ePaper delivery: Datei nicht lesbar.');
    http_response_code(500);
    exit;
}
$size = fstat($stream)['size'];
$start = 0; $end = $size - 1;
header('Content-Type: ' . $asset['mime']);
header('Accept-Ranges: bytes');
if (isset($_SERVER['HTTP_RANGE']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $range = $_SERVER['HTTP_RANGE'];
    if (!preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $match) || $size === 0 || ($match[1] === '' && $match[2] === '')) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        fclose($stream);
        exit;
    }
    if ($match[1] === '') {
        $start = max(0, $size - (int) $match[2]);
    } else {
        $start = (int) $match[1];
        $end = $match[2] === '' ? $end : min($end, (int) $match[2]);
    }
    if ($start > $end || $start >= $size) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        fclose($stream);
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
header('Content-Length: ' . ($end - $start + 1));
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    fseek($stream, $start);
    $remaining = $end - $start + 1;
    while ($remaining > 0 && !feof($stream)) {
        $chunk = fread($stream, min(65536, $remaining));
        if ($chunk === false || $chunk === '') {
            error_log('ePaper delivery: Dateiübertragung unvollständig.');
            break;
        }
        echo $chunk;
        $remaining -= strlen($chunk);
    }
}
fclose($stream);
