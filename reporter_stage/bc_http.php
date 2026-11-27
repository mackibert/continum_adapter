<?php
/**
 * Gemeinsame BC-Konfiguration und HTTP-Funktionen (ohne Controller/Session).
 * config.php wird vom jeweiligen Einstiegspunkt geladen.
 */

const BC_DEFAULT_READ_BASE =
    'https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0'
    . '/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)';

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
    $vals = $resolved['values'];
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
            'tenant_id' => $vals['OAUTH_TENANT_ID'],
            'client_id' => $vals['OAUTH_CLIENT_ID'],
            'client_secret' => $vals['OAUTH_CLIENT_SECRET'],
            'scope' => $vals['OAUTH_SCOPE'] !== '' ? $vals['OAUTH_SCOPE'] : 'https://api.businesscentral.dynamics.com/.default',
        ],
        'read_base' => $vals['BC_READ_BASE'] !== '' ? $vals['BC_READ_BASE'] : BC_DEFAULT_READ_BASE,
        'timeouts' => ['connect' => (int)env('HTTP_CONNECT_TIMEOUT', '10'), 'request' => (int)env('HTTP_TIMEOUT', '30')],
    ];
}

function bcGetAccessToken(array $config): string
{
    $tokenUrl = 'https://login.microsoftonline.com/' . $config['oauth']['tenant_id'] . '/oauth2/v2.0/token';
    $ch = curl_init($tokenUrl);
    if ($ch === false) throw new RuntimeException('curl_init fuer Token fehlgeschlagen.');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $config['oauth']['client_id'],
            'client_secret' => $config['oauth']['client_secret'],
            'scope' => $config['oauth']['scope'],
        ]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_CONNECTTIMEOUT => $config['timeouts']['connect'],
        CURLOPT_TIMEOUT => $config['timeouts']['request'],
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
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => $timeouts['connect'],
        CURLOPT_TIMEOUT => $timeouts['request'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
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

function bcEntityBaseUrl(string $base, string $entity): string
{
    $base = rtrim($base, '/');
    if (!in_array($entity, ['companies', 'subscriptions'], true)) return $base;
    $root = preg_replace('#/companies\([^/]+\)$#i', '', $base);
    return is_string($root) && $root !== '' ? $root : $base;
}
