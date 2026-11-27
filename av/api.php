<?php
declare(strict_types=1);

/**
 * JSON-Schnittstelle zur Adressvalidierung.
 *
 * Aufruf:  POST /api.php   mit JSON-Body
 *   - Ein Datensatz:   { "name": "...", "strasse": "...", "plz": "...", "ort": "..." }
 *   - Mehrere:         [ {...}, {...} ]  oder  [ "Max Mustermann\nAckerstr. 1\n10115 Berlin", ... ]
 *   - Freitext-Feld:   { "address": "Max...\nAckerstr. 1\n10115 Berlin" }
 *   - Zeilen-Array:    { "lines": ["Max...", "Ackerstr. 1", "10115 Berlin"] }
 *
 * Antwort (JSON):
 *   { "count": N, "results": [ { input, status, corrected{…}, protocol[…] } ] }
 *     corrected : korrigierter Datensatz (Felder + normgerechte "formatted"-Anschrift)
 *     protocol  : Liste der durchgefuehrten Pruefungen/Korrekturen (level, code, message)
 */

require_once __DIR__ . '/src/Validator.php';

mb_internal_encoding('UTF-8');

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// Preflight
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/** Sauberer JSON-Fehler + Ende. */
function fail(int $code, string $msg): never
{
    http_response_code($code);
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// --- Repositories laden ----------------------------------------------------
try {
    $plz = new PlzRepository(__DIR__ . '/data/plz_ort.csv');
} catch (Throwable $e) {
    fail(500, 'PLZ-Datenbasis nicht ladbar: ' . $e->getMessage());
}
$streetDat = __DIR__ . '/data/streets.dat';
$streets = null;
if (is_readable($streetDat)) {
    try { $streets = new StreetRepository($streetDat); } catch (Throwable $e) { $streets = null; }
}
$requestProperties = Validator::defaultProperties();
$validator = null;

// --- Eingabe einlesen ------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rawBody = file_get_contents('php://input') ?: '';

if ($method === 'GET' && $rawBody === '' && !isset($_GET['address'])) {
    // Kurze Nutzungshilfe
    echo json_encode([
        'service' => 'AddressValidator API',
        'usage'   => 'POST JSON: ein Objekt, ein Array von Objekten, oder ein Array von Adress-Strings.',
        'fields'  => ['name', 'zusatz', 'strasse', 'hausnummer', 'plz', 'ort', 'land',
                      'address (Freitext, mehrzeilig)', 'lines (Array)'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

$items = null;
if ($rawBody !== '') {
    $decoded = json_decode($rawBody, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        if (is_array($decoded) && !array_is_list($decoded)) {
            if (isset($decoded['properties']) && is_array($decoded['properties'])) {
                $requestProperties = array_merge($requestProperties, $decoded['properties']);
            }

            // Optionales Envelope-Format: { properties, items|records|data }
            if (isset($decoded['items']) && is_array($decoded['items'])) {
                $items = $decoded['items'];
            } elseif (isset($decoded['records']) && is_array($decoded['records'])) {
                $items = $decoded['records'];
            } elseif (isset($decoded['data']) && is_array($decoded['data'])) {
                $items = $decoded['data'];
            } else {
                // Einzelnes Objekt mit optionalem "properties"-Block.
                $single = $decoded;
                unset($single['properties']);
                $items = [$single];
            }
        } else {
            // Liste von Datensaetzen
            $items = (is_array($decoded) && array_is_list($decoded)) ? $decoded : [$decoded];
        }
    } else {
        // Kein JSON: als Freitext behandeln (Bloecke durch Leerzeile getrennt)
        $items = array_map(fn($l) => implode("\n", $l), Validator::splitRecords($rawBody));
    }
} elseif (isset($_GET['address'])) {
    $items = [$_GET['address']];
} elseif (!empty($_POST['addresses'])) {
    $items = array_map(fn($l) => implode("\n", $l), Validator::splitRecords((string) $_POST['addresses']));
}

if (!is_array($items) || $items === []) {
    fail(400, 'Keine Adressdaten uebergeben.');
}
if (count($items) > 1000) {
    fail(413, 'Zu viele Datensaetze (max. 1000 pro Aufruf).');
}

$validator = new Validator($plz, $streets, $requestProperties);

/**
 * Wandelt ein Eingabe-Item (String oder Objekt) in Zeilen fuer den Validator.
 * @return array{lines:string[], notes:string[]}  notes = Hinweise aus der Aufbereitung
 */
function itemToLines(mixed $item): array
{
    if (is_string($item)) {
        $lines = preg_split('/\r\n|\r|\n/', trim($item)) ?: [];
        return ['lines' => array_values(array_filter(array_map('trim', $lines), fn($l) => $l !== '')), 'notes' => []];
    }
    if (!is_array($item)) {
        return ['lines' => [], 'notes' => []];
    }

    // Feldnamen case-insensitive zugreifbar machen
    $get = static function (array $a, array $keys): ?string {
        foreach ($a as $k => $v) {
            if (in_array(mb_strtolower((string) $k), $keys, true) && is_scalar($v)) {
                return trim((string) $v);
            }
        }
        return null;
    };

    // Direkte Zeilen
    if (isset($item['lines']) && is_array($item['lines'])) {
        return ['lines' => array_values(array_filter(array_map(fn($l) => trim((string) $l), $item['lines']), fn($l) => $l !== '')), 'notes' => []];
    }
    // Freitext-Feld
    $free = $get($item, ['address', 'anschrift', 'text']);
    if ($free !== null && $free !== '') {
        return itemToLines($free);
    }

    // Strukturierte Felder zusammensetzen
    $lines = [];
    $notes = [];
    // Name(n)
    foreach ($item as $k => $v) {
        if (in_array(mb_strtolower((string) $k), ['name', 'firma', 'empfaenger', 'empfänger', 'kunde'], true)) {
            if (is_array($v)) { foreach ($v as $n) { $n = trim((string) $n); if ($n !== '') { $lines[] = $n; } } }
            elseif (is_scalar($v)) { $n = trim((string) $v); if ($n !== '') { $lines[] = $n; } }
        }
    }
    if (($zusatz = $get($item, ['zusatz', 'adresszusatz', 'addition'])) !== null && $zusatz !== '') {
        $lines[] = $zusatz;
    }
    $street = $get($item, ['strasse', 'straße', 'street']);
    $hausnr = $get($item, ['hausnummer', 'hausnr', 'nr', 'number']);
    if ($street !== null && $street !== '') {
        $c = Validator::combineStreetAndHouseNumber($street, $hausnr);
        $lines[] = $c['line'];
        if ($c['note'] !== null) { $notes[] = $c['note']; }
    } elseif (($postfach = $get($item, ['postfach', 'pobox'])) !== null && $postfach !== '') {
        $lines[] = stripos($postfach, 'postfach') === 0 ? $postfach : 'Postfach ' . $postfach;
    }
    $plz = $get($item, ['plz', 'postleitzahl', 'zip']);
    $ort = $get($item, ['ort', 'stadt', 'city']);
    if ($plz !== null || $ort !== null) {
        $lines[] = trim(($plz ?? '') . ' ' . ($ort ?? ''));
    }
    if (($land = $get($item, ['land', 'country'])) !== null && $land !== '') {
        $lines[] = $land;
    }
    return ['lines' => array_values(array_filter($lines, fn($l) => $l !== '')), 'notes' => $notes];
}

// --- Verarbeiten -----------------------------------------------------------
$results = [];
foreach ($items as $item) {
    $prep  = itemToLines($item);
    $lines = $prep['lines'];
    if ($lines === []) {
        $results[] = [
            'input'     => is_string($item) ? $item : json_encode($item, JSON_UNESCAPED_UNICODE),
            'status'    => 'error',
            'corrected' => null,
            'protocol'  => [['level' => 'error', 'code' => 'empty', 'message' => 'Datensatz leer oder nicht interpretierbar.']],
        ];
        continue;
    }

    $r = $validator->validateRecord($lines);
    $p = $r['parsed'];

    // Hinweise aus der Feld-Aufbereitung (z. B. Hausnummer-Doppelung) voranstellen.
    $protocol = [];
    foreach ($prep['notes'] as $note) {
        $protocol[] = ['level' => 'info', 'code' => 'houseno_dedup', 'message' => $note];
    }
    foreach ($r['messages'] as $m) {
        $protocol[] = ['level' => $m['level'], 'code' => $m['code'], 'message' => $m['msg']];
    }

    $results[] = [
        'input'     => $r['input'],
        'status'    => $r['status'], // ok | warning | error
        'corrected' => [
            'recipient'    => $p['names'],
            'street'       => $p['street'],
            'houseNumber'  => $p['houseno'],
            'postfach'     => $p['postfach'],
            'plz'          => $p['plz'],
            'ort'          => $p['ort'],
            'country'      => $p['country']['name'] ?? null,
            'formatted'    => $r['corrected'],
        ],
        'protocol'  => $protocol,
    ];
}

echo json_encode(
    ['count' => count($results), 'results' => $results],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
);
