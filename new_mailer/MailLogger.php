<?php
/**
 * MailLogger — Dublettenschutz + Persistenz in die mailer-Tabelle.
 *
 * Ersetzt den (faktisch toten) Fraud-Check aus mailservice/mailer.php:
 * dort war die Bedingung `strpos(..., "Tagesreport") < 0` immer falsch, der
 * Block lief also für keinen Betreff. Hier sauber neu:
 *
 *   - checksum = sha256(empfaenger + subject + body)
 *   - isDuplicate(): wurde diese exakte Mail bereits ERFOLGREICH versendet?
 *     -> dann nicht erneut senden.
 *   - dedup_window (Sekunden): 0 = unbegrenzt (jede frühere Sendung blockt);
 *     > 0 = nur innerhalb des Fensters blocken (erlaubt späteres legitimes
 *     erneutes Senden derselben Mail).
 *   - exempt_subjects: Betreffs, die wiederholt versendet werden dürfen
 *     (Default leer — "keine Doubletten"). Nur befüllen, wenn ein legitimer
 *     Flow identische Mails braucht.
 *
 * content wird als BLOB (Roh-Mailtext) gespeichert.
 * Alle Schreibzugriffe laufen über Prepared Statements (kein SQL-Injection
 * mehr wie in den Altskripten).
 */
class MailLogger
{
    public const STATUS_SENT    = 'sent';
    public const STATUS_SKIPPED = 'skipped_duplicate';
    public const STATUS_FAILED  = 'failed';

    private mysqli $db;
    private int    $dedupWindowSeconds;
    private array  $exemptSubjects;

    public function __construct(mysqli $db, array $opts = [])
    {
        $this->db                 = $db;
        $this->dedupWindowSeconds = (int) ($opts['dedup_window'] ?? 0);
        $this->exemptSubjects     = $opts['exempt_subjects'] ?? [];
    }

    public function checksum(string $to, string $subject, string $body): string
    {
        return hash('sha256', $to . $subject . $body);
    }

    /**
     * true, wenn diese Mail bereits erfolgreich versendet wurde
     * (innerhalb des konfigurierten Fensters) -> nicht erneut senden.
     */
    public function isDuplicate(string $checksum, string $subject): bool
    {
        if (in_array($subject, $this->exemptSubjects, true)) {
            return false;
        }

        $sql = "SELECT 1 FROM mailer WHERE checksum = ? AND status = '" . self::STATUS_SENT . "'";
        if ($this->dedupWindowSeconds > 0) {
            $sql .= ' AND created_at >= (NOW() - INTERVAL ? SECOND)';
        }
        $sql .= ' LIMIT 1';

        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            // Im Zweifel NICHT blocken (lieber senden als legitime Mail verschlucken)
            error_log('MailLogger::isDuplicate prepare failed: ' . $this->db->error);
            return false;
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
     * Eintrag in die mailer-Tabelle schreiben. $body landet als BLOB in content.
     */
    public function record(
        string $to,
        ?string $bcc,
        string $subject,
        string $body,
        string $origin,
        string $checksum,
        string $smtpResponse,
        string $status
    ): bool {
        $sql = 'INSERT INTO mailer (address, bcc, subject, content, checksum, origin, smtp_response, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)';
        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            error_log('MailLogger::record prepare failed: ' . $this->db->error);
            return false;
        }

        $null = null; // Platzhalter für den BLOB, der via send_long_data kommt
        $stmt->bind_param('sssbssss', $to, $bcc, $subject, $null, $checksum, $origin, $smtpResponse, $status);
        $stmt->send_long_data(3, $body); // Index 3 = content
        $ok = $stmt->execute();
        if (!$ok) {
            error_log('MailLogger::record execute failed: ' . $stmt->error);
        }
        $stmt->close();

        return $ok;
    }
}
