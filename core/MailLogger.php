<?php
declare(strict_types=1);

/**
 * MailLogger — Persistenz + Dublettenschutz für die konsolidierte mailer-Tabelle.
 *
 * Schreibt das vollständige ("perfekte") Log je Sendung:
 *   address, bcc, subject, template, content(BLOB), content_text,
 *   checksum, source, origin, from_email, from_name,
 *   smtp_response, smtp_code, status, elapsed_ms, message_id,
 *   triggered_by, attachments
 *
 * Dedup: checksum ist UNIQUE. Ein erneuter Versand derselben Mail aktualisiert
 * via ON DUPLICATE KEY UPDATE den bestehenden Datensatz (Status/SMTP/Timing),
 * statt eine Doublette anzulegen. Für legitim wiederholbare Mails erzeugt die
 * Fassade einen abweichenden checksum (Nonce).
 *
 * Alle Schreibzugriffe laufen über Prepared Statements.
 */
final class MailLogger
{
    public const STATUS_SENT    = 'sent';
    public const STATUS_SKIPPED = 'skipped_duplicate';
    public const STATUS_FAILED  = 'failed';
    public const STATUS_DRYRUN  = 'dry_run';

    private \mysqli $db;
    private int     $dedupWindowSeconds;
    private array   $exemptSubjects;

    public function __construct(\mysqli $db, array $opts = [])
    {
        $this->db                 = $db;
        $this->dedupWindowSeconds = (int) ($opts['dedup_window'] ?? 0);
        $this->exemptSubjects     = $opts['exempt_subjects'] ?? [];
        @mysqli_set_charset($this->db, 'utf8mb4');
    }

    public function checksum(string $to, string $subject, string $body): string
    {
        return hash('sha256', $to . $subject . $body);
    }

    /**
     * true, wenn diese Mail bereits erfolgreich versendet wurde
     * (innerhalb des optionalen Fensters) -> nicht erneut senden.
     */
    public function isDuplicate(string $checksum, string $subject): bool
    {
        if (in_array($subject, $this->exemptSubjects, true)) {
            return false;
        }

        $sql = "SELECT 1 FROM mailer WHERE checksum = ? AND status = '" . self::STATUS_SENT . "'";
        if ($this->dedupWindowSeconds > 0) {
            $sql .= ' AND `timestamp` >= (NOW() - INTERVAL ? SECOND)';
        }
        $sql .= ' LIMIT 1';

        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            error_log('MailLogger::isDuplicate prepare failed: ' . $this->db->error);
            return false; // im Zweifel senden statt legitime Mail verschlucken
        }
        if ($this->dedupWindowSeconds > 0) {
            $stmt->bind_param('si', $checksum, $this->dedupWindowSeconds);
        } else {
            $stmt->bind_param('s', $checksum);
        }
        $stmt->execute();
        $res   = $stmt->get_result();
        $found = ($res && $res->num_rows > 0);
        $stmt->close();
        return $found;
    }

    /**
     * Schreibt/aktualisiert den mailer-Datensatz. Gibt die Datensatz-ID zurück
     * (0 wenn nur ein bestehender Datensatz aktualisiert wurde).
     *
     * @param array<string,mixed> $d Keys: to, bcc, subject, template, content,
     *   content_text, checksum, source, origin, from_email, from_name,
     *   smtp_response, smtp_code, status, elapsed_ms, message_id, triggered_by,
     *   attachments
     */
    public function record(array $d): int
    {
        $sql = 'INSERT INTO mailer
                  (address, bcc, subject, template, content, content_text, checksum,
                   source, origin, from_email, from_name, smtp_response, status,
                   smtp_code, elapsed_ms, message_id, triggered_by, attachments)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                   smtp_response = VALUES(smtp_response),
                   status        = VALUES(status),
                   smtp_code     = VALUES(smtp_code),
                   elapsed_ms    = VALUES(elapsed_ms),
                   source        = VALUES(source),
                   `timestamp`   = CURRENT_TIMESTAMP';

        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            error_log('MailLogger::record prepare failed: ' . $this->db->error);
            return 0;
        }

        $address      = (string) ($d['to']           ?? '');
        $bcc          = isset($d['bcc']) && $d['bcc'] !== '' ? (string) $d['bcc'] : null;
        $subject      = (string) ($d['subject']      ?? '');
        $template     = isset($d['template']) && $d['template'] !== '' ? (string) $d['template'] : null;
        $content      = (string) ($d['content']      ?? '');
        $contentText  = (string) ($d['content_text'] ?? '');
        $checksum     = (string) ($d['checksum']     ?? '');
        $source       = (string) ($d['source']       ?? '');
        $origin       = (string) ($d['origin']       ?? '');
        $fromEmail    = (string) ($d['from_email']   ?? '');
        $fromName     = (string) ($d['from_name']    ?? '');
        $smtpResponse = (string) ($d['smtp_response'] ?? '');
        $status       = (string) ($d['status']       ?? '');
        $smtpCode     = (int)    ($d['smtp_code']    ?? 0);
        $elapsedMs    = (int)    ($d['elapsed_ms']   ?? 0);
        $messageId    = (string) ($d['message_id']   ?? '');
        $triggeredBy  = (string) ($d['triggered_by'] ?? '');
        $attachments  = isset($d['attachments']) && $d['attachments'] !== '' ? (string) $d['attachments'] : null;

        // Typen: address s, bcc s, subject s, template s, content s(blob),
        // content_text s, checksum s, source s, origin s, from_email s,
        // from_name s, smtp_response s, status s (=13×s), smtp_code i,
        // elapsed_ms i, message_id s, triggered_by s, attachments s
        $stmt->bind_param(
            'sssssssssssssiisss',
            $address, $bcc, $subject, $template, $content, $contentText, $checksum,
            $source, $origin, $fromEmail, $fromName, $smtpResponse, $status,
            $smtpCode, $elapsedMs, $messageId, $triggeredBy, $attachments
        );

        $ok = $stmt->execute();
        if (!$ok) {
            error_log('MailLogger::record execute failed: ' . $stmt->error);
            $stmt->close();
            return 0;
        }
        $id = (int) $stmt->insert_id;
        $stmt->close();
        return $id;
    }
}
