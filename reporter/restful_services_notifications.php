<?php
declare(strict_types=1);

function rfEventImportReport(string $runId, string $source, string $state, int $count, array $temporaryTitles, array $timeCorrections = []): string
{
    $lines = [
        'Veranstaltungsimport: ' . ($state === 'succeeded' ? 'Erfolgreich' : 'Fehlgeschlagen'),
        'Run-ID: ' . $runId,
        'Quelle: ' . $source,
        'Zeitpunkt (UTC): ' . gmdate('Y-m-d H:i:s'),
        'Datensaetze im Snapshot: ' . $count,
        'Temporaere Titel: ' . count($temporaryTitles),
        'Korrigierte Endzeiten: ' . count($timeCorrections),
        $state === 'succeeded' ? 'Snapshot in der Adapter-Tabelle event gespeichert.' : 'Snapshot nicht uebernommen; vorheriger Bestand bleibt erhalten.',
        'Die anschliessende Drupal-Entity-Erstellung ist damit nicht bestaetigt.',
        '',
        'Fehlende Titel wurden temporaer aus termineDHS_kategorie (REST-Feld topic) gesetzt:',
    ];
    foreach ($temporaryTitles as $item) {
        $lines[] = 'Event-ID ' . $item['event_id'] . ': ' . $item['title'];
    }
    $lines[] = '';
    $lines[] = 'Endzeiten 24:00 wurden auf 23:59 korrigiert:';
    foreach ($timeCorrections as $item) {
        $lines[] = 'Event-ID ' . $item['event_id'] . ': ' . $item['before'] . ' -> ' . $item['after'] . ' (' . $item['title'] . ')';
    }
    $lines[] = '';
    $lines[] = 'Bitte die Originaltitel und Endzeiten in der Quelldatenbank pruefen.';
    return implode("\n", $lines);
}

function rfEventImportMailHtml(string $runId, string $source, string $state, int $count, array $temporaryTitles, array $timeCorrections): string
{
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $success = $state === 'succeeded';
    $status = $success ? 'Import erfolgreich' : 'Import fehlgeschlagen';
    $rows = '';
    foreach ($temporaryTitles as $item) {
        $rows .= '<tr><td style="padding:12px;border-bottom:1px solid #ddd">' . (int)$item['event_id'] . '</td><td style="padding:12px;border-bottom:1px solid #ddd">Temporärer Titel<br><strong>' . $escape($item['title']) . '</strong><br><small>Aus der Ursprungskategorie übernommen</small></td></tr>';
    }
    foreach ($timeCorrections as $item) {
        $rows .= '<tr><td style="padding:12px;border-bottom:1px solid #ddd">' . (int)$item['event_id'] . '</td><td style="padding:12px;border-bottom:1px solid #ddd">Endzeit korrigiert<br><strong>' . $escape($item['before']) . ' &rarr; ' . $escape($item['after']) . '</strong><br><small>' . $escape($item['title']) . '</small></td></tr>';
    }
    return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head><body style="margin:0;padding:20px 8px;background:#f5f5f5;font-family:Segoe UI,Helvetica,sans-serif;color:#333">'
        . '<table role="presentation" style="width:100%;max-width:640px;margin:auto;border-collapse:collapse"><tr><td style="background:#c0392b;padding:24px;color:#fff;border-radius:8px 8px 0 0"><h1 style="margin:0;font-size:22px">Deutsche Herzstiftung e.V.</h1><p style="margin:8px 0 0">Veranstaltungen &middot; Importbericht</p></td></tr>'
        . '<tr><td style="background:#fff;padding:24px"><p style="color:' . ($success ? '#28734b' : '#c0392b') . ';font-weight:bold;margin-top:0">' . $status . '</p><h2 style="font-size:20px;margin:12px 0">Datenkorrekturen im Veranstaltungsimport</h2><p style="line-height:1.6">Beim Import wurden fehlende Titel ergänzt oder Endzeiten von 24:00 auf 23:59 gesetzt. Bitte prüfen Sie die betroffenen Quelldaten.</p>'
        . '<p style="line-height:1.7"><strong>' . $count . '</strong> Veranstaltungen &middot; <strong>' . count($temporaryTitles) . '</strong> temporäre Titel &middot; <strong>' . count($timeCorrections) . '</strong> Endzeitkorrekturen</p>'
        . '<table style="width:100%;border-collapse:collapse;table-layout:fixed;overflow-wrap:anywhere"><thead><tr style="background:#f0f0f0;text-align:left"><th style="padding:12px;width:80px">Event-ID</th><th style="padding:12px">Korrektur</th></tr></thead><tbody>' . $rows . '</tbody></table>'
        . '<h2 style="font-size:16px;margin-top:24px">Importstatus</h2><p style="line-height:1.6;overflow-wrap:anywhere">Run-ID: ' . $escape($runId) . '<br>Quelle: ' . $escape($source) . '<br>Zeitpunkt (UTC): ' . gmdate('Y-m-d H:i:s') . '</p><p style="line-height:1.6">'
        . ($success ? 'Der Snapshot wurde in der Adapter-Tabelle gespeichert.' : 'Der Snapshot wurde nicht übernommen. Der vorherige Bestand bleibt erhalten.')
        . ' Die anschließende Drupal-Entity-Erstellung ist damit nicht bestätigt. Der vollständige Statusbericht ist angehängt.</p></td></tr>'
        . '<tr><td style="background:#eee;padding:18px 24px;font-size:12px;color:#666;border-radius:0 0 8px 8px">Deutsche Herzstiftung e.V. &middot; Vogtstr. 50 &middot; 60322 Frankfurt am Main<br><a href="https://herzstiftung.de" style="color:#c0392b">herzstiftung.de</a></td></tr></table></body></html>';
}

function rfEventNotificationFingerprint(string $state, int $count, array $temporaryTitles, array $timeCorrections): string
{
    $titles = array_map(static fn(array $item): array => ['event_id' => (string)$item['event_id'], 'title' => (string)$item['title']], $temporaryTitles);
    $times = array_map(static fn(array $item): array => ['event_id' => (string)$item['event_id'], 'title' => (string)$item['title'],
        'before' => (string)$item['before'], 'after' => (string)$item['after']], $timeCorrections);
    $sort = static fn(array $left, array $right): int => strcmp(json_encode($left, JSON_THROW_ON_ERROR), json_encode($right, JSON_THROW_ON_ERROR));
    usort($titles, $sort);
    usort($times, $sort);
    return hash('sha256', json_encode(['state' => $state, 'count' => $count, 'titles' => $titles, 'times' => $times], JSON_THROW_ON_ERROR));
}

function rfNotifyTemporaryEventTitles(
    string $recipient,
    string $runId,
    string $source,
    string $state,
    int $count,
    array $temporaryTitles,
    ?callable $send = null,
    array $timeCorrections = [],
    ?string $stateFile = null
): string {
    if ($temporaryTitles === [] && $timeCorrections === []) return 'not_needed';
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) return 'invalid_recipient';
    $report = rfEventImportReport($runId, $source, $state, $count, $temporaryTitles, $timeCorrections);
    $subject = 'Veranstaltungsimport: ' . (count($temporaryTitles) + count($timeCorrections)) . ' Datenkorrekturen (' . $state . ')';
    $html = rfEventImportMailHtml($runId, $source, $state, $count, $temporaryTitles, $timeCorrections);
    $attachments = [['content' => $report, 'name' => 'veranstaltungsimport-status.txt', 'mime' => 'text/plain; charset=UTF-8']];
    $lock = null;
    try {
        if ($stateFile === null && $send === null) $stateFile = __DIR__ . '/data/rf_event_notification_state.json';
        if ($stateFile !== null) {
            $directory = dirname($stateFile);
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Notification state directory unavailable.');
            }
            $lock = fopen($stateFile, 'c+');
            if ($lock === false || !flock($lock, LOCK_EX)) throw new RuntimeException('Notification state lock unavailable.');
            $raw = stream_get_contents($lock);
            $stored = trim($raw) === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($stored)) throw new RuntimeException('Invalid notification state.');
            $key = hash('sha256', strtolower(trim($recipient)) . "\n" . $source);
            $fingerprint = rfEventNotificationFingerprint($state, $count, $temporaryTitles, $timeCorrections);
            if (($stored[$key]['fingerprint'] ?? '') === $fingerprint) return 'unchanged';
        }
        if ($send === null) {
            require_once __DIR__ . '/mailer.php';
            $mailer = new SmtpMailer();
            $send = [$mailer, 'send'];
        }
        if (!$send($recipient, $subject, $html, $report, $attachments)) return 'failed';
        if (is_resource($lock)) {
            $stored[$key] = ['fingerprint' => $fingerprint, 'sent_at' => gmdate(DATE_ATOM)];
            $json = json_encode($stored, JSON_THROW_ON_ERROR);
            rewind($lock);
            if (!ftruncate($lock, 0) || fwrite($lock, $json) !== strlen($json) || !fflush($lock)) {
                error_log('RF event notification sent but state could not be saved.');
                return 'sent_state_failed';
            }
        }
        return 'sent';
    } catch (Throwable $error) {
        error_log('RF event title notification: ' . get_class($error));
        return 'failed';
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}