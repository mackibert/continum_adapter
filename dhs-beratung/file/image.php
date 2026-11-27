<?php

$baseDir = '/data/app/dhs_adapter/files';

$filename = $_GET['image'] ?? '';

if (!is_string($filename) || $filename === '') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $filename = basename((string) $path);
}

if (empty($filename) || !preg_match('/^[a-f0-9\-]+(\.\w+)?$/', $filename)) {
    http_response_code(400);
    exit('Invalid filename.');
}

$filepath = null;
if (is_file($baseDir . '/' . $filename)) {
    $filepath = $baseDir . '/' . $filename;
} else {
    foreach (['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'pdf'] as $ext) {
        $candidate = $baseDir . '/' . $filename . '.' . $ext;
        if (is_file($candidate)) {
            $filepath = $candidate;
            break;
        }
    }
}

if (!$filepath) {
    http_response_code(404);
    exit('File not found.');
}

$mimeTypes = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'svg'  => 'image/svg+xml',
    'bmp'  => 'image/bmp',
    'pdf'  => 'application/pdf',
];

$ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));

if (isset($mimeTypes[$ext])) {
    $contentType = $mimeTypes[$ext];
} else {
    $detectedMime = null;
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detectedMime = finfo_file($finfo, $filepath);
            finfo_close($finfo);
        }
    }

    if (!is_string($detectedMime) || !in_array($detectedMime, array_values($mimeTypes), true)) {
        http_response_code(403);
        exit('File type not allowed.');
    }

    $contentType = $detectedMime;
}

header('Content-Type: ' . $contentType);
header('Content-Length: ' . filesize($filepath));

if ($contentType === 'application/pdf') {
    header('Content-Disposition: inline; filename="' . basename($filepath) . '"');
}

readfile($filepath);
