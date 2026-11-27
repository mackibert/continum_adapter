<?php
/**
 * smoke_check.php — Read-only "Smoketest über alles" (render-frei)
 *
 * Prüft aktiv, aber OHNE Daten zu verändern, die angebundenen Systeme/Dienste:
 * DB(s), SMTP (nur Verbindung + EHLO), Business Central (OAuth + Service-Dokument),
 * externe APIs (nur Erreichbarkeit/Key-Präsenz), SSL (aus Cache), Cron, Disk, PHP.
 *
 * KOSTENLOS/NEBENWIRKUNGSFREI: kein Mailversand, kein AUTH, keine bezahlten
 * API-Calls (Anthropic/FRB werden nur auf Key-Präsenz + TLS-Erreichbarkeit
 * geprüft). Genutzt von monitor.php (?action=smoketest).
 *
 * Keine Auth, keine HTML-Ausgabe — reine Funktionen, damit Web-Seite und CLI
 * dieselbe Logik nutzen können.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ssl_check.php';

// ── Ergebnis-Helfer ───────────────────────────────────────────────────────────

/** Einheitliches Prüfergebnis. status: ok | warn | crit | skip */
function smokeResult(string $key, string $label, string $group, string $status, float $ms, string $detail): array
{
    return [
        'key'    => $key,
        'label'  => $label,
        'group'  => $group,
        'status' => $status,
        'ms'     => round($ms, 1),
        'detail' => smokeShort($detail),
    ];
}

/** Fehlermeldung kürzen + einzeilig machen (UTF-8-sicher beim Encode via Flag). */
function smokeShort(string $s, int $max = 200): string
{
    $s = trim(preg_replace('/\s+/', ' ', $s));
    if (mb_strlen($s) > $max) $s = mb_substr($s, 0, $max) . '…';
    return $s;
}

/** Schlechtester Status (crit > warn > ok); skip zählt nicht. */
function smokeWorse(string $a, string $b): string
{
    $rank = ['ok' => 1, 'warn' => 2, 'crit' => 3];
    if (!isset($rank[$a])) return $b;
    if (!isset($rank[$b])) return $a;
    return $rank[$a] >= $rank[$b] ? $a : $b;
}

// ── Netz-Helfer (read-only) ───────────────────────────────────────────────────

/** Reine TLS-Erreichbarkeit (DNS+TCP+TLS-Handshake), KEIN HTTP-Request. */
function smokeTcpTls(string $host, int $port = 443, int $timeout = 6): array
{
    $ctx = stream_context_create(['ssl' => [
        'verify_peer' => false, 'verify_peer_name' => false,   // nur Erreichbarkeit, nicht Zertifikat
        'SNI_enabled' => true, 'peer_name' => $host,
    ]]);
    $t0 = microtime(true);
    $sock = @stream_socket_client("ssl://{$host}:{$port}", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    $ms = (microtime(true) - $t0) * 1000;
    if ($sock === false) return [false, $ms, ($errstr !== '' ? $errstr : "Verbindung fehlgeschlagen (errno {$errno})")];
    fclose($sock);
    return [true, $ms, 'TLS-Verbindung ok'];
}

/** Host-Teil einer URL (für Erreichbarkeitsprüfungen). */
function smokeHost(string $url): string
{
    $h = parse_url($url, PHP_URL_HOST);
    return is_string($h) ? $h : '';
}

// ── Einzelprüfungen ───────────────────────────────────────────────────────────

/** Generische DB-Prüfung via SELECT 1 (+ Schemaname). */
function smokeDb(callable $connect, string $key, string $label): array
{
    $t0 = microtime(true);
    try {
        $pdo = $connect();
        $one = $pdo->query('SELECT 1')->fetchColumn();
        $ms  = (microtime(true) - $t0) * 1000;
        $schema = '';
        try { $schema = (string)$pdo->query('SELECT DATABASE()')->fetchColumn(); } catch (\Throwable) {}
        return smokeResult($key, $label, 'Datenbanken', (int)$one === 1 ? 'ok' : 'warn', $ms,
            $schema !== '' ? ('Verbindung ok · Schema ' . $schema) : 'Verbindung ok');
    } catch (\Throwable $e) {
        return smokeResult($key, $label, 'Datenbanken', 'crit', (microtime(true) - $t0) * 1000, $e->getMessage());
    }
}

/** Reporting-/Adapter-DB (DHSADAPTER_TEST) direkt aus env (kein Include der API-Datei). */
function smokeAdapterDb(): PDO
{
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $host = env('DB_HOST_' . $origin, 'localhost');
    $port = (int)env('DB_PORT_' . $origin, '3306');
    $sock = @fsockopen($host, $port, $errno, $errstr, 5);
    if ($sock === false) throw new RuntimeException("Server nicht erreichbar ({$host}:{$port}): {$errstr}");
    fclose($sock);
    $dsn = "mysql:host={$host};port={$port};dbname=" . env('DB_NAME_' . $origin) . ";charset=utf8mb4;connect_timeout=5";
    return new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
}

/** Kern-Tabellen der Haupt-DB vorhanden (read-only, information_schema). */
function smokeCoreTables(): array
{
    $t0 = microtime(true);
    $want = ['user', 'mailer', 'newsletter', 'bc_records', 'wallet_devices'];
    try {
        $ph = implode(',', array_fill(0, count($want), '?'));
        $st = getDb()->prepare(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name IN ({$ph})"
        );
        $st->execute($want);
        $have = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
        $ms   = (microtime(true) - $t0) * 1000;
        $missing = array_values(array_diff($want, $have));
        // user + mailer sind kritisch; der Rest optional (je nach Modulnutzung).
        $status = (in_array('user', $have, true) && in_array('mailer', $have, true)) ? 'ok' : 'crit';
        if ($status === 'ok' && $missing) $status = 'warn';
        $detail = 'Vorhanden: ' . (implode(', ', $have) ?: '—') . ($missing ? ' · fehlt: ' . implode(', ', $missing) : '');
        return smokeResult('core_tables', 'Kern-Tabellen', 'Datenbanken', $status, $ms, $detail);
    } catch (\Throwable $e) {
        return smokeResult('core_tables', 'Kern-Tabellen', 'Datenbanken', 'crit', (microtime(true) - $t0) * 1000, $e->getMessage());
    }
}

/** SMTP: Verbindung + Greeting + EHLO (+ optional STARTTLS). KEIN AUTH, KEIN Mailversand. */
function smokeSmtp(): array
{
    $host = env('SMTP_HOST');
    $port = (int)env('SMTP_PORT', '587');
    $enc  = strtolower(env('SMTP_ENCRYPTION', 'tls'));
    if ($host === '') return smokeResult('smtp', 'SMTP (Mailserver)', 'Mail', 'skip', 0, 'SMTP_HOST nicht konfiguriert');

    $t0 = microtime(true);
    $useSsl    = ($enc === 'ssl' || $port === 465);
    $transport = ($useSsl ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => $host]]);
    $fp  = @stream_socket_client($transport, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx);
    if ($fp === false) {
        return smokeResult('smtp', 'SMTP (Mailserver)', 'Mail', 'crit', (microtime(true) - $t0) * 1000,
            "Verbindung {$host}:{$port} fehlgeschlagen: " . ($errstr ?: "errno {$errno}"));
    }
    stream_set_timeout($fp, 8);
    $read = static function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) {
            $out .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') break;   // letzte Zeile einer (Mehrzeilen-)Antwort
        }
        return $out;
    };

    $greet = $read();
    if (strncmp($greet, '220', 3) !== 0) {
        fclose($fp);
        return smokeResult('smtp', 'SMTP (Mailserver)', 'Mail', 'crit', (microtime(true) - $t0) * 1000, 'Kein 220-Greeting: ' . trim($greet));
    }
    fwrite($fp, "EHLO smoketest.local\r\n");
    $ehlo = $read();
    if (strncmp($ehlo, '250', 3) !== 0) {
        fclose($fp);
        return smokeResult('smtp', 'SMTP (Mailserver)', 'Mail', 'crit', (microtime(true) - $t0) * 1000, 'EHLO fehlgeschlagen: ' . trim($ehlo));
    }
    $tls = false;
    if (!$useSsl && $enc === 'tls' && stripos($ehlo, 'STARTTLS') !== false) {
        fwrite($fp, "STARTTLS\r\n");
        if (strncmp($read(), '220', 3) === 0) {
            $tls = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($tls) { fwrite($fp, "EHLO smoketest.local\r\n"); $read(); }
        }
    }
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    $ms = (microtime(true) - $t0) * 1000;
    $detail = 'Verbindung + EHLO ok' . ($useSsl ? ' (SSL)' : ($tls ? ' + STARTTLS' : '')) . ' — kein AUTH/Mailversand';
    return smokeResult('smtp', 'SMTP (Mailserver)', 'Mail', 'ok', $ms, $detail);
}

/** Business Central: OAuth-Token holen + Service-Dokument lesen (beides kostenlos). */
function smokeBc(): array
{
    $tenant = env('OAUTH_TENANT_ID');
    $cid    = env('OAUTH_CLIENT_ID');
    $sec    = env('OAUTH_CLIENT_SECRET');
    $scope  = env('OAUTH_SCOPE', 'https://api.businesscentral.dynamics.com/.default');
    $base   = env('BC_READ_BASE');
    $connect = (int)env('HTTP_CONNECT_TIMEOUT', '10');
    $timeout = (int)env('HTTP_TIMEOUT', '30');

    if ($tenant === '' || $cid === '' || $sec === '') {
        return [smokeResult('bc', 'Business Central', 'Business Central', 'skip', 0, 'OAuth (OAUTH_TENANT_ID/CLIENT_ID/SECRET) nicht konfiguriert')];
    }

    // 1) Token
    $t0 = microtime(true);
    $ch = curl_init('https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'client_credentials', 'client_id' => $cid,
            'client_secret' => $sec, 'scope' => $scope,
        ]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_CONNECTTIMEOUT => $connect, CURLOPT_TIMEOUT => $timeout,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cErr = curl_error($ch);
    curl_close($ch);
    $tokMs = (microtime(true) - $t0) * 1000;

    if ($resp === false)  return [smokeResult('bc_oauth', 'BC · OAuth-Token', 'Business Central', 'crit', $tokMs, 'Token-Request: ' . $cErr)];
    if ($code >= 400)     return [smokeResult('bc_oauth', 'BC · OAuth-Token', 'Business Central', 'crit', $tokMs, "Token HTTP {$code}: " . substr((string)$resp, 0, 160))];
    $data  = json_decode((string)$resp, true);
    $token = is_array($data) ? (string)($data['access_token'] ?? '') : '';
    if ($token === '')    return [smokeResult('bc_oauth', 'BC · OAuth-Token', 'Business Central', 'crit', $tokMs, 'Kein access_token erhalten')];
    $r1 = smokeResult('bc_oauth', 'BC · OAuth-Token', 'Business Central', 'ok', $tokMs, 'Token erhalten (client_credentials)');

    if ($base === '') {
        return [$r1, smokeResult('bc_api', 'BC · API-Lesezugriff', 'Business Central', 'skip', 0, 'BC_READ_BASE nicht gesetzt')];
    }

    // 2) Service-Dokument (Read, ohne Entity-Daten → kein API-Unit-Verbrauch)
    $serviceRoot = (string)preg_replace('#/companies\(.*$#', '', rtrim($base, '/'));
    $t1 = microtime(true);
    $ch = curl_init($serviceRoot);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
        CURLOPT_CONNECTTIMEOUT => $connect, CURLOPT_TIMEOUT => $timeout,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cErr = curl_error($ch);
    curl_close($ch);
    $apiMs = (microtime(true) - $t1) * 1000;

    if ($resp === false) { $r2 = smokeResult('bc_api', 'BC · API-Lesezugriff', 'Business Central', 'crit', $apiMs, 'Service-Dokument: ' . $cErr); }
    elseif ($code >= 400) { $r2 = smokeResult('bc_api', 'BC · API-Lesezugriff', 'Business Central', 'crit', $apiMs, "HTTP {$code}: " . substr((string)$resp, 0, 160)); }
    else {
        $doc  = json_decode((string)$resp, true);
        $sets = is_array($doc) ? count($doc['value'] ?? []) : 0;
        $r2 = smokeResult('bc_api', 'BC · API-Lesezugriff', 'Business Central', 'ok', $apiMs, "Service-Dokument ok · {$sets} Entity-Sets");
    }
    return [$r1, $r2];
}

/** Externe API: nur Key-Präsenz + TLS-Erreichbarkeit (kein bezahlter Call). */
function smokeReachable(string $key, string $label, string $host, bool $configured, string $needHint): array
{
    if (!$configured || $host === '') {
        return smokeResult($key, $label, 'Externe APIs', 'skip', 0, $needHint);
    }
    [$ok, $ms, $msg] = smokeTcpTls($host);
    return smokeResult($key, $label, 'Externe APIs', $ok ? 'ok' : 'crit', $ms,
        ($ok ? 'Key vorhanden · ' : '') . $host . ' — ' . $msg . ($ok ? ' (kein API-Call)' : ''));
}

/** SSL-Gesamtstatus aus dem vorhandenen Cache (keine 23 Live-Handshakes im Smoketest). */
function smokeSsl(): array
{
    $t0 = microtime(true);
    if (!function_exists('loadSslCache')) {
        return smokeResult('ssl', 'SSL-Zertifikate', 'System', 'skip', 0, 'ssl_check.php nicht verfügbar');
    }
    $cache = loadSslCache();
    if ($cache === null || empty($cache['results'])) {
        return smokeResult('ssl', 'SSL-Zertifikate', 'System', 'warn', 0, 'Kein aktueller SSL-Cache — im SSL-Monitor „Jetzt prüfen"');
    }
    $sum = sslSummary($cache['results']);
    $c   = $sum['counts'];
    $status = $sum['overall'] === 'danger' ? 'crit' : ($sum['overall'] === 'warning' ? 'warn' : 'ok');
    $age = isset($cache['ts']) ? round((time() - (int)$cache['ts']) / 60) . ' min alt' : '';
    $detail = "{$c['ok']} ok · {$c['warning']} Warnung · {$c['critical']} kritisch · {$c['error']} Fehler" . ($age ? " · Cache {$age}" : '');
    return smokeResult('ssl', 'SSL-Zertifikate', 'System', $status, (microtime(true) - $t0) * 1000, $detail);
}

/** Cron-Jobs aus jobs.log (read-only). */
function smokeCron(): array
{
    $sum = getCronJobSummary();
    if ($sum === null) {
        return smokeResult('cron', 'Cron-Jobs', 'System', 'skip', 0, 'Kein jobs.log (CRON_LOG_DIR) gefunden');
    }
    $c = $sum['counts'] ?? [];
    $err  = (int)($c['ERROR'] ?? 0) + (int)($c['MISSING'] ?? 0);
    $warn = (int)($c['WARN'] ?? 0) + (int)($c['STALE'] ?? 0);
    $status = $err > 0 ? 'crit' : ($warn > 0 ? 'warn' : 'ok');
    $parts = [];
    foreach (['OK', 'WARN', 'ERROR', 'STALE', 'MISSING'] as $k) { if (!empty($c[$k])) $parts[] = "{$c[$k]} {$k}"; }
    return smokeResult('cron', 'Cron-Jobs', 'System', $status, 0, implode(' · ', $parts) ?: 'keine Jobs erfasst');
}

/** Plattenplatz des App-Verzeichnisses. */
function smokeDisk(): array
{
    $free = @disk_free_space(__DIR__);
    $tot  = @disk_total_space(__DIR__);
    if (!$free || !$tot) return smokeResult('disk', 'Speicherplatz', 'System', 'skip', 0, 'nicht ermittelbar');
    $usedPct = (int)round(($tot - $free) / $tot * 100);
    $status = $usedPct >= 95 ? 'crit' : ($usedPct >= 85 ? 'warn' : 'ok');
    return smokeResult('disk', 'Speicherplatz', 'System', $status, 0,
        "{$usedPct}% belegt · frei " . round($free / 1073741824, 1) . ' GB');
}

/** data/-Verzeichnis beschreibbar (Caches, Status-Dateien). */
function smokeDataDir(): array
{
    $dir = __DIR__ . '/data';
    if (!is_dir($dir))       return smokeResult('datadir', 'data/-Verzeichnis', 'System', 'warn', 0, 'existiert nicht');
    if (!is_writable($dir))  return smokeResult('datadir', 'data/-Verzeichnis', 'System', 'crit', 0, 'nicht beschreibbar (Caches/Status)');
    return smokeResult('datadir', 'data/-Verzeichnis', 'System', 'ok', 0, 'beschreibbar');
}

/** PHP-Laufzeit + benötigte Erweiterungen. */
function smokePhp(): array
{
    $need = ['pdo_mysql', 'curl', 'openssl', 'mbstring', 'json'];
    $miss = array_values(array_filter($need, static fn($e) => !extension_loaded($e)));
    $status = $miss ? 'crit' : 'ok';
    return smokeResult('php', 'PHP-Laufzeit', 'System', $status, 0,
        'PHP ' . PHP_VERSION . ($miss ? ' · fehlende Extensions: ' . implode(', ', $miss) : ' · alle Extensions vorhanden'));
}

// ── Gesamtlauf ────────────────────────────────────────────────────────────────

/**
 * Führt alle read-only Prüfungen aus.
 * @return array{ts:int, duration_ms:float, overall:string, summary:array, checks:array}
 */
function smokeRunAll(): array
{
    @set_time_limit(120);
    $start  = microtime(true);
    $checks = [];

    // Datenbanken
    $checks[] = smokeDb('getDb', 'DB · Adapter (Haupt)', 'db_main');
    if (env('DB_HOST_kis') !== '' || env('DB_NAME_kis') !== '') {
        $checks[] = smokeDb('getKisDb', 'DB · KIS', 'db_kis');
    } else {
        $checks[] = smokeResult('db_kis', 'DB · KIS', 'Datenbanken', 'skip', 0, 'KIS-DB nicht konfiguriert');
    }
    $rOrigin = env('DB_ORIGIN_REPORTING', 'ionos');
    if (env('DB_NAME_' . $rOrigin) !== '') {
        $checks[] = smokeDb('smokeAdapterDb', 'DB · Reporting/FRB', 'db_reporting');
    } else {
        $checks[] = smokeResult('db_reporting', 'DB · Reporting/FRB', 'Datenbanken', 'skip', 0, 'Reporting-DB nicht konfiguriert');
    }
    $checks[] = smokeCoreTables();

    // Mail
    $checks[] = smokeSmtp();

    // Business Central (kann 1–2 Ergebnisse liefern)
    foreach (smokeBc() as $r) $checks[] = $r;

    // Externe APIs — nur Erreichbarkeit + Key-Präsenz (keine bezahlten Calls)
    $checks[] = smokeReachable('anthropic', 'Anthropic API', 'api.anthropic.com',
        env('ANTHROPIC_API_KEY') !== '', 'ANTHROPIC_API_KEY nicht gesetzt');
    $frbHost = smokeHost(env('FRB_API_URL'));
    $checks[] = smokeReachable('frb', 'FundraisingBox API', $frbHost,
        env('FRB_API_KEY') !== '' && env('FRB_API_SECRET') !== '' && $frbHost !== '', 'FRB_API_URL/KEY/SECRET nicht vollständig');
    $walletHost = smokeHost(env('WALLET_SERVICE_URL'));
    $checks[] = smokeReachable('wallet', 'Wallet-Service', $walletHost,
        $walletHost !== '', 'WALLET_SERVICE_URL nicht gesetzt');

    // System
    $checks[] = smokeSsl();
    $checks[] = smokeCron();
    $checks[] = smokeDisk();
    $checks[] = smokeDataDir();
    $checks[] = smokePhp();

    // Zusammenfassung
    $summary = ['ok' => 0, 'warn' => 0, 'crit' => 0, 'skip' => 0];
    $overall = 'ok';
    foreach ($checks as $c) {
        $summary[$c['status']] = ($summary[$c['status']] ?? 0) + 1;
        if ($c['status'] !== 'skip') $overall = smokeWorse($overall, $c['status']);
    }

    return [
        'ts'          => time(),
        'duration_ms' => round((microtime(true) - $start) * 1000, 1),
        'overall'     => $overall,
        'summary'     => $summary,
        'checks'      => $checks,
    ];
}
