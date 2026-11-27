<?php
declare(strict_types=1);
namespace Dhs\Rest;
require_once dirname(__DIR__, 2).'/lib/upload_security.php';

final class Consultation {
    public function __construct(private Store $s,private Auth $auth,private string $directory) {}
    public static function routes(): array { return array_fill_keys(['POST /consultation','POST /consultation/file','POST /consultation/diagnose','POST /consultation/medication'],'Sprechstunde'); }
    private function uuid(string $id): string {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD',$id)) throw new ApiError(400,['error'=>'UUIDv4 erforderlich.']);
        return strtolower($id);
    }
    private function values(array $data,string $key): array {
        $values=$data[$key]??[];
        if (!is_array($values) || !array_is_list($values) || count($values)>30) throw new ApiError(400,['error'=>'Ungültige Liste: '.$key]);
        foreach ($values as $v) if (!is_string($v) || strlen($v)>2000) throw new ApiError(400,['error'=>'Ungültiger Listeneintrag.']);
        return $values;
    }
    public function handle(Request $r): Response {
        $user=$this->auth->current($r); $subject=$this->s->subject($user);
        if ($r->path==='/consultation/file') return $this->upload($r,$subject);
        $data=$r->json();
        if ($r->path!=='/consultation') {
            $uuid=$this->uuid(Request::text($data,'consultationid'));
            $owner=$this->s->one('SELECT subject FROM adapter_submissions WHERE uuid = ?',[$uuid]);
            if (!$owner || $owner['subject']!==$subject) throw new ApiError(404,['error'=>'Sprechstunde nicht vorhanden.']);
            $row=['consultationid'=>$uuid];
            $med=$r->path==='/consultation/medication';
            if ($med) { $row['medicine']=Request::text($data,isset($data['medicine'])?'medicine':'consultationMedication',2000); $row['dose']=(string)($data['dose']??$data['consultationDose']??''); }
            else { $row['diagnose']=Request::text($data,'diagnose',2000); $row['determination']=(string)($data['determination']??''); }
            return $this->s->transaction(function() use($row,$med) { $this->s->insert($med?'consultation_medication':'consultation_diagnose',$row); return new Response(); });
        }
        $uuid=$this->uuid(Request::text($data,'consultationUUID'));
        $question=Request::text($data,'question',20000);
        $diagnoses=$this->values($data,'diagnose'); $determinations=$this->values($data,'determination');
        $medicines=$this->values($data,'medicine'); $doses=$this->values($data,'dose'); $files=$this->values($data,'fileuuids');
        if (count($diagnoses)!==count($determinations) || count($medicines)!==count($doses)) throw new ApiError(400,['error'=>'Diagnose- oder Medikamentenangaben unvollständig.']);
        $files=array_map(fn($id)=>$this->uuid($id),$files);
        foreach (['height'=>300,'weight'=>700] as $key=>$max) if (isset($data[$key]) && (!is_numeric($data[$key]) || (float)$data[$key]<0 || (float)$data[$key]>$max)) throw new ApiError(400,['error'=>'Ungültige Körpermaße.']);
        $birthdate=$data['birthdate']??null;
        if ($birthdate!==null && $birthdate!=='') {
            if (!is_string($birthdate) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:T.*)?$/D',$birthdate) || strtotime($birthdate)===false) throw new ApiError(400,['error'=>'Ungültiges Geburtsdatum.']);
            $birthdate=date('Y-m-d H:i:s',strtotime($birthdate));
        } else $birthdate=null;
        if (!ctype_digit((string)$user['id'])) throw new ApiError(409,['error'=>'Mitglieds-ID ist mit dem Sprechstunden-Schema nicht kompatibel.']);
        $this->s->rate('consultation:'.$subject,20,3600);
        return $this->s->transaction(function() use($data,$uuid,$subject,$user,$question,$diagnoses,$determinations,$medicines,$doses,$files,$birthdate) {
            $this->s->lock('consultation:'.$uuid);
            $hash=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
            $existing=$this->s->one('SELECT * FROM adapter_submissions WHERE uuid = ?',[$uuid]);
            if ($existing) {
                if ($existing['subject']!==$subject || $existing['payload_hash']!==$hash) throw new ApiError(409,['error'=>'UUID bereits vergeben.']);
                return new Response();
            }
            foreach ($files as $file) {
                if ($this->s->run('UPDATE adapter_uploads SET consumed_at = ? WHERE file_uuid = ? AND subject = ? AND consumed_at IS NULL',[time(),$file,$subject])!==1) throw new ApiError(409,['error'=>'Datei nicht verfügbar oder nicht diesem Mitglied zugeordnet.']);
                $this->s->run('UPDATE consultation_file SET consultationid = ? WHERE consultationfileid = ?',[$uuid,$file]);
            }
            $columns=$this->s->columns('consultation');
            $uuidColumn=in_array('consultationuuid',$columns,true)?'consultationuuid':'consultation_uuid';
            $row=[$uuidColumn=>$uuid,'userid'=>$user['id'],'question'=>$question,'issue'=>(string)($data['issue']??''),'title'=>(string)($data['title']??''),'height'=>(int)($data['height']??0),'weight'=>(int)($data['weight']??0),'birthdate'=>$birthdate,'fileuuidsstring'=>implode(',',$files)];
            $this->s->insert('consultation',$row);
            foreach ($diagnoses as $i=>$value) $this->s->insert('consultation_diagnose',['consultationid'=>$uuid,'diagnose'=>$value,'determination'=>$determinations[$i]]);
            foreach ($medicines as $i=>$value) $this->s->insert('consultation_medication',['consultationid'=>$uuid,'medicine'=>$value,'dose'=>$doses[$i]]);
            $this->s->run('INSERT INTO adapter_submissions (uuid,subject,payload_hash,created_at) VALUES (?,?,?,?)',[$uuid,$subject,$hash,time()]);
            $this->s->enqueue(Auth::cleanEmail($user),'Ihre Anfrage an die Sprechstunde','<p>Ihre Anfrage ist bei uns eingegangen.</p>');
            return new Response();
        });
    }
    private function upload(Request $r,string $subject): Response {
        $uuid=$this->uuid((string)($r->query['fileuuid']??''));
        $file=$r->files['file']??null;
        if (!is_array($file) || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_string($file['tmp_name']??null) || !is_uploaded_file($file['tmp_name'])) throw new ApiError(400,['error'=>'Datei-Upload fehlgeschlagen.']);
        $size=filesize($file['tmp_name']);
        if ($size===false || $size<1 || $size>20*1024*1024) throw new ApiError(413,['error'=>'Datei zu groß oder leer.']);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime,['application/pdf','image/jpeg','image/png'],true)) throw new ApiError(415,['error'=>'Erlaubt sind PDF, JPEG und PNG.']);
        try { \uploadScan($file['tmp_name']); }
        catch (\RuntimeException $e) { throw new ApiError(503,['error'=>$e->getMessage()]); }
        $directory=realpath($this->directory);
        if (!$directory || !is_writable($directory)) throw new ApiError(503,['error'=>'Upload-Verzeichnis nicht eingerichtet.']);
        $webroot=realpath((string)($_SERVER['DOCUMENT_ROOT']??dirname(__DIR__,2)));
        if ($webroot && ($directory===$webroot || str_starts_with($directory,$webroot.'/'))) throw new ApiError(503,['error'=>'Upload-Verzeichnis muss außerhalb des Webroots liegen.']);
        $this->s->rate('upload:'.$subject,30,3600);
        $path=$directory.'/'.$uuid;
        $old=umask(0077); $target=@fopen($path,'x'); umask($old);
        if (!$target) throw new ApiError(409,['error'=>'Datei-ID bereits vorhanden oder Ziel nicht beschreibbar.']);
        try {
            $source=fopen($file['tmp_name'],'r');
            $written=stream_copy_to_stream($source,$target); fclose($source); fclose($target); $target=null;
            if ($written!==$size) throw new ApiError(503,['error'=>'Datei konnte nicht vollständig gespeichert werden.']);
            return $this->s->transaction(function() use($uuid,$subject,$file,$size,$path) {
                if ($this->s->one('SELECT id FROM consultation_file WHERE consultationfileid = ?',[$uuid])) throw new ApiError(409,['error'=>'Datei-ID bereits vorhanden.']);
                $this->s->run('INSERT INTO adapter_uploads (file_uuid,subject,created_at) VALUES (?,?,?)',[$uuid,$subject,time()]);
                $row=['consultationfileid'=>$uuid,'filename'=>substr(basename((string)$file['name']),0,255),'filesize'=>$size];
                if (in_array('filepath',$this->s->columns('consultation_file'),true)) $row['filepath']=$path;
                $this->s->insert('consultation_file',$row);
                return new Response(200,$size);
            });
        } catch (\Throwable $e) { if (is_resource($target)) fclose($target); unlink($path); throw $e; }
    }
}
