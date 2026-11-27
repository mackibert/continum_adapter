<?php
declare(strict_types=1);

/**
 * SmtpMailer — konsolidierter, composer-freier SMTP-Client.
 *
 * Vereint die Stärken der bisherigen (4-fach duplizierten) Klassen:
 *   - Profile DHS / DSHF / IONOS (Zugangsdaten aus der zentralen .env)
 *   - Phasengenaues SMTP-Dialog-Log (CONNECT/EHLO/STARTTLS/AUTH/RCPT/DATA …)
 *     -> im Fehlerfall ist erkennbar, WO der Versand scheiterte
 *   - Multipart HTML + Plaintext, UTF-8, BCC, Anhänge
 *   - Timing (elapsed_ms), letzter SMTP-Code, Message-ID
 *
 * Zugangsdaten kommen ausschliesslich aus env() (SMTP_<PROFILE>_*), NICHT
 * mehr hart im Quelltext.
 */
final class DhsSmtpMailer
{
    public const PROFILE_DHS   = 'DHS';
    public const PROFILE_DSHF  = 'DSHF';
    public const PROFILE_IONOS = 'IONOS';

    private string $profile;
    private string $host;
    private int    $port;
    private string $user;
    private string $pass;
    private string $fromEmail;
    private string $fromName;
    private string $encryption;

    private array  $errors    = [];
    private string $smtpLog   = '';
    private int    $lastCode  = 0;
    private int    $elapsedMs = 0;
    private string $messageId = '';

    public function __construct(string $profile = self::PROFILE_DHS)
    {
        $p = strtoupper($profile);
        if (!in_array($p, [self::PROFILE_DHS, self::PROFILE_DSHF, self::PROFILE_IONOS], true)) {
            $p = self::PROFILE_DHS;
        }
        $this->profile = $p;

        $defaults = [
            self::PROFILE_DHS   => ['info@herzstiftung.de',   'Deutsche Herzstiftung e.V.'],
            self::PROFILE_DSHF  => ['info@dshf.de',           'Deutsche Stiftung fuer Herzforschung'],
            self::PROFILE_IONOS => ['info@dhs-frankfurt.de',  'Deutsche Herzstiftung e.V.'],
        ];

        $this->host       = (string) env("SMTP_{$p}_HOST", env('SMTP_HOST', 'wp1015006.mailout.server-he.de'));
        $this->port       = (int)    env("SMTP_{$p}_PORT", env('SMTP_PORT', '587'));
        $this->user       = (string) env("SMTP_{$p}_USER", env('SMTP_USER', ''));
        // Passwort-Key heisst in der .env SMTP_<PROFILE>_PASSWORD (Fallback SMTP_PASS)
        $this->pass       = (string) env("SMTP_{$p}_PASSWORD", env("SMTP_{$p}_PASS", env('SMTP_PASS', '')));
        $this->fromEmail  = (string) env("SMTP_{$p}_FROM", $defaults[$p][0]);
        $this->fromName   = (string) env("SMTP_{$p}_FROM_NAME", $defaults[$p][1]);
        $this->encryption = strtolower((string) env("SMTP_{$p}_SECURE", env('SMTP_SECURE', 'tls')));
    }

    /**
     * Heuristik-Fallback: enthält der Text "Herzforschung", wird DSHF genutzt.
     * (Explizites Profil ist immer vorzuziehen.)
     */
    public static function profileForBody(string $body): string
    {
        return (stripos($body, 'Herzforschung') !== false) ? self::PROFILE_DSHF : self::PROFILE_DHS;
    }

    public function getProfile(): string   { return $this->profile; }
    public function getFromEmail(): string { return $this->fromEmail; }
    public function getFromName(): string  { return $this->fromName; }
    public function getSmtpLogText(): string { return $this->smtpLog; }
    public function getLastCode(): int     { return $this->lastCode; }
    public function getElapsedMs(): int    { return $this->elapsedMs; }
    public function getMessageId(): string { return $this->messageId; }
    /** @return string[] */
    public function getErrors(): array     { return $this->errors; }

    /**
     * E-Mail senden.
     *
     * @param string   $to
     * @param string   $subject
     * @param string   $bodyHtml
     * @param string   $bodyText    optional; leer -> aus HTML abgeleitet
     * @param string[] $bcc         zusätzliche (unsichtbare) Empfänger
     * @param string[] $attachments Liste absoluter Dateipfade
     */
    public function send(
        string $to,
        string $subject,
        string $bodyHtml,
        string $bodyText = '',
        array $bcc = [],
        array $attachments = []
    ): bool {
        $this->errors    = [];
        $this->smtpLog   = '';
        $this->lastCode  = 0;
        $this->elapsedMs = 0;

        if ($bodyText === '') {
            $bodyText = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $bodyHtml)));
        }

        $boundary        = 'mp_' . bin2hex(random_bytes(8));
        $this->messageId = '<' . bin2hex(random_bytes(12)) . '@' . $this->localHostname() . '>';
        $headers = $this->buildHeaders($to, $subject, $boundary);
        $body    = $this->buildBody($bodyHtml, $bodyText, $boundary, $attachments);

        return $this->sendViaSMTP($to, $bcc, $headers, $body);
    }

    private function sendViaSMTP(string $to, array $bcc, string $headers, string $body): bool
    {
        $t0     = microtime(true);
        $log    = [];
        $enc    = $this->encryption;
        $stage  = 'CONNECT';
        $socket = null;

        $log[] = "connect: {$this->host}:{$this->port} enc={$enc} from={$this->fromEmail} profile={$this->profile}";

        try {
            $socket = @fsockopen(($enc === 'ssl' ? 'ssl://' : '') . $this->host, $this->port, $errno, $errstr, 15);
            if (!$socket) {
                throw new \RuntimeException("SMTP-Verbindung fehlgeschlagen: $errstr ($errno)");
            }
            stream_set_timeout($socket, 15);

            $stage = 'GREETING';
            $log[] = '< ' . $this->firstLine($this->readResponse($socket, 220));

            $stage = 'EHLO';
            $log[] = '> EHLO < ' . $this->firstLine($this->cmd($socket, 'EHLO ' . $this->localHostname(), 250));

            if ($enc === 'tls') {
                $stage = 'STARTTLS';
                $log[] = '> STARTTLS < ' . $this->firstLine($this->cmd($socket, 'STARTTLS', 220));
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new \RuntimeException('TLS-Handshake fehlgeschlagen');
                }
                $log[] = 'tls: handshake OK';
                $log[] = '> EHLO(post-tls) < ' . $this->firstLine($this->cmd($socket, 'EHLO ' . $this->localHostname(), 250));
            }

            if ($this->user !== '') {
                $stage = 'AUTH';
                $this->cmd($socket, 'AUTH LOGIN', 334);
                $this->cmd($socket, base64_encode($this->user), 334);
                $log[] = '> AUTH LOGIN user=' . $this->user . ' < ' . $this->firstLine($this->cmd($socket, base64_encode($this->pass), 235));
            }

            $stage = 'MAIL FROM';
            $log[] = '> MAIL FROM < ' . $this->firstLine($this->cmd($socket, "MAIL FROM:<{$this->fromEmail}>", 250));

            $stage = 'RCPT TO';
            $log[] = '> RCPT TO:' . $to . ' < ' . $this->firstLine($this->cmd($socket, "RCPT TO:<{$to}>", 250));
            foreach ($bcc as $b) {
                $b = trim((string) $b);
                if ($b !== '') {
                    $log[] = '> RCPT TO(bcc):' . $b . ' < ' . $this->firstLine($this->cmd($socket, "RCPT TO:<{$b}>", 250));
                }
            }

            $stage = 'DATA';
            $this->cmd($socket, 'DATA', 354);
            // RFC 5321 dot-stuffing
            $message = preg_replace('/^\./m', '..', $headers . "\r\n" . $body);
            fwrite($socket, $message . "\r\n.\r\n");
            $dataResp = $this->readResponse($socket, 250);
            $log[]    = '> DATA < ' . $this->firstLine($dataResp);

            $stage = 'QUIT';
            @$this->cmd($socket, 'QUIT', 221);
            fclose($socket);

            $this->elapsedMs = (int) round((microtime(true) - $t0) * 1000);
            $log[]           = 'elapsed_ms: ' . $this->elapsedMs;
            $this->smtpLog   = implode("\n", $log);
            $this->lastCode  = 250;

            return true;
        } catch (\Throwable $e) {
            if (is_resource($socket)) { @fclose($socket); }
            $this->elapsedMs = (int) round((microtime(true) - $t0) * 1000);
            $log[]           = 'stage: ' . $stage;
            $log[]           = 'FEHLER: ' . $e->getMessage();
            $log[]           = 'elapsed_ms: ' . $this->elapsedMs;
            $this->smtpLog   = implode("\n", $log);
            $this->errors[]  = "[{$stage}] " . $e->getMessage();
            return false;
        }
    }

    private function cmd($socket, string $command, int $expectedCode): string
    {
        fwrite($socket, $command . "\r\n");
        return $this->readResponse($socket, $expectedCode);
    }

    private function readResponse($socket, int $expectedCode): string
    {
        $response = '';
        while ($line = fgets($socket, 515)) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        $code           = (int) substr($response, 0, 3);
        $this->lastCode = $code;
        if ($code !== $expectedCode) {
            throw new \RuntimeException("Erwartet $expectedCode, erhalten: " . trim($response));
        }
        return $response;
    }

    private function firstLine(string $resp): string
    {
        return trim(explode("\n", $resp)[0]);
    }

    private function localHostname(): string
    {
        $h = gethostname();
        return ($h !== false && $h !== '') ? $h : 'localhost';
    }

    private function buildHeaders(string $to, string $subject, string $boundary): string
    {
        return implode("\r\n", [
            'From: ' . $this->encodeHeader($this->fromName) . " <{$this->fromEmail}>",
            "To: $to",
            'Subject: ' . $this->encodeHeader($subject),
            'MIME-Version: 1.0',
            "Content-Type: multipart/mixed; boundary=\"$boundary\"",
            'X-Mailer: DHS-Mailer (core)',
            'Message-ID: ' . $this->messageId,
            'Date: ' . date('r'),
        ]);
    }

    private function buildBody(string $html, string $text, string $boundary, array $attachments): string
    {
        $alt = 'alt_' . bin2hex(random_bytes(8));
        $out = [
            "--$boundary",
            "Content-Type: multipart/alternative; boundary=\"$alt\"",
            '',
            "--$alt",
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($text)),
            "--$alt",
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($html)),
            "--$alt--",
        ];

        foreach ($attachments as $path) {
            if (!is_string($path) || !is_file($path) || !is_readable($path)) {
                continue;
            }
            $data = @file_get_contents($path);
            if ($data === false) {
                continue;
            }
            $name = basename($path);
            $out[] = "--$boundary";
            $out[] = 'Content-Type: application/octet-stream; name="' . $name . '"';
            $out[] = 'Content-Transfer-Encoding: base64';
            $out[] = 'Content-Disposition: attachment; filename="' . $name . '"';
            $out[] = '';
            $out[] = chunk_split(base64_encode($data));
        }

        $out[] = "--$boundary--";
        return implode("\r\n", $out);
    }

    private function encodeHeader(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'ASCII')) {
            return $value;
        }
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
}
