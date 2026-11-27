<?php
/**
 * env_loader.php — Zentraler .env-Loader für alle Cron-Skripte
 *
 * Verwendung am Anfang jedes Skripts (nach den Basis-Includes):
 *
 *   $env = loadEnv(__DIR__ . '/../../.env');  // Pfad zur topics/.env anpassen
 *   $debug = (int)$env['APP_DEBUG'];
 *
 * Oder mit dem Hilfskonstanten:
 *
 *   require_once '/data/app/vhosts/adapter/_/topics/env_loader.php';
 *   $cfg = dhsEnv();  // gibt gecachte Config zurück
 *
 * Debug-Modus-Logik (für ALLE Skripte einheitlich):
 *
 *   - APP_DEBUG=1 in .env         → globaler Dry-Run
 *   - CLI-Argument --debug=1      → überschreibt .env
 *   - CLI-Umgebungsvariable       → DHS_DEBUG=1 php script.php
 *   - Dashboard "Dry Run"-Button  → setzt DHS_DEBUG=1 als Env-Var
 *
 *   Im Skript:
 *     $debug = dhsDebug();  // 0 = Produktion, 1 = Dry-Run
 *
 * Deployment: /data/app/vhosts/adapter/_/topics/env_loader.php
 */

declare(strict_types=1);

/**
 * Lädt eine .env-Datei und gibt alle Key-Value-Paare zurück.
 * Setzt Werte zusätzlich als $_ENV und putenv().
 */
function loadEnv(string $envPath): array
{
    static $cache = [];

    $realPath = realpath($envPath);
    if ($realPath === false || !is_file($realPath)) {
        // Kein hard fail — erlaubt Deployment ohne .env (Fallback auf System-Env)
        error_log("[env_loader] .env nicht gefunden: {$envPath}");
        return [];
    }

    if (isset($cache[$realPath])) {
        return $cache[$realPath];
    }

    $config = [];
    $lines  = file($realPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    foreach ($lines as $line) {
        $line = trim($line);

        // Kommentare und leere Zeilen überspringen
        if ($line === '' || $line[0] === '#') {
            continue;
        }

        // Nur Zeilen mit "=" verarbeiten
        if (!str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);

        // Optionale Anführungszeichen entfernen
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last  = $value[-1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }

        $config[$key] = $value;

        // Nur setzen, wenn nicht schon als System-Env vorhanden (System-Env hat Vorrang)
        if (getenv($key) === false) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
        }
    }

    $cache[$realPath] = $config;
    return $config;
}

/**
 * Gibt die gecachte Konfiguration aus der Standard-.env zurück.
 * Sucht .env automatisch in bekannten Pfaden.
 */
function dhsEnv(): array
{
    static $loaded = null;

    if ($loaded !== null) {
        return $loaded;
    }

    $candidates = [
        '/data/app/vhosts/adapter/_/topics/.env',
        __DIR__ . '/.env',
        dirname(__DIR__) . '/.env',
    ];

    foreach ($candidates as $path) {
        if (file_exists($path)) {
            $loaded = loadEnv($path);
            return $loaded;
        }
    }

    $loaded = [];
    return $loaded;
}

/**
 * Gibt eine einzelne Konfigurationsvariable zurück.
 *
 * Priorität: CLI-Env → System-Env → .env → Default
 */
function dhsCfg(string $key, string $default = ''): string
{
    // 1. Shell/CLI-Umgebungsvariable (DHS_DEBUG=1 php script.php)
    $sysVal = getenv($key);
    if ($sysVal !== false && $sysVal !== '') {
        return $sysVal;
    }

    // 2. .env-Datei
    $env = dhsEnv();
    if (isset($env[$key]) && $env[$key] !== '') {
        return $env[$key];
    }

    return $default;
}

/**
 * Ermittelt den Debug-Modus für das aktuelle Skript.
 *
 * Priorität (absteigend):
 *   1. CLI-Argument --debug=1 / --debug=0
 *   2. Umgebungsvariable DHS_DEBUG=1
 *   3. .env APP_DEBUG=1
 *
 * @return int 0 = Produktion, 1 = Dry-Run
 */
function dhsDebug(): int
{
    // 1. CLI-Argument --debug=N
    global $argv;
    if (isset($argv) && is_array($argv)) {
        foreach ($argv as $arg) {
            if (preg_match('/^--debug=(\d)$/', $arg, $m)) {
                return (int)$m[1];
            }
        }
    }

    // 2. Shell-Env-Variable DHS_DEBUG (gesetzt vom Dashboard)
    $envDebug = getenv('DHS_DEBUG');
    if ($envDebug !== false && $envDebug !== '') {
        return (int)$envDebug;
    }

    // 3. APP_DEBUG aus .env
    return (int)dhsCfg('APP_DEBUG', '0');
}

/**
 * Gibt die Debug-Mail-Adresse zurück.
 * Im Debug-Modus erhalten ALLE Mails ausschliesslich diese Adresse.
 */
function dhsDebugMail(): string
{
    return dhsCfg('DEBUG_MAIL', 'schramm@objectix.de');
}

/**
 * Gibt die korrekte Mail-Adresse zurück — abhängig vom Debug-Modus.
 *
 * $productionMail  = eigentlicher Empfänger
 * Im Debug → schramm@objectix.de
 * Im Prod  → $productionMail
 */
function dhsMailRecipient(string $productionMail): string
{
    return dhsDebug() ? dhsDebugMail() : $productionMail;
}
