<?php
declare(strict_types=1);

function rfNormalizeBaBatch(mixed $rows, array $targetColumns): array
{
    if (!is_array($rows) || !array_is_list($rows) || count($rows) < 1 || count($rows) > 10000) {
        throw new InvalidArgumentException('ba muss eine Liste mit 1 bis 10000 Datensaetzen sein.');
    }
    foreach ($targetColumns as $column) {
        if (!is_string($column) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column)) {
            throw new InvalidArgumentException('Ungueltiges BA-Zielschema.');
        }
    }
    $expectedColumns = $targetColumns;
    sort($expectedColumns, SORT_STRING);
    $normalized = [];
    $ids = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row) || array_is_list($row)
            || !isset($row['baid']) || !is_scalar($row['baid']) || trim((string)$row['baid']) === '') {
            throw new InvalidArgumentException('BA-Datensatz ' . ($index + 1) . ': baid fehlt.');
        }
        $idKey = 'baid:' . (string)$row['baid'];
        if (isset($ids[$idKey])) throw new InvalidArgumentException('Doppelte BAID.');
        $ids[$idKey] = true;
        foreach ($row as $column => $value) {
            if (!is_string($column) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column)
                || !in_array($column, $targetColumns, true)) {
                throw new InvalidArgumentException('Unbekannte BA-Spalte: ' . (string)$column);
            }
            if (!is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('BA-Werte muessen skalar sein.');
            }
            $row[$column] = $value === null ? null : (string)$value;
        }
        $actualColumns = array_keys($row);
        sort($actualColumns, SORT_STRING);
        if ($actualColumns !== $expectedColumns) {
            throw new InvalidArgumentException('BA-Quell- und Zielspalten stimmen nicht ueberein.');
        }
        ksort($row, SORT_STRING);
        $normalized[] = $row;
    }
    return $normalized;
}

function rfReplaceBaSnapshot(PDO $db, array $rows): void
{
    if ($rows === []) throw new InvalidArgumentException('Leerer BA-Snapshot.');
    $columns = array_keys($rows[0]);
    $quoted = implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', $columns));
    $insert = $db->prepare('INSERT INTO `ba` (' . $quoted . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM `ba`');
        foreach ($rows as $row) {
            if (array_keys($row) !== $columns) throw new InvalidArgumentException('Uneinheitliche BA-Spalten.');
            $insert->execute(array_values($row));
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
