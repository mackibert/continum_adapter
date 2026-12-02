<?php
/**
 * Einfacher SMTP-Mailer ohne Composer-Abhängigkeiten
 * Unterstützt TLS/SSL und Plaintext
 */

require_once __DIR__ . '/mailer_status.php';

class SmtpMailer {
    private string $host;
    private int $port;
    private string $user;
    private string $pass;
    private string $fromEmail;
    private string $fromName;
    private string $encryption;
    private bool $allowInsecureAuth;
    private bool $requestDsn;
    private int $timeout;
    private string $messageId = '';
    private string $attemptId = '';
    private array $errors   = [];
    private array $smtpLog  = [];  // [recipient => 'NNN response text']

    /**
     * @param array|null $cfg Optionaler Override der SMTP-Zugangsdaten (Test beliebiger
     *   Server): host, port, user, pass, from, from_name, secure. Nicht gesetzte Werte
     *   fallen auf die .env-Defaults zurück. dsn/allow_insecure_auth sind bool;
     *   timeout ist das Socket-Zeitlimit in Sekunden.
     */
    public function __construct(?array $cfg = null) {
        $cfg = $cfg ?? [];
        $this->host       = ($cfg['host'] ?? '') !== '' ? (string)$cfg['host'] : env('SMTP_HOST');
        $this->port       = (int)(($cfg['port'] ?? '') !== '' ? $cfg['port'] : env('SMTP_PORT', '587'));
        $this->user       = ($cfg['user'] ?? '') !== '' ? (string)$cfg['user'] : env('SMTP_USER');
        $this->pass       = array_key_exists('pass', $cfg) ? (string)$cfg['pass'] : env('SMTP_PASS', '');
        $this->fromEmail  = ($cfg['from'] ?? '') !== '' ? (string)$cfg['from'] : env('SMTP_FROM', 'info@herzstiftung.de');
        $this->fromName   = ($cfg['from_name'] ?? '') !== '' ? (string)$cfg['from_name'] : env('SMTP_FROM_NAME', 'Deutsche Herzstiftung e.V.');
        $this->encryption = strtolower((string)(($cfg['secure'] ?? '') !== '' ? $cfg['secure'] : env('SMTP_ENCRYPTION', env('SMTP_SECURE', 'tls'))));
        $this->allowInsecureAuth = (bool)($cfg['allow_insecure_auth'] ?? (env('SMTP_ALLOW_INSECURE_AUTH', '0') === '1'));
        $this->requestDsn = (bool)($cfg['dsn'] ?? (env('SMTP_REQUEST_DSN', '1') === '1'));
        $this->timeout = max(1, min(60, (int)($cfg['timeout'] ?? env('SMTP_TIMEOUT', '15'))));
    }

    /**
     * E-Mail senden
     */
    /**
     * @param array $attachments Optionale Anhänge: [['path' => '/abs/pfad', 'name' => 'datei.pdf'], ...]
     *   oder mit rohem Inhalt: [['content' => $bytes, 'name' => 'datei.pdf', 'mime' => 'application/pdf']]
     */
    public function send(string $to, string $subject, string $bodyHtml, string $bodyText = '', array $attachments = []): bool {
        $this->errors          = [];
        $this->smtpLog[$to]    = '';
        $this->messageId = '';
        $this->attemptId = bin2hex(random_bytes(16));
        try {
            $this->validateInput($to, $subject);
            $domain = substr($this->fromEmail, strrpos($this->fromEmail, '@') + 1);
            $this->messageId = '<' . $this->attemptId . '@' . $domain . '>';
            if ($bodyText === '') {
                $bodyText = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $bodyHtml));
            }
            $boundary = bin2hex(random_bytes(24));
            $headers = $this->buildHeaders($to, $subject, $boundary, !empty($attachments));
            $body = $this->buildBody($bodyHtml, $bodyText, $boundary, $attachments);
            return $this->sendViaSMTP($to, $headers, $body);
        } catch (\Throwable $e) {
            $this->errors[] = $e->getMessage();
            if (empty($this->smtpLog[$to])) {
                $this->smtpLog[$to] = 'attempt_id: ' . $this->attemptId
                    . ($this->messageId !== '' ? "\nmessage_id: " . $this->messageId : '')
                    . "\nstarted_at: " . gmdate('c') . "\nstage: VALIDATE\noutcome: not_sent\nFEHLER: " . $e->getMessage();
            }
            return false;
        }
    }

    private function validateInput(string $to, string $subject): void {
        foreach (['Empfänger' => $to, 'Absender' => $this->fromEmail] as $label => $email) {
            if (preg_match('/[\x00-\x20\x7f]/', $email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException($label . '-Adresse ungültig (genau eine Adresse erforderlich).');
            }
        }
        foreach ([$subject, $this->fromName] as $value) {
            if (preg_match('/[\x00-\x1f\x7f]/', $value) || !mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException('Ungültige Steuerzeichen oder UTF-8-Kodierung im Mail-Header.');
            }
        }
        if ($this->host === '' || !preg_match('/^[a-z0-9.-]+$/iD', $this->host) ||
            $this->port < 1 || $this->port > 65535) {
            throw new InvalidArgumentException('Ungültiger SMTP-Host oder Port.');
        }
        if (!in_array($this->encryption, ['tls', 'ssl', 'none'], true)) {
            throw new InvalidArgumentException('Unbekannte SMTP-Verschlüsselung; erlaubt: tls, ssl, none.');
        }
        if ($this->user !== '' && $this->encryption === 'none' && !$this->allowInsecureAuth) {
            throw new RuntimeException('SMTP-Authentifizierung ohne TLS ist gesperrt. SMTP-Konfiguration korrigieren.');
        }
    }

    private function sendViaSMTP(string $to, string $headers, string $body): bool {
        $t0  = microtime(true);
        $log = [];
        $enc = $this->encryption;
        // Aktuelle Protokoll-Phase — bei einem Fehler wird sie mitgespeichert, damit im
        // Monitor erkennbar ist, WO der Versand scheiterte (Verbindung/Auth/Empfänger …).
        $stage  = 'CONNECT';
        $socket = null;
        $accepted = false;
        $dataStarted = false;

        $log[] = 'attempt_id: ' . $this->attemptId;
        $log[] = 'message_id: ' . $this->messageId;
        $log[] = 'started_at: ' . gmdate('c');
        $log[] = "connect: {$this->host}:{$this->port} enc={$enc} from={$this->fromEmail}";

        try {
            $context = stream_context_create(['ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $this->host,
                'SNI_enabled' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ]]);
            $socket = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port,
                $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);
            if (!$socket) {
                throw new \Exception("SMTP-Verbindung fehlgeschlagen: $errstr ($errno)");
            }
            stream_set_timeout($socket, $this->timeout);

            $stage    = 'GREETING';
            $greeting = $this->readResponse($socket, 220);
            $log[]    = '< ' . trim(preg_replace('/[\r\n]+/', ' | ', $greeting));

            $stage = 'EHLO';
            $ehloName = substr($this->fromEmail, strrpos($this->fromEmail, '@') + 1);
            $ehlo  = $this->sendCommand($socket, 'EHLO ' . $ehloName, 250);
            $log[] = '> EHLO < ' . trim(explode("\n", $ehlo)[0]);

            if ($enc === 'tls') {
                $stage   = 'STARTTLS';
                if (!preg_match('/^250[ -]STARTTLS\b/im', $ehlo)) {
                    throw new RuntimeException('SMTP-Server bietet kein STARTTLS an; kein unverschlüsselter Fallback.');
                }
                $tlsResp = $this->sendCommand($socket, 'STARTTLS', 220);
                $log[]   = '> STARTTLS < ' . trim($tlsResp);
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new \Exception('TLS-Handshake fehlgeschlagen');
                }
                $log[]  = 'tls: handshake OK';
                $ehlo2  = $this->sendCommand($socket, 'EHLO ' . $ehloName, 250);
                $log[]  = '> EHLO(post-tls) < ' . trim(explode("\n", $ehlo2)[0]);
                $ehlo = $ehlo2;
            }
            if ($enc !== 'none') {
                $crypto = stream_get_meta_data($socket)['crypto'] ?? [];
                $log[] = 'tls: ' . ($crypto['protocol'] ?? 'aktiv') . ' ' . ($crypto['cipher_name'] ?? '');
            }

            if (!empty($this->user)) {
                $stage = 'AUTH';
                if (!preg_match('/^250[ -]AUTH(?:=|\s)[^\r\n]*\bLOGIN\b/im', $ehlo)) {
                    throw new RuntimeException('SMTP-Server bietet AUTH LOGIN nicht an.');
                }
                $this->sendCommand($socket, 'AUTH LOGIN', 334);
                $this->sendCommand($socket, base64_encode($this->user), 334);
                $authResp = $this->sendCommand($socket, base64_encode($this->pass), 235);
                $log[]    = '> AUTH LOGIN < ' . trim($authResp);
            }

            $stage = 'MAIL FROM';
            $dsn = $this->requestDsn && (bool)preg_match('/^250[ -]DSN\b/im', $ehlo);
            $log[] = 'dsn: ' . ($dsn ? 'requested SUCCESS,FAILURE,DELAY; return=HDRS; envid=' . $this->attemptId
                : ($this->requestDsn ? 'not_supported' : 'disabled'));
            $mailCommand = "MAIL FROM:<{$this->fromEmail}>";
            if ($dsn) $mailCommand .= ' RET=HDRS ENVID=' . $this->attemptId;
            $mf    = $this->sendCommand($socket, $mailCommand, 250);
            $log[] = '> MAIL FROM < ' . trim($mf);

            $stage = 'RCPT TO';
            $rcpt  = $this->sendCommand($socket, "RCPT TO:<{$to}>" . ($dsn ? ' NOTIFY=SUCCESS,FAILURE,DELAY' : ''), [250, 251, 252]);
            $log[] = '> RCPT TO:' . $to . ' < ' . trim($rcpt);

            $stage = 'DATA';
            $this->sendCommand($socket, 'DATA', 354);
            $dataStarted = true;
            $message = $headers . "\r\n\r\n" . $body;
            $message = preg_replace('/\r\n|\r|\n/', "\r\n", $message);
            $message = preg_replace('/^\./m', '..', $message);
            $this->writeAll($socket, rtrim($message, "\r\n") . "\r\n.\r\n");
            $dataResp = $this->readResponse($socket, 250);
            $log[]    = '> DATA < ' . trim($dataResp);
            $accepted = true;
            $log[] = 'accepted_at: ' . gmdate('c');
            $log[] = 'outcome: accepted';

            $stage = 'QUIT';
            $this->sendCommand($socket, 'QUIT', 221);
            fclose($socket);

            $log[]              = 'elapsed_ms: ' . (int)round((microtime(true) - $t0) * 1000);
            $this->smtpLog[$to] = implode("\n", $log);

            return true;
        } catch (\Throwable $e) {
            // Teil-Dialog bis zum Fehlerpunkt + Phase erhalten — das ist die eigentliche
            // Diagnose. smtpLog wird hier final gesetzt; send() überschreibt es nicht mehr.
            if (is_resource($socket)) { @fclose($socket); }
            $log[]              = 'stage: ' . $stage;
            if ($accepted) {
                $log[] = 'warning: SMTP-Abschluss fehlgeschlagen, Nachricht bereits angenommen: ' . $e->getMessage();
            } else {
                $uncertain = $dataStarted && $e->getCode() < 400;
                $log[] = 'outcome: ' . ($uncertain ? 'unknown' : 'not_sent');
                $log[] = 'FEHLER: ' . $e->getMessage();
                if ($uncertain) $log[] = 'warning: Annahme unklar; vor erneutem Versand beim Mailserver prüfen (Dublettenrisiko).';
                $this->errors[] = "[{$stage}] " . $e->getMessage()
                    . ($uncertain ? ' Annahme unklar; nicht automatisch erneut senden (Dublettenrisiko).' : '');
            }
            $log[]              = 'elapsed_ms: ' . (int)round((microtime(true) - $t0) * 1000);
            $this->smtpLog[$to] = implode("\n", $log);
            return $accepted;
        }
    }

    private function writeAll($socket, string $data): void {
        $length = strlen($data);
        for ($offset = 0; $offset < $length;) {
            $written = @fwrite($socket, substr($data, $offset, 16384));
            if ($written === false || $written === 0) {
                throw new RuntimeException('SMTP-Schreibfehler/Timeout; Übertragung unvollständig.');
            }
            $offset += $written;
        }
    }

    private function sendCommand($socket, string $command, int|array $expectedCode): string {
        $this->writeAll($socket, $command . "\r\n");
        return $this->readResponse($socket, $expectedCode);
    }

    private function readResponse($socket, int|array $expectedCode): string {
        $response = '';
        $code = null;
        $expected = (array)$expectedCode;
        for ($lines = 0; $lines < 100; $lines++) {
            $line = @fgets($socket, 515);
            if ($line === false || !str_ends_with($line, "\r\n")) {
                throw new RuntimeException('SMTP-Antwort fehlt oder ist unvollständig (Verbindung/Timeout).');
            }
            if (strlen($line) > 512 ||
                !preg_match('/^([2-5]\d{2})(?:([ -])[^\r\n]*)?\r\n$/D', $line, $match) ||
                ($code !== null && $code !== (int)$match[1])) {
                throw new RuntimeException('Ungültige SMTP-Antwort.');
            }
            $code = (int)$match[1];
            $response .= $line;
            if (($match[2] ?? ' ') === ' ') {
                if (!in_array($code, $expected, true)) {
                    throw new RuntimeException('SMTP-Fehler: Erwartet ' . implode('/', $expected)
                        . ', erhalten: ' . trim($response), $code);
                }
                return $response;
            }
        }
        throw new RuntimeException('SMTP-Antwort überschreitet das Zeilenlimit.');
    }

    private function buildHeaders(string $to, string $subject, string $boundary, bool $hasAttachments = false): string {
        $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n", 9);
        $encodedFrom = mb_encode_mimeheader($this->fromName, 'UTF-8', 'B', "\r\n", 6) . ' <' . $this->fromEmail . '>';
        $contentType = $hasAttachments
            ? "multipart/mixed; boundary=\"$boundary\""
            : "multipart/alternative; boundary=\"$boundary\"";

        return implode("\r\n", [
            "From: $encodedFrom",
            "To: $to",
            "Subject: $encodedSubject",
            'Message-ID: ' . $this->messageId,
            "MIME-Version: 1.0",
            "Content-Type: $contentType",
            "X-Mailer: PHP-Admin-Backend",
            "Date: " . date('r'),
        ]);
    }

    private function buildBody(string $html, string $text, string $boundary, array $attachments = []): string {
        if (empty($attachments)) {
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

        // Anhänge vorhanden: äußerer multipart/mixed-Teil umschließt den bisherigen
        // multipart/alternative-Teil (Text+HTML) sowie je einen Teil pro Anhang.
        $altBoundary = md5($boundary . 'alt');
        $parts = [
            "--$boundary",
            "Content-Type: multipart/alternative; boundary=\"$altBoundary\"",
            "",
            "--$altBoundary",
            "Content-Type: text/plain; charset=UTF-8",
            "Content-Transfer-Encoding: base64",
            "",
            chunk_split(base64_encode($text)),
            "--$altBoundary",
            "Content-Type: text/html; charset=UTF-8",
            "Content-Transfer-Encoding: base64",
            "",
            chunk_split(base64_encode($html)),
            "--$altBoundary--",
        ];

        foreach ($attachments as $att) {
            if (!is_array($att)) throw new InvalidArgumentException('Ungültiger Mail-Anhang.');
            $path    = $att['path'] ?? '';
            $content = array_key_exists('content', $att) ? $att['content'] : ($path !== '' && is_file($path) ? file_get_contents($path) : false);
            if (!is_string($content)) throw new RuntimeException('Mail-Anhang konnte nicht gelesen werden.');

            $name     = (string)($att['name'] ?? basename($path) ?: 'anhang');
            if (preg_match('/[\x00-\x1f\x7f]/', $name) || !mb_check_encoding($name, 'UTF-8')) {
                throw new InvalidArgumentException('Ungültiger Anhang-Dateiname.');
            }
            $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $name);
            $mime     = $att['mime'] ?? (function_exists('mime_content_type') && $path !== '' ? (@mime_content_type($path) ?: 'application/octet-stream') : 'application/octet-stream');
            if (!is_string($mime) || !preg_match('~^[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+$~iD', $mime)) {
                throw new InvalidArgumentException('Ungültiger MIME-Typ des Mail-Anhangs.');
            }

            $parts[] = "--$boundary";
            $parts[] = "Content-Type: $mime; name=\"$safeName\"";
            $parts[] = "Content-Transfer-Encoding: base64";
            $parts[] = "Content-Disposition: attachment; filename=\"$safeName\";\r\n filename*=UTF-8''" . rawurlencode($name);
            $parts[] = "";
            $parts[] = chunk_split(base64_encode($content));
        }

        $parts[] = "--$boundary--";

        return implode("\r\n", $parts);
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

    /**
     * E-Mail an mehrere Empfänger senden (je eigene Verbindung).
     * Gibt die Liste der fehlgeschlagenen Adressen zurück (leer = alles ok).
     */
    public function sendToMany(array $recipients, string $subject, string $bodyHtml): array {
        $failed = [];
        $errors = [];
        foreach ($recipients as $to) {
            if (!$this->send($to, $subject, $bodyHtml)) {
                $failed[] = $to;
                array_push($errors, ...$this->errors);
            }
        }
        $this->errors = $errors;
        return $failed;
    }

    public function getErrors(): array {
        return $this->errors;
    }

    /**
     * Kombiniert send() + mailer-Tabellen-Eintrag in einem Aufruf.
     * true bedeutet SMTP-Annahme, nicht Zustellung. Logfehler werden separat gemeldet.
     */
    public function sendAndLog(
        PDO    $db,
        string $to,
        string $subject,
        string $bodyHtml,
        string $triggeredBy = '',
        string $timestamp   = '',
        array  $attachments = [],
        ?string &$logId = null
    ): bool {
        $ok = $this->send($to, $subject, $bodyHtml, '', $attachments);
        if (!logMailerEntry($db, $to, $subject, $bodyHtml, "=== {$to} ===\n" . $this->smtpLog[$to], $triggeredBy, $timestamp, $logId)) {
            $this->errors[] = 'Versandprotokoll konnte nicht gespeichert werden. SMTP-Ergebnis unverändert; nicht allein deshalb erneut senden.';
        }
        return $ok;
    }

    /** Gibt den SMTP-Response je Empfänger zurück: ['addr@example.com' => '250 OK ...'] */
    public function getSmtpLog(): array {
        return $this->smtpLog;
    }

    /** Gibt den SMTP-Rohdialog pro Empfänger zurück: ['addr' => 'connect: ...\n...'] */
    public function getSmtpLogText(): string {
        $blocks = [];
        foreach ($this->smtpLog as $to => $resp) {
            $blocks[] = "=== {$to} ===\n" . ($resp ?: '(kein Response)');
        }
        return implode("\n\n", $blocks);
    }
}

/**
 * Mail-Erzeugung/-Versand fuer Bestellbestaetigungen.
 *
 * Wird aktuell ausschliesslich vom Resend in bestellungen.php verwendet
 * (handleOrderResendMail). Die Klasse kapselt das Laden des HTML-Templates,
 * das Ersetzen der Platzhalter und den Versand.
 *
 * Anpassungen gegenueber der urspruenglichen Vorlage:
 * - readMailTemplate() zeigt auf das reale Verzeichnis mail_templates/.
 * - send() ist an SmtpMailer::sendAndLog() gekoppelt: protokolliert in die
 *   mailer-Tabelle (inkl. Quelle) und liefert bool zurueck.
 * - orderMail()/orderMailFull() geben den Versand-Erfolg als bool weiter,
 *   damit der Aufrufer Erfolg/Fehler anzeigen kann.
 */
class MailController
{
    private PDO    $db;
    private string $source;
    /** @var string[] */
    private array  $errors = [];

    public function __construct(PDO $db, string $source = '')
    {
        $this->db     = $db;
        $this->source = $source;
    }

    /** @return string[] SMTP-/Versandfehler des letzten send()-Aufrufs */
    public function getErrors(): array
    {
        return $this->errors;
    }

    public function readMailTemplate(string $subtemplate = ''): string
    {
        // Templates liegen unter mail_templates/<name>.html
        // ('_bestellung' -> 'bestellung.html')
        $name = ltrim($subtemplate, '_');
        $path = __DIR__ . '/mail_templates/' . $name . '.html';
        if (!is_file($path)) {
            return '';
        }
        return file_get_contents($path) ?: '';
    }

    public function send(string $subject, string $text, string $email): bool
    {
        $this->errors = [];
        $mailer = new SmtpMailer();
        $ok = $mailer->sendAndLog($this->db, $email, $subject, $text, $this->source);
        if (!$ok) {
            $this->errors = $mailer->getErrors();
        }
        return $ok;
    }

    public function orderMail(string $email, string $salutation, string $user, string $basket, string $ordernumber, string $paymentmode, string $summe): bool
    {
        return $this->orderMailFull($email, $salutation, $user, $basket, $ordernumber, $paymentmode, $summe, '');
    }

    public function orderMailFull(
        string $email,
        string $salutation,
        string $user,
        string $basket,
        string $ordernumber,
        string $paymentmode,
        string $summe,
        string $kosten
    ): bool {
        $fileAsString = $this->readMailTemplate('_bestellung');

        $vorkassenhinweis3 = "Sie haben als Zahlungsform 'Vorkasse' gewählt. Sobald der Rechnungsbetrag eingegangen ist, wird es an die von Ihnen angegebene Lieferadresse versendet.<br/> ";

        $vorkassenhinweis = "<b>Bitte überweisen Sie den Rechnungsbetrag auf folgendes Bankkonto:</b><br/> ";
        $vorkassenhinweis .= "Deutsche Herzstiftung e.V.<br/>IBAN DE65 5008 0000 0098 1515 15<br/>BIC DRESDEFFXXX<br/>";
        $vorkassenhinweis .= "Commerzbank Frankfurt<br/>Verwendungszweck: " . $ordernumber . "<br/><br/>";

        $vorkassenhinweis2 = "Nach Eingang des Betrags auf unserem Konto wird die Ware versendet.<br/> ";

        $lastschrifthinweis = "<b>Zahlungsdetails: Einzugsermächtigung - bitte nicht überweisen</b><br/>";

        $mailtext = str_replace("{{ANREDE}}", $salutation, $fileAsString);
        $mailtext = str_replace("{{USER}}", $user, $mailtext);
        $mailtext = str_replace("{{BASKET}}", $basket, $mailtext);
        $mailtext = str_replace("{{ORDERNUMBER}}", $ordernumber, $mailtext);

        if ($summe === "0.0") {
            $mailtext = str_replace("{{FREI}}", "Versand: kostenfrei<br/>", $mailtext);
            $mailtext = str_replace("{{TITEL}}", "Lieferadresse:", $mailtext);
        } else {
            if ($paymentmode === "Vorkasse" && $summe !== "0.0") {
                $mailtext = str_replace("{{VORKASSE}}", $vorkassenhinweis, $mailtext);
                $mailtext = str_replace("{{VORKASSE2}}", $vorkassenhinweis2, $mailtext);
                $mailtext = str_replace("{{VORKASSE3}}", $vorkassenhinweis3, $mailtext);
            }

            if (($paymentmode === "" || $paymentmode === "Lastschrift") && $summe !== "0.0") {
                $mailtext = str_replace("{{LASTSCHRIFT}}", $lastschrifthinweis, $mailtext);
            }

            $mailtext = str_replace("{{TITEL}}", "Rechnungs- und Lieferadresse:", $mailtext);
            $mailtext = str_replace("{{KOSTEN}}", $kosten, $mailtext);
        }

        $mailtext = str_replace("{{FREI}}", "", $mailtext);
        $mailtext = str_replace("{{VORKASSE}}", "", $mailtext);
        $mailtext = str_replace("{{VORKASSE2}}", "", $mailtext);
        $mailtext = str_replace("{{VORKASSE3}}", "", $mailtext);
        $mailtext = str_replace("{{KOSTEN}}", "", $mailtext);
        $mailtext = str_replace("{{LASTSCHRIFT}}", "", $mailtext);

        return $this->send("Danke für Ihre Bestellung!", $mailtext, $email);
    }
}

/**
 * Rendert die Bestellbestaetigung aus mail_templates/bestellung.html.
 * Unterstuetzt sowohl die neuen Platzhalter aus dem Archiv-Template
 * als auch die vorherigen Platzhalter fuer Rueckwaertskompatibilitaet.
 *
 * @param array<int, array{name:string,item_id:string,qty:int,line:float}> $lineItems
 * @param array<string, string> $options
 */
function buildOrderConfirmationHtml(string $fullName, string $ident, array $lineItems, float $sum, array $options = []): string
{
    $basketRows = '';
    foreach ($lineItems as $entry) {
        $name   = trim((string)($entry['name'] ?? 'Artikel'));
        $itemId = trim((string)($entry['item_id'] ?? ''));
        $qty    = max(1, (int)($entry['qty'] ?? 1));
        $line   = round((float)($entry['line'] ?? 0), 2);

        $basketRows .= '<tr>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #e9ecef">' . e($name)
            . ($itemId !== '' ? ' <small style="color:#6c757d">(' . e($itemId) . ')</small>' : '')
            . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #e9ecef;text-align:center">' . $qty . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #e9ecef;text-align:right">' . number_format($line, 2, ',', '.') . ' EUR</td>'
            . '</tr>';
    }
    if ($basketRows === '') {
        $basketRows = '<tr><td colspan="3" style="padding:6px 8px;border-bottom:1px solid #e9ecef;color:#6c757d">Keine Positionen vorhanden.</td></tr>';
    }

    $totalFormatted = number_format($sum, 2, ',', '.') . ' EUR';
    $basketHtml = '<table style="width:100%;border-collapse:collapse;margin:10px 0">'
        . '<thead><tr>'
        . '<th style="text-align:left;padding:6px 8px;border-bottom:2px solid #dee2e6">Artikel</th>'
        . '<th style="text-align:center;padding:6px 8px;border-bottom:2px solid #dee2e6">Menge</th>'
        . '<th style="text-align:right;padding:6px 8px;border-bottom:2px solid #dee2e6">Betrag</th>'
        . '</tr></thead><tbody>' . $basketRows . '</tbody>'
        . '<tfoot><tr>'
        . '<td colspan="2" style="padding:8px;border-top:2px solid #dee2e6;text-align:right"><strong>Gesamt</strong></td>'
        . '<td style="padding:8px;border-top:2px solid #dee2e6;text-align:right"><strong>' . $totalFormatted . '</strong></td>'
        . '</tr></tfoot>'
        . '</table>';

    $paymentMethod = strtoupper(trim((string)($options['payment_method'] ?? '')));
    $vorkasse = '';
    $lastschrift = '';
    if ($paymentMethod === 'LASTDEB' || $paymentMethod === 'LASTSCHRIFT' || $paymentMethod === 'LAST') {
        $lastschrift = 'Zahlungsart: Lastschrift<br />';
    } else {
        $vorkasse = 'Zahlungsart: Vorkasse<br />';
    }

    $salutation = trim((string)($options['salutation'] ?? ''));
    if ($salutation === '') {
        $salutation = trim($fullName);
    }
    if ($salutation === '') {
        $salutation = 'Guten Tag';
    }

    $templatePath = __DIR__ . '/mail_templates/bestellung.html';
    $template = is_readable($templatePath) ? (string)file_get_contents($templatePath) : '';

    if ($template === '') {
        $template = '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#212529">'
            . '<p>{{ANREDE}},</p>'
            . '<p>herzlichen Dank fuer Ihre Bestellung. Gerne bestaetigen wir Ihnen den Eingang Ihrer Bestellung mit der Bestellnummer: {{ORDERNUMBER}}</p>'
            . '<p><b>Zusammenfassung Ihrer Bestellung: {{ORDERNUMBER}}</b></p>'
            . '{{BASKET}}'
            . '<p><b>{{TITEL}}</b><br />{{USER}}</p>'
            . '<p>{{KOSTEN}}{{VORKASSE}}{{LASTSCHRIFT}}{{FREI}}</p>'
            . '<p>Mit herzlichen Gruessen<br />Ihre Deutsche Herzstiftung</p>'
            . '<p><b>Bitte beachten Sie: Diese E-Mail wurde automatisch erstellt. Hierauf bitte nicht antworten.</b></p>'
            . '</body></html>';
    }

    $values = [
        '{{ANREDE}}'      => e($salutation),
        '{{ORDERNUMBER}}' => e($ident),
        '{{BASKET}}'      => $basketHtml,
        '{{TITEL}}'       => e(trim((string)($options['title'] ?? 'Lieferadresse'))),
        '{{USER}}'        => trim((string)($options['user'] ?? e($fullName))),
        '{{KOSTEN}}'      => trim((string)($options['kosten'] ?? ('<b>Gesamtbetrag: ' . $totalFormatted . '</b><br />'))),
        '{{VORKASSE}}'    => trim((string)($options['vorkasse'] ?? $vorkasse)),
        '{{LASTSCHRIFT}}' => trim((string)($options['lastschrift'] ?? $lastschrift)),
        '{{FREI}}'        => trim((string)($options['frei'] ?? 'Versandkostenfrei innerhalb Deutschlands.<br />')),

        // Rueckwaertskompatibilitaet zum bisherigen Template
        '{{NAME}}'        => e($fullName),
        '{{IDENT}}'       => e($ident),
        '{{ROWS}}'        => $basketRows,
        '{{TOTAL}}'       => $totalFormatted,
    ];

    return strtr($template, $values);
}

/**
 * Schreibt einen Mail-Versand in die mailer-Tabelle.
 * Logging-Fehler werden explizit geloggt und separat signalisiert.
 * Ein Logfehler darf eine bereits angenommene Mail nicht erneut versenden lassen.
 *
 * @param string $triggeredBy  Quelle/Admin-User, z.B. "sprechstunde | markus"
 * @param string $timestamp    Optionaler Zeitstempel (ISO-Format); leer = NOW()
 */
function logMailerEntry(
    PDO    $db,
    string $address,
    string $subject,
    string $content,
    string $smtpResponse,
    string $triggeredBy = '',
    string $timestamp   = '',
    ?string &$logId = null
): bool {
    $logId = null;
    try {
        $prefix   = $triggeredBy !== '' ? "source: {$triggeredBy}\n" : '';
        $entries = mailerSmtpTrace($smtpResponse);
        if (count($entries) > 1) {
            foreach ($entries as $entry) {
                if ($entry['recipient'] !== null && strcasecmp($entry['recipient'], $address) === 0) {
                    $smtpResponse = "=== {$entry['recipient']} ===\n" . $entry['raw'];
                    break;
                }
            }
        }
        preg_match_all('/^attempt_id:\s*([a-f0-9]{32})\s*$/m', $smtpResponse, $attempts);
        $attemptKey = $attempts[1] ? implode('|', $attempts[1]) : bin2hex(random_bytes(16));
        $checksum = hash('sha256', $address . $subject . $content . '|' . $attemptKey);
        $ts       = ($timestamp !== '') ? $timestamp : date('Y-m-d H:i:s');
        $db->prepare(
            "INSERT INTO mailer (address, subject, content, checksum, timestamp, smtp_response)
             VALUES (:addr, :subj, :body, :chk, :ts, :smtp)"
        )->execute([
            ':addr' => $address,
            ':subj' => $subject,
            ':body' => $content,
            ':chk'  => $checksum,
            ':ts'   => $ts,
            ':smtp' => $prefix . $smtpResponse,
        ]);
        $id = $db->lastInsertId();
        $logId = $id !== false && $id !== '0' ? $id : null;
        return true;
    } catch (\Throwable $e) {
        error_log('Mailer-Protokollierung fehlgeschlagen: ' . get_class($e) . ' code=' . $e->getCode()
            . ' attempt=' . ($attemptKey ?? 'unbekannt'));
        return false;
    }
}
