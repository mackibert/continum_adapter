<?php
/**
 * config/registry.php — zentrale Definition aller Konfigurations-Schlüssel.
 *
 * Reine Metadaten-Datei (return array), kein Output, kein State. Wird von
 * konfiguration.php geladen, um die Bearbeitungs-Oberfläche zu rendern.
 *
 * Struktur:
 *   'groups'   => [ groupKey => ['label'=>…, 'icon'=>bootstrap-icon] ]  (Anzeigereihenfolge)
 *   'prefixes' => [ 'SMTP_' => 'smtp', … ]  Gruppen-Zuordnung per Schlüssel-Präfix
 *   'keys'     => [ KEY => [group?,label?,help?,secret?,source,type?,default?] ]
 *
 * Quellen (source):
 *   'env'     → zentrale .env (key=value)
 *   'monitor' → data/monitor_config.json (Werte/Typen/Defaults hier definiert,
 *               damit monitor.php NICHT eingebunden werden muss — dessen Top-Level
 *               würde sonst das Monitoring-Dashboard rendern).
 *
 * Secret-Erkennung: 'secret'=>true erzwingt Maskierung; fehlt das Flag, greift in
 * konfiguration.php ein Regex-Fallback (PASS|SECRET|KEY|HASH|TOKEN|AUTH|P12).
 * Unbekannte .env-Schlüssel (ohne Eintrag hier) erscheinen automatisch unter „sonstige".
 */

return [

    'groups' => [
        'db'           => ['label' => 'Datenbank',            'icon' => 'bi-database'],
        'smtp'         => ['label' => 'E-Mail / SMTP',        'icon' => 'bi-envelope'],
        'ai'           => ['label' => 'KI / Anthropic',       'icon' => 'bi-robot'],
        'frb'          => ['label' => 'FundraisingBox',       'icon' => 'bi-cash-coin'],
        'wallet'       => ['label' => 'Wallet',               'icon' => 'bi-wallet2'],
        'export'       => ['label' => 'Export',               'icon' => 'bi-download'],
        'admin'        => ['label' => 'Admin-Zugang',         'icon' => 'bi-shield-lock'],
        'monitor'      => ['label' => 'Monitoring',           'icon' => 'bi-activity'],
        'integrations' => ['label' => 'Integrationen / URLs', 'icon' => 'bi-link-45deg'],
        'system'       => ['label' => 'System / Sonstiges',   'icon' => 'bi-gear'],
        'sonstige'     => ['label' => 'Nicht kategorisiert',  'icon' => 'bi-three-dots'],
    ],

    // Reihenfolge = Priorität; erster passender Präfix gewinnt.
    'prefixes' => [
        'ANTHROPIC_'  => 'ai',
        'DB_'         => 'db',
        'SMTP_'       => 'smtp',
        'FRB_'        => 'frb',
        'WALLET_'     => 'wallet',
        'EXPORT_'     => 'export',
        'ADMIN_'      => 'admin',
        'MONITOR_'    => 'monitor',
        'HEALTH_'     => 'monitor',
        'OAUTH_'      => 'integrations',
        'BC_'         => 'integrations',
        'EPAPER_'     => 'integrations',
        'ORDER_SYNC_' => 'integrations',
        'GOOGLE_'     => 'integrations',
        'NL_'         => 'integrations',
        'Z2_'         => 'integrations',
        'SS_'         => 'integrations',
        'CRON_'       => 'system',
        'HTTP_'       => 'system',
        'SMOKE_'      => 'system',
        'TEST_'       => 'system',
        'NOTIFY_'     => 'system',
        'PASS_'       => 'wallet',
        'API_'        => 'system',
    ],

    'keys' => [

        // ── .env: Datenbank ──────────────────────────────────────────────
        'DB_ORIGIN'           => ['group'=>'db', 'source'=>'env', 'label'=>'Aktive DB-Quelle', 'help'=>'Schlüssel-Suffix der aktiven Verbindung (z. B. continum_stage, ionos).'],
        'DB_ORIGIN_REPORTING' => ['group'=>'db', 'source'=>'env', 'label'=>'DB-Quelle Reporting'],

        // ── .env: SMTP ───────────────────────────────────────────────────
        'SMTP_HOST'      => ['group'=>'smtp', 'source'=>'env', 'label'=>'SMTP Host'],
        'SMTP_PORT'      => ['group'=>'smtp', 'source'=>'env', 'label'=>'SMTP Port'],
        'SMTP_USER'      => ['group'=>'smtp', 'source'=>'env', 'label'=>'SMTP Benutzer'],
        'SMTP_PASS'      => ['group'=>'smtp', 'source'=>'env', 'label'=>'SMTP Passwort', 'secret'=>true],
        'SMTP_SECURE'    => ['group'=>'smtp', 'source'=>'env', 'label'=>'Verschlüsselung', 'help'=>'z. B. tls, ssl oder leer.'],
        'SMTP_FROM'      => ['group'=>'smtp', 'source'=>'env', 'label'=>'Absender-Adresse'],
        'SMTP_FROM_NAME' => ['group'=>'smtp', 'source'=>'env', 'label'=>'Absender-Name'],

        // ── .env: KI ─────────────────────────────────────────────────────
        'ANTHROPIC_API_KEY' => ['group'=>'ai', 'source'=>'env', 'label'=>'Anthropic API-Key', 'secret'=>true],

        // ── .env: System ─────────────────────────────────────────────────
        'LOGS_DIR' => ['group'=>'system', 'source'=>'env', 'label'=>'Log-Verzeichnis', 'help'=>'Verzeichnis für die Seite „Log-Verzeichnis" (Default /data/app/vhosts/adapter/_/logs).'],
        'DRUPAL_VERSION_URL' => ['group'=>'integrations', 'source'=>'env', 'label'=>'Drupal Versions-Endpunkt', 'help'=>'URL des version.php auf dem Drupal-Server (liefert JSON {branch, commit}). Für das Status-Panel der Start-Seite.'],
        'RF_API_TOKEN' => ['group'=>'integrations', 'source'=>'env', 'label'=>'RESTful-Services-Token', 'secret'=>true, 'help'=>'Gemeinsamer Bearer-Token für POST /rf_events, /rf_landkreise, /rf_aktionspartner und /rf_status. Muss auch bei den Push-Skripten konfiguriert sein.'],
        'RF_API_BASE_URL' => ['group'=>'integrations', 'source'=>'env', 'label'=>'RESTful-Services-Basis-URL', 'help'=>'HTTPS-Basisadresse des PHP-Admin-Backends inklusive Deployment-Prefix, z. B. https://adapter.herzstiftung.de/reporter_stage. Push-Ziele standardmäßig /rf_events, /rf_landkreise, /rf_aktionspartner und /rf_status.'],
        'RF_AKTIONSPARTNER_URL' => ['group'=>'integrations', 'source'=>'env', 'label'=>'Aktionspartner-Push-URL', 'help'=>'Optionaler HostEurope-Override; Standard ist RF_API_BASE_URL/rf_aktionspartner.'],
        'RF_BA_BESTELLUNGEN_URL' => ['group'=>'integrations', 'source'=>'env', 'label'=>'BA-Bestellungen-Push-URL', 'help'=>'Optionaler HostEurope-Override; Standard ist RF_API_BASE_URL/rf_ba_bestellungen. Gemeinsamer Snapshot fuer baorder und bamaterial, mit RF_API_TOKEN.'],
        'RF_LANDKREISE_URL' => ['group'=>'integrations', 'source'=>'env', 'label'=>'Landkreis-Push-URL', 'help'=>'Optionaler HostEurope-Override; Standard ist RF_API_BASE_URL/rf_landkreise.'],
        'RF_LKSK_URL' => ['group'=>'integrations', 'source'=>'env', 'label'=>'LKSK-Push-URL', 'help'=>'Optionaler HostEurope-Override; Standard ist RF_API_BASE_URL/rf_lksk. Verwendet den gemeinsamen RF_API_TOKEN.'],
        'RF_EVENT_TITLE_NOTIFY_EMAIL' => ['group'=>'integrations', 'source'=>'env', 'label'=>'Empfänger für Veranstaltungskorrekturen', 'default'=>'schramm@objectix.de', 'help'=>'HTML-Sammelmail bei temporären Titeln und Endzeitkorrekturen (24:00 auf 23:59), inklusive REST-Importstatus als Textanhang. Standard: schramm@objectix.de.'],

        // ── .env: Admin-Zugang ───────────────────────────────────────────
        'ADMIN_USER'      => ['group'=>'admin', 'source'=>'env', 'label'=>'Admin-Benutzer'],
        'ADMIN_EMAIL'     => ['group'=>'admin', 'source'=>'env', 'label'=>'Admin-E-Mail'],
        'ADMIN_PASS_HASH' => ['group'=>'admin', 'source'=>'env', 'label'=>'Admin-Passwort-Hash', 'secret'=>true, 'help'=>'password_hash()-Wert. Falscher Wert sperrt den Login aus.'],

        // ── data/monitor_config.json (Werte + Typen + Defaults) ──────────
        // Schwellen
        'cron_warn_s'    => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>900,  'label'=>'Cron Warnung (s)'],
        'cron_crit_s'    => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>3600, 'label'=>'Cron kritisch (s)'],
        'errrate_warn'   => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'float',  'default'=>1.0,  'label'=>'Fehlerrate Warnung (%)'],
        'errrate_crit'   => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'float',  'default'=>5.0,  'label'=>'Fehlerrate kritisch (%)'],
        'ssl_warn_d'     => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>30,   'label'=>'SSL Warnung (Tage)'],
        'ssl_crit_d'     => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>14,   'label'=>'SSL kritisch (Tage)'],
        'disk_warn'      => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>85,   'label'=>'Disk Warnung (%)'],
        'disk_crit'      => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>95,   'label'=>'Disk kritisch (%)'],
        'mem_warn'       => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>85,   'label'=>'RAM Warnung (%)'],
        'mem_crit'       => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>95,   'label'=>'RAM kritisch (%)'],
        'smoke_stale_h'  => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>26,   'label'=>'Smoke-Test veraltet (h)'],
        'logerr_warn'    => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>10,   'label'=>'Log-Fehler Warnung'],
        'logerr_crit'    => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>100,  'label'=>'Log-Fehler kritisch'],
        'login_warn'     => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>20,   'label'=>'Fehl-Logins Warnung'],
        'login_crit'     => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>100,  'label'=>'Fehl-Logins kritisch'],
        'frb_warn_h'     => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>48,   'label'=>'FRB veraltet (h)'],
        'wallet_warn_h'  => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>0,    'label'=>'Wallet veraltet (h)', 'help'=>'0 = keine Warnung.'],
        'nl_stale_d'     => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>0,    'label'=>'Newsletter veraltet (Tage)', 'help'=>'0 = keine Warnung.'],
        'stream_interval'=> ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>10,   'label'=>'SSE-Intervall (s)'],
        // Alarm
        'alert_enabled'      => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'bool',   'default'=>false, 'label'=>'Alarm aktiv'],
        'alert_email'        => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'string', 'default'=>'',    'label'=>'Alarm-E-Mail'],
        'alert_webhook'      => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'string', 'default'=>'',    'label'=>'Alarm-Webhook'],
        'alert_cooldown_min' => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'int',    'default'=>30,    'label'=>'Alarm-Cooldown (min)'],
        'alert_on_recovery'  => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'bool',   'default'=>true,  'label'=>'Alarm bei Erholung'],
        'alert_level'        => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'string', 'default'=>'warn','label'=>'Alarm ab Stufe', 'help'=>'warn oder crit.'],
        'alert_token'        => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'string', 'default'=>'',    'label'=>'Cron-Token', 'secret'=>true, 'help'=>'Token für ?action=check ohne Login.'],
        'report_email'       => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'string', 'default'=>'schramm@objectix.de', 'label'=>'Report-E-Mail'],
        'health_url'         => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'string', 'default'=>'',    'label'=>'Health-URL', 'help'=>'Leer = /health.php auf gleicher Domain.'],
        'health_token'       => ['group'=>'monitor', 'source'=>'monitor', 'type'=>'string', 'default'=>'',    'label'=>'Health-Token', 'secret'=>true],
    ],
];
