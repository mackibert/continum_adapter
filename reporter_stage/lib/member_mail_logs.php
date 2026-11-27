<?php
declare(strict_types=1);

final class MemberMailLogLimit extends RuntimeException {}

function memberMailLogQueue(string $line): ?string {
    if (preg_match('~\b(\S+)\s+postfix(?:-[^\s/]+)?/[a-z0-9_-]+(?:\[\d+\])?:\s+([A-Za-z0-9]{5,}):~i', $line, $match)
        && !in_array(strtolower($match[2]), ['noqueue', 'warning', 'error', 'fatal', 'panic'], true)) {
        return strtolower($match[1]) . ':' . $match[2];
    }
    return null;
}

function memberMailLogMatches(string $line, string $email): bool {
    return (bool)preg_match('~(?<![a-z0-9.!#$%&\'*+/=?^_`{|}\~-])' . preg_quote($email, '~') . '(?![a-z0-9.!#$%&\'*+/=?^_`{|}\~-])~i', $line);
}

function memberMailLogStatus(string $line): string {
    if (preg_match('/\bstatus=sent\b/i', $line)) return 'sent';
    if (preg_match('/\bstatus=(bounced|expired)\b|\breject(?:ed)?:/i', $line)) return 'failed';
    if (preg_match('/\bstatus=deferred\b/i', $line)) return 'deferred';
    return 'info';
}

/** Stream archives without extracting files or invoking a shell. */
function memberMailLogLines(string $path, float $deadline, int &$remaining, array &$warnings): Generator {
    $process = null;
    $stderr = null;
    $stream = null;
    $completed = false;
    try {
        if (str_ends_with($path, '.xz')) {
            if (!function_exists('proc_open')) throw new RuntimeException('XZ-Archive benötigen proc_open und das Programm xz.');
            $stderr = tmpfile();
            if ($stderr === false) throw new RuntimeException('Temporäre Fehlerausgabe konnte nicht geöffnet werden.');
            $process = @proc_open(['xz', '-dc', '--', $path], [
                0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $stderr,
            ], $pipes);
            if (!is_resource($process)) throw new RuntimeException('XZ-Dekomprimierung konnte nicht gestartet werden.');
            $stream = $pipes[1];
            stream_set_blocking($stream, false);
        } else {
            $stream = @fopen($path, 'rb');
            if ($stream === false) throw new RuntimeException('Datei konnte nicht geöffnet werden.');
            $size = fstat($stream)['size'];
            if ($size > 8 * 1024 * 1024) {
                if (fseek($stream, -8 * 1024 * 1024, SEEK_END) !== 0) throw new RuntimeException('Dateiende konnte nicht gelesen werden.');
                fgets($stream);
                $warnings[] = basename($path) . ': Nur die letzten 8 MiB wurden durchsucht.';
            }
        }
        $buffer = '';
        $fileBytes = 0;
        while (!feof($stream)) {
            if (microtime(true) >= $deadline || $remaining <= 0) {
                throw new MemberMailLogLimit('Suchlimit erreicht (10 Sekunden / 64 MiB). Ergebnisse sind unvollständig.');
            }
            $chunk = fread($stream, min(65536, $remaining));
            if ($chunk === false) throw new RuntimeException('Lesefehler.');
            if ($chunk === '') {
                usleep(10000);
                continue;
            }
            $remaining -= strlen($chunk);
            $fileBytes += strlen($chunk);
            $buffer .= $chunk;
            while (($end = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $end), "\r");
                $buffer = substr($buffer, $end + 1);
                yield $line;
            }
            if (strlen($buffer) > 65536) throw new RuntimeException('Überlange Logzeile; Datei nicht vollständig durchsucht.');
            if ($fileBytes >= 8 * 1024 * 1024 && is_resource($process) && !feof($stream)) {
                $warnings[] = basename($path) . ': Archivsuche nach 8 MiB abgebrochen; Ergebnisse sind unvollständig.';
                return;
            }
        }
        if ($buffer !== '') yield rtrim($buffer, "\r");
        $completed = true;
    } finally {
        if (is_resource($stream)) fclose($stream);
        if (is_resource($process)) {
            if (!$completed) proc_terminate($process);
            $exit = proc_close($process);
            if ($completed && $exit !== 0) {
                $warnings[] = basename($path) . ': XZ-Dekomprimierung fehlgeschlagen (Programm xz installiert und Archiv intakt?).';
            }
        }
        if (is_resource($stderr)) fclose($stderr);
    }
}

function memberMailLogTime(string $line, ?int $referenceTime = null): int {
    $referenceTime ??= time();
    if (preg_match('/^(\d{4}-\d\d-\d\dT\S+)/', $line, $match)) return strtotime($match[1]) ?: 0;
    if (preg_match('/^([A-Z][a-z]{2}\s+\d{1,2}\s+\d\d:\d\d:\d\d)/', $line, $match)) {
        $time = strtotime($match[1] . ' ' . date('Y', $referenceTime));
        if ($time !== false && $time > $referenceTime + 86400) $time = strtotime($match[1] . ' ' . ((int)date('Y', $referenceTime) - 1));
        return $time ?: 0;
    }
    return 0;
}

function memberMailLogsFromDb(PDO $db, string $email): array {
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Keine gültige E-Mail-Adresse für die Logsuche.');
    try {
        $state = $db->query('SELECT * FROM mail_log_import_state WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $statement = $db->prepare(
            'SELECT event.* FROM mail_log_events event JOIN (
                SELECT direct.line_hash, direct.event_time
                FROM mail_log_addresses address JOIN mail_log_events direct ON direct.line_hash=address.line_hash
                WHERE address.email=?
                UNION
                SELECT related.line_hash, related.event_time
                FROM mail_log_addresses address
                JOIN mail_log_events seed ON seed.line_hash=address.line_hash
                JOIN mail_log_events related ON related.queue_key=seed.queue_key
                    AND related.event_time BETWEEN seed.event_time-604800 AND seed.event_time+604800
                WHERE address.email=? AND (related.recipient IS NULL OR related.recipient=?)
            ) matched ON matched.line_hash=event.line_hash
            ORDER BY matched.event_time DESC, matched.line_hash DESC LIMIT 301'
        );
        $statement->execute([$email, $email, $email]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $warnings = $state ? json_decode($state['messages'], true, 512, JSON_THROW_ON_ERROR) : [];
        if (!$state || !$state['success_at']) $warnings[] = 'Noch kein vollständiger erfolgreicher Cron-Import. mail_logs_import.php --init ausführen.';
        if ($state && !$state['finished_at']) $warnings[] = 'Import läuft oder wurde unterbrochen; angezeigt wird der zuletzt gespeicherte Bestand.';
        if ($state && $state['finished_at'] && (int)$state['finished_at'] < time() - 900) $warnings[] = 'Letzter Import ist älter als 15 Minuten. Cron-Job prüfen.';
        if (count($rows) > 300) $warnings[] = 'Anzeige auf die neuesten 300 gefundenen Einträge begrenzt.';
        $rows = array_slice($rows, 0, 300);
        $sources = [];
        if ($rows) {
            $keys = array_column($rows, 'line_hash');
            $sourceQuery = $db->prepare('SELECT line_hash,filename FROM mail_log_sources WHERE line_hash IN (' . implode(',', array_fill(0, count($keys), '?')) . ') ORDER BY filename');
            $sourceQuery->execute($keys);
            foreach ($sourceQuery as $source) $sources[$source['line_hash']][] = $source['filename'];
        }
        $entries = [];
        $files = [];
        foreach ($rows as $row) {
            $entryFiles = $sources[$row['line_hash']] ?? [];
            foreach ($entryFiles as $file) $files[$file] = true;
            $entries[] = [
                'line' => $row['raw_line'], 'files' => $entryFiles, 'queue' => $row['queue_label'] ?: null,
                'status' => $row['status'], 'time' => (int)$row['event_time'],
            ];
        }
        return [
            'ok' => true, 'email' => $email, 'entries' => $entries, 'files' => array_keys($files),
            'warnings' => array_values(array_unique($warnings)),
            'imported_at' => $state && $state['finished_at'] ? date('d.m.Y H:i:s', (int)$state['finished_at']) : null,
        ];
    } catch (PDOException $error) {
        if ($error->getCode() === '42S02') throw new RuntimeException('Mail-Log-Tabellen fehlen. Auf dem Server einmal php mail_logs_import.php --init ausführen.', 0, $error);
        throw $error;
    }
}

function memberMailLogs(string $email, string $directory = '/var/log'): array {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Keine gültige E-Mail-Adresse für die Logsuche.');
    $files = [];
    $warnings = [];
    foreach (['', '.1', '.2.xz', '.3.xz', '.4.xz'] as $rotation) {
        foreach (['mail.log', 'mail.info', 'mail.warn', 'mail.err'] as $name) {
            $path = $directory . '/' . $name . $rotation;
            if (!file_exists($path)) continue;
            if (!is_readable($path)) {
                $warnings[] = basename($path) . ': Für den PHP-Prozess nicht lesbar; Leserechte/ACL prüfen.';
                continue;
            }
            $files[] = $path;
        }
    }
    if (!$files) $warnings[] = 'Keine lesbaren Mail-Logs gefunden. /var/log/mail.* und Leserechte des PHP-Prozesses prüfen.';
    $queues = [];
    $entries = [];
    $remaining = 64 * 1024 * 1024;
    $deadline = microtime(true) + 10;
    $scanned = [];
    $add = static function(string $line, string $path) use (&$entries, &$warnings): void {
        $key = hash('sha256', $line);
        if (isset($entries[$key])) {
            if (!in_array(basename($path), $entries[$key]['files'], true)) $entries[$key]['files'][] = basename($path);
            return;
        }
        $entries[$key] = [
            'line' => $line, 'files' => [basename($path)],
            'queue' => memberMailLogQueue($line),
            'status' => memberMailLogStatus($line), 'time' => memberMailLogTime($line),
        ];
        if (count($entries) > 1000) {
            uasort($entries, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
            array_pop($entries);
            $warnings[] = 'Trefferlimit erreicht; nur die neuesten gefundenen Einträge werden angezeigt.';
            $warnings = array_values(array_unique($warnings));
        }
    };
    try {
        // First discover recipient queue IDs; then include sender/cleanup/removal lines.
        foreach ([false, true] as $queuePass) {
            if ($queuePass && !$queues) break;
            foreach ($files as $path) {
                try {
                    foreach (memberMailLogLines($path, $deadline, $remaining, $warnings) as $line) {
                        // A queue may have multiple recipients; hide unrelated deliveries.
                        if (preg_match('/\bto=<([^>]+)>/i', $line, $to) && strcasecmp($to[1], $email) !== 0) continue;
                        if (!$queuePass) {
                            if (!memberMailLogMatches($line, $email)) continue;
                            $queue = memberMailLogQueue($line);
                            if ($queue !== null) {
                                if (count($queues) >= 1000 && !isset($queues[$queue])) throw new MemberMailLogLimit('Queue-Limit erreicht; Ergebnisse sind unvollständig.');
                                $queues[$queue] = true;
                            }
                        } else {
                            $queue = memberMailLogQueue($line);
                            if ($queue === null || !isset($queues[$queue])) continue;
                        }
                        $add($line, $path);
                    }
                    $scanned[basename($path)] = true;
                } catch (MemberMailLogLimit $error) {
                    throw $error;
                } catch (RuntimeException $error) {
                    $warnings[] = basename($path) . ': ' . $error->getMessage();
                }
            }
        }
    } catch (MemberMailLogLimit $error) {
        $warnings[] = $error->getMessage();
    }
    uasort($entries, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
    if (count($entries) > 300) $warnings[] = 'Anzeige auf die neuesten 300 gefundenen Einträge begrenzt.';
    return [
        'ok' => true, 'email' => $email,
        'entries' => array_values(array_slice($entries, 0, 300, true)),
        'files' => array_keys($scanned), 'warnings' => array_values(array_unique($warnings)),
    ];
}
