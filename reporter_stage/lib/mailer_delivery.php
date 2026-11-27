<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/mailer_status.php';

function mailerDeliveryLabel(string $status): string
{
    return match ($status) {
        'accepted' => 'SMTP angenommen',
        'failed' => 'SMTP nicht angenommen',
        'queued' => 'In Mailserver-Warteschlange',
        'deferred' => 'Zustellung verzögert',
        'bounced' => 'Unzustellbar gemeldet',
        'relayed' => 'An nächsten Mailserver übergeben',
        'delivered' => 'Lokale Postfachzustellung gemeldet',
        default => 'SMTP-Annahme unklar',
    };
}

function mailerDelivery(PDO $db, array $mail): array
{
    $trace = mailerSmtpTrace($mail['smtp_response'] ?? null)[0];
    $status = $trace['status'];
    $at = $trace['accepted_at'] ?? $trace['started_at'] ?? null;
    $events = [];
    if ($trace['started_at'] !== null && $trace['started_at'] !== $at) {
        $events[] = ['at' => $trace['started_at'], 'label' => 'SMTP-Versand gestartet'];
    }
    $events[] = ['at' => $at, 'label' => mailerDeliveryLabel($status)];
    $coverage = 'Keine eindeutig zuordenbaren Mailserver-Ereignisse gefunden.';
    $id = $trace['message_id'];
    $time = $trace['started_at'] !== null ? strtotime($trace['started_at']) : false;
    if ($time === false || !preg_match('/^<([0-9a-f]{32}@[a-z0-9.-]+)>$/iD', (string)$id, $match)) {
        $coverage = 'Keine geeignete Message-ID und Startzeit für den Mailserver-Abgleich.';
    } elseif ($status !== 'failed') {
        try {
            $anchors = $db->prepare('SELECT e.line_hash, e.event_time, e.queue_key, e.raw_line
                FROM mail_log_addresses a JOIN mail_log_events e ON e.line_hash = a.line_hash
                WHERE a.email = ? AND e.queue_key IS NOT NULL AND e.event_time BETWEEN ? AND ?
                ORDER BY e.event_time, e.line_hash');
            $anchors->execute([strtolower($match[1]), $time - 300, $time + 604800]);
            $queues = [];
            foreach ($anchors as $anchor) {
                if (mailerDeliveryQueueMessage((string)$anchor['raw_line']) === $id) {
                    $queues[$anchor['queue_key']] ??= $anchor;
                }
            }
            $timeline = [];
            $recipient = strtolower((string)$mail['address']);
            foreach ($queues as $anchor) {
                $timeline[] = [(int)$anchor['event_time'], 'queued', '', $anchor['line_hash']];
                $stmt = $db->prepare('SELECT line_hash, event_time, recipient, raw_line
                    FROM mail_log_events WHERE queue_key = ? AND event_time BETWEEN ? AND ?
                    ORDER BY event_time, line_hash LIMIT 501');
                $stmt->execute([$anchor['queue_key'], $anchor['event_time'], $time + 604800]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $boundary = $time + 604801;
                foreach ($rows as $row) {
                    $otherId = mailerDeliveryQueueMessage((string)$row['raw_line']);
                    if ($otherId !== null && $otherId !== $id) {
                        $boundary = (int)$row['event_time'];
                        break;
                    }
                }
                foreach ($rows as $row) {
                    if ((int)$row['event_time'] >= $boundary || $row['recipient'] !== $recipient) continue;
                    $raw = (string)$row['raw_line'];
                    if (!preg_match('~\bpostfix(?:-[^\s/]+)?/(smtp|lmtp|local|virtual|pipe|error|discard)(?:\[\d+\])?:\s+[a-z0-9]+:\s+to=<[^>]*>,[^(\r\n]*\bstatus=(sent|deferred|bounced|expired)\b~i', $raw, $outcome)) {
                        continue;
                    }
                    $transport = strtolower($outcome[1]);
                    $result = match (strtolower($outcome[2])) {
                        'deferred' => 'deferred',
                        'bounced', 'expired' => 'bounced',
                        'sent' => in_array($transport, ['local', 'virtual', 'lmtp'], true)
                            && preg_match('~\b(?:delivered to (?:mailbox|maildir)|saved to (?:mailbox|inbox))\b~i', $raw)
                            ? 'delivered' : (in_array($transport, ['smtp', 'lmtp'], true) ? 'relayed' : null),
                        default => null,
                    };
                    if ($result !== null) {
                        preg_match('/\bdsn=([245]\.\d{1,3}\.\d{1,3})\b/', $raw, $code);
                        $timeline[] = [(int)$row['event_time'], $result, $code[1] ?? '', $row['line_hash']];
                    }
                }
                if (count($rows) === 501) {
                    $coverage = 'Serververlauf gekürzt (zu viele Queue-Ereignisse).';
                }
            }
            $priority = ['queued' => 0, 'deferred' => 1, 'relayed' => 2, 'delivered' => 3, 'bounced' => 4];
            usort($timeline, static fn(array $a, array $b): int => ($a[0] <=> $b[0])
                ?: ($priority[$a[1]] <=> $priority[$b[1]]) ?: strcmp($a[3], $b[3]));
            if ($timeline !== [] && !str_contains($coverage, 'gekürzt')) {
                $coverage = 'Mit importierten Mailserver-Logs abgeglichen; externe Postfächer und Antworten außerhalb des Imports bleiben unbekannt.';
            }
            foreach ($timeline as [$timeStamp, $state, $code]) {
                if ($state !== 'queued' || in_array($status, ['unknown', 'accepted'], true)) $status = $state;
                $events[] = ['at' => gmdate('c', $timeStamp), 'label' => mailerDeliveryLabel($state), 'code' => $code];
            }
            usort($events, static fn(array $a, array $b): int => (strtotime($a['at'] ?? '') ?: 0) <=> (strtotime($b['at'] ?? '') ?: 0));
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') {
                error_log('Mailer-Transportverlauf nicht verfügbar; DB-Code=' . $error->getCode());
            }
            $coverage = 'Importierte Mailserver-Logs sind nicht verfügbar.';
        }
    } else {
        $coverage = 'Der SMTP-Versuch hat keine Nachricht übergeben.';
    }
    return ['status' => $status, 'label' => mailerDeliveryLabel($status), 'events' => $events, 'coverage' => $coverage];
}

function mailerDeliveryQueueMessage(string $line): ?string
{
    return preg_match('~\bpostfix(?:-[^\s/]+)?/cleanup(?:\[\d+\])?:\s+[a-z0-9]+:\s+message-id=(<[^<>\s]+>)~i', $line, $match)
        ? $match[1] : null;
}

function mailerIsServiceMail(array $mail): bool
{
    return str_starts_with((string)($mail['smtp_response'] ?? ''), "source: mailservice | API\n");
}
