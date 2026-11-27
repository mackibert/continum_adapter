<?php
declare(strict_types=1);

/**
 * Nur SMTP-Belege auswerten. Ein 250 nach DATA ist keine Postfach-Zustellung.
 * Unterstützt vollständige Dialoge und historische "adresse: 250 ..."-Einträge.
 */
function mailerSmtpTrace(?string $response): array
{
    $raw = trim((string)$response);
    $blocks = preg_split('/^=== ([^\r\n]+) ===\r?$/m', $raw, -1, PREG_SPLIT_DELIM_CAPTURE);
    $entries = [];
    if (count($blocks) > 1) {
        for ($i = 1; $i + 1 < count($blocks); $i += 2) {
            $entries[] = mailerSmtpTraceEntry(trim($blocks[$i + 1]), $blocks[$i]);
        }
    } elseif (preg_match_all('/^([^\s:]+@[^\s:]+): ([^\r\n]+)/m', $raw, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) $entries[] = mailerSmtpTraceEntry($match[2], $match[1]);
    } else {
        $entries[] = mailerSmtpTraceEntry($raw, null);
    }
    return $entries;
}

function mailerSmtpTraceEntry(string $raw, ?string $recipient): array
{
    $out = [
        'recipient' => $recipient, 'status' => 'unknown', 'code' => null,
        'label' => 'Kein Annahmenachweis', 'attempt_id' => null, 'message_id' => null,
        'queue_id' => null, 'server_message_id' => null, 'server' => null,
        'envelope_from' => null, 'started_at' => null, 'accepted_at' => null,
        'dsn' => null, 'stage' => null, 'warning' => null,
        'acceptance_response' => null, 'error' => null, 'raw' => $raw,
        'delivery' => 'unknown',
    ];
    foreach (['attempt_id', 'message_id', 'started_at', 'accepted_at', 'dsn', 'stage', 'warning'] as $key) {
        if (preg_match('/^' . $key . ':\s*([^\r\n]*)/m', $raw, $match)) $out[$key] = $match[1];
    }
    if (preg_match('/^connect:\s*(\S+).*?\bfrom=([^\s]+)/m', $raw, $match)) {
        $out['server'] = $match[1];
        $out['envelope_from'] = $match[2];
    }
    $outcome = null;
    if (preg_match('/^outcome:\s*(accepted|unknown|not_sent)\s*$/m', $raw, $match)) $outcome = $match[1];
    if (preg_match('/^FEHLER:\s*([^\r\n]*)/m', $raw, $match)) $out['error'] = $match[1];
    $accepted = null;
    if (preg_match('/^> DATA < ((?:250-[^\r\n]*\r?\n)*250(?: [^\r\n]*)?)\r?$/m', $raw, $match)) {
        $accepted = $match[1];
    } elseif (!str_contains($raw, 'connect:') && preg_match('/^(?:\S+@\S+:\s*)?(250(?: [^\r\n]*)?)\r?$/m', $raw, $match)) {
        $accepted = $match[1];
    }
    if ($outcome === 'accepted' || ($accepted !== null && $outcome !== 'unknown' && $outcome !== 'not_sent')) {
        $out['status'] = 'accepted';
        $out['code'] = 250;
        $out['label'] = 'Vom SMTP-Server angenommen';
        $out['acceptance_response'] = $accepted;
    } elseif ($outcome === 'unknown') {
        $out['label'] = 'SMTP-Annahme unklar – Dublettenrisiko bei Neuversand';
    } elseif ($out['error'] !== null || $outcome === 'not_sent' ||
        preg_match('/^(?:[^\s:]+@[^\s:]+:\s*)?[45]\d{2}\b/m', $raw)) {
        $out['status'] = 'failed';
        $out['label'] = 'Nicht angenommen / Versand fehlgeschlagen';
        if (preg_match('/erhalten[:\s]+([45]\d{2})/i', $raw, $match) ||
            preg_match('/^(?:[^\s:]+@[^\s:]+:\s*)?([45]\d{2})\b/m', $raw, $match)) {
            $out['code'] = (int)$match[1];
        }
    }
    if ($accepted !== null) {
        if (preg_match('/\bqueued\s+as\s+([a-z0-9._-]+)/i', $accepted, $match) ||
            preg_match('/\bInternalId=([a-z0-9._-]+)/i', $accepted, $match) ||
            (preg_match('/\bOK\s+([a-z0-9._-]{8,})\b/i', $accepted, $match) && preg_match('/\d/', $match[1]))) {
            $out['queue_id'] = $match[1];
        }
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $accepted, $match)) {
            $out['server_message_id'] = '<' . $match[1] . '>';
        }
    }
    return $out;
}

function mailerSmtpCode(?string $response): ?int
{
    $entries = mailerSmtpTrace($response);
    foreach ($entries as $entry) {
        if ($entry['status'] === 'failed' || $entry['status'] === 'unknown') return $entry['code'];
    }
    return $entries[0]['code'] ?? null;
}

function mailerNormalizeCorrespondenceUrl(string $url): string
{
    $parts = parse_url($url);
    if (!is_array($parts) ||
        strtolower((string)($parts['scheme'] ?? '')) !== 'https' ||
        strtolower((string)($parts['host'] ?? '')) !== 'adapter-neu.herzstiftung.de' ||
        isset($parts['user']) || isset($parts['pass'])) {
        return $url;
    }

    $path = (string)($parts['path'] ?? '');
    if ($path !== '/correspondence' && !str_starts_with($path, '/correspondence/')) {
        return $url;
    }
    $parts['path'] = '/mailservice' . $path;

    return 'https://adapter-neu.herzstiftung.de'
        . (isset($parts['port']) ? ':' . $parts['port'] : '')
        . $parts['path']
        . (isset($parts['query']) ? '?' . $parts['query'] : '')
        . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}

function mailerTraceReport(array $mail, ?array $delivery = null): string
{
    $lines = [
        'SMTP-Nachverfolgung / Anfrage an Mailserver-Betreiber',
        'Mailer-ID: ' . $mail['id'],
        'Protokollzeit: ' . $mail['timestamp'] . ' (Backend-Zeitzone)',
        'Empfänger: ' . $mail['address'],
        'Betreff: ' . $mail['subject'],
        '',
        $delivery === null
            ? 'Kein Nachweis für Posteingang oder Lesen. Nur der SMTP-Dialog ist verfügbar.'
            : 'Eine Weitergabe bestätigt keinen Eingang im externen Postfach und kein Lesen.',
        'Bitte Queue/Relay-Verlauf, Verzögerung, Bounce und Quarantäne anhand der folgenden IDs prüfen.',
    ];
    if ($delivery !== null) {
        $lines[] = '';
        $lines[] = 'Versandverlauf: ' . $delivery['label'];
        $lines[] = $delivery['coverage'];
        foreach ($delivery['events'] as $event) {
            $lines[] = ($event['at'] ?? 'Zeit unbekannt') . ' · ' . $event['label']
                . (empty($event['code']) ? '' : ' (' . $event['code'] . ')');
        }
    }
    foreach (mailerSmtpTrace($mail['smtp_response'] ?? null) as $entry) {
        $lines[] = '';
        $lines[] = 'Status: ' . $entry['label'];
        foreach ([
            'recipient' => 'Empfänger', 'server' => 'SMTP-Server', 'envelope_from' => 'Envelope-Absender / DSN-Ziel',
            'started_at' => 'Versuch gestartet', 'accepted_at' => 'SMTP-Annahme',
            'attempt_id' => 'Versuch-ID / DSN-ENVID', 'message_id' => 'Eigene Message-ID',
            'queue_id' => 'Server-Queue-ID', 'server_message_id' => 'ID aus Serverantwort',
            'dsn' => 'DSN-Anforderung', 'warning' => 'Warnung', 'error' => 'Fehler',
        ] as $key => $label) {
            if ($entry[$key] !== null) $lines[] = $label . ': ' . $entry[$key];
        }
    }
    $lines[] = "\nSMTP-Rohdialog:\n" . ($mail['smtp_response'] ?? '(nicht vorhanden)');
    return implode("\n", $lines) . "\n";
}
