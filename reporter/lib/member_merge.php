<?php
declare(strict_types=1);

final class MemberMerge {
    public const FIELDS = [
        'firstname' => 'Vorname', 'lastname' => 'Nachname', 'name' => 'Name',
        'salutation' => 'Anrede', 'title' => 'Titel', 'email' => 'E-Mail',
        'username' => 'Benutzername', 'userid' => 'User-ID',
        'street' => 'Straße', 'streetno' => 'Hausnummer', 'zipcode' => 'PLZ',
        'city' => 'Ort', 'country' => 'Land', 'streetneu' => 'Straße (neu)',
        'housenumberneu' => 'Hausnummer (neu)', 'zipcodeneu' => 'PLZ (neu)',
        'cityneu' => 'Ort (neu)', 'countryneu' => 'Land (neu)',
        'status' => 'Status', 'newsletter' => 'Newsletter', 'source' => 'Quelle',
    ];
    private array $schema;
    private bool $mysql;

    public function __construct(private PDO $db) {
        $this->mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->schema = [];
        if ($this->mysql) {
            foreach ($db->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as $row) {
                $this->schema[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
            }
        } else {
            foreach ($db->query("SELECT name FROM sqlite_master WHERE type='table'") as $row) {
                $this->schema[$row['name']] = array_column($db->query('PRAGMA table_info(' . $this->quote($row['name']) . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
            }
        }
    }

    private function quote(string $name): string {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function query(string $sql, array $args = []): PDOStatement {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    public function pair(int $masterUid, int $slaveUid, bool $lock = false): array {
        if ($masterUid < 1 || $slaveUid < 1 || $masterUid === $slaveUid) throw new RuntimeException('Zwei unterschiedliche, positive UIDs sind erforderlich.');
        $rows = $this->query('SELECT * FROM user WHERE uid IN (?, ?) ORDER BY uid' . ($lock && $this->mysql ? ' FOR UPDATE' : ''), [$masterUid, $slaveUid])->fetchAll(PDO::FETCH_ASSOC);
        $counts = [];
        foreach ($rows as $row) {
            $uid = (string)$row['uid'];
            $counts[$uid] = ($counts[$uid] ?? 0) + 1;
        }
        $missing = array_values(array_filter(
            [$masterUid, $slaveUid],
            static fn(int $uid): bool => !isset($counts[(string)$uid])
        ));
        if ($missing) {
            throw new RuntimeException('Datensatz mit UID ' . implode(', ', $missing)
                . ' wurde nicht gefunden. Die Suche ist möglicherweise veraltet; bitte Ergebnisse neu laden und Master/Slave erneut markieren.');
        }
        $duplicates = [];
        foreach ([$masterUid, $slaveUid] as $uid) {
            if (($counts[(string)$uid] ?? 0) > 1) $duplicates[] = $uid . ' (' . $counts[(string)$uid] . ' Datensätze)';
        }
        if ($duplicates) {
            throw new RuntimeException('UID nicht eindeutig: ' . implode(', ', $duplicates)
                . '. Der Merge kann die physischen Zeilen so nicht sicher unterscheiden. Bitte die doppelten UIDs zuerst korrigieren.');
        }
        $byUid = array_column($rows, null, 'uid');
        $master = $byUid[$masterUid] ?? null;
        $slave = $byUid[$slaveUid] ?? null;
        if (!$master || !$slave) throw new RuntimeException('Master/Slave nicht eindeutig gefunden.');
        $id = trim((string)$master['id']);
        if ($id === '' || $id === '0') throw new RuntimeException('Der Master benötigt eine nichtleere Mitglieds-ID ungleich 0.');
        if (!empty($master['protected_user']) || !empty($slave['protected_user'])) throw new RuntimeException('Geschützte Datensätze dürfen nicht zusammengeführt werden.');
        return ['master' => $master, 'slave' => $slave];
    }

    public static function fingerprint(array $pair): string {
        return hash('sha256', serialize($pair));
    }

    public function values(array $pair, array $choices): array {
        $values = [];
        foreach (self::FIELDS as $field => $label) {
            if (!array_key_exists($field, $pair['master'])) continue;
            $choice = $choices[$field] ?? 'master';
            if (!in_array($choice, ['master', 'slave'], true)) throw new RuntimeException('Ungültige Feldauswahl: ' . $label);
            $values[$field] = $pair[$choice][$field];
        }
        if (!filter_var($values['email'] ?? '', FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Die gewählte E-Mail-Adresse ist ungültig.');
        return $values;
    }

    private function relations(): array {
        $relations = [];
        foreach ([
            'z2' => 'email', 'mailer' => 'address', 'newsletter' => 'email',
            'user_history' => 'email', 'useraction' => 'email', 'passwordhistory' => 'email',
            'user_sync_diff' => 'email', 'user_sync_duplicates' => 'email',
            'reporter_transactions' => 'email', 'reporter_persons' => 'email', 'frbobject' => 'email',
            'aktionspartner_bestellung' => 'email', 'aktionspartner_adressen' => 'email',
            'aktionspartner_aktionsmaterial' => 'email', 'ticket' => 'member_email',
        ] as $table => $column) {
            if (in_array($column, $this->schema[$table] ?? [], true)) $relations[$table . '.' . $column] = [$table, $column, 'email'];
        }
        if (in_array('member_uid', $this->schema['ticket'] ?? [], true)) $relations['ticket.member_uid'] = ['ticket', 'member_uid', 'uid'];
        foreach ([
            'consultation'=>'userid', 'shoppingsession'=>'memberid',
            'user_access_log'=>'user_id', 'z2'=>'mnr', 'ba'=>'memberid', 'ap'=>'memberid',
            'baaction'=>'memberid', 'babaskets'=>'memberid',
        ] as $table=>$column) {
            if (in_array($column,$this->schema[$table]??[],true)) $relations[$table.'.'.$column]=[$table,$column,'member'];
        }
        if ($this->mysql) {
            foreach ($this->db->query("SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'user'") as $fk) {
                if ($fk['TABLE_SCHEMA'] !== $fk['REFERENCED_TABLE_SCHEMA'] || $fk['TABLE_NAME'] === 'user' || $fk['REFERENCED_COLUMN_NAME'] !== 'uid') {
                    throw new RuntimeException('Nicht unterstützte Fremdschlüssel-Verknüpfung: ' . $fk['TABLE_NAME'] . '.' . $fk['COLUMN_NAME']);
                }
                $relations[$fk['TABLE_NAME'] . '.' . $fk['COLUMN_NAME']] = [$fk['TABLE_NAME'], $fk['COLUMN_NAME'], 'uid'];
            }
        }
        return array_values($relations);
    }

    public function plan(array $pair, array $values): array {
        $target = (string)$values['email'];
        $emails = array_values(array_unique(array_filter([
            (string)($pair['master']['email'] ?? ''), (string)($pair['slave']['email'] ?? ''),
        ], static fn(string $email): bool => $email !== '')));
        foreach ($emails as $email) {
            if ($email === $target) continue;
            $other = $this->query('SELECT uid FROM user WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) AND uid NOT IN (?, ?)' . ($this->mysql && $this->db->inTransaction() ? ' FOR UPDATE' : ''), [
                $email, $pair['master']['uid'], $pair['slave']['uid'],
            ])->fetchColumn();
            if ($other !== false) throw new RuntimeException('Eine beteiligte E-Mail-Adresse gehört auch zu UID ' . $other . '. Zuordnung wäre mehrdeutig.');
        }
        $plan = [];
        $slaveId=trim((string)$pair['slave']['id']);
        $masterId=trim((string)$pair['master']['id']);
        $moveId=$slaveId!=='' && $slaveId!=='0' && $slaveId!==$masterId;
        if ($moveId) {
            $other=$this->query('SELECT uid FROM user WHERE id = ? AND uid NOT IN (?, ?)'
                .($this->mysql && $this->db->inTransaction()?' FOR UPDATE':''),[
                    $slaveId,$pair['master']['uid'],$pair['slave']['uid'],
                ])->fetchColumn();
            if ($other!==false) throw new RuntimeException('Die Slave-Mitglieds-ID gehört auch zu UID '.$other.'. Zuordnung wäre mehrdeutig.');
        }
        foreach ($this->relations() as [$table, $column, $kind]) {
            if ($kind==='member' && !$moveId) continue;
            $sources=match ($kind) { 'uid'=>[(string)$pair['slave']['uid']], 'member'=>[$slaveId], default=>$emails };
            foreach ($sources as $from) {
                $to = match ($kind) { 'uid'=>(string)$pair['master']['uid'], 'member'=>$masterId, default=>$target };
                if ($from === $to) continue;
                $where = ' FROM ' . $this->quote($table) . ' WHERE ' . $this->quote($column) . ' = ?';
                if ($this->mysql && $this->db->inTransaction()) {
                    $locked = $this->query('SELECT ' . $this->quote($column) . $where . ' FOR UPDATE', [$from]);
                    $count = 0;
                    while ($locked->fetchColumn() !== false) $count++;
                } else {
                    $count = (int)$this->query('SELECT COUNT(*)' . $where, [$from])->fetchColumn();
                }
                $plan[] = compact('table', 'column', 'from', 'to', 'count');
            }
        }
        if (!isset($this->schema['user_history'])) throw new RuntimeException('Die Tabelle user_history fehlt; Merge ohne Audit-Protokoll ist nicht erlaubt.');
        $tables = ['user', 'user_history'];
        foreach ($plan as $item) {
            if ($item['count'] > 0) $tables[] = $item['table'];
        }
        foreach (['adapter_credentials', 'adapter_sessions', 'adapter_tokens', 'adapter_uploads', 'adapter_submissions'] as $table) {
            if (isset($this->schema[$table])) $tables[] = $table;
        }
        if ($this->mysql) {
            foreach (array_unique($tables) as $table) {
                $engine = $this->query('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->fetchColumn();
                if (strtolower((string)$engine) !== 'innodb') throw new RuntimeException('Merge benötigt InnoDB für sicheren Rollback: ' . $table);
            }
        }
        return $plan;
    }

    public function execute(int $masterUid, int $slaveUid, array $choices, string $fingerprint, array $expectedPlan, string $actor): void {
        $this->db->beginTransaction();
        try {
            $pair = $this->pair($masterUid, $slaveUid, true);
            if (!hash_equals($fingerprint, self::fingerprint($pair))) throw new RuntimeException('Datensätze wurden seit der Vorschau geändert. Bitte neu vergleichen.');
            $values = $this->values($pair, $choices);
            $plan = $this->plan($pair, $values);
            if ($plan !== $expectedPlan) throw new RuntimeException('Verknüpfte Daten wurden seit der Vorschau geändert. Bitte Vorschau neu erstellen.');
            foreach ($plan as $item) {
                if ($item['count'] === 0) continue;
                $this->query('UPDATE ' . $this->quote($item['table']) . ' SET ' . $this->quote($item['column']) . ' = ? WHERE ' . $this->quote($item['column']) . ' = ?', [$item['to'], $item['from']]);
            }
            // Credentials/grants never migrate from the slave. Invalidate its tokens.
            foreach (['adapter_sessions' => 'revoked_at', 'adapter_tokens' => 'consumed_at'] as $table => $column) {
                if (!isset($this->schema[$table])) continue;
                $subjects = ['user:' . $slaveUid];
                if ($values['email'] !== $pair['master']['email']) $subjects[] = 'user:' . $masterUid;
                foreach ($subjects as $subject) $this->query("UPDATE $table SET $column = ? WHERE subject = ? AND $column IS NULL", [time(), $subject]);
            }
            if (isset($this->schema['adapter_credentials'])) {
                $this->query('DELETE FROM adapter_credentials WHERE subject = ?', ['user:' . $slaveUid]);
                if ($values['email'] !== $pair['master']['email']) {
                    $this->query('UPDATE adapter_credentials SET principal = ?, version = version + 1, updated_at = ? WHERE subject = ?', [$values['email'], time(), 'user:' . $masterUid]);
                }
            }
            foreach (['adapter_uploads', 'adapter_submissions'] as $table) {
                if (isset($this->schema[$table])) $this->query("UPDATE $table SET subject = ? WHERE subject = ?", ['user:' . $masterUid, 'user:' . $slaveUid]);
            }
            if (array_key_exists('history', $pair['master'])) {
                $values['history'] = implode("\n", array_filter([(string)$pair['master']['history'], (string)$pair['slave']['history']], static fn(string $value): bool => $value !== ''));
            }
            $assignments = array_map(fn(string $field): string => $this->quote($field) . ' = ?', array_keys($values));
            $deleted = $this->query('DELETE FROM user WHERE uid = ?', [$slaveUid])->rowCount();
            if ($deleted !== 1) throw new RuntimeException('Slave konnte nicht eindeutig gelöscht werden.');
            $this->query('UPDATE user SET ' . implode(', ', $assignments) . ' WHERE uid = ?', [...array_values($values), $masterUid]);
            $audit = [
                'master_uid' => $masterUid, 'slave_uid' => $slaveUid, 'id' => $pair['master']['id'],
                'by' => $actor, 'choices' => $choices, 'relations' => $plan,
                'before' => array_map(static fn(array $row): array => array_intersect_key($row, self::FIELDS + ['uid' => '', 'id' => '']), $pair),
            ];
            $this->query('INSERT INTO user_history (email, timestamp, action, activity) VALUES (?, CURRENT_TIMESTAMP, ?, ?)', [
                $values['email'], 'merge', json_encode($audit, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }
}
