<?php
/**
 * Integrationstests fuer navForAdapter.php
 *
 * Nutzung (CLI):
 *
 *   NAV_URL='https://adapter-neu.herzstiftung.de/_/helper/navForAdapter.php' \
 *   TEST_EMAIL_EXISTS='bekannter.member@example.com' \
 *   php test_navForAdapter.php
 *
 * Wenn TEST_EMAIL_EXISTS nicht gesetzt ist, wird der "happy path"-Test
 * uebersprungen, weil wir nicht raten koennen, welche Adresse in der
 * nav-Tabelle existiert.
 *
 * Exit-Code: 0 wenn alle Tests grun, 1 wenn mindestens einer rot.
 */

// ---------- Konfiguration ----------

$baseUrl = getenv('NAV_URL') ?: 'https://adapter-neu.herzstiftung.de/_/helper/navForAdapter.php';
$existingEmail = getenv('TEST_EMAIL_EXISTS') ?: null;
$nonExistingEmail = 'no-such-member-' . bin2hex(random_bytes(8)) . '@nowhere.invalid';
$verbose = getenv('VERBOSE') === '1';

echo "Testing against: $baseUrl\n";
if ($existingEmail) {
    echo "Known member email: $existingEmail\n";
} else {
    echo "Kein TEST_EMAIL_EXISTS gesetzt - happy-path-Test wird uebersprungen\n";
}
echo "\n";

// ---------- HTTP-Helfer ----------

function http_call(string $method, string $url, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(
        ['Origin: https://www.herzstiftung.de'],
        $headers
    ));
    curl_setopt($ch, CURLOPT_HEADER, true);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $rawHeaders = substr($raw, 0, $hdrSize);
    $body = substr($raw, $hdrSize);
    $err  = curl_error($ch);
    curl_close($ch);

    return [
        'code'    => $code,
        'body'    => $body,
        'headers' => $rawHeaders,
        'error'   => $err,
    ];
}

function http_get(string $url, ?string $name = null): array
{
    if ($name !== null) {
        $url .= (strpos($url, '?') === false ? '?' : '&') . 'name=' . urlencode($name);
    }
    return http_call('GET', $url);
}

function http_options(string $url): array
{
    return http_call('OPTIONS', $url, [
        'Access-Control-Request-Method: GET',
        'Access-Control-Request-Headers: Content-Type',
    ]);
}

// ---------- Assertions ----------

class AssertionFail extends Exception {}

function assertSame($expected, $actual, string $msg): void
{
    if ($expected !== $actual) {
        throw new AssertionFail("$msg\n  expected: " . var_export($expected, true)
            . "\n  actual:   " . var_export($actual, true));
    }
}

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new AssertionFail($msg);
    }
}

function assertNull($val, string $msg): void
{
    if ($val !== null) {
        throw new AssertionFail("$msg\n  expected null, got: " . var_export($val, true));
    }
}

function assertNotNull($val, string $msg): void
{
    if ($val === null) {
        throw new AssertionFail("$msg\n  expected non-null, got null");
    }
}

function assertContains(string $needle, string $haystack, string $msg): void
{
    if (strpos($haystack, $needle) === false) {
        throw new AssertionFail("$msg\n  needle: $needle\n  haystack: " . substr($haystack, 0, 200));
    }
}

function assertNotContains(string $needle, string $haystack, string $msg): void
{
    if (strpos($haystack, $needle) !== false) {
        throw new AssertionFail("$msg\n  found '$needle' in: " . substr($haystack, 0, 200));
    }
}

// ---------- Tests ----------

$tests = [];

$tests['existierende E-Mail liefert Member-Daten als JSON-Objekt'] = function () use ($baseUrl, $existingEmail) {
    if (!$existingEmail) {
        echo "  SKIP (TEST_EMAIL_EXISTS nicht gesetzt)\n";
        return;
    }
    $res = http_get($baseUrl, $existingEmail);
    assertSame(200, $res['code'], 'HTTP-Status 200');
    $json = json_decode($res['body'], true);
    assertNotNull($json, 'Response ist valides JSON-Objekt');
    assertSame($existingEmail, $json['email'] ?? null, 'email-Feld matcht Suchadresse');
    assertTrue(isset($json['firstname']), 'firstname vorhanden');
    assertTrue(isset($json['lastname']),  'lastname vorhanden');
    assertSame(1, $json['cnt'] ?? null, 'cnt = 1 bei Treffer');
};

$tests['nicht existierende E-Mail liefert JSON null'] = function () use ($baseUrl, $nonExistingEmail) {
    $res = http_get($baseUrl, $nonExistingEmail);
    assertSame(200, $res['code'], 'HTTP-Status 200');
    $json = json_decode($res['body'], true);
    assertSame(JSON_ERROR_NONE, json_last_error(), 'Body ist valides JSON');
    assertNull($json, 'JSON-Body ist null');
};

$tests['fehlender name-Parameter liefert JSON null (kein 500)'] = function () use ($baseUrl) {
    $res = http_get($baseUrl);
    assertSame(200, $res['code'], 'HTTP-Status 200');
    $json = json_decode($res['body'], true);
    assertSame(JSON_ERROR_NONE, json_last_error(), 'Body ist valides JSON');
    assertNull($json, 'JSON-Body ist null');
};

$tests['leerer name-Parameter liefert JSON null'] = function () use ($baseUrl) {
    $res = http_get($baseUrl, '');
    assertSame(200, $res['code'], 'HTTP-Status 200');
    $json = json_decode($res['body'], true);
    assertNull($json, 'JSON-Body ist null');
};

$tests['SQL-Injection-Versuch leakt keine Daten'] = function () use ($baseUrl) {
    // Klassischer Payload: wenn die Query nicht prepared waere, wuerde
    // " ' OR '1'='1 " die WHERE-Bedingung auf "immer wahr" setzen und mit
    // LIMIT 1 den ersten Treffer aus der Tabelle ausliefern - ein Daten-Leak.
    $res = http_get($baseUrl, "' OR '1'='1");
    assertSame(200, $res['code'], 'HTTP-Status 200');
    $json = json_decode($res['body'], true);
    assertSame(JSON_ERROR_NONE, json_last_error(), 'Body ist valides JSON');
    assertNull($json, 'Kein Treffer - kein Datenleak');
};

$tests['UNION-basierte Injection liefert ebenfalls null'] = function () use ($baseUrl) {
    $payload = "x' UNION SELECT 1,2,3,4,5,6,7,8 -- ";
    $res = http_get($baseUrl, $payload);
    assertSame(200, $res['code'], 'HTTP-Status 200');
    $json = json_decode($res['body'], true);
    assertSame(JSON_ERROR_NONE, json_last_error(), 'Body ist valides JSON');
    assertNull($json, 'Kein UNION-Leak');
};

$tests['Response ist sauberes JSON ohne PHP-Warnings'] = function () use ($baseUrl, $nonExistingEmail) {
    $res = http_get($baseUrl, $nonExistingEmail);
    $body = $res['body'];
    assertNotContains('Warning',  $body, 'Kein "Warning" im Body');
    assertNotContains('Notice',   $body, 'Kein "Notice" im Body');
    assertNotContains('Fatal',    $body, 'Kein "Fatal" im Body');
    assertNotContains('<br',      $body, 'Kein HTML-Fragment im Body');
    assertNotContains('Stack trace', $body, 'Kein Stacktrace im Body');
};

$tests['Content-Type-Header ist application/json'] = function () use ($baseUrl, $nonExistingEmail) {
    $res = http_get($baseUrl, $nonExistingEmail);
    assertContains('Content-Type: application/json', $res['headers'], 'JSON-Content-Type gesetzt');
};

$tests['OPTIONS-Preflight liefert 200 mit CORS-Headern'] = function () use ($baseUrl) {
    $res = http_options($baseUrl);
    // Manche Webserver liefern 204 fuer OPTIONS - 200 ist hier explizit
    // im Skript via exit(0), was wiederum 200 ergibt.
    assertTrue($res['code'] === 200 || $res['code'] === 204, 'HTTP 200 oder 204, got ' . $res['code']);
    assertContains('Access-Control-Allow-Origin',  $res['headers'], 'CORS-Origin-Header');
    assertContains('Access-Control-Allow-Methods', $res['headers'], 'CORS-Methods-Header');
};

// ---------- Runner ----------

$pass = 0;
$fail = 0;
foreach ($tests as $name => $fn) {
    echo "Test: $name\n";
    try {
        $fn();
        echo "  PASS\n";
        $pass++;
    } catch (AssertionFail $e) {
        echo "  FAIL: " . $e->getMessage() . "\n";
        $fail++;
    } catch (Throwable $e) {
        echo "  ERROR: " . $e->getMessage() . "\n";
        $fail++;
    }
    if ($verbose) {
        echo "\n";
    }
}

echo "\n----------------------------------------\n";
echo "Ergebnis: $pass passed, $fail failed\n";
echo "----------------------------------------\n";
exit($fail > 0 ? 1 : 0);
