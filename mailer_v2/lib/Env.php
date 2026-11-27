<?php
declare(strict_types=1);

/**
 * Minimaler .env-Loader (keine externe Abhängigkeit).
 * Liest KEY=VALUE-Paare, ignoriert Kommentare und Leerzeilen.
 * Werte in einfachen oder doppelten Anführungszeichen werden entquotet.
 */
function loadEnv(string $file): void
{
    if (!file_exists($file)) {
        throw new \RuntimeException(".env nicht gefunden: $file");
    }

    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        $val = trim($val);

        // Anführungszeichen entfernen
        if (
            strlen($val) >= 2 &&
            (($val[0] === '"' && $val[-1] === '"') || ($val[0] === "'" && $val[-1] === "'"))
        ) {
            $val = substr($val, 1, -1);
        }

        $_ENV[$key] = $val;
    }
}
