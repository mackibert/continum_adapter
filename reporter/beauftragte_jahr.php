<?php
declare(strict_types=1);

function baSelectedYear(): ?int
{
    if (array_key_exists('year', $_GET)) {
        $value = (string)$_GET['year'];
        if ($value === '') unset($_SESSION['ba_year']);
        elseif (preg_match('/^[12][0-9]{3}$/D', $value)) $_SESSION['ba_year'] = (int)$value;
    }
    return isset($_SESSION['ba_year']) ? (int)$_SESSION['ba_year'] : null;
}

function baYearFields(string $table, array $columns): array
{
    if (!in_array($table, ['baorder', 'bamaterial', 'baaction', 'babaskets', 'baaddress', 'event',
        'aktionspartner_bestellung', 'aktionspartner_aktionsmaterial'], true)) return [];
    $available = [];
    foreach ($columns as $column) $available[strtolower($column)] = $column;
    foreach (['jahr', 'year'] as $field) if (isset($available[$field])) return [$available[$field]];
    $candidates = $table === 'event' ? ['date_intern'] : ['bestelldatum', 'datum', 'date', 'created_at', 'timestamp', 'versanddatum', 'ts', 'update'];
    foreach ($candidates as $field) {
        if (isset($available[$field])) {
            $fields = [$available[$field]];
            if ($field === 'versanddatum' && isset($available['versanddatum2'])) $fields[] = $available['versanddatum2'];
            return $fields;
        }
    }
    return [];
}

function baYearPredicate(string $table, array $columns, ?int $year, array &$params): string
{
    if ($year === null) return '';
    $parts = [];
    foreach (baYearFields($table, $columns) as $index => $field) {
        $parameter = ':ba_year_' . $index;
        $params[$parameter] = (string)$year;
        $parts[] = strtolower($field) === 'year' || strtolower($field) === 'jahr'
            ? '`' . $field . '` = ' . $parameter
            : 'SUBSTR(`' . $field . '`, 1, 4) = ' . $parameter;
    }
    return $parts ? ' AND (' . implode(' OR ', $parts) . ')' : '';
}

function baYearSelect(PDO $db): void
{
    $year = baSelectedYear();
    $years = [date('Y') => true];
    if ($year !== null) $years[$year] = true;
    foreach (['baorder', 'bamaterial', 'babaskets', 'baaction', 'aktionspartner_bestellung', 'aktionspartner_aktionsmaterial', 'event'] as $table) {
        try {
            $columns = $db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
            foreach (baYearFields($table, $columns) as $field) {
                $query = $db->query('SELECT DISTINCT SUBSTR(`' . $field . '`,1,4) AS selected_year FROM `' . $table . '`');
                foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $candidate) {
                    if (preg_match('/^[12][0-9]{3}$/D', (string)$candidate)) $years[(int)$candidate] = true;
                }
            }
        } catch (Throwable) {}
    }
    krsort($years);
    echo '<form method="get" class="d-flex gap-2 align-items-center flex-wrap mb-3 ba-doc-controls"><label for="ba-year" class="form-label mb-0">Jahr</label><select id="ba-year" name="year" class="form-select form-select-sm" style="width:130px" onchange="this.form.submit()"><option value="">Alle Jahre</option>';
    foreach ($years as $candidate => $unused) echo '<option value="' . $candidate . '"' . ($year === $candidate ? ' selected' : '') . '>' . $candidate . '</option>';
    echo '</select><button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-funnel me-1"></i>Filtern</button>';
    foreach ($_GET as $key => $value) {
        if (in_array($key, ['year', 'page', 'download', 'row'], true) || !is_scalar($value)) continue;
        echo '<input type="hidden" name="' . e($key) . '" value="' . e((string)$value) . '">';
    }
    echo '<span class="small text-muted">Stammdaten ohne Jahresbezug bleiben sichtbar.</span></form>';
}