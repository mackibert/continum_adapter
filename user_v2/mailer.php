<?php
/**
 * Einfacher SMTP-Mailer ohne Composer-Abhängigkeiten
 * Unterstützt TLS/SSL und Plaintext
 */

class SmtpMailer {
    private string $host;
    private int $port;
    private string $user;
    private string $pass;
    private string $fromEmail;
    private string $fromName;
    private string $encryption;
    private array $errors = [];

    public function __construct() {
        $this->host       = env('SMTP_HOST', 'localhost');
        $this->port       = (int)env('SMTP_PORT', '587');
        $this->user       = env('SMTP_USER', '');
        $this->pass       = env('SMTP_PASS', '');
        $this->fromEmail  = env('SMTP_FROM', $this->user);
        $this->fromName   = env('SMTP_FROM_NAME', 'Admin Backend');
        $this->encryption = strtolower(env('SMTP_ENCRYPTION', 'tls'));
    }

    /**
     * E-Mail senden
     */
    public function send(string $to, string $subject, string $bodyHtml, string $bodyText = ''): bool {
        $this->errors = [];

        if (empty($bodyText)) {
            $bodyText = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $bodyHtml));
        }

        // Boundary für Multipart
        $boundary = md5(uniqid(time()));

        // Header zusammenbauen
        $headers = $this->buildHeaders($to, $subject, $boundary);
        $body    = $this->buildBody($bodyHtml, $bodyText, $boundary);

        // SMTP-Verbindung
        $t0 = microtime(true);
        try {
            $ok = $this->sendViaSMTP($to, $headers, $body);
            $this->logToDashboard($to, $subject, $bodyHtml, $ok ? 'sent' : 'failed', $ok ? 250 : 0, (int) round((microtime(true) - $t0) * 1000));
            return $ok;
        } catch (\Exception $e) {
            $this->errors[] = $e->getMessage();
            // Fallback: PHP mail()
            $ok = $this->sendViaPhpMail($to, $subject, $bodyHtml);
            $this->logToDashboard($to, $subject, $bodyHtml, $ok ? 'sent' : 'failed', 0, (int) round((microtime(true) - $t0) * 1000), $e->getMessage());
            return $ok;
        }
    }

    /**
     * Best-effort-Protokollierung in die zentrale `mailer`-Tabelle, damit
     * user_v2-Admin-Benachrichtigungen im Mailer-Dashboard sichtbar werden.
     * Ein Fehler hier darf den Versand NIEMALS beeinträchtigen.
     */
    private function logToDashboard(string $to, string $subject, string $html, string $status, int $code, int $ms, string $err = ''): void {
        try {
            require_once '/data/app/vhosts/adapter/core/MailLogger.php';
            $host = env('DB_ADAPTER_HOST', '');
            $name = env('DB_ADAPTER_NAME', '');
            $user = env('DB_ADAPTER_USER', '');
            if ($host === '' || $name === '' || $user === '') {
                return; // Adapter-DB nicht konfiguriert -> stilles Überspringen
            }
            mysqli_report(MYSQLI_REPORT_OFF);
            $db = @mysqli_connect($host, $user, env('DB_ADAPTER_PASS', ''), $name);
            if (!$db) {
                return;
            }
            @mysqli_set_charset($db, 'utf8mb4');
            (new MailLogger($db))->record([
                'to'            => $to,
                'subject'       => $subject,
                'content'       => $html,
                'checksum'      => hash('sha256', $to . $subject . microtime(true) . random_int(0, PHP_INT_MAX)),
                'source'        => 'admin:user_v2',
                'origin'        => 'DHS',
                'from_email'    => $this->fromEmail,
                'from_name'     => $this->fromName,
                'smtp_response' => $err !== '' ? ('FEHLER: ' . $err) : ($to . ': ' . $code . ' 2.0.0 OK'),
                'status'        => $status === 'sent' ? MailLogger::STATUS_SENT : MailLogger::STATUS_FAILED,
                'smtp_code'     => $code,
                'elapsed_ms'    => $ms,
                'triggered_by'  => 'user_v2',
            ]);
            mysqli_close($db);
        } catch (\Throwable $e) {
            // Logging ist optional – niemals den Versand stören.
        }
    }

    private function sendViaSMTP(string $to, string $headers, string $body): bool {
        $hostname = $this->host;

        if ($this->encryption === 'ssl') {
            $hostname = 'ssl://' . $this->host;
        }

        $socket = @fsockopen($hostname, $this->port, $errno, $errstr, 15);
        if (!$socket) {
            throw new \Exception("SMTP-Verbindung fehlgeschlagen: $errstr ($errno)");
        }

        stream_set_timeout($socket, 15);

        $this->readResponse($socket, 220);

        $this->sendCommand($socket, "EHLO " . gethostname(), 250);

        // STARTTLS für TLS
        if ($this->encryption === 'tls') {
            $this->sendCommand($socket, "STARTTLS", 220);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new \Exception("TLS-Handshake fehlgeschlagen");
            }
            $this->sendCommand($socket, "EHLO " . gethostname(), 250);
        }

        // Authentifizierung
        if (!empty($this->user)) {
            $this->sendCommand($socket, "AUTH LOGIN", 334);
            $this->sendCommand($socket, base64_encode($this->user), 334);
            $this->sendCommand($socket, base64_encode($this->pass), 235);
        }

        $this->sendCommand($socket, "MAIL FROM:<{$this->fromEmail}>", 250);
        $this->sendCommand($socket, "RCPT TO:<{$to}>", 250);
        $this->sendCommand($socket, "DATA", 354);

        // Nachricht senden
        fwrite($socket, $headers . "\r\n" . $body . "\r\n.\r\n");
        $this->readResponse($socket, 250);

        $this->sendCommand($socket, "QUIT", 221);
        fclose($socket);

        return true;
    }

    private function sendCommand($socket, string $command, int $expectedCode): string {
        fwrite($socket, $command . "\r\n");
        return $this->readResponse($socket, $expectedCode);
    }

    private function readResponse($socket, int $expectedCode): string {
        $response = '';
        while ($line = fgets($socket, 515)) {
            $response .= $line;
            // Letzte Zeile: Code + Leerzeichen
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($response, 0, 3);
        if ($code !== $expectedCode) {
            throw new \Exception("SMTP-Fehler: Erwartet $expectedCode, erhalten: " . trim($response));
        }
        return $response;
    }

    private function buildHeaders(string $to, string $subject, string $boundary): string {
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedFrom = '=?UTF-8?B?' . base64_encode($this->fromName) . '?= <' . $this->fromEmail . '>';

        return implode("\r\n", [
            "From: $encodedFrom",
            "To: $to",
            "Subject: $encodedSubject",
            "MIME-Version: 1.0",
            "Content-Type: multipart/alternative; boundary=\"$boundary\"",
            "X-Mailer: PHP-Admin-Backend",
            "Date: " . date('r'),
        ]);
    }

    private function buildBody(string $html, string $text, string $boundary): string {
        return implode("\r\n", [
            "--$boundary",
            "Content-Type: text/plain; charset=UTF-8",
            "Content-Transfer-Encoding: base64",
            "",
            chunk_split(base64_encode($text)),
            "--$boundary",
            "Content-Type: text/html; charset=UTF-8",
            "Content-Transfer-Encoding: base64",
            "",
            chunk_split(base64_encode($html)),
            "--$boundary--",
        ]);
    }

    private function sendViaPhpMail(string $to, string $subject, string $bodyHtml): bool {
        $headers  = "From: =?UTF-8?B?" . base64_encode($this->fromName) . "?= <{$this->fromEmail}>\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        return @mail($to, $subject, $bodyHtml, $headers);
    }

    /**
     * Benachrichtigungs-E-Mail für Admin-Aktionen
     */
    public function sendNotification(string $action, array $details, string $adminUser = ''): bool {
        $to = env('NOTIFY_EMAIL', 'dhs@objectix.de');
        $subject = "Admin-Backend: $action";
        $timestamp = date('d.m.Y H:i:s');

        $detailRows = '';
        foreach ($details as $key => $value) {
            $safeKey = htmlspecialchars($key);
            $safeVal = htmlspecialchars((string)$value);
            $detailRows .= "<tr><td style='padding:6px 12px;border-bottom:1px solid #eee;color:#555;font-weight:600;'>$safeKey</td><td style='padding:6px 12px;border-bottom:1px solid #eee;'>$safeVal</td></tr>";
        }

        $html = <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:#f5f5f5;margin:0;padding:20px;">
<div style="max-width:600px;margin:0 auto;background:#fff;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,0.08);overflow:hidden;">
    <div style="background:#2563eb;color:#fff;padding:20px 24px;">
        <h2 style="margin:0;font-size:18px;">Admin-Backend Benachrichtigung</h2>
    </div>
    <div style="padding:24px;">
        <p style="margin:0 0 8px;color:#333;"><strong>Aktion:</strong> {$action}</p>
        <p style="margin:0 0 8px;color:#333;"><strong>Admin:</strong> {$adminUser}</p>
        <p style="margin:0 0 16px;color:#888;font-size:13px;">Zeitpunkt: {$timestamp}</p>
        <table style="width:100%;border-collapse:collapse;font-size:14px;">
            {$detailRows}
        </table>
    </div>
    <div style="background:#f9fafb;padding:12px 24px;font-size:12px;color:#999;border-top:1px solid #eee;">
        Diese E-Mail wurde automatisch vom Admin-Backend generiert.
    </div>
</div>
</body>
</html>
HTML;

        return $this->send($to, $subject, $html);
    }

    public function getErrors(): array {
        return $this->errors;
    }
}
