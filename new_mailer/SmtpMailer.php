<?php
/**
 * SmtpMailer — composer-freier SMTP-Versand (konsolidierte Variante).
 *
 * Basiert auf der reichsten der bestehenden Klassen (smtpLog je Empfänger,
 * kein mail()-Fallback). Erweitert um zwei feste Profile:
 *   - DHS  -> info@herzstiftung.de  ("Deutsche Herzstiftung e.V.")
 *   - DSHF -> info@dshf.de          ("Deutsche Stiftung für Herzforschung")
 *
 * Beide laufen über denselben Mailout-Host, aber mit eigenen Zugangsdaten.
 * Alle Secrets kommen aus env() (siehe mailer_bootstrap.php) — NICHT mehr
 * hart im Quelltext.
 */
class SmtpMailer
{
    public const PROFILE_DHS  = 'DHS';
    public const PROFILE_DSHF = 'DSHF';

    private string $profile;
    private string $host;
    private int    $port;
    private string $user;
    private string $pass;
    private string $fromEmail;
    private string $fromName;
    private string $encryption;
    private array  $errors  = [];
    private array  $smtpLog = [];   // [recipient => 'NNN response text']

    public function __construct(string $profile = self::PROFILE_DHS)
    {
        $profile = (strtoupper($profile) === self::PROFILE_DSHF)
            ? self::PROFILE_DSHF
            : self::PROFILE_DHS;
        $this->profile = $profile;

        if ($profile === self::PROFILE_DSHF) {
            $this->host      = env('SMTP_HOST_DSHF',      'wp1015006.mailout.server-he.de');
            $this->user      = env('SMTP_USER_DSHF',      'wp1015006-infodshf');
            $this->pass      = env('SMTP_PASS_DSHF',      '');
            $this->fromEmail = env('SMTP_FROM_DSHF',      'info@dshf.de');
            $this->fromName  = env('SMTP_FROM_NAME_DSHF', 'Deutsche Stiftung für Herzforschung');
        } else {
            $this->host      = env('SMTP_HOST_DHS',      'wp1015006.mailout.server-he.de');
            $this->user      = env('SMTP_USER_DHS',      'wp1015006-infodhs');
            $this->pass      = env('SMTP_PASS_DHS',      '');
            $this->fromEmail = env('SMTP_FROM_DHS',      'info@herzstiftung.de');
            $this->fromName  = env('SMTP_FROM_NAME_DHS', 'Deutsche Herzstiftung e.V.');
        }

        $this->port       = (int) env('SMTP_PORT', '587');
        $this->encryption = strtolower(env('SMTP_ENCRYPTION', 'tls'));
    }

    /**
     * Heuristik aus mailservice/mailer.php: enthält der Text "Herzforschung",
     * wird über DSHF versendet, sonst über DHS.
     */
    public static function profileForBody(string $body): string
    {
        return (stripos($body, 'Herzforschung') !== false)
            ? self::PROFILE_DSHF
            : self::PROFILE_DHS;
    }

    public function getProfile(): string
    {
        return $this->profile;
    }

    /**
     * E-Mail senden. $bcc ist eine Liste zusätzlicher (unsichtbarer) Empfänger.
     */
    public function send(string $to, string $subject, string $bodyHtml, string $bodyText = '', array $bcc = []): bool
    {
        $this->errors       = [];
        $this->smtpLog[$to] = '';

        if ($bodyText === '') {
            $bodyText = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $bodyHtml));
        }

        $boundary = md5(uniqid((string) time(), true));
        $headers  = $this->buildHeaders($to, $subject, $boundary);
        $body     = $this->buildBody($bodyHtml, $bodyText, $boundary);

        try {
            return $this->sendViaSMTP($to, $bcc, $headers, $body);
        } catch (\Exception $e) {
            $this->errors[]     = $e->getMessage();
            $this->smtpLog[$to] = 'FEHLER: ' . $e->getMessage();
            return false;
        }
    }

    private function sendViaSMTP(string $to, array $bcc, string $headers, string $body): bool
    {
        $hostname = ($this->encryption === 'ssl') ? 'ssl://' . $this->host : $this->host;

        $socket = @fsockopen($hostname, $this->port, $errno, $errstr, 15);
        if (!$socket) {
            throw new \Exception("SMTP-Verbindung fehlgeschlagen: $errstr ($errno)");
        }
        stream_set_timeout($socket, 15);

        $this->readResponse($socket, 220);
        $this->sendCommand($socket, 'EHLO ' . gethostname(), 250);

        if ($this->encryption === 'tls') {
            $this->sendCommand($socket, 'STARTTLS', 220);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new \Exception('TLS-Handshake fehlgeschlagen');
            }
            $this->sendCommand($socket, 'EHLO ' . gethostname(), 250);
        }

        if (!empty($this->user)) {
            $this->sendCommand($socket, 'AUTH LOGIN', 334);
            $this->sendCommand($socket, base64_encode($this->user), 334);
            $this->sendCommand($socket, base64_encode($this->pass), 235);
        }

        $this->sendCommand($socket, "MAIL FROM:<{$this->fromEmail}>", 250);
        $this->sendCommand($socket, "RCPT TO:<{$to}>", 250);
        foreach ($bcc as $b) {
            $b = trim((string) $b);
            if ($b !== '') {
                $this->sendCommand($socket, "RCPT TO:<{$b}>", 250);
            }
        }
        $this->sendCommand($socket, 'DATA', 354);

        fwrite($socket, $headers . "\r\n" . $body . "\r\n.\r\n");
        $dataResp           = $this->readResponse($socket, 250);
        $this->smtpLog[$to] = trim($dataResp);

        $this->sendCommand($socket, 'QUIT', 221);
        fclose($socket);

        return true;
    }

    private function sendCommand($socket, string $command, int $expectedCode): string
    {
        fwrite($socket, $command . "\r\n");
        return $this->readResponse($socket, $expectedCode);
    }

    private function readResponse($socket, int $expectedCode): string
    {
        $response = '';
        while ($line = fgets($socket, 515)) {
            $response .= $line;
            // Letzte Zeile eines mehrzeiligen Responses: Code + Leerzeichen an Pos. 3
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        $code = (int) substr($response, 0, 3);
        if ($code !== $expectedCode) {
            throw new \Exception("SMTP-Fehler: Erwartet $expectedCode, erhalten: " . trim($response));
        }
        return $response;
    }

    private function buildHeaders(string $to, string $subject, string $boundary): string
    {
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedFrom    = '=?UTF-8?B?' . base64_encode($this->fromName) . '?= <' . $this->fromEmail . '>';

        return implode("\r\n", [
            "From: $encodedFrom",
            "To: $to",
            "Subject: $encodedSubject",
            'MIME-Version: 1.0',
            "Content-Type: multipart/alternative; boundary=\"$boundary\"",
            'X-Mailer: DHS-Mailer (konsolidiert)',
            'Date: ' . date('r'),
        ]);
    }

    private function buildBody(string $html, string $text, string $boundary): string
    {
        return implode("\r\n", [
            "--$boundary",
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($text)),
            "--$boundary",
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($html)),
            "--$boundary--",
        ]);
    }

    /**
     * Benachrichtigungs-E-Mail für Admin-Aktionen (aus Dok 4 übernommen).
     */
    public function sendNotification(string $action, array $details, string $adminUser = ''): bool
    {
        $to        = env('NOTIFY_EMAIL', 'dhs@objectix.de');
        $subject   = "Admin-Backend: $action";
        $timestamp = date('d.m.Y H:i:s');

        $detailRows = '';
        foreach ($details as $key => $value) {
            $safeKey = htmlspecialchars((string) $key);
            $safeVal = htmlspecialchars((string) $value);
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

    /**
     * An mehrere Empfänger senden (je eigene Verbindung).
     * Gibt die Liste der fehlgeschlagenen Adressen zurück (leer = alles ok).
     */
    public function sendToMany(array $recipients, string $subject, string $bodyHtml): array
    {
        $failed = [];
        foreach ($recipients as $to) {
            if (!$this->send($to, $subject, $bodyHtml)) {
                $failed[] = $to;
            }
        }
        return $failed;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    /** SMTP-Response je Empfänger: ['addr@example.com' => '250 OK ...'] */
    public function getSmtpLog(): array
    {
        return $this->smtpLog;
    }

    /** SMTP-Log als mehrzeiliger String für die DB-Spalte smtp_response. */
    public function getSmtpLogText(): string
    {
        $lines = [];
        foreach ($this->smtpLog as $to => $resp) {
            $lines[] = $to . ': ' . ($resp ?: '(kein Response)');
        }
        return implode("\n", $lines);
    }
}
