<?php
declare(strict_types=1);

function rfEventFields(): array
{
    $fields = [
        'id', 'clean', 'event_id', 'topic', 'date_intern', 'date_extern', 'time',
        'address', 'zipcode', 'city', 'location', 'frame', 'description',
    ];
    for ($index = 1; $index <= 10; $index++) {
        $fields[] = 'speaker_' . $index;
        $fields[] = 'address_' . $index;
        $fields[] = 'topic_' . $index;
    }
    return [...$fields, 'leadx', 'thema', 'memberid', 'organizer', 'actions'];
}

function rfNormalizeEventBatch(mixed $events, ?array &$temporaryTitles = null, ?array &$timeCorrections = null): array
{
    $temporaryTitles = [];
    $timeCorrections = [];
    if (!is_array($events) || !array_is_list($events) || count($events) < 1 || count($events) > 10000) {
        throw new InvalidArgumentException('events muss eine Liste mit 1 bis 10000 Datensätzen sein.');
    }

    $fields = rfEventFields();
    $normalized = [];
    foreach ($events as $index => $event) {
        if (!is_array($event)) throw new InvalidArgumentException('Event ' . ($index + 1) . ' ist kein JSON-Objekt.');
        foreach (['id', 'event_id'] as $required) {
            if (!isset($event[$required]) || !is_numeric($event[$required]) || (int)$event[$required] < 1) {
                throw new InvalidArgumentException('Event ' . ($index + 1) . ': ' . $required . ' muss eine positive Zahl sein.');
            }
        }

        $row = [];
        foreach ($fields as $field) {
            $value = $event[$field] ?? '';
            if (!is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('Event ' . ($index + 1) . ': ' . $field . ' muss ein einfacher Wert sein.');
            }
            $row[$field] = in_array($field, ['id', 'event_id'], true) ? (int)$value : (string)($value ?? '');
        }
        if (trim($row['thema']) === '') {
            $category = trim($row['topic']);
            if ($category === '') {
                throw new InvalidArgumentException('Event ' . $row['event_id'] . ': Titel und Ursprungskategorie fehlen.');
            }
            $row['thema'] = mb_strtoupper(mb_substr($category, 0, 1, 'UTF-8'), 'UTF-8')
                . mb_substr($category, 1, null, 'UTF-8');
            $temporaryTitles[] = ['event_id' => $row['event_id'], 'title' => $row['thema']];
        }
        if (preg_match('/^\s*\d{1,2}:\d{2}\s*-\s*24:00\s*$/D', $row['time'])) {
            $originalTime = $row['time'];
            $row['time'] = preg_replace('/24:00\s*$/D', '23:59', $originalTime);
            $timeCorrections[] = ['event_id' => $row['event_id'], 'title' => $row['thema'], 'before' => $originalTime, 'after' => $row['time']];
        }
        $normalized[] = $row;
    }
    return $normalized;
}

function rfLandkreiseFields(): array
{
    return ['BLKR', 'KREIS', 'SITZ', 'B_NR', 'B_NAME', 'UMGEBUNG'];
}

function rfNormalizeLandkreiseBatch(mixed $rows): array
{
    if (!is_array($rows) || !array_is_list($rows) || count($rows) < 1 || count($rows) > 10000) {
        throw new InvalidArgumentException('landkreise muss eine Liste mit 1 bis 10000 Datensätzen sein.');
    }

    $normalized = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row)) throw new InvalidArgumentException('Landkreis ' . ($index + 1) . ' ist kein JSON-Objekt.');
        $item = [];
        foreach (rfLandkreiseFields() as $field) {
            $value = $row[$field] ?? '';
            if (!is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('Landkreis ' . ($index + 1) . ': ' . $field . ' muss ein einfacher Wert sein.');
            }
            $item[$field] = (string)($value ?? '');
        }
        if (trim($item['BLKR']) === '') {
            throw new InvalidArgumentException('Landkreis ' . ($index + 1) . ': BLKR darf nicht leer sein.');
        }
        $normalized[] = $item;
    }
    return $normalized;
}

function rfEnsureTables(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS rf_lksk_runs (
        run_id VARCHAR(64) NOT NULL PRIMARY KEY,
        source VARCHAR(120) NOT NULL DEFAULT 'lksk_dump.php',
        state VARCHAR(24) NOT NULL DEFAULT 'processing',
        received_count INT UNSIGNED NOT NULL DEFAULT 0,
        result_http SMALLINT UNSIGNED DEFAULT NULL,
        description TEXT DEFAULT NULL,
        started_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        finished_at DATETIME(3) DEFAULT NULL,
        KEY idx_rf_lksk_started (started_at),
        KEY idx_rf_lksk_state (state, started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS rf_ba_bestellungen_runs (
        run_id VARCHAR(64) NOT NULL PRIMARY KEY,
        source VARCHAR(120) NOT NULL DEFAULT 'ba_bestellungen_dump.php',
        state VARCHAR(24) NOT NULL DEFAULT 'processing',
        received_count INT UNSIGNED NOT NULL DEFAULT 0,
        result_http SMALLINT UNSIGNED DEFAULT NULL,
        description TEXT DEFAULT NULL,
        started_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        finished_at DATETIME(3) DEFAULT NULL,
        KEY idx_rf_ba_orders_started (started_at),
        KEY idx_rf_ba_orders_state (state, started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS rf_aktionspartner_runs (
        run_id VARCHAR(64) NOT NULL PRIMARY KEY,
        source VARCHAR(120) NOT NULL DEFAULT 'aktionspartner_dump.php',
        state VARCHAR(24) NOT NULL DEFAULT 'processing',
        received_count INT UNSIGNED NOT NULL DEFAULT 0,
        result_http SMALLINT UNSIGNED DEFAULT NULL,
        description TEXT DEFAULT NULL,
        started_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        finished_at DATETIME(3) DEFAULT NULL,
        KEY idx_rf_ap_started (started_at),
        KEY idx_rf_ap_state (state, started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS rf_ba_runs (
        run_id VARCHAR(64) NOT NULL PRIMARY KEY,
        source VARCHAR(120) NOT NULL DEFAULT 'beauftragte_dump.php',
        state VARCHAR(24) NOT NULL DEFAULT 'processing',
        received_count INT UNSIGNED NOT NULL DEFAULT 0,
        result_http SMALLINT UNSIGNED DEFAULT NULL,
        description TEXT DEFAULT NULL,
        started_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        finished_at DATETIME(3) DEFAULT NULL,
        KEY idx_rf_ba_started (started_at),
        KEY idx_rf_ba_state (state, started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS rf_event_runs (
        run_id         VARCHAR(64) NOT NULL PRIMARY KEY,
        source         VARCHAR(120) NOT NULL DEFAULT '',
        state          VARCHAR(24) NOT NULL DEFAULT 'processing',
        received_count INT UNSIGNED NOT NULL DEFAULT 0,
        result_http    SMALLINT UNSIGNED DEFAULT NULL,
        description    TEXT DEFAULT NULL,
        started_at     DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        finished_at    DATETIME(3) DEFAULT NULL,
        KEY idx_rf_runs_started (started_at),
        KEY idx_rf_runs_state (state, started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS rf_status_log (
        id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        run_id        VARCHAR(64) DEFAULT NULL,
        timestamp     DATETIME(3) NOT NULL,
        used_endpoint VARCHAR(255) NOT NULL,
        status        SMALLINT UNSIGNED NOT NULL,
        description   TEXT NOT NULL,
        received_at   DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        KEY idx_rf_status_received (received_at),
        KEY idx_rf_status_run (run_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS rf_landkreise_runs (
        run_id         VARCHAR(64) NOT NULL PRIMARY KEY,
        source         VARCHAR(120) NOT NULL DEFAULT 'landkreise_dump.php',
        state          VARCHAR(24) NOT NULL DEFAULT 'processing',
        received_count INT UNSIGNED NOT NULL DEFAULT 0,
        result_http    SMALLINT UNSIGNED DEFAULT NULL,
        description    TEXT DEFAULT NULL,
        started_at     DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        finished_at    DATETIME(3) DEFAULT NULL,
        KEY idx_rf_landkreise_started (started_at),
        KEY idx_rf_landkreise_state (state, started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function rfParseTimestamp(mixed $value): string
{
    if (!is_string($value) || trim($value) === '') throw new InvalidArgumentException('timestamp fehlt.');
    try {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    } catch (Throwable) {
        throw new InvalidArgumentException('timestamp muss ein gültiger ISO-8601-Zeitpunkt sein.');
    }
}
