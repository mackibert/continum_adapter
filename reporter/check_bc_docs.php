<?php
require_once __DIR__ . '/config.php';
requireModule('bc');
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/bc_docs.php';
header('Cache-Control: no-store, private');

$sections = [
    ['general', 'Allgemein'],
    ['auth', 'Connect'],
    ['read', 'Read'],
    ['write', 'Write'],
    ['odata-models', 'Modelle / OData'],
    ['endpoints', 'Schnittstellen'],
    ['adapter-models', 'Adapter-Fachmodelle'],
    ['flows', 'Abläufe'],
];

$examples = bcDocsExamples();
$playground = '';
$playgroundResult = null;
$playgroundError = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!isAdmin()) {
            http_response_code(403);
            throw new InvalidArgumentException('Der Live-Playground ist nur für Administratoren verfügbar.');
        }
        if (!verifyCsrf()) {
            http_response_code(403);
            throw new InvalidArgumentException('Ungültiges CSRF-Token. Es wurde kein BC-Aufruf ausgeführt.');
        }
        $playground = is_string($_POST['playground'] ?? null) ? $_POST['playground'] : '';
        if (!isset($examples[$playground]) || $examples[$playground]['operation'] === null) {
            throw new InvalidArgumentException('Dieser Beispiel-Request darf nicht ausgeführt werden. Schreibzugriffe sind gesperrt.');
        }
        $playgroundResult = bcDocsExecute(array_merge($_POST, ['operation' => $examples[$playground]['operation']]));
        if ($playgroundResult['status'] < 200 || $playgroundResult['status'] >= 300) {
            http_response_code(502);
            $playgroundError = 'BC antwortet mit HTTP ' . $playgroundResult['status'] . '. Siehe Antwort; es erfolgt keine automatische Wiederholung.';
            error_log('BC docs playground: upstream HTTP ' . $playgroundResult['status']);
        }
    } catch (InvalidArgumentException $exception) {
        if (http_response_code() !== 403) http_response_code(422);
        $playgroundError = $exception->getMessage();
        error_log('BC docs playground: request rejected: ' . $exception->getMessage());
    } catch (Throwable $exception) {
        http_response_code(502);
        // OAuth errors may contain credentials; never render or log their raw payload.
        error_log('BC docs playground: connection failed (' . get_class($exception) . ')');
        $playgroundError = 'Verbindung zu BC fehlgeschlagen. OAuth-Konfiguration, App-Berechtigungen, Netzwerk und BC-Verfügbarkeit prüfen. Tokens und rohe OAuth-Fehler werden nicht ausgegeben.';
    }
}

function bcDocsPlayground(string $key): void
{
    global $examples, $playground, $playgroundResult;
    $example = $examples[$key];
    $input = static function(string $name, string $default): string {
        global $playground;
        return $playground === 'read' && is_string($_POST[$name] ?? null) ? $_POST[$name] : $default;
    };
    ?>
    <div class="bc-doc-example border rounded p-3 mt-3">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
            <h3 class="m-0"><?= e($example['title']) ?></h3>
            <button type="button" class="btn btn-sm btn-outline-secondary no-print" data-copy-request="request-<?= e($key) ?>">Request kopieren</button>
        </div>
        <pre id="request-<?= e($key) ?>" class="bc-doc-request"><?= e($example['request']) ?></pre>
        <?php if ($example['operation'] === null): ?>
            <p class="text-warning-emphasis mb-0">Nur Vorlage, nicht ausführbar. Unvollständiger Beispiel-Payload, kein freigegebener Bestellauftrag. Pflichtfelder und Mapping im tatsächlichen Order-Sync prüfen.</p>
        <?php elseif (!isAdmin()): ?>
            <p class="text-muted no-print mb-0">Live-Aufrufe sind nur für Administratoren verfügbar. Beispiele können kopiert werden.</p>
        <?php else: ?>
            <form method="post" action="check_bc_docs.php#<?= $key === 'connect' ? 'auth' : ($key === 'models' ? 'odata-models' : e($key)) ?>" class="no-print bc-doc-playground" data-request-key="<?= e($key) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="playground" value="<?= e($key) ?>">
                <?php if ($key === 'read'): ?>
                    <div class="row g-2 mb-2">
                        <div class="col-md-4">
                            <label class="form-label" for="bc-doc-entity">Entity-Set</label>
                            <select class="form-select form-select-sm" id="bc-doc-entity" name="entity">
                                <?php foreach (['contacts', 'orders', 'companies', 'members', 'streetdirectories', 'subscriptions'] as $entity): ?>
                                    <option value="<?= e($entity) ?>" <?= $input('entity', 'contacts') === $entity ? 'selected' : '' ?>><?= e($entity) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="bc-doc-top">$top (1–25)</label>
                            <input class="form-control form-control-sm" id="bc-doc-top" name="top" type="number" min="1" max="25" value="<?= e($input('top', '5')) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="bc-doc-select">$select (leer = alle Felder)</label>
                            <input class="form-control form-control-sm" id="bc-doc-select" name="select" maxlength="1000" value="<?= e($input('select', 'no,firstName,surname,eMail')) ?>">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label" for="bc-doc-filter">$filter (optional)</label>
                            <input class="form-control form-control-sm" id="bc-doc-filter" name="filter" maxlength="1000" value="<?= e($input('filter', '')) ?>" placeholder="eMail eq 'erika@example.invalid'">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="bc-doc-orderby">$orderby (optional)</label>
                            <input class="form-control form-control-sm" id="bc-doc-orderby" name="orderby" maxlength="1000" value="<?= e($input('orderby', '')) ?>" placeholder="no asc">
                        </div>
                    </div>
                    <p class="small text-muted">Bei Wechsel des Entity-Sets bitte $select, $filter und $orderby an dessen Modell anpassen.</p>
                <?php endif; ?>
                <button class="btn btn-sm btn-success" type="submit"><?= $key === 'connect' ? 'Verbindung testen' : 'GET ausführen' ?></button>
                <span class="small text-muted ms-2">Echte BC-Abfrage; keine lokale Speicherung, kein Sync.</span>
            </form>
        <?php endif; ?>
        <?php if ($playground === $key && $playgroundResult): ?>
            <div class="mt-3 no-print" role="status">
                <strong>HTTP <?= $playgroundResult['status'] ?> · <?= $playgroundResult['milliseconds'] ?> ms (inkl. OAuth)</strong>
                <div class="small text-break">GET <?= e($playgroundResult['url']) ?></div>
                <?php if ($playgroundResult['truncated']): ?><p class="text-warning-emphasis">Antwortanzeige auf 128 KiB gekürzt.</p><?php endif; ?>
                <pre class="bc-doc-response"><?= e($playgroundResult['body']) ?></pre>
                <p class="small text-muted">Nur die erste Antwortseite. Ein @odata.nextLink wird nicht automatisch abgerufen.</p>
            </div>
        <?php endif; ?>
    </div>
    <?php
}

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
layoutStart('BC-Doku · Anbindung & Playground', 'check_bc_docs', 'bc');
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
.bc-doc-request,.bc-doc-response { white-space:pre-wrap; overflow-wrap:anywhere; padding:.75rem; background:#f4f6f5; border-radius:4px; font-size:.77rem; }
.bc-doc-response { max-height:420px; overflow:auto; }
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
            <h1>BC-Doku · Business-Central-Anbindung</h1>
            <p>Allgemein · Connect · Read · Write · Modelle / OData – mit Request-Beispielen und lesendem Playground.</p>
        </div>
        <div class="bc-docs-actions d-flex gap-2">
            <a class="btn btn-sm btn-primary" href="check_bc_docs.php?pdf=1"><i class="bi bi-file-earmark-pdf me-1"></i>PDF herunterladen</a>
            <a class="btn btn-sm btn-outline-secondary" href="check_bc_avail.php"><i class="bi bi-activity me-1"></i>Verfügbarkeit prüfen</a>
        </div>
    </header>
    <nav class="bc-docs-nav" aria-label="Dokumentationsabschnitte">
        <?php foreach ($sections as [$id, $label]): ?><a href="#<?= e($id) ?>"><?= e($label) ?></a><?php endforeach; ?>
    </nav>
    <?php if ($playgroundError !== ''): ?><div class="alert alert-danger mt-3 no-print" role="alert"><?= e($playgroundError) ?></div><?php endif; ?>

    <section id="general">
        <h2>Allgemein – wie kommuniziert das Backend mit BC?</h2>
        <p>Das PHP-Backend ist HTTPS-Client der Microsoft Dynamics 365 Business Central Custom API
            <code>gob/dhs/v1.0</code>. Browser senden keine BC-Zugangsdaten: PHP beschafft serverseitig einen
            OAuth-Token und ruft anschließend die OData-Schnittstelle mit einem Bearer-Header auf.</p>
        <div class="bc-doc-note">Browser → authentifiziertes PHP-Backend → Microsoft Entra ID (OAuth) → BC (HTTPS / OData) → PHP → Browser</div>
        <p class="mt-2">Live-Abfragen lesen direkt aus BC. Voll- und Delta-Synchronisationen übernehmen Daten separat in
            lokale Tabellen. BC ist dabei nicht die lokale MySQL-Datenbank. Umgekehrt überträgt der Bestellprozess
            lokale <code>z2</code>-Positionen an BC Orders. Die API dieses Backends für Drupal/Adapter ist eine
            eigene Schnittstelle; <code>BC_LOOKUP_TOKEN</code> und <code>BC_CRON_TOKEN</code> sind keine BC-OAuth-Tokens.</p>
        <p><code>{API_ROOT}</code> bezeichnet die konfigurierte API-Basis ohne <code>/companies(...)</code>;
            <code>{BC_READ_BASE}</code> enthält die Company. Beispiele verwenden ausschließlich Platzhalter und fiktive Daten.
            Live-Aufrufe verwenden die serverseitig konfigurierte Umgebung – diese kann Produktion sein.
            Der Playground bietet nur GET-Abfragen; lediglich der OAuth-Tokenaustausch verwendet POST.</p>
        <?php bcDocsPlayground('general'); ?>
    </section>

    <section id="auth">
        <h2>Connect – Verbindung aufbauen</h2>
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
        <ol class="mt-2">
            <li>Eine Entra-App mit Application-Berechtigung für Business Central (<code>API.ReadWrite.All</code>, sofern für den produktiven Prozess benötigt) und erteiltem Admin-Consent bereitstellen.</li>
            <li>Die App in BC unter Microsoft-Entra-Anwendungen registrieren/aktivieren und die erforderlichen BC-Berechtigungssätze für Company und API zuweisen. OAuth-Berechtigung allein gibt noch keinen Datenzugriff.</li>
            <li>Tenant-ID, Client-ID und Secret geschützt auf dem Server konfigurieren. <code>BC_READ_BASE</code> muss Umgebung und Company der gewünschten Daten enthalten.</li>
            <li><code>bcBuildConfig()</code> liest die Konfiguration. Fehlen OAuth-Werte, prüft es <code>BC_ENV_PATH</code> bzw. die <code>.env</code> neben <code>ORDER_SYNC_SCRIPT</code>. Bereits gesetzte Werte bleiben erhalten.</li>
            <li><code>bcGetAccessToken()</code> sendet den Client-Credentials-Request. <code>bcHttpGet()</code> sendet den erhaltenen Token als Bearer-Header an BC. Der Playground holt pro Ausführung einen Token und gibt ihn nicht aus.</li>
        </ol>
        <p>HTTP 401 deutet auf Token/Authentifizierung hin; HTTP 403 auf fehlende BC-/App-Berechtigungen.
            HTTP 404 kann eine falsche Umgebung, Company oder API-Route bedeuten. Bei HTTP 429 Retry-After beachten;
            der Playground startet keine automatischen Wiederholungen. Secret-Ablauf, TLS und Erreichbarkeit bei Verbindungsfehlern prüfen.</p>
        <?php bcDocsPlayground('connect'); ?>
    </section>

    <section id="read">
        <h2>Read – Daten lesen</h2>
        <p>Collections werden per <code>GET</code> gelesen. Die JSON-Antwort enthält <code>value[]</code>,
            gegebenenfalls <code>@odata.count</code> und <code>@odata.nextLink</code>. Der generische Browser und Sync verwenden
            die gemeinsamen HTTP-Funktionen; Live-Mitgliedslookups verwenden die <code>bcml*</code>-Funktionen.</p>
        <ul>
            <li><code>$select=no,firstName,surname,eMail</code> begrenzt die Felder; Groß-/Kleinschreibung der Properties beachten.</li>
            <li><code>$filter=eMail eq 'erika@example.invalid'</code> filtert exakt. Apostrophe in Werten verdoppeln: <code>surname eq 'O''Brien'</code>. Query-Parameter URL-kodieren.</li>
            <li><code>$top</code> begrenzt Datensätze, <code>$orderby=no asc</code> sortiert; <code>$count=true</code> fordert die Gesamtzahl an, sofern vom Modell unterstützt.</li>
            <li>Delta bei Contacts: <code>lastDateModified ge 2026-11-01</code> (Datum).
                Bei anderen Modellen: <code>systemModifiedAt gt 2026-11-01T00:00:00Z</code> (Zeitstempel).</li>
            <li>Vollabrufe folgen <code>@odata.nextLink</code> und setzen optional <code>Prefer: odata.maxpagesize=N</code>.
                Kein selbst berechnetes <code>$skip</code>. Der Playground liest absichtlich nur eine Seite mit maximal 25 Datensätzen.</li>
        </ul>
        <p>Der Playground nimmt keine freien URLs, Header oder HTTP-Methoden entgegen. Seine Ziele sind auf die sechs
            dokumentierten Entity-Sets, das Service-Dokument und <code>$metadata</code> begrenzt. Antworten können personenbezogene
            Daten enthalten und werden weder im lokalen Cache noch als Sync-Ergebnis gespeichert.</p>
        <?php bcDocsPlayground('read'); ?>
    </section>

    <section id="write">
        <h2>Write – Daten schreiben</h2>
        <p>Der hier dokumentierte produktive Schreibpfad ist <code>POST /companies({id})/orders</code>.
            Die Bestellverwaltung startet den bestehenden Order-Sync über das externe CLI-Skript
            <code>order.php</code>, statt beliebiges JSON direkt aus dem Browser an BC zu senden.</p>
        <ol>
            <li>Lokale Bestellung/Position in <code>z2</code> auswählen und vorhandenen Erfolg in <code>orderstatus</code> prüfen.</li>
            <li>Medium/Artikel zuordnen und mit <code>buildPayload()</code> den tatsächlichen Payload erstellen. Das Mapping enthält u. a. die BC-ID, Bestellkennung, Personen-/Adressdaten und Positionswerte.</li>
            <li>OAuth-Token beschaffen, JSON mit <code>Content-Type: application/json</code> an die konfigurierte Orders-URL senden.
                Die Backend-Startkonfiguration nutzt <code>ORDER_SYNC_BC_API_URL</code>; das externe Skript verwendet <code>BC_API_URL</code>.</li>
            <li>HTTP-Code und Antwort pro Position protokollieren (<code>orderstatus</code>, externe ID/Mapping).
                Ein HTTP 201 bestätigt die Anlage; ein Timeout beweist nicht, dass nichts angelegt wurde.
                Vor erneutem Versand in BC und im Verlauf prüfen, ob der Auftrag bereits existiert.</li>
        </ol>
        <p>Das externe Skript schützt durch Prozesslock, Mapping und Statusprüfung vor Mehrfachversand.
            Der spezifische Fehler <code>Internal_EntityWithSameKeyExists</code> wird im bestehenden Sync als bereits vorhandene
            Order behandelt – andere Fehler sind nicht automatisch erfolgreich.
            <code>PATCH</code>/<code>DELETE</code> und Contact-Schreibzugriffe sind hier kein implementierter Arbeitsablauf.</p>
        <div class="bc-doc-note">Kein Write-Button: Der folgende Request ist nur ein kopierbares, unvollständiges Beispiel.
            Pflichtfelder, Artikelmapping, IDs und Zielumgebung müssen im echten Order-Sync geprüft werden. Keine Produktivdaten für Tests verwenden.</div>
        <?php bcDocsPlayground('write'); ?>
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
                <tr><td>Street Directories</td><td><code>GET</code></td><td><code>/companies({id})/streetdirectories</code></td><td>Schlüssel ist zusammengesetzt; <code>systemId</code> dient als lokale Datensatz-ID.</td><td><code>address_database_data.php</code></td></tr>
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
                <tr><td><code>Company</code></td><td><code>id</code> (Edm.Guid)<br><code>systemModifiedAt</code></td><td>Keine feste Feldliste im Backend.</td><td>Root-Entity-Set <code>/companies</code>, nicht unter einer Company.</td></tr>
                <tr><td><code>Member</code></td><td><code>no</code><br><code>systemModifiedAt</code> (DateTimeOffset)</td><td>Mitgliedsnummer und technische Änderungsdaten; weitere Felder über <code>$metadata</code> prüfen.</td><td>Personenfelder nicht als verfügbar voraussetzen; Zuordnung und Mitgliedsprüfung erfolgen über <code>contacts.no</code>.</td></tr>
                <tr><td><code>StreetDirectory</code></td><td><code>cityCodeID</code>, <code>streetCodeID</code>, <code>fromHouseNoAlpha</code>, <code>toHouseNoAlpha</code>, <code>status</code></td><td><code>systemId</code>, <code>postCode</code>, <code>cityName</code>, <code>streetName</code>, <code>systemModifiedAt</code></td><td>Verbundener OData-Schlüssel; <code>systemId</code> wird als lokale Cache-ID verwendet.</td></tr>
                <tr><td><code>Subscription</code></td><td><code>subscriptionId</code><br><code>systemModifiedAt</code></td><td>Wird dynamisch im Entity-Browser angezeigt.</td><td>Root-Entity-Set <code>/subscriptions</code>, nicht unter einer Company.</td></tr>
                <tr><td><code>OrderCreateRequest</code></td><td>Payload für <code>POST /orders</code></td><td>Orderkopf und -positionen gemäß <code>buildPayload()</code>; Details siehe technisches Order-Sync-Skript.</td><td>Das CLI-Skript baut das JSON dynamisch aus dem lokalen Bestelldatensatz und dem BC-Item-Mapping.</td></tr>
            </tbody>
        </table></div>
        <p><code>/$metadata</code> am API-Root liefert das EDMX/XML mit EntityTypes, Schlüsseln und Datentypen der
            tatsächlich konfigurierten BC-Umgebung. Die Tabelle ist eine dokumentierte Auswahl, kein Ersatz für aktuelle Metadaten.
            <code>members</code> liefert keine verlässlichen Contact-Personenfelder; Namen/E-Mail und Mitgliedsflag über <code>contacts.no</code> zuordnen.</p>
        <?php bcDocsPlayground('models'); ?>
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
                <tr><td>Adressverzeichnis</td><td>BC Street Directories → <code>address_database_records</code></td><td>Eigener Adressdatenbank-Sync ohne zusätzlichen <code>bc_records</code>-Cache.</td><td>Batch-Sync; Quellbestand kann unvollständig sein.</td></tr>
                <tr><td>Order-Sync</td><td><code>z2</code> → BC Orders</td><td>CLI wählt Kandidaten, mappt Positionen auf BC-Items, baut Payload und sendet <code>POST</code>.</td><td>Status in <code>orderstatus</code>; erfolgreiche Sendungen werden dedupliziert; Force ist ein gezielter Resend-Override.</td></tr>
            </tbody>
        </table></div>
        <p class="small text-muted mb-0">Quellen: <a href="dokumentation.php?doc=bc-integrations-overview.md">BC-Integrationsübersicht</a>, <a href="dokumentation.php?doc=openapi-bc-remote.yaml">Remote-OpenAPI</a> und Java-Models im <code>dhs_adapter_v3</code>-Projekt.</p>
    </section>
</div>
<script>
document.querySelectorAll('[data-copy-request]').forEach(button => {
    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(document.getElementById(button.dataset.copyRequest).textContent);
            button.textContent = 'Kopiert';
        } catch (error) {
            button.textContent = 'Kopieren fehlgeschlagen – Text bitte markieren';
        }
    });
});
const readForm = document.querySelector('[data-request-key="read"]');
if (readForm) {
    const updateRequest = () => {
        const values = new FormData(readForm);
        const entity = values.get('entity');
        const base = ['companies', 'subscriptions'].includes(entity) ? '{API_ROOT}' : '{BC_READ_BASE}';
        const query = new URLSearchParams();
        query.set('$top', values.get('top'));
        ['select', 'filter', 'orderby'].forEach(name => {
            const value = values.get(name).trim();
            if (value) query.set('$' + name, value);
        });
        document.getElementById('request-read').textContent =
            'GET ' + base + '/' + entity + '?' + query.toString() +
            '\nAccept: application/json\nAuthorization: Bearer {ACCESS_TOKEN}\nPrefer: odata.maxpagesize=25';
    };
    readForm.addEventListener('input', updateRequest);
    readForm.addEventListener('submit', () => {
        const button = readForm.querySelector('button[type="submit"]');
        button.disabled = true;
        button.textContent = 'BC wird abgefragt …';
    });
    updateRequest();
}
</script>
<?php layoutEnd(); ?>
<?php
if ($pdfExport) {
    bcDocsSendPdf((string)ob_get_clean());
}
?>
