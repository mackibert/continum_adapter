<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('DHS_API_REQUEST',true);require dirname(__DIR__).'/config.php';require __DIR__.'/Store.php';
$write=in_array('--apply',$argv,true);$db=getDb();$store=new \Dhs\Events\Store($db);
$summary=['mode'=>$write?'apply':'preview','created'=>0,'ready'=>0,'skipped'=>0,'errors'=>[]];
try {
 foreach($db->query('SELECT * FROM `event` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $legacy){
  $key=(string)$legacy['id'];$q=$db->prepare('SELECT id FROM dhs_events WHERE legacy_event_id=?');$q->execute([$key]);if($q->fetchColumn()){$summary['skipped']++;continue;}
  try {
   $raw=(string)($legacy['date_intern']??'');$date=null;
   foreach(['Y-m-d H:i:s','Y-m-d','d.m.Y'] as $format){$candidate=DateTimeImmutable::createFromFormat('!'.$format,$raw,new DateTimeZone('Europe/Berlin'));if($candidate && $candidate->format($format)===$raw){$date=$candidate;break;}}
   if(!$date)throw new RuntimeException('Datum manuell prüfen');
   $time=trim((string)($legacy['time']??''));if(!preg_match('/^(\d{1,2}):(\d{2})(?:\s*[-–].*)?$/uD',$time,$m)||(int)$m[1]>23||(int)$m[2]>59)throw new RuntimeException('Uhrzeit manuell prüfen');
   $row=['legacy_event_id'=>$key,'title'=>trim((string)($legacy['topic']?:($legacy['thema']?:($legacy['name']??'')))),'starts_at'=>$date->format('Y-m-d').'T'.sprintf('%02d:%02d',$m[1],$m[2]),'status'=>'draft','description'=>$legacy['description']??'','series'=>$legacy['frame']??'','category'=>$legacy['type']??'','location'=>$legacy['location']??'','street'=>$legacy['address']??'','postcode'=>$legacy['zipcode']??'','city'=>$legacy['city']??'','organizer'=>$legacy['organizer']??'','lead_name'=>$legacy['leadx']??'','speakers'=>[]];
   for($i=1;$i<=10;$i++){ $name=trim((string)($legacy['speaker_'.$i]??''));if($name==='')continue;$row['speakers'][]=['name'=>$name,'institution'=>'','topic'=>$legacy['topic_'.$i]??'']; }
   // Legacy address_N has unclear public/private semantics and is deliberately not published.
   if($row['title']==='')throw new RuntimeException('Titel fehlt');
   $summary['ready']++;if($write){$store->save($row);$summary['created']++;}
  }catch(Throwable $e){$summary['errors'][]=['legacy_id'=>$key,'error'=>$e instanceof RuntimeException?$e->getMessage():'Datensatz konnte nicht übernommen werden'];}
 }
 echo json_encode($summary,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
 exit($summary['errors']?1:0);
}catch(Throwable $e){fwrite(STDERR,'Import nicht möglich: '.get_class($e).PHP_EOL);exit(1);}
