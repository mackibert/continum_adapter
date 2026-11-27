<?php
declare(strict_types=1);

/** Old bookmarks resolve to one canonical workflow; stale mutation forms never execute. */
function ordersLegacyTarget(string $page,array $query): string
{
    $value=static fn(string $key): string=>is_string($query[$key]??null)?mb_substr(trim($query[$key]),0,255):'';
    if ($page==='base_data') {
        if ($value('session')!=='') return 'shopping_abgleich.php?'.http_build_query(['session'=>$value('session')]);
        if ($value('email')!=='') return 'bestellungen.php?'.http_build_query(['q'=>$value('email')]);
        return 'shopping_abgleich.php?'.http_build_query(array_filter(['new'=>'1','q'=>$value('q'),'state'=>$value('view')==='problems'?'issues':'']));
    }
    if ($page==='deepdive' && ctype_digit($value('q'))) return 'bestellungen.php?'.http_build_query(['action'=>'view','id'=>$value('q')]);
    return 'bestellungen.php?'.http_build_query(array_filter(['q'=>$value('q')]));
}
function ordersLegacyRedirect(string $page): never
{
    if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET' || isset($_GET['action'])) {
        http_response_code(410);header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error'=>'Diese alte Aktion wurde abgelöst. Bitte Bestellungen oder Prüfung & Reparatur öffnen.']);exit;
    }
    header('Cache-Control: no-store');header('Location: '.ordersLegacyTarget($page,$_GET),true,302);exit;
}
