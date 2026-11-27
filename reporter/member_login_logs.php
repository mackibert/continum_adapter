<?php
declare(strict_types=1);
/** Bounded, read-only access to the configured diagnostic files. */
function memberLoginLogs(string $root, string $email): array {
    $email=strtolower(trim($email));
    if ($root==='' || !filter_var($email,FILTER_VALIDATE_EMAIL)) return [];
    $directory=preg_match('/^[a-z0-9][a-z0-9._+@-]{0,253}$/D',$email)?$email:'unknown-'.substr(hash('sha256',$email),0,20);
    $base=realpath($root);
    if ($base===false) return [];
    $folder=$base.'/'.$directory;
    if (is_link($folder) || !is_dir($folder)) return [];
    $files=glob($folder.'/login-????-??-??.jsonl')?:[];
    rsort($files,SORT_STRING);
    $entries=[];
    foreach (array_slice($files,0,7) as $file) {
        if (is_link($file) || !is_readable($file)) continue;
        $handle=@fopen($file,'rb');
        if (!$handle) continue;
        $size=fstat($handle)['size']??0;
        if ($size>262144) { fseek($handle,-262144,SEEK_END); fgets($handle); }
        $text=stream_get_contents($handle,262144); fclose($handle);
        foreach (array_reverse(explode("\n",$text?:'')) as $line) {
            $row=json_decode($line,true);
            if (!is_array($row) || !is_string($row['step']??null)) continue;
            $safe=[];
            foreach (['time','attempt','component','step'] as $key) $safe[$key]=is_scalar($row[$key]??null)?substr((string)$row[$key],0,160):'';
            $safe['data']=[];
            // Never render arbitrary content or historical secrets from log files.
            foreach (['status','content_type','challenge','route','exception','token_present','profile_present','session_started','shop_sid_present','allowed','found','ok','response_kind','error_category','bytes','method'] as $key) {
                if (is_scalar($row['data'][$key]??null)) $safe['data'][$key]=is_string($row['data'][$key])?substr($row['data'][$key],0,160):$row['data'][$key];
            }
            $entries[]=$safe;
            if (count($entries)>=200) return $entries;
        }
    }
    return $entries;
}

/** Read bounded Java-adapter login audit events for one member. */
function memberLoginAuditEntries(PDO $db, string $email): array {
    $email=strtolower(trim(explode('___',$email,2)[0]));
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) return [];
    try {
        $stmt=$db->prepare("SELECT ts, action FROM useraction WHERE email=:email AND action LIKE '(Login)%' ORDER BY ts DESC LIMIT 200");
        $stmt->execute([':email'=>$email]);
        $entries=[];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $entries[]=[
                'time'=>is_scalar($row['ts']??null)?substr((string)$row['ts'],0,160):'',
                'attempt'=>'',
                'component'=>'Java-Adapter',
                'step'=>is_scalar($row['action']??null)?substr((string)$row['action'],0,160):'Loginereignis',
                'data'=>[],
            ];
        }
        return $entries;
    } catch (Throwable) {
        return [];
    }
}
