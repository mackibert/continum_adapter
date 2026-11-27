<?php
declare(strict_types=1);
require_once __DIR__.'/shopping_recovery_bulk_view.php';

function shoppingAuditUrl(array $params = []): string
{
    global $shoppingAuditJob;
    return 'shopping_abgleich.php?'.http_build_query(['job'=>$shoppingAuditJob ?? '', ...$params]);
}

function shoppingAuditBadge(string $state): string
{
    [$color,$label] = ShoppingAudit::STATES[$state];
    return '<span class="badge text-bg-'.$color.'">'.e($label).'</span>';
}

function shoppingMembershipBadge(array $r): string
{
    $m=$r['membership']??['state'=>'unknown','member_ids'=>[],'ba_member_ids'=>[]];
    return match ($m['state']) {
        'ba'=>'<span class="badge text-bg-warning">BA-Referenz · '.e(implode(', ',$m['ba_member_ids'])).'</span>',
        'member'=>'<span class="badge text-bg-light border">Mitglied · '.e(implode(', ',$m['member_ids'])).' · Katalog item</span>',
        default=>'<span class="badge text-bg-secondary">Keine BA-Referenz nachgewiesen · Katalog item</span>',
    };
}

function shoppingAuditRender(?array $report, ?array $detail, array $filter): void
{
    ?>
    <style>
        .sa-kpi{font-size:1.65rem;font-weight:700;font-variant-numeric:tabular-nums}
        .sa-table{font-size:.85rem}.sa-table td{vertical-align:top}.sa-id{overflow-wrap:anywhere;max-width:230px}
        .sa-number{font-variant-numeric:tabular-nums;white-space:nowrap}
        .sa-fields{display:grid;grid-template-columns:minmax(120px,1fr) 2fr;gap:.35rem 1rem;font-size:.85rem}
        .sa-fields dd{overflow-wrap:anywhere;margin:0}.sa-fields dt{font-weight:500;color:#62676c}
    </style>
    <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap mb-3">
        <div><h1 class="h4 mb-1">Shopping → z2</h1><p class="text-muted mb-0">Warenkörbe, Bestellpositionen und Vollständigkeit im Überblick</p></div>
        <a id="sa-start" class="btn btn-primary" href="shopping_abgleich.php?new=1">Letzte 7 Tage prüfen</a>
    </div>
    <form method="get" action="shopping_abgleich.php" class="d-flex gap-2 mb-3 flex-wrap">
        <label class="visually-hidden" for="sa-session">Session-ID direkt prüfen</label>
        <input class="form-control w-auto" id="sa-session" name="session" required maxlength="255" placeholder="Session-ID">
        <button class="btn btn-outline-primary" type="submit">Warenkorb öffnen</button>
    </form>
    <form id="sa-range" class="row g-2 align-items-end mb-3" method="get" action="shopping_abgleich.php">
        <input type="hidden" name="new" value="1">
        <div class="col-sm-auto"><label for="sa-from" class="form-label">Von</label><input type="date" id="sa-from" name="from" class="form-control" required value="<?= e($filter['from']??'') ?>"></div>
        <div class="col-sm-auto"><label for="sa-to" class="form-label">Bis (einschließlich)</label><input type="date" id="sa-to" name="to" class="form-control" required value="<?= e($filter['to']??'') ?>"></div>
        <div class="col-sm-auto"><button class="btn btn-primary" type="submit">Zeitraum prüfen</button></div>
        <div class="col-12"><label class="form-check-label"><input type="checkbox" class="form-check-input" id="sa-orphans" name="include_orphans" value="1"> Zusätzlich Artikel ohne Session im gesamten historischen Bestand suchen (kann lange dauern)</label></div>
        <div class="col-12 small text-muted">Ganze Kalendertage in Datenbankzeit. Alternativ: letzte 168 Stunden über „Letzte 7 Tage prüfen“.</div>
    </form>
    <div class="alert alert-light border small">
        <strong>Was wird geprüft?</strong> Sessions mit Änderungszeitpunkt innerhalb des gewählten Zeitraums und deren <code>shopping_item</code>-Positionen, neueste zuerst.
        Alle Artikel der ausgewählten Sessions werden geprüft. Artikel ohne Session haben keinen Zeitstempel; ihre Suche im gesamten historischen Bestand ist optional.
        Mehrere Köpfe mit derselben Session-ID werden gemeinsam geprüft. Die Bestellnummer wird als Zahl sowie mit
        <code>B2020-</code>, <code>E2020-</code> und <code>V2020-</code> in <code>z2.identifikation</code> gesucht.
        Pro Artikel werden die einzelnen Positionsmengen verglichen. Artikelnummern haben Vorrang vor Katalognamen.
        <strong>Die erste Prüfung liest nur Daten.</strong> Anschließend kann der vollständige Lauf z2-Lücken ergänzen und BC direkt kontrollieren. Vollständig fehlende Bestellungen können einzeln in den Details oder gesammelt im Filter „Bestellung fehlt in z2“ als z2 angelegt werden.
    </div>
    <?php if ($filter['failed']): ?>
        <div class="alert alert-danger" role="alert"><strong>Prüfung nicht abgeschlossen.</strong>
            Datenbankzugriff oder Abfrage fehlgeschlagen. Es liegt kein belastbares Vollständigkeitsergebnis vor.</div>
    <?php elseif ($report === null): ?>
        <div class="card p-4"><h2 class="h5">Sind alle Shopping-Positionen in z2 angekommen?</h2>
            <p>Wählen Sie einen Zeitraum oder „Letzte 7 Tage prüfen“. Die Prüfung läuft in kleinen Schritten mit Fortschrittsanzeige.
                Ergebnisse bleiben zwei Stunden für diese Anmeldung gespeichert. Suche, Filter und Details verwenden diese Ergebnisse ohne erneuten Abgleich.</p>
            <p class="small text-muted mb-0">Ein Warenkorb ohne Bestellnummer ist kein Beweis für eine fehlgeschlagene Bestellung.
                Mehrdeutige Zuordnungen werden nicht als vollständig gewertet.</p></div>
    <?php endif; if ($report === null) return; ?>
    <div class="alert alert-light border small">Gespeichertes Ergebnis des Prüflaufs. Neue Bestellungen werden erst bei einer erneuten Prüfung erfasst.
        Der schrittweise Abgleich liest den laufenden Bestand; Änderungen während des Laufs sind möglich. Kein gemeinsamer Datenbank-Snapshot.</div>
    <?php if (isset($report['counts']['since'])): ?>
    <div class="alert alert-info small"><strong>Zeitraum:</strong> <?= e($report['counts']['since']) ?> bis <?= e($report['counts']['until']) ?> (Datenbankzeit). Neuester Änderungszeitpunkt zuerst.
        Alle zugehörigen Artikel werden geprüft, unabhängig vom Alter der passenden z2-Zeile. <?= ($report['counts']['include_orphans']??isset($report['counts']['scan_items'])) ? 'Zusätzlich wurden Artikel ohne Session ohne Zeitbegrenzung gesucht.' : 'Artikel ohne Session sind nicht enthalten; die historische Zusatzprüfung war ausgeschaltet.' ?></div>
    <?php else: ?><div class="alert alert-warning small">Gespeicherter älterer Lauf ohne Zeitbegrenzung. Bitte einen neuen Lauf mit Zeitraum starten.</div><?php endif; ?>
    <div class="small text-muted mb-3">Prüfstand: <?= e($report['checked_at']) ?> (Serverzeit) ·
        <?= number_format($report['sessions'],0,',','.') ?> / <?= number_format((int)$report['counts']['sessions'],0,',','.') ?> Kopfzeilen und
        <?= number_format($report['items'],0,',','.') ?> / <?= number_format((int)$report['counts']['items'],0,',','.') ?> Artikelzeilen geprüft.
        Filter verändern diese Gesamtzahlen nicht.</div>
    <div class="row g-3 mb-3">
        <?php foreach ([['Shopping-Positionen gesamt',$report['items']],['Positionen mit eindeutigem z2-Mengennachweis',$report['covered']],
            ['Positionen ohne eindeutigen Nachweis',$report['items']-$report['covered']],[isset($report['counts']['since'])?'z2-Zeilen im Zeitraum':'z2-Zeilen gesamt',(int)$report['counts']['z2']]] as [$label,$value]): ?>
        <div class="col-6 col-xl-3"><div class="card p-3 h-100"><div class="small text-muted"><?= e($label) ?></div><div class="sa-kpi"><?= number_format($value,0,',','.') ?></div></div></div>
        <?php endforeach; ?>
    </div>
    <p class="small">„Ohne Nachweis“ umfasst auch offene Warenkörbe, leere Schlüssel und unklare Artikelzuordnungen.
        „Positionen vollständig“ bestätigt Artikel und Mengen, nicht die Gleichheit sämtlicher Adress- oder Zahlungsfelder.
        Manuelle und importierte z2-Bestellungen können ohne Shopping-Ursprung existieren.</p>
    <?php foreach ($report['notes'] as $note): ?><div class="alert alert-warning small"><?= e($note) ?></div><?php endforeach; ?>
    <div class="d-flex gap-2 flex-wrap mb-4" aria-label="Geprüfter Bestand nach Status">
        <?php foreach (ShoppingAudit::STATES as $key=>[$color,$label]): ?>
        <a class="btn btn-sm btn-outline-<?= e($color === 'warning' ? 'dark' : $color) ?>" href="<?= e(shoppingAuditUrl(['state'=>$key])) ?>"><?= e($label) ?> <strong><?= $report['states'][$key] ?></strong></a>
        <?php endforeach; ?>
    </div>
    <?php if ($filter['id'] > 0): ?>
        <a class="btn btn-outline-secondary btn-sm mb-3" href="<?= e(shoppingAuditUrl()) ?>">Zur Übersicht</a>
        <?php if ($detail === null): ?><div class="alert alert-warning">Datensatz nicht gefunden. Die Session kann inzwischen geändert worden sein.</div>
        <?php else: shoppingAuditDetail($detail); endif;
        return;
    endif; ?>
    <form class="row g-2 mb-3" method="get" action="shopping_abgleich.php">
        <input type="hidden" name="job" value="<?= e($GLOBALS['shoppingAuditJob'] ?? '') ?>">
        <div class="col-md-6"><label class="form-label small" for="sa-search">Suche im geprüften Zeitraum</label><input id="sa-search" class="form-control" name="q" value="<?= e($filter['q']) ?>" placeholder="Session, Bestellnummer, Name, E-Mail, Artikelnummer"></div>
        <div class="col-md-4"><label class="form-label small" for="sa-state">Ergebnis</label><select id="sa-state" class="form-select" name="state">
            <?php foreach ([''=>'Alle','issues'=>'Auffälligkeiten', ...array_map(static fn($s)=>$s[1],ShoppingAudit::STATES)] as $k=>$label): ?>
            <option value="<?= e($k) ?>" <?= $filter['state']===$k?'selected':'' ?>><?= e($label) ?></option>
            <?php endforeach; ?></select></div>
        <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100">Anzeigen</button></div>
    </form>
    <?php $bulk=$filter['state']==='missing_order' && isset($report['counts']['since']); ?>
    <div class="card"><div class="card-header"><?= number_format($report['matched'],0,',','.') ?> Warenkörbe / Artikelgruppen gefunden</div>
    <div class="table-responsive"><table class="table table-hover sa-table mb-0"><thead><tr>
        <?php if ($bulk): ?><th><input type="checkbox" id="sr-bulk-all" class="form-check-input" aria-label="Alle Bestellungen dieser Listenseite auswählen"></th><?php endif; ?>
        <th>Prüfergebnis</th><th>Session / Stand</th><th>Besteller</th><th>Bestellnummer / z2</th><th class="text-end">Köpfe</th><th class="text-end">Positionen<br>Shopping / z2</th><th></th>
    </tr></thead><tbody>
    <?php foreach ($report['rows'] as $r): $h=$r['head'] ?? []; ?>
    <tr><?php if ($bulk): ?><td><?php if ($r['state']==='missing_order' && $r['kind']==='session'): ?>
        <input type="checkbox" class="form-check-input sr-bulk-choice" value="<?= (int)$r['id'] ?>"
            data-label="<?= e('Bestellung '.(implode(', ',$r['numbers']) ?: '#'.$r['id'])) ?>"
            aria-label="<?= e('Bestellung '.(implode(', ',$r['numbers']) ?: '#'.$r['id']).' auswählen') ?>">
        <?php endif; ?></td><?php endif; ?><td><?= shoppingAuditBadge($r['state']) ?><div class="small text-muted mt-1"><?= e($r['issues'][0] ?? '') ?></div></td>
        <td class="sa-id"><code><?= e($r['sid'] ?: '(ohne Session-ID)') ?></code><div class="small text-muted"><?= e((string)($h['timestamp']??'kein Artikel-Zeitstempel')) ?></div></td>
        <td><?= e(trim(($h['firstname']??'').' '.($h['lastname']??''))) ?><div class="small text-muted"><?= e((string)($h['email']??'')) ?></div><?= shoppingMembershipBadge($r) ?></td>
        <td><?= e(implode(', ',$r['numbers']) ?: '—') ?><div class="small text-muted"><?= e(implode(', ',$r['identifiers']) ?: 'kein z2-Nachweis') ?></div></td>
        <td class="text-end"><?= count($r['sessions']) ?></td><td class="text-end sa-number"><?= count($r['items']) ?> / <?= count($r['orders']) ?></td>
        <td><a class="btn btn-outline-primary btn-sm" href="<?= e(shoppingAuditUrl(['kind'=>$r['kind'],'id'=>$r['id']])) ?>">Details</a>
            <?php if ($r['state']==='missing_order' && $r['kind']==='session'): ?><a class="btn btn-outline-danger btn-sm mt-1" href="<?= e(shoppingAuditUrl(['kind'=>'session','id'=>$r['id']]).'#sa-recovery') ?>">Bestellung auslösen</a><?php endif; ?></td></tr>
    <?php endforeach; if (!$report['rows']): ?><tr><td colspan="<?= $bulk?8:7 ?>" class="text-center p-4 text-muted">Keine Treffer auf dieser Seite.</td></tr><?php endif; ?>
    </tbody></table></div></div>
    <?php if ($bulk) shoppingRecoveryBulkRender($GLOBALS['shoppingAuditJob']??'',(string)($filter['csrf']??''));
    $pages=max(1,(int)ceil($report['matched']/50)); ?>
    <nav class="d-flex gap-3 align-items-center mt-3" aria-label="Ergebnisseiten">
        <?php if ($filter['page'] > 1): ?><a class="btn btn-outline-secondary btn-sm" href="<?= e(shoppingAuditUrl(['q'=>$filter['q'],'state'=>$filter['state'],'page'=>$filter['page']-1])) ?>">Zurück</a><?php endif; ?>
        <span class="small">Seite <?= $filter['page'] ?> von <?= $pages ?> · 50 Einträge pro Seite</span>
        <?php if ($filter['page'] < $pages): ?><a class="btn btn-outline-secondary btn-sm" href="<?= e(shoppingAuditUrl(['q'=>$filter['q'],'state'=>$filter['state'],'page'=>$filter['page']+1])) ?>">Weiter</a><?php endif; ?>
    </nav>
    <?php
}

function shoppingAuditDetail(array $r): void
{
    ?>
    <div class="d-flex gap-3 align-items-center mb-3"><h2 class="h5 mb-0">Warenkorb-Details</h2><?= shoppingAuditBadge($r['state']) ?></div>
    <p class="sa-id"><code><?= e($r['sid'] ?: '(ohne Session-ID)') ?></code></p>
    <p><?= shoppingMembershipBadge($r) ?></p>
    <p class="small text-muted">Abgleich über Shopping-E-Mail → user.id → ba.memberid. Eine BA-Referenz kennzeichnet die Person, nicht die Herkunft der Bestellung.
        Ohne nachgewiesene BA-Referenz wird ausschließlich der Katalog item verwendet, auch bei Gästen oder ungeklärter Mitgliedszuordnung.</p>
    <?php foreach ($r['issues'] as $issue): ?><div class="alert alert-warning py-2 small"><?= e($issue) ?></div><?php endforeach; ?>
    <div class="card mb-3"><div class="card-header">Artikel- und Mengenvergleich</div><div class="table-responsive">
        <table class="table sa-table mb-0"><thead><tr><th>Artikelnummer / Katalogname</th><th>shopping_item IDs</th><th>z2 IDs</th><th>Menge Soll / Ist</th><th>Ergebnis</th></tr></thead><tbody>
        <?php foreach ($r['groups'] as $g): ?><tr>
            <td><?= e($g['code'] ?: '(ohne Artikelnummer)') ?><div class="small text-muted"><?= e(implode(' / ',$g['names'])) ?></div></td>
            <td><?= e(implode(', ',array_column($g['items'],'id'))) ?></td><td><?= e(implode(', ',array_column($g['orders'],'id')) ?: '—') ?></td>
            <td><?= $g['expected'] ?> / <?= $g['actual'] ?></td><td><?= $g['ok']?'Mengen je Position passend':'Zuordnung / Mengen prüfen' ?></td>
        </tr><?php endforeach; if (!$r['groups']): ?><tr><td colspan="5" class="text-muted">Keine Shopping-Positionen.</td></tr><?php endif; ?>
        </tbody></table></div></div>
    <p class="small text-muted">Die Zuordnung erfolgt über Artikelnummern bzw. aktuelle Katalognamen, da z2 keinen Fremdschlüssel auf shopping_item besitzt.
        Gleiche Artikel mit gleichen Mengen sind untereinander austauschbar. Bei mehrdeutigem Bestellkopf ist auch ein passender Mengenvergleich kein eindeutiger Nachweis.</p>
    <div class="card mb-3"><div class="card-header">shopping_item · <?= count($r['items']) ?> Quellpositionen</div><div class="table-responsive">
        <table class="table sa-table mb-0"><thead><tr><th>ID / row_id</th><th>Artikel / itemuid</th><th>Menge</th><th>Einzelpreis</th><th>Artikelwert</th><th>shipping (Rohwert)</th><th>imagebase</th></tr></thead><tbody>
        <?php foreach ($r['items'] as $i): ?><tr><td><?= (int)$i['id'] ?><div class="sa-id small"><?= e((string)($i['row_id']??'')) ?></div></td><td><?= e((string)$i['item_id']) ?><div class="small"><?= e((string)($i['itemuid']??'')) ?></div></td><td><?= (int)$i['amount'] ?></td>
            <?php foreach ([(float)$i['price'],(float)$i['price']*(int)$i['amount'],(float)$i['shipping']] as $v): ?><td class="sa-number"><?= number_format($v,2,',','.') ?> €</td><?php endforeach; ?><td class="sa-id"><?= e((string)($i['imagebase']??'')) ?></td></tr><?php endforeach; ?>
        </tbody></table></div></div>
    <div class="card mb-3"><div class="card-header">z2 · <?= count($r['orders']) ?> gefundene Positionen</div><div class="table-responsive">
        <table class="table sa-table mb-0"><thead><tr><th>ID / Bestellung</th><th>Medium / Codierung</th><th>Menge</th><th>betrag (Rohwert)</th><th>Name / E-Mail</th><th>Lieferadresse</th></tr></thead><tbody>
        <?php foreach ($r['orders'] as $z): ?><tr><td><a href="bestellungen.php?action=view&amp;id=<?= (int)$z['id'] ?>"><?= (int)$z['id'] ?></a><div><?= e((string)$z['identifikation']) ?></div></td>
            <td><?= e((string)$z['medium']) ?><div class="small text-muted"><?= e((string)$z['mediumcodierung']) ?></div></td><td><?= (int)$z['anzahlprivate'] ?></td><td class="sa-number"><?= number_format((float)$z['betrag'],2,',','.') ?> €</td>
            <td><?= e(trim(($z['vorname']??'').' '.($z['nachname']??''))) ?><div><?= e((string)($z['email']??'')) ?></div></td><td><?= e(implode(' ',array_filter([$z['strasse']??'',$z['plz']??'',$z['ort']??'',$z['land']??'']))) ?></td></tr><?php endforeach; ?>
        </tbody></table></div></div>
    <p class="small text-muted">Beträge und Versand sind Rohwerte: Der Java-Bestellweg schreibt teilweise 0 in z2.betrag, der PHP-Weg den Einzelpreis.
        Versand wird im Checkout über eine Staffel berechnet. Daraus wird hier kein falscher Summenfehler abgeleitet.</p>
    <h3 class="h5">shoppingsession · alle <?= count($r['sessions']) ?> Kopfzeilen</h3>
    <p class="small text-muted">Neuester Änderungszeitpunkt zuerst. timestamp ist laut Schema der letzte Änderungszeitpunkt, keine gesicherte Ereignishistorie. Bankverbindungen sind maskiert.</p>
    <?php $heads=$r['sessions']; usort($heads,static fn($a,$b)=>strcmp((string)$b['timestamp'],(string)$a['timestamp']) ?: ((int)$b['id']<=>(int)$a['id']));
    foreach ($heads as $index=>$s): ?>
    <details class="card p-3 mb-2" <?= $index===0?'open':'' ?>><summary class="fw-semibold">Kopf #<?= (int)$s['id'] ?> · <?= e((string)$s['timestamp']) ?> · <?= e((string)$s['status']) ?></summary>
        <dl class="sa-fields mt-3 mb-0"><?php foreach ($s as $key=>$value):
            if (in_array($key,['iban','bic'],true) && (string)$value!=='') $value='•••• '.substr((string)$value,-4);
        ?><dt><?= e($key) ?></dt><dd><?= e((string)($value??'')) ?: '—' ?></dd><?php endforeach; ?></dl>
    </details><?php endforeach;
}

function shoppingAuditProgress(string $csrf, string $jobId, bool $pending, bool $autoStart=false): void
{
?>
<div id="sa-progress" class="card p-3 mt-3" <?= !$pending?'hidden':'' ?>>
    <h2 class="h5">Zeitraumprüfung läuft – neueste zuerst</h2>
    <p id="sa-progress-text" role="status" aria-live="polite">Prüfung wird vorbereitet …</p>
    <progress id="sa-progress-bar" class="w-100" max="100" value="0"></progress>
    <p class="small text-muted mt-2">Bitte diesen Tab geöffnet lassen. Beim Schließen pausiert die Prüfung; über diese Adresse kann sie innerhalb von zwei Stunden fortgesetzt werden.
        Während des Laufs können sich Quelldaten ändern. Das Ergebnis ist kein gemeinsamer Datenbank-Snapshot.</p>
    <div><button id="sa-pause" class="btn btn-outline-secondary btn-sm" hidden>Nach diesem Schritt pausieren</button> <button id="sa-retry" class="btn btn-outline-primary btn-sm" hidden>Fortsetzen</button></div>
</div>
<script>
(() => {
    const csrf=<?= json_encode($csrf,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    let job=<?= json_encode($jobId,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    let busy=false, paused=false;
    const pause=document.getElementById('sa-pause');
    pause.addEventListener('click',()=>{paused=true;pause.disabled=true;label.textContent='Pausiert nach Abschluss des laufenden Schritts …';});
    const rangeForm=document.getElementById('sa-range');
    let range={from:document.getElementById('sa-from')?.value || '',to:document.getElementById('sa-to')?.value || '',include_orphans:new URLSearchParams(location.search).get('include_orphans')==='1'?'1':'0'};
    const controls=[...rangeForm.querySelectorAll('input,button')];
    const box=document.getElementById('sa-progress'), label=document.getElementById('sa-progress-text');
    const retry=document.getElementById('sa-retry'), bar=document.getElementById('sa-progress-bar');
    async function call(action) {
        const controller=new AbortController(), timer=setTimeout(()=>controller.abort(),45000);
        try {
            const response=await fetch('shopping_abgleich.php?action='+action,{method:'POST',credentials:'same-origin',signal:controller.signal,
                headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({csrf_token:csrf,job,...(action==='start'?range:{})})});
            const ref=response.headers.get('x-shopping-request-id') || response.headers.get('cf-ray') || '';
            const suffix=ref && /^[a-zA-Z0-9-]{1,100}$/.test(ref)?' · Referenz '+ref:'';
            if (response.redirected) throw new Error('Der Prüfschritt wurde auf eine andere Seite umgeleitet. Bitte Anmeldung und Berechtigung prüfen.'+suffix);
            let data;
            try { data=await response.json(); } catch {
                const hint=[502,503,504,520,522,524].includes(response.status)
                    ? 'Server-/Proxyfehler oder Zeitüberschreitung.'
                    : response.status===500 ? 'PHP-Serverfehler. Bitte PHP-Fehlerprotokoll prüfen.'
                    : [401,403].includes(response.status) ? 'Zugriff abgelehnt. Anmeldung oder vorgeschaltete Zugriffssperre prüfen.'
                    : 'Server liefert kein gültiges JSON. PHP-Ausgabe oder HTML-Fehlerseite möglich.';
                throw new Error('Prüfschritt '+action+': HTTP '+response.status+'. '+hint+suffix+' Der letzte gespeicherte Fortschritt bleibt erhalten.');
            }
            if (!data || typeof data!=='object' || Array.isArray(data)) throw new Error('Ungültige Antwortstruktur (HTTP '+response.status+').'+suffix);
            if (!response.ok || data.error) throw new Error((data.error || 'Prüfung fehlgeschlagen (HTTP '+response.status+').')+suffix);
            if (action==='start' ? !/^[a-f0-9]{32}$/.test(data.job || '')
                : typeof data.done!=='boolean' || (!data.done && !['scanned','total','entities'].every(key=>Number.isFinite(data[key])))) {
                throw new Error('Unvollständige Prüfschritt-Antwort (HTTP '+response.status+').'+suffix);
            }
            return data;
        } finally { clearTimeout(timer); }
    }
    async function run(fresh=false) {
        if (busy) return;
        if (fresh) job='';
        busy=true; paused=false; box.hidden=false; retry.hidden=true;pause.hidden=false;pause.disabled=false;
        controls.forEach(el=>el.disabled=true);
        try {
            if (fresh || !job) {
                label.textContent=range.from && range.to ? 'Prüfung vom '+range.from+' bis '+range.to+' wird vorbereitet …' : 'Letzte 168 Stunden werden vorbereitet …';
                const data=await call('start'); job=data.job;
                history.replaceState(null,'','shopping_abgleich.php?job='+encodeURIComponent(job));
            }
            let previousScanned=null, previousPhase='';
            while (true) {
                const data=await call('step');
                if (data.done) { location.assign('shopping_abgleich.php?job='+encodeURIComponent(job)); return; }
                if (previousScanned!==null && data.scanned===previousScanned && data.phase===previousPhase) throw new Error('Kein Fortschritt. Lauf angehalten; bitte neu prüfen.');
                previousScanned=data.scanned;previousPhase=data.phase;
                bar.value=data.total?Math.min(99,100*data.scanned/data.total):0;
                label.textContent=(data.phase==='items'?'Historische Zusatzprüfung: ':'Gewählter Zeitraum: ')+data.scanned.toLocaleString('de-DE')+' von '+data.total.toLocaleString('de-DE')+
                    ' Quellzeilen durchlaufen · '+data.entities.toLocaleString('de-DE')+' Gruppen geprüft';
                if (paused) {label.textContent+=' · Pausiert.';retry.hidden=false;break;}
                await new Promise(resolve=>setTimeout(resolve,150));
            }
        } catch (error) {
            label.textContent=error.name==='AbortError'?'Der Schritt hat zu lange gedauert. Der gespeicherte Fortschritt bleibt erhalten.':error.message;
            retry.hidden=false;
        } finally { busy=false;pause.hidden=true; controls.forEach(el=>el.disabled=false); }
    }
    document.getElementById('sa-start')?.addEventListener('click',event=>{
        event.preventDefault(); if (busy) return; range={from:'',to:'',include_orphans:document.getElementById('sa-orphans').checked?'1':'0'}; run(true);
    });
    rangeForm.addEventListener('submit',event=>{
        event.preventDefault(); if (busy || !rangeForm.reportValidity()) return;
        const from=document.getElementById('sa-from'), to=document.getElementById('sa-to');
        if (from.value>to.value) { to.setCustomValidity('Bis darf nicht vor Von liegen.'); to.reportValidity(); return; }
        range={from:from.value,to:to.value,include_orphans:document.getElementById('sa-orphans').checked?'1':'0'}; run(true);
    });
    rangeForm.addEventListener('input',()=>document.getElementById('sa-to').setCustomValidity(''));
    retry.addEventListener('click',()=>run(false));
    if (<?= $pending || $autoStart?'true':'false' ?>) run(false);
})();
</script>
<?php
}
