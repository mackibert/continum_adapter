<?php
declare(strict_types=1);

/**
 * API-Integrationstest mit automatischen Assertions.
 *
 * Startet einen lokalen PHP-Server, ruft api.php mit JSON-Requests auf
 * und prueft zentrale Vertragsregeln der Antwort.
 *
 * Aufruf:
 *   php tests/api_integration_tests.php
 */

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Projektpfad konnte nicht ermittelt werden.\n");
    exit(1);
}

$host = '127.0.0.1';
$port = 18081;
$baseUrl = "http://{$host}:{$port}";
$descriptorSpec = [
    0 => ['pipe', 'r'],
    1 => ['file', 'php://temp', 'w+'],
    2 => ['file', 'php://temp', 'w+'],
];

$cmd = 'php -S ' . $host . ':' . $port . ' -t ' . escapeshellarg($root);
$proc = proc_open($cmd, $descriptorSpec, $pipes, $root);
if (!is_resource($proc)) {
    fwrite(STDERR, "Konnte lokalen PHP-Testserver nicht starten.\n");
    exit(1);
}

$shutdown = static function () use (&$proc): void {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
};
register_shutdown_function($shutdown);

// Kurz warten, bis der Testserver antwortet.
$ready = false;
for ($i = 0; $i < 30; $i++) {
    $ctx = stream_context_create(['http' => ['timeout' => 0.3]]);
    $ping = @file_get_contents($baseUrl . '/api.php', false, $ctx);
    if ($ping !== false) {
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    fwrite(STDERR, "Lokaler PHP-Testserver antwortet nicht.\n");
    exit(1);
}

/** @return array{status:int, body:string, json:mixed} */
function postJson(string $url, mixed $payload): array
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('JSON-Encoding fehlgeschlagen.');
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $json,
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ]);

    $body = file_get_contents($url . '/api.php', false, $ctx);
    if ($body === false) {
        throw new RuntimeException('HTTP-Request fehlgeschlagen.');
    }

    $status = 0;
        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?: [])
            : ($http_response_header ?? []);
        foreach ($headers as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            break;
        }
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Antwort ist kein gueltiges JSON-Objekt: ' . $body);
    }

    return ['status' => $status, 'body' => $body, 'json' => $decoded];
}

/** @param array<int,string> $errors */
function assertTrue(bool $cond, string $message, array &$errors): void
{
    if (!$cond) {
        $errors[] = $message;
    }
}

/**
 * @param array<string,mixed> $result
 * @return array<int,string>
 */
function protocolCodes(array $result): array
{
    $codes = [];
    foreach (($result['protocol'] ?? []) as $m) {
        if (is_array($m) && isset($m['code']) && is_string($m['code'])) {
            $codes[] = $m['code'];
        }
    }
    return $codes;
}

$errors = [];

// 1) D-Praefix + PLZ/Ort-Mismatch muss korrigierbar sein.
$r1 = postJson($baseUrl, ['address' => "Klaus Berger\nTorstraße 8\nD-10115 Hamburg"]);
assertTrue($r1['status'] === 200, 'Test 1: HTTP-Status muss 200 sein.', $errors);
assertTrue(($r1['json']['count'] ?? null) === 1, 'Test 1: count muss 1 sein.', $errors);
$res1 = $r1['json']['results'][0] ?? null;
assertTrue(is_array($res1), 'Test 1: Ergebnisobjekt fehlt.', $errors);
if (is_array($res1)) {
    $codes1 = protocolCodes($res1);
    $formatted1 = $res1['corrected']['formatted'] ?? '';
    assertTrue(in_array('plz_prefix', $codes1, true), 'Test 1: plz_prefix fehlt.', $errors);
    assertTrue(in_array('plz_ort_mismatch', $codes1, true), 'Test 1: plz_ort_mismatch fehlt.', $errors);
    assertTrue(str_contains((string) $formatted1, '10115 Berlin'), 'Test 1: Erwartete Korrektur auf 10115 Berlin fehlt.', $errors);
}

// 2) Namenshinweis fuer Ziffern/Code-Symbole ueber API.
$r2 = postJson($baseUrl, ['name' => 'Max_1', 'strasse' => 'Ackerstrasse', 'hausnummer' => '12', 'plz' => '10115', 'ort' => 'Berlin']);
assertTrue($r2['status'] === 200, 'Test 2: HTTP-Status muss 200 sein.', $errors);
$res2 = $r2['json']['results'][0] ?? null;
assertTrue(is_array($res2), 'Test 2: Ergebnisobjekt fehlt.', $errors);
if (is_array($res2)) {
    $codes2 = protocolCodes($res2);
    assertTrue(in_array('name_blocked_chars', $codes2, true), 'Test 2: name_blocked_chars fehlt.', $errors);
    assertTrue(in_array('name_format', $codes2, true), 'Test 2: name_format fehlt.', $errors);
}

// 3) Typografischer Apostroph darf nicht als Formatfehler auftauchen.
$r3 = postJson($baseUrl, ['name' => 'D’Arcy', 'strasse' => 'Ackerstrasse', 'hausnummer' => '12', 'plz' => '10115', 'ort' => 'Berlin']);
assertTrue($r3['status'] === 200, 'Test 3: HTTP-Status muss 200 sein.', $errors);
$res3 = $r3['json']['results'][0] ?? null;
assertTrue(is_array($res3), 'Test 3: Ergebnisobjekt fehlt.', $errors);
if (is_array($res3)) {
    $codes3 = protocolCodes($res3);
    assertTrue(!in_array('name_format', $codes3, true), 'Test 3: name_format darf fuer D’Arcy nicht erscheinen.', $errors);
}

// 4) Mononym mit einem Zeichen soll keinen Laengenfehler erzeugen.
$r4 = postJson($baseUrl, ['name' => 'A', 'strasse' => 'Ackerstrasse', 'hausnummer' => '12', 'plz' => '10115', 'ort' => 'Berlin']);
assertTrue($r4['status'] === 200, 'Test 4: HTTP-Status muss 200 sein.', $errors);
$res4 = $r4['json']['results'][0] ?? null;
assertTrue(is_array($res4), 'Test 4: Ergebnisobjekt fehlt.', $errors);
if (is_array($res4)) {
    $codes4 = protocolCodes($res4);
    assertTrue(!in_array('name_length', $codes4, true), 'Test 4: name_length darf fuer Mononym A nicht erscheinen.', $errors);
}

// 5) Batch-Verarbeitung: zwei Datensaetze liefern count=2.
$r5 = postJson($baseUrl, [
    ['name' => 'Anna Schmidt', 'strasse' => 'Georg-Glock-Straße', 'hausnummer' => '3', 'plz' => '40474', 'ort' => 'Duesseldorf'],
    "Peter Klein\nBahnhofstraße\n99999 Irgendwo",
]);
assertTrue($r5['status'] === 200, 'Test 5: HTTP-Status muss 200 sein.', $errors);
assertTrue(($r5['json']['count'] ?? null) === 2, 'Test 5: count muss 2 sein.', $errors);

// 6) Default-Eigenschaften ohne properties: Str.-Stil + Hausnummernzusatz mit Leerzeichen.
$r6 = postJson($baseUrl, ['name' => 'Max Mustermann', 'strasse' => 'Hauptstrasse', 'hausnummer' => '12a', 'plz' => '10115', 'ort' => 'Berlin']);
assertTrue($r6['status'] === 200, 'Test 6: HTTP-Status muss 200 sein.', $errors);
$res6 = $r6['json']['results'][0] ?? null;
assertTrue(is_array($res6), 'Test 6: Ergebnisobjekt fehlt.', $errors);
if (is_array($res6)) {
    $formatted6 = (string) ($res6['corrected']['formatted'] ?? '');
    assertTrue(str_contains($formatted6, 'HauptStr. 12 A'), 'Test 6: Default-Stil erwartet HauptStr. 12 A.', $errors);
}

// 7) Custom properties: volle Strasse + Hausnummernzusatz ohne Leerzeichen.
$r7 = postJson($baseUrl, [
    'properties' => [
        'street_suffix' => 'strasse',
        'house_number_suffix_space' => false,
    ],
    'name' => 'Max Mustermann',
    'strasse' => 'Hauptstr.',
    'hausnummer' => '12a',
    'plz' => '10115',
    'ort' => 'Berlin',
]);
assertTrue($r7['status'] === 200, 'Test 7: HTTP-Status muss 200 sein.', $errors);
$res7 = $r7['json']['results'][0] ?? null;
assertTrue(is_array($res7), 'Test 7: Ergebnisobjekt fehlt.', $errors);
if (is_array($res7)) {
    $formatted7 = (string) ($res7['corrected']['formatted'] ?? '');
    assertTrue(str_contains($formatted7, 'Hauptstraße 12A'), 'Test 7: Custom-Stil erwartet Hauptstraße 12A.', $errors);
}

// 8) Style str. darf keine gegenteilige Canonical-Meldung ausloesen.
$r8 = postJson($baseUrl, [
    'properties' => [
        'street_suffix' => 'str.',
        'house_number_suffix_space' => true,
    ],
    'name' => 'Max Mustermann',
    'strasse' => 'Pfungstädter Str.',
    'hausnummer' => '12',
    'plz' => '64319',
    'ort' => 'Pfungstadt',
]);
assertTrue($r8['status'] === 200, 'Test 8: HTTP-Status muss 200 sein.', $errors);
$res8 = $r8['json']['results'][0] ?? null;
assertTrue(is_array($res8), 'Test 8: Ergebnisobjekt fehlt.', $errors);
if (is_array($res8)) {
    $codes8 = protocolCodes($res8);
    $formatted8 = (string) ($res8['corrected']['formatted'] ?? '');
    assertTrue(!in_array('street_canonical', $codes8, true), 'Test 8: street_canonical darf nicht erscheinen.', $errors);
    assertTrue(str_contains($formatted8, 'Pfungstädter Str. 12'), 'Test 8: Erwartet Pfungstädter Str. 12.', $errors);
}

if ($errors === []) {
    echo "OK   - API Integrationstests bestanden (8/8)\n";
    exit(0);
}

echo "FAIL - API Integrationstests fehlgeschlagen\n";
foreach ($errors as $e) {
    echo '  * ' . $e . "\n";
}
exit(1);
