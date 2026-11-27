<?php
declare(strict_types=1);
function shoppingLinksRange(string $from,string $to): array {
    $zone=new DateTimeZone('Europe/Berlin');
    foreach ([$from,$to] as $value) {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,$zone);
        if (!$date || $date->format('Y-m-d\TH:i')!==$value) throw new InvalidArgumentException('Ungültiger Zeitraum.');
    }
    if ($from>$to) throw new InvalidArgumentException('Von liegt nach Bis.');
    return [str_replace('T',' ',$from).':00',str_replace('T',' ',$to).':59'];
}
function shoppingLinksQuery(PDO $db,string $sql,array $params): array {
    $q=$db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function shoppingLinksPage(PDO $db,string $side,string $since,string $until,string $cursorTime,int $cursorId): array {
    if (!in_array($side,['sessions','orders'],true)) throw new InvalidArgumentException('Ungültige Liste.');
    $table=$side==='sessions'?'shoppingsession':'z2';
    $columns=$side==='sessions'?'id,sessionid,ordernumber,email,`timestamp`':'id,identifikation,email,`timestamp`,medium,mediumcodierung,anzahlprivate,betrag';
    $rows=shoppingLinksQuery($db,"SELECT $columns FROM `$table` WHERE `timestamp`>=? AND `timestamp`<=? AND (`timestamp`<? OR (`timestamp`=? AND id<?)) ORDER BY `timestamp` DESC,id DESC LIMIT 100",[$since,$until,$cursorTime,$cursorTime,$cursorId]);
    $items=[];$linked=[];$heads=[];
    if ($side==='sessions' && $rows) {
        $sids=array_values(array_unique(array_filter(array_column($rows,'sessionid'),fn($v)=>trim((string)$v)!=='')));
        if ($sids) {
            $ph=implode(',',array_fill(0,count($sids),'?'));
            $heads=shoppingLinksQuery($db,"SELECT id,sessionid,ordernumber,email,`timestamp` FROM shoppingsession WHERE sessionid IN ($ph) AND BINARY sessionid IN ($ph) ORDER BY id",[...$sids,...$sids]);
            $items=shoppingLinksQuery($db,"SELECT id,session_identifier,item_id,amount FROM shopping_item WHERE session_identifier IN ($ph) AND BINARY session_identifier IN ($ph) ORDER BY id",[...$sids,...$sids]);
        }
        $ids=[];
        foreach (array_merge($rows,$heads) as $row) {
            $n=(string)$row['ordernumber'];
            if (preg_match('/^[1-9][0-9]*$/D',$n)) foreach ([$n,'B2020-'.$n,'E2020-'.$n,'V2020-'.$n] as $id) $ids[$id]=true;
        }
        if ($ids) {
            $keys=array_keys($ids);$ph=implode(',',array_fill(0,count($keys),'?'));
            // Include matching orders outside the date window; never mislabel them as lost.
            $linked=shoppingLinksQuery($db,"SELECT id,identifikation,email,`timestamp`,medium,mediumcodierung,anzahlprivate,betrag FROM z2 WHERE identifikation IN ($ph) ORDER BY id",$keys);
        }
    }
    if ($side==='orders' && $rows) {
        $keys=array_values(array_unique(array_filter(array_column($rows,'identifikation'),fn($v)=>trim((string)$v)!=='')));
        if ($keys) {
            $ph=implode(',',array_fill(0,count($keys),'?'));
            $linked=shoppingLinksQuery($db,"SELECT id,identifikation,email,`timestamp`,medium,mediumcodierung,anzahlprivate,betrag FROM z2 WHERE identifikation IN ($ph) ORDER BY id",$keys);
        }
    }
    $last=$rows?end($rows):null;
    return ['rows'=>$rows,'heads'=>$heads,'items'=>$items,'linked'=>$linked,'done'=>count($rows)<100,
        'cursor_time'=>$last['timestamp']??$cursorTime,'cursor_id'=>$last?(int)$last['id']:$cursorId];
}
