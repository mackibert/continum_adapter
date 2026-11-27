<?php
declare(strict_types=1);
namespace Dhs\Events;
final class Store {
 public function __construct(private \PDO $db) {}
 public function get(int $id, bool $public=false): ?array {
  $q=$this->db->prepare('SELECT * FROM dhs_events WHERE id=?'.($public?" AND status='published'":''));$q->execute([$id]);
  $event=$q->fetch(\PDO::FETCH_ASSOC);if(!$event)return null;
  $q=$this->db->prepare('SELECT name,institution,topic FROM dhs_event_speakers WHERE event_id=? ORDER BY position,id');$q->execute([$id]);
  $event['speakers']=$q->fetchAll(\PDO::FETCH_ASSOC);return $event;
 }
 public function save(array $input): int {
  $fields=['title'=>255,'series'=>100,'category'=>100,'description'=>30000,'location'=>255,'street'=>255,'postcode'=>20,'city'=>150,'organizer'=>255,'reporter'=>255,'lead_name'=>255,'website'=>1000,'registration'=>10000,'cost'=>255];$row=[];
  foreach($fields as $key=>$max){$value=$input[$key]??'';if(!is_scalar($value)||mb_strlen((string)$value)>$max)throw new \InvalidArgumentException('Ungültiges Feld: '.$key);$row[$key]=trim((string)$value);}
  if($row['title']==='')throw new \InvalidArgumentException('Bitte einen Titel eingeben.');
  if($row['website']!=='' && (!filter_var($row['website'],FILTER_VALIDATE_URL)||!in_array(parse_url($row['website'],PHP_URL_SCHEME),['http','https'])))throw new \InvalidArgumentException('Website muss eine HTTP(S)-URL sein.');
  foreach(['starts_at','ends_at'] as $key){$raw=str_replace('T',' ',(string)($input[$key]??''));if($key==='ends_at'&&$raw===''){$row[$key]=null;continue;}$date=\DateTimeImmutable::createFromFormat('!Y-m-d H:i',substr($raw,0,16),new \DateTimeZone('Europe/Berlin'));if(!$date || $date->format('Y-m-d H:i')!==substr($raw,0,16))throw new \InvalidArgumentException('Ungültiger Termin.');$row[$key]=$date->format('Y-m-d H:i:s');}
  if($row['ends_at'] && $row['ends_at']<$row['starts_at'])throw new \InvalidArgumentException('Das Ende liegt vor dem Beginn.');
  $row['status']=(string)($input['status']??'draft');if(!in_array($row['status'],['draft','published','cancelled','archived'],true))throw new \InvalidArgumentException('Ungültiger Status.');
  foreach(['latitude'=>90,'longitude'=>180] as $key=>$max){$v=$input[$key]??'';if($v!==''&&$v!==null&&(!is_numeric($v)||abs((float)$v)>$max))throw new \InvalidArgumentException('Ungültige Koordinaten.');$row[$key]=$v===''||$v===null?null:(float)$v;}
  if(($row['latitude']===null)!==($row['longitude']===null))throw new \InvalidArgumentException('Beide Koordinaten angeben.');
  $speakers=$input['speakers']??[];if(!is_array($speakers))throw new \InvalidArgumentException('Ungültige Referentenliste.');$clean=[];
  foreach($speakers as $speaker){if(!is_array($speaker))throw new \InvalidArgumentException('Ungültiger Referent.');$s=[];foreach(['name'=>255,'institution'=>255,'topic'=>500] as $key=>$max){$s[$key]=trim((string)($speaker[$key]??''));if(mb_strlen($s[$key])>$max)throw new \InvalidArgumentException('Referentenangabe zu lang.');}if(implode('',$s)==='')continue;if($s['name']==='')throw new \InvalidArgumentException('Referenten benötigen einen Namen.');$clean[]=$s;}
  if(isset($input['legacy_event_id'])) $row['legacy_event_id']=(string)$input['legacy_event_id'];
  $row['updated_at']=gmdate('Y-m-d H:i:s');$id=(int)($input['id']??0);
  $this->db->beginTransaction();try{
   if($id){if(!$this->get($id))throw new \InvalidArgumentException('Veranstaltung nicht gefunden.');$q=$this->db->prepare('UPDATE dhs_events SET '.implode(',',array_map(fn($k)=>$k.'=?',array_keys($row))).' WHERE id=?');$q->execute([...array_values($row),$id]);}
   else{$q=$this->db->prepare('INSERT INTO dhs_events ('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')');$q->execute(array_values($row));$id=(int)$this->db->lastInsertId();}
   $this->db->prepare('DELETE FROM dhs_event_speakers WHERE event_id=?')->execute([$id]);$q=$this->db->prepare('INSERT INTO dhs_event_speakers (event_id,position,name,institution,topic) VALUES (?,?,?,?,?)');foreach($clean as $position=>$s)$q->execute([$id,$position,$s['name'],$s['institution'],$s['topic']]);
   $this->db->commit();return $id;
  }catch(\Throwable $e){$this->db->rollBack();throw $e;}
 }
 public function listing(array $filters=[],bool $public=true): array {
  $where=[];$args=[];if($public)$where[]="status='published'";
  foreach(['from'=>'>=','to'=>'<='] as $key=>$op)if(!empty($filters[$key])){if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$filters[$key])||!strtotime($filters[$key]))throw new \InvalidArgumentException('Ungültiges Suchdatum.');$where[]='starts_at '.$op.' ?';$args[]=$filters[$key].($key==='to'?' 23:59:59':' 00:00:00');}
  if (!empty($filters['radius'])) {
   $radius=filter_var($filters['radius'],FILTER_VALIDATE_INT);
   if(!in_array($radius,[5,10,25,50,100],true))throw new \InvalidArgumentException('Ungültiger Suchradius.');
   $place=trim((string)($filters['place']??''));
   $origin=$this->db->prepare('SELECT latitude,longitude FROM dhs_event_places WHERE postcode=? OR LOWER(city)=LOWER(?) LIMIT 2');$origin->execute([$place,$place]);$origins=$origin->fetchAll(\PDO::FETCH_ASSOC);
   if(count($origins)!==1)throw new \InvalidArgumentException('Für die Umkreissuche bitte eine eindeutige PLZ mit vorhandenen Geodaten eingeben.');
   $lat=(float)$origins[0]['latitude'];$lon=(float)$origins[0]['longitude'];
   // Postal-centre distance, never a claim of street-level precision.
   $where[]='EXISTS (SELECT 1 FROM dhs_event_places p WHERE p.postcode=dhs_events.postcode AND 6371 * 2 * ASIN(SQRT(POWER(SIN(RADIANS(p.latitude-?)/2),2) + COS(RADIANS(?))*COS(RADIANS(p.latitude))*POWER(SIN(RADIANS(p.longitude-?)/2),2))) <= CAST(? AS DECIMAL(10,3)))';
   array_push($args,$lat,$lat,$lon,$radius);
   $filters['place']='';
  }
  foreach(['q'=>['title','description'],'place'=>['city','postcode']] as $key=>$columns)if(trim((string)($filters[$key]??''))!==''){$where[]='('.implode(' OR ',array_map(fn($c)=>$c.' LIKE ?',$columns)).')';foreach($columns as $c)$args[]='%'.trim($filters[$key]).'%';}
  $page=max(1,(int)($filters['page']??1));$offset=($page-1)*25;
  $clause=$where?' WHERE '.implode(' AND ',$where):'';$q=$this->db->prepare('SELECT COUNT(*) FROM dhs_events'.$clause);$q->execute($args);$total=(int)$q->fetchColumn();
  $q=$this->db->prepare('SELECT id,title,series,starts_at,ends_at,city,postcode,location,status FROM dhs_events'.$clause.' ORDER BY starts_at,id LIMIT 25 OFFSET '.$offset);$q->execute($args);
  return ['items'=>$q->fetchAll(\PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'pages'=>(int)ceil($total/25),'timezone'=>'Europe/Berlin'];
 }
}
