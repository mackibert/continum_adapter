<?php
declare(strict_types=1);

/**
 * Log: zwei Logfiles parallel.
 *
 *  - debug log:  detaillierte Trace-Informationen mit Millisekunden-Timing
 *  - audit log:  fachliche Events (INFO/MAIL/DB/REDIR/WARN/ERROR)
 *
 * Beide Logs enthalten die request_id, sodass sich alle Einträge eines
 * Requests zusammenführen lassen — auch über das DHS-Monitoring hinweg.
 */
final class Log
{
    private static ?string $debugFile = null;
    private static ?string $auditFile = null;
    private static string $requestId = '';
    private static float $startTime = 0.0;
    /** @var array<int,string> Zwischengespeicherte Debug-Zeilen für Debug-Modus-Dump */
    private static array $buffer = [];

    public static function init(string $debugFile, string $auditFile, string $requestId): void
    {
        self::$debugFile = $debugFile;
        self::$auditFile = $auditFile;
        self::$requestId = $requestId;
        self::$startTime = microtime(true);

        foreach ([$debugFile, $auditFile] as $f) {
            $dir = dirname($f);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }

        self::writeDebug(str_repeat('=', 80));
        self::writeDebug("=== NEW REQUEST {$requestId} at " . date('Y-m-d H:i:s T') . " ===");
        self::writeDebug(str_repeat('=', 80));
    }

    public static function getRequestId(): string
    {
        return self::$requestId;
    }

    /**
     * Detail-Logging in proxy_debug.log + interner Buffer (für Debug-Modus).
     */
    public static function debug(string $label, mixed $value = null): void
    {
        $elapsed = round((microtime(true) - self::$startTime) * 1000, 2);
        $line = "[+{$elapsed}ms] {$label}";
        if ($value !== null) {
            $line .= ': ' . (is_string($value)
                ? $value
                : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        self::$buffer[] = $line;
        self::writeDebug(date('Y-m-d H:i:s') . ' ' . $line);
    }

    /**
     * Audit-Log: strukturierter fachlicher Eintrag.
     *
     * @param string $level  INFO|MAIL|DB|REDIR|WARN|ERROR
     * @param string $msg    Kurzbeschreibung
     * @param array<string,mixed> $ctx Zusätzliche Kontextdaten
     */
    public static function audit(string $level, string $msg, array $ctx = []): void
    {
        if (self::$auditFile === null) {
            return;
        }
        $parts = [
            date('Y-m-d H:i:s'),
            str_pad($level, 5),
            'rid=' . self::$requestId,
            $msg,
        ];
        foreach ($ctx as $k => $v) {
            $vStr = is_scalar($v) || $v === null
                ? (string)$v
                : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $parts[] = "{$k}={$vStr}";
        }
        @file_put_contents(self::$auditFile, implode(' | ', $parts) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** @return array<int,string> Komplettes Debug-Buffer (für ?debug=1-Modus) */
    public static function getBuffer(): array
    {
        return self::$buffer;
    }

    public static function elapsedMs(): float
    {
        return round((microtime(true) - self::$startTime) * 1000, 2);
    }

    private static function writeDebug(string $line): void
    {
        if (self::$debugFile === null) {
            return;
        }
        @file_put_contents(self::$debugFile, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Generiert eine RFC-4122-konforme UUID v4.
     */
    public static function newRequestId(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
