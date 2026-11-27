<?php
declare(strict_types=1);
namespace Dhs\Rest;

/** Bounded local telemetry. No request bodies, identifiers, URLs or credentials are retained. */
final class Monitoring {
    private const LIMIT = 8388608;
    public function __construct(private string $directory) {}
    public static function directory(): string {
        $configured=function_exists('env') ? \env('REST_MONITOR_DIR','') : '';
        return $configured!=='' ? $configured : sys_get_temp_dir().'/dhs-rest-monitor-'.substr(hash('sha256',dirname(__DIR__,2)),0,16);
    }
    private function lock(int $mode) {
        if (!is_dir($this->directory) && !@mkdir($this->directory,0700,true) && !is_dir($this->directory)) throw new \RuntimeException('Monitoring directory unavailable');
        $real=realpath($this->directory);
        $web=realpath($_SERVER['DOCUMENT_ROOT']??'');
        if ($real===false || ($web && ($real===$web || str_starts_with($real,$web.DIRECTORY_SEPARATOR)))) throw new \RuntimeException('Monitoring directory must be outside the document root');
        if (is_link($this->directory) || (fileperms($real)&0007)!==0) throw new \RuntimeException('Monitoring directory permissions must exclude other users');
        $f=@fopen($this->directory.'/journal.lock','c');
        if (!$f || !flock($f,$mode)) throw new \RuntimeException('Monitoring lock unavailable');
        @chmod($this->directory.'/journal.lock',0600);
        return $f;
    }
    public function record(Request $r,Response $response,float $milliseconds,string $base='/rest'): void {
        try {
            $path=substr($r->path,strlen(rtrim($base,'/')));
            $match=class_exists(Application::class,false)?Application::match($r->method,$path):null;
            $route=$match[0]??'UNMAPPED';
            if ($path==='/health' && $r->method==='GET') $route='GET /health';
            $kind=self::kind($route);
            $outcome=$response->status>=400 ? 'failure' : 'success';
            // Redirect-login failures retain HTTP 308 for compatibility, but are not successful logins.
            if ($response->monitorOutcome!==null) $outcome=$response->monitorOutcome;
            $event=['at'=>microtime(true),'id'=>bin2hex(random_bytes(8)),'route'=>$route,'kind'=>$kind,
                'status'=>$response->status,'outcome'=>$outcome,'ms'=>round(max(0,$milliseconds),2)];
            $reference=is_array($response->body)?($response->body['reference']??null):null;
            if (is_string($reference) && preg_match('/^[a-f0-9]{16}$/D',$reference)) $event['reference']=$reference;
            $this->append($event);
        } catch (\Throwable $e) {
            // Telemetry must never turn a committed login/order into an API failure.
            error_log('DHS REST monitoring write unavailable ['.get_class($e).']');
        }
    }
    public static function kind(string $route): string {
        if (in_array($route,['POST /users/login','GET /users/login','POST /ba/login','GET /users/login/ott'],true)) return 'login';
        if ($route==='POST /users/logout') return 'logout';
        if (str_contains($route,'/password') || str_contains($route,'requestPasswordReset')) return 'password';
        if (str_contains($route,'/shoppingsession')) return 'shop';
        if (str_ends_with($route,'/complete')) return 'checkout';
        if (str_contains($route,'/basket')) return 'basket';
        if (str_contains($route,'/consultation')) return 'consultation';
        if ($route==='GET /health') return 'health';
        return 'access';
    }
    private function append(array $event): void {
        $lock=$this->lock(LOCK_EX);
        try {
            $file=$this->directory.'/events.jsonl'; $old=$this->directory.'/previous.jsonl';
            $clean=$this->directory.'/cleaned';
            // Remove expired entries hourly, even on quiet installations when the monitor is read.
            $this->prune($file,$old,$clean);
            clearstatcache(true,$file);
            if (is_file($file) && filesize($file)>=self::LIMIT) {
                if (is_file($old) && !unlink($old)) throw new \RuntimeException('Cannot rotate monitoring');
                if (!rename($file,$old)) throw new \RuntimeException('Cannot rotate monitoring');
                file_put_contents($this->directory.'/rotated',(string)time());
            }
            $line=json_encode($event,JSON_THROW_ON_ERROR)."\n";
            if (file_put_contents($file,$line,FILE_APPEND)!==strlen($line)) throw new \RuntimeException('Cannot write monitoring');
            @chmod($file,0600);
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }
    private function prune(string $file,string $old,string $clean): void {
        if (is_file($clean) && filemtime($clean)>time()-3600) return;
        foreach ([$old,$file] as $path) {
            if (!is_file($path)) continue;
            $lines=explode("\n",(string)file_get_contents($path));
            $kept=[];
            foreach ($lines as $line) {
                $row=json_decode($line,true);
                if (is_array($row) && ($row['at']??0)>=time()-86400) $kept[]=$line;
            }
            $data=$kept?implode("\n",$kept)."\n":'';
            if (file_put_contents($path,$data)!==strlen($data)) throw new \RuntimeException('Cannot prune monitoring');
        }
        touch($clean);
    }
    public function snapshot(int $window=3600,string $kind='',string $outcome='',string $route=''): array {
        $window=in_array($window,[900,3600,21600,86400],true)?$window:3600;
        $lock=$this->lock(LOCK_EX);
        try {
            $this->prune($this->directory.'/events.jsonl',$this->directory.'/previous.jsonl',$this->directory.'/cleaned');
            $raw='';
            foreach (['previous.jsonl','events.jsonl'] as $name) if (is_file($this->directory.'/'.$name)) $raw.=(string)file_get_contents($this->directory.'/'.$name);
            $rotated=is_file($this->directory.'/rotated')?(int)file_get_contents($this->directory.'/rotated'):0;
        } finally { flock($lock,LOCK_UN); fclose($lock); }
        $now=microtime(true); $start=$now-$window; $rows=[]; $first=null; $latest=null; $health=null;
        $rows=(static function() use ($raw,$now,$start,$kind,$outcome,$route,&$first,&$latest,&$health): \Generator {
            $offset=0;
            while (($end=strpos($raw,"\n",$offset))!==false) {
                $row=json_decode(substr($raw,$offset,$end-$offset),true); $offset=$end+1;
                if (!is_array($row) || !isset($row['at'],$row['id'],$row['kind'],$row['route'],$row['status'],$row['outcome'],$row['ms'])) continue;
                if ($row['at']<$now-86400 || $row['at']>$now+5) continue;
                $first=$first===null?$row['at']:min($first,$row['at']);
                if ($row['kind']==='health') { $health=$health===null?$row['at']:max($health,$row['at']); continue; }
                $latest=$latest===null?$row['at']:max($latest,$row['at']);
                if ($row['at']<$start || ($kind!=='' && $row['kind']!==$kind) || ($outcome!=='' && $row['outcome']!==$outcome) || ($route!=='' && $row['route']!==$route)) continue;
                yield $row;
            }
        })();
        $buckets=array_fill(0,30,['requests'=>0,'failures'=>0,'server_errors'=>0,'total_ms'=>0]);
        $durations=[]; $routes=[]; $activities=[]; $statuses=[]; $failures=0; $serverErrors=0; $slow=0;
        $n=0; $events=new \SplPriorityQueue();
        foreach ($rows as $row) {
            $n++; $events->insert($row,-$row['at']); if ($events->count()>100) $events->extract();
            $bad=$row['outcome']==='failure'; $server=$row['status']>=500;
            $failures+=(int)$bad; $serverErrors+=(int)$server; $slow+=(int)($row['ms']>=1000); $durations[]=$row['ms'];
            $i=min(29,max(0,(int)floor(($row['at']-$start)/($window/30))));
            $buckets[$i]['requests']++; $buckets[$i]['failures']+=(int)$bad; $buckets[$i]['server_errors']+=(int)$server; $buckets[$i]['total_ms']+=$row['ms'];
            $key=$row['route'];
            $routes[$key]??=['route'=>$key,'requests'=>0,'failures'=>0,'server_errors'=>0,'durations'=>[],'last_at'=>0];
            $routes[$key]['requests']++; $routes[$key]['failures']+=(int)$bad; $routes[$key]['server_errors']+=(int)$server;
            $routes[$key]['durations'][]=$row['ms']; $routes[$key]['last_at']=$row['at'];
            $activities[$row['kind']]??=['requests'=>0,'success'=>0,'failure'=>0];
            $activities[$row['kind']]['requests']++; $activities[$row['kind']][$row['outcome']]++;
            $statuses[$row['status']]=($statuses[$row['status']]??0)+1;
        }
        foreach ($routes as &$item) { $item['p95_ms']=self::percentile($item['durations'],.95); $item['avg_ms']=round(array_sum($item['durations'])/count($item['durations']),2); unset($item['durations']); } unset($item);
        uasort($routes,static fn($a,$b)=>$b['requests']<=>$a['requests']);
        foreach ($buckets as $i=>&$bucket) { $bucket['at']=$start+$i*$window/30; $bucket['avg_ms']=$bucket['requests']?round($bucket['total_ms']/$bucket['requests'],2):null; unset($bucket['total_ms']); } unset($bucket);
        $recent=iterator_to_array($events,false); usort($recent,static fn($a,$b)=>$b['at']<=>$a['at']);
        return ['at'=>$now,'window'=>$window,'first_at'=>$first,'last_at'=>$latest,'last_health_at'=>$health,'capacity_limited'=>$rotated>=$start,
            'summary'=>['requests'=>$n,'failures'=>$failures,'server_errors'=>$serverErrors,'failure_pct'=>$n?round(100*$failures/$n,2):null,
                'requests_per_min'=>round($n/($window/60),2),'p50_ms'=>self::percentile($durations,.50),'p95_ms'=>self::percentile($durations,.95),
                'p99_ms'=>self::percentile($durations,.99),'max_ms'=>$n?max($durations):null,'slow'=>$slow],
            'activities'=>$activities,'statuses'=>$statuses,'series'=>$buckets,'routes'=>array_values($routes),'events'=>$recent];
    }
    private static function percentile(array $values,float $p): ?float {
        if (!$values) return null;
        sort($values,SORT_NUMERIC);
        return (float)$values[max(0,(int)ceil(count($values)*$p)-1)];
    }
    public static function state(\PDO $db): array {
        $queries=[
            'valid_sessions'=>['SELECT COUNT(*) FROM adapter_sessions WHERE revoked_at IS NULL AND expires_at > ?', [time()]],
            'session_subjects'=>['SELECT COUNT(DISTINCT subject) FROM adapter_sessions WHERE revoked_at IS NULL AND expires_at > ?', [time()]],
            'shop_sessions_total'=>['SELECT COUNT(*) FROM shoppingsession',[]],
            'completed_orders_24h'=>['SELECT COUNT(*) FROM adapter_order_receipts WHERE created_at >= ?', [time()-86400]],
            'mail_pending'=>['SELECT COUNT(*) FROM adapter_outbox WHERE sent_at IS NULL',[]],
            'mail_exhausted'=>['SELECT COUNT(*) FROM adapter_outbox WHERE sent_at IS NULL AND attempts >= 10',[]],
            'mail_oldest_at'=>['SELECT MIN(created_at) FROM adapter_outbox WHERE sent_at IS NULL',[]],
        ];
        $values=[]; $unavailable=[];
        foreach ($queries as $name=>[$sql,$args]) {
            try { $q=$db->prepare($sql); $q->execute($args); $v=$q->fetchColumn(); $values[$name]=$v===null?null:(int)$v; }
            catch (\Throwable $e) { $values[$name]=null; $unavailable[]=$name; }
        }
        return ['at'=>time(),'values'=>$values,'unavailable'=>$unavailable];
    }
}
