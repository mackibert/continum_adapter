<?php
declare(strict_types=1);

/**
 * DhsMailer — die EINE Fassade für den konsolidierten Mailversand.
 *
 * Kombiniert TemplateEngine + Dublettenschutz + SmtpMailer + "perfektes" Logging
 * in einem Aufruf. Alle bisherigen Sender (Website-Endpoint, FRB-Welcome,
 * Cron-Reports, Admin-Backend, BA-Bestellungen) sollen hierüber laufen.
 *
 * Beispiel:
 *   $r = DhsMailer::send([
 *       'to'           => 'empfaenger@example.com',
 *       'subject'      => 'Willkommen',
 *       'template'     => 'spende',                 // oder 'html' => '...'
 *       'placeholders' => ['NACHNAME' => 'Muster'],
 *       'source'       => 'frb:welcome-donation',   // WOHER kommt die Mail
 *       'triggered_by' => 'system',
 *   ]);
 *   // $r = ['ok'=>true,'status'=>'sent','id'=>123,'origin'=>'DHS','smtp_code'=>250,...]
 */
final class DhsMailer
{
    /**
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function send(array $opts, ?\mysqli $db = null): array
    {
        $db = $db ?? mailer_db();

        $to      = trim((string) ($opts['to'] ?? ''));
        $subject = (string) ($opts['subject'] ?? '');
        $source  = (string) ($opts['source'] ?? 'unbekannt');
        $trigger = (string) ($opts['triggered_by'] ?? (PHP_SAPI === 'cli' ? 'cli' : ($_SERVER['REMOTE_ADDR'] ?? 'system')));
        $dryRun  = (bool) ($opts['dry_run'] ?? false);
        $exempt  = (bool) ($opts['exempt'] ?? false);

        // ── Body: Template oder direkter HTML-Body ──────────────────────────────
        $template = trim((string) ($opts['template'] ?? ''));
        if ($template !== '') {
            $engine = new TemplateEngine();
            try {
                $html = $engine->render($template, (array) ($opts['placeholders'] ?? []));
            } catch (\Throwable $e) {
                return self::fail($source, 'Template-Fehler: ' . $e->getMessage());
            }
        } else {
            $html = (string) ($opts['html'] ?? ($opts['mailtext'] ?? ''));
        }
        $text = (string) ($opts['text'] ?? '');

        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return self::fail($source, 'Ungueltige Empfaengeradresse');
        }
        if ($subject === '' || $html === '') {
            return self::fail($source, 'Pflichtfelder fehlen (subject/html/template)');
        }

        // ── BCC / Anhänge normalisieren ─────────────────────────────────────────
        $bccInput = $opts['bcc'] ?? '';
        $bccArr   = is_array($bccInput) ? $bccInput : array_filter(array_map('trim', explode(',', (string) $bccInput)));
        $bccStr   = implode(',', $bccArr);
        $attach   = array_values(array_filter((array) ($opts['attachments'] ?? []), 'is_string'));

        // ── Profil (DHS/DSHF/IONOS) ─────────────────────────────────────────────
        $profile = isset($opts['profile']) && $opts['profile'] !== ''
            ? strtoupper((string) $opts['profile'])
            : DhsSmtpMailer::profileForBody($html);

        $mailer = new DhsSmtpMailer($profile);

        // ── Dedup / Checksum ────────────────────────────────────────────────────
        $logger = new MailLogger($db, [
            'dedup_window'    => (int) ($opts['dedup_window'] ?? 0),
            'exempt_subjects' => (array) ($opts['exempt_subjects'] ?? []),
        ]);
        $checksum = $logger->checksum($to, $subject, $html);
        if ($exempt) {
            // legitime Wiederholung: eindeutigen checksum erzwingen (eigener Datensatz)
            $checksum = hash('sha256', $checksum . '|' . microtime(true) . '|' . random_int(0, PHP_INT_MAX));
        }

        if (!$exempt && $logger->isDuplicate($checksum, $subject)) {
            $logger->record(self::row($to, $bccStr, $subject, $template, $html, $mailer,
                $checksum, $source, $trigger, $attach, 'Doublette — nicht versendet', MailLogger::STATUS_SKIPPED, 0));
            return ['ok' => false, 'status' => MailLogger::STATUS_SKIPPED, 'origin' => $profile,
                    'error' => 'Doublette unterdrueckt', 'source' => $source];
        }

        // ── Dry-Run: nur protokollieren, nicht senden ───────────────────────────
        if ($dryRun) {
            $id = $logger->record(self::row($to, $bccStr, $subject, $template, $html, $mailer,
                $checksum, $source, $trigger, $attach, 'DRY-RUN — nicht versendet', MailLogger::STATUS_DRYRUN, 0));
            return ['ok' => true, 'status' => MailLogger::STATUS_DRYRUN, 'id' => $id, 'origin' => $profile,
                    'smtp_code' => 0, 'source' => $source];
        }

        // ── Versand ─────────────────────────────────────────────────────────────
        $ok     = $mailer->send($to, $subject, $html, $text, $bccArr, $attach);
        $status = $ok ? MailLogger::STATUS_SENT : MailLogger::STATUS_FAILED;

        $id = $logger->record(self::row($to, $bccStr, $subject, $template, $html, $mailer,
            $checksum, $source, $trigger, $attach, $mailer->getSmtpLogText(), $status, $mailer->getLastCode()));

        return [
            'ok'        => $ok,
            'status'    => $status,
            'id'        => $id,
            'origin'    => $profile,
            'smtp_code' => $mailer->getLastCode(),
            'elapsed_ms'=> $mailer->getElapsedMs(),
            'source'    => $source,
            'error'     => $ok ? null : implode('; ', $mailer->getErrors()),
        ];
    }

    /** Baut das Datensatz-Array für MailLogger::record(). */
    private static function row(
        string $to, string $bccStr, string $subject, string $template, string $html,
        DhsSmtpMailer $mailer, string $checksum, string $source, string $trigger,
        array $attach, string $smtpResp, string $status, int $code
    ): array {
        return [
            'to'           => $to,
            'bcc'          => $bccStr,
            'subject'      => $subject,
            'template'     => $template,
            'content'      => $html,
            'content_text' => trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $html))),
            'checksum'     => $checksum,
            'source'       => $source,
            'origin'       => $mailer->getProfile(),
            'from_email'   => $mailer->getFromEmail(),
            'from_name'    => $mailer->getFromName(),
            'smtp_response'=> $smtpResp,
            'status'       => $status,
            'smtp_code'    => $code,
            'elapsed_ms'   => $mailer->getElapsedMs(),
            'message_id'   => $mailer->getMessageId(),
            'triggered_by' => $trigger,
            'attachments'  => $attach ? implode(', ', array_map('basename', $attach)) : '',
        ];
    }

    private static function fail(string $source, string $error): array
    {
        return ['ok' => false, 'status' => MailLogger::STATUS_FAILED, 'error' => $error, 'source' => $source];
    }
}
