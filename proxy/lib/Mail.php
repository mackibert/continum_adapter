<?php
declare(strict_types=1);

/**
 * Mail: Versand der Welcome-Mails. Ersetzt
 *  - MailController.frbDonationMail()
 *  - MailController.frbMemberMail()
 *  - MailController.frbDshfDonationMail()
 *  - MailController.checkMail()  (Multi-Email-Warning)
 *
 * Templates liegen in /templates/*.html mit Platzhaltern wie {{NACHNAME}}.
 *
 * Reportet jeden Versand ans Monitoring (mail_sent / mail_failed) und
 * persistiert ihn in der `mailer`-DB-Tabelle (mit smtp_response, checksum).
 */
final class Mail
{
    public static function donation(array $u, array $f): bool
    {
        return self::send('donation', 'Vielen Dank für Ihre Unterstützung', $u, $f);
    }

    public static function donationDshf(array $u, array $f): bool
    {
        return self::send('donation_dshf', 'Vielen Dank für Ihre DSHF-Spende', $u, $f);
    }

    public static function member(array $u, array $f): bool
    {
        return self::send('member', 'Ihre Mitgliedschaft bei der Deutschen Herzstiftung e.V.', $u, $f);
    }

    public static function multiEmailCheck(array $u): bool
    {
        return self::send('check', 'Hinweis: Mehrere Konten unter Ihrer E-Mail-Adresse', $u, []);
    }

    private static function send(string $template, string $subject, array $u, array $f): bool
    {
        $email = (string)($u['email'] ?? '');
        $clean = Db::cleanEmail($email);
        if ($clean === '' || !filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            Log::audit('WARN', 'mail: invalid recipient', ['template' => $template]);
            Monitor::send('mail_skipped', 'WARN', [
                'template' => $template,
                'reason'   => 'invalid_email',
            ]);
            return false;
        }

        $tplPath = __DIR__ . '/../templates/mail_' . $template . '.html';
        $html = @file_get_contents($tplPath);
        if ($html === false) {
            Log::audit('ERROR', 'mail: template missing', ['template' => $template, 'path' => $tplPath]);
            Monitor::send('mail_failed', 'ERROR', [
                'template' => $template,
                'reason'   => 'template_missing',
            ]);
            return false;
        }
        $html = self::renderTemplate($html, $u, $f);

        $mailer = new SmtpMailer(
            (string)Config::get('SMTP_HOST', ''),
            Config::int('SMTP_PORT', 587),
            (string)Config::get('SMTP_USER', ''),
            (string)Config::get('SMTP_PASS', ''),
            (string)Config::get('SMTP_SECURE', 'tls'),
        );
        $fromEmail = (string)Config::get('SMTP_FROM', '');
        $fromName  = (string)Config::get('SMTP_FROM_NAME', '');
        $t0 = microtime(true);
        $ok = $mailer->send(
            $fromEmail,
            $fromName,
            $clean,
            $subject,
            $html
        );
        $elapsedMs = (int) round((microtime(true) - $t0) * 1000);

        // -------- mailer-Tabelle: Versand persistieren (success ODER failure) --------
        // Bei Erfolg: lastResponse (z.B. "250 2.0.0 OK message accepted").
        // Bei Misserfolg: lastError (z.B. "SMTP expected 250, got: 550 ...").
        $smtpResp = $ok
            ? ($mailer->lastResponse !== '' ? $mailer->lastResponse : 'sent')
            : ($mailer->lastError !== '' ? $mailer->lastError : 'unknown_error');
        $checksum = hash('sha256', $clean . '|' . $subject . '|' . $html);
        // Rich-Felder fürs Dashboard
        $origin   = ($template === 'donation_dshf') ? 'DSHF' : 'DHS';
        $status   = $ok ? 'sent' : 'failed';
        $smtpCode = 0;
        if (preg_match('/\b([2-5]\d{2})\b/', $smtpResp, $mc)) {
            $smtpCode = (int) $mc[1];
        }
        if ($ok && $smtpCode === 0) {
            $smtpCode = 250;
        }
        try {
            Db::insertMailer(
                $clean, $subject, $html, $smtpResp, $checksum,
                'website:frb-' . $template, $origin, $fromEmail, $fromName,
                $status, $smtpCode, $elapsedMs, 'mail_' . $template
            );
        } catch (\Throwable $e) {
            Log::audit('WARN', 'mailer: db insert failed', [
                'template' => $template,
                'err'      => $e->getMessage(),
            ]);
            Monitor::send('mailer_db_write_failed', 'WARN', [
                'template' => $template,
                'error'    => $e->getMessage(),
            ]);
        }
        // -----------------------------------------------------------------------------

        if ($ok) {
            Log::audit('MAIL', 'sent', ['template' => $template, 'to' => $clean]);
            Monitor::send('mail_sent', 'INFO', [
                'template'      => $template,
                'recipient_pii' => Monitor::hashPii($clean),
                'smtp_response' => $smtpResp,
            ]);
        } else {
            Log::audit('ERROR', 'mail: SMTP failed', ['template' => $template, 'err' => $mailer->lastError]);
            Monitor::send('mail_failed', 'ERROR', [
                'template'      => $template,
                'recipient_pii' => Monitor::hashPii($clean),
                'error'         => $mailer->lastError,
            ]);
        }
        return $ok;
    }

    /**
     * Ersetzt Platzhalter im HTML-Template.
     * Verfügbare Platzhalter:
     *   {{LIEBER}}    Sehr geehrter Herr / Sehr geehrte Frau / Sehr geehrte Damen und Herren
     *   {{NACHNAME}}  Nachname
     *   {{VORNAME}}   Vorname
     *   {{INTERVALL}} monatlichen / jährlichen / einmaligen
     *   {{BETRAG}}    50,00
     *   {{MAIL}}      E-Mail
     *   {{TX_ID}}     transaction_id
     *   {{ANLASS}}    Verwendungszweck/Nachricht
     */
    private static function renderTemplate(string $html, array $u, array $f): string
    {
        $sal = (string)($u['salutation'] ?? '');
        if ($sal === 'Herr') {
            $lieber = 'Sehr geehrter Herr';
            $name = (string)($u['lastname'] ?? '');
        } elseif ($sal === 'Frau') {
            $lieber = 'Sehr geehrte Frau';
            $name = (string)($u['lastname'] ?? '');
        } else {
            $lieber = 'Sehr geehrte Damen und Herren';
            $name = '';
        }

        $intervalMap = [
            'monthly'   => 'monatlichen',
            'yearly'    => 'jährlichen',
            'annual'    => 'jährlichen',
            'quarterly' => 'vierteljährlichen',
            'once'      => 'einmaligen',
            'one_time'  => 'einmaligen',
            'einmalig'  => 'einmaligen',
            'monatlich' => 'monatlichen',
            'jährlich'  => 'jährlichen',
            '1'   => 'monatlichen',
            '12'    => 'jährlichen',
            '6'     => 'halbjährlichen',
            '3' => 'vierteljährlichen',
             ];
        $rhythm = strtolower((string)($f['rhythm'] ?? ''));
        $intervall = $intervalMap[$rhythm] ?? '';

        $betrag = number_format((float)($f['amount'] ?? 0), 2, ',', '.');

        $r = [
            '{{LIEBER}}'    => htmlspecialchars($lieber, ENT_QUOTES, 'UTF-8'),
            '{{NACHNAME}}'  => htmlspecialchars($name, ENT_QUOTES, 'UTF-8'),
            '{{VORNAME}}'   => htmlspecialchars((string)($u['firstname'] ?? ''), ENT_QUOTES, 'UTF-8'),
            '{{INTERVALL}}' => htmlspecialchars($intervall, ENT_QUOTES, 'UTF-8'),
            '{{BETRAG}}'    => $betrag,
            '{{MAIL}}'      => htmlspecialchars(Db::cleanEmail((string)($u['email'] ?? '')), ENT_QUOTES, 'UTF-8'),
            '{{TX_ID}}'     => htmlspecialchars((string)($f['transaction_id'] ?? ''), ENT_QUOTES, 'UTF-8'),
            '{{ANLASS}}'    => htmlspecialchars(trim((string)($f['anmerkungen'] ?? '') . ' ' . (string)($f['nachricht'] ?? '')), ENT_QUOTES, 'UTF-8'),
        ];
        return str_replace(array_keys($r), array_values($r), $html);
    }
}
