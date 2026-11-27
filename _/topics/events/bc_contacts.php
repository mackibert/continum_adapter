<?php
/**
 * BC — Generischer lesender Zugriff auf die Business-Central-API (DHS).
 *
 * Ein Controller fuer mehrere Entity-Sets (per ?entity=…), jeweils mit:
 *   - lokaler Tabelle (sortiert nach lastDateModified, neueste zuerst)
 *   - Klick-Detailansicht (alle Felder)
 *   - Vollabruf + Deltaabruf (seit letztem Abruf) mit Fortschrittsanzeige
 *   - Aenderungs-Historie (bc_record_changes)
 *   - Erweiterte API-Abfrage: Live-Suche per BC-API, ausschliesslich in der
 *     gewaehlten Entitaet, nach email/firstname/surname/id (OData-$filter)
 *
 * Speicherung generisch in bc_records (entity, record_key, last_modified,
 * raw_json). Contacts hat eine kuratierte Spaltenliste; fuer andere Entities
 * werden die Anzeigespalten dynamisch aus den Daten abgeleitet.
 *
 * OAuth-Werte stammen aus der .env (config.php) bzw. — als Fallback — aus der
 * .env im Verzeichnis des Order-Sync-Skripts (ORDER_SYNC_SCRIPT).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/address_validate.php';
require_once __DIR__ . '/bc_member_lookup.php';

// BC-Basiskonstanten bewusst GANZ oben: die früh-terminierenden Action-Handler
// (member_lookup/member_sync) beenden sich per exit, bevor spätere const-Zeilen
// ausgeführt würden — const wird (anders als Funktionen) nicht vorgezogen.
const BC_DEFAULT_READ_BASE =
    'https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0'
    . '/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)';
const BC_DEFAULT_TOP     = 20;
const BC_MAX_RENDER_ROWS = 1000;   // Anzeige-/Embed-Limit (CSV exportiert alles)
const BC_DYN_COL_LIMIT   = 14;     // max. Spalten bei dynamischer Ableitung

// Cron-Zugang: ?action=member_sync&token=… läuft OHNE Login (Mitglieder-Übernahme
// BC-Contacts → user). Alle anderen Aufrufe erfordern das Modul 'bc'.
$bcAction  = (string)($_GET['action'] ?? '');
$bcCronOk  = false;

// Maschinen-API (Spring-Boot-Adapter): Mitglieds-Prüfung per E-Mail oder MemberID.
// Eigener Token (BC_LOOKUP_TOKEN, Bearer-Header oder ?token=), läuft OHNE Modul-Login
// und antwortet stets JSON. Fachlicher Treffer/Nicht-Treffer immer HTTP 200; nur ein
// fehlender/falscher Token führt zu 401.
if ($bcAction === 'member_lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $want = (string)env('BC_LOOKUP_TOKEN');
    $got  = bcLookupBearer();
    if ($want === '' || $got === '' || !hash_equals($want, $got)) {
        http_response_code(401);
        echo json_encode(['allowed' => false, 'error' => 'unauthorized'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    @set_time_limit(30);
    echo json_encode(bcMemberLookup(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        ?: '{"allowed":false,"error":"encode"}';
    exit;
}

if ($bcAction === 'member_sync') {
    $bcTok = (string)($_GET['token'] ?? '');
    if ($bcTok !== '' && hash_equals((string)bcMemberConfig()['token'], $bcTok)) $bcCronOk = true;
}
if (!$bcCronOk) {
    requireModule('bc');
}

if ($bcAction === 'member_sync') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');
    $dry = (($_GET['dry'] ?? '') === '1');
    echo json_encode(bcMemberSyncRun(getDb(), !$dry), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        ?: '{"ok":false,"error":"encode"}';
    exit;
}

// ── Diagnose: ueberlebt auch einen harten Worker-Kill (Schritt-Log in Datei) ──
function bcDebugLogPath(): string
{
    $local = __DIR__ . '/bc_debug.log';
    if (@file_exists($local) || @is_writable(__DIR__)) return $local;
    return rtrim(sys_get_temp_dir(), '/\\') . '/bc_debug.log';
}
function bcDbg(string $msg): void
{
    if (!defined('BC_DEBUG') || !BC_DEBUG) return;
    @file_put_contents(
        bcDebugLogPath(),
        date('H:i:s') . ' ' . $msg . '  [mem ' . round(memory_get_usage(true) / 1048576) . 'M]' . "\n",
        FILE_APPEND | LOCK_EX
    );
}

define('BC_DEBUG', (($_GET['debug'] ?? '') === '1'));

if (($_GET['debuglog'] ?? '') === '1') {
    header('Content-Type: text/plain; charset=utf-8');
    $f = bcDebugLogPath();
    echo "Logdatei: {$f}\n" . str_repeat('-', 60) . "\n";
    echo is_readable($f) ? ((string)file_get_contents($f) ?: '(leer)') : '(noch kein Log)';
    echo "\n" . str_repeat('-', 60) . "\nLeeren: bc_contacts.php?debuglog=clear\n";
    exit;
}
if (($_GET['debuglog'] ?? '') === 'clear') {
    @unlink(bcDebugLogPath());
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Log geleert.';
    exit;
}

// Einmaliger, gezielter Aufbau der Suchindizes (NICHT im Hot-Path).
// Läuft das ALTER TABLE bewusst mit aufgehobenem Zeitlimit; bei großer Tabelle
// am besten zu einer ruhigen Zeit auslösen.
if (($_GET['build_index'] ?? '') === '1') {
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    try {
        $db = getDb();
        bcEnsureTables($db);
        bcEnsureSearchIndexes($db);
        $hasIdx = !empty($db->query("SHOW INDEX FROM bc_records WHERE Key_name = 'idx_bc_email'")->fetchAll());
        setFlash($hasIdx ? 'success' : 'warning',
            $hasIdx ? 'Suchindex (c_email/c_postcode) erfolgreich aufgebaut.'
                    : 'Suchindex konnte nicht angelegt werden — vermutlich unterstützt die DB keine generierten Spalten. Die Suche läuft ohne Index.');
    } catch (\Throwable $e) {
        setFlash('danger', 'Index-Aufbau fehlgeschlagen: ' . $e->getMessage());
    }
    header('Location: bc_contacts.php?entity=contacts');
    exit;
}
if (BC_DEBUG) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
    register_shutdown_function(function () {
        $e = error_get_last();
        if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR], true)) {
            bcDbg('FATAL: ' . $e['message'] . ' @ ' . $e['file'] . ':' . $e['line']);
        }
    });
}

// Basislimits fuer den reinen Anzeige-/Suchpfad bewusst moderat: eine einzelne
// Leseansicht darf keinen PHP-FPM-Worker 5 Minuten mit 512 MB blockieren (das
// erschoepfte unter Last den Worker-Pool → 502/503). Schreib-/Streaming-Zweige
// (member_sync, build_index, AJAX-Sync, No-JS-Sync) heben die Limits lokal an.
@set_time_limit(60);
@ini_set('memory_limit', '256M');

/**
 * Unterstuetzte Entity-Sets und ihre Konfiguration.
 *  key      = Feld als eindeutiger Datensatz-Schluessel (Fallback zur Laufzeit)
 *  modified = Datumsfeld fuer Delta/Sortierung
 *  columns  = feste Anzeigespalten (null = dynamisch aus den Daten)
 */
function bcEntities(): array
{
    return [
        'contacts' => [
            'label' => 'Contacts', 'icon' => 'bi-person-vcard',
            'key' => 'no', 'modified' => 'lastDateModified',
            'columns' => ['no', 'name', 'searchName', 'name2', 'address', 'address2', 'city',
                          'phoneNo', 'lastDateModified', 'postCode', 'county', 'eMail', 'companyName'],
        ],
        // Nur die Contacts-API-Seite besitzt das Custom-Feld lastDateModified.
        // Alle übrigen gob/dhs-Entities (member, order, …) kennen es nicht
        // (HTTP 400 im Delta) und exponieren stattdessen das BC-Systemfeld
        // systemModifiedAt — ein DateTimeOffset (modified_type = datetime).
        'orders' => [
            'label' => 'Orders', 'icon' => 'bi-receipt',
            'key' => 'id', 'modified' => 'systemModifiedAt', 'modified_type' => 'datetime', 'columns' => null,
            'search' => ['modified', 'id'],
        ],
        'companies' => [
            'label' => 'Companies', 'icon' => 'bi-building',
            'key' => 'no', 'modified' => 'systemModifiedAt', 'modified_type' => 'datetime', 'columns' => null,
        ],
        'members' => [
            'label' => 'Members', 'icon' => 'bi-people',
            'key' => 'no', 'modified' => 'systemModifiedAt', 'modified_type' => 'datetime', 'columns' => null,
            // Members haben keine Contact-Personenfelder (eMail/firstName/surname) →
            // Suche auf Datum ("Geändert ab") und Nummer beschränken.
            'search' => ['modified', 'id'],
        ],
        'streetdirectories' => [
            'label' => 'Street Directories', 'icon' => 'bi-signpost-2',
            'key' => 'no', 'modified' => 'systemModifiedAt', 'modified_type' => 'datetime', 'columns' => null,
        ],
        'subscriptions' => [
            'label' => 'Subscriptions', 'icon' => 'bi-envelope-paper',
            'key' => 'no', 'modified' => 'systemModifiedAt', 'modified_type' => 'datetime', 'columns' => null,
        ],
    ];
}
function bcEntityConf(string $entity): ?array
{
    return bcEntities()[$entity] ?? null;
}

/**
 * OData-Literal fuer einen Y-m-d-Wert des Aenderungsfelds. Reine Date-Felder
 * (contacts.lastDateModified) vergleichen ohne Uhrzeit; DateTimeOffset-Felder
 * (systemModifiedAt) brauchen ein vollstaendiges Datums-/Zeit-Literal, sonst
 * antwortet BC mit HTTP 400.
 */
function bcModifiedFilterLiteral(?array $conf, string $cutoff): string
{
    if (($conf['modified_type'] ?? 'date') !== 'datetime') return $cutoff;
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff) ? $cutoff . 'T00:00:00Z' : $cutoff;
}

function bcModifiedFilterOperator(?array $conf): string
{
    return (($conf['modified_type'] ?? 'date') === 'datetime') ? 'gt' : 'ge';
}

/**
 * Durchsuchbare Felder der "Erweiterten API-Abfrage" (gilt für die jeweils
 * gewählte Entität). Pro Feld: BC-Feldname, Label und OData-Operator.
 * 'id' nutzt das Schlüsselfeld der Entity (exakt, eq), Textfelder contains().
 */
function bcSearchFields(?array $conf): array
{
    $key = $conf['key'] ?? 'no';
    $mod = $conf['modified'] ?? 'lastDateModified';
    $all = [
        'email'    => ['bc' => 'eMail',     'label' => 'E-Mail',            'op' => 'contains', 'type' => 'text'],
        'first'    => ['bc' => 'firstName', 'label' => 'Vorname',           'op' => 'contains', 'type' => 'text'],
        'surname'  => ['bc' => 'surname',   'label' => 'Nachname',          'op' => 'contains', 'type' => 'text'],
        'id'       => ['bc' => $key,        'label' => 'ID (' . $key . ')', 'op' => 'eq',       'type' => 'text'],
        'modified' => ['bc' => $mod,        'label' => 'Geändert ab',       'op' => 'ge',       'type' => 'date',
                       'datetime' => (($conf['modified_type'] ?? 'date') === 'datetime')],
    ];
    // Optional pro Entität eingeschränkt (z. B. Members ohne Personenfelder).
    $allowed = $conf['search'] ?? array_keys($all);
    $out = [];
    foreach ($allowed as $fk) if (isset($all[$fk])) $out[$fk] = $all[$fk];
    return $out !== [] ? $out : $all;
}

/**
 * Baut aus den Suchfeld-Werten einen OData-$filter (mit "and" verknüpft).
 * String-Werte werden für OData maskiert (' → ''). Leere Felder werden ignoriert.
 */
function bcBuildSearchFilter(array $defs, array $values): string
{
    $clauses = [];
    foreach ($defs as $key => $def) {
        $v = trim((string)($values[$key] ?? ''));
        if ($v === '') continue;
        $field = $def['bc'];
        $op    = $def['op'] ?? 'contains';
        if ($op === 'ge' || $op === 'le') {
            // Datumsvergleich, ohne Quotes (wie der Delta-Filter); nur Y-m-d zulassen
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) continue;
            $lit = !empty($def['datetime']) ? $v . 'T00:00:00Z' : $v;
            $clauses[] = "{$field} {$op} {$lit}";
        } elseif ($op === 'eq') {
            $clauses[] = "{$field} eq '" . str_replace("'", "''", $v) . "'";
        } else {
            $clauses[] = "contains({$field},'" . str_replace("'", "''", $v) . "')";
        }
    }
    return implode(' and ', $clauses);
}

// ── Auth / HTTP / Helfer (portiert aus bc_read_v1.php) ───────────────────────

function bcLoadEnvFile(string $path): array
{
    if (!is_readable($path)) return [];
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) return [];
    $out = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) continue;
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key); $value = trim($value);
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            $value = substr($value, 1, -1);
        }
        $out[$key] = $value;
    }
    return $out;
}

function bcResolveAuthValues(): array
{
    $keys = ['OAUTH_TENANT_ID', 'OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET', 'OAUTH_SCOPE', 'BC_READ_BASE'];
    $vals = [];
    foreach ($keys as $k) $vals[$k] = env($k);

    $complete = static fn(array $v): bool =>
        $v['OAUTH_TENANT_ID'] !== '' && $v['OAUTH_CLIENT_ID'] !== '' && $v['OAUTH_CLIENT_SECRET'] !== '';

    $checked = ['Backend-.env (config.php): ' . ($complete($vals) ? 'OAuth-Keys vorhanden' : 'keine OAuth-Keys')];

    if (!$complete($vals)) {
        // Fallback-Kandidaten: expliziter Override zuerst, dann Order-Sync-Verzeichnis
        $candidates = [];
        if (($override = env('BC_ENV_PATH')) !== '') $candidates[] = $override;
        if (($syncScript = env('ORDER_SYNC_SCRIPT')) !== '') $candidates[] = dirname($syncScript) . '/.env';

        if (empty($candidates)) {
            $checked[] = 'Kein Fallback-Pfad gesetzt (weder BC_ENV_PATH noch ORDER_SYNC_SCRIPT)';
        }

        foreach ($candidates as $path) {
            if (!file_exists($path)) {
                $checked[] = $path . ': Datei nicht gefunden';
                continue;
            }
            if (!is_readable($path)) {
                $checked[] = $path . ': vorhanden, aber für den Webserver-Benutzer nicht lesbar (Dateirechte prüfen)';
                continue;
            }
            $fallback = bcLoadEnvFile($path);
            $found = [];
            foreach ($keys as $k) {
                if ($vals[$k] === '' && !empty($fallback[$k])) { $vals[$k] = $fallback[$k]; $found[] = $k; }
            }
            $checked[] = $path . ': lesbar — ' . ($found ? ('Keys übernommen: ' . implode(', ', $found)) : 'enthält keine OAuth-Keys');
            if ($complete($vals)) break;
        }
    }
    return ['values' => $vals, 'checked' => $checked];
}

function bcBuildConfig(): array
{
    $resolved = bcResolveAuthValues();
    $vals     = $resolved['values'];

    $missing = [];
    foreach (['OAUTH_TENANT_ID', 'OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET'] as $k) {
        if ($vals[$k] === '') $missing[] = $k;
    }
    if (!empty($missing)) {
        throw new RuntimeException(
            'Fehlende OAuth-Konfiguration (' . implode(', ', $missing) . '). '
            . 'Geprueft: ' . implode(' → ', $resolved['checked']) . '.'
        );
    }
    return [
        'oauth' => [
            'tenant_id'     => $vals['OAUTH_TENANT_ID'],
            'client_id'     => $vals['OAUTH_CLIENT_ID'],
            'client_secret' => $vals['OAUTH_CLIENT_SECRET'],
            'scope'         => $vals['OAUTH_SCOPE'] !== '' ? $vals['OAUTH_SCOPE'] : 'https://api.businesscentral.dynamics.com/.default',
        ],
        'read_base' => $vals['BC_READ_BASE'] !== '' ? $vals['BC_READ_BASE'] : BC_DEFAULT_READ_BASE,
        'timeouts'  => ['connect' => (int)env('HTTP_CONNECT_TIMEOUT', '10'), 'request' => (int)env('HTTP_TIMEOUT', '30')],
    ];
}

function bcGetAccessToken(array $config): string
{
    $tokenUrl = 'https://login.microsoftonline.com/' . $config['oauth']['tenant_id'] . '/oauth2/v2.0/token';
    $ch = curl_init($tokenUrl);
    if ($ch === false) throw new RuntimeException('curl_init fuer Token fehlgeschlagen.');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => $config['oauth']['client_id'],
            'client_secret' => $config['oauth']['client_secret'],
            'scope'         => $config['oauth']['scope'],
        ]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_CONNECTTIMEOUT => $config['timeouts']['connect'],
        CURLOPT_TIMEOUT        => $config['timeouts']['request'],
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        $error = curl_error($ch); $errno = curl_errno($ch); curl_close($ch);
        throw new RuntimeException("Token-Request fehlgeschlagen ({$errno}): {$error}");
    }
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode >= 400) throw new RuntimeException("Token-Request lieferte HTTP {$httpCode}: {$response}");
    $data = json_decode($response, true);
    if (!is_array($data) || empty($data['access_token'])) throw new RuntimeException('Kein Access Token erhalten.');
    return (string)$data['access_token'];
}

function bcHttpGet(string $url, string $accessToken, array $timeouts, array $extraHeaders = []): array
{
    $ch = curl_init($url);
    if ($ch === false) throw new RuntimeException('curl_init fehlgeschlagen fuer: ' . $url);
    $headers = array_merge(
        ['Accept: application/json', 'Authorization: Bearer ' . $accessToken],
        $extraHeaders
    );
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET        => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => $timeouts['connect'],
        CURLOPT_TIMEOUT        => $timeouts['request'],
    ]);
    $body  = curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($body === false) throw new RuntimeException("cURL-Fehler fuer {$url}: {$error}");
    return ['httpCode' => $code, 'responseBody' => (string)$body];
}

function bcGuardHttp(array $res, string $entitySet): void
{
    if ($res['httpCode'] >= 400) {
        throw new RuntimeException("HTTP {$res['httpCode']} beim Lesen von '{$entitySet}': " . substr($res['responseBody'], 0, 800));
    }
}

// Adress-Validierung (Google) liegt gemeinsam in address_validate.php:
//   validateAddressGoogle($apiKey, $in, $timeouts), addrApiKey(), addrTimeouts()

function bcFetchSinglePage(string $url, string $token, array $timeouts, string $entitySet): array
{
    $res = bcHttpGet($url, $token, $timeouts);
    bcGuardHttp($res, $entitySet);
    $data = json_decode($res['responseBody'], true);
    return $data['value'] ?? [];
}

/**
 * Gewünschte Seitengröße für den Sync. Wird als HTTP-Header
 * "Prefer: odata.maxpagesize=N" an die BC-API gesendet, damit diese kleine,
 * schnell berechenbare Seiten liefert (statt einer riesigen Default-Seite, die
 * ins Timeout läuft) — die Folgeseiten kommen wie gehabt über @odata.nextLink.
 * BC-API-Seiten unterstützen KEIN $skip; maxpagesize ist der korrekte Weg.
 */
function bcSyncPageSize(): int
{
    return max(50, (int)env('BC_SYNC_PAGE_SIZE', '500'));
}

/** Prefer-Header für seitenweises Streamen im Sync. */
function bcSyncPreferHeaders(): array
{
    return ['Prefer: odata.maxpagesize=' . bcSyncPageSize()];
}

function bcListEntitySets(string $base, string $token, array $timeouts): array
{
    $serviceRoot = (string)preg_replace('#/companies\(.*$#', '', $base);
    $res = bcHttpGet($serviceRoot, $token, $timeouts);
    bcGuardHttp($res, '(service document)');
    $data = json_decode($res['responseBody'], true);
    $names = [];
    foreach ($data['value'] ?? [] as $entry) {
        if (($entry['kind'] ?? 'EntitySet') === 'EntitySet') {
            $name = (string)($entry['name'] ?? $entry['url'] ?? '');
            if ($name !== '') $names[] = $name;
        }
    }
    sort($names);
    return $names;
}

function bcExtractEnvironment(string $base): string
{
    if (preg_match('#/v2\.0/([^/]+)/#', $base, $m)) return $m[1];
    return 'unbekannt';
}

/** Spalten eines Datensatzes ohne @odata-Metafelder (optional begrenzt). */
function bcColumns(array $records, int $limit = 0): array
{
    if (empty($records)) return [];
    $cols = array_keys($records[0]);
    $cols = array_values(array_filter($cols, static fn($c) => !str_starts_with((string)$c, '@')));
    if ($limit > 0 && count($cols) > $limit) $cols = array_slice($cols, 0, $limit);
    return $cols;
}

/** Anzeigespalten fuer eine Entity ermitteln (feste Liste oder dynamisch). */
function bcDisplayColumns(?array $conf, array $records): array
{
    if ($conf && is_array($conf['columns'])) return $conf['columns'];
    return bcColumns($records, BC_DYN_COL_LIMIT);
}

function bcStreamCsv(array $records, string $entitySet): void
{
    $columns  = bcColumns($records);
    $safeName = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $entitySet) ?: 'export';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bc_' . $safeName . '.csv"');
    $fh = fopen('php://output', 'wb');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, $columns, ',', '"', '\\');
    foreach ($records as $rec) {
        $cells = [];
        foreach ($columns as $col) {
            $val = $rec[$col] ?? '';
            if (is_array($val)) $val = json_encode($val, JSON_UNESCAPED_UNICODE);
            $cells[] = (string)$val;
        }
        fputcsv($fh, $cells, ',', '"', '\\');
    }
    fclose($fh);
    exit;
}

// ── Generische Daten-Helfer ──────────────────────────────────────────────────

function bcStr(mixed $v): ?string
{
    if ($v === null) return null;
    if (is_array($v)) return json_encode($v, JSON_UNESCAPED_UNICODE);
    $s = (string)$v;
    return $s === '' ? null : $s;
}

/** BC-Änderungswert normalisieren; DateTime-Felder behalten die volle UTC-Präzision. */
function bcModifiedValue(mixed $v, ?array $conf = null): ?string
{
    $v = trim((string)$v);
    if ($v === '' || str_starts_with($v, '0001')) return null;
    try {
        $date = new DateTimeImmutable($v);
    } catch (Throwable) {
        return null;
    }
    if (($conf['modified_type'] ?? 'date') !== 'datetime') return $date->format('Y-m-d');
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}

/** Eindeutigen Schluessel eines Datensatzes bestimmen (mit Fallbacks). */
function bcRecordKey(array $rec, string $keyField): string
{
    $k = trim((string)($rec[$keyField] ?? ''));
    if ($k !== '') return $k;
    foreach (['no', 'systemId', 'id', 'number', 'code', 'entryNo'] as $f) {
        $v = trim((string)($rec[$f] ?? ''));
        if ($v !== '') return $v;
    }
    return '';
}

/** Diff zweier Datensaetze ueber alle Felder (ohne @odata-Metafelder). */
function bcDiffRecords(?array $old, array $new): array
{
    $diff = [];
    $keys = [];
    if (is_array($old)) foreach (array_keys($old) as $k) $keys[$k] = true;
    foreach (array_keys($new) as $k) $keys[$k] = true;
    foreach (array_keys($keys) as $k) {
        if ($k === '' || str_starts_with((string)$k, '@')) continue;
        $o = $old[$k] ?? null;
        $n = $new[$k] ?? null;
        $os = is_array($o) ? json_encode($o, JSON_UNESCAPED_UNICODE) : (string)($o ?? '');
        $ns = is_array($n) ? json_encode($n, JSON_UNESCAPED_UNICODE) : (string)($n ?? '');
        if ($os !== $ns) $diff[$k] = ['old' => $o, 'new' => $n];
    }
    return $diff;
}

/** Höchster Modifikationswert in den Datensätzen oder null. */
function bcMaxModifiedDate(array $records, string $modField, ?array $conf = null): ?string
{
    $max = null;
    foreach ($records as $r) {
        $d = bcModifiedValue($r[$modField] ?? null, $conf);
        if ($d !== null && ($max === null || $d > $max)) $max = $d;
    }
    return $max;
}

// ── Persistenz (generische Tabellen) ─────────────────────────────────────────

function bcEnsureTables(PDO $db): void
{
    // Pro Request nur einmal ausfuehren: mehrere Aufrufpfade (Anzeige + Sync)
    // riefen sonst dieselben CREATE-TABLE-IF-NOT-EXISTS mehrfach auf (unnoetige
    // Metadata-Locks im Hot-Path).
    static $done = false;
    if ($done) return;
    $done = true;

    $db->exec("CREATE TABLE IF NOT EXISTS bc_records (
        entity        VARCHAR(40)  NOT NULL,
        record_key    VARCHAR(150) NOT NULL,
        last_modified VARCHAR(40)  DEFAULT NULL,
        raw_json      MEDIUMTEXT   DEFAULT NULL,
        fetched_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (entity, record_key),
        KEY idx_bc_records_mod (entity, last_modified)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS bc_order_bearbeitet (
        bc_order_id   VARCHAR(150) NOT NULL PRIMARY KEY,
        identifikation VARCHAR(150) DEFAULT NULL,
        bearbeitet    TEXT DEFAULT NULL,
        fetched_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_bc_order_bearbeitet_identifikation (identifikation)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $recordModifiedInfo = $db->query("SHOW COLUMNS FROM bc_records LIKE 'last_modified'")->fetch(PDO::FETCH_ASSOC);
    if (strtolower((string)($recordModifiedInfo['Type'] ?? '')) === 'date') {
        $db->exec("ALTER TABLE bc_records MODIFY last_modified VARCHAR(40) DEFAULT NULL");
    }

    $db->exec("CREATE TABLE IF NOT EXISTS bc_record_changes (
        id          BIGINT AUTO_INCREMENT PRIMARY KEY,
        entity      VARCHAR(40)  NOT NULL,
        record_key  VARCHAR(150) NOT NULL,
        change_type ENUM('insert','update') NOT NULL,
        sync_type   VARCHAR(20)  DEFAULT NULL,
        changed_by  VARCHAR(255) DEFAULT NULL,
        changed_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        changes     MEDIUMTEXT   DEFAULT NULL,
        KEY idx_bcrc (entity, record_key),
        KEY idx_bcrc_at (entity, changed_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS bc_sync_state (
        entity               VARCHAR(50) NOT NULL PRIMARY KEY,
        last_sync_at         DATETIME DEFAULT NULL,
        last_full_sync_at    DATETIME DEFAULT NULL,
        last_delta_sync_at   DATETIME DEFAULT NULL,
        last_modified_cutoff VARCHAR(40) DEFAULT NULL,
        pending_next_link    MEDIUMTEXT DEFAULT NULL,
        pending_sync_type    VARCHAR(20) DEFAULT NULL,
        pending_cutoff       VARCHAR(40) DEFAULT NULL,
        pending_fetched      INT      DEFAULT NULL,
        pending_inserted     INT      DEFAULT NULL,
        pending_updated      INT      DEFAULT NULL,
        pending_unchanged    INT      DEFAULT NULL,
        pending_started_at   DATETIME DEFAULT NULL,
        updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    foreach (['last_modified_cutoff', 'pending_cutoff'] as $column) {
        $columnInfo = $db->query("SHOW COLUMNS FROM bc_sync_state LIKE " . $db->quote($column))->fetch(PDO::FETCH_ASSOC);
        if (strtolower((string)($columnInfo['Type'] ?? '')) === 'date') {
            $db->exec("ALTER TABLE bc_sync_state MODIFY {$column} VARCHAR(40) DEFAULT NULL");
        }
    }

    // WICHTIG: bcEnsureSearchIndexes() wird hier NICHT aufgerufen.
    // Das enthaltene ALTER TABLE (STORED-Spalten) baut die Tabelle neu auf und
    // sperrt sie — im Hot-Path (jeder Aufruf + jeder Sync-Step) führt das zu
    // Timeouts. Der Index wird nur explizit über ?build_index=1 gebaut.
}

/**
 * EINMALIGE Wartungs-Migration (NICHT im Hot-Path aufrufen!): durchsuchbare,
 * indizierte Spalten für die schnelle Mitglieder-Zuordnung. `raw_json LIKE '%…%'`
 * kann KEINEN Index nutzen → wir extrahieren E-Mail und PLZ als generierte
 * STORED-Spalten und indizieren sie. Das ALTER baut die Tabelle einmalig neu auf
 * (sperrt sie währenddessen) — daher nur gezielt über ?build_index=1 ausführen.
 */
function bcEnsureSearchIndexes(PDO $db): void
{
    try {
        if (empty($db->query("SHOW COLUMNS FROM bc_records LIKE 'c_email'")->fetchAll())) {
            $db->exec("ALTER TABLE bc_records
                ADD COLUMN c_email VARCHAR(320)
                GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(raw_json, '$.eMail'))) STORED");
        }
        if (empty($db->query("SHOW COLUMNS FROM bc_records LIKE 'c_postcode'")->fetchAll())) {
            $db->exec("ALTER TABLE bc_records
                ADD COLUMN c_postcode VARCHAR(32)
                GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(raw_json, '$.postCode'))) STORED");
        }
        // c_city: für Straßenverzeichnis-Lookups (Stadt → PLZ). Tolerant gegen
        // abweichende Feldnamen (city / cityName).
        if (empty($db->query("SHOW COLUMNS FROM bc_records LIKE 'c_city'")->fetchAll())) {
            $db->exec("ALTER TABLE bc_records
                ADD COLUMN c_city VARCHAR(120)
                GENERATED ALWAYS AS (COALESCE(
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw_json, '$.city')), ''),
                    NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw_json, '$.cityName')), '')
                )) STORED");
        }
        if (empty($db->query("SHOW INDEX FROM bc_records WHERE Key_name = 'idx_bc_email'")->fetchAll())) {
            $db->exec("ALTER TABLE bc_records ADD INDEX idx_bc_email (entity, c_email)");
        }
        if (empty($db->query("SHOW INDEX FROM bc_records WHERE Key_name = 'idx_bc_postcode'")->fetchAll())) {
            $db->exec("ALTER TABLE bc_records ADD INDEX idx_bc_postcode (entity, c_postcode)");
        }
        if (empty($db->query("SHOW INDEX FROM bc_records WHERE Key_name = 'idx_bc_city'")->fetchAll())) {
            $db->exec("ALTER TABLE bc_records ADD INDEX idx_bc_city (entity, c_city)");
        }
        // Delta-Index für die Mitglieder-Automatik (fetched_at-Wasserzeichen).
        if (empty($db->query("SHOW INDEX FROM bc_records WHERE Key_name = 'idx_bc_fetched'")->fetchAll())) {
            $db->exec("ALTER TABLE bc_records ADD INDEX idx_bc_fetched (entity, fetched_at)");
        }
    } catch (\Throwable) {
        // Ältere DB ohne generierte Spalten → Suche nutzt den LIKE-Fallback.
    }
}

/**
 * Upsert von Datensaetzen + Aenderungs-Historie.
 * @return array{saved:int, inserted:int, updated:int, unchanged:int}
 */
function bcUpsertRecords(PDO $db, string $entity, array $records, array $conf, string $syncType): array
{
    $keyField = $conf['key'];
    $modField = $conf['modified'];
    $by       = $_SESSION['admin_user'] ?? 'system';

    $prepared = [];
    foreach ($records as $r) {
        if (!is_array($r)) continue;
        $k = bcRecordKey($r, $keyField);
        if ($k === '') continue;
        $prepared[$k] = $r;
    }
    if (empty($prepared)) return ['saved' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0];

    // Bestehende Rohdaten vorab laden (gechunkt) fuer den Vergleich
    $existing = [];
    foreach (array_chunk(array_keys($prepared), 500) as $chunk) {
        $ph   = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $db->prepare("SELECT record_key, raw_json FROM bc_records WHERE entity = ? AND record_key IN ({$ph})");
        $stmt->execute(array_merge([$entity], $chunk));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $existing[(string)$row['record_key']] = $row['raw_json'];
    }

    $up = $db->prepare(
        "INSERT INTO bc_records (entity, record_key, last_modified, raw_json)
         VALUES (:e, :k, :m, :j)
         ON DUPLICATE KEY UPDATE last_modified = VALUES(last_modified), raw_json = VALUES(raw_json)"
    );
    $ch = $db->prepare(
        "INSERT INTO bc_record_changes (entity, record_key, change_type, sync_type, changed_by, changes)
         VALUES (:e, :k, :t, :s, :b, :c)"
    );
    $orderBearbeitet = $entity === 'orders' ? $db->prepare(
        "INSERT INTO bc_order_bearbeitet (bc_order_id, identifikation, bearbeitet)
         VALUES (:id, :identifikation, :bearbeitet)
         ON DUPLICATE KEY UPDATE identifikation = VALUES(identifikation),
                                 bearbeitet = VALUES(bearbeitet)"
    ) : null;

    $ins = $upd = $unc = 0;
    $db->beginTransaction();
    try {
        foreach ($prepared as $k => $r) {
            $oldRaw = $existing[$k] ?? null;
            $old    = $oldRaw !== null ? json_decode((string)$oldRaw, true) : null;
            $mod    = bcModifiedValue($r[$modField] ?? null, $conf);

            $up->execute([':e' => $entity, ':k' => $k, ':m' => $mod, ':j' => json_encode($r, JSON_UNESCAPED_UNICODE)]);
            if ($orderBearbeitet !== null && array_key_exists('bearbeitet', $r)) {
                $orderBearbeitet->execute([
                    ':id' => $k,
                    ':identifikation' => trim((string)($r['identifikation'] ?? '')) ?: null,
                    ':bearbeitet' => (string)($r['bearbeitet'] ?? ''),
                ]);
            }

            if ($old === null) {
                $ins++;
                $ch->execute([':e' => $entity, ':k' => $k, ':t' => 'insert', ':s' => $syncType, ':b' => $by, ':c' => null]);
            } else {
                $diff = bcDiffRecords(is_array($old) ? $old : null, $r);
                if (!empty($diff)) {
                    $upd++;
                    $ch->execute([':e' => $entity, ':k' => $k, ':t' => 'update', ':s' => $syncType, ':b' => $by,
                                  ':c' => json_encode($diff, JSON_UNESCAPED_UNICODE)]);
                } else {
                    $unc++;
                }
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return ['saved' => $ins + $upd + $unc, 'inserted' => $ins, 'updated' => $upd, 'unchanged' => $unc];
}

/** Lokale Datensaetze einer Entity gezielt entfernen (z. B. Nicht-Mitglieder). */
function bcDeleteLocalRecords(PDO $db, string $entity, array $keys): void
{
    $keys = array_values(array_unique(array_filter($keys, static fn($k) => (string)$k !== '')));
    foreach (array_chunk($keys, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $db->prepare("DELETE FROM bc_records WHERE entity = ? AND record_key IN ({$ph})")
           ->execute(array_merge([$entity], $chunk));
    }
}

/**
 * Mitglieds-Flag (gobMember) fuer BC-Nummern nachschlagen.
 * Die Entity `members` besitzt das Feld selbst NICHT — BC antwortet auf
 * $select/$filter mit "Could not find a property named 'gobMember'". Massgeblich
 * ist deshalb der gleichnamige Contact (contacts.no == members.no).
 * @return array<string,bool> Nummer => Flag truthy
 */
function bcMemberFlagsForKeys(array $nos, string $base, string $token, array $timeouts): array
{
    $cfg   = bcmlMemberConfig();
    $field = trim((string)($cfg['field'] ?? ''));
    $nos   = array_values(array_unique(array_filter(array_map('strval', $nos), static fn($n) => $n !== '')));
    $out   = [];
    if ($field === '' || $nos === []) return $out;

    foreach (array_chunk($nos, 40) as $chunk) {
        $or  = implode(' or ', array_map(static fn($n) => "no eq '" . str_replace("'", "''", $n) . "'", $chunk));
        $url = $base . '/contacts?' . http_build_query(['$filter' => $or, '$select' => 'no,' . $field]);
        $res = bcHttpGet($url, $token, $timeouts);
        bcGuardHttp($res, 'contacts');
        $data = json_decode($res['responseBody'], true);
        foreach (($data['value'] ?? []) as $c) {
            if (!is_array($c)) continue;
            $k = (string)($c['no'] ?? '');
            if ($k !== '') $out[$k] = bcmlContactFlag($c, $cfg)['truthy'];
        }
    }
    return $out;
}

/**
 * Members auf echte Mitglieder reduzieren (deny-by-default: ohne truthy-Flag raus).
 * Bereits lokal gespeicherte Nicht-Mitglieder werden dabei entfernt.
 */
function bcFilterMembersOnly(string $entity, array $records, ?array $conf, string $base,
                             string $token, array $timeouts, ?PDO $db = null): array
{
    if ($entity !== 'members' || $records === []) return $records;

    $keyField = $conf['key'] ?? 'no';
    $keys = [];
    foreach ($records as $r) if (is_array($r)) $keys[] = bcRecordKey($r, $keyField);
    $flags = bcMemberFlagsForKeys($keys, $base, $token, $timeouts);

    $keep = $drop = [];
    foreach ($records as $r) {
        if (!is_array($r)) continue;
        $k = bcRecordKey($r, $keyField);
        if ($k !== '' && !empty($flags[$k])) $keep[] = $r; else $drop[] = $k;
    }
    if ($db !== null && $drop !== []) {
        try { bcDeleteLocalRecords($db, $entity, $drop); } catch (Throwable $e) { bcDbg('members purge: ' . $e->getMessage()); }
    }
    return $keep;
}

function bcGetSyncState(PDO $db, string $entity): ?array
{
    $stmt = $db->prepare("SELECT * FROM bc_sync_state WHERE entity = :e LIMIT 1");
    $stmt->execute([':e' => $entity]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Hebt ein altes Tages-Wasserzeichen anhand der lokal gespeicherten BC-Rohdaten auf volle Präzision an. */
function bcUpgradeLegacyCutoff(PDO $db, string $entity, array $conf, ?string $cutoff): ?string
{
    if (($conf['modified_type'] ?? 'date') !== 'datetime' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$cutoff)) {
        return $cutoff;
    }

    $field = (string)$conf['modified'];
    $stmt = $db->prepare(
        "SELECT MAX(JSON_UNQUOTE(JSON_EXTRACT(raw_json, :json_path)))
         FROM bc_records WHERE entity = :entity AND JSON_VALID(raw_json)"
    );
    $stmt->execute([':json_path' => '$.' . $field, ':entity' => $entity]);
    $precise = bcModifiedValue($stmt->fetchColumn(), $conf);
    if ($precise === null) return $cutoff;

    $db->prepare("UPDATE bc_sync_state SET last_modified_cutoff = :cutoff WHERE entity = :entity")
        ->execute([':cutoff' => $precise, ':entity' => $entity]);
    return $precise;
}

function bcSetSyncState(PDO $db, string $entity, string $syncType, ?string $cutoffDate): void
{
    $now   = date('Y-m-d H:i:s');
    $full  = $syncType === 'full'  ? $now : null;
    $delta = $syncType === 'delta' ? $now : null;
    $db->prepare(
        "INSERT INTO bc_sync_state (entity, last_sync_at, last_full_sync_at, last_delta_sync_at, last_modified_cutoff)
         VALUES (:e, :now, :full, :delta, :cut)
         ON DUPLICATE KEY UPDATE
            last_sync_at         = VALUES(last_sync_at),
            last_full_sync_at    = COALESCE(VALUES(last_full_sync_at), last_full_sync_at),
            last_delta_sync_at   = COALESCE(VALUES(last_delta_sync_at), last_delta_sync_at),
            last_modified_cutoff = VALUES(last_modified_cutoff)"
    )->execute([':e' => $entity, ':now' => $now, ':full' => $full, ':delta' => $delta, ':cut' => $cutoffDate]);
}

function bcInitPending(PDO $db, string $entity, string $type, string $startUrl, ?string $cutoffSeed): void
{
    $db->prepare(
        "INSERT INTO bc_sync_state
            (entity, pending_next_link, pending_sync_type, pending_cutoff,
             pending_fetched, pending_inserted, pending_updated, pending_unchanged, pending_started_at)
         VALUES (:e, :nl, :t, :c, 0, 0, 0, 0, :now)
         ON DUPLICATE KEY UPDATE
            pending_next_link = VALUES(pending_next_link),
            pending_sync_type = VALUES(pending_sync_type),
            pending_cutoff    = VALUES(pending_cutoff),
            pending_fetched = 0, pending_inserted = 0, pending_updated = 0, pending_unchanged = 0,
            pending_started_at = VALUES(pending_started_at)"
    )->execute([':e' => $entity, ':nl' => $startUrl, ':t' => $type, ':c' => $cutoffSeed, ':now' => date('Y-m-d H:i:s')]);
}

function bcUpdatePending(PDO $db, string $entity, ?string $nextLink, int $fetched, int $ins, int $upd, int $unc, ?string $maxDate): void
{
    $db->prepare(
        "UPDATE bc_sync_state SET
            pending_next_link = :nl, pending_fetched = :f, pending_inserted = :i,
            pending_updated = :u, pending_unchanged = :x, pending_cutoff = :c
         WHERE entity = :e"
    )->execute([':nl' => $nextLink, ':f' => $fetched, ':i' => $ins, ':u' => $upd, ':x' => $unc, ':c' => $maxDate, ':e' => $entity]);
}

function bcClearPending(PDO $db, string $entity): void
{
    $db->prepare(
        "UPDATE bc_sync_state SET
            pending_next_link = NULL, pending_sync_type = NULL, pending_cutoff = NULL,
            pending_fetched = NULL, pending_inserted = NULL, pending_updated = NULL,
            pending_unchanged = NULL, pending_started_at = NULL
         WHERE entity = :e"
    )->execute([':e' => $entity]);
}

/**
 * Lokal gespeicherte Datensaetze (raw_json) — neueste zuerst.
 *
 * Zweistufig, um einen Filesort ueber die MEDIUMTEXT-Spalte raw_json zu vermeiden
 * (der komplette raw_json im Sortpuffer/On-Disk-Temp legte bei grosser Tabelle die
 * DB lahm). Schritt 1 sortiert nur die schmalen record_keys — index-freundlich ueber
 * idx_bc_records_mod (entity, last_modified); der PK (entity, record_key) liefert den
 * Tiebreaker implizit (InnoDB haengt PK-Spalten an den Sekundaerindex). Native
 * MySQL-NULL-Ordnung stellt NULL-Datumswerte bei DESC ans Ende — identisch zur
 * frueheren "(last_modified IS NULL)"-Bedingung. Schritt 2 holt raw_json gezielt
 * per Primaerschluessel nach.
 */
function bcLoadLocalRecords(PDO $db, string $entity, int $limit): array
{
    $limit = max(1, $limit);
    $keyStmt = $db->prepare(
        "SELECT record_key FROM bc_records WHERE entity = :e
         ORDER BY last_modified DESC, record_key DESC LIMIT {$limit}"
    );
    $keyStmt->bindValue(':e', $entity);
    $keyStmt->execute();
    $keys = $keyStmt->fetchAll(PDO::FETCH_COLUMN);
    if (empty($keys)) return [];

    // raw_json gechunkt per PK laden (Reihenfolge aus Schritt 1 bewahren)
    $byKey = [];
    foreach (array_chunk($keys, 500) as $chunk) {
        $ph   = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $db->prepare("SELECT record_key, raw_json FROM bc_records WHERE entity = ? AND record_key IN ({$ph})");
        $stmt->execute(array_merge([$entity], $chunk));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $byKey[(string)$row['record_key']] = $row['raw_json'];
    }

    $out = [];
    foreach ($keys as $k) {
        $rec = json_decode((string)($byKey[(string)$k] ?? ''), true);
        if (is_array($rec)) $out[] = $rec;
    }
    return $out;
}

function bcLocalCount(PDO $db, string $entity): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM bc_records WHERE entity = :e");
    $stmt->execute([':e' => $entity]);
    return (int)$stmt->fetchColumn();
}

function bcLoadRecentChanges(PDO $db, string $entity, int $limit): array
{
    $stmt = $db->prepare(
        "SELECT record_key, change_type, sync_type, changed_by, changed_at, changes
         FROM bc_record_changes WHERE entity = :e ORDER BY id DESC LIMIT :lim"
    );
    $stmt->bindValue(':e', $entity);
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Speichert abgerufene Datensaetze, falls das Entity-Set konfiguriert ist. */
function bcPersistRecords(string $entitySet, array $records, array &$meta): void
{
    $conf = bcEntityConf($entitySet);
    if ($conf === null || empty($records)) return;
    try {
        $db = getDb();
        bcEnsureTables($db);
        $c = bcUpsertRecords($db, $entitySet, $records, $conf, 'manual');
        $meta['saved'] = $c['saved'];
    } catch (Throwable $e) {
        $meta['save_error'] = $e->getMessage();
    }
}

// ── "Alle Neue": Contacts seit dem letzten Abruf ─────────────────────────────

/**
 * Persistente Markierung des letzten Sync-Startzeitpunkts pro Entity (JSON-Datei,
 * analog zu data/*.json im Projekt). Daraus leitet "Alle Neue" ab, welche
 * Inserts zum letzten Abruf gehören.
 */
function bcNewStatePath(): string
{
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir . '/bc_new_state.json';
}
function bcReadNewState(): array
{
    $f = bcNewStatePath();
    if (!is_readable($f)) return [];
    $d = json_decode((string)@file_get_contents($f), true);
    return is_array($d) ? $d : [];
}
function bcMarkSyncStart(string $entity, string $startedAt): void
{
    $s = bcReadNewState();
    $s[$entity] = ['last_started_at' => $startedAt];
    @file_put_contents(bcNewStatePath(), json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}
function bcLastSyncStart(string $entity): ?string
{
    return bcReadNewState()[$entity]['last_started_at'] ?? null;
}

/**
 * Contacts, die seit dem letzten Abruf NEU dazukamen (change_type='insert' ab dem
 * Startzeitpunkt des letzten Syncs). Ohne erfassten Start (Altdaten): alle jemals
 * als 'insert' protokollierten Datensätze.
 * @return array{records:array, since:?string, tracked:bool}
 */
function bcLoadNewSinceLastSync(PDO $db, string $entity, int $limit): array
{
    $since  = bcLastSyncStart($entity);
    $params = [':e' => $entity];
    $where  = "c.entity = :e AND c.change_type = 'insert'";
    if ($since !== null) { $where .= " AND c.changed_at >= :since"; $params[':since'] = $since; }

    $sql = "SELECT r.raw_json
            FROM bc_record_changes c
            JOIN bc_records r ON r.entity = c.entity AND r.record_key = c.record_key
            WHERE {$where}
            GROUP BY r.entity, r.record_key, r.raw_json
            ORDER BY MAX(c.changed_at) DESC
            LIMIT " . max(1, $limit);
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) $stmt->bindValue($k, $v);
    $stmt->execute();

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $rec = json_decode((string)$json, true);
        if (is_array($rec)) $out[] = $rec;
    }
    return ['records' => $out, 'since' => $since, 'tracked' => $since !== null];
}

// ── Import BC-Contacts → user-Tabelle ────────────────────────────────────────

// bcMapContactToUser() liegt gemeinsam in bc_member_lookup.php (auch von
// bc_neue_mitglieder.php genutzt) und ist hier bereits per require_once verfügbar.

/**
 * Importiert markierte BC-Contacts (record_keys) in die user-Tabelle.
 * E-Mail bereits vorhanden → UPDATE der gemappten Felder; sonst INSERT mit
 * uid = kleinste freie Lücke (gleiche Logik wie index.php). Pro Datensatz
 * isoliert; ein Fehler bricht nicht den ganzen Lauf ab.
 *
 * @return array{inserted:int, updated:int, skipped:int, errors:array, details:array}
 */
function bcImportContactsToUsers(PDO $db, array $keys): array
{
    $keys = array_values(array_unique(array_filter(
        array_map(static fn($k) => trim((string)$k), $keys),
        static fn($k) => $k !== ''
    )));
    $empty = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [], 'details' => []];
    if (empty($keys)) return $empty;

    // Rohdaten der markierten Contacts laden (gechunkt)
    $records = [];
    foreach (array_chunk($keys, 500) as $chunk) {
        $ph   = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $db->prepare("SELECT record_key, raw_json FROM bc_records WHERE entity = 'contacts' AND record_key IN ({$ph})");
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rec = json_decode((string)$row['raw_json'], true);
            if (is_array($rec)) $records[(string)$row['record_key']] = $rec;
        }
    }

    // Nächste freie UID (kleinste Lücke) — identisch zu index.php handleCreate()
    $nextUid = static function () use ($db): int {
        $q = $db->query("SELECT MIN(uid) AS first_free FROM (SELECT 1 AS uid UNION SELECT uid + 1 FROM user) AS candidates WHERE uid NOT IN (SELECT uid FROM user)");
        return (int)($q->fetchColumn() ?: 1);
    };

    $sel     = $db->prepare("SELECT uid FROM user WHERE email = :e LIMIT 1");
    $selById = $db->prepare("SELECT uid FROM user WHERE id = :id LIMIT 1");
    $upd = $db->prepare(
        "UPDATE user SET id=:id, salutation=:salutation, firstname=:firstname, lastname=:lastname, name=:name,
            street=:street, zipcode=:zipcode, city=:city, country=:country, timestamp=:ts
         WHERE uid=:uid LIMIT 1"
    );

    $res = $empty;
    foreach ($keys as $k) {
        $rec = $records[$k] ?? null;
        if ($rec === null) {
            $res['skipped']++; $res['details'][] = ['key' => $k, 'action' => 'skip', 'reason' => 'Datensatz lokal nicht gefunden'];
            continue;
        }
        $m = bcMapContactToUser($rec);
        try {
            // user.id = BC-Contact-Nummer (no); Fallback auf den record_key, falls im
            // Datensatz kein 'no'-Feld liegt (record_key entspricht der no).
            $userId = $m['id'] ?? ($k !== '' ? $k : null);

            // Bestehenden user finden: per E-Mail (falls vorhanden), sonst per id (=no).
            // So lassen sich auch Datensätze OHNE E-Mail importieren und de-duplizieren.
            $existingUid = false;
            if (!empty($m['email'])) {
                $sel->execute([':e' => $m['email']]);
                $existingUid = $sel->fetchColumn();
            }
            if ($existingUid === false && $userId !== null) {
                $selById->execute([':id' => $userId]);
                $existingUid = $selById->fetchColumn();
            }

            if ($existingUid !== false) {
                $upd->execute([
                    ':id' => $userId, ':salutation' => $m['salutation'],
                    ':firstname' => $m['firstname'], ':lastname' => $m['lastname'], ':name' => $m['name'],
                    ':street' => $m['street'], ':zipcode' => $m['zipcode'], ':city' => $m['city'],
                    ':country' => $m['country'], ':ts' => date('Y-m-d H:i:s'), ':uid' => $existingUid,
                ]);
                $res['updated']++;
                $res['details'][] = ['key' => $k, 'action' => 'update', 'uid' => (int)$existingUid, 'email' => $m['email']];
            } else {
                $row = [
                    'uid'          => $nextUid(), 'id' => $userId, 'salutation' => $m['salutation'],
                    'firstname'    => $m['firstname'], 'lastname' => $m['lastname'], 'name' => $m['name'],
                    'email'        => $m['email'], 'userid' => $m['email'], 'username' => $m['email'],
                    'street'       => $m['street'], 'zipcode' => $m['zipcode'], 'city' => $m['city'], 'country' => $m['country'],
                    'status'       => 'ok', 'source' => 'BC Import', 'newsletter' => 0, 'protected_user' => 0,
                    'access_token' => 'fzertzfeertcfert', 'onetimetoken' => 'fzertzfeertcfert',
                    'timestamp'    => date('Y-m-d H:i:s'),
                ];
                $fields = array_keys($row);
                $ins = $db->prepare("INSERT INTO user (" . implode(',', $fields) . ") VALUES ("
                    . implode(',', array_map(static fn($f) => ":$f", $fields)) . ")");
                foreach ($row as $kk => $vv) $ins->bindValue(":$kk", $vv === '' ? null : $vv);
                $ins->execute();
                $res['inserted']++;
                $res['details'][] = ['key' => $k, 'action' => 'insert', 'uid' => $row['uid'], 'email' => $m['email']];
            }
        } catch (Throwable $e) {
            $res['errors'][] = ['key' => $k, 'error' => $e->getMessage()];
        }
    }
    return $res;
}

// ════════════════════════════════════════════════════════════════════════════
// MITGLIEDER-AUTOMATIK — BC-Contacts (Member-Flag) → user, delta-basiert per CRON
// ════════════════════════════════════════════════════════════════════════════

function bcMemberConfigFile(): string { return __DIR__ . '/data/bc_member_config.json'; }

/** Konfiguration der Mitglieder-Automatik (Feld, Truthy-Werte, Wasserzeichen, Token). */
function bcMemberConfig(): array
{
    $def = ['field' => '', 'truthy' => ['1', 'true', 'yes', 'ja', 'y'], 'watermark' => '', 'token' => '', 'last_run' => null];
    $cfg = $def;
    $f = bcMemberConfigFile();
    if (is_readable($f)) {
        $j = json_decode((string)@file_get_contents($f), true);
        if (is_array($j)) $cfg = array_merge($cfg, $j);
    }
    // .env-Override für das Feld hat Vorrang (BC_MEMBER_FIELD)
    if (env('BC_MEMBER_FIELD', '') !== '') $cfg['field'] = env('BC_MEMBER_FIELD', '');
    if (empty($cfg['truthy']) || !is_array($cfg['truthy'])) $cfg['truthy'] = $def['truthy'];
    if (trim((string)$cfg['token']) === '') { $cfg['token'] = bin2hex(random_bytes(16)); bcMemberSaveConfig($cfg); }
    return $cfg;
}

function bcMemberSaveConfig(array $cfg): bool
{
    $dir = dirname(bcMemberConfigFile());
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return (bool)@file_put_contents(
        bcMemberConfigFile(),
        json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

// ════════════════════════════════════════════════════════════════════════════
// MASCHINEN-API — Mitglieds-Prüfung (member_lookup) für den Spring-Boot-Adapter
// ════════════════════════════════════════════════════════════════════════════

/** Token aus "Authorization: Bearer …" oder ?token=/POST token lesen. */
function bcLookupBearer(): string
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) {
            if (strcasecmp((string)$k, 'Authorization') === 0) { $h = (string)$v; break; }
        }
    }
    if (stripos($h, 'Bearer ') === 0) return trim(substr($h, 7));
    return trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
}

/**
 * Kern der member_lookup-API: liest E-Mail/MemberID aus dem Request und delegiert
 * an den gemeinsamen Live-Nachschlag (bcmlLookup) — dieselbe Quelle, die auch die
 * übrigen Module als "erste Quelle" nutzen. Gibt immer ein Array zurück
 * (HTTP-Status bleibt 200).
 */
function bcMemberLookup(): array
{
    $email    = trim((string)($_GET['email'] ?? $_POST['email'] ?? ''));
    $memberId = trim((string)($_GET['memberId'] ?? $_POST['memberId'] ?? $_GET['member_id'] ?? $_POST['member_id'] ?? ''));

    // Fallback: JSON-Body (application/json)
    if ($email === '' && $memberId === '') {
        $body = (string)file_get_contents('php://input');
        if ($body !== '' && is_array($j = json_decode($body, true))) {
            $email    = trim((string)($j['email'] ?? ''));
            $memberId = trim((string)($j['memberId'] ?? $j['member_id'] ?? ''));
        }
    }
    require_once __DIR__.'/login_trace.php';
    require_once __DIR__.'/adapter_access.php';
    \Drupal\dhs_adapter\LoginTrace::begin($email, env('USER_LOG_DIR'), 'bc-lookup');
    \Drupal\dhs_adapter\LoginTrace::event('lookup.received');
    try {
        $result=adapterAccessMemberLookup(getDb(), $email, $memberId, 'bcmlLookup');
        \Drupal\dhs_adapter\LoginTrace::event('allowlist.checked', ['allowed'=>($result['source']??'')==='manual_allowlist']);
        \Drupal\dhs_adapter\LoginTrace::event('bc.result',array_intersect_key($result,array_flip(['ok','found','allowed'])));
        return $result;
    } catch (Throwable $e) {
        \Drupal\dhs_adapter\LoginTrace::event('lookup.failed',['exception'=>get_class($e)]);
        throw $e;
    }
}

/**
 * Detektor: scannt eine Stichprobe der contacts-raw_json und liefert boolean-artige
 * bzw. namentlich passende Felder (member/gob/gog) mit Trefferzahlen — damit sich
 * das Mitglieds-Flag ohne DB-Zugriff eindeutig identifizieren lässt.
 */
function bcDetectMemberFields(PDO $db, int $sample = 1500): array
{
    bcEnsureTables($db);
    $stmt = $db->prepare("SELECT raw_json FROM bc_records WHERE entity = 'contacts' ORDER BY fetched_at DESC LIMIT :lim");
    $stmt->bindValue(':lim', $sample, PDO::PARAM_INT);
    $stmt->execute();

    $truthySet = ['1', 'true', 'yes', 'ja', 'y', 'wahr', 'x'];
    $boolSet   = ['0', '1', 'true', 'false', 'yes', 'no', 'ja', 'nein', 'y', 'n', 'wahr', 'falsch'];
    $fields = [];
    $total  = 0;

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $rec = json_decode((string)$json, true);
        if (!is_array($rec)) continue;
        $total++;
        foreach ($rec as $k => $v) {
            $ks = (string)$k;
            if (is_array($v) || $ks === '' || str_starts_with($ks, '@')) continue;
            $sv = is_bool($v) ? ($v ? 'true' : 'false') : strtolower(trim((string)$v));
            $isBool  = is_bool($v) || in_array($sv, $boolSet, true);
            $nameHit = (bool)preg_match('/member|gob|gog/i', $ks);
            if (!$isBool && !$nameHit) continue;
            if (!isset($fields[$ks])) $fields[$ks] = ['field' => $ks, 'total' => 0, 'truthy' => 0, 'boolish' => 0, 'name_hit' => $nameHit, 'samples' => []];
            if ($sv !== '') $fields[$ks]['total']++;
            if ($isBool) $fields[$ks]['boolish']++;
            if ($v === true || in_array($sv, $truthySet, true)) $fields[$ks]['truthy']++;
            if ($sv !== '' && count($fields[$ks]['samples']) < 6 && !in_array($sv, $fields[$ks]['samples'], true)) $fields[$ks]['samples'][] = $sv;
        }
    }

    $out = [];
    foreach ($fields as $f) {
        $plausible = $f['name_hit'] || ($f['total'] > 0 && $f['boolish'] >= $f['total'] * 0.8 && $f['truthy'] > 0);
        if ($plausible) $out[] = $f;
    }
    usort($out, fn($a, $b) => ($b['name_hit'] <=> $a['name_hit']) ?: ($b['truthy'] <=> $a['truthy']));
    return ['sampled' => $total, 'candidates' => $out];
}

/**
 * Delta-basierter Lauf: findet contacts mit gesetztem Mitglieds-Flag, die seit dem
 * letzten Wasserzeichen (fetched_at) neu/aktualisiert wurden, und übernimmt sie per
 * bcImportContactsToUsers() in die user-Tabelle (Insert neu, Update bestehend).
 * Performant, weil nur der Delta-Ausschnitt betrachtet wird; idempotent (Upsert).
 *
 * @param bool $execute false = Trockenlauf (nur zählen/auflisten, kein Schreiben)
 */
function bcMemberSyncRun(PDO $db, bool $execute): array
{
    bcEnsureTables($db);
    $cfg   = bcMemberConfig();
    $field = trim((string)$cfg['field']);
    if ($field === '') {
        return ['ok' => false, 'error' => 'Kein Mitglieds-Feld konfiguriert — bitte Feld-Detektor ausführen und Feld wählen (oder BC_MEMBER_FIELD in .env setzen).'];
    }
    $truthy = $cfg['truthy'] ?: ['1', 'true', 'yes', 'ja', 'y'];
    $wm     = $cfg['watermark'] !== '' ? $cfg['watermark'] : '1970-01-01 00:00:00';
    // Klein halten, damit ein Lauf (auch der Cron über Apache) unter dem
    // proxy_fcgi-Read-Timeout bleibt. "more":true → Rest im nächsten Lauf.
    $batch  = max(50, (int)env('BC_MEMBER_BATCH', '500'));

    $path = '$."' . str_replace(['"', '\\'], '', $field) . '"';
    $ph   = implode(',', array_fill(0, count($truthy), '?'));
    $sql  = "SELECT record_key, fetched_at
             FROM bc_records
             WHERE entity = 'contacts' AND fetched_at >= ?
               AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(raw_json, ?))) IN ($ph)
             ORDER BY fetched_at ASC
             LIMIT " . (int)$batch;
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge([$wm, $path], array_map('strval', $truthy)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Abfrage fehlgeschlagen: ' . $e->getMessage()];
    }

    $keys = array_map(fn($r) => (string)$r['record_key'], $rows);
    $maxFetched = $wm;
    foreach ($rows as $r) if ((string)$r['fetched_at'] > $maxFetched) $maxFetched = (string)$r['fetched_at'];

    $summary = ['ok' => true, 'field' => $field, 'executed' => $execute, 'candidates' => count($keys),
                'watermark_from' => $wm, 'watermark_to' => $maxFetched, 'batch' => $batch, 'more' => count($keys) >= $batch];

    if (!$execute) {
        $summary['preview'] = array_slice($keys, 0, 25);
        return $summary;
    }

    if ($keys) {
        $imp = bcImportContactsToUsers($db, $keys);
        $summary['inserted']      = $imp['inserted'];
        $summary['updated']       = $imp['updated'];
        $summary['skipped']       = $imp['skipped'];
        $summary['errors']        = count($imp['errors']);
        $summary['error_samples'] = array_slice($imp['errors'], 0, 5);
        // Wasserzeichen fortschreiben: bei voller Batch auf max (Ties erneut prüfen, Upsert
        // ist idempotent), sonst 1 s weiter, damit im Leerlauf nicht dauernd re-importiert wird.
        $cfg['watermark'] = $summary['more'] ? $maxFetched : date('Y-m-d H:i:s', strtotime($maxFetched) + 1);
    }
    $cfg['last_run'] = ['at' => date('Y-m-d H:i:s')] + $summary;
    bcMemberSaveConfig($cfg);
    return $summary;
}

// ── Aktuelle Entity bestimmen ────────────────────────────────────────────────

$entity = (string)($_GET['entity'] ?? 'contacts');
if (bcEntityConf($entity) === null) $entity = 'contacts';
$conf      = bcEntityConf($entity);
$entityUrl = rawurlencode($entity);

bcDbg('==== PAGE START ==== entity=' . $entity . ' GET=' . json_encode($_GET, JSON_UNESCAPED_SLASHES));

// ── AJAX: schrittweiser Sync mit Fortschritt ─────────────────────────────────
if (($_GET['ajax'] ?? '') === 'sync') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');

    $phase = ($_GET['phase'] ?? 'step');
    $type  = in_array($_GET['type'] ?? '', ['full', 'delta'], true) ? $_GET['type'] : 'full';

    try {
        $db = getDb();
        bcEnsureTables($db);
        $config   = bcBuildConfig();
        $token    = bcGetAccessToken($config);
        $base     = rtrim($config['read_base'], '/');
        $timeouts = $config['timeouts'];
        // Pro-Seiten-Timeout im Sync. Dank maxpagesize=500 sind Seiten klein/schnell,
        // daher bewusst NIEDRIG halten, damit ein Poll nicht das Apache-proxy_fcgi-
        // Read-Timeout (AH01075) reißt. Bei Bedarf via BC_SYNC_TIMEOUT erhöhen.
        $timeouts['request'] = max(10, (int)env('BC_SYNC_TIMEOUT', '30'));
        $state    = bcGetSyncState($db, $entity);

        if ($phase === 'start') {
            $pendingLink = trim((string)($state['pending_next_link'] ?? ''));
            $pendingType = (string)($state['pending_sync_type'] ?? '');
            $restart = ($_GET['restart'] ?? '') === '1';
            if (!$restart && $pendingLink !== '') {
                if ($pendingType !== '' && $pendingType !== $type) {
                    echo json_encode([
                        'ok' => false,
                        'error' => 'Es ist bereits ein unterbrochener ' . ($pendingType === 'full' ? 'Vollabruf' : 'Deltaabruf') . ' vorhanden.',
                        'pending_type' => $pendingType,
                    ]);
                    exit;
                }
                echo json_encode([
                    'ok' => true,
                    'done' => false,
                    'resumed' => true,
                    'fetched' => (int)($state['pending_fetched'] ?? 0),
                    'inserted' => (int)($state['pending_inserted'] ?? 0),
                    'updated' => (int)($state['pending_updated'] ?? 0),
                    'unchanged' => (int)($state['pending_unchanged'] ?? 0),
                ]);
                exit;
            }
            if ($type === 'delta') {
                $cutoff = bcUpgradeLegacyCutoff($db, $entity, $conf, $state['last_modified_cutoff'] ?? null);
                if (empty($cutoff)) {
                    echo json_encode(['ok' => false, 'error' => 'Kein vorheriger Vollabruf — bitte zuerst Vollabruf ausfuehren.']);
                    exit;
                }
                $startUrl = $base . '/' . $entity . '?' . http_build_query([
                    '$filter' => $conf['modified'] . ' ' . bcModifiedFilterOperator($conf) . ' ' . bcModifiedFilterLiteral($conf, $cutoff),
                ]);
            } else {
                $startUrl = $base . '/' . $entity;
            }
            bcInitPending($db, $entity, $type, $startUrl, $state['last_modified_cutoff'] ?? null);
            bcMarkSyncStart($entity, date('Y-m-d H:i:s'));   // Grundlage für "Alle Neue"
            bcDbg("AJAX sync start: entity={$entity} type={$type}");
            echo json_encode(['ok' => true, 'done' => false, 'fetched' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0]);
            exit;
        }

        $p    = bcGetSyncState($db, $entity);
        $next = $p['pending_next_link'] ?? null;
        if (empty($next)) {
            echo json_encode([
                'ok' => true, 'done' => true,
                'fetched'   => (int)($p['pending_fetched'] ?? 0),
                'inserted'  => (int)($p['pending_inserted'] ?? 0),
                'updated'   => (int)($p['pending_updated'] ?? 0),
                'unchanged' => (int)($p['pending_unchanged'] ?? 0),
            ]);
            exit;
        }

        $type    = $p['pending_sync_type'] ?: $type;
        $fetched = (int)($p['pending_fetched'] ?? 0);
        $insN    = (int)($p['pending_inserted'] ?? 0);
        $updN    = (int)($p['pending_updated'] ?? 0);
        $uncN    = (int)($p['pending_unchanged'] ?? 0);
        $maxDate = $p['pending_cutoff'] ?: null;

        // Pro AJAX-Step zeitlich begrenzen, damit das PHP-Zeitlimit nicht überläuft,
        // auch wenn einzelne Seiten langsam sind — das Frontend pollt den nächsten Step.
        $prefer = bcSyncPreferHeaders();   // kleine Seiten via odata.maxpagesize
        $budget = 4000; $processed = 0;
        $stepStart = time(); $stepSoftLimit = max(5, (int)env('BC_SYNC_STEP_SECONDS', '20'));
        while ($next !== null && $processed < $budget && (time() - $stepStart) < $stepSoftLimit) {
            $res = bcHttpGet($next, $token, $timeouts, $prefer);
            bcGuardHttp($res, $entity);
            $data  = json_decode($res['responseBody'], true);
            $batch = $data['value'] ?? [];
            $next  = $data['@odata.nextLink'] ?? null;
            unset($res, $data);
            $batch = bcFilterMembersOnly($entity, $batch, $conf, $base, $token, $timeouts, $db);
            if (!empty($batch)) {
                $c = bcUpsertRecords($db, $entity, $batch, $conf, $type);
                $insN += $c['inserted']; $updN += $c['updated']; $uncN += $c['unchanged'];
                $fetched   += count($batch);
                $processed += count($batch);
                $d = bcMaxModifiedDate($batch, $conf['modified'], $conf);
                if ($d !== null && ($maxDate === null || $d > $maxDate)) $maxDate = $d;
            }
            bcUpdatePending($db, $entity, $next, $fetched, $insN, $updN, $uncN, $maxDate);
            unset($batch);
        }

        bcUpdatePending($db, $entity, $next, $fetched, $insN, $updN, $uncN, $maxDate);

        $done = ($next === null);
        if ($done) {
            $cutoffToStore = $maxDate ?? ($state['last_modified_cutoff'] ?? date('Y-m-d'));
            bcSetSyncState($db, $entity, $type, $cutoffToStore);
            bcClearPending($db, $entity);
            bcDbg("AJAX sync done: entity={$entity} fetched={$fetched}");
            // Street Directories: address_postal_codes/address_streets NICHT hier
            // automatisch nachziehen (voller Scan würde diese Sync-Step-Antwort
            // selbst wieder ans Zeitlimit bringen → 503). Stattdessen manuell per
            // Batch-Polling in address_streets.php ("Jetzt aus BC synchronisieren").
        }
        echo json_encode(['ok' => true, 'done' => $done, 'fetched' => $fetched, 'inserted' => $insN, 'updated' => $updN, 'unchanged' => $uncN]);
        exit;
    } catch (Throwable $e) {
        bcDbg('AJAX sync EXCEPTION: ' . $e->getMessage());
        // JSON_INVALID_UTF8_SUBSTITUTE: BC-Fehlertexte können ungültiges UTF-8 enthalten
        // (z.B. durch Abschneiden) → sonst liefert json_encode '' und der Client wirft
        // "SyntaxError: The string did not match the expected pattern".
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE)
            ?: '{"ok":false,"error":"Unbekannter Fehler (Antwort nicht darstellbar)."}';
        exit;
    }
}

// ── AJAX: Google Address Validation (Adressprüfung im Datensatzcheck) ─────────
if (($_GET['ajax'] ?? '') === 'validate_address') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $apiKey = addrApiKey();
        if ($apiKey === '') {
            throw new RuntimeException('Kein Google-API-Schluessel konfiguriert — bitte GOOGLE_ADDRESS_VALIDATION_KEY in der .env setzen.');
        }
        $in = [
            'address'    => trim((string)($_POST['address']  ?? '')),
            'address2'   => trim((string)($_POST['address2'] ?? '')),
            'postCode'   => trim((string)($_POST['postCode'] ?? '')),
            'city'       => trim((string)($_POST['city']     ?? '')),
            'regionCode' => trim((string)($_POST['regionCode'] ?? '')),
        ];
        if ($in['address'] === '' && $in['city'] === '' && $in['postCode'] === '') {
            throw new RuntimeException('Keine Adressdaten im Datensatz vorhanden.');
        }
        echo addrJsonEncode(validateAddressGoogle($apiKey, $in, addrTimeouts()));
    } catch (Throwable $e) {
        echo addrJsonEncode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Straßenverzeichnis-Lookup (PLZ ↔ Stadt ↔ Straßen) ───────────────────
if (($_GET['ajax'] ?? '') === 'streetdir') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        require_once __DIR__ . '/streetdir.php';
        $db   = getDb();
        $mode = (string)($_GET['mode'] ?? '');
        $q    = trim((string)($_GET['q'] ?? ''));
        $payload = match ($mode) {
            'city'    => ['cities'  => streetdirCitiesForPlz($db, $q)],
            'streets' => ['streets' => streetdirStreetsForPlz($db, $q)],
            'plz'     => ['plz'     => streetdirPlzForCity($db, $q)],
            default   => throw new RuntimeException('Unbekannter mode — erlaubt: city | streets | plz.'),
        };
        echo json_encode(['ok' => true] + $payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ── AJAX: markierte BC-Contacts in die user-Tabelle importieren ──────────────
if (($_GET['ajax'] ?? '') === 'import_users') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(120);
    try {
        if (!verifyCsrf()) throw new RuntimeException('Ungültiges CSRF-Token — bitte Seite neu laden.');
        if ($entity !== 'contacts') throw new RuntimeException('Import ist nur für Contacts möglich.');
        $keys = json_decode((string)($_POST['keys'] ?? '[]'), true);
        if (!is_array($keys) || empty($keys)) throw new RuntimeException('Keine Datensätze markiert.');
        $imp = bcImportContactsToUsers(getDb(), $keys);
        bcDbg('IMPORT users: ' . json_encode($imp));
        echo json_encode(['ok' => true] + $imp, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        bcDbg('IMPORT EXCEPTION: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ── AJAX: Mitglieds-Feld erkennen (Detektor) ─────────────────────────────────
if (($_GET['ajax'] ?? '') === 'member_fields') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(120);
    try {
        echo json_encode(['ok' => true] + bcDetectMemberFields(getDb()) + ['config' => bcMemberConfig()],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ── AJAX: Mitglieds-Feld / Truthy-Werte speichern ────────────────────────────
if (($_GET['ajax'] ?? '') === 'member_save') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!verifyCsrf()) throw new RuntimeException('Ungültiges CSRF-Token — bitte Seite neu laden.');
        $cfg = bcMemberConfig();
        $cfg['field'] = trim((string)($_POST['field'] ?? ''));
        $tv = trim((string)($_POST['truthy'] ?? ''));
        if ($tv !== '') {
            $vals = array_values(array_filter(array_map(fn($s) => strtolower(trim($s)), explode(',', $tv)), fn($s) => $s !== ''));
            if ($vals) $cfg['truthy'] = $vals;
        }
        bcMemberSaveConfig($cfg);
        echo json_encode(['ok' => true, 'field' => $cfg['field'], 'truthy' => $cfg['truthy']], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ── AJAX: Mitglieder-Übernahme manuell auslösen (Trockenlauf oder scharf) ─────
if (($_GET['ajax'] ?? '') === 'member_run') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');
    try {
        if (!verifyCsrf()) throw new RuntimeException('Ungültiges CSRF-Token — bitte Seite neu laden.');
        $dry = (($_POST['dry'] ?? '') === '1');
        echo json_encode(bcMemberSyncRun(getDb(), !$dry), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ── Request-Parameter (Erweiterte API-Abfrage) ───────────────────────────────

// Suche IMMER nur in der aktuell gewählten Entität (kein freies Entity-Set mehr).
$entitySet = $entity;
$top     = max(1, (int)($_GET['top'] ?? BC_DEFAULT_TOP));
$all     = (($_GET['all'] ?? '') === '1');

// Such-Felder (email / firstname / surname / id) → OData-$filter der gewählten Entität
$searchDefs = bcSearchFields($conf);
$search     = [];
foreach ($searchDefs as $sk => $sd) $search[$sk] = trim((string)($_GET['q_' . $sk] ?? ''));
$filter  = bcBuildSearchFilter($searchDefs, $search);
$select  = '';   // feste Spaltenwahl der Entität (kein freies $select mehr)
$orderby = '';
$mode    = in_array($_GET['mode'] ?? '', ['table', 'keys', 'raw', 'sets'], true) ? $_GET['mode'] : 'table';
$export  = (($_GET['export'] ?? '') === 'csv');
$run     = isset($_GET['run']) || $export || $mode === 'sets';

$result = null;
$error  = null;
$meta   = ['environment' => '', 'url' => '', 'count' => null, 'pages' => null,
           'truncated' => false, 'saved' => null, 'save_error' => null];

if ($run) {
    try {
        $config   = bcBuildConfig();
        $token    = bcGetAccessToken($config);
        $base     = rtrim($config['read_base'], '/');
        $timeouts = $config['timeouts'];
        $meta['environment'] = bcExtractEnvironment($base);

        if ($mode === 'sets') {
            $result = ['type' => 'sets', 'sets' => bcListEntitySets($base, $token, $timeouts)];
        } else {
            $query = [];
            if (!$all)            $query['$top']     = $top;
            if ($filter  !== '')  $query['$filter']  = $filter;
            if ($select  !== '')  $query['$select']  = $select;
            if ($orderby !== '')  $query['$orderby'] = $orderby;

            $url = $base . '/' . ltrim($entitySet, '/') . ($query ? ('?' . http_build_query($query)) : '');
            $meta['url'] = $url;

            // Explorer = nur die erste Seite (zur Inspektion). Grosse Vollabrufe
            // laufen ueber den Sync (Streaming + Fortschritt), nicht hier.
            $records = bcFetchSinglePage($url, $token, $timeouts, $entitySet);
            // Members: gobMember lebt nur am Contact → nach dem Abruf nachfiltern
            // (dadurch kann die Trefferzahl unter $top liegen).
            $records = bcFilterMembersOnly($entitySet, $records, $conf, $base, $token, $timeouts);

            if ($export) {
                if (empty($records)) {
                    $error = 'Keine Daten zum Export gefunden — Filter/Entity-Set pruefen.';
                } else {
                    bcPersistRecords($entitySet, $records, $meta);
                    bcStreamCsv($records, $entitySet);
                }
            } elseif ($mode === 'raw') {
                $res  = bcHttpGet($url, $token, $timeouts);
                bcGuardHttp($res, $entitySet);
                $data = json_decode($res['responseBody'], true);
                if (is_array($data)) {
                    $data['value'] = bcFilterMembersOnly($entitySet, $data['value'] ?? [], $conf, $base, $token, $timeouts);
                }
                bcPersistRecords($entitySet, $data['value'] ?? [], $meta);
                $result = ['type' => 'raw', 'json' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
            } else {
                $meta['count'] = count($records);
                bcPersistRecords($entitySet, $records, $meta);
                if ($mode === 'keys') {
                    $result = ['type' => 'keys', 'keys' => $records ? array_keys($records[0]) : []];
                } else {
                    $cols = bcDisplayColumns(bcEntityConf($entitySet), $records);
                    if (count($records) > BC_MAX_RENDER_ROWS) { $records = array_slice($records, 0, BC_MAX_RENDER_ROWS); $meta['truncated'] = true; }
                    $result = ['type' => 'table', 'records' => $records, 'columns' => $cols];
                }
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// ── Sync-Fallback (ohne JS) + lokale Ansicht + Historie ──────────────────────

$sync       = in_array($_GET['sync'] ?? '', ['full', 'delta'], true) ? $_GET['sync'] : '';
$syncResult = null;
$syncState  = null;
$localCount = 0;

bcDbg('post-run: getDb + ensureTables …');
try {
    $db = getDb();
    bcEnsureTables($db);
    $syncState  = bcGetSyncState($db, $entity);
    $localCount = bcLocalCount($db, $entity);
    bcDbg("  ok, localCount={$localCount}");
} catch (Throwable $e) {
    bcDbg('  EXCEPTION: ' . $e->getMessage());
    if ($error === null) $error = 'DB nicht verfuegbar: ' . $e->getMessage();
}

if ($sync !== '' && $error === null) {
    // No-JS-Fallback: seitenweise streamen (speicherschonend). Schreibpfad ueber
    // viele Seiten → hier die moderaten Basislimits gezielt anheben.
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');
    bcDbg("SYNC (fallback) start: entity={$entity} type={$sync}");
    bcMarkSyncStart($entity, date('Y-m-d H:i:s'));   // Grundlage für "Alle Neue"
    try {
        $config   = bcBuildConfig();
        $token    = bcGetAccessToken($config);
        $base     = rtrim($config['read_base'], '/');
        $timeouts = $config['timeouts'];
        // Wie im AJAX-Sync: niedriges Pro-Seiten-Timeout (kleine Seiten via maxpagesize).
        $timeouts['request'] = max(10, (int)env('BC_SYNC_TIMEOUT', '30'));
        $db       = getDb();

        $filterStr = '';
        if ($sync === 'delta') {
            $cutoff = bcUpgradeLegacyCutoff($db, $entity, $conf, $syncState['last_modified_cutoff'] ?? null);
            if (empty($cutoff)) throw new RuntimeException('Kein vorheriger Vollabruf — bitte zuerst Vollabruf ausfuehren.');
            $filterStr = $conf['modified'] . ' ' . bcModifiedFilterOperator($conf) . ' ' . bcModifiedFilterLiteral($conf, $cutoff);
        }
        $url  = $base . '/' . $entity . ($filterStr !== '' ? ('?' . http_build_query(['$filter' => $filterStr])) : '');
        $prefer = bcSyncPreferHeaders();   // kleine Seiten via odata.maxpagesize
        $next = $url; $pages = 0; $fetched = 0; $maxDate = $syncState['last_modified_cutoff'] ?? null;
        $counts = ['saved' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        do {
            $res = bcHttpGet($next, $token, $timeouts, $prefer);
            bcGuardHttp($res, $entity);
            $data  = json_decode($res['responseBody'], true);
            $batch = $data['value'] ?? [];
            $next  = $data['@odata.nextLink'] ?? null;
            unset($res, $data);
            $batch = bcFilterMembersOnly($entity, $batch, $conf, $base, $token, $timeouts, $db);
            if (!empty($batch)) {
                $c = bcUpsertRecords($db, $entity, $batch, $conf, $sync);
                foreach ($counts as $kk => $_) $counts[$kk] += $c[$kk];
                $fetched += count($batch);
                $d = bcMaxModifiedDate($batch, $conf['modified'], $conf);
                if ($d !== null && ($maxDate === null || $d > $maxDate)) $maxDate = $d;
            }
            unset($batch);
            $pages++;
            if ($pages >= 1000) break;
        } while ($next !== null);

        if ($maxDate === null) $maxDate = date('Y-m-d');
        bcSetSyncState($db, $entity, $sync, $maxDate);
        $syncState  = bcGetSyncState($db, $entity);
        $localCount = bcLocalCount($db, $entity);
        $syncResult = ['type' => $sync, 'counts' => $counts, 'fetched' => $fetched, 'pages' => $pages, 'filter' => $filterStr];
        bcDbg('SYNC (fallback) done');
    } catch (Throwable $e) {
        bcDbg('SYNC (fallback) EXCEPTION: ' . $e->getMessage());
        $error = $e->getMessage();
    }
}

// "Alle Neue": nur die seit dem letzten Abruf neu hinzugekommenen Contacts
$onlyNew = (($_GET['new'] ?? '') === '1');
$newInfo = null;

// Hauptansicht: lokale Datensaetze (sortiert) — ausser bei aktiver API-Abfrage
$showLocal = !$run;
if ($showLocal && $result === null) {
    bcDbg('loadLocal …' . ($onlyNew ? ' (only new)' : ''));
    try {
        $db = getDb();
        if ($onlyNew) {
            $new   = bcLoadNewSinceLastSync($db, $entity, BC_MAX_RENDER_ROWS);
            $local = $new['records'];
            $newInfo = ['since' => $new['since'], 'tracked' => $new['tracked'], 'count' => count($local)];
            if (count($local) >= BC_MAX_RENDER_ROWS) $meta['truncated'] = true;
            $result = ['type' => 'table', 'records' => $local, 'columns' => bcDisplayColumns($conf, $local), 'source' => 'new'];
        } else {
            $local = bcLoadLocalRecords($db, $entity, BC_MAX_RENDER_ROWS);
            if (count($local) >= BC_MAX_RENDER_ROWS) $meta['truncated'] = true;
            $result = ['type' => 'table', 'records' => $local, 'columns' => bcDisplayColumns($conf, $local), 'source' => 'local'];
        }
        bcDbg('  loadLocal ok: ' . count($local));
    } catch (Throwable $e) {
        bcDbg('  loadLocal EXCEPTION: ' . $e->getMessage());
        if ($error === null) $error = $e->getMessage();
    }
}

$recentChanges = [];
try {
    $recentChanges = bcLoadRecentChanges(getDb(), $entity, 50);
} catch (Throwable $e) { /* optional */ }

$hasCutoff = !empty($syncState['last_modified_cutoff']);

// Import in user-Tabelle nur für Contacts (Mapping ist contact-spezifisch)
$bcImportable = ($entity === 'contacts');

$csvParams = ['entity' => $entity, 'top' => $top, 'all' => $all ? '1' : '', 'run' => '1', 'export' => 'csv'];
foreach ($search as $sk => $sv) if ($sv !== '') $csvParams['q_' . $sk] = $sv;
$csvQuery = http_build_query($csvParams);

bcDbg('vor Render …');

// ── Ausgabe ──────────────────────────────────────────────────────────────────

layoutStart('BC · ' . $conf['label'], 'bc_contacts', 'bc');
?>
<style>
    .bc-meta code { font-size: .8rem; word-break: break-all; }
    .bc-table-wrap { overflow-x: auto; max-height: 70vh; }
    .bc-table-wrap table { font-size: .8rem; white-space: nowrap; }
    .bc-table-wrap td { max-width: 320px; overflow: hidden; text-overflow: ellipsis; }
    .bc-raw { max-height: 70vh; overflow: auto; background: #1e1e1e; color: #d4d4d4;
              padding: 1rem; border-radius: 8px; font-size: .78rem; }
    .bc-key-chip { cursor: pointer; }
    .bc-key-chip:hover { background: var(--bs-primary, #0d6efd); color: #fff; }
</style>

<div class="d-flex align-items-center justify-content-between mb-3">
    <h4 class="mb-0"><i class="bi <?= e($conf['icon']) ?> me-2"></i>BC · <?= e($conf['label']) ?></h4>
    <a class="btn btn-sm btn-outline-secondary" href="bc_contacts.php?entity=<?= $entityUrl ?>&amp;mode=sets&amp;run=1"
       title="Alle verfuegbaren Entity-Sets der API auflisten">
        <i class="bi bi-list-columns-reverse me-1"></i>Entity-Sets auflisten
    </a>
</div>

<!-- Entity-Umschalter -->
<ul class="nav nav-pills mb-3 flex-wrap gap-1">
    <?php foreach (bcEntities() as $k => $c): ?>
        <li class="nav-item">
            <a class="nav-link <?= $k === $entity ? 'active' : '' ?>" href="bc_contacts.php?entity=<?= rawurlencode($k) ?>">
                <i class="bi <?= e($c['icon']) ?> me-1"></i><?= e($c['label']) ?>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<?php if ($entity === 'streetdirectories'): ?>
<div class="card mb-3 border-primary">
    <div class="card-header bg-white"><i class="bi bi-signpost-2 me-1"></i>Verzeichnis-Lookup — PLZ &harr; Stadt &harr; Straßen</div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label small fw-semibold">PLZ &rarr; Stadt</label>
                <div class="input-group input-group-sm">
                    <input type="text" class="form-control" id="sdPlzCity" placeholder="z. B. 60311" inputmode="numeric">
                    <button class="btn btn-outline-primary" id="sdPlzCityBtn" type="button"><i class="bi bi-search"></i></button>
                </div>
                <div class="mt-2" id="sdPlzCityRes" style="font-size:.85rem;"></div>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-semibold">PLZ &rarr; Straßen</label>
                <div class="input-group input-group-sm">
                    <input type="text" class="form-control" id="sdPlzStreets" placeholder="z. B. 60311" inputmode="numeric">
                    <button class="btn btn-outline-primary" id="sdPlzStreetsBtn" type="button"><i class="bi bi-search"></i></button>
                </div>
                <div class="mt-2" id="sdPlzStreetsRes" style="font-size:.85rem;max-height:240px;overflow:auto;"></div>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-semibold">Stadt &rarr; PLZ</label>
                <div class="input-group input-group-sm">
                    <input type="text" class="form-control" id="sdCityPlz" placeholder="z. B. Frankfurt am Main">
                    <button class="btn btn-outline-primary" id="sdCityPlzBtn" type="button"><i class="bi bi-search"></i></button>
                </div>
                <div class="mt-2" id="sdCityPlzRes" style="font-size:.85rem;max-height:240px;overflow:auto;"></div>
            </div>
        </div>
        <div class="form-text mt-2">
            <i class="bi bi-info-circle me-1"></i>Datenbasis: lokale Streetdirectories (Vollabruf nötig).
            „Stadt &rarr; PLZ" benötigt den <a href="bc_contacts.php?build_index=1">Suchindex</a>.
            JSON-API: <code>bc_contacts.php?ajax=streetdir&amp;mode=city|streets|plz&amp;q=…</code>
        </div>
    </div>
</div>
<script>
(function () {
    function esc(s) { const d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; }
    function badges(arr, empty) {
        if (!arr || !arr.length) return '<span class="text-muted">' + empty + '</span>';
        return arr.map(x => '<span class="badge text-bg-light border me-1 mb-1" style="font-weight:500;">' + esc(x) + '</span>').join('');
    }
    function wire(mode, inputId, render) {
        const inp = document.getElementById(inputId);
        const btn = document.getElementById(inputId + 'Btn');
        const res = document.getElementById(inputId + 'Res');
        if (!inp || !btn || !res) return;
        function go() {
            const q = inp.value.trim();
            if (!q) { res.innerHTML = ''; return; }
            res.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
            fetch('bc_contacts.php?ajax=streetdir&mode=' + mode + '&q=' + encodeURIComponent(q))
                .then(r => r.json())
                .then(d => {
                    if (!d.ok) { res.innerHTML = '<span class="text-danger">' + esc(d.error || 'Fehler') + '</span>'; return; }
                    res.innerHTML = render(d);
                })
                .catch(e => { res.innerHTML = '<span class="text-danger">' + esc(String(e)) + '</span>'; });
        }
        btn.addEventListener('click', go);
        inp.addEventListener('keydown', ev => { if (ev.key === 'Enter') { ev.preventDefault(); go(); } });
    }
    wire('city', 'sdPlzCity', d => badges(d.cities, 'Keine Stadt gefunden'));
    wire('streets', 'sdPlzStreets', d => badges(d.streets, 'Keine Straßen gefunden')
        + ((d.streets && d.streets.length) ? '<div class="text-muted mt-1">' + d.streets.length + ' Straße(n)</div>' : ''));
    wire('plz', 'sdCityPlz', d => badges(d.plz, 'Keine PLZ gefunden'));
})();
</script>
<?php endif; ?>

<?php if ($syncResult !== null): ?>
    <div class="alert alert-success">
        <i class="bi bi-check-circle me-1"></i>
        <strong><?= $syncResult['type'] === 'full' ? 'Vollabruf' : 'Deltaabruf' ?></strong> abgeschlossen:
        <?= (int)$syncResult['fetched'] ?> abgerufen (<?= (int)$syncResult['pages'] ?> Seite(n)) —
        <?= (int)$syncResult['counts']['inserted'] ?> neu,
        <?= (int)$syncResult['counts']['updated'] ?> aktualisiert,
        <?= (int)$syncResult['counts']['unchanged'] ?> unveraendert.
    </div>
<?php endif; ?>

<div class="card mb-3 border-info">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <span><i class="bi bi-arrow-repeat me-1"></i>Synchronisation — <?= e($conf['label']) ?></span>
        <span class="badge text-bg-light border"><?= (int)$localCount ?> lokal</span>
    </div>
    <div class="card-body">
        <?php $pendingSync = !empty($syncState['pending_next_link']); ?>
        <?php if ($pendingSync): ?>
            <div class="alert alert-warning py-2 small">
                <i class="bi bi-pause-circle me-1"></i>
                Unterbrochener <?= ($syncState['pending_sync_type'] ?? '') === 'delta' ? 'Deltaabruf' : 'Vollabruf' ?>
                vom <?= e($syncState['pending_started_at'] ?? 'unbekannten Zeitpunkt') ?>:
                <?= (int)($syncState['pending_fetched'] ?? 0) ?> Datensätze sind bereits gespeichert.
            </div>
        <?php endif; ?>
        <div class="d-flex flex-wrap gap-2 mb-3">
            <a class="btn btn-primary" data-bc-sync="full" data-bc-entity="<?= e($entity) ?>"
               href="bc_contacts.php?entity=<?= $entityUrl ?>&amp;sync=full">
                <i class="bi <?= $pendingSync && ($syncState['pending_sync_type'] ?? '') === 'full' ? 'bi-play-fill' : 'bi-cloud-download' ?> me-1"></i>
                <?= $pendingSync && ($syncState['pending_sync_type'] ?? '') === 'full' ? 'Vollabruf fortsetzen' : 'Vollabruf (alle Daten)' ?>
            </a>
            <?php if ($pendingSync): ?>
                <button class="btn btn-outline-danger" type="button"
                        data-bc-sync-restart="<?= e((string)($syncState['pending_sync_type'] ?? 'full')) ?>"
                        data-bc-entity="<?= e($entity) ?>">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>Neu beginnen
                </button>
            <?php endif; ?>
            <?php if ($hasCutoff): ?>
                <a class="btn btn-outline-primary" data-bc-sync="delta" data-bc-entity="<?= e($entity) ?>"
                   href="bc_contacts.php?entity=<?= $entityUrl ?>&amp;sync=delta">
                    <i class="bi bi-arrow-down-up me-1"></i>Deltaabruf
                </a>
            <?php else: ?>
                <button class="btn btn-outline-primary" type="button" disabled title="Erst nach einem Vollabruf moeglich">
                    <i class="bi bi-arrow-down-up me-1"></i>Deltaabruf
                </button>
            <?php endif; ?>
            <?php if ($entity === 'contacts'): ?>
                <a class="btn btn-outline-secondary ms-auto"
                   href="bc_contacts.php?build_index=1"
                   title="Indizierte Such-Spalten (c_email/c_postcode) einmalig aufbauen — beschleunigt die Mitglieder-Zuordnung"
                   onclick="return confirm('Suchindex jetzt aufbauen? Das ALTER TABLE sperrt die Tabelle kurz — am besten zu einer ruhigen Zeit.');">
                    <i class="bi bi-lightning-charge me-1"></i>Suchindex aufbauen
                </a>
            <?php endif; ?>
        </div>
        <div class="row g-2 small text-muted">
            <div class="col-md-3"><i class="bi bi-clock-history me-1"></i>Letzter Abruf:<br>
                <strong class="text-body"><?= e($syncState['last_sync_at'] ?? '—') ?></strong></div>
            <div class="col-md-3"><i class="bi bi-cloud-download me-1"></i>Letzter Vollabruf:<br>
                <strong class="text-body"><?= e($syncState['last_full_sync_at'] ?? '—') ?></strong></div>
            <div class="col-md-3"><i class="bi bi-arrow-down-up me-1"></i>Letzter Deltaabruf:<br>
                <strong class="text-body"><?= e($syncState['last_delta_sync_at'] ?? '—') ?></strong></div>
            <div class="col-md-3"><i class="bi bi-calendar-check me-1"></i>Delta-Stichtag (<?= e($conf['modified']) ?> ≥):<br>
                <strong class="text-body"><?= e($syncState['last_modified_cutoff'] ?? '—') ?></strong></div>
        </div>
        <?php if (!$hasCutoff): ?>
            <div class="form-text mt-2"><i class="bi bi-info-circle me-1"></i>Noch kein Vollabruf erfolgt — bitte zuerst <strong>Vollabruf</strong> starten.</div>
        <?php endif; ?>

        <!-- Fortschritts-Modal -->
        <div class="modal fade" id="bcSyncModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header"><h5 class="modal-title"><i class="bi bi-arrow-repeat me-1"></i><span id="bcSyncTitle">Synchronisation</span></h5></div>
                    <div class="modal-body">
                        <div class="progress mb-3" style="height:1.3rem">
                            <div id="bcSyncBar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width:100%">läuft …</div>
                        </div>
                        <div class="row text-center g-2">
                            <div class="col"><div class="fs-5 fw-bold" id="bcSyncFetched">0</div><div class="small text-muted">abgerufen</div></div>
                            <div class="col"><div class="fs-5 fw-bold text-success" id="bcSyncIns">0</div><div class="small text-muted">neu</div></div>
                            <div class="col"><div class="fs-5 fw-bold text-warning" id="bcSyncUpd">0</div><div class="small text-muted">aktualisiert</div></div>
                            <div class="col"><div class="fs-5 fw-bold text-secondary" id="bcSyncUnc">0</div><div class="small text-muted">unveraendert</div></div>
                        </div>
                        <div id="bcSyncMsg" class="small text-muted mt-3">Starte …</div>
                        <div id="bcSyncErr" class="alert alert-danger mt-3 d-none"></div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-secondary d-none" id="bcSyncClose" data-bs-dismiss="modal">Schliessen</button></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($entity === 'contacts'):
    $mCfg   = bcMemberConfig();
    $mField = (string)$mCfg['field'];
    $mCron  = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'adapter.herzstiftung.de') . '/bc_contacts.php?action=member_sync&token=' . rawurlencode((string)$mCfg['token']);
    $mLast  = $mCfg['last_run'] ?? null;
?>
<div class="card mb-3 border-success" id="bcMemberCard">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <span><i class="bi bi-people-fill me-1"></i>Mitglieder-Automatik — BC-Contacts &rarr; user</span>
        <span class="badge text-bg-light border">Feld: <code id="bcMemField"><?= $mField !== '' ? e($mField) : '— nicht gesetzt —' ?></code></span>
    </div>
    <div class="card-body">
        <p class="small text-muted mb-2">
            Überträgt Contacts mit gesetztem Mitglieds-Flag <strong>delta-basiert</strong> (nur seit dem letzten Lauf geänderte)
            in die <code>user</code>-Tabelle — neue anlegen, bestehende aktualisieren. Das Flag wird per Detektor read-only erkannt.
        </p>
        <div class="row g-2 align-items-end mb-2">
            <div class="col-md-4">
                <label class="form-label small mb-1">Mitglieds-Feld (raw_json)</label>
                <input type="text" class="form-control form-control-sm" id="bcMemFieldInput" value="<?= e($mField) ?>" placeholder="z. B. isGobMember">
            </div>
            <div class="col-md-4">
                <label class="form-label small mb-1">Truthy-Werte (Komma)</label>
                <input type="text" class="form-control form-control-sm" id="bcMemTruthy" value="<?= e(implode(',', $mCfg['truthy'])) ?>">
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button class="btn btn-sm btn-outline-primary" id="bcMemDetect" type="button"><i class="bi bi-search me-1"></i>Feld erkennen</button>
                <button class="btn btn-sm btn-outline-secondary" id="bcMemSave" type="button"><i class="bi bi-save me-1"></i>Speichern</button>
            </div>
        </div>
        <div id="bcMemDetectResult" class="small mb-2"></div>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <button class="btn btn-sm btn-outline-success" id="bcMemDry" type="button"><i class="bi bi-eye me-1"></i>Trockenlauf</button>
            <button class="btn btn-sm btn-success" id="bcMemRun" type="button"><i class="bi bi-play-fill me-1"></i>Jetzt übernehmen</button>
            <span id="bcMemRunResult" class="small text-muted"></span>
        </div>
        <div class="row g-2 mt-2 small">
            <div class="col-md-8">
                <label class="form-label small mb-1">Täglicher Cron (ohne Login — Token geheim halten)</label>
                <input type="text" class="form-control form-control-sm" readonly onclick="this.select()" value="<?= e($mCron) ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label small mb-1">Letzter Lauf</label>
                <div class="text-muted"><?php if ($mLast): ?><?= e((string)($mLast['at'] ?? '')) ?> · <?= (int)($mLast['inserted'] ?? 0) ?> neu, <?= (int)($mLast['updated'] ?? 0) ?> akt.<?php else: ?>—<?php endif; ?></div>
            </div>
        </div>
        <input type="hidden" id="bcMemCsrf" value="<?= e(csrfToken()) ?>">
    </div>
</div>
<script>
(function(){
    var card=document.getElementById('bcMemberCard'); if(!card) return;
    function esc(s){var d=document.createElement('div');d.textContent=(s==null?'':String(s));return d.innerHTML;}
    function post(url,data){var b=new URLSearchParams(data);b.set('csrf_token',document.getElementById('bcMemCsrf').value);
        return fetch(url,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:b}).then(r=>r.json());}
    document.getElementById('bcMemDetect').addEventListener('click',function(){
        var box=document.getElementById('bcMemDetectResult');
        box.innerHTML='<span class="spinner-border spinner-border-sm"></span> Scanne contacts …';
        fetch('bc_contacts.php?ajax=member_fields&entity=contacts').then(r=>r.json()).then(function(d){
            if(!d.ok){box.innerHTML='<span class="text-danger">'+esc(d.error||'Fehler')+'</span>';return;}
            if(!d.candidates||!d.candidates.length){box.innerHTML='<span class="text-muted">Keine passenden Felder in der Stichprobe ('+d.sampled+') gefunden.</span>';return;}
            var html='<div class="mb-1 text-muted">Stichprobe '+d.sampled+' Contacts — Klick übernimmt das Feld (grün = Name passt zu member/gob/gog):</div><div class="d-flex flex-wrap gap-1">';
            d.candidates.forEach(function(c){var cls=c.name_hit?'btn-outline-success':'btn-outline-secondary';
                html+='<button type="button" class="btn btn-sm '+cls+' bcMemPick" data-f="'+esc(c.field)+'" title="Beispiele: '+esc((c.samples||[]).join(', '))+'">'+esc(c.field)+' <span class="badge text-bg-light">'+c.truthy+'/'+c.total+'</span></button>';});
            html+='</div>';box.innerHTML=html;
            box.querySelectorAll('.bcMemPick').forEach(function(b){b.addEventListener('click',function(){document.getElementById('bcMemFieldInput').value=b.getAttribute('data-f');});});
        }).catch(e=>{box.innerHTML='<span class="text-danger">'+esc(String(e))+'</span>';});
    });
    document.getElementById('bcMemSave').addEventListener('click',function(){
        post('bc_contacts.php?ajax=member_save',{field:document.getElementById('bcMemFieldInput').value,truthy:document.getElementById('bcMemTruthy').value}).then(function(d){
            var out=document.getElementById('bcMemRunResult');
            if(d.ok){document.getElementById('bcMemField').textContent=d.field||'—';out.innerHTML='<span class="text-success">Gespeichert.</span>';}
            else out.innerHTML='<span class="text-danger">'+esc(d.error||'Fehler')+'</span>';
        });
    });
    function run(dry){var out=document.getElementById('bcMemRunResult');
        out.innerHTML='<span class="spinner-border spinner-border-sm"></span> '+(dry?'Trockenlauf':'Übernahme')+' …';
        post('bc_contacts.php?ajax=member_run',{dry:dry?'1':'0'}).then(function(d){
            if(!d.ok){out.innerHTML='<span class="text-danger">'+esc(d.error||'Fehler')+'</span>';return;}
            if(dry) out.innerHTML='<span class="text-success">Trockenlauf: '+d.candidates+' Kandidat(en)'+(d.more?'+':'')+' (Feld '+esc(d.field)+').</span>';
            else out.innerHTML='<span class="text-success">Übernommen: '+(d.inserted||0)+' neu, '+(d.updated||0)+' aktualisiert, '+(d.skipped||0)+' übersprungen, '+(d.errors||0)+' Fehler'+(d.more?' — weitere ausstehend, erneut ausführen':'')+'.</span>';
        }).catch(e=>{out.innerHTML='<span class="text-danger">'+esc(String(e))+'</span>';});
    }
    document.getElementById('bcMemDry').addEventListener('click',function(){run(true);});
    document.getElementById('bcMemRun').addEventListener('click',function(){if(confirm('Mitglieder jetzt in die user-Tabelle übernehmen (Insert/Update)?'))run(false);});
})();
</script>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header bg-white">
        <i class="bi bi-search me-1"></i>Erweiterte API-Abfrage
        <small class="text-muted ms-1">— Live-Suche per BC-API, ausschließlich in <code><?= e($entity) ?></code></small>
    </div>
    <div class="card-body">
        <form method="get" action="bc_contacts.php" class="row g-3" id="bcForm">
            <input type="hidden" name="run" value="1">
            <input type="hidden" name="entity" value="<?= e($entity) ?>">

            <?php foreach ($searchDefs as $sk => $sd): ?>
                <div class="col-md-3 col-6">
                    <label class="form-label"><?= e($sd['label']) ?><?php if (($sd['type'] ?? '') === 'date'): ?> <small class="text-muted">(<?= e($sd['bc']) ?> ≥)</small><?php endif; ?></label>
                    <input type="<?= ($sd['type'] ?? 'text') === 'date' ? 'date' : 'text' ?>" name="q_<?= e($sk) ?>" class="form-control" value="<?= e($search[$sk]) ?>"
                           placeholder="<?= $sd['op'] === 'eq' ? 'exakt' : ($sd['op'] === 'ge' ? 'ab Datum' : 'enthält …') ?>" autocomplete="off">
                </div>
            <?php endforeach; ?>

            <div class="col-md-2 col-6">
                <label class="form-label">Anzahl ($top)</label>
                <input type="number" name="top" min="1" class="form-control" value="<?= e($top) ?>" id="bcTop" <?= $all ? 'disabled' : '' ?>>
            </div>
            <div class="col-md-3 col-6">
                <label class="form-label">Ausgabe</label>
                <select name="mode" class="form-select">
                    <option value="table" <?= $mode === 'table' ? 'selected' : '' ?>>Tabelle</option>
                    <option value="keys"  <?= $mode === 'keys'  ? 'selected' : '' ?>>Felder (Feldnamen)</option>
                    <option value="raw"   <?= $mode === 'raw'   ? 'selected' : '' ?>>Roh-JSON (1. Seite)</option>
                </select>
            </div>
            <div class="col-md-4 d-flex align-items-end">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="all" value="1" id="bcAll" <?= $all ? 'checked' : '' ?>>
                    <label class="form-check-label" for="bcAll">Erste Seite voll (ohne $top)</label>
                </div>
            </div>

            <?php if ($filter !== ''): ?>
                <div class="col-12">
                    <span class="small text-muted"><i class="bi bi-funnel-fill me-1"></i>Aktiver OData-Filter: <code><?= e($filter) ?></code></span>
                </div>
            <?php endif; ?>

            <div class="col-12 d-flex gap-2 flex-wrap">
                <button type="submit" class="btn btn-primary"><i class="bi bi-search me-1"></i>Suchen</button>
                <a class="btn btn-outline-success" href="bc_contacts.php?<?= e($csvQuery) ?>"><i class="bi bi-filetype-csv me-1"></i>Treffer als CSV</a>
                <a class="btn <?= $onlyNew ? 'btn-info' : 'btn-outline-info' ?>" href="bc_contacts.php?entity=<?= $entityUrl ?>&amp;new=1"
                   title="Alle Contacts, die seit dem letzten Abruf neu hinzugekommen sind">
                    <i class="bi bi-stars me-1"></i>Alle Neue
                </a>
                <a class="btn btn-outline-secondary" href="bc_contacts.php?entity=<?= $entityUrl ?>"><i class="bi bi-arrow-counterclockwise me-1"></i>Zuruecksetzen</a>
            </div>
        </form>
        <div class="form-text mt-2">
            <i class="bi bi-info-circle me-1"></i>Gesucht wird ausschließlich in der Entität <code><?= e($entity) ?></code>.
            Mehrere Felder werden mit <code>und</code> verknüpft; Textfelder suchen Teiltreffer (<code>contains</code>), <code>ID</code> exakt, <code>Geändert ab</code> filtert nach Datum (<code>≥</code>).
        </div>
    </div>
</div>

<?php if ($onlyNew && $newInfo !== null && $error === null): ?>
    <div class="alert alert-info d-flex align-items-center">
        <i class="bi bi-stars me-2"></i>
        <div>
            <strong>Alle Neue</strong> — <?= (int)$newInfo['count'] ?> Contact(s), die seit dem letzten Abruf neu hinzukamen<?php if (!empty($newInfo['since'])): ?> (seit <code><?= e($newInfo['since']) ?></code>)<?php endif; ?>.
            <?php if (empty($newInfo['tracked'])): ?>
                <br><small class="text-muted">Hinweis: Es ist noch kein Sync-Startzeitpunkt erfasst — angezeigt werden vorerst <em>alle</em> jemals neu protokollierten Datensätze. Ab dem nächsten Voll-/Deltaabruf wird exakt „seit letztem Abruf" gefiltert.</small>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($error !== null): ?>
    <div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-1"></i><?= e($error) ?></div>
<?php endif; ?>

<?php if ($run && $error === null && $meta['environment'] !== ''): ?>
    <div class="bc-meta small text-muted mb-2">
        <span class="me-3"><i class="bi bi-hdd-network me-1"></i>Environment: <code><?= e($meta['environment']) ?></code></span>
        <?php if ($meta['count'] !== null): ?><span class="me-3"><i class="bi bi-collection me-1"></i><?= (int)$meta['count'] ?> Datensatz/Datensaetze</span><?php endif; ?>
        <?php if ($meta['saved'] !== null): ?><span class="me-3 text-success"><i class="bi bi-database-check me-1"></i><?= (int)$meta['saved'] ?> gespeichert/aktualisiert</span><?php endif; ?>
        <?php if ($meta['url'] !== ''): ?><div class="mt-1">URL: <code><?= e($meta['url']) ?></code></div><?php endif; ?>
        <?php if ($meta['save_error'] !== null): ?><div class="mt-1 text-danger"><i class="bi bi-exclamation-triangle me-1"></i>Speichern fehlgeschlagen: <?= e($meta['save_error']) ?></div><?php endif; ?>
    </div>
<?php endif; ?>

<?php if (is_array($result) && $result['type'] === 'sets'): ?>
    <div class="card">
        <div class="card-header bg-white"><i class="bi bi-list-columns-reverse me-1"></i><?= count($result['sets']) ?> Entity-Set(s) verfuegbar</div>
        <div class="card-body">
            <?php if (empty($result['sets'])): ?>
                <p class="text-muted mb-0">Keine Entity-Sets im Service-Dokument gefunden.</p>
            <?php else: ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($result['sets'] as $name): ?>
                        <a class="btn btn-sm btn-outline-primary" href="bc_contacts.php?entity=<?= $entityUrl ?>&amp;entitySet=<?= e(urlencode($name)) ?>&amp;run=1&amp;mode=table"><?= e($name) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif (is_array($result) && $result['type'] === 'keys'): ?>
    <div class="card">
        <div class="card-header bg-white"><i class="bi bi-tag me-1"></i>Verfuegbare Felder (1. Datensatz)</div>
        <div class="card-body">
            <?php if (empty($result['keys'])): ?>
                <p class="text-muted mb-0">Keine Felder — Suche anpassen oder zuerst Daten abrufen.</p>
            <?php else: ?>
                <p class="text-muted small">Verfügbare Felder der Entität <code><?= e($entity) ?></code> (zur Orientierung).</p>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($result['keys'] as $key): ?>
                        <span class="badge text-bg-light border bc-key-chip" data-key="<?= e($key) ?>"><?= e($key) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif (is_array($result) && $result['type'] === 'raw'): ?>
    <div class="card">
        <div class="card-header bg-white"><i class="bi bi-braces me-1"></i>Roh-JSON (erste Seite)</div>
        <div class="card-body"><pre class="bc-raw mb-0"><?= e($result['json']) ?></pre></div>
    </div>

<?php elseif (is_array($result) && $result['type'] === 'table'): ?>
    <div class="card">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <span>
                <?php if (($result['source'] ?? '') === 'new'): ?>
                    <i class="bi bi-stars me-1"></i>Neue <?= e($conf['label']) ?> seit dem letzten Abruf
                    <span class="badge text-bg-info ms-1"><?= (int)($newInfo['count'] ?? 0) ?></span>
                <?php elseif (($result['source'] ?? '') === 'local'): ?>
                    <i class="bi bi-database me-1"></i>Gespeicherte <?= e($conf['label']) ?> (lokal, neueste zuerst)
                <?php else: ?>
                    <i class="bi bi-table me-1"></i>Ergebnis: <?= e($entitySet) ?>
                <?php endif; ?>
                <small class="text-muted ms-2">Klick auf eine Zeile zeigt den vollstaendigen Datensatz</small>
            </span>
            <?php if ($meta['truncated']): ?><span class="badge text-bg-warning">Anzeige auf <?= BC_MAX_RENDER_ROWS ?> Zeilen begrenzt</span><?php endif; ?>
        </div>
        <div class="card-body p-0">
            <?php if (empty($result['records'])): ?>
                <?php if (($result['source'] ?? '') === 'new'): ?>
                    <p class="text-muted m-3">Keine neuen <?= e($conf['label']) ?> seit dem letzten Abruf<?php if (empty($newInfo['tracked'])): ?> — der Stichzeitpunkt wird ab dem nächsten Voll-/Deltaabruf erfasst<?php endif; ?>.</p>
                <?php elseif (($result['source'] ?? '') === 'local'): ?>
                    <p class="text-muted m-3">Noch keine <?= e($conf['label']) ?> gespeichert — bitte oben <strong>Vollabruf</strong> starten.</p>
                <?php else: ?>
                    <p class="text-muted m-3">Keine Daten — Suche anpassen.</p>
                <?php endif; ?>
            <?php else: ?>
                <div class="p-2 border-bottom bg-light d-flex align-items-center gap-2 flex-wrap">
                    <div class="input-group input-group-sm" style="max-width:340px">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" id="bcTableSearch" class="form-control" placeholder="In Tabelle suchen …" autocomplete="off">
                        <button class="btn btn-outline-secondary" type="button" id="bcTableSearchClear" title="Suche zuruecksetzen"><i class="bi bi-x-lg"></i></button>
                    </div>
                    <span class="small text-muted" id="bcTableCount"></span>
                    <?php if ($bcImportable): ?>
                        <button class="btn btn-sm btn-success ms-auto" type="button" id="bcImportBtn" disabled
                                title="Markierte Contacts in die user-Tabelle übernehmen">
                            <i class="bi bi-box-arrow-in-down me-1"></i>Markierte importieren (<span id="bcImpCount">0</span>)
                        </button>
                    <?php endif; ?>
                </div>
                <div class="bc-table-wrap">
                    <table class="table table-sm table-striped table-hover mb-0">
                        <thead class="table-light"><tr><?php if ($bcImportable): ?><th class="text-center" style="width:36px"><input type="checkbox" class="form-check-input" id="bcSelAll" title="Alle sichtbaren Zeilen markieren"></th><?php endif; ?><?php foreach ($result['columns'] as $col): ?><th class="bc-sort" data-col="<?= e($col) ?>" style="cursor:pointer;user-select:none" title="Klick zum Sortieren"><?= e($col) ?> <i class="bi bi-arrow-down-up text-muted" style="font-size:.7rem"></i></th><?php endforeach; ?></tr></thead>
                        <tbody>
                            <?php foreach ($result['records'] as $i => $rec): ?>
                                <tr class="bc-row" data-bc-idx="<?= (int)$i ?>" style="cursor:pointer">
                                    <?php if ($bcImportable): $rowKey = bcRecordKey($rec, $conf['key']); ?><td class="text-center"><input type="checkbox" class="form-check-input bc-imp-chk" value="<?= e($rowKey) ?>" title="Für Import markieren"></td><?php endif; ?>
                                    <?php foreach ($result['columns'] as $col): ?>
                                        <?php $val = $rec[$col] ?? ''; if (is_array($val)) $val = json_encode($val, JSON_UNESCAPED_UNICODE); $val = str_replace(["\t", "\n", "\r"], ' ', (string)$val); ?>
                                        <td title="<?= e($val) ?>"><?= e($val) ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <script id="bc-records-data" type="application/json">
                    <?= json_encode(array_values($result['records']), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>
                </script>
            <?php endif; ?>
        </div>
    </div>

    <div class="modal fade" id="bcDetailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="bcDetailTitle">Datensatz</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schliessen"></button>
                </div>
                <div class="modal-body">
                    <table class="table table-sm table-striped mb-0"><tbody id="bcDetailBody"></tbody></table>
                    <div id="bcAddrCheck" class="mt-3 d-none">
                        <hr>
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <h6 class="mb-0"><i class="bi bi-geo-alt me-1"></i>Adressprüfung (Google)</h6>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="bcAddrCheckBtn">
                                <i class="bi bi-search me-1"></i>Adresse prüfen
                            </button>
                        </div>
                        <div id="bcAddrResult"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($bcImportable): ?>
    <!-- Import-Ergebnis-Modal -->
    <div class="modal fade" id="bcImportModal" data-bs-backdrop="static" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-box-arrow-in-down me-1"></i>Import in user-Tabelle</h5>
                </div>
                <div class="modal-body">
                    <div id="bcImpRunning">
                        <div class="progress mb-3" style="height:1.3rem">
                            <div id="bcImpBar" class="progress-bar progress-bar-striped progress-bar-animated" style="width:100%">läuft …</div>
                        </div>
                        <div class="small text-muted">Datensätze werden importiert …</div>
                    </div>
                    <div id="bcImpResult" class="d-none">
                        <div class="row text-center g-2 mb-3">
                            <div class="col"><div class="fs-5 fw-bold text-success" id="bcImpIns">0</div><div class="small text-muted">neu angelegt</div></div>
                            <div class="col"><div class="fs-5 fw-bold text-warning" id="bcImpUpd">0</div><div class="small text-muted">aktualisiert</div></div>
                            <div class="col"><div class="fs-5 fw-bold text-secondary" id="bcImpSkip">0</div><div class="small text-muted">übersprungen</div></div>
                            <div class="col"><div class="fs-5 fw-bold text-danger" id="bcImpErr">0</div><div class="small text-muted">Fehler</div></div>
                        </div>
                        <div id="bcImpDetail" style="max-height:40vh;overflow:auto"></div>
                    </div>
                    <div id="bcImpFail" class="alert alert-danger d-none"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary d-none" id="bcImpClose">Schließen &amp; aktualisieren</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
<?php endif; ?>

<?php if (!empty($recentChanges)): ?>
    <div class="card mt-3">
        <div class="card-header bg-white" role="button" data-bs-toggle="collapse" data-bs-target="#bcChangesBody">
            <i class="bi bi-clock-history me-1"></i>Aenderungs-Historie
            <small class="text-muted ms-1">(letzte <?= count($recentChanges) ?> · <code>bc_record_changes</code>)</small>
            <i class="bi bi-chevron-down float-end"></i>
        </div>
        <div class="collapse show" id="bcChangesBody">
            <div class="bc-table-wrap">
                <table class="table table-sm table-striped mb-0" style="font-size:.8rem">
                    <thead class="table-light"><tr><th>Zeitpunkt</th><th>Schluessel</th><th>Typ</th><th>Quelle</th><th>von</th><th>Geaenderte Felder</th></tr></thead>
                    <tbody>
                        <?php foreach ($recentChanges as $chg): ?>
                            <?php
                                $changes = json_decode((string)($chg['changes'] ?? ''), true);
                                $parts = [];
                                if (is_array($changes)) {
                                    foreach ($changes as $field => $oldNew) {
                                        if ($chg['change_type'] === 'update' && is_array($oldNew)) {
                                            $ov = is_array($oldNew['old'] ?? null) ? json_encode($oldNew['old']) : (string)($oldNew['old'] ?? '');
                                            $nv = is_array($oldNew['new'] ?? null) ? json_encode($oldNew['new']) : (string)($oldNew['new'] ?? '');
                                            $parts[] = $field . ': «' . $ov . '» → «' . $nv . '»';
                                        } else { $parts[] = $field; }
                                    }
                                }
                                $summary = implode(' · ', $parts);
                                if (mb_strlen($summary) > 160) $summary = mb_substr($summary, 0, 160) . '…';
                            ?>
                            <tr>
                                <td class="text-nowrap"><?= e($chg['changed_at']) ?></td>
                                <td class="text-nowrap"><?= e($chg['record_key']) ?></td>
                                <td><span class="badge <?= $chg['change_type'] === 'insert' ? 'text-bg-success' : 'text-bg-warning' ?>"><?= $chg['change_type'] === 'insert' ? 'neu' : 'geaendert' ?></span></td>
                                <td><?= e($chg['sync_type'] ?? '') ?></td>
                                <td><?= e($chg['changed_by'] ?? '') ?></td>
                                <td title="<?= e($summary) ?>"><?= e($summary) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php
$csrfTokenVal = csrfToken();
layoutEnd(<<<JS
    const bcAll = document.getElementById('bcAll');
    const bcTop = document.getElementById('bcTop');
    if (bcAll && bcTop) { bcAll.addEventListener('change', () => { bcTop.disabled = bcAll.checked; }); }

    const bcSelect = document.getElementById('bcSelect');
    document.querySelectorAll('.bc-key-chip').forEach(chip => {
        chip.addEventListener('click', () => {
            if (!bcSelect) return;
            const key = chip.getAttribute('data-key');
            const parts = bcSelect.value.split(',').map(s => s.trim()).filter(Boolean);
            if (!parts.includes(key)) parts.push(key);
            bcSelect.value = parts.join(',');
        });
    });

    // ── Adressprüfung (Google Address Validation) ──────────────────────────────
    function bcEsc(s) {
        const d = document.createElement('div');
        d.textContent = (s === null || s === undefined) ? '' : String(s);
        return d.innerHTML;
    }
    function bcExtractAddr(rec) {
        const pick = (...keys) => {
            for (const k of keys) {
                if (rec[k] !== null && rec[k] !== undefined && String(rec[k]).trim() !== '') return String(rec[k]).trim();
            }
            return '';
        };
        let region = pick('countryRegionCode', 'countryCode', 'country');
        if (region.length !== 2) region = 'DE';
        return {
            address:    pick('address', 'street', 'addressLine1'),
            address2:   pick('address2', 'addressLine2'),
            postCode:   pick('postCode', 'postalCode', 'zipCode', 'zip'),
            city:       pick('city', 'locality'),
            regionCode: region.toUpperCase(),
        };
    }
    function bcRenderAddrResult(orig, d) {
        const fields = [['address', 'Straße'], ['address2', 'Zusatz'], ['postCode', 'PLZ'], ['city', 'Ort'], ['regionCode', 'Land']];
        let rows = '';
        let anyChange = false;
        fields.forEach(pair => {
            const k = pair[0], label = pair[1];
            const o = (orig[k] || '').trim();
            const c = ((d.corrected[k] || '')).trim();
            if (o === '' && c === '') return;
            const changed = c !== '' && o.toLowerCase() !== c.toLowerCase();
            if (changed) anyChange = true;
            rows += '<tr class="' + (changed ? 'table-warning' : '') + '">'
                + '<th class="text-nowrap pe-3" style="width:24%">' + label + '</th>'
                + '<td style="width:38%">' + bcEsc(o || '—') + '</td>'
                + '<td style="width:38%">' + (changed ? '<strong>' + bcEsc(c || '—') + '</strong>' : bcEsc(c || o || '—')) + '</td>'
                + '</tr>';
        });
        const badge = d.hasIssues
            ? '<span class="badge text-bg-warning"><i class="bi bi-exclamation-triangle me-1"></i>Korrektur empfohlen</span>'
            : '<span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>Adresse bestätigt</span>';
        let html = '<div class="mb-2">' + badge + '</div>';
        if (d.formattedAddress) {
            html += '<div class="small text-muted mb-2"><i class="bi bi-geo-alt me-1"></i>' + bcEsc(d.formattedAddress) + '</div>';
        }
        html += '<table class="table table-sm align-middle mb-2"><thead><tr>'
            + '<th></th><th>Original</th><th>Vorschlag</th></tr></thead><tbody>' + rows + '</tbody></table>';
        if (!anyChange && !d.hasIssues) {
            html += '<div class="small text-success"><i class="bi bi-check2 me-1"></i>Keine Korrektur nötig — Adresse stimmt mit Google überein.</div>';
        }
        if (d.unconfirmed && d.unconfirmed.length) {
            const list = d.unconfirmed.map(u => bcEsc(u.type + (u.name ? ' (' + u.name + ')' : ''))).join(', ');
            html += '<div class="small text-muted"><i class="bi bi-question-circle me-1"></i>Unbestätigt: ' + list + '</div>';
        }
        return html;
    }
    function bcRunAddrCheck(addr, btn, out) {
        btn.disabled = true;
        const original = btn.innerHTML;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Prüfe …';
        out.innerHTML = '';
        const body = new URLSearchParams(addr);
        fetch('bc_contacts.php?ajax=validate_address', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body
        }).then(r => r.text()).then(text => {
            let d;
            try { d = JSON.parse(text); }
            catch (e) {
                const snippet = (text || '(leere Antwort)').slice(0, 600);
                out.innerHTML = '<div class="alert alert-danger mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Unerwartete Server-Antwort (kein JSON):'
                    + '<pre class="mb-0 mt-1 small" style="white-space:pre-wrap;max-height:200px;overflow:auto">' + bcEsc(snippet) + '</pre></div>';
                return;
            }
            if (!d.ok) {
                out.innerHTML = '<div class="alert alert-danger mb-0"><i class="bi bi-exclamation-triangle me-1"></i>' + bcEsc(d.error || 'Unbekannter Fehler') + '</div>';
                return;
            }
            out.innerHTML = bcRenderAddrResult(addr, d);
        }).catch(err => {
            out.innerHTML = '<div class="alert alert-danger mb-0">' + bcEsc(String(err)) + '</div>';
        }).finally(() => {
            btn.disabled = false;
            btn.innerHTML = original;
        });
    }

    // Detail-Modal
    const bcDataEl = document.getElementById('bc-records-data');
    let bcRecords = [];
    if (bcDataEl) { try { bcRecords = JSON.parse(bcDataEl.textContent); } catch (e) { bcRecords = []; } }
    const bcModalEl = document.getElementById('bcDetailModal');
    if (bcModalEl && bcRecords.length) {
        const bcModal = new bootstrap.Modal(bcModalEl);
        const bcBody  = document.getElementById('bcDetailBody');
        const bcTitle = document.getElementById('bcDetailTitle');
        document.querySelectorAll('tr.bc-row').forEach(tr => {
            tr.addEventListener('click', () => {
                const rec = bcRecords[parseInt(tr.getAttribute('data-bc-idx'), 10)];
                if (!rec) return;
                bcTitle.textContent = (rec.no || rec.number || rec.id || 'Datensatz');
                bcBody.innerHTML = '';
                Object.keys(rec).filter(k => !k.startsWith('@')).forEach(k => {
                    let v = rec[k];
                    if (v !== null && typeof v === 'object') v = JSON.stringify(v);
                    const row = document.createElement('tr');
                    const th  = document.createElement('th'); th.textContent = k; th.className = 'text-nowrap pe-3'; th.style.width = '38%';
                    const td  = document.createElement('td'); td.textContent = (v === null || v === undefined) ? '' : String(v); td.style.wordBreak = 'break-word';
                    row.appendChild(th); row.appendChild(td); bcBody.appendChild(row);
                });

                // Adressprüfung vorbereiten, wenn der Datensatz Adressfelder hat
                const addr = bcExtractAddr(rec);
                const checkWrap = document.getElementById('bcAddrCheck');
                const resultDiv = document.getElementById('bcAddrResult');
                const checkBtn  = document.getElementById('bcAddrCheckBtn');
                resultDiv.innerHTML = '';
                if (addr.address || addr.city || addr.postCode) {
                    checkWrap.classList.remove('d-none');
                    checkBtn.onclick = () => bcRunAddrCheck(addr, checkBtn, resultDiv);
                } else {
                    checkWrap.classList.add('d-none');
                }

                bcModal.show();
            });
        });
    }

    // ── Tabellen-Suche + Spaltensortierung (client-seitig, ueber die geladenen Zeilen) ──
    (function () {
        const table = document.querySelector('.bc-table-wrap table');
        if (!table) return;
        const tbody = table.querySelector('tbody');
        if (!tbody) return;
        const allRows = Array.from(tbody.querySelectorAll('tr'));
        const total = allRows.length;
        const search  = document.getElementById('bcTableSearch');
        const clear   = document.getElementById('bcTableSearchClear');
        const counter = document.getElementById('bcTableCount');

        function updateCount(visible) {
            if (!counter) return;
            counter.textContent = visible === total
                ? total + ' Zeile(n)'
                : visible + ' von ' + total + ' Zeile(n)';
        }
        updateCount(total);

        // Suche: einfacher Textfilter ueber alle Zellen einer Zeile
        function applyFilter() {
            const q = (search ? search.value : '').trim().toLowerCase();
            let visible = 0;
            allRows.forEach(tr => {
                const match = q === '' || tr.textContent.toLowerCase().includes(q);
                tr.style.display = match ? '' : 'none';
                if (match) visible++;
            });
            updateCount(visible);
        }
        if (search) search.addEventListener('input', applyFilter);
        if (clear)  clear.addEventListener('click', () => { if (search) { search.value = ''; applyFilter(); search.focus(); } });

        // Sortierung: Klick auf Spaltenkopf, Richtung toggelt
        const numRe = /^-?\d{1,12}([.,]\d+)?$/;   // reine Zahl → numerisch; Datum (mit -) bleibt String
        const headers = Array.from(table.querySelectorAll('thead th.bc-sort'));
        let sortTh = null, sortDir = 1;
        headers.forEach((th) => {
            th.addEventListener('click', () => {
                const col = th.cellIndex;   // echte DOM-Spalte (robust gegen vorangestellte Checkbox-Spalte)
                if (sortTh === th) { sortDir = -sortDir; } else { sortTh = th; sortDir = 1; }
                headers.forEach((h) => {
                    const ic = h.querySelector('i');
                    if (!ic) return;
                    ic.style.fontSize = '.7rem';
                    ic.className = (h === th)
                        ? (sortDir === 1 ? 'bi bi-sort-down-alt' : 'bi bi-sort-up')
                        : 'bi bi-arrow-down-up text-muted';
                });
                const rows = allRows.slice();
                rows.sort((a, b) => {
                    const av = (a.children[col] ? a.children[col].textContent : '').trim();
                    const bv = (b.children[col] ? b.children[col].textContent : '').trim();
                    if (av === '' && bv !== '') return 1;   // Leeres immer ans Ende
                    if (bv === '' && av !== '') return -1;
                    let cmp;
                    if (numRe.test(av) && numRe.test(bv)) {
                        cmp = parseFloat(av.replace(',', '.')) - parseFloat(bv.replace(',', '.'));
                    } else {
                        cmp = av.localeCompare(bv, 'de', { numeric: true, sensitivity: 'base' });
                    }
                    return cmp * sortDir;
                });
                rows.forEach(tr => tbody.appendChild(tr));   // data-bc-idx bleibt erhalten → Detail-Klick weiter korrekt
            });
        });
    })();

    // ── Markierte Contacts → user-Tabelle importieren ──────────────────────────
    (function () {
        const btn = document.getElementById('bcImportBtn');
        const table = document.querySelector('.bc-table-wrap table');
        if (!btn || !table) return;
        const selAll  = document.getElementById('bcSelAll');
        const countEl = document.getElementById('bcImpCount');
        const bcCsrf  = '{$csrfTokenVal}';
        const bcEntity = 'contacts';

        const checks = () => Array.from(table.querySelectorAll('.bc-imp-chk'));
        const selected = () => checks().filter(c => c.checked);
        function refresh() {
            const n = selected().length;
            if (countEl) countEl.textContent = n;
            btn.disabled = (n === 0);
        }
        // Checkbox-Klick darf NICHT die Detail-Zeile öffnen (Capture, vor dem Row-Handler)
        table.addEventListener('click', e => {
            if (e.target.classList && e.target.classList.contains('bc-imp-chk')) e.stopPropagation();
        }, true);
        table.addEventListener('change', e => {
            if (e.target.classList && e.target.classList.contains('bc-imp-chk')) refresh();
        });
        if (selAll) selAll.addEventListener('change', () => {
            checks().forEach(c => { if (c.closest('tr').style.display !== 'none') c.checked = selAll.checked; });
            refresh();
        });
        refresh();

        const modalEl = document.getElementById('bcImportModal');
        const modal   = modalEl ? new bootstrap.Modal(modalEl) : null;
        const el = id => document.getElementById(id);

        function showResult(d) {
            el('bcImpRunning').classList.add('d-none');
            const bar = el('bcImpBar');
            if (bar) { bar.classList.remove('progress-bar-animated', 'progress-bar-striped'); }
            el('bcImpResult').classList.remove('d-none');
            el('bcImpIns').textContent  = d.inserted || 0;
            el('bcImpUpd').textContent  = d.updated  || 0;
            el('bcImpSkip').textContent = d.skipped  || 0;
            el('bcImpErr').textContent  = (d.errors && d.errors.length) || 0;

            const lbl = { insert: ['neu', 'text-bg-success'], update: ['aktualisiert', 'text-bg-warning'], skip: ['übersprungen', 'text-bg-secondary'] };
            let html = '<table class="table table-sm mb-0" style="font-size:.8rem"><tbody>';
            (d.details || []).forEach(x => {
                const m = lbl[x.action] || ['', 'text-bg-light'];
                html += '<tr><td class="text-nowrap"><code>' + bcEsc(x.key) + '</code></td>'
                    + '<td><span class="badge ' + m[1] + '">' + m[0] + '</span></td>'
                    + '<td>' + bcEsc(x.email || x.reason || (x.uid ? ('UID ' + x.uid) : '')) + '</td></tr>';
            });
            (d.errors || []).forEach(x => {
                html += '<tr class="table-danger"><td class="text-nowrap"><code>' + bcEsc(x.key) + '</code></td>'
                    + '<td><span class="badge text-bg-danger">Fehler</span></td><td>' + bcEsc(x.error) + '</td></tr>';
            });
            html += '</tbody></table>';
            el('bcImpDetail').innerHTML = html;
            el('bcImpClose').classList.remove('d-none');
        }
        function showFail(msg) {
            el('bcImpRunning').classList.add('d-none');
            const f = el('bcImpFail'); f.textContent = msg; f.classList.remove('d-none');
            el('bcImpClose').classList.remove('d-none');
        }

        btn.addEventListener('click', () => {
            const keys = selected().map(c => c.value);
            if (!keys.length) return;
            if (!confirm(keys.length + ' markierte(n) Contact(s) in die user-Tabelle importieren?\\nVorhandene E-Mail-Adressen werden aktualisiert.')) return;
            el('bcImpRunning').classList.remove('d-none');
            el('bcImpResult').classList.add('d-none');
            el('bcImpFail').classList.add('d-none');
            el('bcImpClose').classList.add('d-none');
            if (modal) modal.show();

            const body = new URLSearchParams();
            body.set('csrf_token', bcCsrf);
            body.set('keys', JSON.stringify(keys));
            fetch('bc_contacts.php?ajax=import_users&entity=' + encodeURIComponent(bcEntity), {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body
            }).then(r => r.json()).then(d => {
                if (!d.ok) { showFail(d.error || 'Unbekannter Fehler'); return; }
                showResult(d);
            }).catch(err => showFail(String(err)));
        });

        el('bcImpClose').addEventListener('click', () => {
            window.location = 'bc_contacts.php?entity=' + encodeURIComponent(bcEntity);
        });
    })();

    // Schrittweiser Sync mit Fortschritt
    (function () {
        const modalEl = document.getElementById('bcSyncModal');
        if (!modalEl) return;
        const modal = new bootstrap.Modal(modalEl);
        const el = id => document.getElementById(id);
        let step = 0;
        let retry = 0;
        const maxRetries = 5;
        function setCounts(d) {
            el('bcSyncFetched').textContent = d.fetched ?? 0;
            el('bcSyncIns').textContent = d.inserted ?? 0;
            el('bcSyncUpd').textContent = d.updated ?? 0;
            el('bcSyncUnc').textContent = d.unchanged ?? 0;
        }
        function fail(msg) {
            const e = el('bcSyncErr'); e.textContent = msg; e.classList.remove('d-none');
            const bar = el('bcSyncBar'); bar.classList.remove('progress-bar-animated'); bar.classList.add('bg-danger'); bar.textContent = 'Fehler';
            el('bcSyncClose').classList.remove('d-none');
        }
        function fetchJson(url) {
            return fetch(url, { headers: { 'Accept': 'application/json' } }).then(async response => {
                const body = await response.text();
                let data;
                try { data = JSON.parse(body); }
                catch (_) { throw new Error('Ungültige Serverantwort (HTTP ' + response.status + ').'); }
                if (!response.ok) throw new Error(data.error || ('HTTP ' + response.status));
                return data;
            });
        }
        function runStep(type, entity) {
            fetchJson('bc_contacts.php?ajax=sync&phase=step&type=' + type + '&entity=' + encodeURIComponent(entity))
                .then(d => {
                    if (!d.ok) { fail(d.error || 'Unbekannter Fehler'); return; }
                    retry = 0; step++; setCounts(d);
                    el('bcSyncMsg').textContent = 'Schritt ' + step + ' — ' + (d.fetched || 0) + ' Datensaetze verarbeitet …';
                    if (d.done) {
                        const bar = el('bcSyncBar');
                        bar.classList.remove('progress-bar-animated', 'progress-bar-striped'); bar.classList.add('bg-success'); bar.textContent = 'Fertig';
                        el('bcSyncMsg').textContent = 'Abgeschlossen: ' + (d.fetched || 0) + ' abgerufen. Seite wird aktualisiert …';
                        setTimeout(() => { window.location = 'bc_contacts.php?entity=' + encodeURIComponent(entity); }, 900);
                    } else { runStep(type, entity); }
                }).catch(err => {
                    retry++;
                    if (retry <= maxRetries) {
                        const delay = Math.min(30000, 2000 * Math.pow(2, retry - 1));
                        el('bcSyncMsg').textContent = 'Verbindung unterbrochen. Neuer Versuch ' + retry + '/' + maxRetries
                            + ' in ' + Math.round(delay / 1000) + ' s. Der Checkpoint bleibt gespeichert.';
                        setTimeout(() => runStep(type, entity), delay);
                        return;
                    }
                    fail(String(err) + ' Der Abruf kann später am gespeicherten Checkpoint fortgesetzt werden.');
                });
        }
        function start(type, entity, restart) {
            step = 0;
            retry = 0;
            el('bcSyncTitle').textContent = (type === 'full' ? 'Vollabruf' : 'Deltaabruf') + ' — ' + entity;
            el('bcSyncErr').classList.add('d-none'); el('bcSyncClose').classList.add('d-none');
            const bar = el('bcSyncBar'); bar.className = 'progress-bar progress-bar-striped progress-bar-animated'; bar.style.width = '100%'; bar.textContent = 'läuft …';
            setCounts({}); el('bcSyncMsg').textContent = 'Starte …'; modal.show();
            fetchJson('bc_contacts.php?ajax=sync&phase=start&type=' + type + '&entity=' + encodeURIComponent(entity) + (restart ? '&restart=1' : ''))
                .then(d => {
                    if (!d.ok) { fail(d.error || 'Start fehlgeschlagen'); return; }
                    setCounts(d);
                    if (d.resumed) el('bcSyncMsg').textContent = 'Setze beim letzten Checkpoint fort …';
                    runStep(type, entity);
                })
                .catch(err => fail(String(err)));
        }
        document.querySelectorAll('[data-bc-sync]').forEach(btn => {
            btn.addEventListener('click', e => {
                e.preventDefault();
                const type = btn.getAttribute('data-bc-sync');
                const entity = btn.getAttribute('data-bc-entity');
                if (type === 'full' && !confirm('Alle Datensaetze von "' + entity + '" abrufen und lokal speichern?')) return;
                start(type, entity, false);
            });
        });
        document.querySelectorAll('[data-bc-sync-restart]').forEach(btn => {
            btn.addEventListener('click', () => {
                const type = btn.getAttribute('data-bc-sync-restart') || 'full';
                const entity = btn.getAttribute('data-bc-entity');
                if (!confirm('Gespeicherten Fortschritt verwerfen und den Abruf neu beginnen?')) return;
                start(type, entity, true);
            });
        });
    })();
JS);

bcDbg('==== RENDER fertig / PAGE END ====');
