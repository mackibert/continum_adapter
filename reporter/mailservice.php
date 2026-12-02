<?php
declare(strict_types=1);

if (!defined('DHS_API_REQUEST')) define('DHS_API_REQUEST', true);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
require_once __DIR__ . '/lib/secrets.php';
try {
    dhsLoadSecrets();
} catch (RuntimeException $e) {
    error_log('Mailservice private configuration unavailable: ' . $e->getMessage());
    http_response_code(503);
    echo '{"ok":false,"error":"Mailservice-Konfiguration nicht verfügbar."}';
    exit;
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/lib/mailservice.php';
require_once __DIR__ . '/lib/mailer_delivery.php';

function mailserviceRespond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['POST', 'GET'], true)) {
    header('Allow: GET, POST');
    mailserviceRespond(405, ['ok' => false, 'error' => 'Nur GET und POST sind erlaubt.']);
}

$configuredToken = env('MAILSERVICE_TOKEN');
if (strlen($configuredToken) < 64) {
    error_log('Mailservice nicht verfügbar: MAILSERVICE_TOKEN fehlt oder ist zu kurz.');
    mailserviceRespond(503, ['ok' => false, 'error' => 'Mailservice ist nicht konfiguriert.']);
}
$authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (!mailserviceTokenMatches($configuredToken, $authorization)) {
    header('WWW-Authenticate: Bearer');
    mailserviceRespond(401, ['ok' => false, 'error' => 'Anmeldung erforderlich.']);
}

if ($method === 'GET') {
    $id = $_GET['mail_id'] ?? '';
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,18}$/D', $id)) {
        mailserviceRespond(400, ['ok' => false, 'error' => 'Gültige mail_id erforderlich.']);
    }
    try {
        $db = getDb();
        $stmt = $db->prepare('SELECT address, smtp_response FROM mailer WHERE id = ?');
        $stmt->execute([$id]);
        $mail = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$mail || !mailerIsServiceMail($mail)) {
            mailserviceRespond(404, ['ok' => false, 'error' => 'Mail nicht gefunden.']);
        }
        mailserviceRespond(200, ['ok' => true, 'mail_id' => $id] + mailerDelivery($db, $mail));
    } catch (PDOException $error) {
        error_log('Mailservice Statusabfrage fehlgeschlagen: DB-Code=' . $error->getCode());
        mailserviceRespond(503, ['ok' => false, 'error' => 'Versandverlauf vorübergehend nicht verfügbar.']);
    }
}

$contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
if ($contentType !== 'application/json') {
    mailserviceRespond(415, ['ok' => false, 'error' => 'Content-Type application/json erforderlich.']);
}
$contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
if ($contentLength !== false && $contentLength !== null && $contentLength > 65536) {
    mailserviceRespond(413, ['ok' => false, 'error' => 'Anfrage ist zu groß.']);
}
$input = fopen('php://input', 'rb');
$raw = $input === false ? false : stream_get_contents($input, 65537);
if (is_resource($input)) fclose($input);
if ($raw === false || strlen($raw) > 65536) {
    mailserviceRespond(413, ['ok' => false, 'error' => 'Anfrage ist ungültig oder zu groß.']);
}

try {
    if ($raw === '' || $raw[0] !== '{') throw new InvalidArgumentException('JSON-Objekt erwartet.');
    $request = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($request)) throw new InvalidArgumentException('JSON-Objekt erwartet.');
    $message = mailserviceBuildMessage(getDb(), $request);
    $mailer = new SmtpMailer();
    $mailId = null;
    $sent = $mailer->sendAndLog(
        getDb(),
        $message['recipient'],
        $message['subject'],
        $message['html'],
        'mailservice | API',
        logId: $mailId
    );
    $tracking = ['mail_id' => $mailId];
    if ($mailId === null) {
        $tracking['warning'] = 'Versandprotokoll fehlt. Nicht allein deshalb erneut senden.';
    }
    if (!$sent) {
        error_log('Mailservice SMTP-Versand fehlgeschlagen; order=' . $message['order_number']);
        $smtp = mailerSmtpTrace($mailer->getSmtpLogText())[0];
        mailserviceRespond(502, ['ok' => false, 'status' => $smtp['status'], 'error' => $smtp['label']] + $tracking);
    }
    mailserviceRespond(200, [
        'ok' => true,
        'status' => 'accepted',
        'order_number' => $message['order_number'],
        'recipient' => $message['recipient'],
    ] + $tracking);
} catch (InvalidArgumentException $e) {
    mailserviceRespond(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (OutOfBoundsException $e) {
    mailserviceRespond(404, ['ok' => false, 'error' => $e->getMessage()]);
} catch (JsonException) {
    mailserviceRespond(400, ['ok' => false, 'error' => 'Ungültiges JSON.']);
} catch (Throwable $e) {
    error_log('Mailservice interner Fehler: ' . get_class($e) . ' order-request=' . (isset($request['order_id']) ? 'order-id' : 'custom-data'));
    mailserviceRespond(503, ['ok' => false, 'error' => 'Mailservice vorübergehend nicht verfügbar.']);
}
