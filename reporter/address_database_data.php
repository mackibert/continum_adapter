<?php
declare(strict_types=1);

require_once __DIR__ . '/bc_http.php';
require_once __DIR__ . '/lib/address_directory.php';

function addrDbEnsureSchema(PDO $db): void
{
    addrAuditEnsureSchema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS address_database_errors (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        run_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        system_id VARCHAR(36) NULL,
        created_at DATETIME NOT NULL,
        reason TEXT NOT NULL,
        raw_json LONGTEXT NOT NULL,
        KEY idx_address_errors_run (run_id, id),
        KEY idx_address_errors_record (run_id, system_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS address_database_records (
        system_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
        postal_code VARCHAR(32) NOT NULL,
        city VARCHAR(255) NOT NULL,
        street VARCHAR(255) NOT NULL,
        country_code VARCHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
        directory_version TINYINT UNSIGNED NOT NULL DEFAULT 0,
        system_modified_at VARCHAR(40) NOT NULL,
        raw_json LONGTEXT NOT NULL,
        synced_at DATETIME NOT NULL,
        KEY idx_address_db_postal (postal_code, city),
        KEY idx_address_db_city (city),
        KEY idx_directory_postal (country_code, postal_code, city),
        KEY idx_directory_city (country_code, city, postal_code),
        KEY idx_directory_backfill (directory_version, system_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS address_database_staging LIKE address_database_records");
    $db->exec("CREATE TABLE IF NOT EXISTS address_database_sync (
        id TINYINT NOT NULL PRIMARY KEY,
        source_url TEXT NULL,
        mode VARCHAR(8) NULL,
        run_id CHAR(32) NULL,
        next_link MEDIUMTEXT NULL,
        started_at DATETIME NULL,
        run_cutoff VARCHAR(40) NULL,
        watermark VARCHAR(40) NULL,
        last_full_sync_at DATETIME NULL,
        last_delta_sync_at DATETIME NULL,
        last_success_at DATETIME NULL,
        last_attempt_at DATETIME NULL,
        fetched BIGINT UNSIGNED NOT NULL DEFAULT 0,
        inserted BIGINT UNSIGNED NOT NULL DEFAULT 0,
        updated BIGINT UNSIGNED NOT NULL DEFAULT 0,
        deleted BIGINT UNSIGNED NOT NULL DEFAULT 0,
        last_error TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("INSERT IGNORE INTO address_database_sync (id) VALUES (1)");
    foreach (['address_database_records', 'address_database_staging'] as $table) {
        $columns = $db->query("SHOW COLUMNS FROM {$table}")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('country_code', $columns, true)) {
            $db->exec("ALTER TABLE {$table} ADD country_code VARCHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL");
        }
        if (!in_array('directory_version', $columns, true)) {
            $db->exec("ALTER TABLE {$table} ADD directory_version TINYINT UNSIGNED NOT NULL DEFAULT 0");
        }
        $indexes = $db->query("SHOW INDEX FROM {$table}")->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($indexes, 'Key_name');
        foreach (['idx_directory_postal' => '(country_code, postal_code, city)',
            'idx_directory_city' => '(country_code, city, postal_code)',
            'idx_directory_backfill' => '(directory_version, system_id)'] as $name => $definition) {
            if (!in_array($name, $names, true)) $db->exec("ALTER TABLE {$table} ADD INDEX {$name} {$definition}");
        }
    }
    addrDbBackfillDirectory($db);
}

/** Version 2 repairs empty projections and applies the confirmed DE source default. */
function addrDbBackfillDirectory(PDO $db, int $limit = 500): int
{
    $limit = max(1, min(2000, $limit));
    $processed = 0;
    foreach (['address_database_records', 'address_database_staging'] as $table) {
        $rows = $db->query("SELECT system_id, postal_code, city, street, raw_json FROM {$table}
            WHERE directory_version < 2 ORDER BY directory_version, system_id LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $db->prepare("UPDATE {$table} SET postal_code = ?, city = ?, street = ?, country_code = ?,
            directory_version = 2 WHERE system_id = ? AND directory_version < 2");
        $db->beginTransaction();
        try {
            foreach ($rows as $row) {
                $raw = json_decode($row['raw_json'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($raw)) throw new RuntimeException('Ungültiges Roh-JSON bei Adressmigration: ' . $row['system_id']);
                // Keep populated projections; repair only missing fields from their original BC record.
                $projection = addrDbAddressFields($raw);
                $postal = addrDirectoryNormalize($row['postal_code']);
                $city = addrDirectoryNormalize($row['city']);
                $street = addrDirectoryNormalize($row['street']);
                $stmt->execute([$postal !== '' ? $postal : $projection['postcode'],
                    $city !== '' ? $city : $projection['city'], $street !== '' ? $street : $projection['street'],
                    $projection['country'],
                    $row['system_id']]);
                $processed += $stmt->rowCount();
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
    return $processed;
}

function addrDbState(PDO $db): array
{
    $state = $db->query("SELECT * FROM address_database_sync WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!$state) throw new RuntimeException('Sync-Status der Adressdatenbank fehlt.');
    return $state;
}

function addrDbDueMode(array $state, int $now): ?string
{
    if (!empty($state['mode'])) return $state['mode'];
    if (empty($state['last_full_sync_at']) ||
        $now - strtotime($state['last_full_sync_at'] . ' UTC') >= 86400) return 'full';
    if (empty($state['last_success_at']) ||
        $now - strtotime($state['last_success_at'] . ' UTC') >= 3600) return 'delta';
    return null;
}

function addrDbValidateUrl(string $url, string $source): void
{
    $candidate = parse_url($url);
    $base = parse_url($source);
    if (!$candidate || !$base ||
        ($candidate['scheme'] ?? '') !== 'https' ||
        ($base['scheme'] ?? '') !== 'https' ||
        empty($base['host']) ||
        strtolower($candidate['host'] ?? '') !== strtolower($base['host']) ||
        ($candidate['port'] ?? 443) !== ($base['port'] ?? 443) ||
        rawurldecode($candidate['path'] ?? '') !== rawurldecode($base['path'] ?? '') ||
        isset($candidate['user']) || isset($candidate['pass']) || isset($candidate['fragment'])) {
        throw new RuntimeException('Ungültige BC-Folgeseiten-URL. Sync wurde nicht fortgeschrieben.');
    }
}

function addrDbAddressFields(array $record): array
{
    $fields = [];
    $candidates = [
        'postcode' => ['postCode', 'postcode', 'zipCode', 'plz'],
        'city' => ['city', 'cityName', 'place', 'ort'],
        'street' => ['street', 'streetName', 'name', 'strasse', 'streetname'],
    ];
    foreach (['postcode' => 32, 'city' => 255, 'street' => 255] as $kind => $limit) {
        $fields[$kind] = '';
        foreach ($candidates[$kind] as $field) {
            if (isset($record[$field]) && !is_string($record[$field])) {
                throw new RuntimeException('Ungültiges BC-Adressfeld: ' . $field);
            }
            if ($fields[$kind] === '' && isset($record[$field])) {
                $fields[$kind] = addrDirectoryNormalize($record[$field]);
            }
        }
        if (mb_strlen($fields[$kind], 'UTF-8') > $limit) {
            throw new RuntimeException('BC-Adressfeld zu lang: ' . $kind);
        }
    }
    if (isset($record['countryCode']) && !is_string($record['countryCode'])) {
        throw new RuntimeException('Ungültiges BC-Adressfeld: countryCode');
    }
    $country = addrDirectoryCountry($record['countryCode'] ?? '');
    $fields['country'] = $country === '' ? 'DE' : (preg_match('/^[A-Z]{2}$/D', $country) ? $country : null);
    return $fields;
}

function addrDbNormalizeRecord(array $record): array
{
    $id = $record['systemId'] ?? null;
    $modified = $record['systemModifiedAt'] ?? null;
    if (!is_string($id) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id) ||
        !is_string($modified) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|[+-]\d{2}:\d{2})$/D', $modified)) {
        throw new RuntimeException('BC-Datensatz ohne gültige systemId/systemModifiedAt; Datensatz wurde nicht übernommen.');
    }
    $fields = addrDbAddressFields($record);
    ksort($record);
    return [
        'id' => strtolower($id),
        'postal' => $fields['postcode'],
        'city' => $fields['city'],
        'street' => $fields['street'],
        'country' => $fields['country'],
        'modified' => $modified,
        'json' => json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ];
}

function addrDbFetcher(array $config): Closure
{
    $token = null;
    return static function (string $url) use ($config, &$token): array {
        $token ??= bcGetAccessToken($config);
        return bcHttpGet($url, $token, [
            'connect' => min(10, max(1, $config['timeouts']['connect'])),
            'request' => min(30, max(1, $config['timeouts']['request'])),
        ], ['Prefer: odata.maxpagesize=500']);
    };
}

/**
 * Eine BC-Seite pro Schritt. Daten und Cursor werden gemeinsam committed.
 * Der Vollabruf bleibt bis zum atomaren Abschluss ausschließlich im Staging.
 */
function addrDbSyncStep(PDO $db, string $requested = 'auto', ?array $config = null, ?callable $fetch = null, ?string $runId = null): array
{
    if (!in_array($requested, ['auto', 'full', 'delta', 'restart_full'], true)) {
        throw new InvalidArgumentException('Unbekannter Sync-Modus.');
    }
    if ($requested === 'restart_full' && $runId !== null && !preg_match('/^[0-9a-f]{32}$/D', $runId)) {
        throw new InvalidArgumentException('Ungültige Neustart-Lauf-ID.');
    }
    $lock = 'addrdb:' . hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn());
    $lock = substr($lock, 0, 64);
    $stmt = $db->prepare('SELECT GET_LOCK(?, 0)');
    $stmt->execute([$lock]);
    $acquired = $stmt->fetchColumn();
    if ($acquired === null || $acquired === false) {
        throw new RuntimeException('Datenbanksperre für den Adressabgleich konnte nicht angefordert werden.');
    }
    if ((int)$acquired !== 1) {
        return ['ok' => true, 'busy' => true, 'done' => false];
    }
    $ready = false;
    try {
        $schemaReady = (int)$db->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN
            ('address_database_records','address_database_staging','address_database_sync','address_database_errors')")->fetchColumn() === 4;
        if ($schemaReady) {
            $schemaReady = (int)$db->query("SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema=DATABASE() AND table_name IN ('address_database_records','address_database_staging')
                AND column_name IN ('country_code','directory_version')")->fetchColumn() === 4;
        }
        if (!$schemaReady) addrDbEnsureSchema($db);
        $ready = true;
        $state = addrDbState($db);
        // Eine verlorene HTTP-Antwort darf denselben Neustart nicht erneut ausführen.
        $restartRunId = $requested === 'restart_full' ? $runId : null;
        if ($restartRunId !== null && $state['run_id'] !== $restartRunId) {
            $runId = null;
        } elseif ($restartRunId !== null) {
            $requested = 'full';
        }
        if ($runId !== null) {
            if ($state['run_id'] !== $runId) {
                throw new RuntimeException('Der Import wurde zwischenzeitlich neu gestartet. Bitte Seite neu laden.');
            }
            if (empty($state['mode'])) {
                return ['ok' => true, 'done' => true, 'state' => $state];
            }
        }
        $mode = $requested === 'auto' ? addrDbDueMode($state, time())
            : ($requested === 'restart_full' ? 'full' : $requested);
        if ($mode === null) {
            return ['ok' => true, 'done' => true, 'idle' => true, 'state' => $state];
        }
        $config ??= bcBuildConfig();
        $source = rtrim($config['read_base'], '/') . '/streetdirectories';
        addrDbValidateUrl($source, $source);
        if ($requested !== 'restart_full' && !empty($state['mode'])) {
            if ($state['source_url'] !== $source) {
                throw new RuntimeException('BC-Quelle geändert. Bitte Vollimport neu starten.');
            }
            if ($mode !== $state['mode']) {
                throw new RuntimeException('Ein anderer Sync läuft bereits. Bitte fortsetzen oder Vollimport neu starten.');
            }
        } else {
            if ($requested === 'auto' && $state['source_url'] !== $source) $mode = 'full';
            if ($mode === 'delta' && (empty($state['last_full_sync_at']) || empty($state['watermark']) || $state['source_url'] !== $source)) {
                throw new RuntimeException('Vor dem Delta-Abgleich ist ein Vollimport derselben BC-Quelle erforderlich.');
            }
            if ($state['source_url'] !== $source) $mode = 'full';
            $next = $source . '?' . http_build_query(
                ['$orderby' => 'systemId'] +
                ($mode === 'delta' ? ['$filter' => 'systemModifiedAt ge ' . $state['watermark']] : [])
            );
            $db->beginTransaction();
            $db->exec('DELETE FROM address_database_staging');
            $stmt = $db->prepare("UPDATE address_database_sync SET source_url = ?, mode = ?, run_id = ?, next_link = ?,
                started_at = ?, run_cutoff = ?, fetched = 0, inserted = 0, updated = 0, deleted = 0,
                last_error = NULL WHERE id = 1");
            // Startzeit statt MAX(systemModifiedAt): Änderungen während des Abrufs bleiben im nächsten Delta.
            $stmt->execute([$source, $mode, $restartRunId ?? bin2hex(random_bytes(16)), $next, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d\TH:i:s\Z', time() - 300)]);
            $db->commit();
            $state = addrDbState($db);
        }
        $db->exec("UPDATE address_database_sync SET last_attempt_at = UTC_TIMESTAMP() WHERE id = 1");
        $next = (string)$state['next_link'];
        addrDbValidateUrl($next, $source);
        $fetch ??= addrDbFetcher($config);
        $response = $fetch($next);
        if (($response['httpCode'] ?? 0) < 200 || $response['httpCode'] >= 300) {
            throw new RuntimeException('BC-Abruf fehlgeschlagen (HTTP ' . ($response['httpCode'] ?? 0) . ').');
        }
        $data = json_decode($response['responseBody'], false, 512, JSON_THROW_ON_ERROR);
        if (!$data instanceof stdClass || !isset($data->value) || !is_array($data->value)) {
            throw new RuntimeException('Ungültige BC-Antwort: value-Liste fehlt.');
        }
        $following = $data->{'@odata.nextLink'} ?? null;
        if ($following !== null) {
            if (!is_string($following) || $following === $next) {
                throw new RuntimeException('Ungültiger BC-Seitencursor.');
            }
            addrDbValidateUrl($following, $source);
        }
        $rows = [];
        $errors = [];
        foreach ($data->value as $record) {
            try {
                if (!$record instanceof stdClass) throw new RuntimeException('Ungültiger BC-Datensatz.');
                $rows[] = addrDbNormalizeRecord((array)$record);
            } catch (RuntimeException $recordError) {
                $id = $record instanceof stdClass && is_string($record->systemId ?? null)
                    && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $record->systemId)
                    ? strtolower($record->systemId) : null;
                $errors[] = [$state['run_id'], $id, $recordError->getMessage(), addrJsonEncode($record)];
            }
        }

        $db->beginTransaction();
        $errorInsert = $db->prepare('INSERT INTO address_database_errors
            (run_id,system_id,created_at,reason,raw_json) VALUES (?,?,UTC_TIMESTAMP(),?,?)');
        foreach ($errors as $errorRow) $errorInsert->execute($errorRow);
        $target = $mode === 'full' ? 'address_database_staging' : 'address_database_records';
        $upsert = $db->prepare("INSERT INTO {$target}
            (system_id, postal_code, city, street, country_code, directory_version, system_modified_at, raw_json, synced_at)
            VALUES (:id, :postal, :city, :street, :country, 2, :modified, :json, UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE postal_code = VALUES(postal_code), city = VALUES(city),
                street = VALUES(street), country_code = VALUES(country_code), directory_version = 2,
                system_modified_at = VALUES(system_modified_at),
                raw_json = VALUES(raw_json), synced_at = VALUES(synced_at)");
        $lookup = $db->prepare('SELECT raw_json FROM address_database_records WHERE system_id = ?');
        $inserted = 0;
        $updated = 0;
        foreach ($rows as $row) {
            if ($mode === 'delta') {
                $lookup->execute([$row['id']]);
                $old = $lookup->fetchColumn();
                if ($old === false) $inserted++;
                elseif ($old !== $row['json']) $updated++;
            }
            if ($mode === 'delta') $upsert->execute($row);
        }
        if ($mode === 'full') {
            foreach (array_chunk($rows, 100) as $chunk) {
                $values = [];
                $bindings = [];
                foreach ($chunk as $row) {
                    $values[] = '(?,?,?,?,?,2,?,?,UTC_TIMESTAMP())';
                    array_push($bindings, $row['id'], $row['postal'], $row['city'], $row['street'],
                        $row['country'], $row['modified'], $row['json']);
                }
                $db->prepare("INSERT INTO address_database_staging
                    (system_id,postal_code,city,street,country_code,directory_version,system_modified_at,raw_json,synced_at)
                    VALUES " . implode(',', $values) . "
                    ON DUPLICATE KEY UPDATE postal_code=VALUES(postal_code),city=VALUES(city),street=VALUES(street),
                        country_code=VALUES(country_code),directory_version=2,system_modified_at=VALUES(system_modified_at),
                        raw_json=VALUES(raw_json),synced_at=VALUES(synced_at)")->execute($bindings);
            }
        }
        $deleted = 0;
        if ($following === null && $mode === 'full') {
            $inserted = (int)$db->query("SELECT COUNT(*) FROM address_database_staging s
                LEFT JOIN address_database_records r ON r.system_id = s.system_id WHERE r.system_id IS NULL")->fetchColumn();
            $updated = (int)$db->query("SELECT COUNT(*) FROM address_database_staging s
                JOIN address_database_records r ON r.system_id = s.system_id WHERE BINARY r.raw_json <> BINARY s.raw_json")->fetchColumn();
            $delete = $db->prepare("DELETE r FROM address_database_records r
                LEFT JOIN address_database_staging s ON s.system_id = r.system_id
                WHERE s.system_id IS NULL AND NOT EXISTS
                    (SELECT 1 FROM address_database_errors e WHERE e.run_id = ? AND e.system_id = r.system_id)");
            $delete->execute([$state['run_id']]);
            $deleted = $delete->rowCount();
            $db->exec("INSERT INTO address_database_records
                (system_id, postal_code, city, street, country_code, directory_version, system_modified_at, raw_json, synced_at)
                SELECT system_id, postal_code, city, street, country_code, directory_version, system_modified_at, raw_json, synced_at
                FROM address_database_staging WHERE 1 = 1
                ON DUPLICATE KEY UPDATE postal_code = VALUES(postal_code), city = VALUES(city),
                    street = VALUES(street), country_code = VALUES(country_code), directory_version = VALUES(directory_version),
                    system_modified_at = VALUES(system_modified_at),
                    raw_json = VALUES(raw_json), synced_at = VALUES(synced_at)");
            $db->exec('DELETE FROM address_database_staging');
        }
        $stmt = $db->prepare("UPDATE address_database_sync SET next_link = ?, fetched = fetched + ?,
            inserted = inserted + ?, updated = updated + ?, deleted = deleted + ?, last_error = NULL WHERE id = 1");
        $stmt->execute([$following, count($data->value), $inserted, $updated, $deleted]);
        if ($following === null) {
            $timeColumn = $mode === 'full' ? 'last_full_sync_at' : 'last_delta_sync_at';
            $db->exec("UPDATE address_database_sync SET mode = NULL, watermark = run_cutoff,
                {$timeColumn} = UTC_TIMESTAMP(), last_success_at = UTC_TIMESTAMP() WHERE id = 1");
        }
        $db->commit();
        $errorCount = $db->prepare('SELECT COUNT(*) FROM address_database_errors WHERE run_id = ?');
        $errorCount->execute([$state['run_id']]);
        return ['ok' => true, 'done' => $following === null, 'errors' => (int)$errorCount->fetchColumn(), 'state' => addrDbState($db)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($ready) {
            $stmt = $db->prepare("UPDATE address_database_sync SET last_error = ? WHERE id = 1");
            $stmt->execute([mb_substr($e->getMessage(), 0, 4000)]);
        }
        throw $e;
    } finally {
        $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$lock]);
    }
}
