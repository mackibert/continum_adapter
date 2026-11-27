<?php
require_once __DIR__ . '/config.php';
requireModule('bc');
require_once __DIR__ . '/layout.php';

$sections = [
    ['auth', 'Authentifizierung'],
    ['endpoints', 'Schnittstellen'],
    ['odata-models', 'BC-Datenmodelle'],
    ['adapter-models', 'Adapter-Fachmodelle'],
    ['flows', 'Abläufe'],
];

function bcDocsSendPdf(string $html): never
{
    if (!function_exists('proc_open')) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        exit('PDF-Export nicht verfügbar: proc_open ist auf diesem Server deaktiviert.');
    }

    $env = getenv();
    if (!is_array($env)) $env = [];
    $env['PLAYWRIGHT_BROWSERS_PATH'] = __DIR__ . '/playwright-browsers';
    $command = [getenv('NODE_BINARY') ?: 'node', __DIR__ . '/scripts/render_pdf.js'];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, $env);
    if (!is_resource($process)) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        exit('PDF-Export nicht verfügbar: Playwright-Renderer konnte nicht gestartet werden.');
    }

    fwrite($pipes[0], $html);
    fclose($pipes[0]);
    $pdf = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0 || !str_starts_with((string)$pdf, '%PDF-')) {
        error_log('BC docs PDF renderer failed: ' . mb_substr(trim((string)$stderr), 0, 1200));
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        exit('PDF-Export fehlgeschlagen. Bitte prüfen, ob Playwright und Chromium auf dem Server installiert sind.');
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="BC-Technische-Dokumentation.pdf"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: no-store, private');
    echo $pdf;
    exit;
}

$pdfExport = ($_GET['pdf'] ?? '') === '1';
if ($pdfExport) ob_start();
layoutStart('BC · Technische Dokumentation', 'check_bc_docs', 'bc');
?>
<style>
.bc-docs { max-width:1160px; color:#202923; }
.bc-docs-head { display:flex; align-items:flex-end; justify-content:space-between; gap:1rem; flex-wrap:wrap; padding-bottom:1rem; border-bottom:1px solid #dce3dc; }
.bc-docs-head h1 { margin:0; font-size:1.4rem; font-weight:700; }
.bc-docs-head p { margin:.25rem 0 0; color:#69746d; font-size:.85rem; }
.bc-docs-nav { display:flex; flex-wrap:wrap; gap:.35rem; padding:.7rem 0; border-bottom:1px solid #dce3dc; }
.bc-docs-nav a { padding:.3rem .55rem; color:#27614b; font-size:.8rem; text-decoration:none; border:1px solid #dce3dc; border-radius:4px; }
.bc-docs-nav a:hover { background:#eef5ef; }
.bc-docs section { padding:1rem 0; border-bottom:1px solid #e3e8e3; scroll-margin-top:1rem; }
.bc-docs h2 { margin:0 0 .65rem; font-size:1rem; font-weight:700; }
.bc-docs h3 { margin:1rem 0 .4rem; font-size:.88rem; font-weight:700; }
.bc-docs p,.bc-docs li { font-size:.84rem; }
.bc-docs .table { font-size:.8rem; }
.bc-docs .table th { color:#69746d; font-size:.72rem; text-transform:uppercase; white-space:nowrap; }
.bc-docs .table td,.bc-docs .table th { padding:.45rem .55rem; vertical-align:top; }
.bc-docs code { color:#214d40; overflow-wrap:anywhere; }
.bc-doc-note { padding:.6rem .75rem; border-left:3px solid #27614b; background:#f2f6f2; font-size:.8rem; }
@media(max-width:600px) { .bc-docs .table { min-width:680px; } }
@page { size: A4 landscape; margin: 12mm; }
@media print {
    .sidebar, .top-bar, .bc-docs-nav, .bc-docs-actions, .no-print { display:none !important; }
    .main-content { margin-left:0 !important; padding:0 !important; }
    .container-fluid.bc-docs { max-width:none !important; padding:0 !important; }
    .bc-docs-head { border-bottom:2px solid #333; margin-bottom:4mm; }
    .bc-docs section { padding:4mm 0; break-inside:auto; }
    .bc-docs h2, .bc-docs h3 { break-after:avoid; }
    .bc-docs .table-responsive { overflow:visible !important; }
    .bc-docs .table { min-width:0 !important; width:100% !important; font-size:8pt; }
    .bc-docs .table tr { break-inside:avoid; }
    .bc-docs .table th, .bc-docs .table td { padding:2mm !important; }
    .bc-docs code { overflow-wrap:anywhere; white-space:normal; }
    .bc-doc-note { background:#fff !important; }
    body { background:#fff !important; }
}
</style>
<div class="container-fluid py-3 bc-docs">
    <header class="bc-docs-head">
        <div>
            <h1>Technische Dokumentation · Business Central</h1>
            <p>Outbound-Integrationen des Backends und die lokalen Adaptermodelle im Überblick.</p>
        </div>
        <div class="bc-docs-actions d-flex gap-2">
            <a class="btn btn-sm btn-primary" href="check_bc_docs.php?pdf=1"><i class="bi bi-file-earmark-pdf me-1"></i>PDF herunterladen</a>
            <a class="btn btn-sm btn-outline-secondary" href="check_bc_avail.php"><i class="bi bi-activity me-1"></i>Verfügbarkeit prüfen</a>
        </div>
    </header>
    <nav class="bc-docs-nav" aria-label="Dokumentationsabschnitte">
        <?php foreach ($sections as [$id, $label]): ?><a href="#<?= e($id) ?>"><?= e($label) ?></a><?php endforeach; ?>
    </nav>

    <section id="auth">
        <h2>Authentifizierung und Basis</h2>
        <p>Die direkten BC-Aufrufe authentifizieren sich über OAuth 2.0 Client Credentials bei Microsoft Entra ID. Der Access Token wird als Bearer-Token an die Custom API <code>gob/dhs/v1.0</code> übergeben.</p>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Konfiguration</th><th>Bedeutung</th></tr></thead>
            <tbody>
                <tr><td><code>OAUTH_TENANT_ID</code></td><td>Entra-ID-Verzeichnis des App-Registrierungsmandanten.</td></tr>
                <tr><td><code>OAUTH_CLIENT_ID</code></td><td>Application (Client) ID der App-Registrierung.</td></tr>
                <tr><td><code>OAUTH_CLIENT_SECRET</code></td><td>Secret der App-Registrierung; nie im Browser oder in Logs ausgeben.</td></tr>
                <tr><td><code>OAUTH_SCOPE</code></td><td>Standard: <code>https://api.businesscentral.dynamics.com/.default</code>.</td></tr>
                <tr><td><code>BC_READ_BASE</code></td><td>Lesebasis inklusive Umgebung, API-Version und Company. Kann die Standardbasis überschreiben.</td></tr>
                <tr><td><code>BC_ENV_PATH</code>, <code>ORDER_SYNC_ENV_FILE</code></td><td>Optionale Pfade zu separaten, geschützten OAuth-Konfigurationsdateien.</td></tr>
            </tbody>
        </table></div>
        <div class="bc-doc-note">Die Test- und Produktionsumgebung sind getrennte BC-Umgebungen und Company-IDs. Der Bestell-POST wird separat über <code>ORDER_SYNC_BC_API_URL</code> konfiguriert.</div>
    </section>

    <section id="endpoints">
        <h2>Business-Central-Schnittstellen</h2>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Operation</th><th>Methode</th><th>Route</th><th>Verwendung / Wirkung</th><th>Implementierung</th></tr></thead>
            <tbody>
                <tr><td>OAuth-Token</td><td><code>POST</code></td><td><code>login.microsoftonline.com/{tenant}/oauth2/v2.0/token</code></td><td>Client-Credentials-Austausch; Zugangsdaten nur im Form-Body.</td><td><code>bcmlToken()</code>, <code>bcGetAccessToken()</code></td></tr>
                <tr><td>Service-Dokument</td><td><code>GET</code></td><td><code>{BC_READ_BASE ohne /companies(...)}</code></td><td>Listet verfügbare Entity-Sets.</td><td><code>bcListEntitySets()</code></td></tr>
                <tr><td>Contacts</td><td><code>GET</code></td><td><code>/companies({id})/contacts</code></td><td>Live-Lookup, Suche, Delta- und Vollabruf, Mitgliedsflag-Prüfung.</td><td><code>bc_contacts.php</code>, <code>bc_member_lookup.php</code></td></tr>
                <tr><td>Orders lesen</td><td><code>GET</code></td><td><code>/companies({id})/orders</code></td><td>Entity-Browser und read-only-Prüfung.</td><td><code>bc_contacts.php</code></td></tr>
                <tr><td>Orders anlegen</td><td><code>POST</code></td><td><code>/companies({id})/orders</code></td><td>Mutierend: überträgt eine Bestellung aus <code>z2</code> an BC.</td><td>CLI <code>order.php</code> via <code>ordersync.php</code>/<code>bestellungen.php</code></td></tr>
                <tr><td>Companies</td><td><code>GET</code></td><td><code>/companies</code></td><td>Root-EntitySet, Schlüssel <code>id</code> (GUID); nicht company-scoped.</td><td><code>bc_contacts.php</code></td></tr>
                <tr><td>Members</td><td><code>GET</code></td><td><code>/companies({id})/members</code></td><td>Lesend; Personenstatus wird zusätzlich über Contacts geprüft.</td><td><code>bc_contacts.php</code>, <code>bc2usersync.php</code></td></tr>
                <tr><td>Street Directories</td><td><code>GET</code></td><td><code>/companies({id})/streetdirectories</code></td><td>Schlüssel ist zusammengesetzt; <code>systemId</code> dient als lokale Cache-ID und Probe-Property.</td><td><code>bc_contacts.php</code></td></tr>
                <tr><td>Subscriptions</td><td><code>GET</code></td><td><code>/subscriptions</code></td><td>Root-EntitySet, Schlüssel <code>subscriptionId</code>; live aus OData-Metadaten bestätigt.</td><td><code>bc_contacts.php</code></td></tr>
            </tbody>
        </table></div>
        <div class="bc-doc-note">OData-Abfragen verwenden <code>$filter</code>, <code>$select</code>, <code>$top</code>, optional <code>$orderby</code>/<code>$count</code>. Paging erfolgt ausschließlich über <code>@odata.nextLink</code> und optional <code>Prefer: odata.maxpagesize=N</code>; BC unterstützt hier kein <code>$skip</code>.</div>
    </section>

    <section id="odata-models">
        <h2>BC-OData-Modelle</h2>
        <p>Die API-Antworten sind OData-Collections mit <code>@odata.context</code>, optional <code>@odata.nextLink</code> und einem <code>value[]</code>-Array. Die Felder unten sind die im Backend verwendeten Properties; weitere Properties können von BC mitgeliefert werden.</p>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Entity</th><th>Schlüssel / Änderungsfeld</th><th>Wichtige Properties</th><th>Besonderheiten</th></tr></thead>
            <tbody>
                <tr><td><code>Contact</code></td><td><code>no</code><br><code>lastDateModified</code></td><td><code>name</code>, <code>firstName</code>, <code>surname</code>, <code>companyName</code>, <code>address</code>, <code>address2</code>, <code>postCode</code>, <code>city</code>, <code>countryRegionCode</code>, <code>phoneNo</code>, <code>eMail</code>, <code>gobGender</code>, <code>gobMember</code>, <code>systemId</code>, <code>systemModifiedAt</code></td><td><code>lastDateModified</code> ist nur hier ein reines Datum. Mitgliedsflag konfigurierbar.</td></tr>
                <tr><td><code>Order</code></td><td><code>id</code><br><code>systemModifiedAt</code></td><td><code>adresszusatz</code>, <code>iban</code>, <code>firmaprivat</code>, <code>email</code>, <code>betrag</code>, <code>bearbeitet</code>, <code>zahlungsmethode</code>, <code>vorname</code>, <code>strasse</code>, <code>plz</code>, <code>ort</code>, <code>nachname</code>, <code>mnr</code>, <code>mediumcodierung</code>, <code>medium</code>, <code>land</code>, <code>identifikation</code>, <code>anzahl</code>, <code>createdOnWebsite</code>, <code>systemCreatedAt</code> u. a.</td><td>Live-Feldliste aus <code>/$metadata</code> am 05.10.2026: 37 Properties. Kein Status-Enum. <code>bearbeitet</code> ist leerer/freier Text und kein verlässlicher Lieferstatus.</td></tr>
                <tr><td><code>Company</code></td><td><code>no</code><br><code>systemModifiedAt</code></td><td>Keine feste Feldliste im Backend.</td><td>Nur Entity-Browser.</td></tr>
                <tr><td><code>Member</code></td><td><code>no</code><br><code>systemModifiedAt</code></td><td>API kann <code>eMail</code>, <code>firstName</code>, <code>surname</code>, <code>companyName</code>, <code>name</code>, Adressfelder, <code>gobGender</code>, <code>gobMember</code> zurückgeben.</td><td>Personenfelder gelten nicht als verlässlich; Zuordnung erfolgt über <code>contacts.no</code>.</td></tr>
                <tr><td><code>StreetDirectory</code></td><td><code>cityCodeID</code>, <code>streetCodeID</code>, <code>fromHouseNoAlpha</code>, <code>toHouseNoAlpha</code>, <code>status</code></td><td><code>systemId</code>, <code>postCode</code>, <code>cityName</code>, <code>streetName</code>, <code>systemModifiedAt</code></td><td>Verbundener OData-Schlüssel; <code>systemId</code> wird als lokale Cache-ID verwendet.</td></tr>
                <tr><td><code>Subscription</code></td><td><code>subscriptionId</code><br><code>systemModifiedAt</code></td><td>Wird dynamisch im Entity-Browser angezeigt.</td><td>Schlüssel live aus OData-Metadaten bestätigt.</td></tr>
                <tr><td><code>OrderCreateRequest</code></td><td>Payload für <code>POST /orders</code></td><td>Orderkopf und -positionen gemäß <code>buildPayload()</code>; Details siehe technisches Order-Sync-Skript.</td><td>Das CLI-Skript baut das JSON dynamisch aus dem lokalen Bestelldatensatz und dem BC-Item-Mapping.</td></tr>
            </tbody>
        </table></div>
    </section>

    <section id="adapter-models">
        <h2>Lokale Adapter-Fachmodelle (Java)</h2>
        <p>Diese JPA-Entities sind lokale Adaptermodelle und nicht mit den gleichnamigen BC-OData-Entities gleichzusetzen.</p>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Modell</th><th>Primärschlüssel</th><th>Fachlicher Inhalt</th></tr></thead>
            <tbody>
                <tr><td><code>AP</code></td><td><code>id</code></td><td>Aktionspartnerstammdaten: Kontaktdaten, Anschrift, Firma, Mitgliedsbezug, Kommunikationseinstellungen und Aktionskennzeichen (z. B. Vortrag, Seminar, HLW).</td></tr>
                <tr><td><code>BA</code></td><td><code>memberid</code></td><td>Beauftragtenkonto/-stamm: Beauftragtennummer <code>baid</code>, Name, Kontakt/Anschrift, PLZ-Liste, Status, Rolle und Zugangsdaten.</td></tr>
                <tr><td><code>BAAction</code></td><td><code>id</code></td><td>Aktionszuordnung eines Beauftragten: <code>memberid</code> und Aktionsname.</td></tr>
                <tr><td><code>BAMaterial</code></td><td><code>id</code></td><td>Materialanforderung: Mitglieds-/Kundennummer, Aktionspakete, PPT/Pressemappe, E-Mail-Optionen und Versanddaten.</td></tr>
                <tr><td><code>BAOrder</code></td><td><code>id</code></td><td>Bestellung von Beauftragtenmaterial: Plakate, Programme, Handzettel, Kundennummer und Versanddatum.</td></tr>
                <tr><td><code>LKSK</code></td><td><code>blkr</code></td><td>Zuordnung von Landkreis/Stadtkreis zu Beauftragtem: Kreis, Sitz, B-Nr. und Mitgliedsbezug.</td></tr>
                <tr><td><code>Landkreise</code></td><td><code>BLKR</code></td><td>Referenzstamm der Landkreise: Kreis, Sitz, B-Nr., B-Name und Umgebung.</td></tr>
            </tbody>
        </table></div>
    </section>

    <section id="flows">
        <h2>Verarbeitungsabläufe</h2>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Ablauf</th><th>Richtung</th><th>Verarbeitung</th><th>Schutz / Hinweise</th></tr></thead>
            <tbody>
                <tr><td>Live-Lookup</td><td>Backend → BC Contacts → Backend</td><td>E-Mail oder Nummer wird per OData-Filter gesucht; Aufrufer können lokal fallbacken.</td><td>Kurzer Timeout; keine Speicherung durch Lookup.</td></tr>
                <tr><td>Contacts-Sync</td><td>BC Contacts → <code>bc_records</code>/<code>user</code></td><td>Voll-/Deltaabruf in Seiten und Synchronisation in lokale Modelle.</td><td>Paging via nextLink; Mitgliedsflag konfigurierbar.</td></tr>
                <tr><td>Adressverzeichnis</td><td>BC Street Directories → lokaler Cache → Adress-Tabellen</td><td>BC-Cache wird separat normalisiert/importiert.</td><td>Batch-Sync; Quellbestand kann unvollständig sein.</td></tr>
                <tr><td>Order-Sync</td><td><code>z2</code> → BC Orders</td><td>CLI wählt Kandidaten, mappt Positionen auf BC-Items, baut Payload und sendet <code>POST</code>.</td><td>Status in <code>orderstatus</code>; erfolgreiche Sendungen werden dedupliziert; Force ist ein gezielter Resend-Override.</td></tr>
            </tbody>
        </table></div>
        <p class="small text-muted mb-0">Quellen: <a href="docs/bc-integrations-overview.md">BC-Integrationsübersicht</a>, <a href="docs/openapi-bc-remote.yaml">Remote-OpenAPI</a> und Java-Models im <code>dhs_adapter_v3</code>-Projekt.</p>
    </section>
</div>
<?php layoutEnd(); ?>
<?php
if ($pdfExport) {
    bcDocsSendPdf((string)ob_get_clean());
}
?>
