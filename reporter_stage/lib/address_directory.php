<?php
declare(strict_types=1);

require_once __DIR__ . '/address_audit.php';

/** All directory consumers read committed BC records, never staging or external services. */
function addrDirectoryNormalize(string $value): string
{
    $value = trim((string)preg_replace('/[\s\x{00a0}]+/u', ' ', $value));
    return class_exists('Normalizer') ? (Normalizer::normalize($value, Normalizer::FORM_C) ?: $value) : $value;
}

function addrDirectoryCountry(string $country): string
{
    $country = mb_strtoupper(addrDirectoryNormalize($country), 'UTF-8');
    return ['D' => 'DE', 'DEUTSCHLAND' => 'DE', 'GERMANY' => 'DE', 'ÖSTERREICH' => 'AT',
        'AUSTRIA' => 'AT', 'SCHWEIZ' => 'CH', 'SWITZERLAND' => 'CH'][$country] ?? $country;
}

function addrNormalizeHouseNo(string $s): string
{
    return (string)preg_replace_callback('/\b(\d{1,4})\s*([A-Za-z])\b/u',
        static fn(array $m): string => $m[1] . ' ' . strtoupper($m[2]), $s);
}

function addrJsonEncode(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function addrDirectoryKey(string $value): string
{
    return mb_strtolower(addrDirectoryNormalize($value), 'UTF-8');
}

function addrDirectoryValues(PDO $db, string $column, string $where, array $params): array
{
    if (!in_array($column, ['city', 'street', 'postal_code'], true)) throw new InvalidArgumentException('Unbekanntes Verzeichnisfeld.');
    $stmt = $db->prepare("SELECT DISTINCT BINARY {$column} AS value FROM address_database_records
        WHERE directory_version >= 1 AND {$where} AND {$column} <> '' ORDER BY value");
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $value = addrDirectoryNormalize((string)$value);
        if ($value !== '' && $value !== '-') $out[addrDirectoryKey($value)] ??= $value;
    }
    ksort($out, SORT_NATURAL);
    return array_values($out);
}

function addrDirectoryCities(PDO $db, string $postal, string $country = 'DE', array $context = []): array
{
    return addrAuditRun($db, 'cities', compact('postal', 'country') + $context,
        static fn(): array => addrDirectoryCitiesRaw($db, $postal, $country));
}

function addrDirectoryCitiesRaw(PDO $db, string $postal, string $country): array
{
    if (addrDirectoryNormalize($postal) === '') return [];
    if (addrDirectoryCountry($country) === 'DE' && !preg_match('/^[0-9]{5}$/D', addrDirectoryNormalize($postal))) return [];
    return addrDirectoryValues($db, 'city', 'country_code = ? AND postal_code = ?',
        [addrDirectoryCountry($country), addrDirectoryNormalize($postal)]);
}

function addrDirectoryStreets(PDO $db, string $postal, string $city = '', string $country = 'DE', array $context = []): array
{
    return addrAuditRun($db, 'streets', compact('postal', 'city', 'country') + $context,
        static fn(): array => addrDirectoryStreetsRaw($db, $postal, $city, $country));
}

function addrDirectoryStreetsRaw(PDO $db, string $postal, string $city, string $country): array
{
    if (addrDirectoryNormalize($postal) === '') return [];
    if (addrDirectoryCountry($country) === 'DE' && !preg_match('/^[0-9]{5}$/D', addrDirectoryNormalize($postal))) return [];
    $params = [addrDirectoryCountry($country), addrDirectoryNormalize($postal)];
    $where = 'country_code = ? AND postal_code = ?';
    if (addrDirectoryNormalize($city) !== '') {
        $where .= ' AND city = ? AND BINARY LOWER(city) = BINARY LOWER(?)';
        $params[] = addrDirectoryNormalize($city);
        $params[] = addrDirectoryNormalize($city);
    }
    return addrDirectoryValues($db, 'street', $where, $params);
}

function addrDirectoryPostalCodes(PDO $db, string $city, string $country = 'DE', array $context = []): array
{
    return addrAuditRun($db, 'postal_codes', compact('city', 'country') + $context,
        static fn(): array => addrDirectoryPostalCodesRaw($db, $city, $country));
}

function addrDirectoryPostalCodesRaw(PDO $db, string $city, string $country): array
{
    if (addrDirectoryNormalize($city) === '') return [];
    $where = 'country_code = ? AND city = ? AND BINARY LOWER(city) = BINARY LOWER(?)';
    if (addrDirectoryCountry($country) === 'DE') $where .= " AND postal_code REGEXP '^[0-9]{5}$'";
    return addrDirectoryValues($db, 'postal_code', $where,
        [addrDirectoryCountry($country), addrDirectoryNormalize($city), addrDirectoryNormalize($city)]);
}

/** Unknown directory entries are not invalid addresses. House numbers are never verified. */
function addrDirectoryValidate(PDO $db, array $input): array
{
    return addrAuditRun($db, 'validate', $input,
        static fn(): array => addrDirectoryValidateRaw($db, $input));
}

function addrDirectoryValidateRaw(PDO $db, array $input): array
{
    $original = [];
    foreach (['address', 'address2', 'postCode', 'city', 'regionCode'] as $field) {
        $original[$field] = (string)($input[$field] ?? '');
    }
    $corrected = array_map('addrDirectoryNormalize', $original);
    $corrected['regionCode'] = addrDirectoryCountry($corrected['regionCode']);
    $street = $corrected['address'];
    $house = addrDirectoryNormalize((string)($input['houseNumber'] ?? ''));
    $country = $corrected['regionCode'];
    // Explicit houseNumber is authoritative; otherwise separate a trailing number without changing it.
    if ($house !== '') {
        if (preg_match('/^(.*?)\s+' . preg_quote($house, '/') . '$/ui', $street, $m)) $street = $m[1];
    } elseif (preg_match('/^(.+?)\s+(\d+(?:\s*\p{L})?(?:\s*[-\/]\s*\d+(?:\s*\p{L})?)?)$/u', $street, $m)) {
        $street = $m[1];
        $house = $m[2];
    }
    $protocol = [
        ['level' => 'info', 'code' => 'directory_source', 'message' => 'Quelle: address_database_records (lokal, nur committed Datensätze).'],
        ['level' => 'info', 'code' => 'house_number_unconfirmed', 'message' => 'Hausnummern sind im Referenzverzeichnis nicht enthalten und werden nicht bestätigt.'],
    ];
    $status = 'not_found';
    $suggestions = ['cities' => [], 'streets' => [], 'postalCodes' => []];
    $unconfirmed = ['houseNumber'];
    $supported = false;
    if (preg_match('/^[A-Z]{2}$/D', $country)) {
        $stmt = $db->prepare('SELECT 1 FROM address_database_records WHERE country_code = ? AND directory_version >= 1 LIMIT 1');
        $stmt->execute([$country]);
        $supported = $stmt->fetchColumn() !== false;
    }
    if (!$supported) {
        $status = 'unsupported';
    } else {
        $cities = addrDirectoryCities($db, $corrected['postCode'], $country);
        $suggestions['cities'] = $cities;
        $suggestions['postalCodes'] = addrDirectoryPostalCodes($db, $corrected['city'], $country);
        $cityMatches = array_values(array_filter($cities,
            static fn(string $v): bool => addrDirectoryKey($v) === addrDirectoryKey($corrected['city'])));
        $city = count($cityMatches) === 1 ? $cityMatches[0] : '';
        // Only fill an omitted city when the postal code has exactly one city.
        if ($corrected['city'] === '' && count($cities) === 1) $city = $cities[0];
        $streets = addrDirectoryStreets($db, $corrected['postCode'], $city, $country);
        $suggestions['streets'] = $streets;
        if (empty($input['houseNumber'])) {
            foreach ($streets as $candidate) {
                if (addrDirectoryKey($candidate) === addrDirectoryKey($corrected['address'])) {
                    $street = $corrected['address'];
                    $house = '';
                    break;
                }
            }
        }
        $matches = array_values(array_filter($streets,
            static fn(string $v): bool => addrDirectoryKey($v) === addrDirectoryKey($street)));
        if ($city !== '' && count($matches) === 1) {
            $status = 'matched';
            $corrected['city'] = $city;
            $street = $matches[0];
        } elseif (($corrected['city'] === '' && count($cities) > 1) || count($matches) > 1) {
            $status = 'ambiguous';
        }
    }
    if ($status !== 'matched') $unconfirmed = ['address', 'postCode', 'city', 'houseNumber'];
    $corrected['address'] = trim($street . ($house !== '' ? ' ' . $house : ''));
    $messages = [
        'matched' => 'Straße, PLZ und Ort im Verzeichnis gefunden. Hausnummer nicht geprüft.',
        'ambiguous' => 'Mehrere mögliche Zuordnungen. Bitte Vorschläge prüfen; die Adresse ist nicht als ungültig bewertet.',
        'not_found' => 'Keine eindeutige Zuordnung im Verzeichnis. Unbekannt bedeutet nicht ungültig; bitte manuell prüfen.',
        'unsupported' => 'Für dieses Land ist kein Referenzbestand verfügbar. Adresse und Hausnummer nicht geprüft.',
    ];
    $message = $messages[$status];
    $protocol[] = ['level' => $status === 'matched' ? 'info' : 'warning', 'code' => $status, 'message' => $message];
    return [
        'ok' => true, 'hasIssues' => true, 'original' => $original, 'corrected' => $corrected,
        'formattedAddress' => implode(', ', array_filter([$corrected['address'], $corrected['address2'],
            trim($corrected['postCode'] . ' ' . $corrected['city']), $country], static fn($v) => $v !== '')),
        'unconfirmed' => $unconfirmed,
        'verdict' => ['addressComplete' => false, 'validationGranularity' => $status === 'matched' ? 'ROUTE' : 'OTHER',
            'hasUnconfirmedComponents' => true],
        'status' => $status, 'message' => $message, 'suggestions' => $suggestions, 'protocol' => $protocol,
        'street' => $street, 'houseNumber' => $house,
    ];
}

function addrDirectoryValidateIntern(PDO $db, array $input): array
{
    $result = addrDirectoryValidate($db, $input);
    $c = $result['corrected'];
    $house = $result['houseNumber'];
    $street = $result['street'];
    return [
        'ok' => true,
        'status' => $result['status'] === 'matched' ? 'ok' : 'warning',
        'directoryStatus' => $result['status'], 'message' => $result['message'],
        'corrected' => ['street' => $street, 'houseNumber' => $house, 'plz' => $c['postCode'],
            'ort' => $c['city'], 'land' => $c['regionCode'], 'country' => $c['regionCode'],
            'recipient' => (string)($input['name'] ?? ''), 'formatted' => $result['formattedAddress']],
        'protocol' => $result['protocol'], 'suggestions' => $result['suggestions'],
    ];
}
