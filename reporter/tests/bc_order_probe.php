<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || (!in_array('--send', $argv, true) && !in_array('--report-last', $argv, true))) {
    fwrite(STDERR, "--send legt eine Order in DHS_TEST an; --report-last meldet nur den letzten protokollierten Lauf.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/config.php';

const BC_TEST_ORDERS = 'https://api.businesscentral.dynamics.com/v2.0/DHS_TEST/api/gob/dhs/v1.0/companies(eae3e634-bcef-f011-8405-002248e63dbc)/orders';
const BC_PROBE_LOG = __DIR__ . '/../test-results/bc-order-probe.jsonl';

function bcProbeReport(array $record): bool
{
    $token = env('CT_EVENT_TOKEN');
    if ($token === '') {
        fwrite(STDERR, "CT_EVENT_TOKEN fehlt; Ergebnis nur lokal protokolliert.\n");
        return false;
    }
    $urls = explode(',', (getenv('BC_PROBE_RESULT_URLS') ?: env('BC_PROBE_RESULT_URLS',
        'https://adapter.herzstiftung.de/reporter/ct.php?action=event,'
        . 'https://adapter.herzstiftung.de/reporter_stage/ct.php?action=event')));
    $id = (int)($record['request']['id'] ?? 0);
    $httpCode = (int)($record['http_status'] ?? 0);
    if ($id <= 0 || ($record['environment'] ?? '') !== 'DHS_TEST') return false;
    $passed = ($record['verified'] ?? false) === true;
    $event = [
        'source' => 'bc-order-probe',
        'key' => 'DHS_TEST',
        'status' => $passed ? 'resolved' : 'error',
        'message' => $passed
            ? "BC-REST-Test bestanden: Order {$id}, POST HTTP {$httpCode}, GET bestaetigt."
            : "BC-REST-Test fehlgeschlagen: Order {$id}, POST HTTP {$httpCode}, "
                . mb_substr((string)($record['error_message'] ?? $record['transport_error'] ?? 'Verifikation fehlgeschlagen'), 0, 750),
    ];
    if ($httpCode >= 100 && $httpCode <= 599) $event['http_code'] = $httpCode;

    $allDelivered = true;
    $deliveries = [];
    foreach (array_unique(array_filter(array_map('trim', $urls))) as $url) {
        if (!str_starts_with($url, 'https://')) {
            fwrite(STDERR, "Ungueltiges CT-Meldeziel uebersprungen.\n");
            $allDelivered = false;
            continue;
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($event, JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CT-Token: ' . $token],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
        ]);
        $response = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $accepted = $response !== false && $status === 200 && (json_decode($response, true)['ok'] ?? false) === true;
        $deliveries[] = ['url' => $url, 'http_status' => $status, 'accepted' => $accepted];
        echo "CT-Meldung an ", parse_url($url, PHP_URL_HOST), parse_url($url, PHP_URL_PATH), ": HTTP {$status}",
            $accepted ? " angenommen" : " fehlgeschlagen", PHP_EOL;
        $allDelivered = $accepted && $allDelivered;
    }
    $deliveryLog = dirname(BC_PROBE_LOG) . '/bc-order-probe-deliveries.jsonl';
    file_put_contents($deliveryLog, json_encode([
        'at' => date('c'), 'order_id' => $id, 'verified' => $passed, 'deliveries' => $deliveries,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    return $allDelivered;
}

if (in_array('--report-last', $argv, true)) {
    $lines = is_readable(BC_PROBE_LOG) ? file(BC_PROBE_LOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    $record = json_decode((string)end($lines), true);
    if (!is_array($record)) {
        fwrite(STDERR, "Kein protokollierter BC-Test vorhanden.\n");
        exit(1);
    }
    exit(bcProbeReport($record) ? 0 : 1);
}

function bcProbeRequest(string $url, ?string $token = null, ?array $payload = null): array
{
    $curl = curl_init($url);
    $headers = $token === null
        ? ['Content-Type: application/x-www-form-urlencoded']
        : ['Accept: application/json', 'Authorization: Bearer ' . $token];
    if ($payload !== null) $headers[] = 'Content-Type: application/json; charset=utf-8';
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($payload !== null || $token === null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $token === null ? http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => env('OAUTH_CLIENT_ID'),
            'client_secret' => env('OAUTH_CLIENT_SECRET'),
            'scope' => env('OAUTH_SCOPE', 'https://api.businesscentral.dynamics.com/.default'),
        ]) : json_encode($payload, JSON_THROW_ON_ERROR));
    }
    $body = curl_exec($curl);
    return [
        'http_status' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE),
        'transport_error' => $body === false ? curl_error($curl) : null,
        'body' => json_decode((string)$body, true),
    ];
}

$id = random_int(900000000, 999999999);
$payload = [
    'id' => $id,
    'adresszusatz' => '', 'iban' => '', 'firmaprivat' => '',
    'email' => 'bc-probe@example.invalid', 'dublett' => '', 'blz' => '', 'bic' => '',
    'betrag' => 0, 'bearbeitet' => '', 'bank' => '', 'zahlungsmethode' => '',
    'weitereBestellungen' => '', 'vorname' => 'Markus', 'titel' => '',
    'strasseAlt' => '', 'strasse' => 'Teststrasse 1', 'plzAlt' => '',
    'plz' => '00000', 'ortAlt' => '', 'ort' => 'Testort', 'nachname' => 'Schramm',
    'mnr' => '', 'mitgliedchecked' => '', 'mediumcodierung' => 'AW01',
    'medium' => 'Notfallausweis', 'landAlt' => '', 'land' => 'DE',
    'kontoinhaber' => '', 'konto' => '', 'institution' => '',
    'identifikation' => 'BC-PROBE-' . $id, 'anzahl' => 1,
    'createdOnWebsite' => gmdate('Y-m-d\TH:i:s\Z'), 'anrede' => '',
];

$tokenUrl = 'https://login.microsoftonline.com/' . rawurlencode(env('OAUTH_TENANT_ID')) . '/oauth2/v2.0/token';
$auth = bcProbeRequest($tokenUrl);
$token = $auth['body']['access_token'] ?? null;
if ($auth['http_status'] !== 200 || !is_string($token)) {
    fwrite(STDERR, "OAuth fehlgeschlagen (HTTP {$auth['http_status']}).\n");
    exit(1);
}

$query = '?' . http_build_query(['$filter' => 'id eq ' . $id, '$select' => 'id']);
$before = bcProbeRequest(BC_TEST_ORDERS . $query, $token);
if ($before['http_status'] !== 200 || !isset($before['body']['value']) || !is_array($before['body']['value']) || $before['body']['value'] !== []) {
    fwrite(STDERR, "Vorpruefung fehlgeschlagen oder ID bereits vorhanden (HTTP {$before['http_status']}).\n");
    exit(1);
}

$post = bcProbeRequest(BC_TEST_ORDERS, $token, $payload);
$after = $post['http_status'] >= 200 && $post['http_status'] < 300
    ? bcProbeRequest(BC_TEST_ORDERS . $query, $token)
    : null;
$record = [
    'at' => date('c'),
    'environment' => 'DHS_TEST',
    'company' => 'Deutsche Herzstiftung',
    'request_url' => BC_TEST_ORDERS,
    'request' => $payload,
    'http_status' => $post['http_status'],
    'transport_error' => $post['transport_error'],
    'response_id' => $post['body']['id'] ?? null,
    'error_code' => $post['body']['error']['code'] ?? null,
    'error_message' => isset($post['body']['error']['message'])
        ? mb_substr((string)$post['body']['error']['message'], 0, 1000) : null,
    'verification_http_status' => $after['http_status'] ?? null,
    'verified' => $after !== null && $after['http_status'] === 200 && count($after['body']['value'] ?? []) === 1
        && (int)$after['body']['value'][0]['id'] === $id,
];
$log = BC_PROBE_LOG;
if (!is_dir(dirname($log))) mkdir(dirname($log), 0775, true);
if (file_put_contents($log, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX) === false) {
    fwrite(STDERR, "Protokoll konnte nicht geschrieben werden.\n");
    exit(1);
}
echo json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
$reported = bcProbeReport($record);
exit($record['verified'] && $reported ? 0 : 1);