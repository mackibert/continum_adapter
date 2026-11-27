<?php
declare(strict_types=1);
function shoppingRecoveryRender(array $record,string $job,string $csrf): void
{
    $cart=($record['state']??'')==='open';
    ?>
    <section id="sa-recovery" class="card p-3 mt-4">
        <h2 class="h5"><?= $cart?'Als z2-Bestellung anlegen':'Fehlende Bestellung auslösen' ?></h2>
        <p>Die Vorschau liest die aktuellen Shopping-Daten erneut. Nach Bestätigung werden die fehlenden z2-Positionen gemeinsam gespeichert.
            Ohne Bestellnummer wird eine neue vergeben. Vorhandene Positionen werden nicht doppelt angelegt.</p>
        <p class="small text-muted">Keine E-Mail. BC-Übertragung erfolgt separat im Bereich BC-Übertragung.</p>
        <div><button id="sr-preview" class="btn btn-outline-primary">Aktuelle Bestellung prüfen</button></div>
        <p id="sr-message" class="mt-3" role="status" aria-live="polite"></p>
        <div id="sr-plan" hidden>
            <dl class="row"><dt class="col-sm-3">Bestellnummer</dt><dd id="sr-ident" class="col-sm-9"></dd>
                <dt class="col-sm-3">E-Mail-Adresse</dt><dd id="sr-recipient" class="col-sm-9"></dd>
                <dt class="col-sm-3">Lieferadresse</dt><dd id="sr-address" class="col-sm-9"></dd>
                <dt class="col-sm-3">Zahlungsart</dt><dd id="sr-payment" class="col-sm-9"></dd>
                <dt class="col-sm-3">Mitglied / BA</dt><dd id="sr-membership" class="col-sm-9"></dd>
                <dt class="col-sm-3">BC-Ziel</dt><dd id="sr-target" class="col-sm-9"></dd></dl>
            <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Artikel</th><th>Menge</th><th>Artikelbetrag</th></tr></thead><tbody id="sr-lines"></tbody></table></div>
            <p class="small">Beträge stammen aus den Shopping-Positionen. Versandkosten sind nicht im Artikelbetrag enthalten.</p>
            <button id="sr-confirm" class="btn btn-danger">Jetzt als z2-Bestellung anlegen</button>
        </div>
        <div id="sr-status" hidden>
            <dl class="row"><dt class="col-sm-3">z2-Bestellung</dt><dd id="sr-created" class="col-sm-9"></dd>
                <dt class="col-sm-3">Business Central</dt><dd id="sr-bc" class="col-sm-9"></dd></dl>
            <a id="sr-order-link" class="btn btn-outline-primary btn-sm">Bestellung und Verlauf öffnen</a>
            <button id="sr-refresh" class="btn btn-outline-secondary btn-sm">Status aktualisieren</button>
            <a id="sr-transfer-link" class="btn btn-outline-secondary btn-sm">BC-Übertragung öffnen</a>
            <p class="small text-muted mt-2">Die Analyse oben zeigt den Stand vor der Anlage. Für aktuelle Ergebnisse die Prüfung neu starten.</p>
        </div>
    </section>
    <script>
    (()=>{
        const cart=<?= $cart?'true':'false' ?>;
        const base=<?= json_encode(['job'=>$job,'id'=>$record['id'],'csrf_token'=>$csrf],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
        const el=id=>document.getElementById(id), msg=el('sr-message');
        let preview=null, busy=false, timer=null, polls=0;
        const names={manual:'Separat prüfen',queued:'Vorgemerkt',waiting:'Wartet auf BC',running:'Läuft',sent:'Bestätigt',review:'Verlauf prüfen',unknown:'Ergebnis unklar – Protokoll prüfen'};
        async function call(action,extra={}) {
            if(cart) action=action.replace('recover_','cart_');
            const response=await fetch('shopping_abgleich.php?action='+action,{method:'POST',credentials:'same-origin',
                headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({...base,...extra})});
            let data; try { data=await response.json(); } catch { throw new Error('Antwort unklar. Bitte Status aktualisieren, bevor Sie erneut auslösen.'); }
            if (!response.ok || data.error) throw new Error(data.error||'Aktion fehlgeschlagen.');
            return data;
        }
        function showStatus(w) {
            clearTimeout(timer); el('sr-plan').hidden=true; el('sr-preview').hidden=true; el('sr-status').hidden=false;
            el('sr-created').textContent=w.identifikation+' · z2-IDs '+w.z2_ids.join(', ');
            el('sr-bc').textContent=names[w.bc]||w.bc;
            msg.textContent=w.message;
            el('sr-order-link').href='bestellungen.php?action=view&id='+encodeURIComponent(w.z2_ids[0]);
            el('sr-transfer-link').href='orderstatus.php?'+new URLSearchParams({q:w.identifikation,exact:'1'});

        }
        async function refresh() {
            try { const data=await call('recover_status'); if (data.workflow) showStatus(data.workflow); }
            catch(error) { msg.textContent=error.message; }
        }
        async function perform(button,work) {
            if(busy) return; busy=true; button.disabled=true;
            try { await work(); } catch(error) { msg.textContent=error.message; }
            finally { busy=false; button.disabled=false; }
        }
        el('sr-preview').addEventListener('click',()=>perform(el('sr-preview'),async()=>{
            preview=null; el('sr-plan').hidden=true; msg.textContent='Aktuelle Daten und vorhandene z2-Positionen werden geprüft …';
            const data=await call('recover_preview');
            if(data.workflow) { showStatus(data.workflow); return; }
            preview=data;
            const p=data.preview;
            el('sr-ident').textContent=cart?'Wird bei Anlage vergeben':p.identifikation; el('sr-recipient').textContent=p.recipient;
            el('sr-address').textContent=[p.full_name,p.address.strasse,p.address.plz,p.address.ort,p.address.land].join(' · ');
            el('sr-payment').textContent=p.payment; el('sr-target').textContent=data.target;
            const m=p.membership;
            el('sr-membership').textContent=m?.state==='ba'?'BA-Referenz · '+m.ba_member_ids.join(', ')
                :m?.state==='member'?'Mitglied · '+m.member_ids.join(', ')+' · ausschließlich Katalog item'
                :'Keine BA-Referenz nachgewiesen · ausschließlich Katalog item';
            el('sr-lines').replaceChildren();
            for(const line of p.lines) {
                const tr=document.createElement('tr');
                for(const value of [line.name+' ('+line.item_id+')',line.qty,Number(line.line).toLocaleString('de-DE',{style:'currency',currency:'EUR'})]) {
                    const td=document.createElement('td'); td.textContent=value; tr.appendChild(td);
                }
                el('sr-lines').appendChild(tr);
            }
            el('sr-plan').hidden=false;
            msg.textContent='Bitte Adresse, Zahlungsart und Positionen prüfen. Die Bestätigung legt die z2-Bestellung an.';
        }));
        el('sr-confirm').addEventListener('click',()=>perform(el('sr-confirm'),async()=>{
            if(!preview) return;
            msg.textContent='Bestellung wird erneut geprüft und angelegt …';
            const data=await call('recover_create',{fingerprint:preview.fingerprint,proof:preview.proof,at:preview.at});
            preview=null; showStatus(data.workflow);
        }));
        el('sr-refresh').addEventListener('click',()=>{polls=0;refresh();});
        refresh();
    })();
    </script>
    <?php
}
