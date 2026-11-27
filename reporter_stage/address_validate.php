<?php
/**
 * address_validate.php — Google Address Validation API (gemeinsame Logik).
 *
 * Render-frei und ohne Auth — genutzt von der Mitgliederdetailseite
 * (index.php, Aktion validate_address) und vom BC-Datensatzcheck
 * (bc_contacts.php). Benoetigt env() aus config.php.
 * JSON-POST auch fuer die interne AV-API: maximal drei Weiterleitungen auf
 * demselben Host, POST-Body bleibt erhalten, gemeinsames Request-Zeitlimit.
 * Bei Hostwechsel muss der Aufrufer direkt die korrekte API-URL verwenden.
 * Test: php tests/address_http/run.php
 *
 * .env:
 *   GOOGLE_ADDRESS_VALIDATION_KEY=...   (oder GOOGLE_MAPS_API_KEY)
 *   HTTP_CONNECT_TIMEOUT, HTTP_TIMEOUT  (optional)
 */

/**
 * DHS-Konvention: Hausnummer und Buchstaben-Zusatz mit genau einem Leerzeichen
 * trennen, Zusatz IMMER GROSS — egal ob angehaengt oder bereits getrennt
 * ("12a" → "12 A", "12 b" → "12 B"). Das \s* erfasst beide Schreibweisen.
 */
function addrNormalizeHouseNo(string $s): string
{
    return (string)preg_replace_callback(
        '/\b(\d{1,4})\s*([A-Za-z])\b/u',
        static fn(array $m): string => $m[1] . ' ' . strtoupper($m[2]),
        $s
    );
}

/** Liest den konfigurierten Google-API-Schluessel (leer = nicht gesetzt). */
function addrApiKey(): string
{
    return trim(env('GOOGLE_ADDRESS_VALIDATION_KEY', env('GOOGLE_MAPS_API_KEY', '')));
}

/** Standard-HTTP-Timeouts aus der .env. */
function addrTimeouts(): array
{
    return ['connect' => (int)env('HTTP_CONNECT_TIMEOUT', '10'), 'request' => (int)env('HTTP_TIMEOUT', '30')];
}

/**
 * Robustes JSON fuer AJAX-Antworten: ersetzt ungueltiges UTF-8 (statt false zu
 * liefern und einen leeren Body zu erzeugen, der clientseitig JSON.parse sprengt).
 */
function addrJsonEncode(mixed $data): string
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        $json = json_encode(['ok' => false, 'error' => 'JSON-Encoding-Fehler: ' . json_last_error_msg()]);
    }
    return $json !== false ? $json : '{"ok":false,"error":"encoding"}';
}

/** JSON-POST; Weiterleitungen nur auf demselben Host, ohne HTTPS-Downgrade. */
function addrHttpPostJson(string $url, array $payload, array $timeouts): array
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $deadline = microtime(true) + $timeouts['request'];
    for ($redirects = 0; ; $redirects++) {
        $remainingMs = (int)ceil(($deadline - microtime(true)) * 1000);
        if ($remainingMs <= 0) throw new RuntimeException('Zeitlimit der Adresspruefung erreicht.');
        $ch = curl_init($url);
        if ($ch === false) throw new RuntimeException('curl_init fehlgeschlagen.');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT_MS => min($timeouts['connect'] * 1000, $remainingMs),
            CURLOPT_TIMEOUT_MS     => $remainingMs,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $error = curl_error($ch);
        unset($ch);
        if ($body === false) throw new RuntimeException("cURL-Fehler bei der Adresspruefung: {$error}");
        if (!in_array($code, [301, 302, 303, 307, 308], true)) {
            return ['httpCode' => $code, 'responseBody' => (string)$body];
        }
        if ($redirects >= 3) throw new RuntimeException('Zu viele Weiterleitungen der Adresspruefung.');
        $from = parse_url($url);
        $to = parse_url($next);
        if (!$from || !$to || empty($to['host'])
            || !in_array($to['scheme'] ?? '', ['http', 'https'], true)
            || strcasecmp($from['host'] ?? '', $to['host']) !== 0
            || isset($to['user']) || isset($to['pass'])
            || (($from['scheme'] ?? '') === 'https' && $to['scheme'] !== 'https')) {
            throw new RuntimeException('Adresspruefung leitet um (HTTP ' . $code
                . '). Ziel ist nicht auf demselben Host oder nicht sicher. Bitte die direkte API-URL konfigurieren.');
        }
        // Auch bei 301/302/303 muss die API den unveraenderten JSON-POST erhalten.
        $url = $next;
    }
}

/**
 * Prueft eine Adresse gegen die Google Address Validation API und liefert ein
 * Verdikt plus eine ggf. korrigierte/standardisierte Adresse zurueck.
 *
 * @param array{address:string,address2:string,postCode:string,city:string,regionCode:string} $in
 * @return array{ok:bool,hasIssues:bool,verdict:array,formattedAddress:string,original:array,corrected:array,unconfirmed:array}
 */
function validateAddressGoogle(string $apiKey, array $in, array $timeouts): array
{
    $in = [
        'address'    => trim((string)($in['address']    ?? '')),
        'address2'   => trim((string)($in['address2']   ?? '')),
        'postCode'   => trim((string)($in['postCode']   ?? '')),
        'city'       => trim((string)($in['city']       ?? '')),
        'regionCode' => strtoupper(trim((string)($in['regionCode'] ?? ''))),
    ];
    if (strlen($in['regionCode']) !== 2) $in['regionCode'] = 'DE';

    $addressLines = array_values(array_filter(
        [$in['address'], $in['address2']],
        static fn($s) => trim((string)$s) !== ''
    ));

    $payload = ['address' => [
        'regionCode'   => $in['regionCode'],
        'postalCode'   => $in['postCode'],
        'locality'     => $in['city'],
        'addressLines' => $addressLines,
    ]];

    $url = 'https://addressvalidation.googleapis.com/v1:validateAddress?key=' . urlencode($apiKey);
    $res = addrHttpPostJson($url, $payload, $timeouts);
    $data = json_decode($res['responseBody'], true);

    if ($res['httpCode'] >= 400 || !is_array($data)) {
        $msg = (is_array($data) && isset($data['error']['message']))
            ? $data['error']['message']
            : substr($res['responseBody'], 0, 300);
        throw new RuntimeException("Google-API HTTP {$res['httpCode']}: {$msg}");
    }

    $result  = $data['result']  ?? [];
    $verdict = $result['verdict'] ?? [];
    $addr    = $result['address'] ?? [];
    $postal  = $addr['postalAddress'] ?? [];

    $hasIssues = (($verdict['addressComplete'] ?? false) !== true)
        || !empty($verdict['hasUnconfirmedComponents'])
        || !empty($verdict['hasInferredComponents'])
        || !empty($verdict['hasReplacedComponents']);

    $corrLines = $postal['addressLines'] ?? [];
    $corrected = [
        // DHS-Konvention: "12a" → "12 a"
        'address'    => addrNormalizeHouseNo((string)($corrLines[0] ?? '')),
        'address2'   => addrNormalizeHouseNo((string)($corrLines[1] ?? '')),
        'postCode'   => (string)($postal['postalCode'] ?? ''),
        'city'       => (string)($postal['locality'] ?? ''),
        'regionCode' => (string)($postal['regionCode'] ?? $in['regionCode']),
    ];

    $unconfirmed = [];
    foreach ($addr['addressComponents'] ?? [] as $comp) {
        $level = (string)($comp['confirmationLevel'] ?? '');
        if ($level !== '' && $level !== 'CONFIRMED') {
            $unconfirmed[] = [
                'type'  => (string)($comp['componentType'] ?? ''),
                'name'  => (string)($comp['componentName']['text'] ?? ''),
                'level' => $level,
            ];
        }
    }

    return [
        'ok'        => true,
        'hasIssues' => $hasIssues,
        'verdict'   => [
            'addressComplete'          => (bool)($verdict['addressComplete'] ?? false),
            'hasUnconfirmedComponents' => !empty($verdict['hasUnconfirmedComponents']),
            'hasInferredComponents'    => !empty($verdict['hasInferredComponents']),
            'hasReplacedComponents'    => !empty($verdict['hasReplacedComponents']),
            'validationGranularity'    => (string)($verdict['validationGranularity'] ?? ''),
        ],
        'formattedAddress' => addrNormalizeHouseNo((string)($addr['formattedAddress'] ?? '')),
        'original'         => $in,
        'corrected'        => $corrected,
        'unconfirmed'      => $unconfirmed,
    ];
}
