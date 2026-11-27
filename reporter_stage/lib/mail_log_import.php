<?php
declare(strict_types=1);
require_once __DIR__ . '/member_mail_logs.php';

final class MailLogImport {
    private array $statements = [];
    private int $processed = 0;
    private int $inserted = 0;
    private int $committedInserted = 0;
    private array $messages = [];

    public function __construct(private PDO $db) {}

    private function query(string $sql, array $args = []): PDOStatement {
        $statement = $this->statements[$sql] ??= $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    public function init(): void {
        $schema = file_get_contents(dirname(__DIR__) . '/mail_logs_schema.sql');
        if ($schema === false) throw new RuntimeException('mail_logs_schema.sql konnte nicht gelesen werden.');
        foreach (explode(';', $schema) as $sql) {
            if (trim($sql) !== '') $this->db->exec($sql);
        }
    }

    private function checkSchema(): void {
        foreach (['mail_log_events', 'mail_log_addresses', 'mail_log_sources', 'mail_log_cursors', 'mail_log_import_state'] as $table) {
            $engine = $this->query('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->fetchColumn();
            if (strtolower((string)$engine) !== 'innodb') throw new RuntimeException($table . ' fehlt oder ist nicht InnoDB. Zuerst mail_logs_import.php --init ausführen.');
        }
    }

    private function saveLine(string $line, string $filename, int $referenceTime): void {
        $line = rtrim($line, "\r\n");
        if ($line === '') return;
        $this->processed++;
        $time = memberMailLogTime($line, $referenceTime);
        $queue = memberMailLogQueue($line);
        $recipient = null;
        if (preg_match('/\bto=<([^>]+)>/i', $line, $match) && filter_var($match[1], FILTER_VALIDATE_EMAIL) && strlen($match[1]) <= 254) {
            $recipient = strtolower($match[1]);
        }
        $hash = hash('sha256', ($time ? gmdate('Y', $time) : 'unknown') . "\n" . $line);
        $statement = $this->query(
            'INSERT INTO mail_log_events (line_hash,event_time,queue_key,queue_label,recipient,status,raw_line)
             VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE line_hash=VALUES(line_hash)',
            [$hash, $time ?: $referenceTime, $queue === null ? null : hash('sha256', $queue), $queue ?? '', $recipient, memberMailLogStatus($line), $line]
        );
        if ($statement->rowCount() === 1) $this->inserted++;
        $this->query('INSERT INTO mail_log_sources (line_hash,filename) VALUES (?,?) ON DUPLICATE KEY UPDATE filename=VALUES(filename)', [$hash, $filename]);
        // Delivery lines belong only to their envelope recipient, not to a sender mentioned in the text.
        $emails = $recipient === null ? [] : [$recipient];
        if ($recipient === null) {
            preg_match_all('~[a-z0-9.!#$%&\'*+/=?^_`{|}\~-]+@[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?~i', $line, $matches);
            foreach ($matches[0] as $email) {
                if (strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL)) $emails[] = strtolower($email);
            }
        }
        foreach (array_unique($emails) as $email) {
            $this->query('INSERT INTO mail_log_addresses (email,line_hash) VALUES (?,?) ON DUPLICATE KEY UPDATE line_hash=VALUES(line_hash)', [$email, $hash]);
        }
    }

    private function checkpoint(string $key, string $filename, int $offset, string $path, int $reference, bool $completed, bool $compressed, array $expectedStat): void {
        clearstatcache(true, $path);
        $current = @stat($path);
        if ($current === false || $current['dev'] !== $expectedStat['dev'] || $current['ino'] !== $expectedStat['ino']
            || (!$compressed && $current['size'] < $offset)
            || ($compressed && ($current['size'] !== $expectedStat['size'] || $current['mtime'] !== $expectedStat['mtime']))) {
            throw new RuntimeException('Datei während des Imports rotiert/verändert: ' . $filename . '. Nächster Cron-Lauf setzt fort.');
        }
        $length = $compressed ? min(256, (int)$current['size']) : min(256, $offset);
        $prefix = $length === 0 ? '' : @file_get_contents($path, false, null, 0, $length);
        if ($prefix === false || strlen($prefix) !== $length) throw new RuntimeException('Datei während des Imports verändert: ' . $filename);
        $originalPrefix = $expectedStat['prefix_length'] === 0 ? '' : @file_get_contents($path, false, null, 0, $expectedStat['prefix_length']);
        if ($originalPrefix === false || !hash_equals($expectedStat['prefix_hash'], hash('sha256', $originalPrefix))) {
            throw new RuntimeException('Dateianfang während des Imports verändert: ' . $filename . '. Nächster Cron-Lauf wiederholt den Batch.');
        }
        $this->query('INSERT INTO mail_log_cursors (file_key,filename,byte_offset,anchor_length,anchor_hash,reference_time,completed,updated_at)
            VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE filename=VALUES(filename),byte_offset=VALUES(byte_offset),
            anchor_length=VALUES(anchor_length),anchor_hash=VALUES(anchor_hash),reference_time=VALUES(reference_time),
            completed=VALUES(completed),updated_at=VALUES(updated_at)', [
            $key, $filename, $offset, $length, hash('sha256', $prefix), $reference, (int)$completed, time(),
        ]);
        $this->db->commit();
        $this->committedInserted = $this->inserted;
    }

    private function importFile(string $path, float $deadline): bool {
        clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat === false || !is_readable($path)) throw new RuntimeException('Nicht lesbar: ' . basename($path));
        $stat['prefix_length'] = min(256, (int)$stat['size']);
        $prefix = $stat['prefix_length'] === 0 ? '' : @file_get_contents($path, false, null, 0, $stat['prefix_length']);
        if ($prefix === false) throw new RuntimeException('Dateianfang nicht lesbar: ' . basename($path));
        $stat['prefix_hash'] = hash('sha256', $prefix);
        $compressed = str_ends_with($path, '.xz');
        $filename = basename($path);
        $key = hash('sha256', (gethostname() ?: 'localhost') . ':' . dirname($path) . ':' . $stat['dev'] . ':' . $stat['ino']
            . ($compressed ? ':' . $stat['size'] . ':' . $stat['mtime'] : ''));
        $cursor = $this->query('SELECT * FROM mail_log_cursors WHERE file_key=?', [$key])->fetch(PDO::FETCH_ASSOC);
        $offset = $cursor ? (int)$cursor['byte_offset'] : 0;
        if ($cursor) {
            $length = (int)$cursor['anchor_length'];
            $prefix = $length === 0 ? '' : @file_get_contents($path, false, null, 0, $length);
            if ((!$compressed && $stat['size'] < $offset) || $prefix === false || !hash_equals($cursor['anchor_hash'], hash('sha256', $prefix))) {
                $offset = 0;
                $cursor = false;
                $this->messages[] = $filename . ': Kürzung/Dateiaustausch erkannt; erneut eingelesen (dedupliziert).';
            }
        }
        if ($compressed && $cursor && $cursor['completed']) return true;
        if (!$compressed && $cursor && $offset === (int)$stat['size']) return true;
        $reference = (int)$stat['mtime'];
        $process = null;
        $stderr = null;
        $stream = null;
        try {
            if ($compressed) {
                if (!function_exists('proc_open')) throw new RuntimeException('XZ-Import benötigt proc_open und xz.');
                $stderr = @tmpfile();
                if ($stderr === false) throw new RuntimeException('Temporäre Fehlerausgabe nicht verfügbar.');
                $process = @proc_open(['xz', '-dc', '--', $path], [
                    0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $stderr,
                ], $pipes);
                if (!is_resource($process)) throw new RuntimeException('xz konnte nicht gestartet werden.');
                $stream = $pipes[1];
                stream_set_blocking($stream, false);
            } else {
                $stream = @fopen($path, 'rb');
                if ($stream === false || fseek($stream, $offset) !== 0) throw new RuntimeException('Datei kann nicht geöffnet/positioniert werden.');
            }
            $skip = $compressed ? $offset : 0;
            $pending = '';
            $batch = 0;
            $this->db->beginTransaction();
            while (true) {
                if (microtime(true) >= $deadline) {
                    $this->checkpoint($key, $filename, $offset, $path, $reference, false, $compressed, $stat);
                    return false;
                }
                $chunk = @fread($stream, 65536);
                if ($chunk === false) throw new RuntimeException('Lesefehler: ' . $filename);
                if ($chunk === '' && !feof($stream)) { usleep(10000); continue; }
                if ($skip > 0) {
                    $consume = min($skip, strlen($chunk));
                    $chunk = substr($chunk, $consume);
                    $skip -= $consume;
                }
                $pending .= $chunk;
                while (($end = strpos($pending, "\n")) !== false) {
                    $line = substr($pending, 0, $end + 1);
                    $pending = substr($pending, $end + 1);
                    if (strlen($line) > 65536) throw new RuntimeException('Überlange Logzeile: ' . $filename);
                    $this->saveLine($line, $filename, $reference);
                    $offset += strlen($line);
                    if (++$batch >= 500) {
                        $this->checkpoint($key, $filename, $offset, $path, $reference, false, $compressed, $stat);
                        $this->db->beginTransaction();
                        $batch = 0;
                    }
                }
                if (strlen($pending) > 65536) throw new RuntimeException('Überlange Logzeile: ' . $filename);
                if (feof($stream)) break;
            }
            if ($skip > 0) throw new RuntimeException('Archiv kürzer als gespeicherter Importstand: ' . $filename);
            if ($compressed) {
                fclose($stream);
                $stream = null;
                $exit = proc_close($process);
                $process = null;
                if ($exit !== 0) throw new RuntimeException('XZ-Dekomprimierung fehlgeschlagen: ' . $filename . ' (xz installiert / Archiv intakt?).');
                if ($pending !== '') {
                    $this->saveLine($pending, $filename, $reference);
                    $offset += strlen($pending);
                }
            }
            // Do not consume a partial line still being written to a live log.
            $this->checkpoint($key, $filename, $offset, $path, $reference, $compressed, $compressed, $stat);
            return true;
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
                $this->inserted = $this->committedInserted;
            }
            if (is_resource($stream)) fclose($stream);
            if (is_resource($process)) { proc_terminate($process); proc_close($process); }
            if (is_resource($stderr)) fclose($stderr);
        }
    }

    public function run(string $directory = '/var/log', int $maxSeconds = 240): array {
        if ($maxSeconds < 1) throw new InvalidArgumentException('Zeitlimit muss positiv sein.');
        $this->checkSchema();
        $lock = 'dhs-mail-log-' . hash('sha256', (string)$this->db->query('SELECT DATABASE()')->fetchColumn());
        $lock = substr($lock, 0, 64);
        if ((int)$this->query('SELECT GET_LOCK(?,0)', [$lock])->fetchColumn() !== 1) throw new RuntimeException('Ein Mail-Log-Import läuft bereits.');
        $this->processed = $this->inserted = $this->committedInserted = 0;
        $this->messages = [];
        $errors = [];
        $paused = false;
        try {
            $this->query("INSERT INTO mail_log_import_state (id,started_at,finished_at,success_at,messages) VALUES (1,?,NULL,NULL,'[]')
                ON DUPLICATE KEY UPDATE started_at=VALUES(started_at),finished_at=NULL,messages='[]'", [time()]);
            $files = [];
            foreach (['', '.1', '.2.xz', '.3.xz', '.4.xz'] as $suffix) {
                foreach (['mail.log', 'mail.info', 'mail.warn', 'mail.err'] as $base) {
                    $path = rtrim($directory, '/') . '/' . $base . $suffix;
                    if (file_exists($path)) $files[] = $path;
                }
            }
            if (!$files) throw new RuntimeException('Keine Mail-Logs gefunden in ' . $directory);
            $deadline = microtime(true) + $maxSeconds;
            foreach ($files as $path) {
                try {
                    if (!$this->importFile($path, $deadline)) { $paused = true; break; }
                } catch (Throwable $error) {
                    $errors[] = basename($path) . ': ' . $error->getMessage();
                }
            }
        } catch (Throwable $error) {
            $errors[] = $error->getMessage();
        } finally {
            try {
                $messages = [...$this->messages, ...$errors];
                if ($paused) $messages[] = 'Zeitlimit erreicht; Import wird beim nächsten Cron-Lauf fortgesetzt.';
                $success = !$errors && !$paused;
                $this->query('UPDATE mail_log_import_state SET finished_at=?,success_at=CASE WHEN ?=1 THEN ? ELSE success_at END,messages=? WHERE id=1', [
                    time(), (int)$success, time(), json_encode($messages, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                ]);
            } finally {
                $this->query('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
        return ['ok' => !$errors, 'paused' => $paused, 'processed' => $this->processed, 'inserted' => $this->inserted, 'messages' => $messages];
    }
}
