<?php
declare(strict_types=1);

function addrApiLogRows(PDO $db, bool $zeroOnly): array
{
    $count = "CASE
        WHEN operation IN ('cities', 'streets', 'postal_codes') AND JSON_TYPE(result_json) = 'ARRAY'
            THEN JSON_LENGTH(result_json)
        WHEN operation = 'api' AND (
            JSON_TYPE(JSON_EXTRACT(result_json, '$.body.cities')) = 'ARRAY'
            OR JSON_TYPE(JSON_EXTRACT(result_json, '$.body.streets')) = 'ARRAY')
            THEN COALESCE(JSON_LENGTH(JSON_EXTRACT(result_json, '$.body.cities')), 0)
                + COALESCE(JSON_LENGTH(JSON_EXTRACT(result_json, '$.body.streets')), 0)
        ELSE NULL END";
    $stmt = $db->query("SELECT id, created_at, input_json, status, {$count} AS hit_count
        FROM address_directory_log
        WHERE operation IN ('api', 'cities', 'streets', 'postal_codes')"
        . ($zeroOnly ? " AND ({$count}) = 0" : '') . ' ORDER BY id DESC LIMIT 50');
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $input = json_decode($row['input_json'], true, 512, JSON_THROW_ON_ERROR);
        $row['postal'] = (string)($input['postal'] ?? $input['postCode'] ?? '');
        $row['hit_count'] = $row['hit_count'] === null ? null : (int)$row['hit_count'];
        unset($row['input_json']);
        $rows[] = $row;
    }
    return $rows;
}

function addrApiLogRecord(PDO $db, string $id): ?array
{
    $stmt = $db->prepare("SELECT * FROM address_directory_log WHERE id = ?
        AND operation IN ('api', 'cities', 'streets', 'postal_codes')");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    foreach (['input_json', 'result_json'] as $field) {
        $row[$field] = json_decode($row[$field], true, 512, JSON_THROW_ON_ERROR);
    }
    return $row;
}
