<?php
declare(strict_types=1);

/** Explicit allowlist: external PostCode/StreetCode/AV and canonical/sync tables are never touched. */
function addrDirectoryCleanupPlan(PDO $db): array
{
    $scope = [];
    foreach (['address_postal_codes', 'address_streets', 'address_streets_audit', 'address_streets_mirror_state',
        'bc_records', 'bc_sync_state', 'bc_record_changes', 'backend_user'] as $table) {
        $exists = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $exists->execute([$table]);
        if (!(int)$exists->fetchColumn()) continue;
        if ($table === 'backend_user') {
            $columns = $db->query('SHOW COLUMNS FROM backend_user')->fetchAll(PDO::FETCH_COLUMN);
            $moduleColumns = array_values(array_intersect(['modules', 'admin_modules'], $columns));
            if (!$moduleColumns) continue;
            if (!in_array('id', $columns, true)) throw new RuntimeException('backend_user: id-Spalte fehlt.');
            $where = ' WHERE ' . implode(' OR ', array_map(
                static fn($column) => "`{$column}` LIKE '%address_streets%'", $moduleColumns));
            $scope[$table] = ['where' => $where, 'drop' => false, 'module_columns' => $moduleColumns,
                'rows' => (int)$db->query("SELECT COUNT(*) FROM backend_user{$where}")->fetchColumn()];
            continue;
        }
        $entityOnly = str_starts_with($table, 'bc_');
        if ($entityOnly && !in_array('entity', $db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN), true)) {
            throw new RuntimeException("{$table}: entity-Spalte fehlt; Cleanup abgebrochen.");
        }
        $where = $entityOnly ? " WHERE entity = 'streetdirectories'" : '';
        $scope[$table] = ['where' => $where, 'drop' => !$entityOnly,
            'rows' => (int)$db->query("SELECT COUNT(*) FROM `{$table}`{$where}")->fetchColumn()];
        if ($table === 'bc_records') {
            $indexes = array_column($db->query('SHOW INDEX FROM bc_records')->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
            $scope[$table]['drop_indexes'] = in_array('idx_bc_city', $indexes, true) ? ['idx_bc_city'] : [];
            $scope[$table]['drop_columns'] = [];
            foreach ($db->query('SHOW FULL COLUMNS FROM bc_records')->fetchAll(PDO::FETCH_ASSOC) as $column) {
                if ($column['Field'] !== 'c_city') continue;
                if (!str_contains(strtoupper($column['Extra']), 'GENERATED')) {
                    throw new RuntimeException('bc_records.c_city ist keine generierte Spalte; Cleanup abgebrochen.');
                }
                $scope[$table]['drop_columns'] = ['c_city'];
            }
        }
        if ($table === 'bc_sync_state') {
            $columns = $db->query('SHOW COLUMNS FROM bc_sync_state')->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('pending_filter', $columns, true)) {
                $unexpected = (int)$db->query("SELECT COUNT(*) FROM bc_sync_state
                    WHERE (entity IS NULL OR entity <> 'streetdirectories')
                    AND pending_filter IS NOT NULL AND TRIM(pending_filter) <> ''")->fetchColumn();
                if ($unexpected) throw new RuntimeException('bc_sync_state.pending_filter enthält fremde Werte; Cleanup abgebrochen.');
                $scope[$table]['drop_columns'] = ['pending_filter'];
            }
        }
    }
    return $scope;
}

function addrDirectoryCleanupExecute(PDO $db, string $backupDirectory, string $confirmation): array
{
    if ($confirmation !== 'DROP-LEGACY-ADDRESS-DIRECTORIES') throw new RuntimeException('Explizite Bestätigung fehlt.');
    foreach (['streetdir.php', 'address_streets_data.php', 'lib/address_streets_mirror.php',
        'address_streets_migrate_kis.php', 'address_streets_import_street_csv.php', 'address_validate.php'] as $legacyFile) {
        if (file_exists(dirname(__DIR__) . '/' . $legacyFile)) {
            throw new RuntimeException('Zuerst alte Quelldatei vom Server entfernen: ' . $legacyFile);
        }
    }
    if ($backupDirectory === '' || str_starts_with($backupDirectory, '/') ||
        !preg_match('#^[a-zA-Z0-9_./-]+$#D', $backupDirectory) ||
        in_array('..', explode('/', $backupDirectory), true)) {
        throw new RuntimeException('Backup-Verzeichnis muss ein neuer relativer Projektpfad ohne .. sein.');
    }
    $parent = realpath(dirname($backupDirectory));
    $cwd = realpath(getcwd());
    if (!$parent || !$cwd || ($parent !== $cwd && !str_starts_with($parent, $cwd . DIRECTORY_SEPARATOR)) ||
        file_exists($backupDirectory) || !mkdir($backupDirectory, 0700)) {
        throw new RuntimeException('Neues Backup-Verzeichnis innerhalb des Projektverzeichnisses erforderlich.');
    }
    $plan = addrDirectoryCleanupPlan($db);
    $manifest = ['database' => $db->query('SELECT DATABASE()')->fetchColumn(), 'created_at' => gmdate('c'), 'tables' => []];
    // All backups must finish and be flushed before the first mutation.
    foreach ($plan as $table => $item) {
        $schema = $db->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
        $path = $backupDirectory . '/' . $table . '.jsonl.backup';
        $file = fopen($path, 'xb');
        if (!$file) throw new RuntimeException('Backup-Datei konnte nicht angelegt werden.');
        chmod($path, 0600);
        $count = 0;
        try {
            $write = static function (array $row) use ($file): void {
                $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($file, $line) !== strlen($line)) throw new RuntimeException('Backup konnte nicht vollständig geschrieben werden.');
            };
            $write(['schema' => $schema, 'where' => $item['where']]);
            $bufferedAttribute = defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
                ? constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY') : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
            $buffered = $db->getAttribute($bufferedAttribute);
            $db->setAttribute($bufferedAttribute, false);
            try {
                $selection = isset($item['module_columns']) ? 'id,' . implode(',', $item['module_columns']) : '*';
                $stmt = $db->query("SELECT {$selection} FROM `{$table}`{$item['where']}");
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    // Base64 preserves binary data and invalid UTF-8 byte-for-byte.
                    $write(['row' => array_map(static fn($v) => $v === null ? null : base64_encode((string)$v), $row)]);
                    $count++;
                }
                $stmt->closeCursor();
            } finally {
                if (isset($stmt)) $stmt->closeCursor();
                $db->setAttribute($bufferedAttribute, $buffered);
            }
            if (!fflush($file) || (function_exists('fsync') && !fsync($file))) throw new RuntimeException('Backup konnte nicht gesichert werden.');
        } finally {
            fclose($file);
        }
        $manifest['tables'][$table] = ['rows' => $count, 'sha256' => hash_file('sha256', $path)];
    }
    $manifestPath = $backupDirectory . '/manifest.json.backup';
    $file = fopen($manifestPath, 'xb');
    if (!$file) throw new RuntimeException('Backup-Manifest konnte nicht angelegt werden.');
    chmod($manifestPath, 0600);
    try {
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (fwrite($file, $json) !== strlen($json) || !fflush($file) ||
            (function_exists('fsync') && !fsync($file))) throw new RuntimeException('Backup-Manifest konnte nicht gesichert werden.');
    } finally {
        fclose($file);
    }
    $db->beginTransaction();
    try {
        foreach ($plan as $table => $item) {
            if (isset($item['module_columns'])) {
                $rows = $db->query("SELECT * FROM backend_user{$item['where']} FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    foreach ($item['module_columns'] as $column) {
                        if (!str_contains((string)$row[$column], 'address_streets')) continue;
                        $modules = json_decode($row[$column], true, 512, JSON_THROW_ON_ERROR);
                        if (!is_array($modules) || !array_is_list($modules)) throw new RuntimeException('backend_user: Ungültige Modulliste.');
                        if (!in_array('address_streets', $modules, true)) continue;
                        $modules = array_values(array_unique(array_map(
                            static fn($module) => $module === 'address_streets' ? 'address_database' : $module, $modules)));
                        $stmt = $db->prepare("UPDATE backend_user SET `{$column}` = ? WHERE id = ?");
                        $stmt->execute([json_encode($modules, JSON_THROW_ON_ERROR), $row['id']]);
                    }
                }
            } elseif (!$item['drop']) {
                $db->exec("DELETE FROM `{$table}`{$item['where']}");
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    foreach ($plan as $table => $item) {
        foreach ($item['drop_indexes'] ?? [] as $index) $db->exec("ALTER TABLE `{$table}` DROP INDEX `{$index}`");
        foreach ($item['drop_columns'] ?? [] as $column) $db->exec("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
        if ($item['drop']) $db->exec("DROP TABLE `{$table}`");
    }
    return $manifest;
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    $options = getopt('', ['execute', 'confirm:', 'backup-dir:']);
    define('DHS_API_REQUEST', true);
    try {
        require_once dirname(__DIR__) . '/config.php';
        $db = getDb();
        $result = isset($options['execute'])
            ? addrDirectoryCleanupExecute($db, (string)($options['backup-dir'] ?? ''), (string)($options['confirm'] ?? ''))
            : ['dry_run' => true, 'database' => $db->query('SELECT DATABASE()')->fetchColumn(), 'scope' => addrDirectoryCleanupPlan($db)];
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
