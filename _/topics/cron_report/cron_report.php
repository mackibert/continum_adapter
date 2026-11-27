<?php
declare(strict_types=1);

/**
 * cron_report.php
 *
 * Erzeugt zwei rotierende Reports im REPORT_DIR:
 *   1. jobs.log       – Tabelle aller Cronjobs mit Schedule, Last-Run, Status, Notiz
 *   2. aggregated.log – Chronologisch gemergte Zeilen aus allen Cron-Logs des
 *                       letzten Zeitfensters (default: 24h)
 *
 * Bei jedem Lauf wird die aktuelle Version des Reports geschrieben und die
 * vorherige Version als .1 / .2 / ... / .N rotiert (logrotate-Style).
 *
 * Typischer Einsatz (z. B. alle 5 Minuten):
 *   *\/5 * * * * /usr/bin/php /data/app/vhosts/adapter/_/topics/cron_report/cron_report.php \
 *               >> /data/app/vhosts/adapter/_/logs/_report/cron_report.runlog 2>&1
 *
 * Quellen für die Job-Liste (in dieser Reihenfolge):
 *   1. `crontab -l`               (aktueller User)
 *   2. `crontab -l -u <USER>`     (braucht Rechte)
 *   3. /var/spool/cron/crontabs/<USER>
 */

// === Konfiguration =======================================================

const CRONTAB_USER     = 'adapter';
const LOG_DIR          = '/data/app/vhosts/adapter/_/logs';
const REPORT_DIR       = '/data/app/vhosts/adapter/_/logs/_report';
const ROTATE_KEEP      = 5;                    // Anzahl Vorgänger-Snapshots
const AGG_WINDOW_HOURS = 24;                   // Zeitfenster für Aggregation
const AGG_MAX_LINES    = 2000;                 // Schutz pro Logdatei
const STALE_THRESHOLD  = 86400;                // Sek., danach gilt Job als stale
const TAIL_FOR_STATUS  = 50;                   // Zeilen für Fehler-Marker-Suche

// === Hauptablauf =========================================================

if (!is_dir(REPORT_DIR) && !mkdir(REPORT_DIR, 0755, true) && !is_dir(REPORT_DIR)) {
    fwrite(STDERR, "Cannot create report dir: " . REPORT_DIR . "\n");
    exit(1);
}

$jobs = parseCrontab(CRONTAB_USER);

writeWithRotation(REPORT_DIR . '/jobs.log',       buildJobsReport($jobs));
writeWithRotation(REPORT_DIR . '/aggregated.log', aggregateLogs($jobs, AGG_WINDOW_HOURS));

exit(0);

// === Funktionen ==========================================================

/**
 * Liest die Crontab des angegebenen Users und gibt eine Liste von Jobs zurück.
 *
 * @return array<int, array{
 *   schedule:string, command:string, name:string,
 *   logs:array<int,string>, silent:bool
 * }>
 */
function parseCrontab(string $user): array
{
    // 1. eigener User
    $output = shell_exec('crontab -l 2>/dev/null');
    // 2. mit -u
    if ($output === null || trim((string)$output) === '') {
        $output = shell_exec(sprintf('crontab -l -u %s 2>/dev/null', escapeshellarg($user)));
    }
    // 3. spool
    if ($output === null || trim((string)$output) === '') {
        $spool = "/var/spool/cron/crontabs/$user";
        if (is_readable($spool)) {
            $output = file_get_contents($spool);
        }
    }
    if (!is_string($output) || $output === '') {
        return [];
    }

    $jobs = [];
    foreach (preg_split('/\R/', $output) as $line) {  // FIX: /u entfernt
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (str_starts_with($line, '@')) continue;     // @reboot etc. überspringen

        // 5 Schedule-Felder + Rest = Command
        if (!preg_match('/^(\S+\s+\S+\s+\S+\s+\S+\s+\S+)\s+(.+)$/', $line, $m)) {
            continue;
        }

        $schedule = $m[1];
        $command  = $m[2];
        $logs     = extractLogPaths($command);

        $jobs[] = [
            'schedule' => $schedule,
            'command'  => $command,
            'name'     => deriveJobName($command, $logs),
            'logs'     => $logs,
            'silent'   => count($logs) === 0,
        ];
    }

    // alphabetisch nach Name sortieren – stabiler Report
    usort($jobs, fn($a, $b) => strcmp($a['name'], $b['name']));
    return $jobs;
}

/**
 * Extrahiert alle Log-Pfade aus einer Cron-Command-Zeile (>>, >, tee -a, 2>>).
 *
 * @return array<int,string>
 */
function extractLogPaths(string $command): array
{
    $paths = [];

    // tee [-a] /path
    if (preg_match_all('#\btee\s+(?:-a\s+)?(\S+)#', $command, $mm)) {
        foreach ($mm[1] as $p) $paths[] = trim($p, "'\"");
    }

    // > /path, >> /path, 2> /path, 2>> /path  (auch ohne Leerzeichen: >/path)
    if (preg_match_all('#(?:^|\s)2?>{1,2}\s*(\S+)#', $command, $mm)) {
        foreach ($mm[1] as $p) {
            $p = trim($p, "'\"");
            if ($p === '/dev/null' || $p === '' || $p[0] === '&') continue;
            $paths[] = $p;
        }
    }

    return array_values(array_unique($paths));
}

/**
 * Leitet einen sprechenden Job-Namen aus dem Befehl/Logpfad ab.
 */
function deriveJobName(string $command, array $logs): string
{
    foreach ($logs as $log) {
        $base = basename($log);
        $base = preg_replace('/\.(log|last|error|md|txt)$/i', '', $base);
        $base = preg_replace('/^cron_/', '', (string)$base);
        if ($base !== '' && $base !== null) return $base;
    }
    if (preg_match('#/([\w._-]+)\.php\b#', $command, $m)) return rtrim($m[1], '.');
    if (preg_match('#/([\w._-]+)\.sh\b#',  $command, $m)) return rtrim($m[1], '.');
    if (preg_match('#cronwrap\.sh\s+"([^"]+)"#', $command, $m)) return $m[1];
    return substr(md5($command), 0, 8);
}

/**
 * Erzeugt den Jobs-Report (Schedule, Last-Run, Status).
 */
function buildJobsReport(array $jobs): string
{
    $now = date('Y-m-d H:i:s');
    $out = [];
    $out[] = "=== Cron Job Report — $now ===";
    $out[] = sprintf("    %d Jobs aus crontab gelesen", count($jobs));
    $out[] = "";

    $fmt = "%-32s  %-18s  %-19s  %-7s  %s";
    $out[] = sprintf($fmt, 'Job', 'Schedule', 'Last Run', 'Status', 'Note');
    $out[] = str_repeat('-', 110);

    $silent = [];
    $stale  = [];

    foreach ($jobs as $job) {
        if ($job['silent']) {
            $silent[] = $job;
            continue;
        }

        [$lastRun, $status, $note] = summarizeStatus($job);
        if ($status === 'STALE')   $stale[] = $job;

        $out[] = sprintf(
            $fmt,
            fitWidth($job['name'], 32),
            fitWidth($job['schedule'], 18),
            $lastRun,
            $status,
            $note
        );
    }

    if ($silent) {
        $out[] = "";
        $out[] = "Silent jobs (kein Log / -> /dev/null):";
        foreach ($silent as $j) {
            $out[] = sprintf("  - %-32s  (%s)", $j['name'], $j['schedule']);
        }
    }

    if ($stale) {
        $out[] = "";
        $out[] = "Stale jobs (kein Lauf in den letzten 24h):";
        foreach ($stale as $j) {
            $out[] = sprintf("  - %-32s  (%s)", $j['name'], $j['schedule']);
        }
    }

    $out[] = "";
    return implode("\n", $out) . "\n";
}

/**
 * Bestimmt Last-Run, Status und Notiz für einen Job.
 *
 * Status:
 *   OK      – Logfile aktuell, keine Fehler-Marker
 *   WARN    – Fehler-Marker in den letzten 50 Zeilen
 *   ERROR   – .error-File hat Inhalt
 *   STALE   – Logfile älter als STALE_THRESHOLD
 *   MISSING – Logfile existiert nicht
 *
 * @return array{0:string,1:string,2:string}
 */
function summarizeStatus(array $job): array
{
    $primary  = $job['logs'][0] ?? null;
    $errorLog = null;
    foreach ($job['logs'] as $log) {
        if (str_ends_with($log, '.error')) { $errorLog = $log; break; }
    }

    if ($primary === null || !file_exists($primary)) {
        return ['—', 'MISSING', 'Logfile nicht vorhanden'];
    }

    $mtime   = filemtime($primary) ?: 0;
    $lastRun = $mtime > 0 ? date('Y-m-d H:i:s', $mtime) : '—';
    $age     = time() - $mtime;

    // .error-Datei gefüllt?
    if ($errorLog !== null && file_exists($errorLog) && filesize($errorLog) > 0) {
        $errMtime = filemtime($errorLog) ?: 0;
        if (time() - $errMtime < STALE_THRESHOLD) {
            return [$lastRun, 'ERROR', basename($errorLog) . ' nicht leer'];
        }
    }

    // Fehler-Marker in letzten Zeilen?
    $tail   = tailLines($primary, TAIL_FOR_STATUS);
    $errors = 0;
    foreach ($tail as $line) {
        if (preg_match('/\b(error|fatal|exception|traceback)\b/i', $line)) {
            $errors++;
        }
    }

    if ($age > STALE_THRESHOLD) {
        return [$lastRun, 'STALE', 'letzter Lauf vor ' . humanAge($age)];
    }
    if ($errors > 0) {
        return [$lastRun, 'WARN', "$errors Fehler-Marker in letzten " . TAIL_FOR_STATUS . " Zeilen"];
    }
    return [$lastRun, 'OK', ''];
}

/**
 * Liest die letzten $lines Zeilen einer Datei effizient (rückwärts in Chunks).
 *
 * @return array<int,string>
 */
function tailLines(string $file, int $lines): array
{
    if (!is_readable($file)) return [];
    $size = filesize($file);
    if ($size === false || $size === 0) return [];

    $fp = fopen($file, 'rb');
    if (!$fp) return [];

    $chunkSize = 4096;
    $pos       = $size;
    $buffer    = '';
    $found     = 0;

    while ($pos > 0 && $found <= $lines) {
        $read = (int) min($chunkSize, $pos);
        $pos -= $read;
        fseek($fp, $pos);
        $chunk = (string) fread($fp, $read);
        $buffer = $chunk . $buffer;
        $found = substr_count($buffer, "\n");
    }
    fclose($fp);

    $all = preg_split('/\R/', rtrim($buffer)) ?: [];  // FIX: /u entfernt, ?: [] ergänzt
    return array_slice($all, -$lines);
}

/**
 * Aggregiert Log-Inhalt aus dem letzten Zeitfenster, sortiert chronologisch.
 *
 * Quellen:
 *   - Logs aus den Crontab-Einträgen
 *   - Zusätzlich alle *.log in LOG_DIR (falls Skripte dort eigene Logs ablegen)
 *
 * Zeilen ohne erkennbaren Timestamp werden mit der mtime der Datei angenähert
 * und im Output mit '~' markiert.
 */
function aggregateLogs(array $jobs, int $windowHours): string
{
    $cutoff   = time() - $windowHours * 3600;
    $events   = [];
    $logFiles = [];   // path => tag

    foreach ($jobs as $job) {
        foreach ($job['logs'] as $log) {
            if (str_ends_with($log, '.last')) continue;   // .last ist nur Snapshot
            $logFiles[$log] = $job['name'];
        }
    }

    // Zusätzliche Logs aus LOG_DIR (nicht rekursiv)
    if (is_dir(LOG_DIR)) {
        foreach ((array) glob(LOG_DIR . '/*.log') as $extra) {
            if (isset($logFiles[$extra])) continue;
            if (str_starts_with((string)$extra, REPORT_DIR)) continue;
            $name = preg_replace('/^cron_/', '', basename((string)$extra, '.log')) ?: 'log';
            $logFiles[(string)$extra] = $name;
        }
    }

    foreach ($logFiles as $file => $tag) {
        if (!is_readable($file)) continue;
        $mtime = filemtime($file) ?: 0;
        if ($mtime < $cutoff) continue;   // Datei seit langem unangefasst

        $lines             = tailLines($file, AGG_MAX_LINES);
        $fileTimeFallback  = $mtime;
        $totalLines        = count($lines);

        foreach ($lines as $idx => $line) {
            if ($line === '') continue;

            $ts = parseTimestamp($line);
            if ($ts === null) {
                // mtime - (Anzahl folgender Zeilen) → Reihenfolge bleibt erhalten
                $ts        = $fileTimeFallback - ($totalLines - $idx);
                $tsApprox  = true;
            } else {
                $tsApprox = false;
            }
            if ($ts < $cutoff) continue;

            $events[] = [
                'ts'     => $ts,
                'approx' => $tsApprox,
                'tag'    => $tag,
                'line'   => $line,
            ];
        }
    }

    // Sortierung nach Timestamp (stabil dank Original-Reihenfolge in PHP)
    usort($events, fn($a, $b) => $a['ts'] <=> $b['ts']);

    $out = [];
    $out[] = sprintf(
        "=== Aggregated Cron Logs — letzte %dh, generiert %s ===",
        $windowHours,
        date('Y-m-d H:i:s')
    );
    $out[] = sprintf("    Quellen: %d Logdateien | %d Events", count($logFiles), count($events));
    $out[] = "    '~' vor dem Timestamp = approximiert (Datei-mtime, kein Timestamp in der Zeile)";
    $out[] = "";

    foreach ($events as $ev) {
        $marker = $ev['approx'] ? '~' : ' ';
        $out[] = sprintf(
            '%s[%s] [%-22s] %s',
            $marker,
            date('Y-m-d H:i:s', (int) $ev['ts']),
            fitWidth($ev['tag'], 22),
            $ev['line']
        );
    }
    $out[] = "";
    return implode("\n", $out) . "\n";
}

/**
 * Versucht aus einer Logzeile einen Unix-Timestamp zu extrahieren.
 * Unterstützt: PHP-Errorlog, ISO 8601, [YYYY-MM-DD HH:MM:SS], Syslog.
 */
function parseTimestamp(string $line): ?int
{
    // [25-Apr-2026 03:15:42 Europe/Berlin]  – PHP-Errorlog
    if (preg_match('/\[(\d{1,2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2})(?: [^\]]+)?\]/', $line, $m)) {
        $t = strtotime($m[1]);
        if ($t !== false) return $t;
    }
    // [2026-04-25 03:15:42] oder [2026-04-25T03:15:42]
    if (preg_match('/\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})\]/', $line, $m)) {
        $t = strtotime(str_replace('T', ' ', $m[1]));
        if ($t !== false) return $t;
    }
    // 2026-04-25 03:15:42 oder ...T... am Zeilenanfang
    if (preg_match('/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})/', $line, $m)) {
        $t = strtotime(str_replace('T', ' ', $m[1]));
        if ($t !== false) return $t;
    }
    // Syslog: "Apr 25 03:15:42"
    if (preg_match('/^([A-Z][a-z]{2}\s+\d{1,2}\s+\d{2}:\d{2}:\d{2})/', $line, $m)) {
        $t = strtotime($m[1]);
        if ($t !== false) return $t;
    }
    return null;
}

/**
 * Schreibt $content nach $file. Existiert die Datei, wird sie vorher rotiert.
 */
function writeWithRotation(string $file, string $content): void
{
    if (file_exists($file) && filesize($file) > 0) {
        rotate($file, ROTATE_KEEP);
    }
    file_put_contents($file, $content, LOCK_EX);
}

/**
 * Rotiert eine Datei: file -> file.1, file.1 -> file.2, ..., file.($keep-1) -> file.$keep.
 * Älteste (file.$keep) wird verworfen.
 */
function rotate(string $file, int $keep): void
{
    $oldest = "$file.$keep";
    if (file_exists($oldest)) @unlink($oldest);
    for ($i = $keep - 1; $i >= 1; $i--) {
        $src = "$file.$i";
        $dst = "$file." . ($i + 1);
        if (file_exists($src)) @rename($src, $dst);
    }
    @rename($file, "$file.1");
}

function humanAge(int $seconds): string
{
    if ($seconds < 60)    return "{$seconds}s";
    if ($seconds < 3600)  return floor($seconds / 60) . "min";
    if ($seconds < 86400) return floor($seconds / 3600) . "h";
    return floor($seconds / 86400) . "d";
}

/**
 * Kürzt einen String auf eine maximale Breite (byte-basiert, keine mbstring-Abhängigkeit).
 */
function fitWidth(string $s, int $width): string
{
    return strlen($s) <= $width ? $s : substr($s, 0, $width);
}
