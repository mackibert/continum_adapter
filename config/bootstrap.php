<?php
declare(strict_types=1);

if (!function_exists('dhsLoadEnvFile')) {
    function dhsLoadEnvFile(string $path, bool $required = true): array
    {
        static $cache = [];

        $realPath = realpath($path);
        if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
            if ($required) {
                throw new RuntimeException('Konfigurationsdatei ist nicht lesbar.');
            }
            return [];
        }

        if (array_key_exists($realPath, $cache)) {
            return $cache[$realPath];
        }

        $lines = file($realPath, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException('Konfigurationsdatei konnte nicht gelesen werden.');
        }

        $values = [];
        foreach ($lines as $lineNumber => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = substr($line, 7);
            }
            if (!str_contains($line, '=')) {
                throw new RuntimeException('Ungültiger Eintrag in Konfigurationsdatei, Zeile ' . ($lineNumber + 1) . '.');
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key)) {
                throw new RuntimeException('Ungültiger Schlüssel in Konfigurationsdatei, Zeile ' . ($lineNumber + 1) . '.');
            }

            if (strlen($value) >= 2
                && (($value[0] === '"' && str_ends_with($value, '"'))
                    || ($value[0] === "'" && str_ends_with($value, "'")))) {
                $value = substr($value, 1, -1);
            }

            $values[$key] = $value;
            if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }

        return $cache[$realPath] = $values;
    }
}

if (!function_exists('dhsLoadRootEnv')) {
    function dhsLoadRootEnv(): array
    {
        static $loaded = null;
        if ($loaded !== null) {
            return $loaded;
        }

        $path = dirname(__DIR__) . '/.env';
        $loaded = is_file($path) ? dhsLoadEnvFile($path) : [];
        return $loaded;
    }
}

if (!function_exists('dhsEnvValue')) {
    function dhsEnvValue(string $key, ?string $default = null): ?string
    {
        dhsLoadRootEnv();
        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }
        return $_ENV[$key] ?? $_SERVER[$key] ?? $default;
    }
}

if (!function_exists('dhsRequiredEnv')) {
    function dhsRequiredEnv(string $key): string
    {
        $value = dhsEnvValue($key);
        if ($value === null || $value === '') {
            throw new RuntimeException('Erforderliche Konfiguration fehlt: ' . $key);
        }
        return $value;
    }
}
