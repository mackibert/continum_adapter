<?php
/**
 * BC Read V1  —  Erster lesender Zugriff auf die Business-Central-API (DHS).
 *
 * Gegenstück zum schreibenden order_sync_v6.php: gleiche OAuth-Auth (Client-
 * Credentials), aber GET statt POST. Liest ein Entity-Set (Standard: contacts)
 * aus und gibt es auf stdout aus oder schreibt es in eine CSV.
 *
 * BEWUSST self-contained: order_sync_v6.php ruft am Dateiende main() auf und
 * würde beim require sofort den Order-Sync starten — deshalb hier eigene Kopien
 * von bootstrapEnv/getAccessToken/httpGet.
 *
 * Verwendung:
 *   php bc_read_v1.php                          # erste 20 contacts, Tabellenausgabe
 *   php bc_read_v1.php contacts --top=5         # 5 Datensätze
 *   php bc_read_v1.php contacts --keys          # nur die Feldnamen des 1. Datensatzes
 *   php bc_read_v1.php contacts --all           # alle Seiten (Paginierung)
 *   php bc_read_v1.php contacts --all --csv=contacts.csv
 *   php bc_read_v1.php contacts --filter="type eq 'Person'" --select="number,displayName,email"
 *   php bc_read_v1.php contacts --raw           # rohes JSON (erste Seite, pretty)
 *   php bc_read_v1.php --list-sets              # alle verfügbaren Entity-Sets auflisten
 *
 * .env (vorhandene OAuth-Werte des Order-Sync werden wiederverwendet):
 *   OAUTH_TENANT_ID, OAUTH_CLIENT_ID, OAUTH_CLIENT_SECRET, OAUTH_SCOPE
 *   BC_READ_BASE   (optional)  Default: DHS_TEST contacts-Company-Endpoint
 *   HTTP_CONNECT_TIMEOUT, HTTP_TIMEOUT (optional)
 */
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

const DEFAULT_READ_BASE =
    'https://api.businesscentral.dynamics.com/v2.0/DHS_TEST/api/gob/dhs/v1.0'
    . '/companies(eae3e634-bcef-f011-8405-002248e63dbc)';

const DEFAULT_TOP = 20;

bootstrapEnv(__DIR__ . '/.env');
main($argv);

function main(array $argv): void
{
    try {
        $opts      = parseArgs($argv);
        $config    = buildReadConfig();
        $tokenData = getAccessToken($config);

        $base    = rtrim($config['read_base'], '/');

        // --list-sets: Service-Dokument der API abrufen und alle Entity-Sets auflisten
        if ($opts['list']) {
            listEntitySets($base, $tokenData['access_token'], $config['timeouts']);
            return;
        }

        $baseUrl = $base . '/' . ltrim($opts['entitySet'], '/');

        // OData-Query zusammenbauen
        $query = [];
        if (!$opts['all']) {
            $query['$top'] = $opts['top'];
        }
        if ($opts['filter'] !== null) {
            $query['$filter'] = $opts['filter'];
        }
        if ($opts['select'] !== null) {
            $query['$select'] = $opts['select'];
        }
        if ($opts['orderby'] !== null) {
            $query['$orderby'] = $opts['orderby'];
        }

        $firstUrl = $baseUrl . ($query ? ('?' . http_build_query($query)) : '');

        info("Environment : " . extractSegment($base, 'environment'));
        info("Entity-Set  : {$opts['entitySet']}");
        info("URL         : {$firstUrl}");
        info(str_repeat('-', 60));

        // --raw: nur erste Seite, rohes JSON
        if ($opts['raw']) {
            $res = httpGet($firstUrl, $tokenData['access_token'], $config['timeouts']);
            guardHttp($res, $opts['entitySet']);
            $data = json_decode($res['responseBody'], true);
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
            return;
        }

        // Datensätze holen (eine Seite oder alle Seiten)
        $records = $opts['all']
            ? fetchAllPages($firstUrl, $tokenData['access_token'], $config['timeouts'], $opts['entitySet'])
            : fetchSinglePage($firstUrl, $tokenData['access_token'], $config['timeouts'], $opts['entitySet']);

        info(count($records) . " Datensatz/Datensätze ausgelesen.");

        if (empty($records)) {
            info("Keine Daten — Filter/Entity-Set prüfen.");
            return;
        }

        // --keys: nur die verfügbaren Feldnamen zeigen (Basis für $select)
        if ($opts['keys']) {
            info("Verfügbare Felder im ersten Datensatz:");
            foreach (array_keys($records[0]) as $key) {
                echo "  {$key}\n";
            }
            return;
        }

        // CSV-Export
        if ($opts['csv'] !== null) {
            $written = exportCsv($records, $opts['csv']);
            info("{$written} Zeilen geschrieben nach: {$opts['csv']}");
            return;
        }

        // Standard: Tabellenausgabe auf stdout
        printRecords($records);

    } catch (Throwable $e) {
        fwrite(STDERR, "[FEHLER] " . $e->getMessage() . "\n");
        exit(1);
    }
}

function parseArgs(array $argv): array
{
    $opts = [
        'entitySet' => 'contacts',
        'top'       => DEFAULT_TOP,
        'all'       => false,
        'keys'      => false,
        'raw'       => false,
        'csv'       => null,
        'filter'    => null,
        'select'    => null,
        'orderby'   => null,
        'list'      => false,
    ];

    $positional = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $body = substr($arg, 2);
            if (str_contains($body, '=')) {
                [$k, $v] = explode('=', $body, 2);
            } else {
                [$k, $v] = [$body, true];
            }
            switch ($k) {
                case 'top':     $opts['top']     = max(1, (int)$v); break;
                case 'all':     $opts['all']     = true;            break;
                case 'keys':    $opts['keys']    = true;            break;
                case 'raw':     $opts['raw']     = true;            break;
                case 'list-sets': $opts['list']  = true;            break;
                case 'csv':     $opts['csv']     = is_string($v) ? $v : 'export.csv'; break;
                case 'filter':  $opts['filter']  = (string)$v;      break;
                case 'select':  $opts['select']  = (string)$v;      break;
                case 'orderby': $opts['orderby'] = (string)$v;      break;
                default:
                    fwrite(STDERR, "[WARN] Unbekannte Option: --{$k}\n");
            }
        } else {
            $positional[] = $arg;
        }
    }

    if (isset($positional[0]) && $positional[0] !== '') {
        $opts['entitySet'] = $positional[0];
    }

    return $opts;
}

function buildReadConfig(): array
{
    return [
        'oauth' => [
            'tenant_id'     => envRequired('OAUTH_TENANT_ID'),
            'client_id'     => envRequired('OAUTH_CLIENT_ID'),
            'client_secret' => envRequired('OAUTH_CLIENT_SECRET'),
            'scope'         => env('OAUTH_SCOPE', 'https://api.businesscentral.dynamics.com/.default'),
        ],
        'read_base' => env('BC_READ_BASE', DEFAULT_READ_BASE),
        'timeouts'  => [
            'connect' => (int)env('HTTP_CONNECT_TIMEOUT', '10'),
            'request' => (int)env('HTTP_TIMEOUT', '30'),
        ],
    ];
}

function getAccessToken(array $config): array
{
    $tokenUrl = 'https://login.microsoftonline.com/'
        . $config['oauth']['tenant_id'] . '/oauth2/v2.0/token';

    $ch = curl_init($tokenUrl);
    if ($ch === false) {
        throw new RuntimeException('curl_init für Token fehlgeschlagen.');
    }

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
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        throw new RuntimeException("Token-Request fehlgeschlagen ({$errno}): {$error}");
    }

    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 400) {
        throw new RuntimeException("Token-Request lieferte HTTP {$httpCode}: {$response}");
    }

    $data = json_decode($response, true);
    if (!is_array($data) || empty($data['access_token'])) {
        throw new RuntimeException('Kein Access Token erhalten: ' . $response);
    }

    return ['access_token' => (string)$data['access_token']];
}

function httpGet(string $url, string $accessToken, array $timeouts): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('curl_init fehlgeschlagen für: ' . $url);
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET        => true,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Authorization: Bearer ' . $accessToken,
        ],
        CURLOPT_CONNECTTIMEOUT => $timeouts['connect'],
        CURLOPT_TIMEOUT        => $timeouts['request'],
    ]);

    $body  = curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException("cURL-Fehler für {$url}: {$error}");
    }

    return ['httpCode' => $code, 'responseBody' => (string)$body];
}

function guardHttp(array $res, string $entitySet): void
{
    if ($res['httpCode'] >= 400) {
        throw new RuntimeException(
            "HTTP {$res['httpCode']} beim Lesen von '{$entitySet}': "
            . substr($res['responseBody'], 0, 800)
        );
    }
}

function fetchSinglePage(string $url, string $token, array $timeouts, string $entitySet): array
{
    $res = httpGet($url, $token, $timeouts);
    guardHttp($res, $entitySet);
    $data = json_decode($res['responseBody'], true);
    return $data['value'] ?? [];
}

function fetchAllPages(string $url, string $token, array $timeouts, string $entitySet): array
{
    $all  = [];
    $next = $url;
    $page = 0;

    do {
        $res = httpGet($next, $token, $timeouts);
        guardHttp($res, $entitySet);
        $data = json_decode($res['responseBody'], true);

        $batch = $data['value'] ?? [];
        $all   = array_merge($all, $batch);
        $page++;
        info("  Seite {$page}: " . count($batch) . " Datensätze (gesamt: " . count($all) . ")");

        $next = $data['@odata.nextLink'] ?? null;
    } while ($next !== null);

    return $all;
}

function listEntitySets(string $base, string $token, array $timeouts): void
{
    // Service-Root = API-Version ohne /companies(...)-Segment
    $serviceRoot = (string)preg_replace('#/companies\(.*$#', '', $base);

    info("Service-Root: {$serviceRoot}");
    info(str_repeat('-', 60));

    $res = httpGet($serviceRoot, $token, $timeouts);
    guardHttp($res, '(service document)');

    $data = json_decode($res['responseBody'], true);
    $sets = $data['value'] ?? [];

    if (empty($sets)) {
        info("Keine Entity-Sets im Service-Dokument gefunden.");
        info("Alternativ das Metadaten-XML prüfen: {$serviceRoot}/\$metadata");
        return;
    }

    // Nur EntitySets übernehmen (kind fehlt bei EntitySets oft → Default annehmen)
    $names = [];
    foreach ($sets as $entry) {
        $kind = $entry['kind'] ?? 'EntitySet';
        if ($kind === 'EntitySet') {
            $names[] = (string)($entry['name'] ?? $entry['url'] ?? '');
        }
    }
    sort($names);

    info(count($names) . " Entity-Set(s) verfügbar:");
    foreach ($names as $name) {
        echo "  {$name}\n";
    }
}

function printRecords(array $records): void
{
    $columns = array_keys($records[0]);
    // odata-Metafelder (@odata.etag etc.) für die Tabellenausgabe ausblenden
    $columns = array_values(array_filter($columns, static fn($c) => !str_starts_with($c, '@')));

    echo implode("\t", $columns) . "\n";
    foreach ($records as $rec) {
        $cells = [];
        foreach ($columns as $col) {
            $val = $rec[$col] ?? '';
            if (is_array($val)) {
                $val = json_encode($val, JSON_UNESCAPED_UNICODE);
            }
            $cells[] = str_replace(["\t", "\n", "\r"], ' ', (string)$val);
        }
        echo implode("\t", $cells) . "\n";
    }
}

function exportCsv(array $records, string $path): int
{
    $columns = array_keys($records[0]);
    $columns = array_values(array_filter($columns, static fn($c) => !str_starts_with($c, '@')));

    $fh = fopen($path, 'wb');
    if ($fh === false) {
        throw new RuntimeException("CSV konnte nicht geschrieben werden: {$path}");
    }

    fputcsv($fh, $columns, ',', '"', '\\');
    $count = 0;
    foreach ($records as $rec) {
        $cells = [];
        foreach ($columns as $col) {
            $val = $rec[$col] ?? '';
            if (is_array($val)) {
                $val = json_encode($val, JSON_UNESCAPED_UNICODE);
            }
            $cells[] = (string)$val;
        }
        fputcsv($fh, $cells, ',', '"', '\\');
        $count++;
    }
    fclose($fh);

    return $count;
}

function extractSegment(string $base, string $which): string
{
    // .../v2.0/{environment}/api/{publisher}/{group}/{version}/companies(...)
    if (preg_match('#/v2\.0/([^/]+)/#', $base, $m)) {
        return $m[1];
    }
    return 'unbekannt';
}

function info(string $message): void
{
    fwrite(STDOUT, $message . "\n");
}

// ── ENV-Helfer (identisch zur Logik in order_sync_v6.php) ────────────────────

function bootstrapEnv(string $envFile): void
{
    if (!file_exists($envFile)) {
        return;
    }

    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException("ENV-Datei konnte nicht gelesen werden: {$envFile}");
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $key   = trim($parts[0]);
        $value = trim($parts[1]);

        if ($value !== '' && (
            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
        )) {
            $value = substr($value, 1, -1);
        }

        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key]    = $value;
            $_SERVER[$key] = $value;
        }
    }
}

function env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}

function envRequired(string $key): string
{
    $value = env($key);
    if ($value === null || $value === '') {
        throw new RuntimeException("Fehlende Pflicht-Konfiguration: {$key}");
    }
    return $value;
}