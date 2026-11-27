<?php
declare(strict_types=1);
namespace Dhs\Rest;

final class Kernel {
    public function __construct(private \Closure $factory,private array $config = [],private ?Monitoring $monitor = null) {}
    public function handle(Request $request): Response {
        $start=hrtime(true);
        $response=$this->dispatch($request);
        if ($this->monitor) $this->monitor->record($request,$response,(hrtime(true)-$start)/1e6,$this->config['base_path']??'/rest');
        return $response;
    }
    private function dispatch(Request $request): Response {
        try {
            $r=clone $request;
            $mount=rtrim($this->config['base_path']??'/rest','/');
            if (!str_starts_with($r->path,$mount.'/')) throw new ApiError(404,['error'=>'Unbekannter REST-Pfad.']);
            $r->path=substr($r->path,strlen($mount));
            if (str_contains($r->path,'..') || preg_match('/%2f|%5c|%00/i',$r->path)) throw new ApiError(400,['error'=>'Ungültiger Pfad.']);
            if ($r->method==='GET' && $r->path==='/health') return new Response(200,['status'=>'ok','service'=>'dhs-admin-rest']);
            if (!($this->config['enabled']??false)) throw new ApiError(503,['error'=>'REST-Services noch nicht freigeschaltet.']);
            $key=$this->config['service_key']??'';
            if ($key!=='' && !hash_equals($key,$r->header('X-Adapter-Key'))) throw new ApiError(401,['error'=>'Ungültiger Service-Schlüssel.']);
            $multipart=$r->path==='/consultation/file' && str_starts_with(strtolower($r->header('Content-Type')),'multipart/form-data');
            $limit=$multipart?21*1024*1024:1048576;
            if (strlen($r->body)>$limit || (int)$r->header('Content-Length')>$limit) throw new ApiError(413,['error'=>'Anfrage zu groß.']);
            if (!Application::match($r->method,$r->path)) {
                $methods=[];
                foreach (['GET','POST','PUT','PATCH','DELETE'] as $verb) if (Application::match($verb,$r->path)) $methods[]=$verb;
                if ($methods) return new Response(405,['error'=>'HTTP-Methode nicht erlaubt.'],['Allow'=>implode(', ',$methods)]);
                throw new ApiError(404,['error'=>'REST-Schnittstelle noch nicht implementiert.']);
            }
            return ($this->factory)()->handle($r);
        } catch (ApiError $e) { return new Response($e->status,$e->payload,$e->status===429?['Retry-After'=>'900']:[]); }
        catch (\Throwable $e) {
            $id=bin2hex(random_bytes(8));
            error_log('DHS REST failure '.$id.' ['.get_class($e).']');
            return new Response(503,['error'=>'REST-Service derzeit nicht verfügbar.','reference'=>$id]);
        }
    }
}
