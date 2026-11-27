<?php
declare(strict_types=1);
require_once __DIR__.'/shopping_members.php';

/** Read-only reconciliation. No dependency on login/config, also usable by CLI/tests. */
final class ShoppingAudit
{
    public const STATES = [
        'ok' => ['success', 'Positionen vollständig'],
        'missing_order' => ['danger', 'Bestellung fehlt in z2'],
        'positions' => ['warning', 'Positionen prüfen'],
        'ambiguous' => ['warning', 'Zuordnung mehrdeutig'],
        'invalid' => ['warning', 'Kopfdaten prüfen'],
        'no_items' => ['warning', 'Keine Quellpositionen'],
        'orphan' => ['danger', 'Artikel ohne Session'],
        'open' => ['info', 'Ohne Bestellnummer'],
        'empty' => ['secondary', 'Leere Session'],
    ];
    private array $catalog = [];
    private array $memberCatalog = [];
    public array $notes = [];

    public function __construct(private PDO $db)
    {
        // Only these optional tables may be missing; all other SQL errors are fatal.
        foreach (['item', 'item_ap'] as $table) {
            try {
                $rows = $this->query("SELECT id, item_id, name FROM `$table`");
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1146) throw $e;
                $this->notes[] = "Artikelkatalog $table fehlt; Namenszuordnungen können unvollständig sein.";
                continue;
            }
            foreach ($rows as $r) {
                foreach ([$r['id'], $r['item_id']] as $code) {
                    if ((string)$code !== '' && (string)$r['name'] !== '') {
                        $this->catalog[(string)$code][(string)$r['name']] = true;
                        if ($table==='item') $this->memberCatalog[(string)$code][(string)$r['name']] = true;
                    }
                }
            }
        }
    }

    private function query(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function candidates(array $sessions): array
    {
        $out = [];
        foreach ($sessions as $s) {
            $n = (string)($s['ordernumber'] ?? '');
            if (!preg_match('/^[1-9][0-9]*$/D', $n)) continue;
            foreach ([$n, 'B2020-'.$n, 'E2020-'.$n, 'V2020-'.$n] as $v) $out[$v] = true;
        }
        return array_keys($out);
    }

    /** Calendar dates use the same database-time convention as the stored timestamps. */
    public static function dateRange(string $from, string $to): ?array
    {
        if ($from==='' && $to==='') return null;
        foreach ([$from,$to] as $date) {
            $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Europe/Berlin'));
            if (!$parsed || $parsed->format('Y-m-d')!==$date || $date<'1000-01-01') {
                throw new InvalidArgumentException('Bitte Von und Bis als gültiges Datum angeben.');
            }
        }
        if ($from>$to) throw new InvalidArgumentException('Von darf nicht nach Bis liegen.');
        return [$from.' 00:00:00',$to.' 23:59:59'];
    }

    public static function recentCounts(PDO $db, string $from='', string $to='', bool $includeOrphans=false): array
    {
        $bounds=self::dateRange($from,$to);
        if ($bounds===null) {
            $scope=$db->query('SELECT NOW() AS until_time, DATE_SUB(NOW(), INTERVAL 168 HOUR) AS since_time')->fetch(PDO::FETCH_ASSOC);
            $bounds=[$scope['since_time'],$scope['until_time']];
        }
        $count=static function(string $sql) use($db,$bounds): int {
            $q=$db->prepare($sql); $q->execute($bounds); return (int)$q->fetchColumn();
        };
        $itemInventory=$includeOrphans?$db->query('SELECT COUNT(*) AS scanned,COALESCE(MAX(id),0) AS max_id FROM shopping_item')->fetch(PDO::FETCH_ASSOC):['scanned'=>0,'max_id'=>0];
        // Orphans are counted during the bounded item scan, not by a full-table anti-join at startup.
        $orphans=0;
        return ['since'=>$bounds[0],'until'=>$bounds[1],'orphan_items'=>$orphans,'scan_items'=>(int)$itemInventory['scanned'],'include_orphans'=>$includeOrphans,'count_orphans_during_scan'=>$includeOrphans,
            'sessions'=>$count('SELECT COUNT(*) FROM shoppingsession WHERE `timestamp` >= ? AND `timestamp` <= ?'),
            'items'=>$orphans+$count("SELECT COUNT(DISTINCT i.id) FROM shoppingsession s JOIN shopping_item i
                ON i.session_identifier=s.sessionid AND BINARY i.session_identifier=BINARY s.sessionid
                WHERE s.`timestamp` >= ? AND s.`timestamp` <= ? AND TRIM(s.sessionid) <> ''"),
            'z2'=>$count('SELECT COUNT(*) FROM z2 WHERE `timestamp` >= ? AND `timestamp` <= ?'),
            'max_session'=>PHP_INT_MAX-1,'max_item'=>(int)$itemInventory['max_id']];
    }

    /** The time/ID cursor keeps equal timestamps stable across requests. */
    public function recentBatch(string $since,string $until,string $cursorTime,int $cursorId,int $limit=100): array
    {
        $limit=max(1,min(250,$limit));
        $raw=$this->query("SELECT * FROM shoppingsession WHERE `timestamp` >= ? AND `timestamp` <= ?
            AND (`timestamp` < ? OR (`timestamp` = ? AND id < ?))
            ORDER BY `timestamp` DESC,id DESC LIMIT $limit",[$since,$until,$cursorTime,$cursorTime,$cursorId]);
        $last=$raw ? $raw[count($raw)-1] : null;
        return ['rows'=>$raw?$this->sessionRecords($raw,[$since,$until]):[],
            'cursor'=>$last?(int)$last['id']:$cursorId,'cursor_time'=>$last?$last['timestamp']:$cursorTime,
            'scanned'=>count($raw),'end'=>count($raw)<$limit];
    }

    /** Keyset scan: each request visits at most $limit source IDs, without a global GROUP BY. */
    public function batch(string $phase, int $cursor = PHP_INT_MAX, int $limit = 100): array
    {
        if (!in_array($phase, ['sessions','items'], true)) throw new InvalidArgumentException('Invalid phase');
        $limit = max(1, min(250, $limit));
        $table = $phase === 'sessions' ? 'shoppingsession' : 'shopping_item';
        $raw = $this->query("SELECT * FROM `$table` WHERE id < ? ORDER BY id DESC LIMIT $limit", [$cursor]);
        if (!$raw) return ['rows'=>[], 'cursor'=>$cursor, 'scanned'=>0, 'end'=>true];
        $rows = $phase === 'sessions' ? $this->sessionRecords($raw) : $this->orphanRecords($raw);
        return ['rows'=>$rows, 'cursor'=>(int)min(array_column($raw,'id')), 'scanned'=>count($raw), 'end'=>count($raw)<$limit];
    }

    /** Plain IN enables the existing index; BINARY is only the exact-match residual check. */
    private function byKeys(string $table, string $column, array $keys): array
    {
        if (!$keys) return [];
        $ph = implode(',', array_fill(0,count($keys),'?'));
        return $this->query("SELECT * FROM `$table` WHERE `$column` IN ($ph)
            AND BINARY `$column` IN ($ph) ORDER BY id", [...$keys,...$keys]);
    }

    /** Exact lookup for a bookmarked source session, independent of the default date window. */
    public function session(string $sid): array
    {
        if (trim($sid)==='' || strlen($sid)>255) throw new InvalidArgumentException('Ungültige Session.');
        $heads=$this->byKeys('shoppingsession','sessionid',[$sid]);
        if (!$heads) throw new RuntimeException('Shopping-Session nicht gefunden.');
        return $this->sessionRecords($heads)[0] ?? throw new RuntimeException('Session nicht eindeutig prüfbar.');
    }

    private function sessionRecords(array $raw, ?array $scope=null): array
    {
        $sids = array_values(array_unique(array_filter(array_column($raw,'sessionid'), static fn($v)=>trim((string)$v)!=='')));
        $sessions = $this->byKeys('shoppingsession','sessionid',$sids);
        foreach ($raw as $r) if (trim((string)$r['sessionid'])==='') $sessions[]=$r;
        if ($scope!==null) {
            $sessions=array_values(array_filter($sessions,static fn($s)=>
                ($s['timestamp']??'') >= $scope[0] && ($s['timestamp']??'') <= $scope[1]));
            usort($sessions,static fn($a,$b)=>strcmp($a['timestamp'],$b['timestamp']) ?: ((int)$a['id']<=>(int)$b['id']));
        }
        $sg=[];
        foreach ($sessions as $r) $sg[self::sessionKey($r)][]=$r;
        // Only the greatest ID for a session produces a report, even across batch boundaries.
        $heads=[]; $selected=[];
        foreach ($raw as $r) {
            $history=$sg[self::sessionKey($r)];
            if ((int)$r['id'] !== (int)$history[count($history)-1]['id']) continue;
            $heads[]=$r;
            foreach ($history as $h) $selected[]=$h;
        }
        if (!$heads) return [];
        $sids=array_values(array_unique(array_filter(array_column($heads,'sessionid'), static fn($v)=>trim((string)$v)!=='')));
        $items=$this->byKeys('shopping_item','session_identifier',$sids);
        $orders=$this->byKeys('z2','identifikation',self::candidates($selected));
        $numbers=array_values(array_unique(array_filter(array_column($selected,'ordernumber'),static fn($v)=>(int)$v>0)));
        $owners=[];
        if ($numbers) {
            $ph=implode(',',array_fill(0,count($numbers),'?'));
            foreach ($this->query("SELECT ordernumber, COUNT(DISTINCT BINARY CASE WHEN sessionid IS NULL OR TRIM(sessionid) = ''
                THEN CONCAT('row:',id) ELSE CONCAT('sid:',sessionid) END) AS owners
                FROM shoppingsession WHERE ordernumber IN ($ph) GROUP BY ordernumber",$numbers) as $r) {
                $owners[(string)$r['ordernumber']]=(int)$r['owners'];
            }
        }
        $ig=[]; $zg=[]; $out=[];
        $members=shoppingMembers($this->db,$selected);
        foreach ($items as $r) $ig[(string)$r['session_identifier']][]=$r;
        foreach ($orders as $r) $zg[(string)$r['identifikation']][]=$r;
        foreach ($heads as $h) {
            $ss=$sg[self::sessionKey($h)]; $zz=[]; $shared=false;
            foreach (self::candidates($ss) as $c) foreach ($zg[$c]??[] as $z) $zz[]=$z;
            foreach ($ss as $s) if (($owners[(string)$s['ordernumber']]??0)>1) $shared=true;
            $ii=trim((string)$h['sessionid'])==='' ? [] : ($ig[(string)$h['sessionid']]??[]);
            $membership=shoppingMemberGroup($ss,$members);
            $result=self::assess($ss,$ii,$zz,shoppingCatalogTables($membership)===['item']?$this->memberCatalog:$this->catalog,$shared);
            $result['membership']=$membership;
            if ($scope!==null) { $result['head']=$h; $result['id']=(int)$h['id']; }
            $out[]=$result;
        }
        return $out;
    }

    private function orphanRecords(array $raw): array
    {
        $sids=array_values(array_unique(array_filter(array_column($raw,'session_identifier'),static fn($v)=>trim((string)$v)!=='')));
        $known=[];
        foreach ($this->byKeys('shoppingsession','sessionid',$sids) as $s) $known[(string)$s['sessionid']]=true;
        $orphanSids=array_values(array_filter($sids,static fn($sid)=>!isset($known[(string)$sid])));
        $groups=[];
        foreach ($this->byKeys('shopping_item','session_identifier',$orphanSids) as $i) $groups[(string)$i['session_identifier']][]=$i;
        $out=[];
        foreach ($raw as $i) {
            $sid=(string)$i['session_identifier'];
            if (trim($sid)==='') { $out[]=self::assess([],[$i],[],$this->catalog); continue; }
            if (isset($known[$sid])) continue;
            $ii=$groups[$sid];
            if ((int)$i['id'] !== (int)$ii[count($ii)-1]['id']) continue;
            $out[]=self::assess([],$ii,[],$this->catalog);
        }
        return $out;
    }

    /** CLI may still run the full iterator in one read-only transaction. */
    public function records(): Generator
    {
        foreach (['sessions','items'] as $phase) {
            $cursor=PHP_INT_MAX;
            do {
                $batch=$this->batch($phase,$cursor);
                foreach ($batch['rows'] as $r) yield $r;
                $cursor=$batch['cursor'];
            } while (!$batch['end']);
        }
    }

    private static function sessionKey(array $s): string
    {
        return trim((string)$s['sessionid']) === '' ? 'row:'.$s['id'] : 'sid:'.$s['sessionid'];
    }

    /** Existence/quantity evidence, not a claim that every personal field was copied. */
    public static function assess(array $sessions, array $items, array $orders, array $catalog = [], bool $shared = false): array
    {
        usort($sessions, static fn($a,$b) => (int)$a['id'] <=> (int)$b['id']);
        $head = $sessions ? $sessions[count($sessions)-1] : null;
        $numbers = array_values(array_unique(array_map('strval', array_filter(array_column($sessions, 'ordernumber'), static fn($n) => (int)$n > 0))));
        $identifiers = array_values(array_unique(array_column($orders, 'identifikation')));
        $groups = [];
        foreach ($items as $i) {
            $code = (string)($i['item_id'] ?? '');
            $key = $code !== '' ? 'code:'.$code : 'row:'.$i['id'];
            if (!isset($groups[$key])) $groups[$key] = ['code'=>$code, 'names'=>array_keys($catalog[$code] ?? []), 'items'=>[], 'orders'=>[]];
            $groups[$key]['items'][] = $i;
        }
        $unassigned = []; $ambiguous = [];
        foreach ($orders as $z) {
            $direct = []; $named = [];
            foreach ($groups as $key => $g) {
                if ($g['code'] !== '' && ((string)$z['medium'] === $g['code'] || (string)$z['mediumcodierung'] === $g['code'])) $direct[] = $key;
                if (in_array((string)$z['medium'], $g['names'], true)
                    || in_array((string)$z['mediumcodierung'], $g['names'], true)) $named[] = $key;
            }
            $matches = $direct ?: $named;
            if (count($matches) === 1) $groups[$matches[0]]['orders'][] = $z;
            elseif (count($matches) > 1) $ambiguous[] = $z;
            else $unassigned[] = $z;
        }
        $covered = 0; $unmatched = 0; $quantityProblems = 0;
        foreach ($groups as &$g) {
            $expected = array_map('intval', array_column($g['items'], 'amount'));
            $actual = array_map('intval', array_column($g['orders'], 'anzahlprivate'));
            sort($expected); sort($actual);
            $g['expected'] = array_sum($expected); $g['actual'] = array_sum($actual);
            $g['ok'] = $g['code'] !== '' && $expected === $actual && min($expected) > 0;
            $g['covered'] = 0;
            $pool = $actual;
            foreach ($expected as $qty) {
                $pos = array_search($qty, $pool, true);
                if ($qty > 0 && $pos !== false && $g['code'] !== '') { $g['covered']++; unset($pool[$pos]); }
            }
            $covered += $g['covered'];
            if (!$g['orders']) $unmatched += count($g['items']);
            elseif (!$g['ok']) $quantityProblems++;
        }
        unset($g);
        $issues = [];
        $badNumber = false;
        foreach ($sessions as $s) if ((int)($s['ordernumber'] ?? 0) < 0) $badNumber = true;
        if (!$sessions) { $state = 'orphan'; $issues[] = 'Für diese Artikel gibt es keine passende shoppingsession.'; }
        elseif (trim((string)$head['sessionid']) === '' || $badNumber) { $state = 'invalid'; $issues[] = 'Session-ID fehlt oder Bestellnummer ist ungültig.'; }
        elseif (count($numbers) > 1 || count($identifiers) > 1 || $shared || $ambiguous) {
            $state = 'ambiguous';
            if (count($numbers) > 1) $issues[] = 'Mehrere Bestellnummern innerhalb derselben Session.';
            if (count($identifiers) > 1) $issues[] = 'Mehrere z2-Identifikationen passen zu den Nummernkandidaten.';
            if ($shared) $issues[] = 'Dieselbe Bestellnummer gehört zu mehreren Session-IDs.';
            if ($ambiguous) $issues[] = 'Artikelnamen passen zu mehreren Artikelnummern.';
        } elseif (!$numbers) {
            $state = $items ? 'open' : 'empty';
            $issues[] = 'Keine Bestellnummer: kein z2-Nachweis möglich. Ein offener Warenkorb ist nicht automatisch eine verlorene Bestellung.';
            foreach ($sessions as $s) if (in_array(strtolower((string)$s['status']), ['completed','complete','done'], true)) {
                $state = 'invalid'; $issues[] = 'Abschlussstatus vorhanden, aber Bestellnummer fehlt.'; break;
            }
        } elseif (!$orders) { $state = 'missing_order'; $issues[] = 'Kein z2-Eintrag für die Bestellnummer vorhanden (inklusive B/E/V2020-Präfixprüfung).'; }
        elseif (!$items) { $state = 'no_items'; $issues[] = 'z2 ist vorhanden, aber shopping_item enthält keine zugehörigen Positionen.'; }
        elseif ($covered !== count($items) || $unassigned || $quantityProblems) { $state = 'positions'; }
        else $state = 'ok';
        if ($numbers && $unmatched) $issues[] = "$unmatched Quellposition(en) ohne Artikelzuordnung in z2; fehlende oder geänderte Katalogdaten sind ebenfalls möglich.";
        if ($quantityProblems) $issues[] = "$quantityProblems Artikelgruppe(n) mit abweichenden Positionsmengen oder Zeilenzahlen.";
        if ($unassigned) $issues[] = count($unassigned).' z2-Position(en) ohne passende Quellposition.';
        $unique = !in_array($state, ['ambiguous','invalid','orphan'], true);
        return ['id'=>(int)($head['id'] ?? max(array_column($items,'id'))), 'kind'=>$head ? 'session' : 'item',
            'sid'=>(string)($head['sessionid'] ?? $items[0]['session_identifier'] ?? ''),
            'head'=>$head, 'sessions'=>$sessions, 'items'=>$items, 'orders'=>$orders, 'groups'=>array_values($groups),
            'numbers'=>$numbers, 'identifiers'=>$identifiers, 'state'=>$state, 'issues'=>$issues,
            'covered'=>$unique ? $covered : 0, 'unassigned'=>$unassigned, 'ambiguous'=>$ambiguous];
    }
}
