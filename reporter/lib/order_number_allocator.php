<?php
declare(strict_types=1);

/** Shared with the Java adapter. No fallback allocator and no network effects. */
final class OrderNumberAllocator
{
    public function __construct(private PDO $db) {}

    private function row(string $sql,array $args=[]): array|false
    {
        $q=$this->db->prepare($sql); $q->execute($args); return $q->fetch(PDO::FETCH_ASSOC);
    }

    private function begin(array $extra=[]): void
    {
        if ($this->db->inTransaction()) throw new LogicException('Reservierung benötigt eine eigene Transaktion.');
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql') throw new RuntimeException('Gemeinsame Nummernvergabe benötigt MySQL/InnoDB.');
        $tables=array_merge(['order_number_counter','z2','shoppingsession','ordernumber'],$extra);
        foreach ($tables as $table) {
            $r=$this->row('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table]);
            if (!$r || strcasecmp((string)$r['ENGINE'],'InnoDB')!==0) throw new RuntimeException('Nummernvergabe: InnoDB-Migration fehlt für '.$table.'.');
        }
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
    }

    private function counter(): string
    {
        $row=$this->row('SELECT last_number FROM order_number_counter WHERE id=1 FOR UPDATE');
        if (!$row) throw new RuntimeException('Gemeinsame Zählerzeile fehlt. Migration ausführen.');
        return (string)$row['last_number'];
    }

    private function next(string $last): array
    {
        // BINARY enforces the specified uppercase grammar even with case-insensitive collations.
        $r=$this->row("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(TRIM(identifikation),'-',-1) AS DECIMAL(65,0))),0) AS n
            FROM z2 WHERE TRIM(identifikation) REGEXP '^[A-Z]+2020-[0-9]+$'
            AND BINARY TRIM(identifikation)=BINARY UPPER(TRIM(identifikation))");
        $values=[$last,(string)$r['n']];
        foreach (['shoppingsession','ordernumber'] as $table) $values[]=(string)$this->db->query("SELECT COALESCE(MAX(ordernumber),0) FROM `$table`")->fetchColumn();
        $max=0;
        foreach ($values as $value) {
            // Java and shoppingsession use signed INT. Never silently truncate a larger suffix.
            $value=ltrim($value,'0'); if ($value==='') $value='0';
            if (!ctype_digit($value) || strlen($value)>10 || (strlen($value)===10 && strcmp($value,'2147483647')>=0)) {
                throw new RuntimeException('Bestellnummer außerhalb des gemeinsam unterstützten INT-Bereichs.');
            }
            $max=max($max,(int)$value);
        }
        $next=$max+1;
        $q=$this->db->prepare('UPDATE order_number_counter SET last_number=? WHERE id=1'); $q->execute([$next]);
        if ($q->rowCount()!==1) throw new RuntimeException('Zähler konnte nicht aktualisiert werden.');
        // Retain the manual format's padding from the highest numeric existing identifier.
        $top=$this->row("SELECT CHAR_LENGTH(SUBSTRING_INDEX(TRIM(identifikation),'-',-1)) AS width
            FROM z2 WHERE TRIM(identifikation) REGEXP '^[A-Z]+2020-[0-9]+$'
            AND BINARY TRIM(identifikation)=BINARY UPPER(TRIM(identifikation))
            ORDER BY CAST(SUBSTRING_INDEX(TRIM(identifikation),'-',-1) AS DECIMAL(65,0)) DESC,
                CHAR_LENGTH(SUBSTRING_INDEX(TRIM(identifikation),'-',-1)) DESC LIMIT 1");
        return [$next,max(6,(int)($top['width']??0))];
    }

    /** Commit a durable reservation before any z2 positions or external side effects. */
    public function reserveManual(string $key,string $payloadHash,string $actor,?string $requestedIdent=null): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D',$key) || !preg_match('/^[a-f0-9]{64}$/D',$payloadHash)) throw new RuntimeException('Ungültiger Auftrags-Schlüssel.');
        $requestedNumber=$requestedIdent===null?null:self::validateManualIdentifier($requestedIdent);
        $this->begin(['manual_order_requests']);
        try {
            $last=$this->counter();
            $existing=$this->row('SELECT * FROM manual_order_requests WHERE request_key=? FOR UPDATE',[$key]);
            if ($existing) {
                if (!hash_equals($existing['payload_hash'],$payloadHash) || $existing['created_by']!==$actor) throw new RuntimeException('Dieser Auftrag ist bereits mit anderen Daten reserviert. Ursprüngliche Eingaben wiederherstellen oder einen neuen Auftrag beginnen.');
                if ($requestedIdent!==null && $existing['identifikation']!==$requestedIdent) throw new RuntimeException('Dieser Auftrag ist bereits mit einer anderen Identifikation reserviert.');
                $this->db->commit(); return $existing;
            }
            if ($requestedIdent===null) {
                [$number,$width]=$this->next($last);
                $ident='M2020-'.str_pad((string)$number,$width,'0',STR_PAD_LEFT);
            } else {
                $number=$requestedNumber;
                $ident=$requestedIdent;
                $prefix=substr($ident,0,strrpos($ident,'-'));
                $usedInZ2=$this->row("SELECT id FROM z2 WHERE TRIM(identifikation) REGEXP '^[A-Z]+2020-[0-9]+$'
                    AND BINARY SUBSTRING_INDEX(TRIM(identifikation),'-',1)=BINARY ?
                    AND CAST(SUBSTRING_INDEX(TRIM(identifikation),'-',-1) AS DECIMAL(65,0))=? LIMIT 1",[$prefix,$number]);
                $usedInRequests=$this->row("SELECT request_key FROM manual_order_requests
                    WHERE BINARY SUBSTRING_INDEX(identifikation,'-',1)=BINARY ?
                    AND CAST(SUBSTRING_INDEX(identifikation,'-',-1) AS DECIMAL(65,0))=? LIMIT 1",[$prefix,$number]);
                $usedInSession=$this->row("SELECT id FROM shoppingsession WHERE ordernumber=?
                    AND BINARY CONCAT(
                        CASE LOWER(paymentmode)
                            WHEN 'lastschrift' THEN 'E'
                            WHEN 'vorkasse' THEN 'V'
                            ELSE 'B'
                        END,
                        '2020'
                    )=BINARY ? LIMIT 1",[$number,$prefix]);
                if ($usedInZ2 || $usedInRequests || $usedInSession) {
                    throw new RuntimeException('Diese Identifikation ist mit demselben Präfix und Nummernteil bereits verwendet oder reserviert. Ein anderes Präfix darf dieselbe Nummer verwenden; vorhandene Bestellungen werden nicht verändert.');
                }
                $q=$this->db->prepare('UPDATE order_number_counter SET last_number=GREATEST(last_number,?) WHERE id=1');
                $q->execute([$number]);
            }
            $q=$this->db->prepare('INSERT INTO manual_order_requests(request_key,payload_hash,created_by,order_number,identifikation) VALUES(?,?,?,?,?)');
            $q->execute([$key,$payloadHash,$actor,$number,$ident]);
            $result=$this->row('SELECT * FROM manual_order_requests WHERE request_key=?',[$key]);
            $this->db->commit(); return $result;
        } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    public static function validateManualIdentifier(string $ident): int
    {
        if (strlen($ident)>255 || !preg_match('/^[A-Z]+2020-([0-9]+)$/D',$ident,$match)) {
            throw new RuntimeException('Bitte eine Identifikation im Format B2020-379716 oder M2020-379716 angeben (Großbuchstaben).');
        }
        $number=ltrim($match[1],'0');
        if ($number==='' || strlen($number)>10 || (strlen($number)===10 && strcmp($number,'2147483647')>0)) {
            throw new RuntimeException('Der Nummernteil muss zwischen 1 und 2147483647 liegen.');
        }
        return (int)$number;
    }

    /** Run a reviewed cart conversion under the shared counter lock, atomically. */
    public function convertSession(callable $write): array
    {
        $this->begin(['shopping_item','shopping_order_recovery']);
        try {
            $last=$this->counter();
            $result=$write(function(int $id) use ($last): int {
                $head=$this->row('SELECT ordernumber FROM shoppingsession WHERE id=? FOR UPDATE',[$id]);
                if (!$head || $head['ordernumber']!==null) throw new RuntimeException('Warenkorb hat inzwischen eine Bestellnummer. Bitte neu prüfen.');
                [$number]=$this->next($last);
                $q=$this->db->prepare('UPDATE shoppingsession SET ordernumber=? WHERE id=?'); $q->execute([$number,$id]);
                if ($q->rowCount()!==1) throw new RuntimeException('Sessionreservierung fehlgeschlagen.');
                return $number;
            });
            $this->db->commit(); return $result;
        } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    public function reserveSession(int $id): int
    {
        $this->begin();
        try {
            $last=$this->counter();
            $head=$this->row('SELECT ordernumber FROM shoppingsession WHERE id=? FOR UPDATE',[$id]);
            if (!$head) throw new RuntimeException('Shopping-Session fehlt.');
            if ($head['ordernumber']!==null) {
                $number=(int)$head['ordernumber'];
                if ($number<=0) throw new RuntimeException('Ungültige bestehende Reservierung.');
            } else {
                [$number]=$this->next($last);
                $q=$this->db->prepare('UPDATE shoppingsession SET ordernumber=? WHERE id=?'); $q->execute([$number,$id]);
                if ($q->rowCount()!==1) throw new RuntimeException('Sessionreservierung fehlgeschlagen.');
            }
            $this->db->commit(); return $number;
        } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    /** Serialize repeated writes of the same order; the committed reservation survives rollback. */
    public function materialize(string $key,callable $write): array
    {
        if ($this->db->inTransaction()) throw new LogicException('Positionsspeicherung benötigt eigene Transaktion.');
        $this->db->beginTransaction();
        try {
            $head=$this->row('SELECT * FROM manual_order_requests WHERE request_key=? FOR UPDATE',[$key]);
            if (!$head) throw new RuntimeException('Auftragsreservierung fehlt.');
            if ($head['state']==='saved') {
                $this->db->commit(); return ['inserted'=>(int)$head['position_count'],'replayed'=>true];
            }
            if ($this->row('SELECT id FROM z2 WHERE identifikation=? LIMIT 1',[$head['identifikation']])) throw new RuntimeException('Bestellkennung bereits durch anderen Schreiber belegt. Bitte prüfen.');
            $count=(int)$write($head['identifikation']);
            if ($count<1) throw new RuntimeException('Keine Positionen gespeichert.');
            $q=$this->db->prepare("UPDATE manual_order_requests SET state='saved',position_count=? WHERE request_key=?"); $q->execute([$count,$key]);
            $this->db->commit(); return ['inserted'=>$count,'replayed'=>false];
        } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }
}
