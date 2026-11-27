<?php
declare(strict_types=1);
require_once __DIR__.'/order_transfer_status.php';
require_once __DIR__.'/shopping_recovery_runtime.php';

/** One explicit order per request, using the ordinary sync lock and bounded runtime. */
function orderTransferExecute(PDO $db,string $ident,?callable $send=null): array
{
    if (trim($ident)==='' || strlen($ident)>255) throw new RuntimeException('Ungültige Bestellkennung.');
    $snapshot=static function() use($db,$ident): array {
        $q=$db->prepare('SELECT z.id AS position_id,os.id,os.http_code,os.status,os.updated_at FROM z2 z LEFT JOIN orderstatus os ON os.id=(SELECT MAX(s.id) FROM orderstatus s WHERE s.order_id=z.id) WHERE z.identifikation=? ORDER BY z.id');
        $q->execute([$ident]);return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    $before=$snapshot();
    if (!$before) throw new RuntimeException('Bestellung nicht vorhanden.');
    ($send??static fn(array $row)=>ShoppingRecoveryRuntime::sendBc($row,true))(['identifikation'=>$ident]);
    $after=$snapshot(); $fresh=0;
    $old=[];foreach($before as $row) $old[(string)$row['position_id']]=$row;
    foreach($after as $row) if (isset($old[(string)$row['position_id']]) && $row!==$old[(string)$row['position_id']]) $fresh++;
    $state=orderTransferStates($db,[$ident])[$ident]??null;
    $ok=$state && $state['status']==='sent' && count($before)===count($after) && $fresh===count($before);
    return ['ok'=>(bool)$ok,'count'=>count($before),'summary'=>$state,
        'output'=>$ok?'Alle Positionen für diesen Lauf bestätigt.':'Ergebnis nicht vollständig neu bestätigt. Verlauf prüfen; nicht automatisch erneut senden.'];
}
