<?php
declare(strict_types=1);

final class MemberDuplicateReview
{
    private const NONEMPTY_EMAIL = "`email` IS NOT NULL AND TRIM(`email`) <> ''";
    private bool $mysql;
    private array $columns;
    private array $groupColumns;

    public function __construct(private PDO $db, private string $groupBy = 'email')
    {
        $this->groupColumns = self::groupingColumns($groupBy);
        $this->mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->columns = $this->mysql
            ? $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN)
            : array_column($db->query('PRAGMA table_xinfo(`user`)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (array_unique(array_merge(['id', 'email', 'uid', 'protected_user'], $this->groupColumns)) as $required) {
            if (!in_array($required, $this->columns, true)) {
                throw new RuntimeException('Erforderliche user-Spalte fehlt: ' . $required);
            }
        }
    }

    private function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function query(string $sql, array $values = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    public function columns(): array
    {
        return $this->columns;
    }

    public static function groupingColumns(string $groupBy): array
    {
        return match ($groupBy) {
            'email' => ['id', 'email'],
            'uid' => ['id', 'uid'],
            'name_email' => ['firstname', 'lastname', 'email'],
            default => throw new RuntimeException('Ungültiger Dublettenvergleich.'),
        };
    }

    public static function rowFingerprint(array $row): string
    {
        ksort($row);
        foreach ($row as &$value) {
            if ($value !== null) $value = (string)$value;
        }
        unset($value);
        return hash('sha256', serialize($row));
    }

    public static function groupFingerprint(array $rows): string
    {
        $hashes = array_map([self::class, 'rowFingerprint'], $rows);
        sort($hashes, SORT_STRING);
        return hash('sha256', serialize($hashes));
    }

    public static function differences(array $rows, string $groupBy = 'email'): array
    {
        $groupColumns = self::groupingColumns($groupBy);
        $different = [];
        if (!$rows) return $different;
        foreach ($rows[0] as $column => $first) {
            if (in_array($column, $groupColumns, true)) continue;
            $first = $first === null ? null : (string)$first;
            foreach ($rows as $row) {
                $value = $row[$column] === null ? null : (string)$row[$column];
                if ($value !== $first) {
                    $different[$column] = true;
                    break;
                }
            }
        }
        return $different;
    }

    private function groupRows(array $key, bool $lock = false): array
    {
        $equal = $this->mysql ? '<=>' : 'IS';
        $conditions = [];
        $values = [];
        foreach ($this->groupColumns as $column) {
            $conditions[] = $this->quote($column) . " $equal ?";
            $values[] = $key[$column];
        }
        if ($this->groupBy === 'name_email') $conditions[] = self::NONEMPTY_EMAIL;
        return $this->query(
            'SELECT * FROM `user` WHERE ' . implode(' AND ', $conditions) . ' ORDER BY '
                . ($this->groupBy === 'name_email' && in_array('timestamp', $this->columns, true) ? 'timestamp, ' : '') . 'uid'
                . ($lock && $this->mysql ? ' FOR UPDATE' : ''),
            $values
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    private function groupSql(): string
    {
        $comparisons = [];
        foreach ($this->columns as $column) {
            if (in_array($column, $this->groupColumns, true)) continue;
            $comparisons[] = "COUNT(DISTINCT JSON_OBJECT('wert', " . $this->quote($column) . ')) > 1';
        }
        $columns = implode(', ', array_map([$this, 'quote'], $this->groupColumns));
        $filter = $this->groupBy === 'name_email' ? ' WHERE ' . self::NONEMPTY_EMAIL : '';
        return "SELECT $columns, COUNT(*) AS row_count FROM `user`
            $filter GROUP BY $columns HAVING COUNT(*) > 1 AND (" . implode(' OR ', $comparisons) . ')';
    }

    /** Same grouping and JSON-based distinction as the diagnostic SQL, without prepared multi-statements. */
    public function page(int $page, int $perPage = 10): array
    {
        $groupSql = $this->groupSql();
        $columns = implode(', ', array_map([$this, 'quote'], $this->groupColumns));
        $count = (int)$this->db->query('SELECT COUNT(*) FROM (' . $groupSql . ') duplicate_groups')->fetchColumn();
        $pages = max(1, (int)ceil($count / $perPage));
        $page = max(1, min($page, $pages));
        $keys = $this->db->prepare($groupSql . " ORDER BY $columns LIMIT :limit OFFSET :offset");
        $keys->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $keys->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $keys->execute();
        $groups = [];
        foreach ($keys->fetchAll(PDO::FETCH_ASSOC) as $key) {
            $rows = $this->groupRows($key);
            if (count($rows) < 2) continue;
            $groups[] = array_intersect_key($key, array_flip($this->groupColumns)) + [
                'rows' => $rows,
                'differences' => self::differences($rows, $this->groupBy),
                'fingerprint' => self::groupFingerprint($rows),
            ];
        }
        return ['groups' => $groups, 'count' => $count, 'page' => $page, 'pages' => $pages];
    }

    public static function automaticWinner(array $rows): ?int
    {
        if (!$rows) return null;
        $times = [];
        foreach ($rows as $index => $row) {
            $timestamp = trim((string)($row['timestamp'] ?? ''));
            if ($timestamp === '') return null;
            try {
                $times[$index] = new DateTimeImmutable($timestamp);
            } catch (Throwable) {
                return null;
            }
        }
        $newest = null;
        foreach ($times as $timestamp) {
            if ($newest === null || $timestamp > $newest) $newest = $timestamp;
        }
        $candidates = array_keys(array_filter(
            $times,
            static fn(DateTimeImmutable $timestamp): bool => $timestamp == $newest
        ));
        if (count($candidates) === 1) return $candidates[0];
        foreach ([
            static fn(array $row): bool => preg_match('/^[0-9]{7}$/D', (string)$row['id']) === 1,
            static fn(array $row): bool => trim((string)$row['password']) !== '' && $row['password'] !== 'oxQWRtaW',
            static fn(array $row): bool => trim((string)$row['onetimetoken']) !== '' && $row['onetimetoken'] !== 'fzertzfeertcfert',
        ] as $criterion) {
            $preferred = array_values(array_filter($candidates, static fn(int $index): bool => $criterion($rows[$index])));
            if ($preferred) $candidates = $preferred;
            if (count($candidates) === 1) return $candidates[0];
        }
        return null;
    }

    private function requireAutomatic(): void
    {
        if ($this->groupBy !== 'name_email') throw new RuntimeException('Automatisch klären ist nur im dritten Tab verfügbar.');
        foreach (['password', 'onetimetoken', 'timestamp'] as $required) {
            if (!in_array($required, $this->columns, true)) {
                throw new RuntimeException('Erforderliche user-Spalte fehlt: ' . $required);
            }
        }
    }

    private static function automaticCorrections(array $winner, array $olderRows, ?string $previewToken = null): array
    {
        $changes = [];
        if (preg_match('/^[0-9]{7}$/D', (string)$winner['id']) !== 1) {
            $ids = [];
            foreach ($olderRows as $row) {
                if (preg_match('/^[0-9]{7}$/D', (string)$row['id']) === 1) $ids[] = (string)$row['id'];
            }
            $ids = array_values(array_unique($ids, SORT_STRING));
            if (count($ids) > 1) {
                return ['changes' => [], 'conflict' => 'Mehrere unterschiedliche siebenstellige IDs in älteren Datensätzen.'];
            }
            if ($ids) $changes['id'] = $ids[0];
        }

        if ($winner['password'] === 'oxQWRtaW') {
            $passwords = [];
            foreach ($olderRows as $row) {
                if (trim((string)$row['password']) !== '' && $row['password'] !== 'oxQWRtaW') {
                    $passwords[] = (string)$row['password'];
                }
            }
            $passwords = array_values(array_unique($passwords, SORT_STRING));
            if (count($passwords) > 1) {
                return ['changes' => [], 'conflict' => 'Mehrere unterschiedliche individuelle Kennwörter in älteren Datensätzen.'];
            }
            if ($passwords) $changes['password'] = $passwords[0];
        }

        if ($winner['onetimetoken'] === 'fzertzfeertcfert') {
            $changes['onetimetoken'] = $previewToken ?? bin2hex(random_bytes(16));
        }

        if ($changes && !empty($winner['protected_user'])) {
            return ['changes' => [], 'conflict' => 'Geschützter Gewinner: Korrekturen dürfen nicht übertragen werden.'];
        }
        return ['changes' => $changes, 'conflict' => null];
    }

    private static function olderRows(array $rows, int $winner): array
    {
        $winnerTime = new DateTimeImmutable((string)$rows[$winner]['timestamp']);
        return array_filter($rows, static function (array $row, int $index) use ($winner, $winnerTime): bool {
            if ($index === $winner) return false;
            try {
                return new DateTimeImmutable((string)($row['timestamp'] ?? '')) < $winnerTime;
            } catch (Throwable) {
                return false;
            }
        }, ARRAY_FILTER_USE_BOTH);
    }

    private static function validatedCorrections(array $corrections, array $winner): array
    {
        $allowed = ['id', 'password', 'onetimetoken'];
        foreach ($corrections as $column => $value) {
            if (!in_array($column, $allowed, true) || !is_string($value)) {
                throw new RuntimeException('Ungültige Korrektur in der serverseitigen Vorschau.');
            }
        }
        if (($winner['onetimetoken'] ?? null) === 'fzertzfeertcfert' && isset($corrections['onetimetoken'])
            && preg_match('/^[a-f0-9]{32}$/D', $corrections['onetimetoken']) !== 1) {
            throw new RuntimeException('Ungültiges UUID in der serverseitigen Vorschau.');
        }
        return $corrections;
    }

    public function automaticPreview(): array
    {
        $this->requireAutomatic();
        $keys = $this->db->query($this->groupSql() . ' ORDER BY firstname, lastname, email')->fetchAll(PDO::FETCH_ASSOC);
        $groups = [];
        $skipped = 0;
        $conflicts = [];
        foreach ($keys as $key) {
            $rows = $this->groupRows($key);
            $winner = count($rows) >= 2 ? self::automaticWinner($rows) : null;
            if ($winner === null) {
                $skipped++;
                continue;
            }
            $eligibleOlderRows = array_filter(
                self::olderRows($rows, $winner),
                static fn(array $row): bool => empty($row['protected_user'])
            );
            $correction = self::automaticCorrections($rows[$winner], array_values($eligibleOlderRows));
            if ($correction['conflict'] !== null) {
                $conflicts[] = array_intersect_key($key, array_flip($this->groupColumns)) + ['reason' => $correction['conflict']];
                continue;
            }
            $groups[] = array_intersect_key($key, array_flip($this->groupColumns)) + [
                'rows' => $rows, 'winner' => $winner, 'fingerprint' => self::groupFingerprint($rows),
                'corrections' => $correction['changes'],
                'corrected' => array_replace($rows[$winner], $correction['changes']),
                'password_transfer' => isset($correction['changes']['password']),
            ];
        }
        return ['groups' => $groups, 'skipped' => $skipped, 'conflicts' => $conflicts, 'count' => count($keys)];
    }

    private function beginDeletion(): void
    {
        if ($this->db->inTransaction()) throw new RuntimeException('Es läuft bereits eine Transaktion.');
        if ($this->mysql) {
            $engines = $this->db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('user', 'user_history')")->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach (['user', 'user_history'] as $table) {
                if (strcasecmp((string)($engines[$table] ?? ''), 'InnoDB') !== 0) {
                    throw new RuntimeException('Löschen mit Audit benötigt InnoDB für ' . $table . '.');
                }
            }
            // Do not allow this user-only operation to cascade to other tables.
            if ($this->db->query("SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
                WHERE UNIQUE_CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'user'
                AND DELETE_RULE IN ('CASCADE', 'SET NULL') LIMIT 1")->fetchColumn() !== false) {
                throw new RuntimeException('Automatische Fremdschlüssel-Löschaktionen auf user müssen vor einer Einzellöschung geprüft werden.');
            }
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        }
        $this->db->beginTransaction();
    }

    /** Deletes one confirmed row only; related accounts and application references are not merged. */
    public function delete(array $selection, string $actor): void
    {
        $this->beginDeletion();
        try {
            $rows = $this->groupRows($selection, true);
            if (count($rows) < 2 || !hash_equals($selection['group'], self::groupFingerprint($rows))) {
                throw new RuntimeException('Die Dublettengruppe wurde geändert. Bitte neu laden und erneut prüfen.');
            }
            $target = null;
            foreach ($rows as $row) {
                if (hash_equals($selection['row'], self::rowFingerprint($row))) {
                    $target = $row;
                    break;
                }
            }
            if ($target === null) throw new RuntimeException('Der gewählte Datensatz ist nicht mehr vorhanden.');
            $this->deleteTarget($target, $actor, count($rows) - 1);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function deleteAutomatic(array $selections, string $actor): array
    {
        $this->requireAutomatic();
        if (!$selections) throw new RuntimeException('Bitte mindestens einen Datensatz zum Löschen markieren.');
        $byGroup = [];
        foreach ($selections as $selection) $byGroup[$selection['group']][] = $selection;
        ksort($byGroup);
        $this->beginDeletion();
        try {
            $plan = [];
            $transfers = [];
            $skipped = [];
            foreach ($byGroup as $fingerprint => $selected) {
                $rows = $this->groupRows($selected[0], true);
                if (count($rows) < 2 || !hash_equals($fingerprint, self::groupFingerprint($rows))) {
                    throw new RuntimeException('Die Dublettengruppe wurde geändert. Bitte neu laden und erneut prüfen.');
                }
                $winner = self::automaticWinner($rows);
                if ($winner === null) throw new RuntimeException('Kein eindeutiger Datensatz zum Behalten.');
                $winnerHash = self::rowFingerprint($rows[$winner]);
                $keeper = $rows[$winner];
                $remaining = count($rows);
                $previewCorrections = self::validatedCorrections($selected[0]['corrections'] ?? [], $keeper);
                foreach ($selected as $selection) {
                    if (($selection['corrections'] ?? null) !== $previewCorrections) {
                        throw new RuntimeException('Die Korrekturvorschau wurde verändert.');
                    }
                }
                unset($rows[$winner]);
                $groupPlan = [];
                foreach ($selected as $selection) {
                    if (!hash_equals($selection['winner'], $winnerHash)) {
                        throw new RuntimeException('Der Datensatz zum Behalten wurde geändert.');
                    }
                    $matched = null;
                    foreach ($rows as $index => $row) {
                        if (hash_equals($selection['row'], self::rowFingerprint($row))) {
                            $matched = $index;
                            break;
                        }
                    }
                    if ($matched === null) throw new RuntimeException('Ungültiger oder mehrfach gewählter Löschkandidat.');
                    if (!empty($rows[$matched]['protected_user'])) throw new RuntimeException('Geschützter Datensatz kann nicht gelöscht werden.');
                    $groupPlan[] = ['row' => $rows[$matched], 'remaining' => --$remaining];
                    unset($rows[$matched]);
                }
                $token = $previewCorrections['onetimetoken'] ?? null;
                $selectedLosers = array_column($groupPlan, 'row');
                $keeperTime = new DateTimeImmutable((string)$keeper['timestamp']);
                $olderSelected = array_values(array_filter($selectedLosers, static function (array $row) use ($keeperTime): bool {
                    try {
                        return new DateTimeImmutable((string)($row['timestamp'] ?? '')) < $keeperTime;
                    } catch (Throwable) {
                        return false;
                    }
                }));
                $selectedCorrection = self::automaticCorrections($keeper, $olderSelected, $token);
                if ($selectedCorrection['conflict'] !== null) {
                    $skipped[] = array_intersect_key($selected[0], array_flip($this->groupColumns)) + ['reason' => $selectedCorrection['conflict']];
                    continue;
                }
                if ($selectedCorrection['changes']) {
                    $transfers[] = ['winner' => $keeper, 'changes' => $selectedCorrection['changes']];
                }
                array_push($plan, ...$groupPlan);
            }
            foreach ($transfers as $transfer) {
                $this->applyCorrections($transfer['winner'], $transfer['changes'], $actor);
            }
            foreach ($plan as $entry) $this->deleteTarget($entry['row'], $actor, $entry['remaining']);
            $this->db->commit();
            return [
                'deleted' => count($plan),
                'corrected' => count($transfers),
                'passwords_transferred' => count(array_filter($transfers, static fn(array $transfer): bool => isset($transfer['changes']['password']))),
                'skipped' => $skipped,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function deleteTarget(array $target, string $actor, int $remaining): void
    {
        if (!empty($target['protected_user'])) throw new RuntimeException('Geschützter Datensatz kann nicht gelöscht werden.');
        [$where, $values] = $this->rowPredicate($target);
        // Neither id nor uid necessarily identifies one physical row.
        $sql = $this->mysql
            ? "DELETE FROM `user` WHERE $where LIMIT 1"
            : "DELETE FROM `user` WHERE rowid = (SELECT rowid FROM `user` WHERE $where LIMIT 1)";
        if ($this->query($sql, $values)->rowCount() !== 1) {
            throw new RuntimeException('Es wurde nicht genau ein Datensatz gelöscht.');
        }
        $this->query('INSERT INTO user_history (email, timestamp, action, activity) VALUES (?, ?, ?, ?)', [
            $target['email'], date('Y-m-d H:i:s'), 'duplicate_delete',
            json_encode([
                'by' => $actor, 'uid' => $target['uid'], 'id' => $target['id'],
                'fingerprint' => self::rowFingerprint($target), 'remaining' => $remaining,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function applyCorrections(array $winner, array $changes, string $actor): void
    {
        if (!empty($winner['protected_user'])) throw new RuntimeException('Geschützter Datensatz darf nicht verändert werden.');
        $changes = self::validatedCorrections($changes, $winner);
        if (!$changes) return;
        [$where, $values] = $this->rowPredicate($winner);
        $set = implode(', ', array_map(fn(string $column): string => $this->quote($column) . ' = ?', array_keys($changes)));
        $sql = $this->mysql
            ? "UPDATE `user` SET $set WHERE $where LIMIT 1"
            : "UPDATE `user` SET $set WHERE rowid = (SELECT rowid FROM `user` WHERE $where LIMIT 1)";
        if ($this->query($sql, [...array_values($changes), ...$values])->rowCount() !== 1) {
            throw new RuntimeException('Die Korrektur wurde nicht für genau einen Gewinner übernommen.');
        }
        $this->query('INSERT INTO user_history (email, timestamp, action, activity) VALUES (?, ?, ?, ?)', [
            $winner['email'], date('Y-m-d H:i:s'), 'duplicate_correction',
            json_encode([
                'by' => $actor, 'uid' => $winner['uid'], 'id' => $winner['id'],
                'fields' => array_keys($changes),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function rowPredicate(array $target): array
    {
        $conditions = [];
        $values = [];
        foreach ($target as $column => $value) {
            $quoted = $this->quote($column);
            $conditions[] = $this->mysql
                ? "CAST($quoted AS BINARY) <=> CAST(? AS BINARY)"
                : "$quoted IS ? COLLATE BINARY";
            $values[] = $value;
        }
        return [implode(' AND ', $conditions), $values];
    }
}
