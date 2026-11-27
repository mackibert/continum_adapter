<?php
/**
 * Secrets are injected by the service environment or an explicit private file.
 * Never discover .env files relative to the application or current directory.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}
function dhsPrivatePath(string $path): string {
    if ($path === '' || $path[0] !== '/' || preg_match('~(?:^|/)\.\.?(?:/|$)|[\\\\\x00-\x1f]~', $path)) {
        throw new RuntimeException('Privater Konfigurationspfad muss absolut sein.');
    }
    $parent = realpath(dirname($path));
    if ($parent === false || is_link($path)) throw new RuntimeException('Privater Konfigurationspfad ist ungültig.');
    $resolved = $parent . '/' . basename($path);
    foreach ([dirname(__DIR__), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
        $web = $root === '' ? false : realpath($root);
        if ($web !== false && ($resolved === $web || str_starts_with($resolved, rtrim($web, '/') . '/'))) {
            throw new RuntimeException('Konfiguration darf nicht im Webroot liegen.');
        }
    }
    return $resolved;
}

function dhsSecretsFile(): ?string {
    $path = getenv('DHS_SECRETS_FILE');
    return $path === false || $path === '' ? null : dhsPrivatePath($path);
}

function loadEnv(string $path): array {
    $path = dhsPrivatePath($path);
    if (!is_file($path) || !is_readable($path)) throw new RuntimeException('Private Secret-Datei ist nicht lesbar.');
    $permissions = fileperms($path);
    if ($permissions === false || ($permissions & 0077) !== 0) {
        throw new RuntimeException('Private Secret-Datei benötigt Dateirechte 0600 oder restriktiver.');
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) throw new RuntimeException('Private Secret-Datei nicht ladbar.');
    $values = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (str_starts_with($line, 'export ')) $line = substr($line, 7);
        if (!str_contains($line, '=')) throw new RuntimeException('Ungültiger Eintrag in privater Secret-Datei.');
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key); $value = trim($value);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key)) throw new RuntimeException('Ungültiger Konfigurationsschlüssel.');
        if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"'))
            || ($value[0] === "'" && str_ends_with($value, "'")))) $value = substr($value, 1, -1);
        $values[$key] = $value;
    }
    return $values;
}

function dhsLoadSecrets(): array {
    $file = dhsSecretsFile();
    return $file === null ? [] : loadEnv($file);
}

function dhsConfigValue(string $key, string $default = ''): string {
    $value = getenv($key);
    return $value !== false ? $value : ($GLOBALS['env'][$key] ?? $default);
}

function dhsPrivateConfigFile(string $name): string {
    if (basename($name) !== $name || !preg_match('/^[a-zA-Z0-9_.-]+$/D', $name)) {
        throw new RuntimeException('Ungültiger privater Konfigurationsname.');
    }
    $dir = getenv('DHS_PRIVATE_CONFIG_DIR');
    if ($dir === false || $dir === '') {
        $secrets = dhsSecretsFile();
        if ($secrets === null) throw new RuntimeException('DHS_PRIVATE_CONFIG_DIR oder DHS_SECRETS_FILE fehlt.');
        $dir = dirname($secrets);
    }
    $path = dhsPrivatePath(rtrim($dir, '/') . '/' . $name);
    if (!is_dir(dirname($path)) || (fileperms(dirname($path)) & 0027) !== 0) {
        throw new RuntimeException('Privates Konfigurationsverzeichnis benötigt restriktive Rechte (0700/0750).');
    }
    return $path;
}

function dhsWritePrivateFile(string $path, string $contents): bool {
    $path = dhsPrivatePath($path);
    $temp = tempnam(dirname($path), '.private-');
    if ($temp === false) {
        error_log('Private configuration: Temporärdatei nicht anlegbar.');
        return false;
    }
    if (!chmod($temp, 0600) || file_put_contents($temp, $contents, LOCK_EX) === false || !rename($temp, $path)) {
        unlink($temp);
        error_log('Private configuration: Schreiben fehlgeschlagen.');
        return false;
    }
    return true;
}
