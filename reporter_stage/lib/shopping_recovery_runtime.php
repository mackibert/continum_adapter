<?php
declare(strict_types=1);

final class ShoppingRecoveryRuntime
{
    public static function phpBin(): string
    {
        $configured=env('ORDER_SYNC_PHP_BIN','');
        if ($configured!=='' && is_executable($configured)) return $configured;
        foreach (['/usr/bin/php8.4','/usr/bin/php8.3','/usr/bin/php8.2','/usr/bin/php8.1','/usr/bin/php','/usr/local/bin/php'] as $path) {
            if (is_executable($path)) return $path;
        }
        throw new RuntimeException('Keine PHP-CLI gefunden. ORDER_SYNC_PHP_BIN konfigurieren.');
    }

    public static function preflight(): string
    {
        if (!function_exists('proc_open')) throw new RuntimeException('Hintergrundverarbeitung benötigt proc_open auf dem Server.');
        self::phpBin();
        $script=env('ORDER_SYNC_SCRIPT','');
        if ($script==='' || !is_readable($script)) throw new RuntimeException('ORDER_SYNC_SCRIPT ist nicht lesbar. Es wurde noch keine Bestellung angelegt.');
        $source=file_get_contents($script);
        // The existing per-order interface must be available. Never fall back to an unfiltered sync.
        foreach (['ORDER_SYNC_IDENTIFIKATION','ORDER_SYNC_FORCE'] as $marker) {
            if (!str_contains((string)$source,$marker)) throw new RuntimeException('Das konfigurierte Order-Sync-Skript unterstützt die erforderliche Einzelbestellungs-Schnittstelle nicht.');
        }
        if (!is_readable(dirname(__DIR__).'/scripts/shopping_recovery_worker.php')) throw new RuntimeException('scripts/shopping_recovery_worker.php fehlt auf dem Server.');
        $url=env('ORDER_SYNC_BC_API_URL','https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)/orders');
        return (string)(parse_url($url,PHP_URL_HOST)?:'Business Central').(str_contains($url,'/DHS_PRD/')?' · DHS_PRD':' · konfiguriertes Ziel');
    }

    /** Short launcher process; the worker owns the durable workflow independently of HTTP. */
    public static function launch(int $id): void
    {
        $worker=dirname(__DIR__).'/scripts/shopping_recovery_worker.php';
        $command='nohup '.escapeshellarg(self::phpBin()).' '.escapeshellarg($worker).' '.escapeshellarg((string)$id).' </dev/null >/dev/null 2>&1 &';
        $p=proc_open(['/bin/sh','-c',$command],[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes,dirname(__DIR__));
        if (!is_resource($p) || proc_close($p)!==0) throw new RuntimeException('Bestellung angelegt, Hintergrundprozess konnte nicht gestartet werden. Über „Verarbeitung starten“ erneut versuchen.');
    }

    public static function sendBc(array $row, bool $force = false): void
    {
        self::preflight();
        $script=env('ORDER_SYNC_SCRIPT'); $dir=dirname($script);
        $env=getenv();
        if (!is_array($env)) $env=[];
        // Exclude inherited scope/force settings from unrelated administrative runs.
        foreach (array_keys($env) as $key) if (str_starts_with($key,'ORDER_SYNC_')) unset($env[$key]);
        unset($env['LOCK_FILE']);
        $env['ORDER_SYNC_IDENTIFIKATION']=$row['identifikation'];
        $env['ORDER_SYNC_FORCE']=$force?'1':'0';
        $env['BC_API_URL']=env('ORDER_SYNC_BC_API_URL','https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)/orders');
        // Use the ordinary sync lock, not a new lock that could race the scheduled sync.
        // Otherwise let order.php resolve its own environment file/default in its directory.
        if (env('LOCK_FILE','')!=='') $env['LOCK_FILE']=env('LOCK_FILE');
        foreach (['ORDER_SYNC_ENV_FILE','ORDER_CT_EVENT_URL','ORDER_CT_EVENT_TOKEN'] as $key) if (env($key,'')!=='') $env[$key]=env($key);
        $p=proc_open([self::phpBin(),$script],[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes,$dir,$env);
        if (!is_resource($p)) throw new RuntimeException('Order-Sync-Prozess konnte nicht gestartet werden.');
        $start=microtime(true);
        while (($status=proc_get_status($p))['running']) {
            if (microtime(true)-$start>300) {
                proc_terminate($p); usleep(200000);
                if (proc_get_status($p)['running']) proc_terminate($p,9);
                proc_close($p); throw new RuntimeException('BC-Ergebnis nach Prozesszeitlimit unklar.');
            }
            usleep(100000);
        }
        $code=(int)$status['exitcode']; proc_close($p);
        if ($code!==0) throw new RuntimeException('Order-Sync-Prozess fehlgeschlagen.');
        // Success is determined from every z2 position's orderstatus, never exit code alone.
    }

}
