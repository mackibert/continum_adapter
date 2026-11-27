<?php
/**
 * PHP built-in server router.
 * Start with: php -S localhost:8080 router.php
 *
 * /api/* → api/index.php
 * Static files in www/ → served directly
 * Everything else → www/index.html (SPA fallback)
 */

$uri  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = __DIR__;

// ── API ───────────────────────────────────────────────────────────────────────
if (str_starts_with($uri, '/api')) {
    // Strip /api prefix so api/index.php sees just the route name
    $stripped = ltrim(substr($uri, 4), '/');
    $_SERVER['REQUEST_URI'] = '/' . $stripped . (isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : '');
    require $root . '/api/index.php';
    return;
}

// ── Static files from www/ ───────────────────────────────────────────────────
$file = $root . '/www' . $uri;
if (is_file($file)) {
    // Set correct MIME type for JS modules (PHP built-in server doesn't always get this right)
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'js'   => 'application/javascript',
        'mjs'  => 'application/javascript',
        'css'  => 'text/css',
        'html' => 'text/html; charset=utf-8',
        'json' => 'application/json',
        'svg'  => 'image/svg+xml',
        'png'  => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'woff' => 'font/woff',
        'woff2'=> 'font/woff2',
        default => null,
    };
    if ($mime) {
        header('Content-Type: ' . $mime);
        readfile($file);
        return;
    }
    return false; // let built-in server handle unknown types
}

// ── SPA fallback ──────────────────────────────────────────────────────────────
$index = $root . '/www/index.html';
if (is_file($index)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($index);
} else {
    http_response_code(404);
    echo 'www/index.html not found. Run build.sh first.';
}
