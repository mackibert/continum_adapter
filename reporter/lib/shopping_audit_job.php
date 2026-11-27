<?php
declare(strict_types=1);

/** Private, session-bound result cache. Never stored below the document root. */
final class ShoppingAuditJob
{
    public const TTL = 7200;
    private function __construct(public readonly string $id, private string $path, private string $owner) {}

    private static function directory(): string
    {
        $dir=sys_get_temp_dir().'/dhs-shopping-audit-'.substr(hash('sha256',__DIR__),0,16);
        if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Privater Ergebniscache kann nicht angelegt werden.');
        if (is_link($dir) || !chmod($dir,0700)) throw new RuntimeException('Privater Ergebniscache ist nicht geschützt.');
        $real=realpath($dir);
        foreach ([dirname(__DIR__), $_SERVER['DOCUMENT_ROOT']??''] as $root) {
            if ($root!=='' && ($base=realpath($root))!==false && ($real===$base || str_starts_with($real,$base.DIRECTORY_SEPARATOR))) {
                throw new RuntimeException('Das PHP-Temp-Verzeichnis muss außerhalb des Webverzeichnisses liegen.');
            }
        }
        return $dir;
    }

    private static function encode(array $data): string
    {
        return json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Same-filesystem rename publishes either the previous or the complete new file. */
    private function writeAtomic(string $name, string $data): void
    {
        $tmp=$this->path.'/write-'.bin2hex(random_bytes(8));
        $handle=fopen($tmp,'x+b');
        if ($handle===false) throw new RuntimeException('Cache-Datei kann nicht angelegt werden.');
        try {
            if (!chmod($tmp,0600)) throw new RuntimeException('Cache-Datei kann nicht geschützt werden.');
            $offset=0;
            while ($offset<strlen($data)) {
                $n=fwrite($handle,substr($data,$offset));
                if ($n===false || $n===0) throw new RuntimeException('Cache-Datei konnte nicht vollständig geschrieben werden.');
                $offset+=$n;
            }
            if (!fflush($handle)) throw new RuntimeException('Cache-Datei konnte nicht gespeichert werden.');
            if (function_exists('fsync') && !fsync($handle)) throw new RuntimeException('Cache-Datei konnte nicht synchronisiert werden.');
            fclose($handle); $handle=null;
            if (!rename($tmp,$this->path.'/'.$name)) throw new RuntimeException('Cache-Datei konnte nicht veröffentlicht werden.');
        } finally {
            if (is_resource($handle)) fclose($handle);
            if (is_file($tmp)) unlink($tmp);
        }
    }

    private function readJson(string $name): array
    {
        $path=$this->path.'/'.$name;
        if (is_link($path) || !is_file($path)) throw new RuntimeException('Prüflauf unvollständig oder abgelaufen. Bitte neu starten.');
        $text=file_get_contents($path);
        if ($text===false) throw new RuntimeException('Prüflauf konnte nicht gelesen werden.');
        return json_decode($text,true,512,JSON_THROW_ON_ERROR);
    }

    private static function cleanup(string $dir): void
    {
        foreach (array_slice(glob($dir.'/*.job')?:[],0,100) as $path) {
            if (is_link($path) || !preg_match('/^[a-f0-9]{32}\.job$/D',basename($path))) continue;
            if (filemtime($path)>time()-self::TTL) continue;
            $lock=@fopen($path.'/lock','r+');
            if (!$lock) continue;
            try {
                if (!flock($lock,LOCK_EX|LOCK_NB)) continue;
                foreach (glob($path.'/*')?:[] as $file) if (is_file($file) || is_link($file)) @unlink($file);
                @rmdir($path);
            } finally { fclose($lock); }
        }
        // Remove expired files left by the previous cache implementation as well.
        foreach (glob($dir.'/*.sqlite')?:[] as $file) if (filemtime($file)<time()-self::TTL) @unlink($file);
    }

    public static function create(string $owner, array $counts): self
    {
        $dir=self::directory(); self::cleanup($dir);
        $id=bin2hex(random_bytes(16)); $path=$dir.'/'.$id.'.job';
        if (!mkdir($path,0700)) throw new RuntimeException('Ergebniscache kann nicht angelegt werden.');
        $job=new self($id,$path,$owner);
        $job->writeAtomic('lock','');
        $job->save(['owner'=>$owner,'created'=>time(),'chunks'=>0,'counts'=>$counts,'phase'=>'sessions','cursor'=>(int)$counts['max_session']+1,
            'cursor_time'=>$counts['until']??null,
            'scanned'=>0,'done'=>false,'coverage'=>false,'states'=>array_fill_keys(array_keys(ShoppingAudit::STATES),0),
            'sessions'=>0,'items'=>0,'covered'=>0,'entities'=>0,'notes'=>[], 'checked_at'=>date('d.m.Y H:i:s')]);
        return $job;
    }

    public static function open(string $id, string $owner): self
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('Ungültiger Prüflauf.');
        $path=self::directory().'/'.$id.'.job';
        if (!is_dir($path) || is_link($path)) throw new RuntimeException('Prüflauf abgelaufen oder nicht vorhanden. Bitte neu starten.');
        $job=new self($id,$path,$owner); $job->state();
        return $job;
    }

    public function state(): array
    {
        $s=$this->readJson('state.json');
        if (!hash_equals($this->owner,$s['owner']) || $s['created']<time()-self::TTL) throw new RuntimeException('Prüflauf abgelaufen oder für diese Anmeldung nicht verfügbar.');
        return $s;
    }

    private function save(array $state): void
    {
        $this->writeAtomic('state.json',self::encode($state));
    }

    /** Data and a compact search index are written before the commit marker (state). */
    private function commit(array $state,array $records): void
    {
        $chunk=$state['chunks']+1; $data=''; $index=[];
        foreach ($records as $entry) {
            $r=$entry['record']; $json=self::encode($r)."\n";
            $index[]=['kind'=>$r['kind'],'id'=>$r['id'],'state'=>$r['state'],'search'=>$entry['search'],
                'offset'=>strlen($data),'length'=>strlen($json)];
            $data.=$json;
        }
        $this->writeAtomic("$chunk.rows",$data);
        $this->writeAtomic("$chunk.index",self::encode($index));
        $state['chunks']=$chunk;
        $this->save($state);
    }

    private static function cacheRecord(array $r): array
    {
        $search=[$r['sid'],...$r['numbers'],...$r['identifiers']];
        foreach ($r['sessions'] as &$h) {
            foreach (['email','firstname','lastname'] as $key) $search[]=$h[$key]??'';
            foreach (['iban','bic'] as $key) if (!empty($h[$key])) $h[$key]='•••• '.substr((string)$h[$key],-4);
        }
        unset($h);
        foreach ($r['sessions'] as $h) if ((int)$h['id']===(int)($r['head']['id']??0)) $r['head']=$h;
        foreach ($r['items'] as $i) $search[]=$i['item_id']??'';
        // Raw bank fields in z2 are not required by this report.
        foreach ($r['orders'] as &$z) foreach (['konto','blz','bank','kontoinhaber'] as $key) unset($z[$key]);
        unset($z);
        foreach ($r['groups'] as &$g) foreach ($g['orders'] as &$z) foreach (['konto','blz','bank','kontoinhaber'] as $key) unset($z[$key]);
        unset($g,$z);
        foreach (['unassigned','ambiguous'] as $list) foreach ($r[$list] as &$z) foreach (['konto','blz','bank','kontoinhaber'] as $key) unset($z[$key]);
        unset($z);
        return ['record'=>$r,'search'=>mb_strtolower(implode(' ',$search))];
    }

    public static function forSession(string $owner,array $record): self
    {
        $times=array_column($record['sessions'],'timestamp');
        $counts=['since'=>min($times),'until'=>max($times),'sessions'=>count($record['sessions']),
            'items'=>count($record['items']),'z2'=>count($record['orders']),'max_session'=>0,'max_item'=>0,'scan_items'=>0,
            'include_orphans'=>false,'single_session'=>true];
        $job=self::create($owner,$counts); $state=$job->state();
        $state['done']=true; $state['coverage']=true; $state['entities']=1;
        $state['sessions']=$counts['sessions'];$state['items']=$counts['items'];$state['scanned']=$counts['sessions'];
        $state['covered']=$record['covered'];$state['states'][$record['state']]=1;
        $job->commit($state,[self::cacheRecord($record)]);
        return $job;
    }

    public function advance(ShoppingAudit $audit): array
    {
        $lock=fopen($this->path.'/lock','r+');
        if (!$lock) throw new RuntimeException('Prüflauf ist nicht mehr verfügbar.');
        if (!flock($lock,LOCK_EX|LOCK_NB)) { fclose($lock); throw new RuntimeException('Ein Prüfschritt läuft bereits. Bitte kurz warten und fortsetzen.'); }
        try {
            $s=$this->state();
            if ($s['done']) return $s;
            $recent=isset($s['counts']['since']);
            $batch=$recent && $s['phase']==='sessions'
                ? $audit->recentBatch($s['counts']['since'],$s['counts']['until'],$s['cursor_time'],(int)$s['cursor'],100)
                : $audit->batch($s['phase'],(int)$s['cursor'],100);
            if (!$batch['end'] && ($batch['scanned']<=0 || ($s['phase']==='sessions' && $recent
                ? ($batch['cursor_time']===$s['cursor_time'] && $batch['cursor']===$s['cursor'])
                : $batch['cursor'] >= $s['cursor']))) {
                throw new RuntimeException('Prüfung angehalten: Der Quellcursor kommt nicht voran.');
            }
            $records=[];
            foreach ($batch['rows'] as $r) {
                $records[]=self::cacheRecord($r);
                $s['entities']++; $s['sessions']+=count($r['sessions']); $s['items']+=count($r['items']);
                if ($r['kind']==='item' && !empty($s['counts']['count_orphans_during_scan'])) {
                    $s['counts']['orphan_items']+=count($r['items']);
                    $s['counts']['items']+=count($r['items']);
                }
                $s['covered']+=$r['covered']; $s['states'][$r['state']]++;
            }
            $s['scanned']+=$batch['scanned']; $s['cursor']=$batch['cursor'];
            if ($recent && $s['phase']==='sessions') $s['cursor_time']=$batch['cursor_time'];
            $s['notes']=array_values(array_unique([...$s['notes'],...$audit->notes]));
            if ($batch['end']) {
                if ($s['phase']==='sessions' && (!$recent || ($s['counts']['include_orphans']??isset($s['counts']['scan_items'])))) { $s['phase']='items'; $s['cursor']=(int)$s['counts']['max_item']+1; }
                else {
                    $s['done']=true;
                    $s['coverage']=$s['sessions']===(int)$s['counts']['sessions'] && $s['items']===(int)$s['counts']['items'];
                    if (!$s['coverage']) $s['notes'][]='Die erfassten Quellzeilen weichen vom Startbestand ab. Der Bestand kann sich während der Prüfung geändert haben; kein vollständiger Abdeckungsnachweis.';
                    $s['checked_at']=date('d.m.Y H:i:s');
                }
            }
            $this->commit($s,$records);
            return $this->state();
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    private function readRecord(int $chunk,array $entry): array
    {
        $file=fopen($this->path."/$chunk.rows",'rb');
        if (!$file) throw new RuntimeException('Ergebnisdatei fehlt.');
        try {
            if (fseek($file,$entry['offset'])!==0) throw new RuntimeException('Ergebnisposition nicht lesbar.');
            $json=stream_get_contents($file,$entry['length']);
            if ($json===false || strlen($json)!==$entry['length']) throw new RuntimeException('Ergebnisdatei unvollständig.');
            return json_decode($json,true,512,JSON_THROW_ON_ERROR);
        } finally { fclose($file); }
    }

    public function report(string $q, string $state, int $page): array
    {
        $s=$this->state();
        if (!$s['done']) throw new RuntimeException('Prüfung noch nicht abgeschlossen.');
        $s['matched']=0; $s['rows']=[]; $offset=(max(1,$page)-1)*50; $q=mb_strtolower($q);
        // Commit order is already session IDs descending, then orphan item IDs descending.
        // Only compact indexes are scanned; full records are read only for the visible page.
        for ($chunk=1;$chunk<=$s['chunks'];$chunk++) {
            foreach ($this->readJson("$chunk.index") as $entry) {
                if ($state==='issues' && in_array($entry['state'],['ok','open','empty'],true)) continue;
                if (isset(ShoppingAudit::STATES[$state]) && $entry['state']!==$state) continue;
                if ($q!=='' && !str_contains($entry['search'],$q)) continue;
                $n=$s['matched']++;
                if ($n>=$offset && count($s['rows'])<50) $s['rows'][]=$this->readRecord($chunk,$entry);
            }
        }
        return $s;
    }

    public function detail(string $kind,int $id): ?array
    {
        $s=$this->state();
        for ($chunk=1;$chunk<=$s['chunks'];$chunk++) {
            foreach ($this->readJson("$chunk.index") as $entry) {
                if ($entry['kind']===$kind && $entry['id']===$id) return $this->readRecord($chunk,$entry);
            }
        }
        return null;
    }

    public function reconcileStatus(): array
    {
        $audit=$this->state();
        if (is_file($this->path.'/reconcile.json')) return [...$this->readJson('reconcile.json'),'total'=>$audit['entities']];
        return
            ['total'=>$audit['entities'],'chunk'=>1,'offset'=>0,'processed'=>0,'created'=>0,'found'=>0,'missing'=>0,'review'=>0,'unknown'=>0,'done'=>false,'results'=>[]];
    }

    public function reconcileDetail(string $kind,int $id): ?array
    {
        $this->state();
        if (!in_array($kind,['session','item'],true) || $id<1) return null;
        $file='reconcile-'.$kind.'-'.$id.'.json';
        return is_file($this->path.'/'.$file)?$this->readJson($file):null;
    }

    public function reconcileStep(callable $process): array
    {
        $audit=$this->state();
        if (!$audit['done'] || !isset($audit['counts']['since'])) throw new RuntimeException('Zuerst die Zeitraumprüfung abschließen.');
        $lock=fopen($this->path.'/reconcile.lock','c+');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Abgleich läuft bereits.');
        try {
            $s=$this->reconcileStatus();
            if ($s['done']) return $s;
            while ($s['chunk']<=$audit['chunks']) {
                $index=$this->readJson($s['chunk'].'.index');
                if (!isset($index[$s['offset']])) {$s['chunk']++;$s['offset']=0;continue;}
                $entry=$index[$s['offset']];
                $record=$this->readRecord($s['chunk'],$entry);
                $result=$this->reconcileDetail($entry['kind'],(int)$entry['id']) ?? $process($record);
                $result['id']=$record['id'];$result['kind']=$record['kind'];
                $result['session']=$record['sid'];$result['checked_at']=date('c');
                $this->writeAtomic('reconcile-'.$entry['kind'].'-'.$entry['id'].'.json',self::encode($result));
                $s['processed']++;$s['offset']++;$s['created']+=(int)($result['created']??0);
                $s[$result['status']]++;
                $s['results'][]=$result;$s['results']=array_slice($s['results'],-50);
                $this->writeAtomic('reconcile.json',self::encode($s));
                return $s;
            }
            $s['done']=true;$this->writeAtomic('reconcile.json',self::encode($s));return $s;
        } finally {flock($lock,LOCK_UN);fclose($lock);}
    }

    public static function limitQueries(PDO $db): void
    {
        $version=(string)$db->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (stripos($version,'MariaDB')!==false) $db->exec('SET SESSION max_statement_time=3');
        else $db->exec('SET SESSION MAX_EXECUTION_TIME=3000');
    }
}
