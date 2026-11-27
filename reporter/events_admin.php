<?php
require_once __DIR__.'/config.php';requireModule('veranstaltungen');
require_once __DIR__.'/events/Store.php';require_once __DIR__.'/layout.php';
$event=[];$error='';$listing=['items'=>[]];$adapterListing=['items'=>[],'total'=>0,'page'=>1,'pages'=>0];$adapterError='';$adapterQuery=trim((string)($_GET['adapter_q']??''));$edit=isset($_GET['edit'])||isset($_GET['new']);
try {
 $store=new \Dhs\Events\Store(getDb());
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!verifyCsrf()){http_response_code(403);exit('Ungültiges Formular-Token.');}
  $edit=true;$event=$_POST;
  $decoded=json_decode($_POST['speakers_json']??'[]',true,512,JSON_THROW_ON_ERROR);
  $event['speakers']=$decoded;
  $id=$store->save($event);setFlash('success','Veranstaltung gespeichert.');header('Location: events_admin.php?edit='.$id);exit;
 }
 if(isset($_GET['edit'])){$event=$store->get((int)$_GET['edit']);if(!$event)throw new InvalidArgumentException('Veranstaltung nicht gefunden.');}
 if(!$edit){
   try{$listing=$store->listing($_GET,false);}catch(Throwable $nativeListingError){$error='Redaktionelle Veranstaltungsliste nicht verfügbar; der Adapter-Bestand wird separat geladen.';error_log('Native events listing: '.get_class($nativeListingError));}
    try {
     $adapterPage=max(1,(int)($_GET['adapter_page']??1));
     $adapterLimit=50;
     $db=getDb();
      $where='';$params=[];
      if($adapterQuery!==''){
        $where=' WHERE (CAST(event_id AS CHAR) LIKE ? OR thema LIKE ? OR topic LIKE ? OR city LIKE ? OR zipcode LIKE ? OR location LIKE ?)';
        $like='%'.$adapterQuery.'%';$params=[$like,$like,$like,$like,$like,$like];
      }
      $count=$db->prepare('SELECT COUNT(*) FROM `event`'.$where);$count->execute($params);
     $adapterListing['total']=(int)$count->fetchColumn();
     $adapterListing['pages']=(int)ceil($adapterListing['total']/$adapterLimit);
     $adapterPage=min($adapterPage,max(1,$adapterListing['pages']));
     $adapterOffset=($adapterPage-1)*$adapterLimit;
  $query=$db->prepare('SELECT id,event_id,date_intern,date_extern,time,topic,thema,city,zipcode,location,frame,organizer FROM `event`'.$where.' ORDER BY date_intern DESC,id DESC LIMIT '.$adapterLimit.' OFFSET '.$adapterOffset);
  $query->execute($params);$adapterListing['items']=$query->fetchAll(PDO::FETCH_ASSOC);
     $adapterListing['page']=$adapterPage;
    } catch(Throwable $adapterLoadError) {
     error_log('Adapter event listing: '.get_class($adapterLoadError));
     $adapterError='Der Adapter-Bestand konnte nicht geladen werden. Bitte Datenbankzugriff und event-Schema prüfen.';
    }
 }
}catch(Throwable $e){$error=$e instanceof InvalidArgumentException?$e->getMessage():'Speichern/Laden fehlgeschlagen. Bitte Eingaben, Datenbank und events/schema.sql prüfen.';}
$event=is_array($event)?$event:[];
layoutStart('Veranstaltungen','events_admin','veranstaltungen');
?>
<?php if($error):?><div class="alert alert-danger"><?= e($error) ?></div><?php endif;?>
<?php if(!$edit): ?>
<a class="btn btn-primary mb-3" href="events_admin.php?new=1">Veranstaltung anlegen</a>
<a class="btn btn-outline-secondary mb-3" href="veranstaltungen.php">Bisherige Veranstaltungsdaten</a>
<section class="mb-5" aria-labelledby="adapter-events-heading">
<div class="d-flex align-items-end justify-content-between flex-wrap gap-2 mb-2"><div><h2 class="h5 mb-1" id="adapter-events-heading">Aktueller Adapter-Bestand</h2><p class="small text-muted mb-0">Live aus der Tabelle <code>event</code>, die durch den Event-REST-Push aktualisiert wird.</p></div><span class="badge text-bg-secondary"><?= number_format($adapterListing['total'],0,',','.') ?> Veranstaltungen</span></div>
<?php if($adapterError):?><div class="alert alert-warning py-2"><?= e($adapterError) ?></div><?php endif;?>
<form method="get" class="row g-2 mb-3"><div class="col"><label class="visually-hidden" for="adapter-event-search">Adapter-Veranstaltungen durchsuchen</label><input id="adapter-event-search" class="form-control" name="adapter_q" placeholder="Event-ID, Thema, Ort oder Lokalität" value="<?= e($_GET['adapter_q']??'') ?>"></div><div class="col-auto"><button class="btn btn-outline-secondary" type="submit"><i class="bi bi-search me-1"></i>Suchen</button></div><?php if(isset($_GET['q'])):?><input type="hidden" name="q" value="<?= e($_GET['q']) ?>"><?php endif;?><?php if(isset($_GET['place'])):?><input type="hidden" name="place" value="<?= e($_GET['place']) ?>"><?php endif;?></form>
<div class="table-responsive"><table class="table table-sm table-striped align-middle"><thead><tr><th>Adapter-ID</th><th>Event-ID</th><th>Termin</th><th>Thema</th><th>Ort</th><th>Lokalität</th><th>Rahmen</th><th>Veranstalter</th></tr></thead><tbody>
<?php foreach($adapterListing['items'] as $row):?><tr><td><?= (int)$row['id'] ?></td><td><?= (int)$row['event_id'] ?></td><td class="text-nowrap"><?= e($row['date_intern']?:$row['date_extern']) ?><?php if(!empty($row['time'])):?><br><small class="text-muted"><?= e($row['time']) ?></small><?php endif;?></td><td><strong><?= e($row['thema']?:$row['topic']) ?></strong></td><td><?= e($row['city']) ?><?php if(!empty($row['zipcode'])):?><br><small class="text-muted"><?= e($row['zipcode']) ?></small><?php endif;?></td><td><?= e($row['location']) ?></td><td><?= e($row['frame']) ?></td><td><?= e($row['organizer']) ?></td></tr><?php endforeach;?>
<?php if(!$adapterListing['items']):?><tr><td colspan="8" class="text-muted">Keine Veranstaltungen im Adapter-Bestand<?= $adapterQuery!==''?' für diese Suche':'' ?>.</td></tr><?php endif;?>
</tbody></table></div>
<?php if($adapterListing['pages']>1):?><nav aria-label="Adapter-Veranstaltungen Seiten"><ul class="pagination pagination-sm"><?php for($page=1;$page<=$adapterListing['pages'];$page++):$params=array_merge($_GET,['adapter_page'=>$page]);?><li class="page-item <?= $page===$adapterListing['page']?'active':'' ?>"><a class="page-link" href="?<?= e(http_build_query($params)) ?>"><?= $page ?></a></li><?php endfor;?></ul></nav><?php endif;?>
</section>
<hr class="my-4"><h2 class="h5 mb-3">Redaktionelle Veranstaltungen</h2>
<form method="get" class="row g-2 mb-3"><div class="col"><input class="form-control" name="q" placeholder="Thema / Beschreibung" value="<?= e($_GET['q']??'') ?>"></div><div class="col"><input class="form-control" name="place" placeholder="Ort / PLZ" value="<?= e($_GET['place']??'') ?>"></div><div class="col-auto"><button class="btn btn-secondary">Suchen</button></div></form>
<table class="table"><thead><tr><th>Termin</th><th>Thema</th><th>Ort</th><th>Status</th></tr></thead><tbody><?php foreach($listing['items'] as $row):?><tr><td><?= e($row['starts_at']) ?></td><td><a href="events_admin.php?edit=<?= (int)$row['id'] ?>"><?= e($row['title']) ?></a></td><td><?= e($row['city']) ?></td><td><?= e($row['status']) ?></td></tr><?php endforeach;?></tbody></table>
<?php for($page=1;$page<=($listing['pages']??0);$page++): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(array_merge($_GET,['page'=>$page]))) ?>"><?= $page ?></a> <?php endfor;?>
<?php else: ?>
<form method="post" id="event-form">
<input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="id" value="<?= (int)($event['id']??0) ?>">
<div class="row g-3">
<?php foreach(['title'=>'Titel / Thema','series'=>'Reihe (z. B. Herzwochen)','category'=>'Veranstaltungsart','starts_at'=>'Beginn (Europe/Berlin)','ends_at'=>'Ende (optional)','location'=>'Lokalität','street'=>'Straße','postcode'=>'Postleitzahl','city'=>'Ort','organizer'=>'Veranstalter','reporter'=>'Melder (intern)','lead_name'=>'Leitung (intern)','website'=>'Website','cost'=>'Kosten'] as $field=>$label): ?>
<div class="col-md-6"><label class="form-label" for="ev-<?= $field ?>"><?= e($label) ?></label><input id="ev-<?= $field ?>" class="form-control" type="<?= in_array($field,['starts_at','ends_at'])?'datetime-local':($field==='website'?'url':'text') ?>" name="<?= $field ?>" value="<?= e(in_array($field,['starts_at','ends_at'])?str_replace(' ','T',substr($event[$field]??'',0,16)):($event[$field]??'')) ?>" <?= in_array($field,['title','starts_at'])?'required':'' ?>></div>
<?php endforeach;?>
<?php foreach(['description'=>'Beschreibung','registration'=>'Anmeldung / Teilnahmehinweise'] as $field=>$label):?><div class="col-12"><label class="form-label" for="ev-<?= $field ?>"><?= $label ?></label><textarea id="ev-<?= $field ?>" class="form-control" rows="4" name="<?= $field ?>"><?= e($event[$field]??'') ?></textarea></div><?php endforeach;?>
<div class="col-12"><label class="form-label" for="event-status">Veröffentlichung</label><select id="event-status" name="status" class="form-select"><?php foreach(['draft'=>'Entwurf / nicht öffentlich','published'=>'Veröffentlicht','cancelled'=>'Abgesagt / nicht öffentlich','archived'=>'Archiviert / nicht öffentlich'] as $value=>$label):?><option value="<?= $value ?>" <?= ($event['status']??'draft')===$value?'selected':'' ?>><?= $label ?></option><?php endforeach;?></select></div>
</div>
<h2 class="h5 mt-4">Referenten</h2><p>Beliebig viele Referenten. Die Reihenfolge wird auf der Website übernommen.</p>
<div id="speakers"></div><button type="button" id="add-speaker" class="btn btn-outline-primary">Referent hinzufügen</button>
<input type="hidden" name="speakers_json" id="speakers-json">
<div class="mt-4"><button class="btn btn-primary" id="save-event" disabled>Speichern</button> <a class="btn btn-secondary" href="events_admin.php">Zur Übersicht</a></div>
<noscript><p class="alert alert-danger">Zum Bearbeiten der Referenten ist JavaScript erforderlich.</p></noscript>
</form>
<script>
const list=document.getElementById('speakers');
document.getElementById('save-event').disabled=false;
function addSpeaker(data={}){
 const row=document.createElement('div');row.className='border rounded p-3 mb-2';
 for(const [name,label] of Object.entries({name:'Name / Titel',institution:'Institution',topic:'Vortragsthema'})){
  const l=document.createElement('label');l.className='form-label me-2';l.textContent=label;
  const input=document.createElement('input');input.className='form-control';input.dataset.field=name;input.value=data[name]||'';input.required=name==='name';l.append(input);row.append(l);
 }
 for(const [label,action] of [['Nach oben',()=>{if(row.previousElementSibling)list.insertBefore(row,row.previousElementSibling);}],['Nach unten',()=>{if(row.nextElementSibling)list.insertBefore(row.nextElementSibling,row);}],['Entfernen',()=>row.remove()]]){const b=document.createElement('button');b.type='button';b.className='btn btn-sm btn-outline-secondary me-1';b.textContent=label;b.onclick=action;row.append(b);}
 list.append(row);
}
const initial=<?= json_encode($event['speakers']??[],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
if(Array.isArray(initial))initial.forEach(addSpeaker);
document.getElementById('add-speaker').onclick=()=>addSpeaker();
document.getElementById('event-form').onsubmit=()=>{document.getElementById('speakers-json').value=JSON.stringify([...list.children].map(row=>Object.fromEntries([...row.querySelectorAll('input')].map(i=>[i.dataset.field,i.value]))));};
</script>
<?php endif;layoutEnd(); ?>
