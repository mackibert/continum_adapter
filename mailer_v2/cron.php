<?php
declare(strict_types=1);

/**
 * Mailservice – Status- & Statistik-Bericht (Cron-Endpunkt)
 *
 * Aufruf per CLI (empfohlen):
 *   php /pfad/zum/mailservice/cron.php
 *
 * Beispiel-Crontab (täglich 07:00 Uhr):
 *   0 7 * * * php /var/www/mailservice/cron.php >> /var/log/mailservice.log 2>&1
 *
 * Aufruf per HTTP (gesichert durch CRON_TOKEN):
 *   https://example.com/mailservice/cron.php?cron_token=<CRON_TOKEN>
 */

require __DIR__ . '/lib/Env.php';
require __DIR__ . '/lib/SmtpMailer.php';

// Zentrale .env als Basis, lokale .env als Override (lokal gewinnt)
loadEnv('/data/app/vhosts/adapter/.env');
loadEnv(__DIR__ . '/.env');

// ---------------------------------------------------------------------------
// Zugangskontrolle
// ---------------------------------------------------------------------------

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    $cronToken = $_GET['cron_token'] ?? '';
    $expected  = $_ENV['CRON_TOKEN'] ?? '';
    if ($expected === '' || !hash_equals($expected, $cronToken)) {
        http_response_code(403);
        echo "403 Forbidden\n";
        exit(1);
    }
}

// ---------------------------------------------------------------------------
// Datenbankverbindung
// ---------------------------------------------------------------------------

function dbConnect(): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $_ENV['DB_HOST'],
        $_ENV['DB_PORT'] ?? '3306',
        $_ENV['DB_NAME']
    );
    return new PDO($dsn, $_ENV['DB_USER'], $_ENV['DB_PASS'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

try {
    $pdo = dbConnect();
} catch (\PDOException $e) {
    $msg = '[mailservice/cron] DB-Verbindung fehlgeschlagen: ' . $e->getMessage();
    error_log($msg);
    echo $msg . "\n";
    exit(1);
}

// ---------------------------------------------------------------------------
// Statistiken abfragen
// ---------------------------------------------------------------------------

$total   = (int)$pdo->query('SELECT COUNT(*) FROM mails')->fetchColumn();
$last24h = (int)$pdo->query("SELECT COUNT(*) FROM mails WHERE timestamp > DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
$last7d  = (int)$pdo->query("SELECT COUNT(*) FROM mails WHERE timestamp > DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
$last30d = (int)$pdo->query("SELECT COUNT(*) FROM mails WHERE timestamp > DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetchColumn();

$lastMail = $pdo->query(
    'SELECT address, subject, timestamp FROM mails ORDER BY timestamp DESC LIMIT 1'
)->fetch();

$daily = $pdo->query(
    "SELECT DATE(timestamp) AS day, COUNT(*) AS cnt
     FROM mails
     WHERE timestamp > DATE_SUB(NOW(), INTERVAL 7 DAY)
     GROUP BY DATE(timestamp)
     ORDER BY day DESC"
)->fetchAll();

$topRecipients = $pdo->query(
    "SELECT address, COUNT(*) AS cnt
     FROM mails
     WHERE timestamp > DATE_SUB(NOW(), INTERVAL 30 DAY)
     GROUP BY address
     ORDER BY cnt DESC
     LIMIT 10"
)->fetchAll();

// ---------------------------------------------------------------------------
// HTML-Bericht
// ---------------------------------------------------------------------------

$now = date('d.m.Y H:i:s');

$html  = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">';
$html .= '<style>';
$html .= 'body{font-family:sans-serif;font-size:14px;color:#333;max-width:700px;margin:0 auto;padding:20px;}';
$html .= 'h2{color:#a82536;}';
$html .= 'h3{color:#555;border-bottom:1px solid #ddd;padding-bottom:4px;margin-top:24px;}';
$html .= 'table{border-collapse:collapse;min-width:300px;margin-bottom:12px;}';
$html .= 'th,td{border:1px solid #ccc;padding:6px 14px;text-align:left;}';
$html .= 'th{background:#f4f4f4;font-weight:bold;}';
$html .= '</style></head><body>';

$html .= '<h2>Mailservice – Statusbericht</h2>';
$html .= "<p>Erstellt am: <strong>$now</strong></p>";

$html .= '<h3>Versandstatistik</h3>';
$html .= '<table>';
$html .= '<tr><th>Zeitraum</th><th>Versendete Mails</th></tr>';
$html .= "<tr><td>Gesamt</td><td>$total</td></tr>";
$html .= "<tr><td>Letzte 24 Stunden</td><td>$last24h</td></tr>";
$html .= "<tr><td>Letzte 7 Tage</td><td>$last7d</td></tr>";
$html .= "<tr><td>Letzte 30 Tage</td><td>$last30d</td></tr>";
$html .= '</table>';

if ($lastMail) {
    $html .= '<h3>Zuletzt versendete Mail</h3>';
    $html .= '<table>';
    $html .= '<tr><td><strong>Empfänger</strong></td><td>' . htmlspecialchars($lastMail['address']) . '</td></tr>';
    $html .= '<tr><td><strong>Betreff</strong></td><td>'   . htmlspecialchars($lastMail['subject']) . '</td></tr>';
    $html .= '<tr><td><strong>Zeitstempel</strong></td><td>' . $lastMail['timestamp'] . '</td></tr>';
    $html .= '</table>';
}

if ($daily) {
    $html .= '<h3>Tagesübersicht (letzte 7 Tage)</h3>';
    $html .= '<table><tr><th>Datum</th><th>Anzahl</th></tr>';
    foreach ($daily as $d) {
        $html .= '<tr><td>' . $d['day'] . '</td><td>' . $d['cnt'] . '</td></tr>';
    }
    $html .= '</table>';
}

if ($topRecipients) {
    $html .= '<h3>Top-Empfänger (letzte 30 Tage)</h3>';
    $html .= '<table><tr><th>Adresse</th><th>Anzahl</th></tr>';
    foreach ($topRecipients as $r) {
        $html .= '<tr><td>' . htmlspecialchars($r['address']) . '</td><td>' . $r['cnt'] . '</td></tr>';
    }
    $html .= '</table>';
}

$html .= '</body></html>';

// ---------------------------------------------------------------------------
// Plain-Text-Bericht
// ---------------------------------------------------------------------------

$text  = "Mailservice – Statusbericht\n";
$text .= "Erstellt am: $now\n";
$text .= str_repeat('-', 40) . "\n\n";
$text .= "VERSANDSTATISTIK\n";
$text .= sprintf("  %-20s %d\n", 'Gesamt:',            $total);
$text .= sprintf("  %-20s %d\n", 'Letzte 24 Stunden:', $last24h);
$text .= sprintf("  %-20s %d\n", 'Letzte 7 Tage:',     $last7d);
$text .= sprintf("  %-20s %d\n", 'Letzte 30 Tage:',    $last30d);

if ($lastMail) {
    $text .= "\nZULETZT VERSENDET\n";
    $text .= "  Empfänger: {$lastMail['address']}\n";
    $text .= "  Betreff:   {$lastMail['subject']}\n";
    $text .= "  Zeit:      {$lastMail['timestamp']}\n";
}

if ($daily) {
    $text .= "\nTAGESÜBERSICHT (7 TAGE)\n";
    foreach ($daily as $d) {
        $text .= sprintf("  %-14s %d\n", $d['day'], $d['cnt']);
    }
}

// ---------------------------------------------------------------------------
// Bericht versenden
// ---------------------------------------------------------------------------

$adminEmail = $_ENV['ADMIN_EMAIL'] ?? '';
if ($adminEmail === '') {
    echo "Fehler: ADMIN_EMAIL ist nicht konfiguriert.\n";
    exit(1);
}

$mailer = new SmtpMailer(
    $_ENV['SMTP_HOST'],
    (int)$_ENV['SMTP_PORT'],
    $_ENV['SMTP_USER'],
    $_ENV['SMTP_PASS'],
    strtolower($_ENV['SMTP_SECURE'] ?? 'tls')
);

$ok = $mailer->send(
    $_ENV['SMTP_FROM'],
    $_ENV['SMTP_FROM_NAME'] ?? 'Mailservice',
    $adminEmail,
    '[Mailservice] Statusbericht ' . date('d.m.Y'),
    $html,
    $text
);

$line = date('Y-m-d H:i:s') . ' – ';
if ($ok) {
    $line .= "Statusbericht an $adminEmail versendet.\n";
    echo $line;
} else {
    $line .= 'Fehler beim Versand: ' . $mailer->lastError . "\n";
    error_log('[mailservice/cron] ' . $line);
    echo $line;
    exit(1);
}
