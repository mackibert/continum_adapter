<?php
declare(strict_types=1);
require_once __DIR__.'/shopping_members.php';

/** Reconstruct only whole missing orders. External effects are handled by a durable worker. */
final class ShoppingRecovery
{
    public function __construct(private PDO $db) {}

    public static function databaseError(PDOException $error): string
    {
        $state=(string)($error->errorInfo[0]??$error->getCode());
        $state=preg_match('/^[A-Z0-9]{5}$/D',$state)?$state:'unbekannt';
        $code=(int)($error->errorInfo[1]??0);
        $reason=match ($code) {
            1205=>'Wartezeit auf eine Datenbanksperre überschritten',
            1213=>'Konkurrierende Transaktionen (Deadlock)',
            1317,1969,3024=>'Zeitlimit der Datenbankabfrage überschritten oder Abfrage abgebrochen',
            1054,1146=>'Benötigte Datenbankspalte oder Tabelle fehlt',
            1048,1364=>'Ein erforderliches Datenbankfeld fehlt',
            1062=>'Eindeutigkeitskonflikt beim Speichern',
            1264,1406=>'Ein Bestellwert überschreitet die Datenbank-Feldgrenze',
            2006,2013=>'Verbindung zur Datenbank unterbrochen; Ergebnis vor erneutem Auslösen prüfen',
            default=>$state==='HY093'?'Parameterfehler in der Datenbankabfrage':'Datenbankprüfung fehlgeschlagen',
        };
        return $reason.' (SQLSTATE '.$state.', DB-Code '.$code.').';
    }

    public function ensureSchema(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS shopping_order_recovery (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            session_key CHAR(64) NOT NULL UNIQUE,
            source_id INT NOT NULL,
            identifikation VARCHAR(255) NOT NULL UNIQUE,
            created_by VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            z2_ids LONGTEXT NOT NULL,
            mail_payload LONGTEXT NOT NULL,
            bc_state VARCHAR(20) NOT NULL DEFAULT 'queued',
            mail_state VARCHAR(20) NOT NULL DEFAULT 'skipped',
            message TEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private function rows(string $sql,array $args=[]): array
    {
        $s=$this->db->prepare($sql); $s->execute($args); return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function key(array $cached): string { return hash('sha256',(string)$cached['sid']); }

    public function existing(array $cached): ?array
    {
        return $this->rows('SELECT * FROM shopping_order_recovery WHERE session_key=?',[self::key($cached)])[0]??null;
    }

    public function get(int $id): array
    {
        return $this->rows('SELECT * FROM shopping_order_recovery WHERE id=?',[$id])[0]??throw new RuntimeException('Vorgang nicht gefunden.');
    }

    public static function publicStatus(array $row): array
    {
        return ['id'=>(int)$row['id'],'identifikation'=>$row['identifikation'],
            'z2_ids'=>json_decode($row['z2_ids'],true,512,JSON_THROW_ON_ERROR),
            'bc'=>$row['bc_state'],'message'=>$row['message'],
            'updated_at'=>$row['updated_at'],'created_at'=>$row['created_at']];
    }

    /** Cache is only a selector. All data, relationships and absence are checked live. */
    public function plan(array $cached,bool $lock=false,bool $allowExisting=false,bool $openCart=false): array
    {
        if (($cached['kind']??'')!=='session' || !in_array($cached['state']??'', $openCart?['open']:($allowExisting?['missing_order','positions','ok']:['missing_order']),true) || trim((string)($cached['sid']??''))==='') {
            throw new RuntimeException('Nur vollständig fehlende Bestellungen mit eindeutiger Session können ausgelöst werden.');
        }
        $suffix=$lock?' FOR UPDATE':'';
        $sid=$cached['sid'];
        $heads=$this->rows('SELECT * FROM shoppingsession WHERE sessionid=? AND BINARY sessionid=BINARY ? ORDER BY `timestamp` DESC,id DESC'.$suffix,[$sid,$sid]);
        if (!$heads) throw new RuntimeException('Die Session existiert nicht mehr. Bitte neu prüfen.');
        $numbers=array_values(array_unique(array_map('strval',array_filter(array_column($heads,'ordernumber'),static fn($n)=>(int)$n>0))));
        if ($openCart ? (count($numbers)!==0 || count(array_filter($heads,static fn($h)=>$h['ordernumber']!==null))!==0) : (count($numbers)!==1 || $numbers!==array_values(array_map('strval',$cached['numbers']??[])))) {
            throw new RuntimeException('Die Bestellnummer ist geändert oder mehrdeutig. Bitte neu prüfen.');
        }
        $n=$numbers[0]??'NEU'; $h=$heads[0];
        $owners=$openCart?[]:$this->rows('SELECT id,sessionid FROM shoppingsession WHERE ordernumber=? ORDER BY id'.$suffix,[$n]);
        foreach ($owners as $owner) if ((string)$owner['sessionid']!==$sid) throw new RuntimeException('Die Bestellnummer wird von mehreren Sessions verwendet.');
        $candidates=ShoppingAudit::candidates($heads);
        $ph=implode(',',array_fill(0,count($candidates),'?'));
        // Indexed equality also locks empty ranges under REPEATABLE READ/InnoDB.
        $existingRows=$openCart?[]:$this->rows("SELECT * FROM z2 WHERE identifikation IN ($ph) ORDER BY id".$suffix,$candidates);
        if (isset($cached['requested_identifier'])) {
            $requested = (string)$cached['requested_identifier'];
            if (!preg_match('/^([A-Z]+2020)-([1-9][0-9]*)$/D', $requested, $parts)) {
                throw new RuntimeException('Ungültige angeforderte Identifikation.');
            }
            $normalizedExisting = $this->rows('SELECT id FROM z2 WHERE TRIM(identifikation) REGEXP ?' . $suffix,
                ['^' . $parts[1] . '-0*' . $parts[2] . '$']);
            if ($normalizedExisting) throw new RuntimeException('Die angeforderte Bestellung ist bereits in z2 vorhanden (auch mit führenden Nullen).');
        }
        if (!$allowExisting && $existingRows) {
            throw new RuntimeException('In z2 ist inzwischen mindestens eine Position vorhanden. Es wird nichts ergänzt oder doppelt angelegt.');
        }
        $items=$this->rows('SELECT * FROM shopping_item WHERE session_identifier=? AND BINARY session_identifier=BINARY ? ORDER BY id'.$suffix,[$sid,$sid]);
        if (!$items) throw new RuntimeException('Keine Quellpositionen in shopping_item zur Session gefunden. Bitte neu prüfen.');
        if (count($items)>100) throw new RuntimeException('Die Bestellung enthält '.count($items).' Quellpositionen in shopping_item; die automatische z2-Anlage erlaubt höchstens 100. Keine Positionen werden gekürzt oder zusammengefasst.');
        foreach (['firstname','lastname','email','street','zipcode','city','country'] as $field) {
            if (trim((string)($h[$field]??''))==='') throw new RuntimeException('Pflichtangabe fehlt: '.$field);
        }
        if (!filter_var($h['email'],FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Die E-Mail-Adresse ist ungültig.');
        $mode=mb_strtolower(trim((string)($h['paymentmode']??'')));
        [$prefix,$payment]=match($mode) {
            'lastschrift','lastdeb','last'=>['E','LASTDEB'], 'vorkasse'=>['V','VORKASSE'], 'rechnung'=>['B','RECHNUNG'],
            '', 'kostenfrei'=>['B','kostenfrei'],
            default=>throw new RuntimeException('Nicht unterstützte Zahlungsart. Bitte Bestellung manuell prüfen.')
        };
        if ($payment==='LASTDEB' && (trim((string)($h['iban']??''))==='' || trim((string)($h['holder']??''))==='')) {
            throw new RuntimeException('Für Lastschrift fehlen IBAN oder Kontoinhaber.');
        }
        $address=['strasse'=>trim($h['street'].' '.($h['streetno']??'')),'plz'=>$h['zipcode'],'ort'=>$h['city'],'land'=>$h['country']];
        $alternate=trim(implode('',array_map(static fn($key)=>(string)($h[$key]??''),['streetneu','housenumberneu','zipcodeneu','cityneu','countryneu'])))!=='';
        $original=$address;
        if ($alternate) {
            foreach (['streetneu','zipcodeneu','cityneu','countryneu'] as $key) if (trim((string)($h[$key]??''))==='') throw new RuntimeException('Abweichende Lieferadresse ist unvollständig: '.$key);
            $address=['strasse'=>trim($h['streetneu'].' '.($h['housenumberneu']??'')),'plz'=>$h['zipcodeneu'],'ort'=>$h['cityneu'],'land'=>$h['countryneu']];
        }
        $ident=$prefix.'2020-'.$n;
        if (isset($cached['requested_identifier']) && $cached['requested_identifier'] !== $ident) {
            throw new RuntimeException('Shopping-Zahlungsart und angeforderte Bestellidentifikation stimmen nicht überein.');
        }
        if ($allowExisting && $existingRows) {
            $identifiers=array_unique(array_column($existingRows,'identifikation'));
            if (count($identifiers)!==1) throw new RuntimeException('Mehrere z2-Bestellungen passen zur Session.');
            $ident=(string)reset($identifiers);
        }
        $rows=[]; $lines=[]; $sum=0;
        $membership=shoppingMemberGroup($heads,shoppingMembers($this->db,$heads));
        $catalogRows=[];
        $catalogTables=shoppingCatalogTables($membership);
        foreach ($catalogTables as $table) {
            try { foreach ($this->rows("SELECT id,item_id,name FROM `$table`") as $c) $catalogRows[]=$c; }
            catch (PDOException $e) { if (($e->errorInfo[1]??0)!==1146) throw $e; }
        }
        foreach ($items as $i) {
            $code=trim((string)$i['item_id']); $qty=(int)$i['amount']; $price=(float)$i['price'];
            if ($code==='' || $qty<1 || $qty>10000 || !is_finite($price) || $price<0) throw new RuntimeException('Ungültiger Artikel, Menge oder Preis in Position '.(int)$i['id'].'.');
            $catalog=[];
            foreach ($catalogRows as $c) {
                if ((string)$c['item_id']!==$code && (string)$c['id']!==$code) continue;
                $name=trim((string)$c['name']); $canonical=trim((string)$c['item_id'])?:$code;
                if ($name!=='') $catalog[$name."\0".$canonical]=['name'=>$name,'code'=>$canonical];
            }
            if (count($catalog)!==1) {
                $reason=$catalog?'mehrere unterschiedliche Zuordnungen ('.count($catalog).')':'kein verwendbarer Treffer';
                $context=$membership['state']==='ba'?'BA-Referenz '.implode(', ',$membership['ba_member_ids']):'keine nachgewiesene BA-Referenz';
                throw new RuntimeException('Artikel '.$code.': '.$reason.' in '.implode(' + ',$catalogTables).' ('.$context.').');
            }
            $resolved=array_values($catalog)[0]; $name=$resolved['name']; $catalogCode=$resolved['code'];
            foreach ($catalogRows as $c) {
                if (trim((string)$c['name'])===$name && (trim((string)$c['item_id'])?:((string)$c['id']))!==$catalogCode) {
                    throw new RuntimeException('Der Artikelname '.$name.' gehört zu mehreren Artikelnummern.');
                }
            }
            $line=round($price*$qty,2); $sum+=$line;
            if (!is_finite($line) || $line>999999999.99) throw new RuntimeException('Artikelbetrag ist zu groß.');
            // Same representation as the backend's manual-order writer: name, code, line amount.
            $row=['identifikation'=>$ident,'medium'=>$name,'mediumcodierung'=>$catalogCode,
                'anrede'=>$h['salutation']??'','titel'=>$h['title']??'','vorname'=>$h['firstname'],'nachname'=>$h['lastname'],
                'adresszusatz'=>$h['department']??'','firmaprivat'=>$h['company']??'',...$address,
                'street_alt'=>$alternate?$original['strasse']:'','plz_alt'=>$alternate?$original['plz']:'',
                'ort_alt'=>$alternate?$original['ort']:'','land_alt'=>$alternate?$original['land']:'',
                'email'=>$h['email'],'zahlungsmethode'=>$payment,
                'konto'=>$payment==='LASTDEB'?$h['iban']:'','kontoinhaber'=>$payment==='LASTDEB'?$h['holder']:'',
                'bank'=>'','blz'=>$payment==='LASTDEB'?($h['bic']??''):'',
                'mnr'=>'','betrag'=>$line,'anzahlprivate'=>$qty,'weitere_bestellungen'=>'','bearbeitet'=>'','institution'=>''];
            foreach ($row as $value) if (is_string($value) && mb_strlen($value)>255) throw new RuntimeException('Ein Bestellfeld ist länger als 255 Zeichen.');
            foreach (['plz_alt'=>10,'ort_alt'=>128,'land_alt'=>128] as $key=>$length) if (mb_strlen((string)$row[$key])>$length) throw new RuntimeException('Adressfeld ist zu lang: '.$key);
            $rows[]=$row; $lines[]=['name'=>$name,'item_id'=>$catalogCode,'qty'=>$qty,'line'=>$line];
        }
        $preview=['recipient'=>$h['email'],'full_name'=>trim($h['firstname'].' '.$h['lastname']),
            'salutation'=>trim(implode(' ',array_filter([$h['salutation']??'',$h['title']??'',$h['firstname'],$h['lastname']]))),
            'address'=>$address,'payment'=>$payment,'identifikation'=>$ident,'lines'=>$lines,'sum'=>round($sum,2),
            'membership'=>$membership];
        return ['existing'=>$existingRows,'rows'=>$rows,'preview'=>$preview,'source_id'=>(int)$h['id'],'identifikation'=>$ident,
            'membership'=>$membership,
            'fingerprint'=>hash('sha256',json_encode([$heads,$items,$rows,$membership],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE))];
    }

    public function createCart(array $cached,string $fingerprint,string $actor): array
    {
        require_once __DIR__.'/order_number_allocator.php';
        return (new OrderNumberAllocator($this->db))->convertSession(function(callable $reserve) use($cached,$fingerprint,$actor): array {
            if ($existing=$this->existing($cached)) return $existing;
            $plan=$this->plan($cached,true,false,true);
            if (!hash_equals($plan['fingerprint'],$fingerprint)) throw new RuntimeException('Quelldaten geändert. Bitte Vorschau erneut laden.');
            $number=$reserve($plan['source_id']);
            $numbered=array_replace($cached,['state'=>'missing_order','numbers'=>[(string)$number]]);
            $plan=$this->plan($numbered,true);
            $ids=[];
            foreach ($plan['rows'] as $row) {
                $cols=implode(',',array_map(static fn($k)=>'`'.$k.'`',array_keys($row)));
                $this->db->prepare('INSERT INTO z2 (`timestamp`,'.$cols.') VALUES (NOW(),'.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
                $ids[]=(int)$this->db->lastInsertId();
            }
            $this->db->prepare('INSERT INTO shopping_order_recovery(session_key,source_id,identifikation,created_by,z2_ids,mail_payload,bc_state,mail_state,message) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([self::key($cached),$plan['source_id'],$plan['identifikation'],mb_substr($actor,0,255),json_encode($ids,JSON_THROW_ON_ERROR),'{}','manual','skipped','z2 angelegt. Keine BC-Übertragung und keine E-Mail durch diese Aktion.']);
            return $this->get((int)$this->db->lastInsertId());
        });
    }

    public function create(array $cached,string $fingerprint,string $actor): array
    {
        // Refuse nontransactional source/target tables: partial insert is not an acceptable result.
        $engines=$this->rows("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('shoppingsession','shopping_item','z2','shopping_order_recovery')");
        if (count($engines)!==4) throw new RuntimeException('Tabellenkonfiguration konnte nicht geprüft werden.');
        foreach ($engines as $e) if (strcasecmp($e['ENGINE'],'InnoDB')!==0) throw new RuntimeException('Die Wiederherstellung benötigt InnoDB-Tabellen.');
        $lock='shop-recover:'.substr(hash('sha256',(string)$this->db->query('SELECT DATABASE()')->fetchColumn().':'.implode(',',$cached['numbers']??[])),0,48);
        $q=$this->db->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lock]);
        if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Diese Bestellung wird gerade bearbeitet. Bitte Status erneut prüfen.');
        try {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->beginTransaction();
            if ($existing=$this->existing($cached)) { $this->db->rollBack(); return $existing; }
            $plan=$this->plan($cached,true);
            if (!hash_equals($plan['fingerprint'],$fingerprint)) throw new RuntimeException('Die Quelldaten haben sich seit der Vorschau geändert. Bitte Vorschau erneut laden.');
            $ids=[];
            foreach ($plan['rows'] as $row) {
                $cols=implode(',',array_map(static fn($k)=>'`'.$k.'`',array_keys($row)));
                $stmt=$this->db->prepare('INSERT INTO z2 (`timestamp`,'.$cols.') VALUES (NOW(),'.implode(',',array_fill(0,count($row),'?')).')');
                $stmt->execute(array_values($row)); $ids[]=(int)$this->db->lastInsertId();
            }
            $this->db->prepare('INSERT INTO shopping_order_recovery(session_key,source_id,identifikation,created_by,z2_ids,mail_payload,bc_state,mail_state,message) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([self::key($cached),$plan['source_id'],$plan['identifikation'],mb_substr($actor,0,255),json_encode($ids,JSON_THROW_ON_ERROR),
                    '{}','manual','skipped','z2 angelegt. BC-Übertragung separat im Bereich BC-Übertragung starten.']);
            $id=(int)$this->db->lastInsertId(); $this->db->commit(); return $this->get($id);
        } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        finally { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }

    /** Return only genuinely absent rows; changed/excess rows are never duplicated. */
    public static function missingRows(array $expected,array $existing): array
    {
        $remaining=$expected;
        foreach ($existing as $actual) {
            $matches=[];
            foreach ($remaining as $key=>$row) {
                $code=trim((string)($actual['mediumcodierung']??''));
                $medium=trim((string)($actual['medium']??''));
                $article=$code!=='' && $code===(string)$row['mediumcodierung'];
                if (!$article && $code!=='' && $code!==$row['medium']) continue;
                $article=$article || $medium===$row['medium'] || $medium===$row['mediumcodierung'];
                if ($article && (int)$actual['anzahlprivate']===(int)$row['anzahlprivate']
                    && abs((float)$actual['betrag']-(float)$row['betrag'])<0.011) $matches[]=$key;
            }
            if (!$matches) throw new RuntimeException('Vorhandene z2-Position weicht bei Artikel, Menge oder Betrag ab oder ist zusätzlich vorhanden. Manuelle Prüfung erforderlich.');
            unset($remaining[$matches[0]]);
        }
        return array_values($remaining);
    }

    public function repairMissing(array $cached): array
    {
        $engines=$this->rows("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('shoppingsession','shopping_item','z2')");
        if (count($engines)!==3) throw new RuntimeException('Quelltabellen konnten nicht geprüft werden.');
        foreach ($engines as $e) if (strcasecmp($e['ENGINE'],'InnoDB')!==0) throw new RuntimeException('Wiederherstellung benötigt InnoDB.');
        $lock='shop-recover:'.substr(hash('sha256',(string)$this->db->query('SELECT DATABASE()')->fetchColumn().':'.implode(',',$cached['numbers']??[])),0,48);
        $q=$this->db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);
        if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Bestellung wird bereits bearbeitet.');
        try {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->beginTransaction();
            $plan=$this->plan($cached,true,true);
            $missing=self::missingRows($plan['rows'],$plan['existing']);
            foreach ($missing as $row) {
                $columns=implode(',',array_map(static fn($key)=>'`'.$key.'`',array_keys($row)));
                $this->db->prepare('INSERT INTO z2 (`timestamp`,'.$columns.') VALUES(NOW(),'.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
            }
            $orders=$this->rows('SELECT id,identifikation,anzahlprivate,medium,mediumcodierung,betrag FROM z2 WHERE identifikation=? ORDER BY id',[$plan['identifikation']]);
            if (self::missingRows($plan['rows'],$orders)) throw new RuntimeException('z2-Nachprüfung unvollständig.');
            $this->db->commit();
            return ['created'=>count($missing),'orders'=>$orders,'identifikation'=>$plan['identifikation']];
        } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack();throw $e; }
        finally {$this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
    }

    private function successCount(array $row): int
    {
        $ids=json_decode($row['z2_ids'],true,512,JSON_THROW_ON_ERROR); $ph=implode(',',array_fill(0,count($ids),'?'));
        return count($this->rows("SELECT DISTINCT z.id FROM z2 z JOIN orderstatus os ON os.order_id=z.id
            WHERE z.id IN ($ph) AND z.identifikation=? AND os.http_code>=200 AND os.http_code<300",[...$ids,$row['identifikation']]));
    }

    /** Callbacks allow integration tests without any external transmission. Never retry unknown effects. */
    public function process(int $id,callable $sendBc): array
    {
        $lock='shop-worker:'.substr(hash('sha256',(string)$this->db->query('SELECT DATABASE()')->fetchColumn().':'.$id),0,48);
        $q=$this->db->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lock]);
        if ((int)$q->fetchColumn()!==1) return $this->get($id);
        try {
            $row=$this->get($id);
            if ($row['bc_state']==='queued') {
                $this->db->prepare("UPDATE shopping_order_recovery SET bc_state='running',message=? WHERE id=? AND bc_state='queued'")->execute(['BC-Übertragung läuft.',$id]);
                try {
                    $total=count(json_decode($row['z2_ids'],true,512,JSON_THROW_ON_ERROR));
                    if ($this->successCount($row)<$total) $sendBc($row);
                    $sent=$this->successCount($row);
                    $ok=$sent===$total;
                    $this->db->prepare('UPDATE shopping_order_recovery SET bc_state=?,message=? WHERE id=?')->execute([
                        $ok?'sent':'review',$ok?'Alle Positionen durch BC-Erfolgsstatus bestätigt.':"BC bestätigt $sent von $total Positionen. Verlauf prüfen; kein automatischer Neuversand.",$id]);
                } catch (Throwable $e) {
                    $this->db->prepare("UPDATE shopping_order_recovery SET bc_state='unknown',message=? WHERE id=?")->execute(['BC-Ergebnis unklar. Verlauf prüfen; kein automatischer Neuversand.',$id]);
                    error_log('Shopping recovery BC error: '.get_class($e).' code='.$e->getCode());
                }
            }
            return $this->get($id);
        } finally { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }
}
