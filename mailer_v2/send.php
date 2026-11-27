<?php
declare(strict_types=1);

/**
 * Mailservice – Versand-Endpunkt
 *
 * POST /send.php
 * Header: X-API-Key: <API_KEY>
 *
 * Body (JSON):
 * {
 *   "template":     "dhs",
 *   "to":           "empfaenger@example.com",
 *   "subject":      "Betreff",
 *   "placeholders": { "TEXT": "...", "LINK": "https://...", "LINKTEXT": "..." }
 * }
 *
 * Antworten:
 *   200  { "success": true, "id": 42 }
 *   400  { "error": "..." }
 *   401  { "error": "Unauthorized" }
 *   405  { "error": "Method Not Allowed" }
 *   409  { "error": "Duplikat ...", "existing_id": 7, "sent_at": "..." }
 *   429  { "error": "Rate limit exceeded" }
 *   500  { "error": "..." }
 */

require __DIR__ . '/lib/Env.php';
require __DIR__ . '/lib/SmtpMailer.php';

header('Content-Type: application/json; charset=utf-8');

// Zentrale .env als Basis, lokale .env als Override (lokal gewinnt)
loadEnv('/data/app/vhosts/adapter/.env');
loadEnv(__DIR__ . '/.env');

// ---------------------------------------------------------------------------
// Hilfsfunktionen
// ---------------------------------------------------------------------------

function jsonError(int $code, string $message, array $extra = []): never
{
    http_response_code($code);
    echo json_encode(array_merge(['error' => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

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

function buildMailer(): SmtpMailer
{
    return new SmtpMailer(
        $_ENV['SMTP_HOST'],
        (int)$_ENV['SMTP_PORT'],
        $_ENV['SMTP_USER'],
        $_ENV['SMTP_PASS'],
        strtolower($_ENV['SMTP_SECURE'] ?? 'tls')
    );
}

function sendAdminAlert(string $subject, string $message): void
{
    $adminEmail = $_ENV['ADMIN_EMAIL'] ?? '';
    if ($adminEmail === '') {
        return;
    }
    $mailer = buildMailer();
    $mailer->send(
        $_ENV['SMTP_FROM'],
        'Mailservice Alert',
        $adminEmail,
        '[Mailservice ALERT] ' . $subject,
        nl2br(htmlspecialchars($message)),
        $message
    );
}

// ---------------------------------------------------------------------------
// 1. Nur POST erlauben
// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError(405, 'Method Not Allowed');
}

// ---------------------------------------------------------------------------
// 2. API-Key prüfen
// ---------------------------------------------------------------------------

$apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
if ($apiKey === '' || !hash_equals($_ENV['API_KEY'] ?? '', $apiKey)) {
    jsonError(401, 'Unauthorized');
}

// ---------------------------------------------------------------------------
// 3. JSON-Body parsen
// ---------------------------------------------------------------------------

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    jsonError(400, 'Ungültiger oder fehlender JSON-Body');
}

$template     = trim((string)($input['template']     ?? ''));
$to           = trim((string)($input['to']           ?? ''));
$subject      = trim((string)($input['subject']      ?? ''));
$placeholders = $input['placeholders'] ?? [];

if ($template === '' || $to === '' || $subject === '') {
    jsonError(400, 'Pflichtfelder fehlen: template, to, subject');
}
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    jsonError(400, 'Ungültige E-Mail-Adresse');
}
if (!is_array($placeholders)) {
    jsonError(400, 'placeholders muss ein JSON-Objekt sein');
}

// ---------------------------------------------------------------------------
// 4. Template laden und Platzhalter ersetzen
// ---------------------------------------------------------------------------

// basename() verhindert Path-Traversal
$templateFile = __DIR__ . '/template_' . basename($template) . '.html';
if (!file_exists($templateFile)) {
    jsonError(400, 'Template nicht gefunden: ' . $template);
}

$content = file_get_contents($templateFile);

foreach ($placeholders as $key => $value) {
    $key = strtoupper((string)$key);
    if (!preg_match('/^[A-Z0-9_]+$/', $key)) {
        continue; // Ungültige Schlüssel ignorieren
    }
    $content = str_replace('{{' . $key . '}}', (string)$value, $content);
}

// ---------------------------------------------------------------------------
// 5. Checksum für Duplikat-Erkennung
// ---------------------------------------------------------------------------

$checksum = hash('sha256', $to . ':' . $subject . ':' . $content);

// ---------------------------------------------------------------------------
// 6. Datenbankverbindung
// ---------------------------------------------------------------------------

try {
    $pdo = dbConnect();
} catch (\PDOException $e) {
    error_log('[mailservice] DB-Verbindungsfehler: ' . $e->getMessage());
    sendAdminAlert('DB-Verbindungsfehler', $e->getMessage());
    jsonError(500, 'Datenbankverbindung fehlgeschlagen');
}

// ---------------------------------------------------------------------------
// 7. Duplikat-Prüfung
// ---------------------------------------------------------------------------

$stmt = $pdo->prepare('SELECT id, timestamp FROM mails WHERE checksum = ? LIMIT 1');
$stmt->execute([$checksum]);
$existing = $stmt->fetch();

if ($existing) {
    jsonError(409, 'Duplikat: identische Mail wurde bereits versendet', [
        'existing_id' => $existing['id'],
        'sent_at'     => $existing['timestamp'],
    ]);
}

// ---------------------------------------------------------------------------
// 8. Rate-Limit: max. 10 Mails pro Empfänger pro Minute
// ---------------------------------------------------------------------------

$stmt = $pdo->prepare(
    'SELECT COUNT(*) FROM mails WHERE address = ? AND timestamp > DATE_SUB(NOW(), INTERVAL 1 MINUTE)'
);
$stmt->execute([$to]);
if ((int)$stmt->fetchColumn() >= 10) {
    jsonError(429, 'Rate-Limit überschritten für diesen Empfänger');
}

// ---------------------------------------------------------------------------
// 9. Mail versenden
// ---------------------------------------------------------------------------

$mailer = buildMailer();
$sent = $mailer->send(
    $_ENV['SMTP_FROM'],
    $_ENV['SMTP_FROM_NAME'] ?? '',
    $to,
    $subject,
    $content
);

if (!$sent) {
    error_log('[mailservice] SMTP-Fehler: ' . $mailer->lastError);
    sendAdminAlert(
        'SMTP-Fehler beim Mailversand',
        "Empfänger: $to\nBetreff: $subject\nFehler: {$mailer->lastError}"
    );
    jsonError(500, 'Mailversand fehlgeschlagen', ['details' => $mailer->lastError]);
}

// ---------------------------------------------------------------------------
// 10. Versand protokollieren
// ---------------------------------------------------------------------------

$stmt = $pdo->prepare(
    'INSERT INTO mails (address, subject, content, checksum) VALUES (?, ?, ?, ?)'
);
$stmt->execute([$to, $subject, $content, $checksum]);
$newId = (int)$pdo->lastInsertId();

echo json_encode(['success' => true, 'id' => $newId], JSON_UNESCAPED_UNICODE);
