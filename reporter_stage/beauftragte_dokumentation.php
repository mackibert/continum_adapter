<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
requireLogin();
if (!isAdmin()) { http_response_code(403); exit('Kein Zugriff.'); }
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/beauftragte_dokumentation_data.php';
require_once __DIR__ . '/beauftragte_dokumentation_graph.php';

header('Cache-Control: private, no-store');
$member = trim((string)($_GET['memberid'] ?? ''));
$year = baSelectedYear();
$report = null;
$error = '';
$labels = [
    'ba' => 'Beauftragten-Stammdaten', 'user' => 'Mitgliedsdatensaetze', 'ap' => 'Aktionspartner mit gleicher Nummer',
    'baorder' => 'Eigene Bestellungen', 'bamaterial' => 'Eigene Materialdaten', 'baaction' => 'Eigene Aktionen',
    'babaskets' => 'Warenkoerbe zur Nummer', 'event' => 'Gemeldete Veranstaltungen', 'baaddress' => 'Checkout-Adressen und Rollen',
    'aktionspartner_adressen' => 'Lokale Quelladressen', 'aktionspartner_bestellung' => 'Lokale Quellbestellungen',
    'aktionspartner_aktionsmaterial' => 'Lokales Quellmaterial', 'email_orders' => 'Bestellkandidaten per E-Mail',
    'landkreise' => 'Kreiszuordnung ueber BAID', 'lksk' => 'LK/SK-Zuordnung', 'regional_ap' => 'Regionale Aktionspartner',
    'regional_baorder' => 'Bestellungen regionaler Aktionspartner', 'regional_bamaterial' => 'Material regionaler Aktionspartner',
    'regional_baaction' => 'Aktionen regionaler Aktionspartner',
];
if ($member !== '') {
    try {
        $db = getDb();
        $report = baDocCollect($db, $member, null, $year);
        $report['database'] = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        $error = 'Dokumentation derzeit nicht verfuegbar. Datenbankzugriff pruefen.';
        error_log('BA documentation: ' . get_class($exception));
    }
}
if (($_GET['download'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$report) { http_response_code(400); echo json_encode(['error' => $error ?: 'Mitgliedsnummer fehlt.']); exit; }
    header('Content-Disposition: attachment; filename="beauftragte-' . $member . '.json"');
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
layoutStart('Beauftragten-Dokumentation', 'beauftragte', 'beauftragte');
?>
<style>
.ba-doc-table { font-size:.8rem; }
.ba-doc-table td { min-width:110px; max-width:350px; white-space:pre-wrap; overflow-wrap:anywhere; vertical-align:top; }
.ba-doc-query { white-space:pre-wrap; overflow-wrap:anywhere; font-size:.8rem; }
.ba-doc-graph-wrap { overflow-x:auto; border:1px solid #ddd; border-radius:6px; }
.ba-doc-graph { display:block; width:100%; min-width:920px; height:auto; font-family:inherit; }
.ba-doc-graph a:hover rect, .ba-doc-graph a:focus rect { fill:#edf2f3; stroke-width:3; }
.ba-doc-records[open] > summary { margin-bottom:.75rem; color:#27735d; }
.ba-doc-records > summary { font-weight:600; padding:.4rem 0; }
body:not(.ba-doc-show-empty) .ba-doc-empty { display:none; }
@media print { .ba-doc-controls, aside, nav, .sidebar { display:none!important; } details { break-inside:avoid; } }
</style>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h1 class="h4 mb-0">Beauftragten-Dokumentation</h1>
    <a class="btn btn-sm btn-outline-secondary ba-doc-controls" href="beauftragte.php"><i class="bi bi-arrow-left me-1"></i>Beauftragte</a>
</div>
<?php if (isset($db) && $db instanceof PDO) baYearSelect($db); ?>
<form method="get" class="row g-2 mb-4 ba-doc-controls">
    <input type="hidden" name="year" value="<?= e((string)($year ?? '')) ?>">
    <div class="col-sm-6 col-md-4"><label class="form-label" for="ba-doc-member">Mitgliedsnummer</label><input id="ba-doc-member" name="memberid" class="form-control" value="<?= e($member) ?>" inputmode="numeric" pattern="[0-9]{1,30}" maxlength="30" required></div>
    <div class="col-auto align-self-end"><button class="btn btn-primary"><i class="bi bi-search me-1"></i>Dokumentation abrufen</button></div>
</form>
<?php if ($error !== ''): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($report): ?>
<p class="small">Zeitraum: <?= $year === null ? 'Alle Jahre' : e((string)$year) ?></p>
<section class="mb-4">
    <div class="d-flex justify-content-between flex-wrap gap-2"><h2 class="h5">Mitgliedsnummer <?= e($member) ?></h2><div class="d-flex gap-2 ba-doc-controls"><button type="button" class="btn btn-sm btn-primary" id="ba-doc-pdf"><i class="bi bi-file-earmark-pdf me-1"></i>Ausführliches PDF</button><a class="btn btn-sm btn-outline-primary" href="?<?= e(http_build_query(['memberid' => $member, 'download' => 'json'])) ?>"><i class="bi bi-download me-1"></i>JSON herunterladen</a></div></div>
    <p id="ba-doc-pdf-status" class="small mt-2 ba-doc-controls" role="status" aria-live="polite"></p>
    <dl class="row mb-2"><dt class="col-sm-3">Datenbank</dt><dd class="col-sm-9"><?= e($report['database']) ?></dd><dt class="col-sm-3">Stand (UTC)</dt><dd class="col-sm-9"><?= e($report['generated_at']) ?></dd><dt class="col-sm-3">BAIDs</dt><dd class="col-sm-9"><?= e(implode(', ', $report['baids']) ?: 'Keine') ?></dd><dt class="col-sm-3">Kreise (BLKR)</dt><dd class="col-sm-9"><?= e(implode(', ', $report['district_codes']) ?: 'Keine') ?></dd></dl>
    <p class="small text-muted">Lokaler Adapterbestand. Drupal-, HostEurope- und Live-/Stage-Datenbanken werden nicht separat abgefragt. Gleiche Nummern oder E-Mail-Adressen beweisen keine Personenidentitaet. Zugangsdaten sind ausgeschlossen.</p>
    <?php foreach ($report['warnings'] as $warning): ?><div class="alert alert-warning py-2 small"><?= e($warning) ?></div><?php endforeach; ?>
</section>
<section class="mb-4">
<h2 class="h5">Beziehungsuebersicht</h2>
<div class="d-flex gap-3 flex-wrap small mb-2"><span style="color:#27735d">Direkte Nummernverbindungen</span><span style="color:#a44343">Regionale Zustaendigkeit</span><span style="color:#82662d">Alternative Zuordnung</span></div>
<div class="ba-doc-graph-wrap"><?= baDocGraph($report) ?></div>
</section>
<section class="mb-4">
<h2 class="h5">Verknuepfungen und Portalverhalten</h2>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Pfad</th><th>Bedeutung</th></tr></thead><tbody>
<tr><td><code>ba.memberid → baorder.kdnr / bamaterial.kdnr</code></td><td>Direkte Bestell-/Materialdaten zur Nummer. Das Portal filtert Bestellungen nach positiven Plakat-, Programm- oder Handzettelmengen und Material nach Aktionspaketen, PPT oder Pressemappen. Die Dokumentation zeigt auch ausgefilterte Datensaetze.</td></tr>
<tr><td><code>ba.baid → landkreise.B_NR → BLKR → ap.blkr</code></td><td>Regionale Zustaendigkeit, keine persoenlichen Bestellungen. Der Adapter verwendet fuer Kreiscodes eine Teilstringsuche und schliesst kennzeichen='-' sowie blkr=0 aus. Hier werden exakte Kreiscodes und alle Kennzeichen gezeigt; die Portalmenge kann abweichen.</td></tr>
<tr><td><code>ap.memberid → baorder.kdnr / bamaterial.kdnr / baaction.memberid</code></td><td>Bestellungen, Material und Aktionen der regionalen Aktionspartner, getrennt von den eigenen Datensaetzen.</td></tr>
<tr><td><code>baid ≠ memberid ≠ ID ≠ user.uid</code></td><td>BAID dient der Kreiszuordnung. Tabellen-ID bezeichnet eine Zeile. Der Java-Loginparameter heisst baid, die verwendete Repository-Abfrage sucht jedoch nach memberid. Eine unveraenderte Nummer ist nicht automatisch ein technisch erzwungener Fremdschluessel.</td></tr>
<tr><td><code>Checkout: sid, memberid, ba_memberid</code></td><td>Drupal bacheckout schreibt Empfaenger- und Beauftragtennummer getrennt an den konfigurierten Warenkorbdienst; danach wird der Mailer aufgerufen und eine neue SID erzeugt. Die SID ist keine Mitgliedsnummer. babaskets und baaddress werden nur nach vorhandenen Nummernspalten durchsucht; eine Verbindung zum allgemeinen Shop wird nicht angenommen.</td></tr>
</tbody></table></div>
<details><summary>Codequellen und Synchronisation</summary><ul class="small mt-2">
<li>Java: BAController.java, BaRepository.java, LandkreisRepository.java, LKSKRepository.java, ApRepository.java, OrderRepository.java, MaterialRepository.java und ActionRepository.java.</li>
<li>Drupal: modules/custom/bacheckout/src/Controller/BACheckoutController.php; Adapter-URLs aus dhs_adapter_babasket_internal und dhs_adapter_mailer_internal. Kein Drupal-Node-Abgleich in dieser Ansicht.</li>
<li>HostEurope: aktionspartner_adressen → ap; aktionspartner_bestellung → baorder; aktionspartner_aktionsmaterial → bamaterial. Bei Bestellungen wird update → ts abgebildet. Vollsnapshots koennen manuelle Adapter-Aenderungen ersetzen.</li>
<li>Regionale Portalfilter material und event beziehen sich auf die Daten des jeweiligen AP. Der material-Filter prueft BAMaterial, nicht automatisch BAOrder.</li>
</ul></details>
</section>
<div class="form-check mb-3 ba-doc-controls"><input class="form-check-input" type="checkbox" id="ba-doc-empty-toggle" onchange="document.body.classList.toggle('ba-doc-show-empty', this.checked)"><label class="form-check-label" for="ba-doc-empty-toggle">Leere Felder und Bereiche anzeigen</label></div>
<section class="mb-4"><h2 class="h5">Datenuebersicht</h2><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Bereich</th><th>Tabelle</th><th>Treffer</th><th>Status</th></tr></thead><tbody>
<?php foreach ($report['sections'] as $key => $section): ?><tr class="<?= $section['status'] === 'ok' && !$section['rows'] ? 'ba-doc-empty' : '' ?>"><td><a href="#ba-doc-<?= e($key) ?>"><?= e($labels[$key] ?? $key) ?></a></td><td><code><?= e($section['table']) ?></code></td><td><?= $section['total'] ?><?= $section['truncated'] ? ' (begrenzt)' : '' ?></td><td><?= e(['ok' => 'Abgefragt', 'unavailable' => 'Nicht verfuegbar', 'not_linked' => 'Nicht verknuepfbar'][$section['status']] ?? $section['status']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php foreach ($report['sections'] as $key => $section): ?>
<section class="border-top pt-3 mb-4 <?= $section['status'] === 'ok' && !$section['rows'] ? 'ba-doc-empty' : '' ?>" id="ba-doc-<?= e($key) ?>">
<h2 class="h5"><?= e($labels[$key] ?? $key) ?> <small class="text-muted">(<?= $section['total'] ?> Treffer)</small></h2>
<p class="small"><?= e($section['relation']) ?></p>
<?php if ($section['note']): ?><p class="text-warning-emphasis"><?= e($section['note']) ?></p><?php endif; ?>
<?php if ($section['sql']): ?><details class="mb-2"><summary class="small">SQL und Suchwerte</summary><pre class="ba-doc-query mt-2"><?= e($section['sql']) ?>
<?= e(json_encode($section['parameters'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?></pre></details><?php endif; ?>
<?php if ($section['rows']): ?>
<?php
$emptyColumns = [];
foreach (array_keys($section['rows'][0]) as $column) {
    $emptyColumns[$column] = true;
    foreach ($section['rows'] as $row) {
        if ($row[$column] !== null && trim((string)$row[$column]) !== '') {
            $emptyColumns[$column] = false;
            break;
        }
    }
}
?>
<details class="ba-doc-records" <?= $section['total'] <= 10 ? 'open' : '' ?>><summary><?= count($section['rows']) ?> Datensaetze</summary><div class="table-responsive mt-2"><table class="table table-sm table-striped ba-doc-table"><thead><tr><?php foreach ($emptyColumns as $column => $empty): ?><th class="<?= $empty ? 'ba-doc-empty' : '' ?>"><?= e($column) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach ($section['rows'] as $row): ?><tr><?php foreach ($row as $column => $value): ?><td class="<?= $emptyColumns[$column] ? 'ba-doc-empty' : '' ?>"><?= $value === null ? '<span class="text-muted">NULL</span>' : e((string)$value) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></details><?php elseif ($section['status'] === 'ok'): ?><p class="small text-muted">Keine Treffer fuer diese Verknuepfung.</p><?php endif; ?>
</section>
<?php endforeach; ?>
<?php if ($report): ?>
<script type="application/json" id="ba-doc-pdf-data"><?= json_encode(['report' => $report, 'labels' => $labels], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="assets/vendor/pdfmake/pdfmake.min.js"></script>
<script src="assets/vendor/pdfmake/vfs_fonts.js"></script>
<script src="assets/beauftragte-dokumentation-pdf.js"></script>
<script>
(() => {
    document.querySelectorAll('a[href^="#ba-doc-"]').forEach(link => {
        link.addEventListener('click', () => {
            const target = document.getElementById(link.getAttribute('href').slice(1));
            if (target?.classList.contains('ba-doc-empty')) {
                document.getElementById('ba-doc-empty-toggle').checked = true;
                document.body.classList.add('ba-doc-show-empty');
            }
        });
    });
    const button = document.getElementById('ba-doc-pdf');
    const status = document.getElementById('ba-doc-pdf-status');
    button.addEventListener('click', async () => {
        button.disabled = true;
        status.textContent = 'PDF wird erstellt ...';
        status.classList.remove('text-danger');
        try {
            if (!window.pdfMake || !window.baDocumentationPdf) throw new Error('PDF-Bibliothek fehlt.');
            const data = JSON.parse(document.getElementById('ba-doc-pdf-data').textContent);
            const graph = document.querySelector('.ba-doc-graph').cloneNode(true);
            graph.setAttribute('font-family', 'Roboto');
            graph.querySelectorAll('title, desc').forEach(element => element.remove());
            const explanations = [...document.querySelectorAll('section')].find(section => section.querySelector('h2')?.textContent === 'Verknuepfungen und Portalverhalten');
            const rules = [...explanations.querySelectorAll('tbody tr')].map(row => ({path: row.cells[0].textContent, meaning: row.cells[1].textContent}));
            const sources = [...explanations.querySelectorAll('li')].map(element => element.textContent);
            const definition = window.baDocumentationPdf(data.report, data.labels, new XMLSerializer().serializeToString(graph), rules, sources);
            const blob = await new Promise((resolve, reject) => {
                const chunks = [];
                const stream = window.pdfMake.createPdf(definition).getStream();
                stream.on('data', chunk => chunks.push(chunk));
                stream.on('error', reject);
                stream.on('end', () => resolve(new Blob(chunks, {type: 'application/pdf'})));
                stream.end();
            });
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = 'beauftragte-' + data.report.member_number + '.pdf';
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 60000);
            status.textContent = 'PDF erstellt. Enthalten sind alle geladenen Datensätze; ausgewiesene Ergebnisgrenzen gelten auch im PDF.';
        } catch (error) {
            status.textContent = 'PDF konnte nicht erstellt werden. Bitte die PDF-Dateien auf dem Server und die Browserkonsole prüfen.';
            status.classList.add('text-danger');
            console.error('BA documentation PDF:', error);
        } finally {
            button.disabled = false;
        }
    });
})();
</script>
<?php endif; ?>
<?php endif; layoutEnd(); ?>