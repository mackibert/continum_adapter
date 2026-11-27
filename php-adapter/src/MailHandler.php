<?php
/**
 * MailHandler – Bestätigungsmails nach Bestellabschluss
 *
 * Repliziert exakt den Versand von mailer_stage.php, liest aber aus den
 * neuen php_adapter_* Tabellen statt aus babaskets/baaddress.
 *
 * Pro Bestellung werden folgende Mails versendet:
 *   1. Interne Bestellbestätigung → baorder@objectix.de  (mail_template_intern.html)
 *   2. Lieferschein               → baorder@objectix.de  (mail_template_lieferschein.html)
 *   3. Lieferschein               → versand@herzstiftung.de
 *   4. Lieferschein               → gast-waldmann@herzstiftung.de
 *   5. Bestätigung                → E-Mail-Adresse des Bestellers
 *
 * Template-Platzhalter:
 *   {{DATUM}}         Heutiges Datum (dd.mm.yyyy)
 *   {{BESTELLID}}     Session-ID
 *   {{COMPANY}}       Firma/Institution
 *   {{ANREDE}}        Anrede + Titel + Name
 *   {{ADRESSE}}       Formatierte Lieferadresse (HTML)
 *   {{ARTIKEL}}       Artikel-Tabelle kompakt (intern)
 *   {{ARTIKEL_LIEFER}} Artikel-Tabelle mit item_id und Zeilennummern (Lieferschein)
 *   {{VERANSTALTUNG}} Leer bei Shop-Bestellungen
 *   {{BEMERKUNGEN}}   Leer bei Shop-Bestellungen
 *   {{BAMEMBERID}}    Leer bei Shop-Bestellungen (kein Beauftragter-System)
 *   {{APMEMBERID}}    Leer bei Shop-Bestellungen
 */
class MailHandler
{
    private Database $db;
    private Logger   $logger;
    private array    $config;

    public function __construct(Database $db, Logger $logger, array $config)
    {
        $this->db     = $db;
        $this->logger = $logger;
        $this->config = $config;
    }

    // ─── Öffentliche API ──────────────────────────────────────────────────────

    /**
     * Versendet alle Bestätigungsmails für eine abgeschlossene Bestellung.
     *
     * @param  string $sid Session-ID der abgeschlossenen Bestellung
     * @return bool        true wenn alle Mails erfolgreich versendet wurden
     */
    public function sendOrderConfirmation(string $sid): bool
    {
        $this->logger->info('MailHandler: Starte Mailversand', ['sid' => $sid]);

        // PHPMailer laden
        if (!$this->loadPHPMailer()) {
            $this->logger->error('MailHandler: PHPMailer nicht gefunden', [
                'pfad' => $this->config['phpmailer_path'],
            ]);
            return false;
        }

        // Daten laden
        $items   = $this->loadItems($sid);
        $address = $this->loadAddress($sid);

        if (empty($items)) {
            $this->logger->warning('MailHandler: Keine Artikel gefunden', ['sid' => $sid]);
        }

        if (empty($address)) {
            $this->logger->warning('MailHandler: Keine Adressdaten gefunden', ['sid' => $sid]);
        }

        $this->logger->debug('MailHandler: Daten geladen', [
            'sid'         => $sid,
            'items_count' => count($items),
            'has_email'   => !empty($address['email']),
            'firstname'   => $address['firstname'] ?? 'n/a',
            'lastname'    => $address['lastname']  ?? 'n/a',
        ]);

        // Templates laden
        $templateIntern      = $this->loadTemplate($this->config['template_intern']);
        $templateLieferschein= $this->loadTemplate($this->config['template_lieferschein']);

        if ($templateIntern === null || $templateLieferschein === null) {
            return false;
        }

        // Platzhalter befüllen
        $heute     = date('d.m.Y');
        $betreff   = 'Materialbestellung vom ' . $heute;
        $anrede    = $this->buildAnrede($address);
        $adresse   = $this->buildAdresse($address);
        $company   = $address['company'] ?? '';
        $artikel       = $this->buildArtikelTabelle($items);
        $artikelLiefer = $this->buildArtikelLieferschein($items);

        $this->logger->debug('MailHandler: Platzhalter', [
            'anrede'         => $anrede,
            'artikel_count'  => count($items),
            'betreff'        => $betreff,
        ]);

        $replacements = [
            '{{DATUM}}'        => $heute,
            '{{BESTELLID}}'    => $sid,
            '{{COMPANY}}'      => htmlspecialchars($company, ENT_QUOTES),
            '{{ANREDE}}'       => $anrede,
            '{{ADRESSE}}'      => $adresse,
            '{{ARTIKEL}}'      => $artikel,
            '{{ARTIKEL_LIEFER}}'=> $artikelLiefer,
            '{{VERANSTALTUNG}}'=> '',
            '{{BEMERKUNGEN}}'  => '',
            '{{BAMEMBERID}}'   => '',
            '{{APMEMBERID}}'   => '',
        ];

        $mailIntern      = $this->replacePlaceholders($templateIntern,      $replacements);
        $mailLieferschein= $this->replacePlaceholders($templateLieferschein, $replacements);

        $allOk = true;

        // 1. Interne Bestellbestätigung
        foreach ($this->config['recipients_intern'] as $empfaenger) {
            $ok = $this->send($empfaenger, 'Materialanforderung: ' . $betreff, $mailIntern);
            $this->logger->info('MailHandler: intern', ['to' => $empfaenger, 'ok' => $ok]);
            $allOk = $allOk && $ok;
        }

        // 2. Lieferschein an Versand-Empfänger
        foreach ($this->config['recipients_versand'] as $empfaenger) {
            $ok = $this->send($empfaenger, 'Lieferschein: ' . $betreff, $mailLieferschein);
            $this->logger->info('MailHandler: versand', ['to' => $empfaenger, 'ok' => $ok]);
            $allOk = $allOk && $ok;
        }

        // 3. Lieferschein an internen Bestell-Posteingang (analog mailer_stage.php)
        foreach ($this->config['recipients_intern'] as $empfaenger) {
            $ok = $this->send($empfaenger, 'Materialanforderung Lieferschein: ' . $betreff, $mailLieferschein);
            $this->logger->info('MailHandler: lieferschein-intern', ['to' => $empfaenger, 'ok' => $ok]);
            $allOk = $allOk && $ok;
        }

        // 4. Bestätigung an Besteller
        $besteller = $address['email'] ?? '';
        if (!empty($besteller)) {
            $ok = $this->send($besteller, 'Materialanforderung: ' . $betreff, $mailIntern);
            $this->logger->info('MailHandler: besteller', ['to' => $besteller, 'ok' => $ok]);
            $allOk = $allOk && $ok;
        } else {
            $this->logger->warning('MailHandler: Keine Besteller-E-Mail – Bestätigung übersprungen', ['sid' => $sid]);
        }

        $this->logger->info('MailHandler: Mailversand abgeschlossen', ['sid' => $sid, 'all_ok' => $allOk]);
        return $allOk;
    }

    // ─── Datenladen ───────────────────────────────────────────────────────────

    /** Lädt Warenkorb-Artikel der Session */
    private function loadItems(string $sid): array
    {
        return $this->db->fetchAll(
            'SELECT item_id, name, amount FROM php_adapter_basket_items
             WHERE session_id = ? AND amount > 0
             ORDER BY created_at ASC',
            [$sid]
        );
    }

    /**
     * Lädt Adressdaten aus user_data JSON der Session.
     * Gibt leeres Array zurück wenn keine Daten vorhanden.
     */
    private function loadAddress(string $sid): array
    {
        $row = $this->db->fetchOne(
            'SELECT user_data FROM php_adapter_sessions WHERE sid = ?',
            [$sid]
        );

        if (!$row || empty($row['user_data'])) {
            $this->logger->warning('MailHandler: user_data leer', ['sid' => $sid]);
            return [];
        }

        $data = json_decode($row['user_data'], true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('MailHandler: user_data ist kein valides JSON', ['sid' => $sid]);
            return [];
        }

        return $data;
    }

    // ─── Template-Verarbeitung ────────────────────────────────────────────────

    /** Lädt eine Template-Datei, gibt null bei Fehler zurück */
    private function loadTemplate(string $path): ?string
    {
        if (!file_exists($path)) {
            $this->logger->error('MailHandler: Template nicht gefunden', ['path' => $path]);
            return null;
        }
        $content = file_get_contents($path);
        $this->logger->debug('MailHandler: Template geladen', ['path' => $path, 'bytes' => strlen($content)]);
        return $content;
    }

    /** Ersetzt alle Platzhalter in einem Template */
    private function replacePlaceholders(string $template, array $replacements): string
    {
        return str_replace(array_keys($replacements), array_values($replacements), $template);
    }

    // ─── HTML-Bausteine ───────────────────────────────────────────────────────

    /** Baut die Anredezeile (z. B. "Sehr geehrte Frau Dr. Muster") */
    private function buildAnrede(array $address): string
    {
        $sal = trim($address['salutation'] ?? '');
        if ($sal === '2' || strtolower($sal) === 'frau') {
            $prefix = 'Sehr geehrte Frau';
        } else {
            $prefix = 'Sehr geehrter Herr';
        }

        $title    = trim($address['title']    ?? '');
        $lastname = trim($address['lastname'] ?? '');

        return htmlspecialchars(
            trim($prefix . ($title ? ' ' . $title : '') . ($lastname ? ' ' . $lastname : '')),
            ENT_QUOTES
        );
    }

    /** Baut die formatierte Lieferadresse als HTML */
    private function buildAdresse(array $address): string
    {
        $sal = trim($address['salutation'] ?? '');
        if ($sal === '2' || strtolower($sal) === 'frau') {
            $anrede = 'Frau';
        } elseif ($sal === '1' || strtolower($sal) === 'herr') {
            $anrede = 'Herr';
        } else {
            $anrede = '';
        }

        $lines = array_filter([
            trim($anrede . ' ' . ($address['title'] ?? '')),
            trim(($address['firstname'] ?? '') . ' ' . ($address['lastname'] ?? '')),
            trim($address['company']    ?? ''),
            trim(($address['street']    ?? '') . ' ' . ($address['housenumber'] ?? '')),
            trim(($address['zipcode']   ?? '') . ' ' . ($address['city']        ?? '')),
            trim($address['country']    ?? ''),
            trim($address['email']      ?? ''),
        ]);

        return implode('<br />', array_map('htmlspecialchars', $lines));
    }

    /** Kompakte Artikel-Tabelle für die interne Bestätigungsmail */
    private function buildArtikelTabelle(array $items): string
    {
        $html = "<table cellspacing='20px'>";
        foreach ($items as $item) {
            if ((int) $item['amount'] <= 0) {
                continue;
            }
            $html .= '<tr>';
            $html .= '<td>' . (int) $item['amount'] . 'x</td>';
            $html .= '<td>' . htmlspecialchars($item['name'], ENT_QUOTES) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</table>';
        return $html;
    }

    /** Detaillierte Artikel-Tabelle mit Zeilennummern und item_id für den Lieferschein */
    private function buildArtikelLieferschein(array $items): string
    {
        $html  = "<table cellspacing='20px'><caption>Materialanforderung</caption>";
        $html .= '<thead><tr>';
        $html .= '<th>Zeile</th><th>Artikel</th><th>Beschreibung</th><th>Menge</th>';
        $html .= '</tr></thead>';

        $zeile = 10000;
        foreach ($items as $item) {
            $html .= '<tr>';
            $html .= '<td>' . $zeile . '</td>';
            $html .= '<td>' . htmlspecialchars($item['item_id'], ENT_QUOTES) . '</td>';
            $html .= '<td>' . htmlspecialchars($item['name'],    ENT_QUOTES) . '</td>';
            $html .= '<td>' . (int) $item['amount'] . '</td>';
            $html .= '</tr>';
            $zeile += 10000;
        }
        $html .= '</table>';
        return $html;
    }

    // ─── PHPMailer ────────────────────────────────────────────────────────────

    /** Lädt PHPMailer vom konfigurierten Pfad */
    private function loadPHPMailer(): bool
    {
        $path = rtrim($this->config['phpmailer_path'], '/');
        $files = [
            $path . '/Exception.php',
            $path . '/PHPMailer.php',
            $path . '/SMTP.php',
        ];

        foreach ($files as $file) {
            if (!file_exists($file)) {
                $this->logger->error('MailHandler: PHPMailer-Datei fehlt', ['file' => $file]);
                return false;
            }
            require_once $file;
        }

        $this->logger->debug('MailHandler: PHPMailer geladen', ['path' => $path]);
        return true;
    }

    /**
     * Sendet eine einzelne Mail via PHPMailer/SMTP.
     *
     * @param  string $to       Empfänger-Adresse
     * @param  string $subject  Betreff
     * @param  string $body     HTML-Body
     * @return bool             true bei Erfolg
     */
    private function send(string $to, string $subject, string $body): bool
    {
        $this->logger->debug('MailHandler: send()', ['to' => $to, 'subject' => $subject]);

        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);

            // SMTP
            $mail->isSMTP();
            $mail->Host       = $this->config['smtp_host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $this->config['smtp_user'];
            $mail->Password   = $this->config['smtp_password'];
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = (int) $this->config['smtp_port'];
            $mail->CharSet    = 'UTF-8';

            // Absender
            $mail->setFrom($this->config['from_address'], $this->config['from_name']);
            $mail->addReplyTo($this->config['from_address']);

            // Empfänger
            $mail->addAddress($to);

            // Inhalt
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $body;
            $mail->AltBody = strip_tags($body);

            $mail->send();
            $this->logger->debug('MailHandler: Mail gesendet', ['to' => $to]);
            return true;

        } catch (\Exception $e) {
            $this->logger->error('MailHandler: Sendefehler', [
                'to'    => $to,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
