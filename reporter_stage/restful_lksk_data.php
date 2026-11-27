<?php
declare(strict_types=1);
require_once __DIR__ . '/restful_services_data.php';

function rfNormalizeLkskBatch(mixed $rows, array $targetColumns): array
{
    if (!is_array($rows) || !array_is_list($rows) || count($rows) < 1 || count($rows) > 10000) {
        throw new InvalidArgumentException('lksk muss eine Liste mit 1 bis 10000 Datensaetzen sein.');
    }
    $mapping = [];
    foreach (rfLandkreiseFields() as $field) {
        foreach ($targetColumns as $column) {
            if (strcasecmp($field, $column) === 0) $mapping[$field] = $column;
        }
        if (!isset($mapping[$field])) throw new InvalidArgumentException('LKSK-Zielspalte fehlt: ' . $field);
    }
    $normalized = [];
    $seen = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row)) throw new InvalidArgumentException('LKSK-Zeile muss ein Objekt sein.');
        if (array_diff(array_keys($row), rfLandkreiseFields())) throw new InvalidArgumentException('Unbekannte LKSK-Quellspalte.');
        $item = [];
        foreach ($mapping as $source => $target) {
            if (!array_key_exists($source, $row) || (!is_scalar($row[$source]) && $row[$source] !== null)) {
                throw new InvalidArgumentException('LKSK-Zeile ' . ($index + 1) . ': ungueltiges Feld ' . $source);
            }
            $item[$target] = $row[$source] === null ? null : (string)$row[$source];
        }
        $code = trim((string)$item[$mapping['BLKR']]);
        if ($code === '' || isset($seen[$code])) throw new InvalidArgumentException('Leerer oder doppelter LKSK-Kreiscode.');
        $seen[$code] = true;
        $normalized[] = $item;
    }
    return $normalized;
}

function rfReplaceLkskSnapshot(PDO $db, array $rows): void
{
    $columns = array_keys($rows[0]);
    $quoted = implode(',', array_map(static fn(string $column): string => '`' . $column . '`', $columns));
    $insert = $db->prepare('INSERT INTO `lksk` (' . $quoted . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM `lksk`');
        foreach ($rows as $row) $insert->execute(array_values($row));
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}