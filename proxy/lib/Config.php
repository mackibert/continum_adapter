<?php
declare(strict_types=1);

/**
 * Config: zentrale Konfiguration aus .env-Datei.
 *
 * Verwendung:
 *   Config::load(__DIR__ . '/.env');
 *   Config::get('FRB_API_USER');
 *   Config::bool('MONITOR_ENABLED', true);
 *   Config::int('FRB_API_TIMEOUT', 8);
 */
final class Config
{
    /** @var array<string,string> */
    private static array $values = [];
    private static bool $loaded = false;

    /** Zentrale Mail-/SMTP-Konfiguration (Single Source of Truth). */
    private const CENTRAL_MAIL_ENV = '/data/app/vhosts/adapter/config/mail.env';

    public static function load(string $path): void
    {
        if (self::$loaded) {
            return;
        }
        // Zentrale .env als Basis, lokale (proxy) .env ueberschreibt.
        self::$values = self::parseFile('/data/app/vhosts/adapter/.env');
        foreach (self::parseFile($path) as $k => $v) {
            self::$values[$k] = $v;
        }

        // Zentrale Mail-Config ueberlagern: SMTP_*-Werte aus config/mail.env
        // haben Vorrang. So gibt es genau EINE Quelle fuer SMTP-Zugangsdaten
        // und divergierende Passwoerter in proxy/.env koennen den Versand
        // nicht mehr blockieren (535 Incorrect authentication data).
        foreach (self::parseFile(self::CENTRAL_MAIL_ENV) as $k => $v) {
            if (str_starts_with($k, 'SMTP_')) {
                self::$values[$k] = $v;
            }
        }

        self::$loaded = true;
    }

    /**
     * Liest eine .env-Datei und gibt die Key-Value-Paare zurueck.
     *
     * @return array<string,string>
     */
    private static function parseFile(string $path): array
    {
        $out = [];
        if (!is_readable($path)) {
            return $out;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v);
            // Anführungszeichen entfernen, wenn vorhanden
            if (strlen($v) >= 2
                && (($v[0] === '"' && $v[-1] === '"') || ($v[0] === "'" && $v[-1] === "'"))) {
                $v = substr($v, 1, -1);
            }
            $out[$k] = $v;
        }
        return $out;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::$values[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        if ($v === null) {
            return $default;
        }
        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);
        return $v === null ? $default : (int)$v;
    }

    /** @return array<string,string> Nur für Debug, sensitive Felder werden maskiert */
    public static function dumpSafe(): array
    {
        $out = [];
        foreach (self::$values as $k => $v) {
            if (preg_match('/(PASS|TOKEN|SECRET|KEY)/i', $k)) {
                $out[$k] = $v === '' ? '' : '***';
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
