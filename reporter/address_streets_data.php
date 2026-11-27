<?php
declare(strict_types=1);
/**
 * address_streets_data.php — Deutsches PLZ/Orts/Straßen-Verzeichnis.
 *
 * Ersetzt die alten externen MySQL-Quellen `PostCode` / `StreetCode`, die
 * bisher direkt von der Drupal-Seite (getCity.php / getStreets.php) genutzt
 * wurden. Das DHS-Admin-Backend haelt die Daten jetzt selbst vor
 * (Tabellen address_postal_codes / address_streets) und liefert sie über
 * address_streets_api.php an Drupal (Modul oss_page2, Warenkorb-Adressfelder).
 *
 * Genutzt von:
 *   - address_streets_api.php  (öffentlicher REST-Endpunkt für Drupal)
 *   - address_streets.php      (Status/Suche)
 *   - lib/address_streets_mirror.php (ausschließliche Veröffentlichung aus der Adressdatenbank)
 */

// ── Schema ────────────────────────────────────────────────────────────────

/** Legt die beiden Tabellen an, falls sie noch nicht existieren. */
function addrStreetsEnsureSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS address_streets_mirror_state (
        id TINYINT PRIMARY KEY, completed_at DATETIME NOT NULL, stats_json LONGTEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec(
        "CREATE TABLE IF NOT EXISTS address_postal_codes (
            id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
            country_code  CHAR(2)      NOT NULL DEFAULT 'DE',
            postal_code   VARCHAR(10)  NOT NULL,
            city          VARCHAR(120) NOT NULL,
            district      VARCHAR(120) NULL,
            federal_state VARCHAR(120) NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_country_plz_city (country_code, postal_code, city),
            KEY idx_country_plz (country_code, postal_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->exec(
        "CREATE TABLE IF NOT EXISTS address_streets (
            id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
            country_code  CHAR(2)      NOT NULL DEFAULT 'DE',
            postal_code   VARCHAR(10)  NOT NULL,
            city          VARCHAR(120) NOT NULL,
            street        VARCHAR(160) NOT NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_country_plz_city_street (country_code, postal_code, city, street),
            KEY idx_country_plz (country_code, postal_code),
            KEY idx_country_plz_city (country_code, postal_code, city)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->exec(
        "CREATE TABLE IF NOT EXISTS address_streets_audit (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            table_name    VARCHAR(64)    NOT NULL,
            action        VARCHAR(16)    NOT NULL,
            country_code  CHAR(2)        NOT NULL DEFAULT 'DE',
            postal_code   VARCHAR(10)    NOT NULL,
            city          VARCHAR(120)   NULL,
            street        VARCHAR(160)   NULL,
            before_json   LONGTEXT       NULL,
            after_json    LONGTEXT       NULL,
            source        VARCHAR(64)    NOT NULL DEFAULT 'bc_streetdirectories',
            created_at    DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_audit_table_action_time (table_name, action, created_at),
            KEY idx_audit_country_plz (country_code, postal_code, city, street),
            KEY idx_audit_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/** Protokolliert einen Sync-Änderungseintrag mit new/change/delete. */
function addrStreetsAudit(PDO $db, string $tableName, string $action, array $row, ?array $before = null, ?array $after = null, string $source = 'bc_streetdirectories'): void
{
    $tableName = strtolower(trim($tableName));
    $action = strtolower(trim($action));
    if (!in_array($tableName, ['address_postal_codes', 'address_streets'], true)) {
        return;
    }
    if (!in_array($action, ['new', 'change', 'delete'], true)) {
        return;
    }

    $countryCode = strtoupper(trim((string)($row['country_code'] ?? 'DE')) ?: 'DE');
    $postalCode = addrStreetsNormalize((string)($row['postal_code'] ?? ''));
    $city = addrStreetsNormalize((string)($row['city'] ?? ''));
    $street = addrStreetsNormalize((string)($row['street'] ?? ''));

    $beforeJson = $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $afterJson = $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $stmt = $db->prepare(
        "INSERT INTO address_streets_audit (table_name, action, country_code, postal_code, city, street, before_json, after_json, source)
         VALUES (:table_name, :action, :country_code, :postal_code, :city, :street, :before_json, :after_json, :source)"
    );

    $stmt->execute([
        ':table_name' => $tableName,
        ':action' => $action,
        ':country_code' => $countryCode,
        ':postal_code' => $postalCode,
        ':city' => $city !== '' ? $city : null,
        ':street' => $street !== '' ? $street : null,
        ':before_json' => $beforeJson,
        ':after_json' => $afterJson,
        ':source' => $source,
    ]);
}

/** Liefert den nativen Schlüssel einer PLZ/Ort-Zeile für Zielvergleiche. */
function addrStreetsPostalKey(string $countryCode, string $postalCode, string $city): string
{
    return strtoupper(trim($countryCode ?: 'DE')) . '|' . addrStreetsNormalize($postalCode) . '|' . addrStreetsNormalize($city);
}

/** Liefert den nativen Schlüssel einer Straßen-Zeile für Zielvergleiche. */
function addrStreetsStreetKey(string $countryCode, string $postalCode, string $city, string $street): string
{
    return strtoupper(trim($countryCode ?: 'DE')) . '|' . addrStreetsNormalize($postalCode) . '|' . addrStreetsNormalize($city) . '|' . addrStreetsNormalize($street);
}

/** @deprecated Direkte Schreibwege sind durch den Adressdatenbank-Spiegel ersetzt. */
function addrStreetsUpsertPostalRow(PDO $db, array $row, string $countryCode = 'DE', bool $audit = true): array
{
    throw new RuntimeException('Direktimport deaktiviert: PLZ/Straßen werden ausschließlich aus der Adressdatenbank gespiegelt.');
}

/** @deprecated Direkte Schreibwege sind durch den Adressdatenbank-Spiegel ersetzt. */
function addrStreetsUpsertStreetRow(PDO $db, array $row, string $countryCode = 'DE', bool $audit = true): array
{
    throw new RuntimeException('Direktimport deaktiviert: PLZ/Straßen werden ausschließlich aus der Adressdatenbank gespiegelt.');
}

/** @deprecated BC wird ausschließlich über die Adressdatenbank übernommen. */
function addrStreetsSyncBcReconcile(PDO $db, bool $deleteMissing = true): array
{
    throw new RuntimeException('BC-Direktabgleich deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

// ── Normalisierung / Validierung ─────────────────────────────────────────

/** Whitespace trimmen + interne Mehrfach-Leerzeichen zusammenfassen (Umlaute/Schreibweise bleiben erhalten). */
function addrStreetsNormalize(string $s): string
{
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    return $s;
}

/** Deutsche PLZ: genau 5 Ziffern. */
function addrStreetsValidPlzDe(string $plz): bool
{
    return (bool)preg_match('/^\d{5}$/', $plz);
}

/** Sortiert, dedupliziert (case-insensitiv) und reindiziert eine Liste von Strings. */
function addrStreetsDedupeSort(array $values): array
{
    $out = [];
    foreach ($values as $v) {
        $v = addrStreetsNormalize((string)$v);
        if ($v === '') continue;
        $out[mb_strtolower($v)] = $v; // erste Schreibweise gewinnt, Vergleich case-insensitiv
    }
    ksort($out, SORT_STRING);
    return array_values($out);
}

// ── Import / Upsert ────────────────────────────────────────────────────────

/**
 * @deprecated CSV-/KIS-Importe sind deaktiviert; nur die Adressdatenbank schreibt.
 *
 * @param iterable<array{postal_code?:string,city?:string,district?:string,federal_state?:string}> $rows
 * @return array{inserted:int,updated:int,skipped:int,total:int}
 */
function addrStreetsImportPostalCodes(PDO $db, iterable $rows, string $countryCode = 'DE'): array
{
    throw new RuntimeException('CSV-/KIS-Import deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

/**
 * @deprecated CSV-/KIS-Importe sind deaktiviert; nur die Adressdatenbank schreibt.
 *
 * @param iterable<array{postal_code?:string,city?:string,street?:string}> $rows
 * @return array{inserted:int,updated:int,skipped:int,total:int}
 */
function addrStreetsImportStreets(PDO $db, iterable $rows, string $countryCode = 'DE', bool $requireCity = true): array
{
    throw new RuntimeException('CSV-/KIS-Import deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

/** @deprecated Manuelles Leeren ist durch den Adressdatenbank-Spiegel ersetzt. */
function addrStreetsReplaceAll(PDO $db, string $countryCode = 'DE'): void
{
    throw new RuntimeException('Manuelles Leeren deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

/**
 * Liest eine CSV-Datei (Semikolon oder Komma, mit Header-Zeile) als Zeilen-
 * Generator ein. $map bildet CSV-Spaltennamen (klein geschrieben) auf die
 * internen Feldnamen ab, z.B. ['plz' => 'postal_code', 'ort' => 'city'].
 */
function addrStreetsCsvRows(string $path, array $map): \Generator
{
    $fh = fopen($path, 'rb');
    if ($fh === false) throw new RuntimeException("Datei nicht lesbar: {$path}");
    try {
        $header = fgetcsv($fh, 0, ';');
        if ($header === false) return;
        if (count($header) === 1 && str_contains((string)$header[0], ',')) {
            rewind($fh);
            $header = fgetcsv($fh, 0, ',');
            $delimiter = ',';
        } else {
            $delimiter = ';';
        }
        $header = array_map(static fn($h) => mb_strtolower(trim((string)$h)), $header);

        while (($cols = fgetcsv($fh, 0, $delimiter)) !== false) {
            if ($cols === [null] || $cols === false) continue;
            $assoc = [];
            foreach ($header as $i => $name) {
                $assoc[$name] = $cols[$i] ?? '';
            }
            $out = [];
            foreach ($map as $csvCol => $field) {
                $out[$field] = $assoc[$csvCol] ?? '';
            }
            yield $out;
        }
    } finally {
        fclose($fh);
    }
}

// ── Migration aus der alten KIS-Quelle (PostCode/StreetCode) ───────────────
//
// Die BC-„Street Directories" (siehe addrStreetsSyncFromBc oben) sind KEIN
// vollständiges deutsches PLZ/Straßenverzeichnis, sondern nur zufällig über
// Kontakte angefallene Adressen — für viele PLZ fehlen die meisten Straßen.
// Die eigentliche Vollständige Quelle ist die alte KIS-Datenbank (getKisDb(),
// dieselbe DB wie hinter den Legacy-Skripten getCity.php/getStreets.php):
// Tabelle `PostCode` (Code, City) und `StreetCode` (`Post Code`, `Street Name`).
// StreetCode hat keine eigene City-Spalte — der Ort wird über die bereits
// migrierte address_postal_codes-Tabelle nachgeschlagen (Migration daher in
// dieser Reihenfolge: erst Postleitzahlen, danach Straßen).

/** Migriert PostCode (Code, City) → address_postal_codes. */
function addrStreetsMigrateKisPostalCodes(PDO $db, PDO $kisDb): array
{
    throw new RuntimeException('Direktabgleich deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

/** Migriert StreetCode (`Post Code`, `Street Name`) → address_streets, Ort je PLZ aus address_postal_codes. */
function addrStreetsMigrateKisStreets(PDO $db, PDO $kisDb): array
{
    throw new RuntimeException('Direktabgleich deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

/**
 * Kompletter Einmal-Import aus der KIS-Quelle. Wegen der Datenmenge
 * (StreetCode: ~1,3 Mio. Zeilen) NUR per CLI aufrufen (kein Web-Zeitlimit) —
 * siehe address_streets_migrate_kis.php.
 *
 * @return array{postal_codes:array,streets:array}
 */
function addrStreetsMigrateFromKis(PDO $db, PDO $kisDb): array
{
    throw new RuntimeException('Direktabgleich deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

// ── Lookups (für den REST-Endpunkt) ────────────────────────────────────────

/** Städte zu einer PLZ, alphabetisch, dedupliziert. */
function addrStreetsCitiesForPlz(PDO $db, string $plz, string $countryCode = 'DE'): array
{
    $stmt = $db->prepare(
        "SELECT DISTINCT city FROM address_postal_codes
         WHERE country_code = :cc AND postal_code = :plz AND city <> ''"
    );
    $stmt->execute([':cc' => $countryCode, ':plz' => $plz]);
    return addrStreetsDedupeSort($stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Straßen zu einer PLZ, optional auf einen Ort gefiltert; alphabetisch, dedupliziert. */
function addrStreetsStreetsForPlz(PDO $db, string $plz, string $city = '', string $countryCode = 'DE'): array
{
    $city = addrStreetsNormalize($city);
    if ($city !== '') {
        $stmt = $db->prepare(
            "SELECT DISTINCT street FROM address_streets
             WHERE country_code = :cc AND postal_code = :plz AND city = :city AND street <> ''"
        );
        $stmt->execute([':cc' => $countryCode, ':plz' => $plz, ':city' => $city]);
    } else {
        $stmt = $db->prepare(
            "SELECT DISTINCT street FROM address_streets
             WHERE country_code = :cc AND postal_code = :plz AND street <> ''"
        );
        $stmt->execute([':cc' => $countryCode, ':plz' => $plz]);
    }
    return addrStreetsDedupeSort($stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Kombinierter Lookup für den /postal-codes/{plz}-Endpunkt: Städte + Straßen (ortsunabhängig). */
function addrStreetsLookupCombined(PDO $db, string $plz, string $countryCode = 'DE'): array
{
    return [
        'cities'  => addrStreetsCitiesForPlz($db, $plz, $countryCode),
        'streets' => addrStreetsStreetsForPlz($db, $plz, '', $countryCode),
    ];
}

// ── Sync aus Business Central ──────────────────────────────────────────────
//
// Die eigentliche Quelle ist bereits vorhanden: das BC-Entity-Set
// "streetdirectories" wird über bc_contacts.php nach bc_records (Rohdaten,
// JSON) synchronisiert; streetdir.php liest bisher direkt daraus. Hier wird
// derselbe Rohbestand zusätzlich in die normalisierten, indizierten Tabellen
// address_postal_codes/address_streets übernommen (kleiner, schneller Lookup
// für den öffentlichen REST-Endpunkt statt JSON-Decode pro Anfrage).
require_once __DIR__ . '/streetdir.php'; // STREETDIR_ENTITY / streetdirPick()

/** Streamt PLZ→Ort-Zeilen aus bc_records (entity=streetdirectories). */
function addrStreetsBcPostalRows(PDO $db): \Generator
{
    $stmt = $db->prepare("SELECT raw_json FROM bc_records WHERE entity = '" . STREETDIR_ENTITY . "'");
    $stmt->execute();
    while (($json = $stmt->fetchColumn()) !== false) {
        $rec = json_decode((string)$json, true);
        if (!is_array($rec)) continue;
        $plz  = streetdirPick($rec, 'postcode');
        $city = streetdirPick($rec, 'city');
        if ($plz === '' || $city === '') continue;
        yield ['postal_code' => $plz, 'city' => $city];
    }
}

/** Streamt PLZ/Ort→Straße-Zeilen aus bc_records (entity=streetdirectories). */
function addrStreetsBcStreetRows(PDO $db): \Generator
{
    $stmt = $db->prepare("SELECT raw_json FROM bc_records WHERE entity = '" . STREETDIR_ENTITY . "'");
    $stmt->execute();
    while (($json = $stmt->fetchColumn()) !== false) {
        $rec = json_decode((string)$json, true);
        if (!is_array($rec)) continue;
        $plz    = streetdirPick($rec, 'postcode');
        $city   = streetdirPick($rec, 'city');
        $street = streetdirPick($rec, 'street');
        if ($plz === '' || $city === '' || $street === '') continue;
        yield ['postal_code' => $plz, 'city' => $city, 'street' => $street];
    }
}

/** @deprecated BC-Cache-Importe sind durch den Adressdatenbank-Spiegel ersetzt. */
function addrStreetsSyncFromBc(PDO $db): array
{
    throw new RuntimeException('Direktabgleich deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

/** @deprecated BC-Cache-Importe sind durch den Adressdatenbank-Spiegel ersetzt. */
function addrStreetsSyncFromBcBatch(PDO $db, string $afterKey = '', int $limit = 2000): array
{
    throw new RuntimeException('Direktabgleich deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}

/** @deprecated BC-Cache-Importe sind durch den Adressdatenbank-Spiegel ersetzt. */
function addrStreetsSyncFromBcPostalCode(PDO $db, string $plz): array
{
    throw new RuntimeException('Direktabgleich deaktiviert. Bitte die Adressdatenbank synchronisieren.');
}
