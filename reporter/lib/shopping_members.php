<?php
declare(strict_types=1);

function shoppingCatalogTables(array $membership): array
{
    return $membership['state']==='ba'?['item','item_ap']:['item'];
}

/** Resolve membership, not the website that originally submitted the order. */
function shoppingMembers(PDO $db, array $heads, string $userTable = 'user', string $baTable = 'ba'): array
{
    if (!in_array($userTable, ['user', 'z2x_ref_user'], true)
        || !in_array($baTable, ['ba', 'z2x_ref_ba'], true)) {
        throw new InvalidArgumentException('Ungültige Mitglieds-Referenztabelle.');
    }
    $emails=[];
    foreach ($heads as $h) {
        $email=mb_strtolower(trim((string)($h['email']??'')));
        if ($email!=='') $emails[$email]=true;
    }
    $members=[]; $unresolved=[];
    foreach (array_chunk(array_keys($emails),200) as $batch) {
        $s=$db->prepare("SELECT id,email FROM `$userTable` WHERE email IN (".implode(',',array_fill(0,count($batch),'?')).')');
        $s->execute($batch);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $email=mb_strtolower(trim((string)$r['email']));
            $id=trim((string)$r['id']);
            if (!isset($emails[$email])) continue;
            if (preg_match('/^[1-9][0-9]*$/D',$id)) $members[$email][$id]=true;
            else $unresolved[$email]=true;
        }
    }
    $ids=[];
    foreach ($members as $numbers) foreach ($numbers as $id=>$_) $ids[(string)$id]=true;
    $ba=[];
    foreach (array_chunk(array_keys($ids),200) as $batch) {
        $s=$db->prepare("SELECT memberid FROM `$baTable` WHERE memberid IN (".implode(',',array_fill(0,count($batch),'?')).')');
        $s->execute($batch);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) $ba[trim((string)$id)]=true;
    }
    $out=[];
    foreach ($emails as $email=>$_) {
        $numbers=array_map('strval',array_keys($members[$email]??[]));
        sort($numbers,SORT_STRING);
        $matches=array_values(array_filter($numbers,static fn($id)=>isset($ba[$id])));
        $out[$email]=['state'=>$matches?'ba':(count($numbers)===1 && !isset($unresolved[$email])?'member':'unknown'),
            'member_ids'=>$numbers,'ba_member_ids'=>$matches];
    }
    return $out;
}

function shoppingMemberGroup(array $heads,array $members): array
{
    $states=[]; $ids=[]; $ba=[];
    foreach ($heads as $h) {
        $m=$members[mb_strtolower(trim((string)($h['email']??'')))]??['state'=>'unknown','member_ids'=>[],'ba_member_ids'=>[]];
        $states[]=$m['state'];
        $ids=[...$ids,...$m['member_ids']]; $ba=[...$ba,...$m['ba_member_ids']];
    }
    $ids=array_values(array_unique($ids)); $ba=array_values(array_unique($ba));
    sort($ids,SORT_STRING); sort($ba,SORT_STRING);
    return ['state'=>$ba?'ba':($states && !in_array('unknown',$states,true) && count($ids)===1?'member':'unknown'),
        'member_ids'=>$ids,'ba_member_ids'=>$ba];
}
