<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/bootstrap.php';
use Dhs\Rest\Store;

try {
    $command=$argv[1]??'help';
    if ($command==='help') {
        echo "php adapter_services/console.php migrate|check|mail-worker|cleanup\n";
        echo "php adapter_services/console.php issue-token user:<uid> login|registration|letter /absolute/private/output-file\n";
        exit;
    }
    if ($command==='check') {
        $checks=['enabled'=>env('REST_ENABLED','0')==='1','jwt_key'=>strlen(env('REST_JWT_SECRET'))>=64,'service_key'=>env('REST_SERVICE_KEY')===''?'optional-off':strlen(env('REST_SERVICE_KEY'))>=32];
        try {
            $s=new Store(getDb());
            require_once __DIR__.'/src/Readiness.php';
            $checks=array_merge($checks, \Dhs\Rest\Readiness::schema($s));
        } catch (Throwable) {
            $checks['database']=false;
            $checks['schema']=false;
            $checks['business_tables']=false;
            $checks['transactional_tables']=false;
        }
        echo json_encode($checks,JSON_PRETTY_PRINT).PHP_EOL;
        exit(in_array(false,$checks,true)?1:0);
    }
    $s=new Store(getDb());
    if ($command==='migrate') {
        foreach (glob(__DIR__.'/migrations/*.sql') as $file) {
            $sql=preg_replace('/^--.*$/m','',file_get_contents($file));
            foreach (explode(';',$sql) as $statement) if (trim($statement)!=='') $s->db->exec($statement);
            echo basename($file)." applied\n";
        }
    } elseif ($command==='issue-token') {
        $subject=$argv[2]??''; $purpose=$argv[3]??''; $output=$argv[4]??'';
        if (!in_array($purpose,['login','registration','letter'],true) || !str_starts_with($subject,'user:') || !$s->user($subject) || !str_starts_with($output,'/')) throw new RuntimeException('Invalid arguments');
        // Exclusive creation prevents overwriting any existing file. Never print a bearer token.
        $old=umask(0077); $file=fopen($output,'x'); umask($old);
        if (!$file) throw new RuntimeException('Output file exists or is not writable');
        try {
            $s->transaction(function() use($s,$subject,$purpose,$file) {
                $ttl=['login'=>300,'registration'=>86400,'letter'=>2592000][$purpose];
                $token=$s->token($subject,$purpose,$ttl);
                if (fwrite($file,$token.PHP_EOL)!==strlen($token)+1) throw new RuntimeException('Cannot write token');
            });
        } catch (Throwable $e) { fclose($file); unlink($output); throw $e; }
        fclose($file); echo "Token written to private output file.\n";
    } elseif ($command==='mail-worker') {
        require_once dirname(__DIR__).'/mailer.php';
        $worker=new \Dhs\Rest\Outbox($s);
        $result=$worker->deliver(static function(array $mail): bool {
            $mailer=new \SmtpMailer();
            return $mailer->send($mail['recipient'],$mail['subject'],$mail['body']);
        });
        echo json_encode($result).PHP_EOL;
        exit($result['failed']>0?1:0);
    } elseif ($command==='cleanup') {
        $s->run('DELETE FROM adapter_sessions WHERE expires_at < ?',[time()-86400]);
        $s->run('DELETE FROM adapter_tokens WHERE expires_at < ?',[time()-86400]);
        $s->run('DELETE FROM adapter_rate_limits WHERE expires_at < ?',[time()]);
        echo "Expired session, token and rate-limit records removed.\n";
    } else { throw new RuntimeException('Unknown command'); }
} catch (Throwable $e) {
    // Exception details can contain connection secrets or personal information.
    fwrite(STDERR,"Adapter command failed (".get_class($e)."). Check configuration and database connectivity.\n");
    exit(1);
}
