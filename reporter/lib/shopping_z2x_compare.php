<?php
declare(strict_types=1);
require_once __DIR__ . '/shopping_z2x.php';

final class ShoppingZ2XCompare
{
    public const LABELS = [
        'missing' => 'Potentiell fehlende Bestellung',
        'positions' => 'Positionen / Mengen / Beträge abweichend',
        'data' => 'Bestelldaten abweichend',
        'review' => 'Zuordnung manuell prüfen',
        'open' => 'Offener Warenkorb ohne Bestellnummer',
        'empty' => 'Keine Quellpositionen',
        'ok' => 'Verglichene Felder stimmen überein',
    ];

    public static function number(string $identifier): ?string
    {
        if (!preg_match('/^[A-Z]+2020-([0-9]+)$/D', trim($identifier), $match)) return null;
        $number = ltrim($match[1], '0');
        return $number !== '' ? $number : null;
    }

    private static function text(mixed $value): string
    {
        return preg_replace('/\s+/u', ' ', trim((string)$value));
    }

    public static function assess(array $session, array $expected, array $actual, bool $shared = false): array
    {
        $issues = [];
        $number = ltrim((string)($session['ordernumber'] ?? ''), '0');
        $result = ['state' => 'review', 'issues' => [], 'expected_count' => count($expected), 'actual_count' => count($actual)];
        if (!preg_match('/^[1-9][0-9]*$/D', $number)) {
            $result['state'] = $expected ? 'open' : 'empty';
            $issues[] = 'Ohne gültige Bestellnummer kein Nachweis einer verlorenen Bestellung.';
        } elseif ($shared) {
            $issues[] = 'Bestellnummer oder Session-ID gehört zu mehreren Snapshot-Kopfzeilen.';
        } elseif (!$expected) {
            $result['state'] = 'empty';
            $issues[] = 'Keine Quellpositionen: Vollständigkeit nicht bewertbar.';
        } elseif (count(array_unique(array_column($expected, 'identifikation'))) !== 1
            || empty($expected[0]['identifikation'])) {
            $issues[] = 'Erwartete Identifikation ist nicht eindeutig ableitbar.';
        } elseif (count(array_unique(array_column($actual, 'identifikation'))) > 1) {
            $issues[] = 'Mehrere tatsächliche Identifikationen mit gleichem Nummernteil; keine sichere Zuordnung.';
        } elseif (!$actual) {
            $result['state'] = 'missing';
            $issues[] = 'Keine z2-Position mit dieser Bestellnummer gefunden (alle Präfixe und führende Nullen berücksichtigt).';
        } else {
            $groups = [];
            $unclear = false;
            foreach ($expected as $row) {
                $code = trim((string)$row['mediumcodierung']);
                if ($code === '' || $row['medium'] === null || $row['anzahlprivate'] === null || $row['betrag'] === null) {
                    $unclear = true;
                }
                $groups[$code]['expected'][] = $row;
            }
            foreach ($actual as $row) {
                $matches = [];
                foreach ($groups as $code => $group) {
                    $names = array_column($group['expected'], 'medium');
                    if ((string)$row['mediumcodierung'] === (string)$code || (string)$row['medium'] === (string)$code) {
                        $matches['code'][] = $code;
                    }
                    if (in_array($row['medium'], $names, true) || in_array($row['mediumcodierung'], $names, true)) {
                        $matches['name'][] = $code;
                    }
                }
                $match = array_unique($matches['code'] ?? $matches['name'] ?? []);
                if (count($match) === 1) $groups[array_values($match)[0]]['actual'][] = $row;
                else $issues[] = 'z2-Position ' . $row['id'] . ' ohne eindeutige Quellartikelzuordnung.';
            }
            foreach ($groups as $code => $group) {
                $signature = static function (array $rows): array {
                    $values = array_map(static fn(array $row): string => $row['anzahlprivate'] === null || !is_numeric($row['betrag'])
                        ? 'invalid'
                        : (string)$row['anzahlprivate'] . ':' . number_format((float)$row['betrag'], 2, '.', ''), $rows);
                    sort($values);
                    return $values;
                };
                if ($signature($group['expected']) !== $signature($group['actual'] ?? [])) {
                    $issues[] = 'Artikel ' . $code . ': Zeilenzahl, Einzelmengen oder Positionsbeträge weichen ab.';
                }
            }
            $positionMismatch = (bool)$issues;
            $fields = ['anrede','titel','vorname','nachname','adresszusatz','firmaprivat','strasse','plz','ort','land',
                'street_alt','plz_alt','ort_alt','land_alt','email','zahlungsmethode','konto','kontoinhaber','blz'];
            foreach ($fields as $field) {
                $wanted = array_unique(array_map(static fn(array $row): string => self::text($row[$field] ?? ''), $expected));
                $found = array_unique(array_map(static fn(array $row): string => self::text($row[$field] ?? ''), $actual));
                sort($wanted); sort($found);
                if ($wanted !== $found) $issues[] = 'Bestellfeld abweichend: ' . $field;
            }
            $expectedIdent = preg_replace('/-0+([0-9])/', '-$1', $expected[0]['identifikation']);
            $actualIdent = preg_replace('/-0+([0-9])/', '-$1', $actual[0]['identifikation']);
            if ($expectedIdent !== $actualIdent) $issues[] = 'Identifikationspräfix weicht ab.';
            if ($unclear) $issues[] = 'Mindestens eine Quellposition ist nicht verlässlich rekonstruierbar.';
            $result['state'] = $unclear ? 'review' : ($positionMismatch ? 'positions' : ($issues ? 'data' : 'ok'));
        }
        return [...$result, 'issues' => $issues];
    }

    public static function build(PDO $db, callable $progress): array
    {
        $lock = 'z2x:' . substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 60);
        $query = $db->prepare('SELECT GET_LOCK(?,0)');
        $query->execute([$lock]);
        if ((int)$query->fetchColumn() !== 1) throw new RuntimeException('z2X-Aufbau oder Abgleich läuft bereits.');
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS z2X_compare (
                source_session_id BIGINT PRIMARY KEY, state VARCHAR(20) NOT NULL,
                session_identifier VARCHAR(255) NOT NULL, ordernumber VARCHAR(255) NULL,
                email TEXT NOT NULL, result_json LONGTEXT NOT NULL,
                actual_json LONGTEXT NOT NULL, source_meta LONGTEXT NOT NULL,
                compared_at DATETIME NOT NULL, INDEX(state)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->exec('CREATE TABLE IF NOT EXISTS z2X_compare_build LIKE z2X_compare');
            $db->exec('DELETE FROM z2X_compare_build');
            $engine = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='z2'")->fetchColumn();
            if (strcasecmp((string)$engine, 'InnoDB') !== 0) {
                throw new RuntimeException('Konsistenter Abgleich benötigt InnoDB für z2; keine Tabelle wurde verändert.');
            }
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $meta = $db->query('SELECT * FROM z2X_meta WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            if (!$meta) throw new RuntimeException('Kein veröffentlichter z2X-Snapshot vorhanden.');
            $sessions = $db->query('SELECT * FROM z2X_sessions ORDER BY source_session_id')->fetchAll(PDO::FETCH_ASSOC);
            $numbers = [];
            $sids = [];
            foreach ($sessions as $session) {
                $number = ltrim((string)$session['ordernumber'], '0');
                if (preg_match('/^[1-9][0-9]*$/D', $number)) $numbers[$number][] = $session['source_session_id'];
                if ($session['session_identifier'] !== '') $sids[$session['session_identifier']][] = $session['source_session_id'];
            }
            $actual = [];
            // One scan, not a non-indexable suffix query for every session.
            $rows = $db->query('SELECT id,identifikation,medium,mediumcodierung,anzahlprivate,betrag,
                anrede,titel,vorname,nachname,adresszusatz,firmaprivat,strasse,plz,ort,land,
                street_alt,plz_alt,ort_alt,land_alt,email,zahlungsmethode,konto,kontoinhaber,blz FROM z2');
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                $number = self::number((string)$row['identifikation']);
                if ($number !== null && isset($numbers[$number])) $actual[$number][] = $row;
            }
            $rows->closeCursor();
            $expected = $db->prepare('SELECT * FROM z2X WHERE source_session_id=? ORDER BY source_item_id');
            $save = $db->prepare('INSERT INTO z2X_compare_build VALUES(?,?,?,?,?,?,?,?,NOW())');
            $counts = array_fill_keys(array_keys(self::LABELS), 0);
            $processed = 0;
            foreach ($sessions as $session) {
                $expected->execute([$session['source_session_id']]);
                $positions = $expected->fetchAll(PDO::FETCH_ASSOC);
                $number = ltrim((string)$session['ordernumber'], '0');
                $orders = $actual[$number] ?? [];
                $shared = count($numbers[$number] ?? []) > 1 || count($sids[$session['session_identifier']] ?? []) > 1;
                $result = self::assess($session, $positions, $orders, $shared);
                $result['source_timestamp'] = $session['timestamp'];
                $result['expected_positions'] = $positions;
                $result['source_warnings'] = json_decode($session['warnings'], true, 512, JSON_THROW_ON_ERROR);
                $json = static fn(array $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $head = json_decode($session['source_json'], true, 512, JSON_THROW_ON_ERROR);
                $save->execute([$session['source_session_id'], $result['state'], $session['session_identifier'],
                    $session['ordernumber'], (string)($head['email'] ?? ''), $json($result), $json($orders), $json($meta)]);
                $counts[$result['state']]++;
                if (++$processed % 100 === 0) $progress($processed, $counts);
            }
            $db->commit();
            $db->exec('DROP TABLE IF EXISTS z2X_compare_previous');
            $db->exec('RENAME TABLE z2X_compare TO z2X_compare_previous,z2X_compare_build TO z2X_compare');
            $progress($processed, $counts);
            return $counts;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        } finally {
            $query = $db->prepare('SELECT RELEASE_LOCK(?)');
            $query->execute([$lock]);
        }
    }
}
