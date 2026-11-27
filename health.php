<?php
/**
 * health.php – Leichtgewichtiger Health-Check-Endpoint
 *
 * Gedacht als schnell antwortender Ziel-Endpoint für das PingTool
 * (siehe pingtool.py). Liefert maschinenlesbares JSON und setzt einen
 * passenden HTTP-Status:
 *
 *   200 OK                – alles in Ordnung
 *   503 Service Unavailable – mindestens eine Prüfung fehlgeschlagen
 *
 * Aufruf (Token erforderlich, siehe unten):
 *   GET /health.php?key=TOKEN          -> Standard-Health-Check (inkl. Load)
 *   GET /health.php?key=TOKEN&ping=1   -> minimale Antwort ("pong"), maximal schnell
 *   GET /health.php?key=TOKEN&diag=1   -> Diagnose-Snapshot der Systemumgebung
 *                                         (Prozesse, Ressourcen, User, Netz, …)
 *
 * Das Token kann alternativ per Header "X-Health-Token: TOKEN" übergeben
 * werden – das vermeidet, dass es in Server-Logs / Proxy-Logs landet.
 *
 * Konfiguration des Tokens (in dieser Reihenfolge):
 *   1. Umgebungsvariable HEALTH_TOKEN. Bei PHP-FPM im Pool setzen, z. B.
 *      in www.conf:  env[HEALTH_TOKEN] = dein-token
 *      (NICHT via Apache "SetEnv" in .htaccess – das braucht mod_env und
 *       erreicht getenv() unter FPM ohnehin nicht zuverlässig.)
 *   2. Konstante HEALTH_TOKEN_FALLBACK unten – einfachster Weg, einfach
 *      hier den echten Wert eintragen.
 *
 * Der Endpoint ist absichtlich abhängigkeitsfrei und macht nur sehr
 * günstige Prüfungen, damit die gemessene Antwortzeit den Server selbst
 * widerspiegelt und nicht eine langsame Abhängigkeit.
 */

declare(strict_types=1);

// Fallback-Token, falls keine Umgebungsvariable gesetzt ist.
// WICHTIG: vor dem Einsatz durch einen eigenen, zufälligen Wert ersetzen,
// z. B. erzeugt mit:  php -r "echo bin2hex(random_bytes(24));"
const HEALTH_TOKEN_FALLBACK = '9b26596cedfdcb2207edfd8601858c87a918f7934635f738';

// Logdatei: jeder Aufruf wird als eine Zeile angehängt.
// Leerer String '' schaltet das Logging ab.
// SICHERHEIT: Die Datei liegt standardmäßig neben dem Skript und könnte damit
// theoretisch über das Web abrufbar sein. Besser außerhalb des Docroots
// ablegen (z. B. '/data/app/logs/health.log') oder im Webserver sperren.
const HEALTH_LOG = __DIR__ . '/health.log';

// ---------------------------------------------------------------------------
// Diagnose-Snapshot (diag-Modus)
// Aufruf: GET /health.php?key=TOKEN&diag=1
// Sammelt eine Momentaufnahme der Systemumgebung (Last, Speicher, Prozesse,
// Netz, angemeldete User, optional DB) für die spätere Ursachenanalyse.
// Wird vom PingTool automatisch bei langsamen Antworten (>500 ms) angefragt.
// ---------------------------------------------------------------------------
// Verzeichnis für serverseitig gespeicherte Snapshots. '' = nicht speichern
// (das PingTool speichert die Antwort ohnehin lokal).
// SICHERHEIT: möglichst außerhalb des Docroots ablegen (z. B. '/data/app/logs/diag').
const DIAG_DIR = __DIR__ . '/diag';
const DIAG_MAX_PROCS = 15;     // Top-N Prozesse je Sortierung (CPU/RAM)

// Optionaler DB-Snapshot (SHOW FULL PROCESSLIST + Statuswerte). Leer = aus.
const DIAG_DB_DSN  = '';       // z. B. 'mysql:host=127.0.0.1;dbname=app;charset=utf8'
const DIAG_DB_USER = '';
const DIAG_DB_PASS = '';

// PHP-FPM-Status (Warteschlange/Worker). Voraussetzung: im FPM-Pool ist
//   pm.status_path = /status
// gesetzt (danach FPM neu laden). Dann EINE der beiden Varianten konfigurieren:
//  a) direkt am Pool-Socket via FastCGI (empfohlen, keine Apache-Route nötig):
const FPM_STATUS_SOCKET = 'unix:///run/php/php8.4-fpm.pid'; //'unix:///var/run/php_pool01.sock';  // z. B. 'unix:///run/php/php8.3-fpm.sock' oder 'tcp://127.0.0.1:9000'
//  b) alternativ per HTTP, falls der Webserver den Status-Pfad ausliefert:
const FPM_STATUS_URL    = '';  // z. B. 'http://127.0.0.1/status?json&full'
const FPM_STATUS_PATH   = '/fpm-status';

/**
 * Schreibt eine Logzeile. Schlägt das Schreiben fehl (Rechte etc.), wird der
 * Health-Check dadurch NICHT gestört – Logging ist „best effort".
 */
function health_log(string $mode, int $http, string $status, $ms = null, string $failed = '-'): void
{
    if (HEALTH_LOG === '') {
        return;
    }
    // Client-IP (hinter Proxy ggf. X-Forwarded-For), erste Adresse.
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? '-');
    $ip = trim(explode(',', (string) $ip)[0]);
    // User-Agent gekürzt und ohne Zeilenumbrüche/Anführungszeichen.
    $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? '-'), 0, 120);
    $ua = str_replace(["\n", "\r", '"'], ' ', $ua);

    $line = sprintf(
        "%s ip=%s mode=%s http=%d status=%s ms=%s failed=%s ua=\"%s\"\n",
        gmdate('c'), $ip !== '' ? $ip : '-', $mode, $http, $status,
        $ms === null ? '-' : $ms, $failed, $ua
    );
    @file_put_contents(HEALTH_LOG, $line, FILE_APPEND | LOCK_EX);
}

// ---------------------------------------------------------------------------
// Diagnose-Helfer
// ---------------------------------------------------------------------------

/** Ist die Ausführung externer Kommandos (shell_exec) erlaubt? */
function diag_can_exec(): bool
{
    if (!function_exists('shell_exec')) {
        return false;
    }
    $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
    return !in_array('shell_exec', $disabled, true);
}

/** Ein Shell-Kommando read-only ausführen; bei Verbot/Fehler null. Gekürzt. */
function diag_cmd(string $cmd, int $maxLen = 20000): ?string
{
    if (!diag_can_exec()) {
        return null;
    }
    $out = @shell_exec($cmd . ' 2>&1');
    if ($out === null) {
        return null;
    }
    $out = rtrim($out);
    if (strlen($out) > $maxLen) {
        $out = substr($out, 0, $maxLen) . "\n…(gekürzt)";
    }
    return $out === '' ? null : $out;
}

/** /proc/meminfo als assoziatives Array (Werte in kB) – ohne externe Befehle. */
function diag_meminfo(): array
{
    $raw = @file_get_contents('/proc/meminfo');
    if ($raw === false) {
        return [];
    }
    $res = [];
    foreach (explode("\n", $raw) as $line) {
        if (preg_match('/^(\w+):\s+(\d+)\s*kB/i', $line, $m)) {
            $res[$m[1]] = (int) $m[2];
        }
    }
    return $res;
}

/** Optionaler DB-Snapshot: laufende Queries + ausgewählte Statuswerte. */
function diag_db(): ?array
{
    if (DIAG_DB_DSN === '' || !class_exists('PDO')) {
        return null;
    }
    try {
        $pdo = new PDO(DIAG_DB_DSN, DIAG_DB_USER, DIAG_DB_PASS, [
            PDO::ATTR_TIMEOUT => 2,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $proc = $pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC);
        $allStatus = $pdo->query('SHOW GLOBAL STATUS')->fetchAll(PDO::FETCH_KEY_PAIR);
        $wanted = [
            'Threads_connected', 'Threads_running', 'Slow_queries', 'Queries',
            'Connections', 'Aborted_connects', 'Innodb_row_lock_current_waits',
            'Innodb_row_lock_time', 'Created_tmp_disk_tables', 'Table_locks_waited',
        ];
        $status = [];
        foreach ($wanted as $k) {
            if (isset($allStatus[$k])) {
                $status[$k] = $allStatus[$k];
            }
        }
        return ['processlist' => $proc, 'status' => $status];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
}

/** Eine FastCGI-Name-Value-Paar-Kodierung (für die PARAMS). */
function fcgi_nv(string $name, string $value): string
{
    $enc = '';
    foreach ([strlen($name), strlen($value)] as $len) {
        if ($len < 128) {
            $enc .= chr($len);
        } else {
            $enc .= pack('N', $len | 0x80000000);
        }
    }
    return $enc . $name . $value;
}

/**
 * Minimaler FastCGI-Client: stellt eine Anfrage an einen FPM-Socket und gibt
 * den Antwort-Body (ohne CGI-Header) zurück. null bei Verbindungsfehler.
 */
function fcgi_request(string $socket, array $params, int $timeout = 3): ?string
{
    $errno = 0;
    $errstr = '';
    $conn = @stream_socket_client($socket, $errno, $errstr, $timeout);
    if (!$conn) {
        return null;
    }
    stream_set_timeout($conn, $timeout);

    $reqId = 1;
    $record = static function (int $type, string $content) use ($reqId): string {
        return pack('CCnnCC', 1, $type, $reqId, strlen($content), 0, 0) . $content;
    };

    $req  = $record(1, pack('nCx5', 1, 0));   // BEGIN_REQUEST, Rolle RESPONDER
    $pd   = '';
    foreach ($params as $k => $v) {
        $pd .= fcgi_nv((string) $k, (string) $v);
    }
    $req .= $record(4, $pd);                   // PARAMS
    $req .= $record(4, '');                    // PARAMS-Ende
    $req .= $record(5, '');                    // STDIN-Ende
    @fwrite($conn, $req);

    $readExact = static function ($conn, int $n): string {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = @fread($conn, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }
        return $buf;
    };

    $stdout = '';
    while (true) {
        $header = $readExact($conn, 8);
        if (strlen($header) < 8) {
            break;
        }
        $h = unpack('Cversion/Ctype/nreqId/nlen/Cpad/Cres', $header);
        $data = $readExact($conn, $h['nlen'] + $h['pad']);
        $content = substr($data, 0, $h['nlen']);
        if ($h['type'] === 6) {        // STDOUT
            $stdout .= $content;
        } elseif ($h['type'] === 3) {  // END_REQUEST
            break;
        }
    }
    fclose($conn);

    $pos = strpos($stdout, "\r\n\r\n");
    if ($pos !== false) {
        $stdout = substr($stdout, $pos + 4);
    }
    return $stdout;
}

/**
 * Prüft, ob ein FPM-DSN (unix:///… oder tcp://…) vorhanden und verbindbar ist.
 * Fängt insbesondere den häufigen Fehler ab, dass statt des Listen-Sockets (.sock)
 * die PID-Datei (.pid) eingetragen ist — die ist kein Socket und nicht verbindbar.
 *
 * @return array{ok:bool, reason:string}
 */
function fpm_socket_present(string $dsn): array
{
    $dsn = trim($dsn);
    if ($dsn === '') {
        return ['ok' => false, 'reason' => 'nicht konfiguriert'];
    }
    // unix:///pfad → Dateipfad extrahieren und Dateityp prüfen
    if (preg_match('#^unix://(/.*)$#', $dsn, $m)) {
        $path = $m[1];
        if (!file_exists($path)) {
            return ['ok' => false, 'reason' => "Pfad existiert nicht: $path"];
        }
        $type = filetype($path) ?: 'unbekannt';
        if ($type !== 'socket') {
            $hint = (substr($path, -4) === '.pid')
                ? ' – das ist die PID-Datei, kein Socket; vermutlich .sock gemeint'
                : '';
            return ['ok' => false, 'reason' => "$path ist kein Socket (Typ: $type)$hint"];
        }
    }
    // Verbindung testen (gilt auch für tcp://…)
    $errno = 0; $errstr = '';
    $c = @stream_socket_client($dsn, $errno, $errstr, 2);
    if (!$c) {
        return ['ok' => false, 'reason' => "nicht verbindbar: " . ($errstr !== '' ? $errstr : 'Fehler') . " ($errno)"];
    }
    fclose($c);
    return ['ok' => true, 'reason' => 'verbindbar'];
}

/** PHP-FPM-Pool-Status (Warteschlange, Worker, laufende Anfragen). */
function diag_fpm_status(): ?array
{
    $diagnostics = [];

    // Variante a) direkt am Socket via FastCGI
    if (FPM_STATUS_SOCKET !== '') {
        // Vorab-Prüfung: liefert eine klare Ursache statt nur „null" bei falschem Pfad.
        $present = fpm_socket_present(FPM_STATUS_SOCKET);
        if (!$present['ok']) {
            $diagnostics['socket'] = FPM_STATUS_SOCKET;
            $diagnostics['socket_check'] = $present['reason'];
        } else {
            $params = [
                'SCRIPT_NAME'       => FPM_STATUS_PATH,
                'SCRIPT_FILENAME'   => FPM_STATUS_PATH,
                'QUERY_STRING'      => 'json&full',
                'REQUEST_METHOD'    => 'GET',
                'REQUEST_URI'       => FPM_STATUS_PATH . '?json&full',
                'GATEWAY_INTERFACE' => 'CGI/1.1',
                'SERVER_PROTOCOL'   => 'HTTP/1.1',
                'SERVER_SOFTWARE'   => 'health.php',
                'REMOTE_ADDR'       => '127.0.0.1',
            ];
            $out = fcgi_request(FPM_STATUS_SOCKET, $params);
            if ($out !== null && $out !== '') {
                $j = json_decode($out, true);
                return is_array($j) ? $j : ['raw' => substr($out, 0, 4000)];
            }
            $diagnostics['socket'] = FPM_STATUS_SOCKET;
            $diagnostics['socket_check'] = 'Socket verbindbar, aber FastCGI-Status lieferte keine Daten '
                . '(Pool-listen korrekt? pm.status_path = ' . FPM_STATUS_PATH . ' gesetzt?)';
        }
    }
    // Variante b) per HTTP
    if (FPM_STATUS_URL !== '') {
        $ctx = stream_context_create(['http' => ['timeout' => 3]]);
        $body = @file_get_contents(FPM_STATUS_URL, false, $ctx);
        if ($body !== false) {
            $j = json_decode($body, true);
            return is_array($j) ? $j : ['raw' => substr($body, 0, 4000)];
        }
        $diagnostics['url'] = FPM_STATUS_URL;
        $diagnostics['url_check'] = 'HTTP-Status nicht abrufbar';
    }

    // Nichts hat funktioniert: Diagnose zurückgeben statt null, damit der Report die Ursache zeigt.
    if ($diagnostics) {
        return ['error' => 'FPM-Status nicht abrufbar'] + $diagnostics;
    }
    return null;
}

/** Vollständige Momentaufnahme der Systemumgebung zusammenstellen. */
function collect_diagnostics(): array
{
    $load = function_exists('sys_getloadavg') ? sys_getloadavg() : null;
    $mem  = diag_meminfo();
    $topN = DIAG_MAX_PROCS + 1; // +1 für die Kopfzeile von ps

    $cpuCount = null;
    $nproc = diag_cmd('nproc');
    if ($nproc !== null && is_numeric(trim($nproc))) {
        $cpuCount = (int) trim($nproc);
    } else {
        $cpuinfo = @file_get_contents('/proc/cpuinfo');
        if ($cpuinfo !== false) {
            $cpuCount = substr_count($cpuinfo, 'processor');
        }
    }

    $procCount = null;
    $pc = diag_cmd('ps -e --no-headers | wc -l');
    if ($pc !== null && is_numeric(trim($pc))) {
        $procCount = (int) trim($pc);
    }

    $diag = [
        'captured_at'   => gmdate('c'),
        'host'          => gethostname() ?: null,
        'php_version'   => PHP_VERSION,
        'can_exec'      => diag_can_exec(),
        'loadavg'       => $load ? ['1m' => $load[0], '5m' => $load[1], '15m' => $load[2]] : null,
        'cpu_count'     => $cpuCount,
        'memory_kb'     => $mem ?: null,
        'process_count' => $procCount,
        // Roh-Ausgaben gängiger Werkzeuge (auf dem Linux-Server vorhanden):
        'uptime'          => diag_cmd('uptime'),
        'who'             => diag_cmd('who'),
        'w'               => diag_cmd('w'),
        'free'            => diag_cmd('free -m'),
        'df'              => diag_cmd('df -hP'),
        'vmstat'          => diag_cmd('vmstat 1 2'),
        'top'             => diag_cmd('COLUMNS=220 top -bn1 | head -n 30'),
        'ps_by_cpu'       => diag_cmd('ps -eo pid,ppid,user,pcpu,pmem,rss,etime,stat,args --sort=-pcpu | head -n ' . $topN),
        'ps_by_mem'       => diag_cmd('ps -eo pid,ppid,user,pcpu,pmem,rss,etime,stat,args --sort=-rss | head -n ' . $topN),
        'php_fpm'         => diag_cmd('ps -eo pid,pcpu,pmem,rss,etime,args | grep "[p]hp-fpm" | head -n 40'),
        'fpm_status'      => diag_fpm_status(),
        'sockets_summary' => diag_cmd('ss -s'),
        'listening'       => diag_cmd('ss -tlnp | head -n 40'),
        'tcp_states'      => diag_cmd("ss -tan | awk 'NR>1{print \$1}' | sort | uniq -c | sort -rn"),
    ];

    $db = diag_db();
    if ($db !== null) {
        $diag['database'] = $db;
    }
    return $diag;
}

$start = microtime(true);

// Keine Zwischenspeicherung – jede Messung soll frisch sein.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// ---------------------------------------------------------------------------
// Token-Prüfung – vor allem anderen, damit unautorisierte Aufrufe keine
// Details (Host, Versionen, Prüfungen) zu sehen bekommen.
// ---------------------------------------------------------------------------
$expected = getenv('HEALTH_TOKEN');
if ($expected === false || $expected === '') {
    $expected = HEALTH_TOKEN_FALLBACK;
}

// Token aus Query-Parameter ODER Header X-Health-Token entnehmen.
$provided = $_GET['key'] ?? ($_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '');
if (!is_string($provided)) {
    $provided = '';
}

// Zeitkonstanter Vergleich (verhindert Timing-Angriffe).
if (!hash_equals($expected, $provided)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    health_log('auth', 403, 'forbidden', round((microtime(true) - $start) * 1000, 1));
    echo json_encode(['status' => 'forbidden'], JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------------------------------------------------------------------------
// Diagnose-Modus (?diag=1): vollständige Momentaufnahme der Systemumgebung.
// Bewusst NICHT Teil des normalen Pings, damit dieser schlank/schnell bleibt.
// ---------------------------------------------------------------------------
if (isset($_GET['diag'])) {
    header('Content-Type: application/json; charset=utf-8');
    $diag = collect_diagnostics();
    $diag['response_ms'] = round((microtime(true) - $start) * 1000, 1);

    // Optional zusätzlich serverseitig speichern (best effort, stört nie).
    $saved = null;
    if (DIAG_DIR !== '') {
        if (!is_dir(DIAG_DIR)) {
            @mkdir(DIAG_DIR, 0750, true);
        }
        $file = rtrim(DIAG_DIR, '/') . '/diag-' . gmdate('Ymd-His')
              . '-' . bin2hex(random_bytes(3)) . '.json';
        $json = json_encode($diag, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (@file_put_contents($file, $json) !== false) {
            $saved = $file;
        }
    }
    $diag['saved_server_side'] = $saved;

    http_response_code(200);
    health_log('diag', 200, 'ok', $diag['response_ms']);
    echo json_encode($diag, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------------------
// Sonderfall: minimaler Ping (?ping=1) – nur "pong", kein JSON, kein Aufwand.
// ---------------------------------------------------------------------------
if (isset($_GET['ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code(200);
    health_log('ping', 200, 'pong', round((microtime(true) - $start) * 1000, 1));
    echo 'pong';
    exit;
}

header('Content-Type: application/json; charset=utf-8');

// ---------------------------------------------------------------------------
// Einzelne Prüfungen. Jede liefert ['ok' => bool, 'detail' => mixed].
// Weitere Checks (z. B. Datenbank, Cache, Speicher) hier ergänzen.
// ---------------------------------------------------------------------------

/** PHP läuft – trivial, dient als Grundlage und als Versionsangabe. */
function check_php(): array
{
    return [
        'ok'     => true,
        'detail' => PHP_VERSION,
    ];
}

/** Schreibbares temporäres Verzeichnis – häufige Fehlerquelle im Betrieb. */
function check_writable_tmp(): array
{
    $dir = sys_get_temp_dir();
    $exists = is_dir($dir);
    $writable = $exists && is_writable($dir);
    $error = !$exists
        ? 'Das konfigurierte Temp-Verzeichnis existiert nicht.'
        : (!$writable ? 'Das Temp-Verzeichnis ist für den PHP-Prozess nicht beschreibbar.' : null);
    return [
        'ok'     => $exists && $writable,
        'detail' => $dir,
        'error'  => $error,
        'is_dir' => $exists,
        'writable' => $writable,
    ];
}

/** Freier Speicher der Partition, auf der die Anwendung liegt. */
function check_disk(): array
{
    $free  = @disk_free_space(__DIR__);
    $total = @disk_total_space(__DIR__);
    if ($free === false || $total === false || $total <= 0) {
        $failedRead = $free === false && $total === false
            ? 'freier und gesamter Speicherplatz konnten nicht ermittelt werden'
            : ($free === false ? 'freier Speicherplatz konnte nicht ermittelt werden' : 'Gesamtspeicherplatz konnte nicht ermittelt werden');
        return [
            'ok' => false,
            'detail' => 'unbekannt',
            'error' => ucfirst($failedRead) . ' (' . __DIR__ . ').',
            'path' => __DIR__,
            'free_bytes' => $free === false ? null : (int)$free,
            'total_bytes' => $total === false ? null : (int)$total,
            'threshold_percent' => 5.0,
        ];
    }
    $freePct = $free / $total * 100.0;
    $ok = $freePct >= 5.0;
    return [
        'ok'     => $ok, // unter 5 % frei gilt als kritisch
        'detail' => round($freePct, 1) . ' % frei',
        'error' => $ok ? null : 'Weniger als 5 % Speicherplatz frei; Partition bereinigen oder erweitern.',
        'path' => __DIR__,
        'free_bytes' => (int)$free,
        'total_bytes' => (int)$total,
        'threshold_percent' => 5.0,
    ];
}

/*
 * Beispiel für einen Datenbank-Check – bei Bedarf einkommentieren und
 * Zugangsdaten anpassen. Bewusst mit kurzem Timeout, damit der
 * Health-Endpoint nicht hängt.
 *
 * function check_database(): array
 * {
 *     try {
 *         $pdo = new PDO(
 *             'mysql:host=127.0.0.1;dbname=app',
 *             'user',
 *             'pass',
 *             [PDO::ATTR_TIMEOUT => 2, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
 *         );
 *         $pdo->query('SELECT 1');
 *         return ['ok' => true, 'detail' => 'verbunden'];
 *     } catch (Throwable $e) {
 *         return ['ok' => false, 'detail' => $e->getMessage()];
 *     }
 * }
 */

$checks = [
    'php'      => check_php(),
    'tmp'      => check_writable_tmp(),
    'disk'     => check_disk(),
    // 'database' => check_database(),
];

// ---------------------------------------------------------------------------
// Gesamtergebnis zusammenstellen.
// ---------------------------------------------------------------------------
$healthy = true;
$failedChecks = [];
$failures = [];
foreach ($checks as $name => $check) {
    if (empty($check['ok'])) {
        $healthy = false;
        $failedChecks[] = $name;
        $failures[] = [
            'check' => $name,
            'error' => (string)($check['error'] ?? 'Prüfung fehlgeschlagen.'),
            'detail' => $check['detail'] ?? null,
        ];
    }
}

$code = $healthy ? 200 : 503;
http_response_code($code);

$ms = round((microtime(true) - $start) * 1000, 1);
// Load average ist praktisch kostenlos und gibt jeder Messung Last-Kontext.
$load = function_exists('sys_getloadavg') ? sys_getloadavg() : null;
$response = [
    'status'       => $healthy ? 'ok' : 'error',
    'timestamp'    => gmdate('c'),                       // ISO 8601, UTC
    'host'         => gethostname() ?: null,
    'load'         => $load ? ['1m' => round($load[0], 2), '5m' => round($load[1], 2), '15m' => round($load[2], 2)] : null,
    'checks'       => $checks,
    'failures'     => $failures,
    'response_ms'  => $ms,
];

health_log('check', $code, $healthy ? 'ok' : 'error', $ms,
    $failedChecks ? implode(',', $failedChecks) : '-');

echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
