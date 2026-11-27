<?php
declare(strict_types=1);
require_once __DIR__ . '/shopping_members.php';

final class ShoppingZ2X
{
    public const FROM = '2026-10-01 00:00:00';
    public const TEXT_FIELDS = [
        'identifikation','medium','mediumcodierung','anrede','titel','vorname','nachname',
        'adresszusatz','firmaprivat','strasse','plz','ort','land','street_alt','plz_alt',
        'ort_alt','land_alt','email','zahlungsmethode','konto','kontoinhaber','bank','blz',
        'mnr','weitere_bestellungen','bearbeitet','institution',
    ];

    public function __construct(private PDO $db) {}

    private function rows(string $sql, array $args = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function insert(string $table, array $row): void
    {
        $columns = '`' . implode('`,`', array_keys($row)) . '`';
        $sql = "INSERT INTO `$table` ($columns) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ')';
        $this->db->prepare($sql)->execute(array_values($row));
    }

    public static function project(array $head, array $item, array $catalog, array $membership): array
    {
        $warnings = [];
        $mode = mb_strtolower(trim((string)($head['paymentmode'] ?? '')));
        [$prefix, $payment] = match ($mode) {
            'lastschrift', 'lastdeb', 'last' => ['E', 'LASTDEB'],
            'vorkasse' => ['V', 'VORKASSE'],
            'rechnung' => ['B', 'RECHNUNG'],
            '' => ['B', ''],
            'kostenfrei' => ['B', 'kostenfrei'],
            default => [null, null],
        };
        if ($prefix === null) $warnings[] = 'Unbekannte Zahlungsart; Identifikation nicht sicher ableitbar.';
        $number = trim((string)($head['ordernumber'] ?? ''));
        $ident = $prefix !== null && preg_match('/^[0-9]+$/D', $number) && (int)$number > 0
            ? $prefix . '2020-' . $number : null;
        if ($ident === null) $warnings[] = 'Keine sicher ableitbare Bestellidentifikation (offener oder unklarer Warenkorb).';
        $code = trim((string)($item['item_id'] ?? ''));
        $matches = [];
        foreach ($catalog as $entry) {
            if ($code === '' || ((string)$entry['item_id'] !== $code && (string)$entry['id'] !== $code)) continue;
            $name = trim((string)$entry['name']);
            $canonical = trim((string)$entry['item_id']) ?: $code;
            if ($name !== '') $matches[$name . "\0" . $canonical] = [$name, $canonical];
        }
        $resolved = count($matches) === 1 ? array_values($matches)[0] : [null, $code];
        if (count($matches) !== 1) $warnings[] = 'Artikelkatalog: ' . (count($matches) ? 'mehrdeutige Zuordnung.' : 'kein eindeutiger Treffer.');
        $qty = filter_var($item['amount'] ?? null, FILTER_VALIDATE_INT);
        if ($qty === false || $qty === null || $qty < -2147483648 || $qty > 2147483647) {
            $qty = null;
            $warnings[] = 'Ungültige Menge.';
        } elseif ($qty <= 0) $warnings[] = 'Menge ist null oder negativ; unverändert übernommen.';
        $price = is_numeric($item['price'] ?? null) ? (float)$item['price'] : null;
        $line = $qty !== null && $price !== null ? round($qty * $price, 2) : null;
        if ($line === null || !is_finite($line) || abs($line) >= 1e18) {
            $line = null;
            $warnings[] = 'Positionsbetrag nicht sicher berechenbar.';
        } elseif ($price < 0) $warnings[] = 'Negativer Quellpreis.';

        $alternate = false;
        foreach (['streetneu','housenumberneu','zipcodeneu','cityneu','countryneu'] as $field) {
            if (trim((string)($head[$field] ?? '')) !== '') $alternate = true;
        }
        $original = ['strasse' => trim(($head['street'] ?? '') . ' ' . ($head['streetno'] ?? '')),
            'plz' => $head['zipcode'] ?? '', 'ort' => $head['city'] ?? '', 'land' => $head['country'] ?? ''];
        $address = $alternate
            ? ['strasse' => trim(($head['streetneu'] ?? '') . ' ' . ($head['housenumberneu'] ?? '')),
                'plz' => $head['zipcodeneu'] ?? '', 'ort' => $head['cityneu'] ?? '', 'land' => $head['countryneu'] ?? '']
            : $original;
        foreach (['firstname','lastname','email'] as $field) {
            if (trim((string)($head[$field] ?? '')) === '') $warnings[] = 'Quellangabe fehlt: ' . $field;
        }
        if (in_array('', array_map('trim', array_map('strval', $address)), true)) $warnings[] = 'Lieferadresse unvollständig.';
        if ($payment === 'LASTDEB' && (empty($head['iban']) || empty($head['holder']))) $warnings[] = 'Lastschrift-Bankdaten unvollständig.';
        $memberIds = $membership['member_ids'];
        if (count($memberIds) !== 1) $warnings[] = 'Mitgliedsnummer nicht eindeutig aus E-Mail ableitbar.';
        $row = array_fill_keys(self::TEXT_FIELDS, '');
        $row = array_replace($row, [
            'timestamp' => $head['timestamp'], 'identifikation' => $ident,
            'medium' => $resolved[0], 'mediumcodierung' => $resolved[1],
            'anrede' => $head['salutation'] ?? '', 'titel' => $head['title'] ?? '',
            'vorname' => $head['firstname'] ?? '', 'nachname' => $head['lastname'] ?? '',
            'adresszusatz' => $head['department'] ?? '', 'firmaprivat' => $head['company'] ?? '',
            ...$address,
            'street_alt' => $alternate ? $original['strasse'] : '', 'plz_alt' => $alternate ? $original['plz'] : '',
            'ort_alt' => $alternate ? $original['ort'] : '', 'land_alt' => $alternate ? $original['land'] : '',
            'email' => $head['email'] ?? '', 'zahlungsmethode' => $payment,
            'konto' => $payment === 'LASTDEB' ? ($head['iban'] ?? '') : '',
            'kontoinhaber' => $payment === 'LASTDEB' ? ($head['holder'] ?? '') : '',
            'blz' => $payment === 'LASTDEB' ? ($head['bic'] ?? '') : '',
            'mnr' => count($memberIds) === 1 ? $memberIds[0] : '',
            'betrag' => $line, 'anzahlprivate' => $qty,
        ]);
        if ((float)($item['shipping'] ?? 0) !== 0.0) $warnings[] = 'Quell-Versandkosten nur dokumentiert; keine zusätzliche z2-Position erfunden.';
        return ['row' => $row, 'warnings' => $warnings];
    }

    public function rebuild(callable $progress): array
    {
        $database = (string)$this->db->query('SELECT DATABASE()')->fetchColumn();
        $lock = 'z2x:' . substr(hash('sha256', $database), 0, 60);
        if ((int)$this->rows('SELECT GET_LOCK(?,0) AS acquired', [$lock])[0]['acquired'] !== 1) {
            throw new RuntimeException('Ein z2X-Aufbau läuft bereits.');
        }
        $referenceTables = [];
        try {
            $this->schema();
            $engines = $this->rows("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('shoppingsession','shopping_item','item','item_ap','user','ba')");
            foreach ($engines as $table) {
                if (strcasecmp((string)$table['ENGINE'], 'InnoDB') !== 0) {
                    $name = (string)$table['TABLE_NAME'];
                    if (in_array($name, ['shoppingsession', 'shopping_item'], true)) {
                        throw new RuntimeException('Konsistenter Snapshot benötigt InnoDB: ' . $name);
                    }
                    $fields = match ($name) {
                        'ba' => 'memberid', 'user' => 'id,email',
                        'item', 'item_ap' => 'id,item_id,name',
                        default => throw new RuntimeException('Unbekannte Referenztabelle: ' . $name),
                    };
                    $temporary = 'z2x_ref_' . $name;
                    $this->db->exec("CREATE TEMPORARY TABLE `$temporary` ENGINE=InnoDB AS SELECT $fields FROM `$name`");
                    $referenceTables[$name] = $temporary;
                    if ($name === 'user') $this->db->exec("ALTER TABLE `$temporary` ADD INDEX (email(191))");
                }
            }
            foreach (['z2X_build','z2X_sessions_build','z2X_meta_build'] as $table) $this->db->exec("DELETE FROM `$table`");
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $cutoff = (string)$this->db->query('SELECT NOW()')->fetchColumn();
            $stats = ['sessions' => 0, 'positions' => 0, 'empty_sessions' => 0, 'review_sessions' => 0];
            $catalogs = [];
            $missingCatalogs = [];
            foreach (['item','item_ap'] as $table) {
                $source = $referenceTables[$table] ?? $table;
                try { $catalogs[$table] = $this->rows("SELECT id,item_id,name FROM `$source`"); }
                catch (PDOException $error) {
                    if (($error->errorInfo[1] ?? 0) !== 1146 || $table !== 'item_ap') throw $error;
                    $catalogs[$table] = [];
                    $missingCatalogs[$table] = true;
                }
            }
            $cursor = -1;
            do {
                $heads = $this->rows('SELECT * FROM shoppingsession WHERE id > ? AND `timestamp` >= ? AND `timestamp` <= ? ORDER BY id LIMIT 100',
                    [$cursor, self::FROM, $cutoff]);
                $members = shoppingMembers($this->db, $heads,
                    $referenceTables['user'] ?? 'user', $referenceTables['ba'] ?? 'ba');
                foreach ($heads as $head) {
                    $cursor = (int)$head['id'];
                    $sid = (string)($head['sessionid'] ?? '');
                    $warnings = [];
                    $items = [];
                    if (trim($sid) === '') $warnings[] = 'Leere Session-ID; keine sichere Artikelzuordnung.';
                    else {
                        $items = $this->rows('SELECT * FROM shopping_item WHERE session_identifier=? AND BINARY session_identifier=BINARY ? ORDER BY id', [$sid, $sid]);
                        $owners = $this->rows('SELECT COUNT(*) AS n FROM shoppingsession WHERE sessionid=? AND BINARY sessionid=BINARY ?', [$sid, $sid]);
                        if ((int)$owners[0]['n'] > 1) $warnings[] = 'Session-ID mehrfach vorhanden; jede physische Kopfzeile separat rekonstruiert.';
                    }
                    $membership = shoppingMemberGroup([$head], $members);
                    $catalog = [];
                    foreach (shoppingCatalogTables($membership) as $table) {
                        $catalog = [...$catalog, ...$catalogs[$table]];
                        if (isset($missingCatalogs[$table])) $warnings[] = 'Benötigter Artikelkatalog fehlt: ' . $table;
                    }
                    if (!$items) { $stats['empty_sessions']++; $warnings[] = 'Keine zugeordneten shopping_item-Positionen.'; }
                    $sessionWarnings = $warnings;
                    foreach ($items as $item) {
                        $projection = self::project($head, $item, $catalog, $membership);
                        $lineWarnings = array_values(array_unique([...$sessionWarnings, ...$projection['warnings']]));
                        $this->insert('z2X_build', [...$projection['row'],
                            'source_session_id' => $head['id'], 'source_item_id' => $item['id'],
                            'source_session_identifier' => $sid, 'source_item_json' => self::json($item),
                            'warnings' => self::json($lineWarnings)]);
                        $warnings = array_values(array_unique([...$warnings, ...$projection['warnings']]));
                        $stats['positions']++;
                    }
                    if ($warnings) $stats['review_sessions']++;
                    $this->insert('z2X_sessions_build', [
                        'source_session_id' => $head['id'], 'session_identifier' => $sid,
                        'timestamp' => $head['timestamp'], 'ordernumber' => $head['ordernumber'] ?? null,
                        'position_count' => count($items), 'warnings' => self::json($warnings),
                        'source_json' => self::json($head),
                    ]);
                    $stats['sessions']++;
                }
                $progress($stats);
            } while (count($heads) === 100);
            $this->insert('z2X_meta_build', ['id' => 1, 'source_from' => self::FROM, 'source_until' => $cutoff,
                'built_at' => (string)$this->db->query('SELECT NOW()')->fetchColumn(), 'summary' => self::json($stats)]);
            $this->db->commit();
            $renames = [];
            foreach (['z2X','z2X_sessions','z2X_meta'] as $table) {
                $this->db->exec("DROP TABLE IF EXISTS `{$table}_previous`");
                $renames[] = "`$table` TO `{$table}_previous`";
                $renames[] = "`{$table}_build` TO `$table`";
            }
            $this->db->exec('RENAME TABLE ' . implode(', ', $renames));
            return $stats;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        } finally {
            foreach ($referenceTables as $temporary) $this->db->exec("DROP TEMPORARY TABLE IF EXISTS `$temporary`");
            $this->rows('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function schema(): void
    {
        $text = implode(',', array_map(static fn(string $field): string => "`$field` LONGTEXT NULL", self::TEXT_FIELDS));
        $this->db->exec("CREATE TABLE IF NOT EXISTS `z2X` (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `timestamp` DATETIME NULL, $text,
            betrag DECIMAL(20,2) NULL, anzahlprivate INT NULL,
            source_session_id BIGINT NOT NULL, source_item_id BIGINT NOT NULL,
            source_session_identifier VARCHAR(255) NOT NULL, source_item_json LONGTEXT NOT NULL,
            warnings LONGTEXT NOT NULL, UNIQUE KEY source_position(source_session_id,source_item_id),
            INDEX(identifikation(191)), INDEX(`timestamp`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->exec("CREATE TABLE IF NOT EXISTS z2X_sessions (
            source_session_id BIGINT PRIMARY KEY, session_identifier VARCHAR(255) NOT NULL,
            `timestamp` DATETIME NULL, ordernumber VARCHAR(255) NULL, position_count INT NOT NULL,
            warnings LONGTEXT NOT NULL, source_json LONGTEXT NOT NULL, INDEX(`timestamp`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->exec("CREATE TABLE IF NOT EXISTS z2X_meta (
            id INT PRIMARY KEY, source_from DATETIME NOT NULL, source_until DATETIME NOT NULL,
            built_at DATETIME NOT NULL, summary LONGTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach (['z2X','z2X_sessions','z2X_meta'] as $table) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS `{$table}_build` LIKE `$table`");
        }
    }
}
