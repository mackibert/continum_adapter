<?php
/** Shared read-only Business Central availability probe for Check-BC-Avail and monitoring. */
require_once __DIR__ . '/bc_member_lookup.php';

const BC_AVAIL_ENTITIES = [
    'contacts' => 'Contacts',
    'orders' => 'Orders (GET)',
    'companies' => 'Companies',
    'members' => 'Members',
    'streetdirectories' => 'Street Directories',
    'subscriptions' => 'Subscriptions',
];

function bcAvailToken(array $config): array
{
    $url = 'https://login.microsoftonline.com/' . rawurlencode($config['oauth']['tenant_id']) . '/oauth2/v2.0/token';
    $curl = curl_init($url);
    if ($curl === false) throw new RuntimeException('cURL konnte für den OAuth-Test nicht initialisiert werden.');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $config['oauth']['client_id'],
            'client_secret' => $config['oauth']['client_secret'],
            'scope' => $config['oauth']['scope'],
        ]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => min(10, $config['timeouts']['connect']),
        CURLOPT_TIMEOUT => min(15, $config['timeouts']['request']),
    ]);
    $started = microtime(true);
    $body = curl_exec($curl);
    $curlError = curl_error($curl);
    $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $ms = (int)round((microtime(true) - $started) * 1000);
    if ($body === false) throw new RuntimeException('OAuth cURL-Fehler: ' . $curlError);
    $response = json_decode((string)$body, true);
    if ($http < 200 || $http >= 300 || !is_array($response) || empty($response['access_token'])) {
        $reason = is_array($response) ? (string)($response['error_description'] ?? $response['error'] ?? 'Kein Access Token in der Antwort.') : 'Ungültige OAuth-JSON-Antwort.';
        return ['ok' => false, 'http' => $http, 'ms' => $ms, 'detail' => mb_substr($reason, 0, 500), 'token' => null];
    }
    return ['ok' => true, 'http' => $http, 'ms' => $ms, 'detail' => 'Access Token erhalten (Wert wird nicht angezeigt).', 'token' => (string)$response['access_token']];
}

function bcAvailGet(string $url, string $token, array $timeouts): array
{
    $curl = curl_init($url);
    if ($curl === false) return ['ok' => false, 'http' => null, 'ms' => 0, 'detail' => 'cURL konnte nicht initialisiert werden.'];
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
        CURLOPT_CONNECTTIMEOUT => min(10, $timeouts['connect']),
        CURLOPT_TIMEOUT => min(15, $timeouts['request']),
    ]);
    $started = microtime(true);
    $body = curl_exec($curl);
    $curlError = curl_error($curl);
    $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $ms = (int)round((microtime(true) - $started) * 1000);
    if ($body === false) return ['ok' => false, 'http' => $http ?: null, 'ms' => $ms, 'detail' => 'cURL: ' . $curlError];
    if ($http < 200 || $http >= 300) {
        $decoded = json_decode((string)$body, true);
        $message = is_array($decoded) ? (string)($decoded['error']['message'] ?? $decoded['error_description'] ?? '') : '';
        return ['ok' => false, 'http' => $http, 'ms' => $ms, 'detail' => $message !== '' ? mb_substr($message, 0, 500) : 'BC hat einen Fehlerstatus geliefert.'];
    }
    $decoded = json_decode((string)$body, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || !isset($decoded['value']) || !is_array($decoded['value'])) {
        return ['ok' => false, 'http' => $http, 'ms' => $ms, 'detail' => 'HTTP erfolgreich, aber Antwort ist kein erwartetes OData-JSON-Service-Dokument/Collection-Objekt.'];
    }
    return ['ok' => true, 'http' => $http, 'ms' => $ms, 'detail' => 'Read-only-Request erfolgreich · ' . count($decoded['value']) . ' Einträge in der Probeantwort'];
}

function bcAvailServiceRoot(string $readBase): string
{
    $root = preg_replace('#/companies\([^/]+\)/?$#i', '', rtrim($readBase, '/'));
    return is_string($root) && $root !== '' ? $root : rtrim($readBase, '/');
}

/** Runs exactly the read-only OAuth, service-document and entity probes shown in Check-BC-Avail. */
function bcAvailRun(array $options = []): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('PHP-cURL ist auf diesem Server nicht aktiviert.');
    $config = bcmlConfig(array_replace(['connect_timeout' => 5, 'timeout' => 12], $options));
    $started = microtime(true);
    $tokenResult = bcAvailToken($config);
    $oauthCheck = $tokenResult;
    unset($oauthCheck['token']);
    $checks = [[
        'name' => 'OAuth Client Credentials',
        'method' => 'POST',
        'path' => '/{tenant}/oauth2/v2.0/token',
        ...$oauthCheck,
    ]];

    $entityChecks = [];
    $serviceOk = false;
    if (!$tokenResult['ok']) {
        foreach (['API-Service-Dokument', ...array_values(BC_AVAIL_ENTITIES)] as $name) {
            $check = ['name' => $name, 'method' => 'GET', 'path' => '—', 'ok' => false, 'http' => null, 'ms' => 0, 'detail' => 'Übersprungen: OAuth-Token konnte nicht bezogen werden.'];
            $checks[] = $check;
            if ($name !== 'API-Service-Dokument') $entityChecks[] = $check;
        }
    } else {
        $token = $tokenResult['token'];
        $serviceRoot = bcAvailServiceRoot($config['read_base']);
        $serviceCheck = [
            'name' => 'API-Service-Dokument',
            'method' => 'GET',
            'path' => $serviceRoot,
            ...bcAvailGet($serviceRoot, $token, $config['timeouts']),
        ];
        $checks[] = $serviceCheck;
        $serviceOk = $serviceCheck['ok'];

        $entityBase = rtrim($config['read_base'], '/');
        $selectFields = [
            'orders' => 'id',
            'companies' => 'id',
            'streetdirectories' => 'systemId',
            'subscriptions' => 'subscriptionId',
        ];
        foreach (BC_AVAIL_ENTITIES as $entity => $name) {
            $select = $selectFields[$entity] ?? 'no';
            $rootEntity = in_array($entity, ['companies', 'subscriptions'], true);
            $urlBase = $rootEntity ? $serviceRoot : $entityBase;
            $url = $urlBase . '/' . rawurlencode($entity) . '?' . http_build_query(['$top' => 0, '$select' => $select]);
            $check = [
                'name' => $name,
                'method' => 'GET',
                'path' => ($rootEntity ? '' : '/companies({id})') . '/' . $entity . '?$top=0&$select=' . $select,
                ...bcAvailGet($url, $token, $config['timeouts']),
            ];
            $checks[] = $check;
            $entityChecks[] = $check;
        }
    }

    $failed = count(array_filter($checks, static fn(array $check): bool => empty($check['ok'])));
    return [
        'ok' => $failed === 0,
        'oauth_ok' => $tokenResult['ok'],
        'service_ok' => $serviceOk,
        'entities_ok' => count(array_filter($entityChecks, static fn(array $check): bool => !empty($check['ok']))),
        'entities_total' => count(BC_AVAIL_ENTITIES),
        'failed' => $failed,
        'duration_ms' => (int)round((microtime(true) - $started) * 1000),
        'checks' => $checks,
    ];
}
