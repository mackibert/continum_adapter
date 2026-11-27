<?php
declare(strict_types=1);

/** Latest receipt per expected z2 position. A receipt is not a direct BC inventory check. */
function orderTransferStates(PDO $db,array $identifiers): array
{
    if (!$identifiers) return [];
    $hasNull=in_array(null,$identifiers,true);
    $ids=array_values(array_unique(array_filter($identifiers,static fn($v)=>$v!==null)));
    $where=$ids?'z.identifikation IN ('.implode(',',array_fill(0,count($ids),'?')).')':'1=0';
    if ($hasNull) $where.=' OR z.identifikation IS NULL';
    $q=$db->prepare("SELECT z.identifikation,COUNT(*) AS total,
        SUM(CASE WHEN os.http_code>=200 AND os.http_code<300 THEN 1 ELSE 0 END) AS sent,
        SUM(CASE WHEN os.http_code>=300 OR os.status LIKE 'error%' OR os.status IN ('failed','failure') THEN 1 ELSE 0 END) AS errors,
        SUM(CASE WHEN os.status='aborted' THEN 1 ELSE 0 END) AS aborted,
        SUM(CASE WHEN os.id IS NULL OR os.status IN ('pending','queued','transmitting','running','retry') THEN 1 ELSE 0 END) AS pending,
        MAX(CASE WHEN os.http_code>=200 AND os.http_code<300 THEN os.updated_at END) AS transmit_date
        FROM z2 z LEFT JOIN orderstatus os ON os.id=(SELECT MAX(recent.id) FROM orderstatus recent WHERE recent.order_id=z.id)
        WHERE ($where) GROUP BY z.identifikation");
    $q->execute($ids);$out=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        foreach (['total','sent','errors','aborted','pending'] as $field) $row[$field]=(int)$row[$field];
        $row['status']=$row['total']>0 && $row['sent']===$row['total']?'sent':($row['sent']>0?'partial':($row['errors']>0?'error':($row['aborted']>0?'aborted':($row['pending']===$row['total']?'pending':'unknown'))));
        $row['http']=null; // A group's HTTP code must never be borrowed from one position.
        $row['other']=$row['total']-$row['sent']-$row['errors'];
        $row['label']=orderTransferLabel($row['status']).' · '.$row['sent'].'/'.$row['total'];
        $out[$row['identifikation']??'__null__']=$row;
    }
    return $out;
}
function orderTransferLabel(string $state): string
{
    return match($state) {'sent'=>'Vollständig bestätigt','partial'=>'Teilweise bestätigt','error'=>'Fehler','aborted'=>'Abgebrochen','pending'=>'Ausstehend',default=>'Unklar'};
}
function orderTransferBadge(array $state): string
{
    $tone=match($state['status']) {'sent'=>'success','partial','pending'=>'warning text-dark','error'=>'danger',default=>'secondary'};
    return '<span class="badge bg-'.$tone.'" title="Letzter Übertragungsnachweis je Position; keine direkte BC-Bestandsprüfung">'.htmlspecialchars($state['label'],ENT_QUOTES,'UTF-8').'</span>';
}
