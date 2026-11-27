<?php
/**
 * PHP-Adapter Konfiguration
 *
 * Ersetze hier alle Werte für deine Stage-Umgebung.
 * Auf Produktion NIEMALS Zugangsdaten in die Versionskontrolle einchecken –
 * besser: config.local.php anlegen und in .gitignore aufnehmen.
 *
 * config.local.php muss nur die Schlüssel enthalten, die vom Standard abweichen
 * (z. B. andere DB-Credentials auf Prod). Alle anderen Werte kommen aus dieser
 * Datei und müssen in config.local.php NICHT wiederholt werden.
 */

$defaults = [

    // ─── Datenbank ───────────────────────────────────────────────────────────
    // MySQL/MariaDB für Warenkorb und Shopping-Sessions.
    // Schema einmalig einspielen: mysql -u root -p < schema.sql
    'db' => [
        'dsn'      => 'mysql:host=app01-live;dbname=DHSADAPTER_STAGE;charset=utf8mb4',
        'user'     => 'DHSADAPTER_STAGE_dbu_2',
        'password' => 'Chah8Fei:nooKah%',
        'options'  => [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ],
    ],

    // ─── Authentifizierung ───────────────────────────────────────────────────
    'auth' => [
        // Basic-Auth für GET /basket/{sid}/complete
        // (entspricht dem hardcodierten "goldland:123456" im Drupal-Code)
        'basic_user'     => 'goldland',
        'basic_password' => '123456',

        // JWT-Secret zum Verifizieren von Bearer-Tokens.
        // Leer lassen → Token wird nur dekodiert, NICHT verifiziert (für Stage ok).
        // Auf Produktion unbedingt den echten Secret eintragen.
        'jwt_secret' => '',
    ],

    // ─── Debug / Logging ─────────────────────────────────────────────────────
    // debug = true  → ausführliche Ausgaben in Logdatei + X-Debug-* Response-Header
    // debug = false → nur Fehler werden geloggt (Produktionsverhalten)
    'debug'        => true,
    'log_file'     => __DIR__ . '/logs/api.log',
    'log_max_size' => 10 * 1024 * 1024,   // 10 MB, dann automatisch rotieren

    // ─── CORS ────────────────────────────────────────────────────────────────
    // Auf Produktion auf die konkrete Drupal-Domain einschränken, z. B.:
    // 'cors_origin' => 'https://www.herzstiftung.de',
    'cors_origin' => '*',

    // ─── Spring-Boot-Proxy ───────────────────────────────────────────────────
    // URL des alten Spring-Boot-Backends (ohne abschließenden Slash).
    // Alle /users/* Anfragen werden transparent dorthin weitergeleitet,
    // damit Login, Registrierung und Passwort-Reset weiterhin funktionieren.
    'springboot_url' => 'http://app01-live:8082',

    // ─── Datenpfade ──────────────────────────────────────────────────────────
    // JSON-Dateien für Artikel und Veranstaltungen.
    // Können manuell gepflegt oder per Sync-Skript aus Drupal befüllt werden.
    'data_dir' => __DIR__ . '/data',

    // ─── E-Mail / PHPMailer ───────────────────────────────────────────────────
    'mail' => [
        // SMTP-Zugangsdaten (identisch mit dem bisherigen mailer_stage.php)
        'smtp_host'     => 'wp1015006.mailout.server-he.de',
        'smtp_port'     => 587,
        'smtp_user'     => 'wp1015006-infodhs',
        'smtp_password' => '2BQ%LJBmk#p=g!HuQ4Vp',
        'from_address'  => 'info@herzstiftung.de',
        'from_name'     => 'Deutsche Herzstiftung e.V.',

        // Empfänger (identisch mit bisherigem Mailversand)
        'recipients_intern'    => ['baorder@objectix.de'],
        'recipients_versand'   => ['versand@herzstiftung.de', 'gast-waldmann@herzstiftung.de'],

        // Templates – vom bestehenden Adapter kopieren:
        //   cp /data/app/vhosts/adapter/mailservice/templates/mail_template_intern.html \
        //      /data/app/vhosts/adapter/php-adapter/data/mail_template_intern.html
        //   cp /data/app/vhosts/adapter/mailservice/templates/mail_template_lieferschein.html \
        //      /data/app/vhosts/adapter/php-adapter/data/mail_template_lieferschein.html
        'template_intern'      => __DIR__ . '/data/mail_template_intern.html',
        'template_lieferschein'=> __DIR__ . '/data/mail_template_lieferschein.html',

        // PHPMailer-Pfad – nutzt die bereits installierte Instanz auf dem Server
        'phpmailer_path'       => '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src',
    ],
];

// Lokale Überschreibungen mergen – config.local.php enthält nur abweichende Werte.
// array_replace_recursive überschreibt nur die angegebenen Schlüssel; alle anderen
// Werte (mail, springboot_url, …) bleiben aus $defaults erhalten.
if (file_exists(__DIR__ . '/config.local.php')) {
    $local = require __DIR__ . '/config.local.php';
    return array_replace_recursive($defaults, $local);
}

return $defaults;
