<?php
declare(strict_types=1);

function rfNormalizeBaOrderRows(mixed $rows, array $targetColumns, string $table): array
{
    if (!is_array($rows) || !array_is_list($rows) || count($rows) > 10000) {
        throw new InvalidArgumentException($table . ' muss eine Liste mit maximal 10000 Datensaetzen sein.');
    }
    $allowed = array_fill_keys($targetColumns, true);
    $normalized = [];
    $ids = [];
    $columns = null;
    foreach ($rows as $index => $row) {
        if (!is_array($row) || !isset($row['ID']) || !is_scalar($row['ID'])
            || !preg_match('/^[1-9][0-9]*$/D', (string)$row['ID'])) {
            throw new InvalidArgumentException($table . ': positive ID erforderlich, Zeile ' . ($index + 1));
        }
        if (isset($ids[(string)$row['ID']])) throw new InvalidArgumentException($table . ': doppelte ID.');
        $ids[(string)$row['ID']] = true;
        if (array_key_exists('update', $row)) {
            if (array_key_exists('ts', $row)) throw new InvalidArgumentException($table . ': update und ts gleichzeitig geliefert.');
            $row['ts'] = $row['update'];
            unset($row['update']);
        }
        foreach ($row as $column => $value) {
            if (!is_string($column) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) || !isset($allowed[$column])) {
                throw new InvalidArgumentException($table . ': unbekannte Spalte ' . $column);
            }
            if (!is_scalar($value) && $value !== null) throw new InvalidArgumentException($table . ': Werte muessen skalar sein.');
            $row[$column] = $value === null ? null : (string)$value;
        }
        ksort($row);
        if ($columns !== null && $columns !== array_keys($row)) throw new InvalidArgumentException($table . ': uneinheitliche Spalten.');
        $columns = array_keys($row);
        $normalized[] = $row;
    }
    return $normalized;
}

function rfNormalizeBaOrders(mixed $orders, mixed $materials, array $orderColumns, array $materialColumns): array
{
    $snapshots = [
        'baorder' => rfNormalizeBaOrderRows($orders, $orderColumns, 'baorder'),
        'bamaterial' => rfNormalizeBaOrderRows($materials, $materialColumns, 'bamaterial'),
    ];
    if ($snapshots['baorder'] === [] && $snapshots['bamaterial'] === []) {
        throw new InvalidArgumentException('Beide BA-Snapshots sind leer; Import abgelehnt.');
    }
    return $snapshots;
}

function rfReplaceBaOrders(PDO $db, array $snapshots): void
{
    $db->beginTransaction();
    try {
        foreach (['baorder', 'bamaterial'] as $table) {
            $rows = $snapshots[$table];
            $insert = null;
            if ($rows !== []) {
                $columns = array_keys($rows[0]);
                $quoted = implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', $columns));
                $insert = $db->prepare('INSERT INTO `' . $table . '` (' . $quoted . ') VALUES ('
                    . implode(', ', array_fill(0, count($columns), '?')) . ')');
            }
            $db->exec('DELETE FROM `' . $table . '`');
            foreach ($rows as $row) $insert->execute(array_values($row));
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}