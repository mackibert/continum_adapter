<?php
declare(strict_types=1);
namespace Dhs\DonationForms;

use InvalidArgumentException;
use PDO;

final class Store {
    public function __construct(private PDO $db) {}

    public function install(): void {
        $sql=file_get_contents(__DIR__.'/schema.sql');
        if ($sql===false) throw new \RuntimeException('Schema nicht lesbar.');
        foreach (array_filter(array_map('trim',preg_split('/;\s*(?:\r?\n|$)/',$sql)?:[])) as $statement) $this->db->exec($statement);
    }

    public function listing(): array {
        $this->install();
        return $this->db->query('SELECT f.*,r.revision_number FROM donation_forms f LEFT JOIN donation_form_revisions r ON r.id=f.published_revision_id ORDER BY f.updated_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function get(int $id): ?array {
        $this->install();
        $s=$this->db->prepare('SELECT * FROM donation_forms WHERE id=?');$s->execute([$id]);$form=$s->fetch(PDO::FETCH_ASSOC);
        if(!$form)return null;
        $s=$this->db->prepare('SELECT * FROM donation_form_revisions WHERE donation_form_id=? ORDER BY revision_number DESC');$s->execute([$id]);$form['revisions']=$s->fetchAll(PDO::FETCH_ASSOC);
        $form['configuration']=$form['revisions']?json_decode($form['revisions'][0]['configuration_json'],true):[];
        $form['provider_configuration']=$form['revisions']&&!empty($form['revisions'][0]['provider_config_snapshot'])?json_decode($form['revisions'][0]['provider_config_snapshot'],true):null;
        $s=$this->db->prepare('SELECT * FROM donation_form_placements WHERE donation_form_id=? ORDER BY path');$s->execute([$id]);$form['placements']=$s->fetchAll(PDO::FETCH_ASSOC);
        return $form;
    }

    public function save(array $input,string $actor,bool $publish=false): int {
        $this->install();
        $id=(int)($input['id']??0);$name=trim((string)($input['internal_name']??''));$slug=strtolower(trim((string)($input['slug']??'')));
        if($name===''||!preg_match('/^[a-z0-9][a-z0-9-]{1,188}$/',$slug))throw new InvalidArgumentException('Name und gültiger Slug sind erforderlich.');
        $type=(string)($input['integration_type']??'classic');if(!in_array($type,['classic','express','form_api'],true))throw new InvalidArgumentException('Ungültige Integrationsart.');
        $hash=trim((string)($input['provider_form_hash']??''));
        if($type!=='express'&&$hash==='')throw new InvalidArgumentException('FundraisingBox-Formular-Hash fehlt.');
        $config=$this->configuration($input,$type);
        $expressSnapshot=$type==='express'?$this->validateExpressConfiguration($config,$publish):null;
        $now=date('Y-m-d H:i:s');$this->db->beginTransaction();
        try{
            if($id){$s=$this->db->prepare('UPDATE donation_forms SET internal_name=?,slug=?,integration_type=?,provider_form_hash=?,provider_sandbox_hash=?,updated_by=?,updated_at=? WHERE id=?');$s->execute([$name,$slug,$type,$hash,trim((string)($input['provider_sandbox_hash']??'')),$actor,$now,$id]);}
            else{$s=$this->db->prepare('INSERT INTO donation_forms(internal_name,slug,integration_type,provider_form_hash,provider_sandbox_hash,status,created_by,updated_by,created_at,updated_at) VALUES(?,?,?,?,?,"draft",?,?,?,?)');$s->execute([$name,$slug,$type,$hash,trim((string)($input['provider_sandbox_hash']??'')),$actor,$actor,$now,$now]);$id=(int)$this->db->lastInsertId();}
            $s=$this->db->prepare('SELECT COALESCE(MAX(revision_number),0)+1 FROM donation_form_revisions WHERE donation_form_id=?');$s->execute([$id]);$number=(int)$s->fetchColumn();
            $snapshot=$type==='express'?$expressSnapshot:$this->providerConfig($hash);
            if($publish&&$type==='form_api')$this->validateProviderConfiguration($config,$snapshot);
            $s=$this->db->prepare('INSERT INTO donation_form_revisions(donation_form_id,revision_number,configuration_json,provider_config_snapshot,created_by,created_at) VALUES(?,?,?,?,?,?)');$s->execute([$id,$number,json_encode($config,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$snapshot?json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):null,$actor,$now]);$revision=(int)$this->db->lastInsertId();
            $this->replacePlacements($id,(string)($input['placements']??''),$now);
            if($publish){$s=$this->db->prepare('UPDATE donation_forms SET status="published",published_revision_id=?,published_at=?,updated_at=? WHERE id=?');$s->execute([$revision,$now,$now,$id]);}
            $s=$this->db->prepare('INSERT INTO donation_form_audit(donation_form_id,action,actor,details_json,created_at) VALUES(?,?,?,?,?)');$s->execute([$id,$publish?'published':'saved',$actor,json_encode(['revision'=>$number]),$now]);
            $this->db->commit();return $id;
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }

    public function published(?string $slug=null,?string $path=null): array {
        $this->install();$where=['f.status="published"','f.published_revision_id IS NOT NULL'];$args=[];
        if($slug!==null){$where[]='f.slug=?';$args[]=$slug;}
        if($path!==null){$where[]='p.path=?';$where[]='p.enabled=1';$where[]='(p.active_from IS NULL OR p.active_from<=NOW())';$where[]='(p.active_until IS NULL OR p.active_until>=NOW())';$args[]=$path;}
        $sql='SELECT f.id,f.internal_name,f.slug,f.integration_type,f.provider_form_hash,f.provider_sandbox_hash,r.revision_number,r.configuration_json FROM donation_forms f JOIN donation_form_revisions r ON r.id=f.published_revision_id '.($path!==null?'JOIN donation_form_placements p ON p.donation_form_id=f.id ':'').'WHERE '.implode(' AND ',$where).' ORDER BY f.updated_at DESC';
        $s=$this->db->prepare($sql);$s->execute($args);$rows=$s->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function($r){$r['configuration']=json_decode($r['configuration_json'],true);unset($r['configuration_json']);return $r;},$rows);
    }

    private function configuration(array $i,string $type): array {
        $amounts=array_values(array_filter(array_map('floatval',preg_split('/[,;\s]+/',trim((string)($i['amounts']??'')))?:[]),fn($v)=>$v>0));
        $intervals=array_values(array_intersect(['0','1','3','6','12'],array_map('strval',(array)($i['intervals']??[]))));
        $payments=array_values(array_filter(array_map('trim',explode(',',(string)($i['payment_methods']??'')))));
        $successPath=trim((string)($i['success_path']??''))?:'/spenden/bestaetigung';
        $failurePath=trim((string)($i['failure_path']??''))?:'/spenden';
        return ['title'=>trim((string)($i['title']??'')),'intro'=>trim((string)($i['intro']??'')),'accent_color'=>preg_match('/^#[0-9a-fA-F]{6}$/',(string)($i['accent_color']??''))?(string)$i['accent_color']:'#c8001a','corner_style'=>in_array(($i['corner_style']??''),['square','slight','medium','round'],true)?$i['corner_style']:'slight','amounts'=>$amounts,'default_amount'=>(float)($i['default_amount']??0),'intervals'=>$intervals?:['0'],'default_interval'=>(string)($i['default_interval']??'0'),'payment_methods'=>$payments,'item_id'=>trim((string)($i['item_id']??'')),'privacy_url'=>trim((string)($i['privacy_url']??'')),'terms_url'=>trim((string)($i['terms_url']??'')),'success_path'=>$successPath,'failure_path'=>$failurePath,'express_script_url'=>$type==='express'?trim((string)($i['express_script_url']??'')):'','express_form_code'=>$type==='express'?trim((string)($i['express_form_code']??'')):''];
    }
    private function replacePlacements(int $id,string $text,string $now): void {$this->db->prepare('DELETE FROM donation_form_placements WHERE donation_form_id=?')->execute([$id]);$s=$this->db->prepare('INSERT INTO donation_form_placements(donation_form_id,path,created_at,updated_at) VALUES(?,?,?,?)');foreach(array_unique(array_filter(array_map('trim',preg_split('/\R/',$text)?:[]))) as $path){if(!str_starts_with($path,'/'))throw new InvalidArgumentException('Platzierungen müssen mit / beginnen.');$s->execute([$id,$path,$now,$now]);}}
    private function providerConfig(string $hash): ?array {$url='https://api.fundraisingbox.com/forms/config?'.http_build_query(['hash'=>$hash]);$ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_HTTPHEADER=>['Accept: application/json']]);$body=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);if(!is_string($body)||$code!==200)return null;$json=json_decode($body,true);return is_array($json)?$json:null;}
    private function validateProviderConfiguration(array $local,?array $response): void {
        if(!$response||($response['status']??'success')==='error')throw new InvalidArgumentException('Form-API-Konfiguration konnte bei FundraisingBox nicht bestätigt werden. Enterprise/Form-API und Hash prüfen.');
        $provider=is_array($response['config']??null)?$response['config']:$response;
        $methods=array_keys(is_array($provider['payment_methods']??null)?$provider['payment_methods']:[]);
        foreach($local['payment_methods'] as $method)if(!in_array($method,$methods,true))throw new InvalidArgumentException('Zahlungsart '.$method.' ist im FundraisingBox-Formular nicht verfügbar.');
        $fields=is_array($provider['form_fields']??null)?$provider['form_fields']:[];
        if(!isset($fields['amount']))throw new InvalidArgumentException('Das FundraisingBox-Formular enthält kein Betragsfeld.');
        if(count($local['intervals'])>1&&!isset($fields['interval']))throw new InvalidArgumentException('Mehrere Rhythmen gewählt, aber FundraisingBox enthält kein Intervallfeld.');
        if($local['item_id']!==''){$items=is_array($provider['items']??null)?$provider['items']:[];if(!in_array($local['item_id'],array_map(static fn($i)=>(string)($i['id']??''),$items),true))throw new InvalidArgumentException('Die FundraisingBox-Posten-ID ist nicht verfügbar.');}
        foreach($local['amounts'] as $amount)foreach($local['payment_methods'] as $method){$m=$provider['payment_methods'][$method]??[];$min=(float)($m['amount_min']??0);$max=(float)($m['amount_max']??0);if($amount<$min||($max>0&&$amount>$max))throw new InvalidArgumentException('Betrag '.$amount.' ist für '.$method.' außerhalb des erlaubten Bereichs.');}
    }
    private function validateExpressConfiguration(array $config,bool $requirePublished): ?array {
        $script=$config['express_script_url'];$host=strtolower((string)parse_url($script,PHP_URL_HOST));
        if(parse_url($script,PHP_URL_SCHEME)!=='https'||!in_array($host,['forms.fundraisingbox.com','donate.fundraisingbox.com','secure.fundraisingbox.com'],true))throw new InvalidArgumentException('Für Express wird die HTTPS-Adresse aus dem src-Attribut des allgemeinen FundraisingBox-Scripts benötigt.');
        if(!preg_match('/^\s*<frb-donation-form\s+form-uuid=["\']([0-9a-fA-F-]{36})["\']\s*>\s*<\/frb-donation-form>\s*$/D',$config['express_form_code'],$match))throw new InvalidArgumentException('Der individuelle Express-Formularcode muss dem von FundraisingBox gelieferten frb-donation-form-Code entsprechen.');
        if(!$requirePublished)return null;
        $uuid=strtolower($match[1]);$url='https://forms.fundraisingbox.com/form_config_'.rawurlencode($uuid).'_latest.json';
        $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_HTTPHEADER=>['Accept: application/json']]);$body=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        $published=is_string($body)&&$code===200?json_decode($body,true):null;
        if(!is_array($published)||strtolower((string)($published['formUuid']??''))!==$uuid)throw new InvalidArgumentException('Für diese Express-UUID ist bei FundraisingBox noch keine gültige veröffentlichte Konfiguration verfügbar. Formular in FundraisingBox speichern/veröffentlichen und bis zu 60 Sekunden warten.');
        return $published;
    }
}
