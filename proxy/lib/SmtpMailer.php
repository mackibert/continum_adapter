<?php
declare(strict_types=1);

/**
 * SmtpMailer: minimaler SMTP-Client ohne externe Dependencies.
 *
 * Unterstützt:
 *  - STARTTLS (SMTP_SECURE=tls)
 *  - SMTPS (SMTP_SECURE=ssl)
 *  - Plain (SMTP_SECURE=none)
 *  - LOGIN-Auth
 *  - HTML-Body mit UTF-8 Subject (RFC 2047 Q-encoded)
 *  - Quoted-printable Body-Encoding (RFC-konforme Zeilen ≤ 76 Zeichen)
 *  - Capture des Server-Responses nach DATA (für mailer.smtp_response)
 */
final class SmtpMailer
{
    public string $lastError = '';
    public string $lastResponse = '';

    public function __construct(
        private string $host,
        private int $port,
        private string $user,
        private string $pass,
        private string $secure = 'tls'
    ) {
    }

    public function send(string $from, string $fromName, string $to, string $subject, string $htmlBody): bool
    {
        $errno = 0;
        $errstr = '';
        $sock = null;
        $this->lastError = '';
        $this->lastResponse = '';

        try {
            $remote = ($this->secure === 'ssl' ? 'ssl://' : '') . $this->host . ':' . $this->port;
            $sock = @stream_socket_client($remote, $errno, $errstr, 15);
            if (!$sock) {
                $this->lastError = "connect: {$errstr} ({$errno})";
                return false;
            }
            stream_set_timeout($sock, 10);
            $this->expect($sock, 220);

            $this->cmd($sock, 'EHLO ' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), 250);

            if ($this->secure === 'tls') {
                $this->cmd($sock, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    $this->lastError = 'STARTTLS failed';
                    return false;
                }
                $this->cmd($sock, 'EHLO ' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), 250);
            }

            if ($this->user !== '') {
                $this->cmd($sock, 'AUTH LOGIN', 334);
                $this->cmd($sock, base64_encode($this->user), 334);
                $this->cmd($sock, base64_encode($this->pass), 235);
            }

            $this->cmd($sock, 'MAIL FROM: <' . $from . '>', 250);
            $this->cmd($sock, 'RCPT TO: <' . $to . '>', 250);
            $this->cmd($sock, 'DATA', 354);

            $msg = $this->buildMessage($from, $fromName, $to, $subject, $htmlBody);
            fwrite($sock, $msg . "\r\n.\r\n");
            // Server-Response nach DATA capturen — landet in mailer.smtp_response.
            $this->lastResponse = $this->expect($sock, 250);

            $this->cmd($sock, 'QUIT', 221);
            return true;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            return false;
        } finally {
            if (is_resource($sock)) {
                @fclose($sock);
            }
        }
    }

    private function cmd($sock, string $cmd, int $expect): string
    {
        fwrite($sock, $cmd . "\r\n");
        return $this->expect($sock, $expect);
    }

    private function expect($sock, int $code): string
    {
        $resp = '';
        while (!feof($sock)) {
            $line = fgets($sock, 1024);
            if ($line === false) break;
            $resp .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') break;
        }
        if (strpos($resp, (string)$code) !== 0) {
            throw new \RuntimeException("SMTP expected {$code}, got: " . trim($resp));
        }
        return trim($resp);
    }

    private function buildMessage(string $from, string $fromName, string $to, string $subject, string $body): string
    {
        $encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $fromHeader = $fromName !== ''
            ? '=?UTF-8?B?' . base64_encode($fromName) . '?= <' . $from . '>'
            : $from;

        // (1) Zeilenumbrüche normalisieren auf CRLF
        $body = (string)preg_replace('/\r\n|\r|\n/', "\r\n", $body);

        // (2) Quoted-printable kodieren (76-Zeichen-Wrap, RFC 5322 §2.1.1)
        $encodedBody = quoted_printable_encode($body);

        // (3) Dot-Stuffing nach RFC 5321 §4.5.2
        $encodedBody = (string)preg_replace('/^\./m', '..', $encodedBody);

        $headers = [
            'From: ' . $fromHeader,
            'To: ' . $to,
            'Subject: ' . $encSubject,
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '>',
        ];
        return implode("\r\n", $headers) . "\r\n\r\n" . $encodedBody;
    }
}
