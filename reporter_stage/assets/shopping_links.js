(() => {
'use strict';
const $=id=>document.getElementById(id), size=30;
let sessions=new Map(), orders=new Map(), pages={left:0,right:0}, selected='', busy=false, paused=false, failed=false, bounds={};
let cursors={sessions:{time:'',id:'9223372036854775807',done:false},orders:{time:'',id:'9223372036854775807',done:false}};
const candidates=n=>/^[1-9][0-9]*$/.test(n)?[n,'B2020-'+n,'E2020-'+n,'V2020-'+n]:[];
const orderKey=r=>String(r.identifikation||'').trim()?String(r.identifikation):'@row:'+r.id;
const node=(tag,text,cls='')=>{const el=document.createElement(tag);el.textContent=text;el.className=cls;return el;};
function links(s){return [...new Set([...s.numbers].flatMap(candidates))].filter(k=>orders.has(k));}
function ingest(data){
 for(const r of [...data.rows.filter(r=>'sessionid' in r),...(data.heads||[])]){
  const sid=String(r.sessionid||''),key=sid.trim()?sid:'@row:'+r.id;
  let s=sessions.get(key);if(!s){s={key,sid,heads:new Map(),items:new Map(),numbers:new Set(),email:'',date:''};sessions.set(key,s);}
  s.heads.set(String(r.id),r);if(r.timestamp>=s.date){s.date=r.timestamp;s.email=r.email||'';}
  if(/^[1-9][0-9]*$/.test(String(r.ordernumber)))s.numbers.add(String(r.ordernumber));
 }
 for(const i of data.items||[]){const s=sessions.get(String(i.session_identifier));if(s)s.items.set(String(i.id),i);}
 for(const r of [...data.rows.filter(r=>'identifikation' in r),...(data.linked||[])]){
  const key=orderKey(r);let o=orders.get(key);if(!o){o={key,rows:new Map(),date:'',email:'',inRange:false};orders.set(key,o);}
  o.rows.set(String(r.id),r);if(r.timestamp>=o.date){o.date=r.timestamp;o.email=r.email||'';}
  if(r.timestamp>=bounds.since && r.timestamp<=bounds.until)o.inRange=true;
 }
}
function controls(){
 $('sl-load').disabled=busy;$('sl-from').disabled=busy;$('sl-to').disabled=busy;
 $('sl-pause').hidden=!busy;$('sl-pause').disabled=paused;
 $('sl-resume').hidden=busy || (cursors.sessions.done && cursors.orders.done);
}
function details(items,format){const d=document.createElement('details');d.append(node('summary',items.length+' Position(en) anzeigen'));for(const r of items)d.append(node('p',format(r)));return d;}
function viewLists(){
 const search=$('sl-search').value.trim().toLowerCase();
 let left=[...sessions.values()].sort((a,b)=>b.date.localeCompare(a.date)||a.key.localeCompare(b.key));
 let right=[...orders.values()].sort((a,b)=>b.date.localeCompare(a.date)||a.key.localeCompare(b.key));
 if(search){left=left.filter(s=>[s.sid,s.email,...s.numbers].join(' ').toLowerCase().includes(search));const related=new Set(left.flatMap(links));right=right.filter(o=>related.has(o.key)||[o.key,o.email].join(' ').toLowerCase().includes(search));}
 if($('sl-gaps').checked)left=left.filter(s=>!links(s).length);
 return {left,right};
}
function render(){
 const {left,right}=viewLists();const owners=new Map();for(const s of sessions.values())for(const k of links(s)){if(!owners.has(k))owners.set(k,[]);owners.get(k).push(s.key);}
 const visible={};
 for(const side of ['left','right']){
  const list=side==='left'?left:right;pages[side]=Math.min(pages[side],Math.max(0,Math.ceil(list.length/size)-1));
  visible[side]=list.slice(pages[side]*size,(pages[side]+1)*size);const container=$('sl-'+side);container.replaceChildren();
  $('sl-'+side+'-count').textContent='('+list.length+')';$('sl-'+side+'-page').textContent='Seite '+(pages[side]+1)+' / '+Math.max(1,Math.ceil(list.length/size));
  $('sl-'+side+'-prev').disabled=pages[side]===0;$('sl-'+side+'-next').disabled=(pages[side]+1)*size>=list.length;
  if(!list.length)container.append(node('p',busy?'Noch keine Daten geladen.':'Keine Treffer im geladenen Stand.','sl-empty'));
  for(const entry of visible[side]){
   const card=node('article','', 'sl-card');card.dataset.key=entry.key;
   if(side==='left'){
    const matches=links(entry),ambiguous=matches.length>1 || entry.numbers.size>1 || matches.some(k=>(owners.get(k)||[]).length>1);
    card.classList.add(matches.length?(ambiguous?'sl-ambiguous':'sl-linked'):'sl-missing');
    card.append(node('strong',entry.date+' · '+(entry.email||'E-Mail fehlt')),node('p',entry.sid||'Session-ID fehlt','sl-muted'),node('p','Bestellnummer: '+([...entry.numbers].join(', ')||'nicht vergeben')));
    card.append(node('p',matches.length?(ambiguous?'Mehrdeutige Zuordnung':'z2-Verbindung vorhanden'):(failed?'Unvollständiger Lauf – Zuordnung noch offen':!cursors.sessions.done?'Zuordnung wird geladen …':entry.numbers.size?'Kein z2-Nachweis für die Bestellnummer':'Offener/ungeklärter Warenkorb ohne Bestellnummer'),'sl-badge'));
    card.append(node('p',entry.heads.size+' Session-Einträge · '+entry.items.size+' Artikelpositionen','sl-muted'));
    card.append(details([...entry.items.values()],r=>String(r.item_id)+' · Menge '+r.amount));
    if(entry.sid){const a=node('a','Session-Details','d-inline-block mt-2');a.href='base_data.php?session='+encodeURIComponent(entry.sid);a.target='_blank';a.rel='noopener';card.append(a);}
    for(const key of matches){const btn=node('button','↗ '+key,'btn btn-sm btn-outline-secondary ms-2 mt-2');btn.type='button';btn.onclick=()=>{const index=viewLists().right.findIndex(o=>o.key===key);if(index>=0){pages.right=Math.floor(index/size);selected=key;render();}};card.append(btn);}
   }else{
    card.classList.add(owners.has(entry.key)?'sl-linked':'sl-ambiguous');if(selected===entry.key)card.classList.add('sl-highlight');
    card.append(node('strong',entry.key.startsWith('@row:')?'Ohne Identifikation · z2-ID '+entry.key.slice(5):entry.key),node('p',entry.date+' · '+(entry.email||'E-Mail fehlt')));
    card.append(node('p',!entry.inRange?'Passende Bestellung außerhalb des Zeitraums':owners.has(entry.key)?'Mit Shopping-Session verbunden':'Keine Shopping-Session im geladenen Zeitraum zugeordnet','sl-badge'));
    card.append(details([...entry.rows.values()],r=>'z2 #'+r.id+' · '+r.medium+' · Menge '+r.anzahlprivate+' · '+Number(r.betrag||0).toLocaleString('de-DE',{style:'currency',currency:'EUR'})));
    const a=node('a','Bestellung öffnen','d-inline-block mt-2');a.href='bestellungen.php?action=view&id='+encodeURIComponent([...entry.rows.values()][0].id);a.target='_blank';a.rel='noopener';card.append(a);
   }
   container.append(card);
  }
 }
 requestAnimationFrame(draw);
}
function draw(){
 const svg=$('sl-lines').querySelector('svg'),box=$('sl-lines').getBoundingClientRect();svg.replaceChildren();
 if(!box.width)return;
 const rights=new Map([...$('sl-right').children].filter(e=>e.dataset.key).map(e=>[e.dataset.key,e]));
 for(const el of $('sl-left').children){const s=sessions.get(el.dataset.key);if(!s)continue;const matches=links(s);
  for(const key of matches){const target=rights.get(key);if(!target)continue;
   const y1=el.getBoundingClientRect().top-box.top+30,y2=target.getBoundingClientRect().top-box.top+30;
   const path=document.createElementNS('http://www.w3.org/2000/svg','path');path.setAttribute('d',`M 0 ${y1} C ${box.width*.45} ${y1}, ${box.width*.55} ${y2}, ${box.width} ${y2}`);path.setAttribute('class','sl-edge'+(el.classList.contains('sl-ambiguous')?' sl-many':''));
   const title=document.createElementNS('http://www.w3.org/2000/svg','title');title.textContent=s.sid+' → '+key;path.append(title);svg.append(path);
  }
 }
}
async function run(fresh){
 if(busy)return;
 if(fresh){
  if(!$('sl-form').reportValidity())return;if($('sl-from').value>$('sl-to').value){$('sl-status').textContent='Von darf nicht nach Bis liegen.';return;}
  bounds={from:$('sl-from').value,to:$('sl-to').value};bounds.since=bounds.from.replace('T',' ')+':00';bounds.until=bounds.to.replace('T',' ')+':59';
  sessions=new Map();orders=new Map();pages={left:0,right:0};selected='';
  cursors={sessions:{time:'',id:'9223372036854775807',done:false},orders:{time:'',id:'9223372036854775807',done:false}};
 }
 busy=true;paused=false;failed=false;controls();render();
 try{
  while(!cursors.sessions.done || !cursors.orders.done){
   for(const side of ['sessions','orders']){
    const cursor=cursors[side];if(cursor.done)continue;
    $('sl-status').textContent='Lädt '+(side==='sessions'?'Shopping-Sessions':'z2-Bestellungen')+' … '+sessions.size+' Sessions · '+orders.size+' Bestellungen';
    const response=await fetch('shopping_verbindungen.php?action=page',{method:'POST',credentials:'same-origin',body:new URLSearchParams({csrf_token:window.shoppingLinksConfig.csrf,from:bounds.from,to:bounds.to,side,cursor_time:cursor.time,cursor_id:String(cursor.id)}),signal:AbortSignal.timeout(30000)});
    let data;try{data=await response.json();}catch{throw new Error('Ungültige Serverantwort (HTTP '+response.status+'). Bitte Anmeldung oder Serverprotokoll prüfen.');}
    if(!response.ok || data.error)throw new Error(data.error||'HTTP '+response.status);
    if(!Array.isArray(data.rows)||typeof data.done!=='boolean')throw new Error('Unvollständige Antwort.');
    if(!data.done && (data.cursor_time===cursor.time && String(data.cursor_id)===String(cursor.id)))throw new Error('Kein Fortschritt – Laden angehalten.');
    ingest(data);cursors[side]={time:data.cursor_time,id:data.cursor_id,done:data.done};render();if(paused)break;
   }
   if(paused)break;
  }
  $('sl-status').textContent=(paused?'Pausiert. ':'Vollständig geladen. ')+sessions.size+' Sessions · '+orders.size+' z2-Bestellungen. Verbindungen gelten für den geladenen Prüfstand.';
 }catch(e){failed=true;$('sl-status').textContent='Laden angehalten: '+(e.name==='TimeoutError'?'Zeitlimit erreicht.':e.message)+' Noch nicht vollständig geladen.';}
 finally{busy=false;controls();render();}
}
$('sl-form').addEventListener('submit',e=>{e.preventDefault();run(true);});$('sl-pause').onclick=()=>{paused=true;controls();};$('sl-resume').onclick=()=>run(false);
for(const side of ['left','right'])for(const [dir,delta] of [['prev',-1],['next',1]])$('sl-'+side+'-'+dir).onclick=()=>{pages[side]+=delta;render();};
for(const id of ['sl-search','sl-gaps'])$(id).addEventListener('input',()=>{pages={left:0,right:0};render();});
new ResizeObserver(draw).observe($('sl-board'));$('sl-board').addEventListener('toggle',()=>requestAnimationFrame(draw),true);window.addEventListener('resize',draw);
run(true);
})();
