<?php
declare(strict_types=1);

final class ItemNameCleanup
{
    private const TABLES = ['item', 'item_ap'];

    public function __construct(private PDO $db) {}

    public function ensureSchema(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS item_name_snapshots (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actor VARCHAR(255) NOT NULL,
            state VARCHAR(20) NOT NULL,
            item_key VARCHAR(64) NOT NULL,
            item_ap_key VARCHAR(64) NOT NULL,
            changed_count INT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->exec("CREATE TABLE IF NOT EXISTS item_name_snapshot_rows (
            snapshot_id BIGINT UNSIGNED NOT NULL,
            source_table VARCHAR(7) NOT NULL,
            row_key VARCHAR(255) NOT NULL,
            item_id LONGTEXT NULL,
            original_name LONGTEXT NULL,
            PRIMARY KEY (snapshot_id, source_table, row_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    }

    public function catalog(): array
    {
        $catalog = [];
        foreach (self::TABLES as $table) {
            $catalog[$table] = $this->db->query("SELECT item_id, name,
                (name IS NOT NULL AND BINARY name <> BINARY TRIM(name)) AS needs_cleanup
                FROM `$table` ORDER BY name, item_id")->fetchAll(PDO::FETCH_ASSOC);
        }
        return $catalog;
    }

    public function snapshots(): array
    {
        return $this->db->query("SELECT id, created_at, actor, state, changed_count
            FROM item_name_snapshots ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function keys(): array
    {
        $stmt = $this->db->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY'
            ORDER BY ORDINAL_POSITION");
        $keys = [];
        foreach (self::TABLES as $table) {
            $stmt->execute([$table]);
            $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (count($columns) !== 1 || !preg_match('/^[a-zA-Z0-9_]+$/D', $columns[0])) {
                throw new RuntimeException("Tabelle $table benötigt einen eindeutigen einspaltigen Primärschlüssel.");
            }
            $keys[$table] = $columns[0];
        }
        return $keys;
    }

    private function lock(): void
    {
        $this->db->exec('LOCK TABLES item WRITE, item_ap WRITE, item_name_snapshots WRITE, item_name_snapshot_rows WRITE');
    }

    public function clean(string $actor): array
    {
        $keys = $this->keys();
        $this->lock();
        try {
            $stmt = $this->db->prepare("INSERT INTO item_name_snapshots (actor, state, item_key, item_ap_key) VALUES (?, 'building', ?, ?)");
            $stmt->execute([$actor, $keys['item'], $keys['item_ap']]);
            $id = (int)$this->db->lastInsertId();
            foreach (self::TABLES as $table) {
                $key = $keys[$table];
                $stmt = $this->db->prepare("INSERT INTO item_name_snapshot_rows (snapshot_id, source_table, row_key, item_id, original_name)
                    SELECT ?, ?, CAST(`$key` AS CHAR), item_id, name FROM `$table`");
                $stmt->execute([$id, $table]);
                $stmt = $this->db->prepare("SELECT COUNT(*) FROM `$table`
                    LEFT JOIN item_name_snapshot_rows ON item_name_snapshot_rows.snapshot_id = ?
                        AND item_name_snapshot_rows.source_table = ?
                        AND BINARY item_name_snapshot_rows.row_key = BINARY CAST(`$table`.`$key` AS CHAR)
                    WHERE item_name_snapshot_rows.snapshot_id IS NULL
                        OR NOT (BINARY `$table`.item_id <=> BINARY item_name_snapshot_rows.item_id)
                        OR NOT (BINARY `$table`.name <=> BINARY item_name_snapshot_rows.original_name)");
                $stmt->execute([$id, $table]);
                if ((int)$stmt->fetchColumn() !== 0) {
                    throw new RuntimeException("Snapshot für $table ist nicht vollständig oder unverändert; keine Namen wurden bereinigt.");
                }
            }
            $stmt = $this->db->prepare("UPDATE item_name_snapshots SET state = 'cleaning' WHERE id = ?");
            $stmt->execute([$id]);
            $count = 0;
            foreach (self::TABLES as $table) {
                $count += $this->db->exec("UPDATE `$table` SET name = TRIM(name)
                    WHERE name IS NOT NULL AND BINARY name <> BINARY TRIM(name)");
            }
            $stmt = $this->db->prepare("UPDATE item_name_snapshots SET state = 'completed', changed_count = ? WHERE id = ?");
            $stmt->execute([$count, $id]);
            return ['id' => $id, 'count' => $count];
        } finally {
            $this->db->exec('UNLOCK TABLES');
        }
    }

    public function restore(int $id): int
    {
        $keys = $this->keys();
        $this->lock();
        try {
            $stmt = $this->db->prepare('SELECT * FROM item_name_snapshots WHERE id = ?');
            $stmt->execute([$id]);
            $snapshot = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$snapshot || !in_array($snapshot['state'], ['cleaning', 'completed', 'restoring'], true)) {
                throw new RuntimeException('Dieser Snapshot ist nicht wiederherstellbar.');
            }
            if ($snapshot['item_key'] !== $keys['item'] || $snapshot['item_ap_key'] !== $keys['item_ap']) {
                throw new RuntimeException('Die Primärschlüssel haben sich seit dem Snapshot geändert.');
            }
            foreach (self::TABLES as $table) {
                $key = $keys[$table];
                $stmt = $this->db->prepare("SELECT COUNT(*) FROM item_name_snapshot_rows
                    LEFT JOIN `$table` ON BINARY CAST(`$table`.`$key` AS CHAR) = BINARY item_name_snapshot_rows.row_key
                    WHERE item_name_snapshot_rows.snapshot_id = ? AND item_name_snapshot_rows.source_table = ?
                    AND item_name_snapshot_rows.original_name IS NOT NULL
                    AND BINARY item_name_snapshot_rows.original_name <> BINARY TRIM(item_name_snapshot_rows.original_name)
                    AND (`$table`.`$key` IS NULL OR NOT (BINARY `$table`.item_id <=> BINARY item_name_snapshot_rows.item_id)
                        OR (NOT (BINARY `$table`.name <=> BINARY TRIM(item_name_snapshot_rows.original_name))
                           AND NOT (BINARY `$table`.name <=> BINARY item_name_snapshot_rows.original_name)))");
                $stmt->execute([$id, $table]);
                if ((int)$stmt->fetchColumn() > 0) {
                    throw new RuntimeException("Wiederherstellung abgebrochen: Artikel in $table wurden gelöscht oder zwischenzeitlich geändert.");
                }
            }
            $stmt = $this->db->prepare("UPDATE item_name_snapshots SET state = 'restoring' WHERE id = ?");
            $stmt->execute([$id]);
            $count = 0;
            foreach (self::TABLES as $table) {
                $key = $keys[$table];
                $stmt = $this->db->prepare("UPDATE `$table` JOIN item_name_snapshot_rows
                    ON BINARY CAST(`$table`.`$key` AS CHAR) = BINARY item_name_snapshot_rows.row_key
                    SET `$table`.name = item_name_snapshot_rows.original_name
                    WHERE item_name_snapshot_rows.snapshot_id = ? AND item_name_snapshot_rows.source_table = ?
                    AND item_name_snapshot_rows.original_name IS NOT NULL
                    AND BINARY item_name_snapshot_rows.original_name <> BINARY TRIM(item_name_snapshot_rows.original_name)
                    AND BINARY `$table`.name <=> BINARY TRIM(item_name_snapshot_rows.original_name)");
                $stmt->execute([$id, $table]);
                $count += $stmt->rowCount();
            }
            $stmt = $this->db->prepare("UPDATE item_name_snapshots SET state = 'restored' WHERE id = ?");
            $stmt->execute([$id]);
            return $count;
        } finally {
            $this->db->exec('UNLOCK TABLES');
        }
    }
}
