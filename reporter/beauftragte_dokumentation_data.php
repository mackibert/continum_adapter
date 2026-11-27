<?php
declare(strict_types=1);
require_once __DIR__ . '/beauftragte_jahr.php';

function baDocSecret(string $column): bool
{
    return (bool)preg_match('/password|passwort|salt|token|secret|optincode|^code$/i', $column);
}

function baDocRead(PDO $db, string $table, array $lookups, string $relation, ?array $schema = null, ?int $year = null): array
{
    $result = ['table' => $table, 'relation' => $relation, 'sql' => '', 'parameters' => [],
        'total' => 0, 'rows' => [], 'truncated' => false, 'status' => 'ok', 'note' => ''];
    try {
        $columns = $schema[$table] ?? ($schema === null ? $db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN) : []);
        if (!$columns) {
            $result['status'] = 'unavailable';
            $result['note'] = 'Tabelle fehlt oder hat keine lesbaren Spalten.';
            return $result;
        }
        $available = [];
        foreach ($columns as $column) $available[strtolower($column)] = $column;
        $conditions = [];
        $params = [];
        foreach ($lookups as $field => $values) {
            if (!isset($available[strtolower($field)])) continue;
            $values = array_values(array_unique(array_filter(array_map('strval', $values), static fn(string $value): bool => $value !== '')));
            if (!$values) continue;
            $holders = [];
            foreach ($values as $value) {
                $placeholder = ':value_' . count($params);
                $holders[] = $placeholder;
                $params[$placeholder] = $value;
            }
            $conditions[] = '`' . $available[strtolower($field)] . '` IN (' . implode(',', $holders) . ')';
        }
        if (!$conditions) {
            $result['status'] = 'not_linked';
            $result['note'] = 'Kein verwendbarer Verknuepfungsschluessel vorhanden; keine Volltabellensuche.';
            return $result;
        }
        $safeColumns = array_values(array_filter($columns, static fn(string $column): bool => !baDocSecret($column)));
        $quoted = implode(',', array_map(static fn(string $column): string => '`' . $column . '`', $safeColumns));
        $where = ' WHERE (' . implode(' OR ', $conditions) . ')';
        $where .= baYearPredicate($table, $columns, $year, $params);
        if ($year !== null) {
            $yearFields = baYearFields($table, $columns);
            $result['note'] = $yearFields ? 'Jahr ' . $year . ' anhand: ' . implode(', ', $yearFields)
                : 'Kein Jahresbezug vorhanden; Bereich bleibt ungefiltert.';
        }
        $count = $db->prepare('SELECT COUNT(*) FROM `' . $table . '`' . $where);
        $count->execute($params);
        $result['total'] = (int)$count->fetchColumn();
        $orderField = $available['id'] ?? $available['memberid'] ?? $columns[0];
        $result['sql'] = 'SELECT ' . $quoted . ' FROM `' . $table . '`' . $where . ' ORDER BY `' . $orderField . '` LIMIT 501';
        $result['parameters'] = $params;
        $query = $db->prepare($result['sql']);
        $query->execute($params);
        $result['rows'] = array_slice($query->fetchAll(PDO::FETCH_ASSOC), 0, 500);
        $result['truncated'] = $result['total'] > count($result['rows']);
    } catch (Throwable $error) {
        $result['status'] = 'unavailable';
        $result['note'] = 'Abfrage nicht verfuegbar. Tabellenbestand und Leserechte pruefen.';
        error_log('BA documentation ' . $table . ': ' . get_class($error));
    }
    return $result;
}

function baDocValues(array $section, string $field): array
{
    $values = [];
    foreach ($section['rows'] as $row) {
        foreach ($row as $column => $value) {
            if (strcasecmp($column, $field) === 0 && trim((string)$value) !== '') $values[] = trim((string)$value);
        }
    }
    return array_values(array_unique($values));
}

function baDocCollect(PDO $db, string $member, ?array $schema = null, ?int $year = null): array
{
    if (!preg_match('/^[0-9]{1,30}$/D', $member)) throw new InvalidArgumentException('Bitte eine Mitgliedsnummer mit 1 bis 30 Ziffern eingeben.');
    $sections = [];
    $read = static function (string $key, string $table, array $lookups, string $relation) use ($db, $schema, $year, &$sections): array {
        $sections[$key] = baDocRead($db, $table, $lookups, $relation, $schema, $year);
        return $sections[$key];
    };
    $ba = $read('ba', 'ba', ['memberid' => [$member]], 'Direkt: ba.memberid = gesuchte Mitgliedsnummer. Alle Treffer, kein LIMIT 1.');
    $baids = baDocValues($ba, 'baid');
    $emails = baDocValues($ba, 'email');
    $read('user', 'user', ['id' => [$member]], 'Direkter Nummernabgleich: user.id = Mitgliedsnummer. user.uid ist die Zeilenidentitaet; id kann mehrfach vorkommen.');
    $read('ap', 'ap', ['memberid' => [$member], 'kdnr' => [$member]], 'Direkter Nummernabgleich: ap.memberid oder ap.kdnr. Gleiche Nummer ist kein Nachweis gleicher Personen.');
    foreach (['baorder' => 'kdnr', 'bamaterial' => 'kdnr', 'baaction' => 'memberid', 'babaskets' => 'memberid', 'event' => 'memberid'] as $table => $field) {
        $read($table, $table, [$field => [$member]], 'Direkt: ' . $table . '.' . $field . ' = Mitgliedsnummer. Keine Mengenfilter; Jahresauswahl nach vorhandenem Datumsfeld.');
    }
    $read('baaddress', 'baaddress', ['memberid' => [$member], 'ba_memberid' => [$member]], 'Checkout-Kandidaten: Empfaenger memberid oder Beauftragter ba_memberid. Diese Rollen sind getrennt zu interpretieren; Verfuegbarkeit schemaabhaengig.');
    foreach (['aktionspartner_adressen', 'aktionspartner_bestellung', 'aktionspartner_aktionsmaterial'] as $table) {
        $read($table, $table, ['kdnr' => [$member], 'memberid' => [$member]], 'Lokale Quell-/Legacy-Tabelle: kdnr oder memberid = Mitgliedsnummer. Kein Live-Zugriff auf HostEurope.');
    }
    $read('email_orders', 'aktionspartner_bestellung', ['email' => $emails], 'Nur E-Mail-Kandidat: dieselbe Abfrage wie die bisherige BA-Detailansicht. E-Mail ist kein eindeutiger Personenschluessel.');
    $districts = $read('landkreise', 'landkreise', ['B_NR' => $baids], 'Regional: landkreise.B_NR = ba.baid. Liefert BLKR, keine Bestellungs-ID.');
    $read('lksk', 'lksk', ['b_nr' => [...$baids, $member], 'memberid' => [...$baids, $member]], 'Adapter-LKSK-Abgleich: b_nr oder memberid entspricht baid oder Mitgliedsnummer.');
    $regions = baDocValues($districts, 'BLKR');
    $regionalAp = $read('regional_ap', 'ap', ['blkr' => $regions], 'Regionale Zustaendigkeit: ap.blkr = landkreise.BLKR. Exakter Kreisabgleich, keine persoenliche Zugehoerigkeit. Alle Kennzeichen, auch vom Portal ausgeschlossene.');
    $regionalMembers = baDocValues($regionalAp, 'memberid');
    foreach (['baorder' => 'kdnr', 'bamaterial' => 'kdnr', 'baaction' => 'memberid'] as $table => $field) {
        $read('regional_' . $table, $table, [$field => $regionalMembers], 'Daten regionaler Aktionspartner: ' . $table . '.' . $field . ' = regionale ap.memberid. Nicht automatisch Daten des Beauftragten.');
    }
    $warnings = [];
    if ($ba['total'] === 0) $warnings[] = 'Kein BA-Stammsatz zur Mitgliedsnummer gefunden. Direkte Tabellen werden trotzdem geprueft.';
    if ($ba['total'] > 1) $warnings[] = 'Mehrere BA-Stammsaetze zur Mitgliedsnummer gefunden; keine automatische Auswahl.';
    foreach ($sections as $key => $section) {
        if ($section['truncated']) $warnings[] = $key . ': Anzeige und Export auf 500 Zeilen begrenzt; abgeleitete Verknuepfungen koennen unvollstaendig sein.';
        if ($section['status'] === 'unavailable') $warnings[] = $key . ': Datenquelle nicht verfuegbar.';
    }
    return ['member_number' => $member, 'year' => $year, 'generated_at' => gmdate(DATE_ATOM), 'baids' => $baids,
        'district_codes' => $regions, 'warnings' => $warnings, 'sections' => $sections];
}