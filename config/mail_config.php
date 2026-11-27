<?php
/**
 * mail_config.php — Zentraler Loader fuer die Mail-/SMTP-Konfiguration.
 *
 * Laedt config/mail.env EINMALIG in die Prozessumgebung (getenv/putenv)
 * und stellt die von den Mail-Skripten erwarteten globalen Variablen bereit:
 *
 *   $mailhost, $mailuser, $mailpassword, $mailsendfrom              (DHS)
 *   $mailhost_DSHF, $mailuser_DSHF, $mailpassword_DSHF, $mailsendfrom_DSHF
 *   $mail_user, $mail_password                                      (IONOS/Legacy)
 *
 * Verwendung (im globalen Skript-Scope, damit die Variablen global sind):
 *
 *   require_once '/data/app/vhosts/adapter/config/mail_config.php';
 *
 * Einzelwert-Zugriff:
 *
 *   $host = mailCfg('SMTP_DHS_HOST');
 */

if (!function_exists('mailCfg')) {

    /**
     * Parst eine .env-Datei und schreibt Werte via putenv() in die Umgebung.
     * Bereits gesetzte Umgebungsvariablen werden NICHT ueberschrieben
     * (erlaubt Override durch Apache SetEnv / Shell-Env).
     */
    function mailEnvLoad(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            error_log("[mail_config] mail.env nicht gefunden/lesbar: {$path}");
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }

            $key = trim(substr($line, 0, $eq));
            $val = trim(substr($line, $eq + 1));

            // Umschliessende Anfuehrungszeichen entfernen (defensiv)
            $len = strlen($val);
            if ($len >= 2
                && ($val[0] === '"' || $val[0] === "'")
                && $val[$len - 1] === $val[0]) {
                $val = substr($val, 1, -1);
            }

            if ($key !== '' && getenv($key) === false) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
            }
        }
    }

    /**
     * Gibt eine einzelne Mail-Konfigurationsvariable zurueck.
     * Prioritaet: Umgebung (getenv) → Default.
     */
    function mailCfg(string $key, string $default = ''): string
    {
        $v = getenv($key);
        return ($v === false || $v === '') ? $default : $v;
    }
}

// Zentrale .env einlesen
mailEnvLoad('/data/app/vhosts/adapter/config/mail.env');

// ---- Globale Variablen fuer die bestehenden Mail-Skripte bereitstellen ----

// DHS (Deutsche Herzstiftung)
$mailhost     = mailCfg('SMTP_DHS_HOST', 'smtp.herzstiftung.de');
$mailuser     = mailCfg('SMTP_DHS_USER', 'herz-adapter');
$mailpassword = mailCfg('SMTP_DHS_PASSWORD');
$mailsendfrom = mailCfg('SMTP_DHS_FROM', 'info@herzstiftung.de');

// DSHF (Deutsche Stiftung fuer Herzforschung)
$mailhost_DSHF     = mailCfg('SMTP_DSHF_HOST', 'smtp.herzstiftung.de');
$mailuser_DSHF     = mailCfg('SMTP_DSHF_USER', 'herz-adapter');
$mailpassword_DSHF = mailCfg('SMTP_DSHF_PASSWORD');
$mailsendfrom_DSHF = mailCfg('SMTP_DSHF_FROM', 'info@dshf.de');

// IONOS (Legacy/Alternative)
$mail_user     = mailCfg('SMTP_IONOS_USER', 'info@dhs-frankfurt.de');
$mail_password = mailCfg('SMTP_IONOS_PASSWORD');
