<?php
declare(strict_types=1);
require_once __DIR__.'/shopping_recovery.php';

/** Direct BC GET, with explicit unknown on authorization/network/schema problems. */
function shoppingBcPresence(array $orders, ?callable $fetch=null): array
{
    if (!$orders) return ['status'=>'review','message'=>'Keine z2-Positionen für die BC-Kontrolle.'];
    $identifiers=array_unique(array_column($orders,'identifikation'));
    if (count($identifiers)!==1) return ['status'=>'review','message'=>'Mehrdeutige Bestellzuordnung.'];
    $ident=(string)reset($identifiers);
    try {
        if ($fetch===null) {
            require_once dirname(__DIR__).'/bc_member_lookup.php';
            $config=bcmlConfig(['timeout'=>8,'connect_timeout'=>3]);
            $token=bcmlToken($config);
            $url=env('ORDER_SYNC_BC_API_URL','https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)/orders');
            if (parse_url($url,PHP_URL_SCHEME)!=='https' || parse_url($url,PHP_URL_HOST)!=='api.businesscentral.dynamics.com' || parse_url($url,PHP_URL_QUERY)!==null) {
                throw new RuntimeException('Invalid BC endpoint');
            }
            $fetch=static fn(string $filter)=>bcmlHttpJson(rtrim($url,'/').'?'.http_build_query(['$filter'=>$filter,'$top'=>101]),$token,$config['timeouts']);
        }
        $response=$fetch("identifikation eq '".str_replace("'","''",$ident)."'");
        if (!isset($response['value']) || !is_array($response['value']) || isset($response['@odata.nextLink'])) throw new RuntimeException('Incomplete BC response');
        $rows=$response['value'];$present=[];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'],$row['identifikation']) || (string)$row['identifikation']!==$ident) throw new RuntimeException('BC schema or filter mismatch');
            $id=(string)$row['id'];
            if (!ctype_digit($id) || (int)$id<1) throw new RuntimeException('BC source ID contract unavailable');
            if (isset($present[$id])) throw new RuntimeException('Duplicate BC ID');
            $present[$id]=$row;
        }
        $missing=[];
        foreach ($orders as $order) {
            $id=(string)$order['id'];
            if (!isset($present[$id])) {$missing[]=$id;continue;}
            $row=$present[$id];
            // API records are per z2 position, keyed by the transmitted source ID.
            if (!isset($row['anzahlprivate'],$row['medium'],$row['betrag']) || !is_numeric($row['anzahlprivate']) || !is_numeric($row['betrag'])) throw new RuntimeException('BC position schema unavailable');
            if ((int)$row['anzahlprivate']!==(int)$order['anzahlprivate'] || (string)$row['medium']!==(string)$order['medium'] || abs((float)$row['betrag']-(float)$order['betrag'])>=0.011) {
                return ['status'=>'review','message'=>'BC-Position '.$id.' vorhanden, aber Artikel, Menge oder Betrag weicht ab.'];
            }
        }
        $expectedIds=array_map('strval',array_column($orders,'id'));
        if (array_diff(array_keys($present),$expectedIds)) return ['status'=>'review','message'=>'Bestellung in BC vorhanden, aber zusätzliche oder abweichende Positions-IDs. Zuordnung manuell prüfen.'];
        if ($missing) return ['status'=>'missing','message'=>'In BC fehlen '.count($missing).' von '.count($orders).' Positionen.','missing_ids'=>$missing];
        return ['status'=>'found','message'=>'Alle '.count($orders).' Positionen direkt in BC bestätigt (Artikel, Mengen und Beträge).'];
    } catch (Throwable $e) {
        error_log('Shopping BC verification: '.get_class($e).' code='.$e->getCode());
        return ['status'=>'unknown','message'=>'BC nicht verlässlich prüfbar (Zugang, Zeitlimit oder API-Antwort). Kein Nachweis, dass die Bestellung fehlt.'];
    }
}

function shoppingReconcileRecord(PDO $db,array $record): array
{
    $created=0;
    try {
        if ($record['kind']!=='session' || !in_array($record['state'],['missing_order','positions','ok'],true)) {
            throw new RuntimeException(implode(' ',$record['issues']) ?: 'Kein eindeutig abgeschlossener Warenkorb. Manuelle Prüfung erforderlich.');
        }
        $result=(new ShoppingRecovery($db))->repairMissing($record);
        $created=$result['created'];
        $bc=shoppingBcPresence($result['orders']);
        return [...$bc,'created'=>$created,'identifikation'=>$result['identifikation'],
            'message'=>($created?$created.' z2-Position(en) ergänzt. ':'z2 vollständig. ').$bc['message']];
    } catch (Throwable $e) {
        $diagnostic=$e instanceof PDOException?ShoppingRecovery::databaseError($e):get_class($e).' code='.$e->getCode();
        error_log('Shopping repair source_id='.(int)($record['id']??0).': '.$diagnostic
            .' at '.basename($e->getFile()).':'.$e->getLine());
        $message=$e instanceof PDOException?$diagnostic.' Bitte Status vor erneutem Auslösen prüfen.':$e->getMessage();
        // Even unrepaired orders can have BC evidence. Resolve only unambiguous groups live.
        if (!($e instanceof PDOException) && $record['kind']==='session') {
            try {
                $candidates=ShoppingAudit::candidates($record['sessions']??[]);
                if ($candidates) {
                    $q=$db->prepare('SELECT id,identifikation,medium,anzahlprivate,betrag FROM z2 WHERE identifikation IN ('.implode(',',array_fill(0,count($candidates),'?')).')');
                    $q->execute($candidates);$orders=$q->fetchAll(PDO::FETCH_ASSOC);
                    if ($orders && count(array_unique(array_column($orders,'identifikation')))===1) {
                        $bc=shoppingBcPresence($orders);$message.=' BC-Kontrolle: '.$bc['message'];
                    }
                }
            } catch (Throwable) {$message.=' BC-Kontrolle wegen unklarer Daten nicht möglich.';}
        }
        return ['status'=>$e instanceof PDOException?'unknown':'review','created'=>$created,'message'=>$message];
    }
}

function shoppingReconcileView(string $csrf,string $job): void
{
?>
<div class="card p-3 my-3" id="sc-panel">
    <h2 class="h5">z2-Lücken ergänzen und BC kontrollieren</h2>
    <p class="small">Verarbeitet alle Gruppen dieses Prüflaufs, unabhängig von Seitenzahl und Suchfilter. Eindeutig fehlende z2-Positionen werden ergänzt. Abweichungen und offene Warenkörbe bleiben zur manuellen Prüfung. BC wird nur gelesen; keine Bestätigungsmails.</p>
    <button type="button" class="btn btn-primary align-self-start" id="sc-run">Alle prüfen, z2-Lücken ergänzen und BC kontrollieren</button>
    <button type="button" class="btn btn-outline-secondary align-self-start mt-2" id="sc-pause" hidden>Nach dieser Bestellung pausieren</button>
    <p class="small mt-2 mb-1" id="sc-status" role="status" aria-live="polite"></p>
    <p class="small text-muted">Die letzten 50 Ergebnisse werden angezeigt; ältere Ergebnisse stehen in den jeweiligen Details. Die Shopping-Liste zeigt weiterhin den Prüfstand vor der Ergänzung. Nach Abschluss für einen erneuten Abgleich einen neuen Zeitraum-Prüflauf starten.</p>
    <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Session / Bestellung</th><th>Ergebnis</th></tr></thead><tbody id="sc-results"></tbody></table></div>
</div>
<script>
(() => {
    const base=<?= json_encode(['csrf_token'=>$csrf,'job'=>$job],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    const button=document.getElementById('sc-run'), status=document.getElementById('sc-status'), results=document.getElementById('sc-results');
    let busy=false,paused=false;
    const pause=document.getElementById('sc-pause');
    pause.addEventListener('click',()=>{paused=true;pause.disabled=true;});
    function show(s) {
        status.textContent=s.processed+(Number.isInteger(s.total)?' von '+s.total:'')+' Gruppen geprüft · '+s.created+' z2-Positionen ergänzt · BC vollständig: '+s.found+' · BC-Lücken: '+s.missing+' · Manuell prüfen: '+s.review+' · Unklar: '+s.unknown+(s.done?' · Abgeschlossen.':'');
        results.replaceChildren();
        for (const row of s.results) {
            const tr=document.createElement('tr');
            for (const value of [row.identifikation || row.session || '#'+row.id,row.message]) {const td=document.createElement('td');td.textContent=value;tr.append(td);}
            results.append(tr);
        }
        button.textContent=s.done?'Abgleich abgeschlossen':'Abgleich starten / fortsetzen';
        button.disabled=s.done || busy;
    }
    async function call(action) {
        const response=await fetch('shopping_abgleich.php?action='+action,{method:'POST',credentials:'same-origin',body:new URLSearchParams(base),signal:AbortSignal.timeout(45000)});
        let data;try {data=await response.json();} catch {throw new Error('Serverantwort unklar. Gespeicherten Stand neu laden; nicht parallel erneut starten.');}
        if (!response.ok || data.error) throw new Error(data.error || 'Abgleich fehlgeschlagen.');return data;
    }
    button.addEventListener('click',async()=>{
        if (busy || !confirm('Alle Gruppen dieses Zeitraums prüfen und eindeutig fehlende z2-Positionen jetzt anlegen? BC wird anschließend nur gelesen.')) return;
        busy=true;paused=false;button.disabled=true;pause.hidden=false;pause.disabled=false;let failure='';
        try {
            let previous=null;
            while (true) {
                const s=await call('reconcile_step');show(s);if (s.done) break;
                if (previous!==null && s.processed<=previous) throw new Error('Kein Fortschritt. Lauf wurde angehalten.');
                previous=s.processed;
                if (s.results.at(-1)?.status==='unknown') {failure='Ergebnis unklar. Bitte Ursache prüfen, bevor weitere Bestellungen verarbeitet werden.';break;}
                if (paused) {failure='Auf Wunsch pausiert. Fortschritt gespeichert.';break;}
            }
        } catch (e) {failure=e.message;}
        finally {busy=false;pause.hidden=true;const s=await call('reconcile_status').catch(()=>null);if(s)show(s);else button.disabled=false;if(failure)status.textContent+=' · Angehalten: '+failure;}
    });
    call('reconcile_status').then(show).catch(e=>status.textContent=e.message);
    window.addEventListener('beforeunload',event=>{if(busy){event.preventDefault();event.returnValue='';}});
})();
</script>
<?php
}
