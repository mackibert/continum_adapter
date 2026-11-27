<?php
/**
 * Logger – Dateibasiertes Logging mit Debug-Stufen
 *
 * Schreibt strukturierte Log-Zeilen in eine Datei und setzt optional
 * X-Debug-* Response-Header, sodass man im Browser-Netzwerk-Tab
 * direkt den internen Ablauf sieht.
 *
 * Log-Format:
 *   [2024-01-15 14:32:10] [DEBUG] [req=abc123] Nachricht {"key":"value"}
 *
 * Verwendung:
 *   $logger = new Logger('/pfad/zur/api.log', true);
 *   $logger->debug('Basket geladen', ['sid' => $sid, 'items' => 3]);
 *   $logger->error('Datenbankfehler', ['msg' => $e->getMessage()]);
 */
class Logger
{
    private string $logFile;
    private bool   $debug;
    private int    $maxSize;
    private string $requestId;

    // Sammelt Debug-Nachrichten für den X-Debug-Trace Header
    private array $trace = [];

    public function __construct(string $logFile, bool $debug = false, int $maxSize = 10485760)
    {
        $this->logFile   = $logFile;
        $this->debug     = $debug;
        $this->maxSize   = $maxSize;
        // Eindeutige ID pro Request – erscheint in jeder Log-Zeile
        $this->requestId = substr(uniqid('', true), -8);
    }

    // ─── Öffentliche Log-Methoden ─────────────────────────────────────────────

    /** Nur im Debug-Modus geloggt – für sehr detaillierte Ablaufverfolgung */
    public function debug(string $message, array $context = []): void
    {
        if (!$this->debug) {
            return;
        }
        $this->write('DEBUG', $message, $context);
    }

    /** Normaler Informationsfluss */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /** Unerwartete Situation, aber Verarbeitung kann fortgesetzt werden */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARN', $message, $context);
    }

    /** Fehler – Verarbeitung abgebrochen */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /**
     * Loggt den eingehenden Request (Methode, Pfad, Query).
     * Setzt gleichzeitig einen X-Request-Id Header.
     */
    public function request(string $method, string $path, string $query = ''): void
    {
        header('X-Request-Id: ' . $this->requestId);

        $this->info('→ ' . $method . ' ' . $path . ($query ? '?' . $query : ''), [
            'ip'         => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        ]);
    }

    /**
     * Loggt die ausgehende Antwort (HTTP-Status) und schreibt den
     * X-Debug-Trace Header mit allen gesammelten Debug-Nachrichten.
     */
    public function response(int $statusCode, string $summary = ''): void
    {
        $this->info('← HTTP ' . $statusCode . ($summary ? ' – ' . $summary : ''));

        if ($this->debug && !empty($this->trace)) {
            // Kompaktes Format: jede Zeile durch | getrennt
            header('X-Debug-Trace: ' . implode(' | ', array_slice($this->trace, 0, 20)));
        }
    }

    // ─── Interne Hilfsmethoden ────────────────────────────────────────────────

    private function write(string $level, string $message, array $context = []): void
    {
        $timestamp = date('Y-m-d H:i:s');
        $ctx       = empty($context) ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE);
        $line      = "[{$timestamp}] [{$level}] [req={$this->requestId}] {$message}{$ctx}" . PHP_EOL;

        // Für X-Debug-Trace-Header merken
        if ($this->debug) {
            $this->trace[] = "[{$level}] {$message}";
        }

        // Log-Rotation: wenn Datei zu groß, umbenennen und neu beginnen
        if (file_exists($this->logFile) && filesize($this->logFile) > $this->maxSize) {
            rename($this->logFile, $this->logFile . '.' . date('Ymd-His') . '.bak');
        }

        // In Datei schreiben (append, file-lock für Concurrent-Requests)
        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
    }
}
