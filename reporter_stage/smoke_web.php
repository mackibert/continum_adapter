<?php
/**
 * smoke_web.php — Browserloser Smoke-Test der öffentlichen herzstiftung.de-Seiten.
 *
 * Ersetzt den Playwright/Chromium-Lauf auf Servern, wo kein Browser startet
 * (fehlende System-Libs, kein root). Prüft per cURL exakt dieselben Seiten und
 * Kriterien wie tests/herzstiftung_smoke.spec.js — die Seiten sind server-
 * gerendert (TYPO3), Titel/H1 stehen also im rohen HTML.
 *
 * Reine Funktionen, keine Auth, keine HTML-Ausgabe — Web-Trigger (index.php,
 * tests.php) und CLI/Cron nutzen dieselbe Logik (wie smoke_check.php).
 *
 * Rückgabe von smokeWebRun() ist formatgleich zum Playwright-Reporter
 * (tests/reporter.js): { run_at, triggered_by, total_tests, passed, failed,
 * duration_ms, results:[{name,status,duration_ms,error}] } — passt damit direkt
 * in ensureSmokeTable()/insertSmokeRun() und die Anzeige in tests.php.
 */

/** Basis-URL (per Umgebungsvariable übersteuerbar, sonst Live-Site). */
function smokeWebBase(): string
{
    $b = getenv('SMOKE_BASE_URL');
    return rtrim($b !== false && $b !== '' ? $b : 'https://herzstiftung.de', '/');
}

/**
 * Definition der Prüfungen — 1:1 zu herzstiftung_smoke.spec.js.
 * Schlüssel je Seite: name, path, title (exakt), optional h1 (Presence),
 * h1_equals, h1_contains, search_input, structure.
 */
function smokeWebChecks(): array
{
    return [
        [
            'name'      => 'Startseite lädt korrekt',
            'path'      => '/',
            'title'     => 'Deutsche Herzstiftung e.V.',
            'h1'        => true,
            'structure' => true,
        ],
        [
            'name'        => 'Mitgliedschaft-Seite lädt korrekt',
            'path'        => '/mitgliedschaft',
            'title'       => 'Mitglied werden | Herzstiftung',
            'h1_contains' => 'Herz',
            'structure'   => true,
        ],
        [
            'name'        => 'Spendenseite lädt korrekt',
            'path'        => '/spenden',
            'title'       => 'Jetzt spenden! | Deutsche Herzstiftung e.V.',
            'h1_contains' => 'spenden',
            'structure'   => true,
        ],
        [
            'name'         => 'Suchseite lädt korrekt',
            'path'         => '/suche',
            'title'        => 'Suche | Deutsche Herzstiftung e.V.',
            'h1_equals'    => 'Suche',
            'search_input' => true,
            'structure'    => true,
        ],
        [
            'name'      => 'Veranstaltungsseite lädt korrekt',
            'path'      => '/service-und-aktuelles/herztermine-und-veranstaltungen',
            'title'     => 'Veranstaltungen | Deutsche Herzstiftung e.V.',
            'h1_equals' => 'Veranstaltungen',
            'structure' => true,
        ],
    ];
}

/** HTTP-GET einer Seite. Rückgabe: [status(int), html(string), error(?string)]. */
function smokeWebFetch(string $url): array
{
    $ua = 'Mozilla/5.0 (compatible; DHS-SmokeCheck/1.0; +https://herzstiftung.de)';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_ENCODING       => '',            // gzip/deflate akzeptieren
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $html = curl_exec($ch);
        $err  = $html === false ? curl_error($ch) : null;
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // curl_close() ist seit PHP 8.0 wirkungslos / ab 8.5 deprecated — weggelassen.
        return [$code, (string)$html, $err];
    }

    // Fallback ohne cURL
    $ctx = stream_context_create(['http' => [
        'method'        => 'GET',
        'timeout'       => 20,
        'follow_location'=> 1,
        'max_redirects' => 5,
        'header'        => "User-Agent: $ua\r\n",
    ]]);
    $html    = @file_get_contents($url, false, $ctx);
    $headers = function_exists('http_get_last_response_headers')
        ? (http_get_last_response_headers() ?: [])
        : ($http_response_header ?? []);
    $code = 0;
    if (isset($headers[0]) && preg_match('#\s(\d{3})\s#', $headers[0], $m)) {
        $code = (int)$m[1];
    }
    return [$code, (string)($html ?: ''), $html === false ? 'Verbindung fehlgeschlagen' : null];
}

/** Extrahiert den <title>-Inhalt (dekodiert, getrimmt) oder null. */
function smokeWebTitle(string $html): ?string
{
    if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
        return trim(html_entity_decode(preg_replace('/\s+/', ' ', $m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    return null;
}

/** Extrahiert den Text des ersten <h1> (Tags entfernt) oder null. */
function smokeWebH1(string $html): ?string
{
    if (preg_match('#<h1[^>]*>(.*?)</h1>#is', $html, $m)) {
        $text = strip_tags($m[1]);
        return trim(html_entity_decode(preg_replace('/\s+/', ' ', $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    return null;
}

/** true, wenn (header ODER nav) UND footer im Markup vorhanden sind. */
function smokeWebHasStructure(string $html): bool
{
    $hasHeaderOrNav = preg_match('#<(header|nav)[\s>]#i', $html) === 1;
    $hasFooter      = preg_match('#<footer[\s>]#i', $html) === 1;
    return $hasHeaderOrNav && $hasFooter;
}

/** true, wenn ein Such-Eingabefeld vorhanden ist. */
function smokeWebHasSearchInput(string $html): bool
{
    if (preg_match('#<input[^>]*type=["\']search["\']#i', $html)) return true;
    if (preg_match('#<input[^>]*name=["\'][^"\']*(search|such)[^"\']*["\']#i', $html)) return true;
    return false;
}

/**
 * Führt eine einzelne Prüfung aus.
 * Rückgabe: ['name','status'=>'pass'|'fail','duration_ms','error'=>?string].
 */
function smokeWebCheckOne(array $c): array
{
    $t0   = microtime(true);
    $url  = smokeWebBase() . $c['path'];
    $fail = [];

    [$code, $html, $netErr] = smokeWebFetch($url);

    if ($netErr !== null) {
        $fail[] = "Abruf fehlgeschlagen: $netErr";
    } elseif ($code !== 200) {
        $fail[] = "HTTP $code (erwartet 200)";
    } else {
        if (isset($c['title'])) {
            $title = smokeWebTitle($html);
            if ($title !== $c['title']) {
                $fail[] = 'Titel [' . ($title ?? '—') . '] != erwartet [' . $c['title'] . ']';
            }
        }
        $needH1 = !empty($c['h1']) || isset($c['h1_equals']) || isset($c['h1_contains']);
        if ($needH1) {
            $h1 = smokeWebH1($html);
            if ($h1 === null || $h1 === '') {
                $fail[] = 'Kein <h1> gefunden';
            } else {
                if (isset($c['h1_equals']) && mb_strtolower($h1) !== mb_strtolower($c['h1_equals'])) {
                    $fail[] = 'H1 [' . $h1 . '] != [' . $c['h1_equals'] . ']';
                }
                if (isset($c['h1_contains']) && mb_stripos($h1, $c['h1_contains']) === false) {
                    $fail[] = 'H1 [' . $h1 . '] enthält nicht [' . $c['h1_contains'] . ']';
                }
            }
        }
        if (!empty($c['search_input']) && !smokeWebHasSearchInput($html)) {
            $fail[] = 'Kein Such-Eingabefeld gefunden';
        }
        if (!empty($c['structure']) && !smokeWebHasStructure($html)) {
            $fail[] = 'Header/Nav oder Footer fehlt';
        }
    }

    return [
        'name'        => $c['name'],
        'status'      => $fail ? 'fail' : 'pass',
        'duration_ms' => (int)round((microtime(true) - $t0) * 1000),
        'error'       => $fail ? implode(' · ', $fail) : null,
    ];
}

/**
 * Führt alle Prüfungen aus und liefert das reporter-kompatible Payload.
 * @param string $triggeredBy z.B. 'manual' | 'schedule'
 */
function smokeWebRun(string $triggeredBy = 'manual'): array
{
    $t0      = microtime(true);
    $results = [];
    foreach (smokeWebChecks() as $c) {
        $results[] = smokeWebCheckOne($c);
    }
    $passed = count(array_filter($results, fn($r) => $r['status'] === 'pass'));

    return [
        'run_at'       => date('c'),
        'triggered_by' => $triggeredBy,
        'total_tests'  => count($results),
        'passed'       => $passed,
        'failed'       => count($results) - $passed,
        'duration_ms'  => (int)round((microtime(true) - $t0) * 1000),
        'results'      => $results,
        'engine'       => 'php-curl',   // Herkunft kenntlich (Nicht-Playwright)
    ];
}

// ── CLI/Cron: direkt ausführbar ohne config.php ────────────────────────────────
// Schreibt test-results/smoke-latest.json (wie der Playwright-Reporter) und gibt
// das Payload als JSON auf stdout aus. Exit-Code 0 nur bei 0 Fehlern.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $by      = getenv('SMOKE_TRIGGERED_BY') ?: 'schedule';
    $payload = smokeWebRun($by);

    $outFile = __DIR__ . '/test-results/smoke-latest.json';
    if (!is_dir(dirname($outFile))) @mkdir(dirname($outFile), 0775, true);
    @file_put_contents($outFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    fwrite(STDOUT, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    exit($payload['failed'] === 0 ? 0 : 1);
}
