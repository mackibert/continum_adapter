<?php
declare(strict_types=1);
require_once __DIR__.'/../mailer_status.php';

function orderMailMatch(array $order,array $mail): ?string
{
    $text=html_entity_decode(strip_tags((string)$mail['subject'].' '.(string)$mail['content']),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $ident=(string)$order['identifikation'];
    if (preg_match('/(?<![a-z0-9-])'.preg_quote($ident,'/').'(?![a-z0-9-])/iu',$text)) return 'reference';
    // A different explicit order number must not become an address/time match.
    if (preg_match('/(?<![a-z0-9])[a-z]2020-[0-9]+/iu',$text)) return null;
    $email=mb_strtolower(trim((string)$mail['address']));
    if ($email==='' || !in_array($email,array_map(static fn($v)=>mb_strtolower(trim((string)$v)),$order['emails']),true)) return null;
    $time=strtotime((string)$mail['timestamp']);
    if ($time===false) return null;
    foreach ($order['times'] as $date) {
        $dateTime=strtotime((string)$date);
        if ($dateTime!==false && abs($time-$dateTime)<=86400) return 'possible';
    }
    return null;
}

function orderMailStatus(?string $response): string
{
    $trace=mailerSmtpTrace($response);
    $states=array_column($trace,'status');
    if (in_array('failed',$states,true)) return 'SMTP-Fehler (mindestens ein Empfänger)';
    if (!$states || in_array('unknown',$states,true)) return 'SMTP-Annahme unklar';
    return 'SMTP angenommen; Zustellung unbekannt';
}

function orderMailsCompare(PDO $db,array $filter,int $page): array
{
    $where=["identifikation IS NOT NULL","TRIM(identifikation)<>''"]; $args=[];
    if ($filter['q']!=='') {
        $term='%'.strtr($filter['q'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $where[]="(identifikation LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!')";
        $args[]=$term; $args[]=$term;
    }
    if ($filter['from']!=='') { $where[]='`timestamp`>=?'; $args[]=$filter['from'].' 00:00:00'; }
    if ($filter['to']!=='') {
        $where[]='`timestamp`<?';
        $args[]=(new DateTimeImmutable($filter['to']))->modify('+1 day')->format('Y-m-d').' 00:00:00';
    }
    $where=implode(' AND ',$where);
    $s=$db->prepare('SELECT COUNT(DISTINCT identifikation) FROM z2 WHERE '.$where);
    $s->execute($args); $total=(int)$s->fetchColumn();
    $pages=max(1,(int)ceil($total/25)); $page=max(1,min($page,$pages));
    $s=$db->prepare('SELECT identifikation,MAX(id) newest FROM z2 WHERE '.$where
        .' GROUP BY identifikation ORDER BY newest DESC LIMIT 25 OFFSET '.(($page-1)*25));
    $s->execute($args); $heads=$s->fetchAll(PDO::FETCH_ASSOC); $rows=[];
    foreach ($heads as $head) {
        // Once selected, include every position, not just positions inside the filter.
        $s=$db->prepare('SELECT id,email,`timestamp` FROM z2 WHERE identifikation=? ORDER BY id');
        $s->execute([$head['identifikation']]); $positions=$s->fetchAll(PDO::FETCH_ASSOC);
        $order=['identifikation'=>$head['identifikation'],'id'=>$positions[0]['id'],
            'positions'=>count($positions),'emails'=>array_values(array_unique(array_column($positions,'email'))),
            'times'=>array_values(array_unique(array_column($positions,'timestamp')))];
        $conditions=["subject LIKE ? ESCAPE '!'","content LIKE ? ESCAPE '!'"];
        $term='%'.strtr($head['identifikation'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $params=[$term,$term];
        foreach ($order['emails'] as $email) {
            if (trim((string)$email)==='') continue;
            foreach ($order['times'] as $date) {
                if (trim((string)$date)==='') continue;
                $time=new DateTimeImmutable($date);
                $conditions[]='(address=? AND `timestamp`>=? AND `timestamp`<=?)';
                array_push($params,$email,$time->modify('-24 hours')->format('Y-m-d H:i:s'),$time->modify('+24 hours')->format('Y-m-d H:i:s'));
            }
        }
        $s=$db->prepare("SELECT id,`timestamp`,address,subject,content,smtp_response FROM mailer WHERE LOWER(subject) LIKE '%bestell%' AND ("
            .implode(' OR ',$conditions).') ORDER BY id DESC LIMIT 201');
        $s->execute($params); $candidates=$s->fetchAll(PDO::FETCH_ASSOC);
        $order['truncated']=count($candidates)>200; $order['matches']=[];
        foreach (array_slice($candidates,0,200) as $mail) {
            $match=orderMailMatch($order,$mail);
            if ($match===null) continue;
            $order['matches'][]=['id'=>$mail['id'],'timestamp'=>$mail['timestamp'],'address'=>$mail['address'],
                'subject'=>$mail['subject'],'match'=>$match,'smtp'=>orderMailStatus($mail['smtp_response']??null),
                'same_email'=>in_array(mb_strtolower(trim((string)$mail['address'])),
                    array_map(static fn($v)=>mb_strtolower(trim((string)$v)),$order['emails']),true)];
        }
        $rows[]=$order;
    }
    return ['rows'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages];
}

function orderMailsFilter(array $input): array
{
    $out=[];
    foreach (['q','from','to'] as $key) {
        if (isset($input[$key]) && !is_string($input[$key])) throw new InvalidArgumentException('Ungültiger Suchfilter.');
        $out[$key]=trim($input[$key]??'');
    }
    if (mb_strlen($out['q'])>255) throw new InvalidArgumentException('Die Suche darf höchstens 255 Zeichen enthalten.');
    foreach (['from','to'] as $key) {
        if ($out[$key]==='') continue;
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$out[$key]);
        if (!$date || $date->format('Y-m-d')!==$out[$key] || $out[$key]<'1000-01-01') {
            throw new InvalidArgumentException('Bitte ein gültiges Datum angeben.');
        }
    }
    if ($out['from']!=='' && $out['to']!=='' && $out['from']>$out['to']) throw new InvalidArgumentException('Das Von-Datum liegt nach dem Bis-Datum.');
    return $out;
}

function orderMailsWhere(array $filter): array
{
    $where=["LOWER(subject) LIKE '%bestell%'"]; $args=[];
    if ($filter['q']!=='') {
        $term='%'.strtr($filter['q'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $where[]="(address LIKE ? ESCAPE '!' OR subject LIKE ? ESCAPE '!' OR content LIKE ? ESCAPE '!')";
        array_push($args,$term,$term,$term);
    }
    if ($filter['from']!=='') { $where[]='`timestamp` >= ?'; $args[]=$filter['from'].' 00:00:00'; }
    if ($filter['to']!=='') {
        $where[]='`timestamp` < ?';
        $args[]=(new DateTimeImmutable($filter['to']))->modify('+1 day')->format('Y-m-d').' 00:00:00';
    }
    return [implode(' AND ',$where),$args];
}

function orderMailsList(PDO $db,array $filter,int $page): array
{
    [$where,$args]=orderMailsWhere($filter);
    $count=$db->prepare('SELECT COUNT(*) FROM mailer WHERE '.$where);
    $count->execute($args); $total=(int)$count->fetchColumn();
    $pages=max(1,(int)ceil($total/50)); $page=max(1,min($page,$pages)); $offset=($page-1)*50;
    $query=$db->prepare('SELECT id,`timestamp`,address,subject FROM mailer WHERE '.$where.' ORDER BY id DESC LIMIT 50 OFFSET '.$offset);
    $query->execute($args);
    return ['rows'=>$query->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'pages'=>$pages];
}

function orderMailsGet(PDO $db,int $id): ?array
{
    $query=$db->prepare("SELECT id,`timestamp`,address,subject,content,smtp_response FROM mailer WHERE id=? AND LOWER(subject) LIKE '%bestell%'");
    $query->execute([$id]);
    return $query->fetch(PDO::FETCH_ASSOC)?:null;
}

function orderMailDocument(string $content): string
{
    // CSP blocks external resources; the embedding iframe must also be sandboxed.
    return '<!doctype html><html><head><meta charset="UTF-8">'
        .'<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:; base-uri \'none\'; form-action \'none\'">'
        .'</head><body>'.$content.'</body></html>';
}
