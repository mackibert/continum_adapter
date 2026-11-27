<?php
declare(strict_types=1);

function orderNumberCheckParse(string $input): array
{
    if (strlen($input) > 2000000) throw new InvalidArgumentException('Die Liste ist zu groß (maximal 2 MB).');
    $text = html_entity_decode(strip_tags(preg_replace('/<[^>]*>/', ' ', $input)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    preg_match_all('/(?<![A-Z0-9])([A-Z]+2020-[0-9]+)(?![A-Z0-9])/i', $text, $matches);
    $numbers = [];
    foreach ($matches[1] as $number) {
        $number = strtoupper($number);
        [$prefix, $suffix] = explode('-', $number, 2);
        $suffix = ltrim($suffix, '0');
        if ($suffix === '' || strlen($number) > 255) throw new InvalidArgumentException('Ungültige Bestellnummer: ' . $number);
        $numbers[$prefix . '-' . $suffix] = true;
        if (count($numbers) > 10000) throw new InvalidArgumentException('Maximal 10.000 verschiedene Bestellnummern erlaubt.');
    }
    if (!$numbers) throw new InvalidArgumentException('Keine vollständigen Bestellnummern gefunden. Beispiel: B2020-377465.');
    return array_keys($numbers);
}

function orderNumberCheck(PDO $db, array $numbers): array
{
    $found = [];
    $wanted = array_fill_keys($numbers, true);
    // Read once rather than executing a non-indexed suffix search per input number.
    $query = $db->query('SELECT identifikation,COUNT(*) AS positions FROM z2 GROUP BY identifikation');
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $ident = strtoupper(trim((string)$row['identifikation']));
        if (!preg_match('/^([A-Z]+2020)-([0-9]+)$/D', $ident, $match)) continue;
        $key = $match[1] . '-' . (ltrim($match[2], '0') ?: '0');
        if (!isset($wanted[$key])) continue;
        $found[$key] = ($found[$key] ?? 0) + (int)$row['positions'];
    }

    $query->closeCursor();
    $result = [];
    foreach ($numbers as $number) $result[] = ['number' => $number, 'positions' => $found[$number] ?? 0];
    return $result;
}

function orderNumberCheckFiles(string $input): array
{
    if (strlen($input) > 2000000) throw new InvalidArgumentException('Die Liste ist zu groß (maximal 2 MB).');
    $files = [];
    foreach (preg_split('/\R/u', $input) as $line) {
        if (!preg_match('/^\s*([A-Z]+2020-[0-9]+)\s*\|([^|]*)(?:\|.*)?$/iD', $line, $match)) continue;
        $number = orderNumberCheckParse($match[1])[0];
        foreach (explode(';', $match[2]) as $file) {
            $file = trim($file);
            if (!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\.html$/iD', $file)) {
                throw new InvalidArgumentException('Ungültiger UUID-Maildateiname für ' . $number . '. Nur Dateinamen, keine Pfade.');
            }
            $files[$number][$file] = $file;
        }
    }
    return array_map('array_values', $files);
}

function orderNumberCheckInput(array $numbers, array $files): string
{
    return implode("\n", array_map(static fn(string $number): string =>
        $number . (isset($files[$number]) ? ' | ' . implode('; ', $files[$number]) : ''), $numbers));
}
