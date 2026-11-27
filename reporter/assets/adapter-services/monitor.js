(() => {
    'use strict';
    const $ = id => document.getElementById(`am-${id}`);
    if (!$('live')) return;
    const labels = {login:'Login', logout:'Logout', access:'Zugriffe / Daten', password:'Passwort', shop:'Shop-Sessions', basket:'Warenkorb', checkout:'Bestellabschluss', consultation:'Sprechstunde'};
    const fmt = (n, digits=0) => n == null ? '—' : Number(n).toLocaleString('de-DE', {maximumFractionDigits:digits});
    const time = n => n == null ? '—' : new Date(n*1000).toLocaleTimeString('de-DE');
    const text = (id, value) => { $(id).textContent = value; };
    const el = (tag, value, className) => { const node=document.createElement(tag); if(value!=null) node.textContent=value; if(className) node.className=className; return node; };
    let paused=false, timer, controller, stateController, generation=0, snapshot=null, lastState=0, failures=0;
    const state = (name, message) => { $('live').dataset.state=name; text('live', message); };
    async function fetchData(params, signal) {
        const url=new URL('adapter_services.php',window.location.href);
        Object.entries(params).forEach(([key,value])=>url.searchParams.set(key,value));
        const response=await fetch(url,{credentials:'same-origin',cache:'no-store',signal,headers:{Accept:'application/json'}});
        if(response.redirected || !(response.headers.get('content-type')||'').includes('application/json')) throw new Error('Admin-Sitzung abgelaufen oder Zugriff verweigert. Bitte erneut anmelden.');
        const data=await response.json();
        if(!response.ok) throw new Error(`${data.error||'Monitoring nicht verfügbar.'}${data.reference?' Referenz: '+data.reference:''}`);
        return data;
    }
    function chart(id, series, latency=false) {
        const box=$(id); box.replaceChildren();
        if(!series.some(b=>b.requests)) { box.append(el('p','Keine Anfragen im gewählten Zeitraum.','text-muted small pt-4')); return; }
        const ns='http://www.w3.org/2000/svg';
        const svg=document.createElementNS(ns,'svg'); svg.setAttribute('viewBox','0 0 760 160'); svg.setAttribute('preserveAspectRatio','none'); svg.setAttribute('aria-hidden','true');
        const make=(name, attrs)=>{const node=document.createElementNS(ns,name); Object.entries(attrs).forEach(([k,v])=>node.setAttribute(k,v));svg.append(node);return node;};
        const max=Math.max(1,...series.map(b=>latency?(b.avg_ms||0):b.requests));
        [0,.5,1].forEach(f=>{ const y=140-f*125;make('line',{x1:42,x2:758,y1:y,y2:y,stroke:'#e8eef6','stroke-width':1}); const t=make('text',{x:0,y:y+4,fill:'#748398','font-size':10}); t.textContent=fmt(max*f,latency?0:1); });
        series.forEach((b,i)=>{
            const x=46+i*23.7;
            const count=latency?b.avg_ms:b.requests;
            if(count==null || !b.requests) return;
            const height=Math.max(1,count/max*125);
            const bar=make('rect',{x,y:140-height,width:17,height,rx:2,fill:latency?'#7992bd':'#3774e7'});
            const title=document.createElementNS(ns,'title');title.textContent=`${time(b.at)}: ${fmt(count,1)} ${latency?'ms':'Anfragen'} · ${b.failures} fehlgeschlagen`;bar.append(title);
            if(!latency && b.failures) { const h=Math.max(1,b.failures/max*125);make('rect',{x,y:140-h,width:17,height:h,rx:2,fill:'#dc3545'}); }
        });
        box.append(svg);box.setAttribute('aria-label',`${latency?'Mittlere Antwortzeit':'Zugriffe'} in 30 Intervallen, Maximum ${fmt(max,1)} ${latency?'Millisekunden':'Anfragen'}. Details in der Endpunkt- und Ereignistabelle.`);
    }
    function emptyRow(body, columns, message) { const tr=el('tr'); const td=el('td',message,'text-muted');td.colSpan=columns;tr.append(td);body.append(tr); }
    function render(data) {
        snapshot=data; $('export').disabled=false;
        const s=data.summary, a=data.activities;
        text('requests',fmt(s.requests));text('rate',`${fmt(s.requests_per_min,2)} Anfragen / Minute im gewählten Zeitraum`);
        text('logins',fmt(a.login?.success||0));text('login-fail',`${fmt(a.login?.failure||0)} fehlgeschlagene Login-Aufrufe`);
        text('logouts',fmt(a.logout?.success||0));text('failure-pct',s.failure_pct==null?'—':fmt(s.failure_pct,2)+' %');
        text('failures',`${fmt(s.failures)} fehlgeschlagen · ${fmt(s.server_errors)} HTTP 5xx`);
        text('p95',s.p95_ms==null?'—':fmt(s.p95_ms,1)+' ms');text('percentiles',`p50 ${fmt(s.p50_ms,1)} · p99 ${fmt(s.p99_ms,1)} · max ${fmt(s.max_ms,1)} ms`);
        text('shops',fmt(a.shop?.requests||0));text('shop-success',`${fmt(a.shop?.success||0)} erfolgreich · ${fmt(a.shop?.failure||0)} fehlgeschlagen`);
        let coverage=data.first_at==null?'Noch keine REST-Anfrage erfasst. Diese Ansicht erzeugt selbst keine Service-Aufrufe.':`Erhaltene Messdaten ab ${new Date(data.first_at*1000).toLocaleString('de-DE')} · letzter Service-Aufruf ${time(data.last_at)} · letzter Healthcheck ${time(data.last_health_at)}.`;
        if(data.capacity_limited) coverage+=' Speichergrenze erreicht: Frühere Ereignisse können fehlen; Kennzahlen beziehen sich auf die erhaltenen Daten.';
        coverage+=' Erfassung ab Installation · Live-Abfrage alle 3 Sekunden.';
        text('coverage',coverage);
        const incidents=$('incidents');incidents.replaceChildren();
        if(s.server_errors) incidents.append(el('div',`${fmt(s.server_errors)} Serverfehler im gefilterten Zeitraum. Betroffene Endpunkte und Fehlerreferenzen stehen unten.`, 'alert alert-danger mb-2'));
        if(s.requests>=20 && s.failure_pct>=5) incidents.append(el('div',`Erhöhte Fehlerquote: ${fmt(s.failure_pct,2)} % bei ${fmt(s.requests)} Anfragen (Hinweisschwelle: 5 % ab 20 Anfragen).`,'alert alert-warning mb-2'));
        if(s.p95_ms>=1000) incidents.append(el('div',`Langsame Antworten: p95 ${fmt(s.p95_ms,0)} ms; ${fmt(s.slow)} Anfragen benötigen mindestens 1 Sekunde.`,'alert alert-warning mb-2'));
        chart('traffic-chart',data.series);chart('latency-chart',data.series,true);
        text('chart-start',time(data.at-data.window));text('chart-end',time(data.at));
        const activities=$('activities');activities.replaceChildren();
        Object.entries(labels).forEach(([key,label])=>{const x=a[key]||{requests:0,success:0,failure:0};const row=el('div',null,'am-activity');row.append(el('span',label),el('strong',`${fmt(x.success)} / ${fmt(x.failure)}`));const bar=el('div',null,'am-activity-bar');const fill=el('span');fill.style.width=(s.requests?100*x.requests/s.requests:0)+'%';bar.append(fill);row.append(bar);activities.append(row);});
        const statuses=$('statuses');statuses.replaceChildren();Object.entries(data.statuses).forEach(([code,count])=>statuses.append(el('span',`${code} · ${fmt(count)}`,`am-status${Number(code)>=400?' bad':''}`)));if(!Object.keys(data.statuses).length) statuses.append(el('span','Keine Statuscodes','text-muted small'));
        const routeSelect=$('route'), selected=routeSelect.value;
        const options=new Set([...routeSelect.options].map(o=>o.value).filter(Boolean));data.routes.forEach(r=>options.add(r.route));
        routeSelect.replaceChildren(el('option','Alle Endpunkte'));routeSelect.firstChild.value='';
        [...options].sort().forEach(r=>{const o=el('option',r);o.value=r;routeSelect.append(o);});routeSelect.value=selected;
        const routes=$('routes');routes.replaceChildren();
        data.routes.forEach(r=>{const tr=el('tr');const cell=el('td');const button=el('button',r.route,'btn btn-link p-0');button.type='button';button.addEventListener('click',()=>{routeSelect.value=r.route;restart();});cell.append(button);tr.append(cell);[fmt(r.requests),fmt(100*r.failures/r.requests,1)+' %',fmt(r.server_errors),fmt(r.avg_ms,1),fmt(r.p95_ms,1),time(r.last_at)].forEach(v=>tr.append(el('td',v)));routes.append(tr);});
        if(!data.routes.length) emptyRow(routes,7,'Keine Endpunktaufrufe für diese Filter.');
        const events=$('events');const oldScroll=events.parentElement.parentElement.scrollTop;events.replaceChildren();
        data.events.forEach(e=>{const tr=el('tr');tr.append(el('td',time(e.at)),el('td',labels[e.kind]||e.kind));const route=el('td');route.append(el('code',e.route));tr.append(route,el('td',e.status));const result=el('td');result.append(el('span',e.outcome==='success'?'Erfolgreich':'Fehlgeschlagen',`am-result${e.outcome==='failure'?(e.status>=500?' bad':' warn'):''}`));tr.append(result,el('td',fmt(e.ms,1)+' ms'));const reference=el('td');reference.append(el('code',e.reference||e.id));tr.append(reference);events.append(tr);});
        if(!data.events.length) emptyRow(events,7,'Keine Ereignisse für diese Filter.');
        events.parentElement.parentElement.scrollTop=oldScroll;
    }
    async function refreshState() {
        lastState=Date.now(); stateController=new AbortController();const timeout=setTimeout(()=>stateController?.abort(),12000);
        try {
            const data=await fetchData({monitor:'state'},stateController.signal);
            Object.entries(data.values).forEach(([key,value])=>{const id=key.replaceAll('_','-');if($(id)) text(id,fmt(value));});
            text('mail-oldest',data.values.mail_oldest_at==null?(data.unavailable.includes('mail_oldest_at')?'Ältester Auftrag: nicht verfügbar':'Kein ausstehender Auftrag'):`Ältester Auftrag: ${new Date(data.values.mail_oldest_at*1000).toLocaleString('de-DE')}`);
            text('state-time',`Stand ${time(data.at)}`);
            const warnings=[];if(data.unavailable.length) warnings.push('Einzelne Bestandszahlen sind nicht verfügbar. Tabellen und Migrationen prüfen.');
            if(data.values.mail_exhausted>0) warnings.push(`${fmt(data.values.mail_exhausted)} E-Mails haben die maximale Versuchszahl erreicht.`);
            if(data.values.mail_oldest_at && Date.now()/1000-data.values.mail_oldest_at>900) warnings.push('Mail-Warteschlange: ältester Auftrag wartet länger als 15 Minuten.');
            $('state-error').hidden=!warnings.length; text('state-error',warnings.join(' '));
        } catch(error) {
            ['valid-sessions','session-subjects','shop-sessions-total','completed-orders-24h','mail-pending','mail-exhausted'].forEach(id=>text(id,'—'));
            text('state-time','Bestand nicht verfügbar');text('mail-oldest','Ältester Auftrag: —');$('state-error').hidden=false;
            text('state-error',error.name==='AbortError'?'Zeitüberschreitung bei der Bestandsabfrage.':error.message);
        } finally { clearTimeout(timeout);stateController=null; }
    }
    async function refresh() {
        if(paused || document.hidden) return;
        const ticket=++generation; controller=new AbortController();const timeout=setTimeout(()=>controller?.abort(),12000);
        try {
            const params={monitor:'live',window:$('window').value,kind:$('kind').value,outcome:$('outcome').value,route:$('route').value};
            const data=await fetchData(params,controller.signal);
            if(ticket!==generation) return;
            render(data);failures=0;$('error').hidden=true;state('live',`Live · Stand ${time(data.at)}`);
        } catch(error) {
            if(ticket!==generation) return;
            failures++;state('error','Live-Verbindung unterbrochen');$('error').hidden=false;
            text('error',`${error.name==='AbortError'?'Zeitüberschreitung bei der Monitoring-Abfrage.':error.message} Angezeigte Messwerte werden nicht mehr aktualisiert.`);
        } finally {
            clearTimeout(timeout);
            if(ticket===generation && !paused && !document.hidden) timer=setTimeout(refresh,Math.min(30000,3000*Math.max(1,failures)));
        }
        if(!paused && !document.hidden && !stateController && Date.now()-lastState>=30000) refreshState();
    }
    function restart() { clearTimeout(timer);generation++;controller?.abort();if(!paused&&!document.hidden) refresh(); }
    ['window','kind','outcome','route'].forEach(id=>$(id).addEventListener('change',restart));
    $('reset').addEventListener('click',()=>{['kind','outcome','route'].forEach(id=>$(id).value='');restart();});
    $('pause').addEventListener('click',()=>{paused=!paused;text('pause',paused?'Fortsetzen':'Pausieren');$('pause').setAttribute('aria-pressed',String(paused));if(paused){clearTimeout(timer);generation++;controller?.abort();state('paused','Live-Aktualisierung pausiert');}else restart();});
    $('export').addEventListener('click',()=>{if(!snapshot)return;const blob=new Blob([JSON.stringify(snapshot,null,2)],{type:'application/json'});const url=URL.createObjectURL(blob);const a=el('a');a.href=url;a.download=`adapter-monitoring-${new Date(snapshot.at*1000).toISOString().replaceAll(':','-')}.json`;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);});
    document.addEventListener('visibilitychange',()=>{if(document.hidden){clearTimeout(timer);generation++;controller?.abort();if(!paused)state('paused','Aktualisierung im Hintergrund pausiert');}else restart();});
    refresh();
})();
