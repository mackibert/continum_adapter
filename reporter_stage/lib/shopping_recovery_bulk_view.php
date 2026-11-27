<?php
declare(strict_types=1);

function shoppingRecoveryBulkRender(string $job,string $csrf): void
{
?>
<div class="card p-3 my-3" id="sr-bulk">
    <div class="d-flex align-items-center gap-3 flex-wrap">
        <button type="button" class="btn btn-danger" id="sr-bulk-submit" disabled>Auswahl als z2 anlegen</button>
        <span id="sr-bulk-count">0 ausgewählt</span>
    </div>
    <p class="small mt-2 mb-0">Die Auswahl gilt für diese Listenseite (maximal 50 Einträge). Der Button prüft jede ausgewählte Bestellung erneut,
        legt die fehlenden z2-Positionen an. BC-Übertragung erfolgt separat. Keine Bestätigungsmail.
        Bitte den Tab bis zum Ende der Sammelverarbeitung geöffnet lassen. Die nächste Bestellung startet nach bestätigter z2-Anlage.</p>
    <p id="sr-bulk-progress" class="mt-2 mb-0" role="status" aria-live="polite"></p>
    <ul id="sr-bulk-results" class="small mt-2 mb-0"></ul>
</div>
<script>
(()=>{
    const base=<?= json_encode(['job'=>$job,'csrf_token'=>$csrf],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    const boxes=[...document.querySelectorAll('.sr-bulk-choice')];
    const all=document.getElementById('sr-bulk-all'), button=document.getElementById('sr-bulk-submit');
    const progress=document.getElementById('sr-bulk-progress'), results=document.getElementById('sr-bulk-results');
    let busy=false;
    function update() {
        const available=boxes.filter(b=>!b.dataset.finished), selected=available.filter(b=>b.checked);
        document.getElementById('sr-bulk-count').textContent=selected.length+' ausgewählt';
        button.disabled=busy||selected.length===0;
        all.disabled=busy||available.length===0;
        all.checked=available.length>0&&selected.length===available.length;
        all.indeterminate=selected.length>0&&selected.length<available.length;
        for(const box of boxes) box.disabled=busy||!!box.dataset.finished;
    }
    all.addEventListener('change',()=>{for(const box of boxes) if(!box.disabled) box.checked=all.checked; update();});
    boxes.forEach(box=>box.addEventListener('change',update));
    async function call(action,id,extra={}) {
        const controller=new AbortController(), timer=setTimeout(()=>controller.abort(),45000);
        try {
            const response=await fetch('shopping_abgleich.php?action='+action,{method:'POST',credentials:'same-origin',signal:controller.signal,
                headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({...base,id,...extra})});
            let data;
            try { data=await response.json(); } catch { throw new Error('Antwort unklar. Status in den Details prüfen und Auswahl erneut starten.'); }
            if(!response.ok||data.error) {
                const error=new Error(data.error||'Aktion fehlgeschlagen.');
                error.stop=response.status!==409; throw error;
            }
            return data;
        } catch(error) {
            if(error.stop===undefined) error.stop=true;
            if(error.name==='AbortError') error.message='Zeitlimit erreicht. Status in den Details prüfen; die Anlage könnte bereits erfolgt sein.';
            throw error;
        } finally {clearTimeout(timer);}
    }
    function show(box,text) {
        let li=document.getElementById('sr-bulk-result-'+box.value);
        if(!li) {li=document.createElement('li');li.id='sr-bulk-result-'+box.value;results.appendChild(li);}
        li.replaceChildren();
        const link=document.createElement('a');
        link.href='shopping_abgleich.php?'+new URLSearchParams({job:base.job,kind:'session',id:box.value})+'#sa-recovery';
        link.textContent=box.dataset.label;li.append(link,document.createTextNode(': '+text));
    }
    button.addEventListener('click',async()=>{
        if(busy) return;
        const selected=boxes.filter(b=>b.checked&&!b.dataset.finished);
        if(!selected.length) return;
        busy=true;update();let handled=0, stopped=false;
        try {
            for(const box of selected) {
                progress.textContent='Bestellung '+(handled+1)+' von '+selected.length+' wird geprüft und ausgelöst …';
                try {
                    // Reuse the exact single-order checks, signed preview and idempotent creation.
                    let data=await call('recover_preview',box.value);
                    if(!data.workflow) data=await call('recover_create',box.value,{fingerprint:data.fingerprint,proof:data.proof,at:data.at});
                    let w=data.workflow;
                    if(!w||!Array.isArray(w.z2_ids)) throw new Error('Ergebnis unklar. Details prüfen.');
                    show(box,'z2 angelegt/vorhanden ('+w.identifikation+'). BC-Übertragung separat.');
                    box.dataset.finished='1';box.checked=false;
                } catch(error) {
                    show(box,error.message);
                    if(error.stop!==false) {stopped=true;break;}
                }
                handled++;
            }
            progress.textContent=stopped?'Sammelverarbeitung angehalten. Details zum unklaren Ergebnis prüfen. Die verbleibende Auswahl bleibt erhalten.':
                handled+' ausgewählte Bestellungen bearbeitet. Ergebnis je Bestellung siehe unten; Übertragung im Bereich BC-Übertragung starten.';
        } finally {busy=false;update();}
    });
    window.addEventListener('beforeunload',event=>{if(busy){event.preventDefault();event.returnValue='';}});
    update();
})();
</script>
<?php
}
