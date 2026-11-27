<?php
declare(strict_types=1);

/**
 * Monitor: Echtzeit-Reporting an den DHS-Adapter.
 *
 * Designprinzipien:
 *  - **Asynchron / fire-and-forget**: Ein Monitoring-Ausfall darf den
 *    User-Flow niemals blockieren. Timeout 1.5s, Errors werden geschluckt
 *    und in eine Spillover-Datei geschrieben.
 *  - **PII-frei**: E-Mails, Namen u.ä. werden ausschließlich als SHA-256
 *    Hash übergeben. Klartext bleibt im lokalen Audit-Log.
 *  - **Korrelation**: Jedes Event trägt die request_id, die durch alle
 *    Logs zieht.
 *  - **Severity-Mapping**: INFO/WARN/ERROR — der Adapter kann darauf alarmen.
 *
 * Event-Schema:
 *   {
 *     "request_id": "uuid-v4",
 *     "timestamp":  "2026-05-04T12:34:56.789Z",
 *     "source":     "frb-proxy",
 *     "event_type": "frb_validation_ok",
 *     "severity":   "INFO",
 *     "context":    { ... }
 *   }
 */
final class Monitor
{
    private static bool $enabled = false;
    private static string $url = '';
    private static string $authType = 'bearer';
    private static string $authToken = '';
    private static int $timeoutMs = 1500;
    private static string $spilloverFile = '';
    private static string $source = 'frb-proxy';

    public static function init(): void
    {
        self::$enabled = Config::bool('MONITOR_ENABLED', true);
        self::$url = (string)Config::get('MONITOR_URL', '');
        self::$authType = (string)Config::get('MONITOR_AUTH_TYPE', 'bearer');
        self::$authToken = (string)Config::get('MONITOR_AUTH_TOKEN', '');
        self::$timeoutMs = Config::int('MONITOR_TIMEOUT_MS', 1500);
        self::$spilloverFile = (string)Config::get('MONITOR_SPILLOVER_FILE', '');
        self::$source = (string)Config::get('MONITOR_SOURCE', 'frb-proxy');

        if (self::$enabled && self::$url === '') {
            Log::debug('MONITOR: enabled but URL missing → disabled');
            self::$enabled = false;
        }
    }

    /**
     * Sendet ein Event ans Monitoring. Synchron, aber mit hartem Timeout.
     * Bei Misserfolg → Spillover.
     *
     * @param string              $eventType  z.B. "frb_validation_ok"
     * @param string              $severity   INFO|WARN|ERROR
     * @param array<string,mixed> $context    Beliebiger Kontext (PII bitte hashen)
     */
    public static function send(string $eventType, string $severity, array $context = []): void
    {
        $payload = self::buildPayload($eventType, $severity, $context);
        Log::debug("MONITOR send", ['type' => $eventType, 'sev' => $severity]);

        if (!self::$enabled) {
            return;
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            Log::audit('ERROR', 'monitor: payload encode failed', ['type' => $eventType]);
            return;
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Request-Id: ' . Log::getRequestId(),
        ];
        if (self::$authType === 'bearer' && self::$authToken !== '') {
            $headers[] = 'Authorization: Bearer ' . self::$authToken;
            $headers[] = 'X-Monitor-Auth: ' . self::$authToken;   // ← CF-Strip-Fallback
        } elseif (self::$authType === 'basic' && self::$authToken !== '') {
            $headers[] = 'Authorization: Basic ' . self::$authToken;
        }
        

        $ch = curl_init(self::$url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS     => self::$timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(800, (int)(self::$timeoutMs / 2)),
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            Log::audit('WARN', 'monitor: send failed → spillover', [
                'type' => $eventType, 'http' => $httpCode, 'errno' => $errno, 'err' => $err,
            ]);
            self::spillover($payload);
            return;
        }
        Log::debug("MONITOR sent OK", ['http' => $httpCode]);
    }

    /**
     * Komfort-Funktion: hasht einen String (z.B. E-Mail) für PII-freies Reporting.
     * Liefert einen 16-Zeichen-Prefix, der für Korrelation reicht aber nicht
     * für Reverse-Lookup taugt.
     */
    public static function hashPii(?string $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        return substr(hash('sha256', strtolower(trim($v))), 0, 16);
    }

    private static function buildPayload(string $eventType, string $severity, array $context): array
    {
        return [
            'request_id' => Log::getRequestId(),
            'timestamp'  => gmdate('Y-m-d\TH:i:s.') . sprintf('%03dZ', (int)((microtime(true) - floor(microtime(true))) * 1000)),
            'source'     => self::$source,
            'event_type' => $eventType,
            'severity'   => strtoupper($severity),
            'context'    => $context,
        ];
    }

    private static function spillover(array $payload): void
    {
        if (self::$spilloverFile === '') {
            return;
        }
        $dir = dirname(self::$spilloverFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $line = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line !== false) {
            @file_put_contents(self::$spilloverFile, $line . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
