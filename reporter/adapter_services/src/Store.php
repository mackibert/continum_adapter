<?php
declare(strict_types=1);
namespace Dhs\Rest;

final class Store {
    private array $columns = [];
    private bool $enginesChecked = false;
    public function __construct(public \PDO $db) { $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION); $db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC); }
    public function sqlite(): bool { return $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)==='sqlite'; }
    public function all(string $sql, array $args = []): array { $s=$this->db->prepare($sql); $s->execute($args); return $s->fetchAll(); }
    public function one(string $sql, array $args = []): ?array { return $this->all($sql,$args)[0]??null; }
    public function run(string $sql, array $args = []): int { $s=$this->db->prepare($sql); $s->execute($args); return $s->rowCount(); }
    public function transaction(callable $fn): mixed {
        if (!$this->sqlite() && !$this->enginesChecked) {
            // A rollback cannot protect order/medical records stored in MyISAM tables.
            $tables=['user','shoppingsession','shopping_item','z2','ordernumber','consultation','consultation_file','consultation_diagnose','consultation_medication','adapter_credentials','adapter_sessions','adapter_tokens','adapter_outbox','adapter_workflow_locks','adapter_order_receipts','adapter_uploads','adapter_submissions'];
            $meta=$this->all('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')',$tables);
            foreach ($meta as $table) if (strtolower((string)$table['ENGINE'])!=='innodb') throw new ApiError(503,['error'=>'REST-Schreibzugriff erfordert transaktionale InnoDB-Tabellen.']);
            $this->enginesChecked=true;
        }
        $this->db->beginTransaction();
        try { $result=$fn(); $this->db->commit(); return $result; }
        catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }
    public function columns(string $table): array {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D',$table)) throw new \LogicException('Invalid internal table');
        return $this->columns[$table] ??= array_column($this->all($this->sqlite()?"PRAGMA table_info(`$table`)":"SHOW COLUMNS FROM `$table`"),$this->sqlite()?'name':'Field');
    }
    public function hasTable(string $table): bool {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D',$table)) throw new \LogicException('Invalid internal table');
        if ($this->sqlite()) return $this->one("SELECT name FROM sqlite_master WHERE type='table' AND name = ?",[$table])!==null;
        return $this->one('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',[$table])!==null;
    }
    public function lock(string $name): void {
        if (!$this->db->inTransaction()) throw new \LogicException('Lock requires transaction');
        $this->run(($this->sqlite()?'INSERT OR IGNORE':'INSERT IGNORE').' INTO adapter_workflow_locks (name) VALUES (?)',[$name]);
        $this->one('SELECT name FROM adapter_workflow_locks WHERE name = ?'.($this->sqlite()?'':' FOR UPDATE'),[$name]);
    }
    public function insert(string $table, array $row): int {
        $columns=$this->columns($table);
        foreach (array_keys($row) as $key) if (!in_array($key,$columns,true)) throw new \RuntimeException('Schema mismatch');
        // Existing Hibernate tables may not have AUTO_INCREMENT; serialize new adapter inserts.
        if (in_array('id',$columns,true) && !isset($row['id'])) {
            $this->lock('insert:'.$table);
            $row['id']=(int)($this->one('SELECT MAX(id) AS highest FROM `'.$table.'`')['highest']??0)+1;
        }
        $this->run('INSERT INTO `'.$table.'` (`'.implode('`,`',array_keys($row)).'`) VALUES ('.implode(',',array_fill(0,count($row),'?')).')',array_values($row));
        return (int)($row['id']??$this->db->lastInsertId());
    }
    public function key(string $table): string { return in_array('uid',$this->columns($table),true)?'uid':'id'; }
    public function subject(array $user, string $kind = 'user'): string { return $kind.':'.$user[$this->key($kind)]; }
    public function user(string $subject): ?array {
        if (!preg_match('/^(user|ba):([0-9]+)$/D',$subject,$m)) return null;
        return $this->one('SELECT * FROM `'.$m[1].'` WHERE `'.$this->key($m[1]).'` = ?',[$m[2]]);
    }
    public function find(string $identity, string $kind = 'user'): array {
        if ($kind==='ba') return $this->all('SELECT * FROM ba WHERE memberid = ?',[$identity]);
        return $this->all('SELECT * FROM user WHERE email = ? OR userid = ? OR CAST(id AS CHAR) = ?',[$identity,$identity,$identity]);
    }
    public function lockCredential(string $subject): ?array {
        return $this->one('SELECT * FROM adapter_credentials WHERE subject = ?'.($this->sqlite()?'':' FOR UPDATE'),[$subject]);
    }
    public function credential(string $subject): ?array { return $this->one('SELECT * FROM adapter_credentials WHERE subject = ?',[$subject]); }
    public function saveInitialCredential(string $subject, string $hash): void {
        $user=$this->user($subject);
        if (!$user) throw new ApiError(404,['error'=>'Benutzer nicht vorhanden.']);
        $principal=str_starts_with($subject,'ba:')?(string)$user['memberid']:(string)$user['email'];
        $this->run(($this->sqlite()?'INSERT OR IGNORE':'INSERT IGNORE').' INTO adapter_credentials (subject,principal,password_hash,version,updated_at) VALUES (?,?,?,1,?)',[$subject,$principal,$hash,time()]);
    }
    public function changePassword(string $subject, string $hash): void {
        $this->saveInitialCredential($subject,$hash);
        $this->lockCredential($subject);
        $user=$this->user($subject);
        $principal=str_starts_with($subject,'ba:')?(string)$user['memberid']:(string)$user['email'];
        $this->run('UPDATE adapter_credentials SET principal = ?, password_hash = ?, version = version + 1, updated_at = ? WHERE subject = ?',[$principal,$hash,time(),$subject]);
        $this->run('UPDATE adapter_sessions SET revoked_at = ? WHERE subject = ? AND revoked_at IS NULL',[time(),$subject]);
        $this->run('UPDATE adapter_tokens SET consumed_at = ? WHERE subject = ? AND consumed_at IS NULL',[time(),$subject]);
    }
    public function consume(string $token, string $purpose): string {
        $hash=hash('sha256',$token);
        $row=$this->one('SELECT * FROM adapter_tokens WHERE token_hash = ?'.($this->sqlite()?'':' FOR UPDATE'),[$hash]);
        if (!$row || $row['purpose']!==$purpose || $row['consumed_at']!==null || (int)$row['expires_at']<=time()) throw new ApiError(404,['error'=>'Token ungültig oder bereits verwendet.']);
        if ($this->run('UPDATE adapter_tokens SET consumed_at = ? WHERE token_hash = ? AND consumed_at IS NULL AND expires_at > ?',[time(),$hash,time()])!==1) throw new ApiError(409,['error'=>'Token bereits verwendet.']);
        return $row['subject'];
    }
    public function token(string $subject, string $purpose, int $ttl): string {
        $raw=bin2hex(random_bytes(32));
        $this->run('INSERT INTO adapter_tokens (token_hash,subject,purpose,expires_at) VALUES (?,?,?,?)',[hash('sha256',$raw),$subject,$purpose,time()+$ttl]);
        return $raw;
    }
    public function enqueue(string $to, string $subject, string $html): void {
        if (!filter_var($to,FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/',$subject.$to)) throw new ApiError(400,['error'=>'Ungültiger Mailempfänger.']);
        $this->run('INSERT INTO adapter_outbox (id,recipient,subject,body,created_at) VALUES (?,?,?,?,?)',[bin2hex(random_bytes(24)),$to,$subject,$html,time()]);
    }
    public function rate(string $key, int $limit, int $seconds): void {
        $bucket=hash('sha256',$key.':'.intdiv(time(),$seconds));
        // Atomic upsert; counts attempts before credential lookup, including misses.
        $sql=$this->sqlite()?'INSERT INTO adapter_rate_limits (bucket,hits,expires_at) VALUES (?,1,?) ON CONFLICT(bucket) DO UPDATE SET hits=hits+1':'INSERT INTO adapter_rate_limits (bucket,hits,expires_at) VALUES (?,1,?) ON DUPLICATE KEY UPDATE hits=hits+1';
        $this->run($sql,[$bucket,time()+$seconds]);
        if ((int)$this->one('SELECT hits FROM adapter_rate_limits WHERE bucket = ?',[$bucket])['hits']>$limit) throw new ApiError(429,['error'=>'Zu viele Versuche. Bitte später erneut versuchen.']);
    }
}
