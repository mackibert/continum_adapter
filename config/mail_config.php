<?php
/**
 * mail_config.php — Zentraler Loader fuer die Mail-/SMTP-Konfiguration.
 *
 * Laedt die Root-.env EINMALIG in die Prozessumgebung (getenv/putenv)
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

require_once __DIR__ . '/bootstrap.php';

if (!function_exists('mailCfg')) {
    function mailCfg(string $key, string $default = ''): string
    {
        $value = dhsEnvValue($key, $default);
        return $value === '' ? $default : (string) $value;
    }
}

dhsLoadRootEnv();

// ---- Globale Variablen fuer die bestehenden Mail-Skripte bereitstellen ----

// DHS (Deutsche Herzstiftung)
$mailhost     = mailCfg('SMTP_DHS_HOST');
$mailuser     = mailCfg('SMTP_DHS_USER');
$mailpassword = mailCfg('SMTP_DHS_PASSWORD');
$mailsendfrom = mailCfg('SMTP_DHS_FROM');

// DSHF (Deutsche Stiftung fuer Herzforschung)
$mailhost_DSHF     = mailCfg('SMTP_DSHF_HOST');
$mailuser_DSHF     = mailCfg('SMTP_DSHF_USER');
$mailpassword_DSHF = mailCfg('SMTP_DSHF_PASSWORD');
$mailsendfrom_DSHF = mailCfg('SMTP_DSHF_FROM');

// IONOS (Legacy/Alternative)
$mail_user     = mailCfg('SMTP_IONOS_USER');
$mail_password = mailCfg('SMTP_IONOS_PASSWORD');
