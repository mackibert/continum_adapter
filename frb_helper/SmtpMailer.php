<?php
declare(strict_types=1);

/**
 * Minimaler SMTP-Client (keine externe Abhängigkeit).
 *
 * Unterstützt:
 *   - STARTTLS (Port 587) und SSL/SMTPS (Port 465)
 *   - AUTH LOGIN
 *   - Multipart-Mail (HTML + Plain-Text)
 *   - UTF-8-kodierte Betreffzeile und Absendername
 */
class SmtpMailer
{
    /** @var resource|null */
    private $socket = null;

    public string $lastError = '';

    public function __construct(
        private readonly string $host,
        private readonly int    $port,
        private readonly string $user,
        private readonly string $pass,
        private readonly string $secure = 'tls'   // 'tls' (STARTTLS) oder 'ssl'
    ) {}

    // -----------------------------------------------------------------------
    // Öffentliche Schnittstelle
    // -----------------------------------------------------------------------

    public function send(
        string $from,
        string $fromName,
        string $to,
        string $subject,
        string $htmlBody,
        string $textBody = ''
    ): bool {
        try {
            $this->connect();
            $this->authenticate();
            $this->sendMessage($from, $fromName, $to, $subject, $htmlBody, $textBody);
            $this->quit();
            return true;
        } catch (\RuntimeException $e) {
            $this->lastError = $e->getMessage();
            $this->closeSocket();
            return false;
        }
    }

    // -----------------------------------------------------------------------
    // Verbindung und TLS
    // -----------------------------------------------------------------------

    private function connect(): void
    {
        $address = ($this->secure === 'ssl' ? 'ssl://' : '') . $this->host;
        $errno = $errstr = 0;

        $this->socket = @fsockopen($address, $this->port, $errno, $errstr, 15);
        if (!$this->socket) {
            throw new \RuntimeException("Verbindung zu {$this->host}:{$this->port} fehlgeschlagen: $errstr ($errno)");
        }
        stream_set_timeout($this->socket, 15);

        $this->expect('220');                           // Server-Greeting
        $this->cmd('EHLO ' . $this->localHostname());  // Begrüßung

        if ($this->secure === 'tls') {
            $this->cmd('STARTTLS');
            if (!stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new \RuntimeException('STARTTLS-Aushandlung fehlgeschlagen');
            }
            $this->cmd('EHLO ' . $this->localHostname()); // nach TLS neu begrüßen
        }
    }

    private function localHostname(): string
    {
        $h = gethostname();
        return ($h !== false && $h !== '') ? $h : 'localhost';
    }

    // -----------------------------------------------------------------------
    // Authentifizierung
    // -----------------------------------------------------------------------

    private function authenticate(): void
    {
        $this->write('AUTH LOGIN');
        $this->expect('334');
        $this->write(base64_encode($this->user));
        $this->expect('334');
        $this->write(base64_encode($this->pass));
        $this->expect('235', 'Authentifizierung fehlgeschlagen');
    }

    // -----------------------------------------------------------------------
    // Nachricht senden
    // -----------------------------------------------------------------------

    private function sendMessage(
        string $from,
        string $fromName,
        string $to,
        string $subject,
        string $html,
        string $text
    ): void {
        $this->cmd("MAIL FROM:<$from>");
        $this->cmd("RCPT TO:<$to>", 'Empfänger abgelehnt');
        $this->write('DATA');
        $this->expect('354');

        $boundary = 'mp_' . bin2hex(random_bytes(8));
        $msgId    = bin2hex(random_bytes(12)) . '@' . $this->localHostname();

        $headers  = 'From: ' . $this->encodeHeader($fromName) . " <$from>\r\n";
        $headers .= "To: $to\r\n";
        $headers .= 'Subject: ' . $this->encodeHeader($subject) . "\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
        $headers .= 'Date: ' . date('r') . "\r\n";
        $headers .= "Message-ID: <$msgId>\r\n";

        $plainText = ($text !== '') ? $text : strip_tags($html);

        $body  = "--$boundary\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($plainText));

        $body .= "--$boundary\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($html));

        $body .= "--$boundary--\r\n";

        // Punkte am Zeilenanfang verdoppeln (RFC 5321 dot-stuffing)
        $message = $headers . "\r\n" . $body;
        $message = preg_replace('/^\.$/m', '..', $message);

        $this->write($message . "\r\n.");
        $this->expect('250', 'Nachricht abgelehnt');
    }

    // -----------------------------------------------------------------------
    // Verbindung beenden
    // -----------------------------------------------------------------------

    private function quit(): void
    {
        $this->write('QUIT');
        $this->closeSocket();
    }

    private function closeSocket(): void
    {
        if ($this->socket !== null) {
            fclose($this->socket);
            $this->socket = null;
        }
    }

    // -----------------------------------------------------------------------
    // Hilfsmethoden
    // -----------------------------------------------------------------------

    /** Sendet einen SMTP-Befehl und erwartet eine 2xx-Antwort. */
    private function cmd(string $command, string $errorHint = ''): string
    {
        $this->write($command);
        return $this->expect('2', $errorHint);
    }

    private function write(string $data): void
    {
        fwrite($this->socket, $data . "\r\n");
    }

    /**
     * Liest die Serverantwort. Wirft RuntimeException wenn $expectedCode
     * nicht am Anfang steht.
     */
    private function expect(string $expectedCode, string $hint = ''): string
    {
        $response = '';
        while ($line = fgets($this->socket, 512)) {
            $response .= $line;
            // Mehrzeilige Antworten enden, wenn Zeichen 4 ein Leerzeichen ist
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        if (!str_starts_with(trim($response), $expectedCode)) {
            $msg = trim("SMTP-Fehler ($hint): " . trim($response));
            throw new \RuntimeException($msg);
        }
        return $response;
    }

    /** RFC 2047 encoded-word für Header (UTF-8 Base64) */
    private function encodeHeader(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'ASCII')) {
            return $value;
        }
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
}
