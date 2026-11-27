<?php
/**
 * Shared import and static delivery policy. Never include uploaded content.
 */
function epAssetTypes(): array {
    return [
        'html' => 'text/html', 'htm' => 'text/html',
        'js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css',
        'json' => 'application/json', 'xml' => 'application/xml', 'txt' => 'text/plain',
        'map' => 'application/json', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'avif' => 'image/avif', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon',
        'pdf' => 'application/pdf', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
        'ttf' => 'font/ttf', 'otf' => 'font/otf', 'eot' => 'application/vnd.ms-fontobject',
        'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
        'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
    ];
}

function epZipEntryIsSafe(string $entry): bool {
    if ($entry === '' || strlen($entry) > 512 || preg_match('~[\\\\:%?#\x00-\x1f\x7f]~', $entry)) return false;
    $parts = explode('/', str_ends_with($entry, '/') ? substr($entry, 0, -1) : $entry);
    foreach ($parts as $part) {
        if ($part === '' || $part[0] === '.' || trim($part) !== $part || str_ends_with($part, '.')) return false;
        if (preg_match('/(?:^|\.)(?:php[0-9]*|phps|phtml|phtm|pht|phar|cgi|fcgi|pl|py|sh|shtml|shtm|stm|asp|aspx|jsp)(?:\.|$)/i', $part)) return false;
    }
    return str_ends_with($entry, '/') || isset(epAssetTypes()[strtolower(pathinfo($entry, PATHINFO_EXTENSION))]);
}

function epExtractZip(string $zipPath, string $targetDir): array {
    if (!class_exists('ZipArchive')) return ['ok' => false, 'error' => 'Sicherer ZIP-Import benötigt PHP ext-zip.'];
    if (is_link($targetDir) || !is_dir($targetDir) || count(scandir($targetDir)) !== 2) {
        return ['ok' => false, 'error' => 'ZIP-Ziel muss ein leeres, reguläres Verzeichnis sein.'];
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) return ['ok' => false, 'error' => 'Ungültiges ZIP-Archiv.'];
    try {
        if ($zip->numFiles > 20000) throw new RuntimeException('ZIP enthält zu viele Einträge.');
        $total = 0; $seen = []; $files = []; $dirs = []; $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = $stat['name'] ?? '';
            $os = 0; $attributes = 0;
            if (!$zip->getExternalAttributesIndex($i, $os, $attributes)) throw new RuntimeException('ZIP-Metadaten nicht lesbar.');
            $type = ($attributes >> 16) & 0170000;
            $directory = str_ends_with($name, '/');
            if (!$stat || !epZipEntryIsSafe($name) || !in_array($type, [0, 0100000, 0040000], true)
                || ($type === 0040000 && !$directory) || ($type === 0100000 && $directory)
                || ($stat['encryption_method'] ?? 0) !== 0) {
                throw new RuntimeException('ZIP enthält unzulässige Dateien oder Pfade.');
            }
            $key = strtolower(rtrim($name, '/'));
            if (isset($seen[$key]) || (!$directory && isset($dirs[$key])) || ($directory && isset($files[$key]))) {
                throw new RuntimeException('Doppelte oder widersprüchliche ZIP-Pfade.');
            }
            $seen[$key] = true;
            $directory ? $dirs[$key] = true : $files[$key] = true;
            $parent = dirname($key);
            while ($parent !== '.') {
                if (isset($files[$parent])) throw new RuntimeException('Widersprüchliche ZIP-Pfade.');
                $dirs[$parent] = true;
                $parent = dirname($parent);
            }
            $total += $stat['size'];
            if ($stat['size'] > 256 * 1024 * 1024 || $total > 2 * 1024 * 1024 * 1024
                || ($stat['size'] > 1024 * 1024 && $stat['size'] > max(1, $stat['comp_size']) * 200)) {
                throw new RuntimeException('ZIP überschreitet die Entpackgrenzen.');
            }
            $entries[] = $stat;
        }
        // The entire manifest is checked before the first filesystem write.
        foreach ($entries as $stat) {
            $name = $stat['name'];
            $dest = $targetDir . '/' . $name;
            $dir = str_ends_with($name, '/') ? $dest : dirname($dest);
            if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException('ZIP-Verzeichnis nicht anlegbar.');
            if (str_ends_with($name, '/')) continue;
            $in = $zip->getStream($name);
            $out = fopen($dest, 'xb');
            if (!$in || !$out) {
                if (is_resource($in)) fclose($in);
                if (is_resource($out)) fclose($out);
                throw new RuntimeException('ZIP-Datei nicht lesbar oder schreibbar.');
            }
            try {
                if (!chmod($dest, 0600)) throw new RuntimeException('ZIP-Dateirechte nicht setzbar.');
                $bytes = stream_copy_to_stream($in, $out, $stat['size'] + 1);
            } finally { fclose($in); fclose($out); }
            if ($bytes !== $stat['size']) throw new RuntimeException('ZIP-Dateigröße stimmt nicht überein.');
        }
        return ['ok' => true, 'files' => $zip->numFiles];
    } catch (RuntimeException $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    } finally { $zip->close(); }
}

function epValidateTree(string $dir): bool {
    if (is_link($dir) || !is_dir($dir)) return false;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $file) {
        $relative = substr($file->getPathname(), strlen($dir) + 1);
        if ($file->isLink() || (!$file->isDir() && !$file->isFile())
            || !epZipEntryIsSafe($relative . ($file->isDir() ? '/' : ''))) return false;
    }
    return true;
}

function epStorageDirectories(bool $create = false): array {
    $configured = rtrim(env('EPAPER_STORAGE_DIR'), '/');
    if ($configured === '' || $configured[0] !== '/' || preg_match('~(?:^|/)\.\.?(?:/|$)|[\\\\\x00-\x1f]~', $configured)) {
        throw new RuntimeException('EPAPER_STORAGE_DIR muss auf ein privates absolutes Verzeichnis zeigen.');
    }
    $existing = $configured; $suffix = '';
    while (!file_exists($existing) && !is_link($existing)) {
        $suffix = '/' . basename($existing) . $suffix;
        $existing = dirname($existing);
    }
    $resolved = realpath($existing);
    if ($resolved === false) throw new RuntimeException('Privater ePaper-Speicher nicht auflösbar.');
    $root = rtrim($resolved, '/') . $suffix;
    foreach ([dirname(__DIR__), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $webDir) {
        $webRoot = $webDir !== '' ? realpath($webDir) : false;
        if ($webRoot !== false && ($root === $webRoot || str_starts_with($root . '/', rtrim($webRoot, '/') . '/')
            || str_starts_with($webRoot . '/', $root . '/'))) {
            throw new RuntimeException('ePaper-Speicher darf nicht im DocumentRoot liegen oder dieses enthalten.');
        }
    }
    if ($create && !is_dir($root) && !mkdir($root, 0700, true)) throw new RuntimeException('Privater ePaper-Speicher nicht anlegbar.');
    $dirs = ['admin' => $root . '/admin', 'published' => $root . '/published'];
    foreach ($dirs as $dir) {
        if (is_link($dir)) throw new RuntimeException('Verlinkte ePaper-Verzeichnisse sind unzulässig.');
        if ($create && !is_dir($dir) && !mkdir($dir, 0700)) throw new RuntimeException('ePaper-Verzeichnis nicht anlegbar.');
        if (!is_dir($dir)) throw new RuntimeException('Privater ePaper-Speicher fehlt.');
    }
    return $dirs;
}

function epResolveAsset(string $base, string $relative): ?array {
    if ($relative !== '' && !epZipEntryIsSafe(rtrim($relative, '/') . '/')) return null;
    if (is_link($base) || !is_dir($base)) return null;
    $base = realpath($base);
    $path = $base;
    foreach ($relative === '' ? [] : explode('/', rtrim($relative, '/')) as $part) {
        $path .= '/' . $part;
        if (is_link($path)) return null;
    }
    $real = realpath($path);
    if ($real === false || ($real !== $base && !str_starts_with($real, $base . '/'))) return null;
    if (is_dir($real)) {
        if ($relative !== '' && !str_ends_with($relative, '/')) return ['redirect' => true];
        foreach (['index.html', 'index.htm'] as $index) {
            if (is_file($real . '/' . $index) && !is_link($real . '/' . $index)) {
                return ['path' => $real . '/' . $index, 'mime' => 'text/html'];
            }
        }
        return null;
    }
    if (!epZipEntryIsSafe($relative) || str_ends_with($relative, '/') || !is_file($real) || !is_readable($real)) return null;
    return ['path' => $real, 'mime' => epAssetTypes()[strtolower(pathinfo($relative, PATHINFO_EXTENSION))]];
}

function epPreviewUrl(string $slug, string $subdir = ''): string {
    $dirs = epStorageDirectories();
    $keyPath = dirname($dirs['admin']) . '/preview.key';
    if (!file_exists($keyPath)) {
        if (is_link($keyPath)) throw new RuntimeException('Verlinkter Vorschau-Schlüssel ist unzulässig.');
        $stream = fopen($keyPath, 'c+b');
        if ($stream === false) throw new RuntimeException('Vorschau-Schlüssel nicht anlegbar.');
        try {
            if (!flock($stream, LOCK_EX) || !chmod($keyPath, 0600)) throw new RuntimeException('Vorschau-Schlüssel nicht sperrbar.');
            if (fstat($stream)['size'] === 0) {
                $key = bin2hex(random_bytes(32));
                if (fwrite($stream, $key) !== strlen($key)) throw new RuntimeException('Vorschau-Schlüssel nicht speicherbar.');
            }
        } finally { fclose($stream); }
    }
    $expires = time() + 3600;
    $token = $expires . '-' . hash_hmac('sha256', $slug . '/' . $expires, epPreviewKey($dirs));
    return 'epaper_asset.php/preview/' . rawurlencode($slug) . '/' . $token . '/'
        . ($subdir !== '' ? implode('/', array_map('rawurlencode', explode('/', $subdir))) . '/' : '');
}

function epPreviewKey(array $dirs): string {
    $path = dirname($dirs['admin']) . '/preview.key';
    if (is_link($path) || !is_file($path) || !is_readable($path)) throw new RuntimeException('Vorschau-Schlüssel fehlt.');
    $stream = fopen($path, 'rb');
    if ($stream === false) throw new RuntimeException('Vorschau-Schlüssel nicht lesbar.');
    try {
        if (!flock($stream, LOCK_SH)) throw new RuntimeException('Vorschau-Schlüssel nicht sperrbar.');
        $key = stream_get_contents($stream);
    } finally { fclose($stream); }
    if ($key === false || !preg_match('/^[a-f0-9]{64}$/D', $key)) throw new RuntimeException('Vorschau-Schlüssel ungültig.');
    return $key;
}

function epPreviewTokenIsValid(array $dirs, string $slug, string $token): bool {
    if (!preg_match('/^([0-9]{10})-([a-f0-9]{64})$/D', $token, $match)
        || (int) $match[1] < time() || (int) $match[1] > time() + 3600) return false;
    return hash_equals(hash_hmac('sha256', $slug . '/' . $match[1], epPreviewKey($dirs)), $match[2]);
}
