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
 *   - address_streets.php      (Admin-UI: Import/Pflege/Suche)
 */

// ── Schema ────────────────────────────────────────────────────────────────

/** Legt die beiden Tabellen an, falls sie noch nicht existieren. */
function addrStreetsEnsureSchema(PDO $db): void
{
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

/** Aktualisiert eine vorhandene PLZ/Ort-Zeile nur dann, wenn relevante Felder abweichen. */
function addrStreetsUpsertPostalRow(PDO $db, array $row, string $countryCode = 'DE', bool $audit = true): array
{
    $countryCode = strtoupper(trim($countryCode)) ?: 'DE';
    $postalCode = addrStreetsNormalize((string)($row['postal_code'] ?? ''));
    $city = addrStreetsNormalize((string)($row['city'] ?? ''));
    if ($countryCode === 'DE' && !addrStreetsValidPlzDe($postalCode)) {
        return ['action' => 'skipped', 'row' => $row];
    }
    if ($postalCode === '' || $city === '') {
        return ['action' => 'skipped', 'row' => $row];
    }

    $district = addrStreetsNormalize((string)($row['district'] ?? ''));
    $state = addrStreetsNormalize((string)($row['federal_state'] ?? ''));

    $existing = $db->prepare(
        "SELECT country_code, postal_code, city, district, federal_state FROM address_postal_codes
         WHERE country_code = :cc AND postal_code = :plz AND city = :city LIMIT 1"
    );
    $existing->execute([':cc' => $countryCode, ':plz' => $postalCode, ':city' => $city]);
    $current = $existing->fetch(PDO::FETCH_ASSOC);

    if ($current) {
        $changes = [];
        $candidate = [
            'country_code' => $countryCode,
            'postal_code' => $postalCode,
            'city' => $city,
            'district' => $district !== '' ? $district : ($current['district'] ?? null),
            'federal_state' => $state !== '' ? $state : ($current['federal_state'] ?? null),
        ];

        if ((string)($current['district'] ?? '') !== (string)($candidate['district'] ?? '')) {
            $changes['district'] = $candidate['district'];
        }
        if ((string)($current['federal_state'] ?? '') !== (string)($candidate['federal_state'] ?? '')) {
            $changes['federal_state'] = $candidate['federal_state'];
        }

        if ($changes === []) {
            return ['action' => 'unchanged', 'row' => $candidate];
        }

        $stmt = $db->prepare(
            "UPDATE address_postal_codes
             SET district = :district, federal_state = :state, updated_at = CURRENT_TIMESTAMP
             WHERE country_code = :cc AND postal_code = :plz AND city = :city LIMIT 1"
        );
        $stmt->execute([
            ':district' => $candidate['district'] !== '' ? $candidate['district'] : null,
            ':state' => $candidate['federal_state'] !== '' ? $candidate['federal_state'] : null,
            ':cc' => $countryCode,
            ':plz' => $postalCode,
            ':city' => $city,
        ]);
        if ($audit) {
            addrStreetsAudit($db, 'address_postal_codes', 'change', $candidate, $current, $candidate, 'bc_streetdirectories');
        }
        return ['action' => 'change', 'row' => $candidate];
    }

    $insertStmt = $db->prepare(
        "INSERT INTO address_postal_codes (country_code, postal_code, city, district, federal_state)
         VALUES (:cc, :plz, :city, :district, :state)"
    );
    $insertStmt->execute([
        ':cc' => $countryCode,
        ':plz' => $postalCode,
        ':city' => $city,
        ':district' => $district !== '' ? $district : null,
        ':state' => $state !== '' ? $state : null,
    ]);
    if ($audit) {
        addrStreetsAudit($db, 'address_postal_codes', 'new', [
            'country_code' => $countryCode,
            'postal_code' => $postalCode,
            'city' => $city,
            'district' => $district !== '' ? $district : null,
            'federal_state' => $state !== '' ? $state : null,
        ], null, [
            'country_code' => $countryCode,
            'postal_code' => $postalCode,
            'city' => $city,
            'district' => $district !== '' ? $district : null,
            'federal_state' => $state !== '' ? $state : null,
        ], 'bc_streetdirectories');
    }
    return ['action' => 'new', 'row' => [
        'country_code' => $countryCode,
        'postal_code' => $postalCode,
        'city' => $city,
        'district' => $district !== '' ? $district : null,
        'federal_state' => $state !== '' ? $state : null,
    ]];
}

/** Aktualisiert eine vorhandene Straßen-Zeile nur dann, wenn sie abweicht. */
function addrStreetsUpsertStreetRow(PDO $db, array $row, string $countryCode = 'DE', bool $audit = true): array
{
    $countryCode = strtoupper(trim($countryCode)) ?: 'DE';
    $postalCode = addrStreetsNormalize((string)($row['postal_code'] ?? ''));
    $city = addrStreetsNormalize((string)($row['city'] ?? ''));
    $street = addrStreetsNormalize((string)($row['street'] ?? ''));
    if ($countryCode === 'DE' && !addrStreetsValidPlzDe($postalCode)) {
        return ['action' => 'skipped', 'row' => $row];
    }
    if ($postalCode === '' || $city === '' || $street === '') {
        return ['action' => 'skipped', 'row' => $row];
    }

    $existing = $db->prepare(
        "SELECT country_code, postal_code, city, street FROM address_streets
         WHERE country_code = :cc AND postal_code = :plz AND city = :city AND street = :street LIMIT 1"
    );
    $existing->execute([':cc' => $countryCode, ':plz' => $postalCode, ':city' => $city, ':street' => $street]);
    if ($existing->fetch(PDO::FETCH_ASSOC)) {
        return ['action' => 'unchanged', 'row' => $row];
    }

    $stmt = $db->prepare(
        "INSERT INTO address_streets (country_code, postal_code, city, street) VALUES (:cc, :plz, :city, :street)"
    );
    $stmt->execute([':cc' => $countryCode, ':plz' => $postalCode, ':city' => $city, ':street' => $street]);

    if ($audit) {
        addrStreetsAudit($db, 'address_streets', 'new', [
            'country_code' => $countryCode,
            'postal_code' => $postalCode,
            'city' => $city,
            'street' => $street,
        ], null, [
            'country_code' => $countryCode,
            'postal_code' => $postalCode,
            'city' => $city,
            'street' => $street,
        ], 'bc_streetdirectories');
    }
    return ['action' => 'new', 'row' => $row];
}

/**
 * Reconciles the BC street directory dataset against the normalized target tables.
 *
 * - neue Zeilen => action=new
 * - geänderte Werte => action=change
 * - in BC nicht mehr vorhandene Einträge => action=delete
 */
function addrStreetsSyncBcReconcile(PDO $db, bool $deleteMissing = true): array
{
    addrStreetsEnsureSchema($db);

    $stats = [
        'postal_codes' => ['new' => 0, 'change' => 0, 'delete' => 0, 'unchanged' => 0, 'skipped' => 0],
        'streets' => ['new' => 0, 'change' => 0, 'delete' => 0, 'unchanged' => 0, 'skipped' => 0],
    ];

    $postalSource = [];
    foreach (addrStreetsBcPostalRows($db) as $row) {
        $cc = 'DE';
        $plz = addrStreetsNormalize((string)($row['postal_code'] ?? ''));
        $city = addrStreetsNormalize((string)($row['city'] ?? ''));
        if ($plz === '' || $city === '') { continue; }
        $postalSource[addrStreetsPostalKey($cc, $plz, $city)] = [
            'country_code' => $cc,
            'postal_code' => $plz,
            'city' => $city,
            'district' => addrStreetsNormalize((string)($row['district'] ?? '')),
            'federal_state' => addrStreetsNormalize((string)($row['federal_state'] ?? '')),
        ];
    }

    $existingPostal = [];
    foreach ($db->query("SELECT country_code, postal_code, city, district, federal_state FROM address_postal_codes WHERE country_code = 'DE' ORDER BY postal_code, city") as $row) {
        $existingPostal[addrStreetsPostalKey((string)$row['country_code'], (string)$row['postal_code'], (string)$row['city'])] = $row;
    }

    foreach ($postalSource as $key => $src) {
        if (!isset($existingPostal[$key])) {
            $res = addrStreetsUpsertPostalRow($db, $src, 'DE', true);
            if ($res['action'] === 'new') $stats['postal_codes']['new']++;
            elseif ($res['action'] === 'change') $stats['postal_codes']['change']++;
            elseif ($res['action'] === 'skipped') $stats['postal_codes']['skipped']++;
            else $stats['postal_codes']['unchanged']++;
            continue;
        }

        $current = $existingPostal[$key];
        $currentDistrict = addrStreetsNormalize((string)($current['district'] ?? ''));
        $currentState = addrStreetsNormalize((string)($current['federal_state'] ?? ''));
        if ((string)$currentDistrict !== (string)($src['district'] ?? '') || (string)$currentState !== (string)($src['federal_state'] ?? '')) {
            $res = addrStreetsUpsertPostalRow($db, $src, 'DE', true);
            if ($res['action'] === 'change') $stats['postal_codes']['change']++;
            else $stats['postal_codes']['unchanged']++;
        } else {
            $stats['postal_codes']['unchanged']++;
        }
    }

    if ($deleteMissing) {
        foreach ($existingPostal as $key => $existing) {
            if (!isset($postalSource[$key])) {
                $db->prepare("DELETE FROM address_postal_codes WHERE country_code = :cc AND postal_code = :plz AND city = :city LIMIT 1")
                    ->execute([
                        ':cc' => (string)$existing['country_code'],
                        ':plz' => (string)$existing['postal_code'],
                        ':city' => (string)$existing['city'],
                    ]);
                addrStreetsAudit($db, 'address_postal_codes', 'delete', $existing, $existing, null, 'bc_streetdirectories');
                $stats['postal_codes']['delete']++;
            }
        }
    }

    $streetSource = [];
    foreach (addrStreetsBcStreetRows($db) as $row) {
        $cc = 'DE';
        $plz = addrStreetsNormalize((string)($row['postal_code'] ?? ''));
        $city = addrStreetsNormalize((string)($row['city'] ?? ''));
        $street = addrStreetsNormalize((string)($row['street'] ?? ''));
        if ($plz === '' || $city === '' || $street === '') { continue; }
        $streetSource[addrStreetsStreetKey($cc, $plz, $city, $street)] = [
            'country_code' => $cc,
            'postal_code' => $plz,
            'city' => $city,
            'street' => $street,
        ];
    }

    $existingStreet = [];
    foreach ($db->query("SELECT country_code, postal_code, city, street FROM address_streets WHERE country_code = 'DE' ORDER BY postal_code, city, street") as $row) {
        $existingStreet[addrStreetsStreetKey((string)$row['country_code'], (string)$row['postal_code'], (string)$row['city'], (string)$row['street'])] = $row;
    }

    foreach ($streetSource as $key => $src) {
        if (!isset($existingStreet[$key])) {
            $res = addrStreetsUpsertStreetRow($db, $src, 'DE', true);
            if ($res['action'] === 'new') $stats['streets']['new']++;
            elseif ($res['action'] === 'skipped') $stats['streets']['skipped']++;
            else $stats['streets']['unchanged']++;
        } else {
            $stats['streets']['unchanged']++;
        }
    }

    if ($deleteMissing) {
        foreach ($existingStreet as $key => $existing) {
            if (!isset($streetSource[$key])) {
                $db->prepare("DELETE FROM address_streets WHERE country_code = :cc AND postal_code = :plz AND city = :city AND street = :street LIMIT 1")
                    ->execute([
                        ':cc' => (string)$existing['country_code'],
                        ':plz' => (string)$existing['postal_code'],
                        ':city' => (string)$existing['city'],
                        ':street' => (string)$existing['street'],
                    ]);
                addrStreetsAudit($db, 'address_streets', 'delete', $existing, $existing, null, 'bc_streetdirectories');
                $stats['streets']['delete']++;
            }
        }
    }

    return $stats;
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
 * Importiert PLZ→Ort-Zeilen (idempotent, per Upsert).
 *
 * @param iterable<array{postal_code?:string,city?:string,district?:string,federal_state?:string}> $rows
 * @return array{inserted:int,updated:int,skipped:int,total:int}
 */
function addrStreetsImportPostalCodes(PDO $db, iterable $rows, string $countryCode = 'DE'): array
{
    addrStreetsEnsureSchema($db);
    $countryCode = strtoupper(trim($countryCode)) ?: 'DE';

    $stmt = $db->prepare(
        "INSERT INTO address_postal_codes (country_code, postal_code, city, district, federal_state)
         VALUES (:cc, :plz, :city, :district, :state)
         ON DUPLICATE KEY UPDATE
            district      = VALUES(district),
            federal_state = VALUES(federal_state),
            updated_at    = CURRENT_TIMESTAMP"
    );

    $stats = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'total' => 0];
    $db->beginTransaction();
    try {
        foreach ($rows as $row) {
            $stats['total']++;
            $plz  = addrStreetsNormalize((string)($row['postal_code'] ?? ''));
            $city = addrStreetsNormalize((string)($row['city'] ?? ''));
            if ($countryCode === 'DE' && !addrStreetsValidPlzDe($plz)) { $stats['skipped']++; continue; }
            if ($plz === '' || $city === '') { $stats['skipped']++; continue; }

            $district = addrStreetsNormalize((string)($row['district'] ?? ''));
            $state    = addrStreetsNormalize((string)($row['federal_state'] ?? ''));

            $stmt->execute([
                ':cc'       => $countryCode,
                ':plz'      => $plz,
                ':city'     => $city,
                ':district' => $district !== '' ? $district : null,
                ':state'    => $state !== '' ? $state : null,
            ]);
            // rowCount(): 1 = neu eingefügt, 2 = per ON DUPLICATE KEY aktualisiert, 0 = unveränderter Duplikat-Treffer
            $rc = $stmt->rowCount();
            if ($rc === 1) $stats['inserted']++;
            elseif ($rc >= 2) $stats['updated']++;
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $stats;
}

/**
 * Importiert PLZ/Ort→Straße-Zeilen (idempotent, per Upsert).
 *
 * $requireCity=false erlaubt Quellen ohne Ortsangabe (z.B. Street.csv, das nur
 * PLZ+Straße hat) — city wird dann als leerer String gespeichert statt die
 * Zeile zu überspringen; der Straßen-Lookup filtert ohnehin primär nach PLZ.
 *
 * @param iterable<array{postal_code?:string,city?:string,street?:string}> $rows
 * @return array{inserted:int,updated:int,skipped:int,total:int}
 */
function addrStreetsImportStreets(PDO $db, iterable $rows, string $countryCode = 'DE', bool $requireCity = true): array
{
    addrStreetsEnsureSchema($db);
    $countryCode = strtoupper(trim($countryCode)) ?: 'DE';

    $stmt = $db->prepare(
        "INSERT INTO address_streets (country_code, postal_code, city, street)
         VALUES (:cc, :plz, :city, :street)
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP"
    );

    $stats = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'total' => 0];
    $db->beginTransaction();
    try {
        foreach ($rows as $row) {
            $stats['total']++;
            $plz    = addrStreetsNormalize((string)($row['postal_code'] ?? ''));
            $city   = addrStreetsNormalize((string)($row['city'] ?? ''));
            $street = addrStreetsNormalize((string)($row['street'] ?? ''));
            if ($countryCode === 'DE' && !addrStreetsValidPlzDe($plz)) { $stats['skipped']++; continue; }
            if ($plz === '' || $street === '' || ($requireCity && $city === '')) { $stats['skipped']++; continue; }

            $stmt->execute([':cc' => $countryCode, ':plz' => $plz, ':city' => $city, ':street' => $street]);
            $rc = $stmt->rowCount();
            if ($rc === 1) $stats['inserted']++;
            elseif ($rc >= 2) $stats['updated']++;
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $stats;
}

/** Löscht alle Zeilen eines Landes (für einen "Ersetzen statt Ergänzen"-Import). */
function addrStreetsReplaceAll(PDO $db, string $countryCode = 'DE'): void
{
    addrStreetsEnsureSchema($db);
    $countryCode = strtoupper(trim($countryCode)) ?: 'DE';
    $db->prepare('DELETE FROM address_streets WHERE country_code = :cc')->execute([':cc' => $countryCode]);
    $db->prepare('DELETE FROM address_postal_codes WHERE country_code = :cc')->execute([':cc' => $countryCode]);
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
    addrStreetsEnsureSchema($db);
    $stmt = $kisDb->query('SELECT DISTINCT Code, City FROM PostCode');
    $rows = (function () use ($stmt) {
        foreach ($stmt as $row) {
            yield ['postal_code' => (string)($row['Code'] ?? ''), 'city' => (string)($row['City'] ?? '')];
        }
    })();
    return addrStreetsImportPostalCodes($db, $rows);
}

/** Migriert StreetCode (`Post Code`, `Street Name`) → address_streets, Ort je PLZ aus address_postal_codes. */
function addrStreetsMigrateKisStreets(PDO $db, PDO $kisDb): array
{
    addrStreetsEnsureSchema($db);

    $citiesByPlz = [];
    $pcStmt = $db->query("SELECT postal_code, city FROM address_postal_codes WHERE country_code = 'DE'");
    foreach ($pcStmt as $row) {
        $citiesByPlz[$row['postal_code']][] = $row['city'];
    }

    $stmt = $kisDb->query('SELECT `Post Code` AS plz, `Street Name` AS street FROM StreetCode');
    $rows = (function () use ($stmt, $citiesByPlz) {
        foreach ($stmt as $row) {
            $plz    = addrStreetsNormalize((string)($row['plz'] ?? ''));
            $street = addrStreetsNormalize((string)($row['street'] ?? ''));
            if ($plz === '' || $street === '') continue;
            foreach ($citiesByPlz[$plz] ?? [] as $city) {
                yield ['postal_code' => $plz, 'city' => $city, 'street' => $street];
            }
        }
    })();
    return addrStreetsImportStreets($db, $rows);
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
    return [
        'postal_codes' => addrStreetsMigrateKisPostalCodes($db, $kisDb),
        'streets'      => addrStreetsMigrateKisStreets($db, $kisDb),
    ];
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

/**
 * Übernimmt den kompletten BC-Straßenverzeichnis-Bestand (bc_records) in die
 * normalisierten Adresstabellen (idempotent, per Upsert — siehe
 * addrStreetsImportPostalCodes/addrStreetsImportStreets). Vorher muss
 * mindestens einmal ein BC-Vollabruf des Entity-Sets "streetdirectories"
 * gelaufen sein (bc_contacts.php?entity=streetdirectories).
 *
 * Läuft in einem Rutsch durch — bei großen Beständen kann das ein einzelnes
 * HTTP-Request-Zeitlimit sprengen (503). Für den Aufruf aus dem Browser daher
 * addrStreetsSyncFromBcBatch() verwenden (siehe unten); diese Funktion bleibt
 * für CLI-/Cron-Aufrufe ohne Webserver-Timeout nutzbar.
 *
 * @return array{postal_codes:array,streets:array}
 */
function addrStreetsSyncFromBc(PDO $db): array
{
    addrStreetsEnsureSchema($db);
    return addrStreetsSyncBcReconcile($db, true);
}

/**
 * Ein Batch-Schritt der BC-Synchronisation (Keyset-Pagination über
 * bc_records.record_key, Teil der Primärschlüssel-Reihenfolge). Für den
 * Aufruf per AJAX-Polling aus address_streets.php gedacht: verarbeitet je
 * Aufruf nur $limit Zeilen, damit kein einzelner Request lange läuft und der
 * Webserver keinen 503 wegen eines Timeouts wirft. Der Aufrufer übergibt den
 * `last_key` der vorigen Antwort als $afterKey, bis `done` true ist.
 *
 * @return array{processed:int,last_key:?string,done:bool,postal:array,streets:array}
 */
function addrStreetsSyncFromBcBatch(PDO $db, string $afterKey = '', int $limit = 2000): array
{
    addrStreetsEnsureSchema($db);

    if ($afterKey === '') {
        $recon = addrStreetsSyncBcReconcile($db, true);
        $postal = $recon['postal_codes'];
        $street = $recon['streets'];

        $postalTotal = (int)($postal['new'] ?? 0) + (int)($postal['change'] ?? 0) + (int)($postal['delete'] ?? 0) + (int)($postal['unchanged'] ?? 0);
        $streetTotal = (int)($street['new'] ?? 0) + (int)($street['change'] ?? 0) + (int)($street['delete'] ?? 0) + (int)($street['unchanged'] ?? 0);

        return [
            'processed' => (int)$db->query("SELECT COUNT(*) FROM bc_records WHERE entity = '" . STREETDIR_ENTITY . "'")->fetchColumn(),
            'last_key' => null,
            'done' => true,
            'postal' => [
                'inserted' => (int)($postal['new'] ?? 0),
                'updated' => (int)($postal['change'] ?? 0),
                'deleted' => (int)($postal['delete'] ?? 0),
                'skipped' => (int)($postal['skipped'] ?? 0),
                'total' => $postalTotal,
            ],
            'streets' => [
                'inserted' => (int)($street['new'] ?? 0),
                'updated' => (int)($street['change'] ?? 0),
                'deleted' => (int)($street['delete'] ?? 0),
                'skipped' => (int)($street['skipped'] ?? 0),
                'total' => $streetTotal,
            ],
        ];
    }

    $stmt = $db->prepare(
        "SELECT record_key, raw_json FROM bc_records
         WHERE entity = '" . STREETDIR_ENTITY . "' AND record_key > :after
         ORDER BY record_key LIMIT :lim"
    );
    $stmt->bindValue(':after', $afterKey);
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $postalRows = [];
    $streetRows = [];
    $lastKey = $afterKey !== '' ? $afterKey : null;
    foreach ($rows as $r) {
        $lastKey = (string)$r['record_key'];
        $rec = json_decode((string)$r['raw_json'], true);
        if (!is_array($rec)) continue;
        $plz    = streetdirPick($rec, 'postcode');
        $city   = streetdirPick($rec, 'city');
        $street = streetdirPick($rec, 'street');
        if ($plz === '' || $city === '') continue;
        $postalRows[] = ['postal_code' => $plz, 'city' => $city];
        if ($street !== '') $streetRows[] = ['postal_code' => $plz, 'city' => $city, 'street' => $street];
    }

    $empty = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'total' => 0];
    return [
        'processed' => count($rows),
        'last_key'  => $lastKey,
        'done'      => count($rows) < $limit,
        'postal'    => $postalRows ? addrStreetsImportPostalCodes($db, $postalRows) : $empty,
        'streets'   => $streetRows ? addrStreetsImportStreets($db, $streetRows) : $empty,
    ];
}
