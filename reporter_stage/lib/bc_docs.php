<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bc_http.php';

function bcDocsExamples(): array
{
    return [
        'general' => ['title' => 'Verfügbare Schnittstellen', 'operation' => 'service', 'request' =>
            "GET {API_ROOT}\nAccept: application/json\nAuthorization: Bearer {ACCESS_TOKEN}"],
        'connect' => ['title' => 'OAuth und Verbindungstest', 'operation' => 'service', 'request' =>
            "POST https://login.microsoftonline.com/{OAUTH_TENANT_ID}/oauth2/v2.0/token\nContent-Type: application/x-www-form-urlencoded\n\n"
            . "grant_type=client_credentials&client_id={OAUTH_CLIENT_ID}&client_secret={OAUTH_CLIENT_SECRET}&scope=https%3A%2F%2Fapi.businesscentral.dynamics.com%2F.default\n\n"
            . "GET {API_ROOT}\nAccept: application/json\nAuthorization: Bearer {ACCESS_TOKEN}"],
        'read' => ['title' => 'Kontakte lesen', 'operation' => 'entity', 'request' =>
            "GET {BC_READ_BASE}/contacts?\$select=no,firstName,surname,eMail&\$top=5\nAccept: application/json\nAuthorization: Bearer {ACCESS_TOKEN}\nPrefer: odata.maxpagesize=5"],
        'write' => ['title' => 'Order anlegen – nur Vorlage', 'operation' => null, 'request' =>
            "POST {ORDER_SYNC_BC_API_URL}\nContent-Type: application/json\nAuthorization: Bearer {ACCESS_TOKEN}\n\n"
            . "{\n  \"id\": 123456,\n  \"identifikation\": \"BEISPIEL-NICHT-SENDEN\",\n  \"vorname\": \"Erika\",\n  \"nachname\": \"Muster\",\n  \"email\": \"erika@example.invalid\",\n  \"medium\": \"BEISPIELCODE\",\n  \"anzahl\": 1\n}"],
        'models' => ['title' => 'OData-Metadaten lesen', 'operation' => 'metadata', 'request' =>
            "GET {API_ROOT}/\$metadata\nAccept: application/xml\nAuthorization: Bearer {ACCESS_TOKEN}"],
    ];
}

function bcDocsRequest(array $config, array $input): array
{
    $base = rtrim($config['read_base'], '/');
    $parts = parse_url($base);
    if (!$parts || ($parts['scheme'] ?? '') !== 'https'
        || ($parts['host'] ?? '') !== 'api.businesscentral.dynamics.com'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
        || isset($parts['query']) || isset($parts['fragment'])
        || !preg_match('#^/v2\.0/[A-Za-z0-9_./-]+/api/[A-Za-z0-9_./-]+/companies\([a-fA-F0-9-]{36}\)$#D', $parts['path'] ?? '')
        || str_contains($parts['path'], '..')) {
        throw new InvalidArgumentException('Der Playground benötigt eine HTTPS-BC_READ_BASE auf api.businesscentral.dynamics.com mit Company-ID.');
    }
    if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $config['oauth']['tenant_id'])) {
        throw new InvalidArgumentException('Ungültige OAuth-Tenant-ID für den Playground.');
    }
    $operation = $input['operation'] ?? '';
    $root = bcEntityBaseUrl($base, 'companies');
    if ($operation === 'service') return ['url' => $root, 'accept' => 'application/json'];
    if ($operation === 'metadata') return ['url' => $root . '/$metadata', 'accept' => 'application/xml'];
    if ($operation !== 'entity') throw new InvalidArgumentException('Nur Service-Dokument, Metadaten und lesende Entity-Abfragen sind erlaubt.');
    $entity = $input['entity'] ?? '';
    if (!in_array($entity, ['contacts', 'orders', 'companies', 'members', 'streetdirectories', 'subscriptions'], true)) {
        throw new InvalidArgumentException('Unbekanntes BC-Entity-Set.');
    }
    $top = filter_var($input['top'] ?? '5', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25]]);
    if ($top === false) throw new InvalidArgumentException('$top muss zwischen 1 und 25 liegen.');
    $query = ['$top' => $top];
    foreach (['select', 'filter', 'orderby'] as $name) {
        $value = $input[$name] ?? '';
        if (!is_string($value) || strlen($value) > 1000 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('Ungültiger OData-Parameter: ' . $name);
        }
        $value = trim($value);
        if ($value === '') continue;
        if ($name === 'select' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\s*,\s*[A-Za-z_][A-Za-z0-9_]*)*$/D', $value)) {
            throw new InvalidArgumentException('$select erwartet eine Liste von Feldnamen.');
        }
        if ($name === 'orderby' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?: (?:asc|desc))?(?:\s*,\s*[A-Za-z_][A-Za-z0-9_]*(?: (?:asc|desc))?)*$/D', $value)) {
            throw new InvalidArgumentException('$orderby erwartet Feldnamen mit optional asc oder desc.');
        }
        $query['$' . $name] = $value;
    }
    return [
        'url' => bcEntityBaseUrl($base, $entity) . '/' . $entity . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
        'accept' => 'application/json',
    ];
}

function bcDocsExecute(array $input): array
{
    $config = bcBuildConfig();
    $request = bcDocsRequest($config, $input);
    $timeouts = ['connect' => max(1, min(10, $config['timeouts']['connect'])), 'request' => max(1, min(30, $config['timeouts']['request']))];
    $config['timeouts'] = $timeouts;
    $start = microtime(true);
    $token = bcGetAccessToken($config);
    $response = bcHttpGet($request['url'], $token, $timeouts, [
        'Accept: ' . $request['accept'], 'Prefer: odata.maxpagesize=25',
    ]);
    $secrets = array_values(array_filter([$token, $config['oauth']['client_secret']], static fn(string $value): bool => $value !== ''));
    $body = str_replace($secrets, '[REDACTED]', $response['responseBody']);
    $data = json_decode($body, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        $body = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    $truncated = strlen($body) > 131072;
    if ($truncated) $body = mb_strcut($body, 0, 131072, 'UTF-8');
    return [
        'url' => $request['url'], 'status' => $response['httpCode'], 'body' => $body,
        'truncated' => $truncated, 'milliseconds' => (int)round((microtime(true) - $start) * 1000),
    ];
}
