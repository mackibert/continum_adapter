<?php
/** Bounded live search; separate field filters work with BC's OData restrictions. */
function bcContactSearch(string $q, string $field, callable $fetch): array {
    $fields=['id'=>['no'],'userid'=>['no','eMail'],'email'=>['eMail'],'firstname'=>['firstName'],'lastname'=>['surname'],'city'=>['city'],'zipcode'=>['postCode'],'all'=>['eMail','no','firstName','surname','name','city','postCode']];
    if (!isset($fields[$field]) || trim($q)==='') return ['ok'=>true,'records'=>[],'partial'=>false];
    $out=['ok'=>false,'records'=>[],'partial'=>false,'issues'=>[]]; $seen=[]; $started=microtime(true);
    $literal=str_replace("'","''",trim($q));
    foreach ($fields[$field] as $column) {
        if (microtime(true)-$started>12) { $out['partial']=true; $out['issues'][]='Zeitlimit erreicht; nicht alle Suchfelder wurden geprüft.'; break; }
        try {
            $rows=$fetch("contains($column,'$literal')");
            $out['ok']=true;
            foreach ($rows as $row) {
                $key=(string)($row['no']??json_encode($row));
                if (isset($seen[$key])) continue;
                $seen[$key]=true; $out['records'][]=$row;
                if (count($out['records'])>=25) { $out['partial']=true; $out['issues'][]='Anzeigelimit von 25 Treffern erreicht.'; return $out; }
            }
            if (count($rows)>=25) { $out['partial']=true; $out['issues'][]='Trefferlimit für Suchfeld '.$column.' erreicht.'; }
        } catch (Throwable $e) {
            $out['partial']=true;
            $reason='Abfrage fehlgeschlagen';
            if (preg_match('/^HTTP ([0-9]{3}):/', $e->getMessage(), $match)) $reason='HTTP '.$match[1];
            elseif (stripos($e->getMessage(),'timed out')!==false) $reason='Zeitüberschreitung';
            elseif (str_starts_with($e->getMessage(),'cURL:')) $reason='Verbindungsfehler';
            $out['issues'][]=$column.': '.$reason;
        }
    }
    return $out;
}
function bcContactLiveSearch(string $q, string $field): array {
    try {
        $config=bcmlConfig(['timeout'=>8]); $token=bcmlToken($config);
        return bcContactSearch($q,$field,static function($filter) use ($config,$token) {
            $url=rtrim($config['read_base'],'/').'/contacts?'.http_build_query(['$filter'=>$filter,'$top'=>25]);
            return bcmlHttpGetValue($url,$token,$config['timeouts']);
        });
    } catch (Throwable $e) { return ['ok'=>false,'records'=>[],'partial'=>true]; }
}
