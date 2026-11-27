<?php
declare(strict_types=1);

/**
 * send.php — HTTP-JSON-Endpoint des konsolidierten Mailers.
 *
 * POST  Header: X-Api-Key: <API_KEY>
 * Body (JSON):
 * {
 *   "to":           "empfaenger@example.com",
 *   "subject":      "Betreff",
 *   "template":     "spende",              // ODER "html": "<p>...</p>"
 *   "placeholders": { "NACHNAME": "..." },
 *   "bcc":          "kopie@example.com",   // optional
 *   "profile":      "DHS",                 // optional (DHS|DSHF|IONOS), sonst Auto
 *   "source":       "website:spende",      // optional, WOHER die Mail kommt
 *   "exempt":       false,                 // optional: Doubletten erlauben
 *   "dry_run":      false                  // optional: nur protokollieren
 * }
 *
 * Antworten: 200 {ok,status,id,...} | 4xx {ok:false,error} | 429 Rate-Limit
 */

require_once __DIR__ . '/mailer_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (mailer_cors()) {
    exit; // OPTIONS-Preflight
}

function json_out(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_out(405, ['ok' => false, 'error' => 'Method Not Allowed']);
}

// ── API-Key ─────────────────────────────────────────────────────────────────────
$apiKey   = $_SERVER['HTTP_X_API_KEY'] ?? '';
$expected = (string) env('API_KEY', '');
if ($expected === '' || !hash_equals($expected, $apiKey)) {
    json_out(401, ['ok' => false, 'error' => 'Unauthorized']);
}

// ── Body ─────────────────────────────────────────────────────────────────────────
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) {
    json_out(400, ['ok' => false, 'error' => 'Ungueltiger oder fehlender JSON-Body']);
}

$to = trim((string) ($input['to'] ?? ''));
if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
    json_out(400, ['ok' => false, 'error' => 'Ungueltige E-Mail-Adresse']);
}

// ── Rate-Limit: max. 10 erfolgreiche Mails / Empfänger / Minute ──────────────────
try {
    $db   = mailer_db();
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM mailer WHERE address = ? AND status = 'sent'
         AND `timestamp` > (NOW() - INTERVAL 1 MINUTE)"
    );
    $stmt->bind_param('s', $to);
    $stmt->execute();
    $stmt->bind_result($cnt);
    $stmt->fetch();
    $stmt->close();
    if ((int) $cnt >= 10) {
        json_out(429, ['ok' => false, 'error' => 'Rate-Limit ueberschritten fuer diesen Empfaenger']);
    }
} catch (\Throwable $e) {
    error_log('[core/send] Rate-Limit-Check fehlgeschlagen: ' . $e->getMessage());
    // im Zweifel weitersenden
}

// ── Versand über die Fassade ─────────────────────────────────────────────────────
$result = DhsMailer::send([
    'to'            => $to,
    'subject'       => (string) ($input['subject'] ?? ''),
    'template'      => (string) ($input['template'] ?? ''),
    'html'          => (string) ($input['html'] ?? ''),
    'text'          => (string) ($input['text'] ?? ''),
    'placeholders'  => (array)  ($input['placeholders'] ?? []),
    'bcc'           => $input['bcc'] ?? '',
    'profile'       => (string) ($input['profile'] ?? ''),
    'source'        => (string) ($input['source'] ?? 'api:send'),
    'exempt'        => (bool)   ($input['exempt'] ?? false),
    'dry_run'       => (bool)   ($input['dry_run'] ?? false),
    'triggered_by'  => 'api:' . ($_SERVER['REMOTE_ADDR'] ?? '?'),
]);

json_out($result['ok'] ? 200 : ($result['status'] === MailLogger::STATUS_SKIPPED ? 409 : 500), $result);
