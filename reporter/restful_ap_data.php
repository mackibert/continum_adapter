<?php
declare(strict_types=1);

function rfApMirrors(): array
{
    return [
        'city' => 'ort', 'company1' => 'firma1', 'company2' => 'firma2',
        'zipcode' => 'plz', 'street' => 'strasse', 'firstname' => 'vorname',
        'lastname' => 'nachname', 'salutation' => 'anrede', 'title' => 'titel',
        'nameaddition' => 'name_zusatz', 'salutation2' => 'briefanrede',
        'email_present' => 'email_vorhanden', 'memberid' => 'kdnr',
        'password' => 'passwort', 'phone' => 'telefon',
    ];
}

function rfNormalizeApBatch(mixed $rows, array $targetColumns): array
{
    if (!is_array($rows) || !array_is_list($rows) || count($rows) < 1 || count($rows) > 10000) {
        throw new InvalidArgumentException('aktionspartner muss eine Liste mit 1 bis 10000 Datensaetzen sein.');
    }
    $allowed = array_fill_keys($targetColumns, true);
    $normalized = [];
    $ids = [];
    $columns = null;
    foreach ($rows as $index => $row) {
        if (!is_array($row) || !isset($row['ID']) || !is_scalar($row['ID']) || !preg_match('/^[1-9][0-9]*$/D', (string)$row['ID'])) {
            throw new InvalidArgumentException('Aktionspartner ' . ($index + 1) . ': positive ID erforderlich.');
        }
        if (isset($ids[(string)$row['ID']])) throw new InvalidArgumentException('Doppelte Aktionspartner-ID.');
        $ids[(string)$row['ID']] = true;
        foreach ($row as $column => $value) {
            if (!is_string($column) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) || !isset($allowed[$column])) {
                throw new InvalidArgumentException('Unbekannte Aktionspartner-Spalte: ' . $column);
            }
            if (!is_scalar($value) && $value !== null) throw new InvalidArgumentException('Aktionspartner-Werte muessen skalar sein.');
            $row[$column] = $value === null ? null : (string)$value;
        }
        foreach (rfApMirrors() as $target => $source) {
            if (!array_key_exists($source, $row) || !isset($allowed[$target])) {
                throw new InvalidArgumentException('AP-Schema unvollstaendig: ' . $source . ' / ' . $target);
            }
            $row[$target] = $row[$source];
        }
        ksort($row);
        if ($columns !== null && array_keys($row) !== $columns) throw new InvalidArgumentException('Uneinheitliche Aktionspartner-Spalten.');
        $columns = array_keys($row);
        $normalized[] = $row;
    }
    return $normalized;
}

function rfReplaceApSnapshot(PDO $db, array $rows): void
{
    $columns = array_keys($rows[0]);
    $quoted = implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', $columns));
    $insert = $db->prepare('INSERT INTO `ap` (' . $quoted . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM `ap`');
        foreach ($rows as $row) $insert->execute(array_values($row));
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}