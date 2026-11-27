<?php
/**
 * streetdir.php — Lookups auf dem BC-Straßenverzeichnis.
 *
 * Datenquelle: bc_records (entity = 'streetdirectories'), lokal per BC-Sync gefüllt.
 * Liefert: PLZ → Stadt, PLZ → Straßen, Stadt → PLZ.
 *
 * Performance: nutzt die indizierten, generierten Spalten c_postcode / c_city
 * (siehe bcEnsureSearchIndexes() in bc_contacts.php, Aufbau via ?build_index=1).
 * Fehlt der Index, liefern die Funktionen leere Ergebnisse (kein Full-Scan).
 *
 * Feldnamen in den BC-Rohdaten werden tolerant aufgelöst (STREETDIR_FIELDS) —
 * falls BC die Felder anders benennt, hier die Kandidatenliste anpassen.
 */

const STREETDIR_ENTITY = 'streetdirectories';

const STREETDIR_FIELDS = [
    'postcode' => ['postCode', 'postcode', 'zipCode', 'plz'],
    'city'     => ['city', 'cityName', 'place', 'ort'],
    'street'   => ['street', 'streetName', 'name', 'strasse', 'streetname'],
];

/** Erstes nicht-leeres Feld eines Datensatzes für die Kategorie (postcode|city|street). */
function streetdirPick(array $rec, string $kind): string
{
    foreach (STREETDIR_FIELDS[$kind] ?? [] as $f) {
        $v = trim((string)($rec[$f] ?? ''));
        if ($v !== '') return $v;
    }
    return '';
}

/**
 * Distinct Feldwerte (city|street) zu einer PLZ — über den c_postcode-Index
 * gefiltert, Werte aus den (begrenzt vielen) Rohdatensätzen extrahiert.
 */
function streetdirDistinctFromRaw(PDO $db, string $plz, string $kind, int $cap = 3000): array
{
    try {
        $stmt = $db->prepare(
            "SELECT raw_json FROM bc_records
             WHERE entity = '" . STREETDIR_ENTITY . "' AND c_postcode = :plz
             LIMIT {$cap}"
        );
        $stmt->execute([':plz' => $plz]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $rec = json_decode((string)$json, true);
            if (!is_array($rec)) continue;
            $v = streetdirPick($rec, $kind);
            if ($v !== '') $out[mb_strtolower($v)] = $v;   // dedupliziert case-insensitiv
        }
        ksort($out);
        return array_values($out);
    } catch (\Throwable) {
        return [];   // c_postcode-Spalte fehlt → Index erst aufbauen
    }
}

/** Städte zu einer PLZ. */
function streetdirCitiesForPlz(PDO $db, string $plz): array
{
    $plz = trim($plz);
    if ($plz === '') return [];

    // Schnell: indizierte Spalte c_city direkt (kein JSON-Decode)
    try {
        $stmt = $db->prepare(
            "SELECT DISTINCT c_city FROM bc_records
             WHERE entity = '" . STREETDIR_ENTITY . "' AND c_postcode = :plz
               AND c_city IS NOT NULL AND c_city <> ''
             ORDER BY c_city LIMIT 50"
        );
        $stmt->execute([':plz' => $plz]);
        $cities = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($cities)) return array_values($cities);
    } catch (\Throwable) {
        // c_city fehlt → Fallback über Rohdaten
    }
    return streetdirDistinctFromRaw($db, $plz, 'city');
}

/** Straßen zu einer PLZ (alphabetisch, dedupliziert). */
function streetdirStreetsForPlz(PDO $db, string $plz): array
{
    $plz = trim($plz);
    if ($plz === '') return [];
    return streetdirDistinctFromRaw($db, $plz, 'street');
}

/**
 * Mögliche PLZ zu einer Stadt. Benötigt den Index auf c_city; ohne ihn würde
 * ein Filter auf die Stadt die ganze Tabelle scannen → wir liefern dann [].
 */
function streetdirPlzForCity(PDO $db, string $city): array
{
    $city = trim($city);
    if ($city === '') return [];
    try {
        $stmt = $db->prepare(
            "SELECT DISTINCT c_postcode FROM bc_records
             WHERE entity = '" . STREETDIR_ENTITY . "' AND c_city = :city
               AND c_postcode IS NOT NULL AND c_postcode <> ''
             ORDER BY c_postcode LIMIT 300"
        );
        $stmt->execute([':city' => $city]);
        return array_values(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN)));
    } catch (\Throwable) {
        return [];   // c_city-Spalte fehlt → Index erst aufbauen
    }
}
