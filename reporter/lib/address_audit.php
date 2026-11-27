<?php
declare(strict_types=1);

function addrAuditEnsureSchema(PDO $db): void
{
    if ($db->query("SELECT 1 FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = 'address_directory_log'")->fetchColumn() !== false) return;
    if ($db->inTransaction()) throw new RuntimeException('Adressprotokoll vor Beginn der Transaktion migrieren.');
    $db->exec("CREATE TABLE IF NOT EXISTS address_directory_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        created_at DATETIME(6) NOT NULL,
        source VARCHAR(255) NOT NULL,
        operation VARCHAR(32) NOT NULL,
        actor_id BIGINT NULL,
        actor_name VARCHAR(255) NULL,
        member_uid BIGINT NULL,
        member_id VARCHAR(255) NULL,
        input_json LONGTEXT NOT NULL,
        result_json LONGTEXT NOT NULL,
        status VARCHAR(32) NOT NULL,
        KEY idx_address_log_member (member_uid, id),
        KEY idx_address_log_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Nested lookups belong to their enclosing validation, not separate user requests. */
function addrAuditRun(PDO $db, string $operation, array $input, callable $run): array
{
    static $depth = 0;
    if ($depth > 0) return $run();
    addrAuditEnsureSchema($db);
    $depth++;
    $error = null;
    try {
        $result = $run();
    } catch (Throwable $e) {
        $error = $e;
        $result = ['status' => 'error', 'errorType' => get_class($e)];
    } finally {
        $depth--;
    }
    $fields = ['address', 'address2', 'postCode', 'city', 'regionCode', 'houseNumber', 'name',
        'postal', 'country'];
    $safeInput = array_intersect_key($input, array_flip($fields));
    $uid = filter_var($input['_member_uid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    try {
        $stmt = $db->prepare('INSERT INTO address_directory_log
            (created_at,source,operation,actor_id,actor_name,member_uid,member_id,input_json,result_json,status)
            VALUES (UTC_TIMESTAMP(6),?,?,?,?,?,?,?,?,?)');
        $stmt->execute([
            basename((string)($_SERVER['SCRIPT_FILENAME'] ?? 'cli')),
            $operation, $_SESSION['admin_id'] ?? null, $_SESSION['admin_user'] ?? null,
            $uid ?: null, isset($input['_member_id']) ? mb_substr((string)$input['_member_id'], 0, 255) : null,
            addrJsonEncode($safeInput), addrJsonEncode($result), $result['status'] ?? 'ok',
        ]);
    } catch (Throwable $auditError) {
        error_log('Address audit write failed: ' . get_class($auditError));
        throw new RuntimeException('Adressprotokoll konnte nicht gespeichert werden.', 0, $auditError);
    }
    if ($error !== null) throw $error;
    return $result;
}
