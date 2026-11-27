<?php
/** Authenticated live monitoring and migration inventory. */
require_once __DIR__ . '/config.php';
requireModule('adapter_services');
if (isset($_GET['monitor'])) {
    require __DIR__.'/adapter_services/monitor_endpoint.php';
}
$inventoryError = null;
$routes = []; $implemented = [];
try {
    if (!is_readable(__DIR__.'/adapter_services/inventory.php') || !is_readable(__DIR__.'/adapter_services/manifest.php')) throw new RuntimeException('Adapter inventory files missing');
    $routes = require __DIR__ . '/adapter_services/inventory.php';
    $implemented = require __DIR__ . '/adapter_services/manifest.php';
    if (!is_array($routes) || !is_array($implemented)) throw new RuntimeException('Invalid adapter inventory');
} catch (Throwable $error) {
    $routes = []; $implemented = [];
    $inventoryError = bin2hex(random_bytes(8));
    error_log('DHS adapter inventory '.$inventoryError.' ['.get_class($error).'] '.$error->getFile().':'.$error->getLine());
}
$implementedCount = 0;
foreach ($routes as &$route) {
    $route['implemented'] = isset($implemented[$route['method'].' '.$route['path']]);
    $route['status'] = $route['implemented'] ? 'Nativ implementiert – Live-Abnahme offen' : 'Noch nicht portiert';
    if ($route['implemented']) $implementedCount++;
}
unset($route);
if (($_GET['download'] ?? '') === 'analysis') {
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="adapter-services.md"');
    header('Cache-Control: no-store');
    readfile(__DIR__ . '/docs/adapter-services.md');
    exit;
}
require_once __DIR__ . '/layout.php';
layoutStart('Adapter-Services', 'adapter_services');
if (hasModule('mitglieder')) echo '<a class="btn btn-outline-primary mb-3" href="adapter_access_admin.php">E-Mail Freischaltung</a>'; 
require __DIR__.'/adapter_services/monitor_view.php';
$groups = array_values(array_unique(array_column($routes, 'group')));
sort($groups);
?>
<?php if ($inventoryError): ?><div class="alert alert-warning">Die Schnittstellen-Inventur konnte nicht geladen werden. Das Monitoring ist davon unabhängig. Fehlerreferenz: <?= e($inventoryError) ?></div><?php endif; ?>
<details class="card mt-4"><summary class="card-header fw-semibold p-3">Schnittstellen und Migration · <?= $implementedCount ?> / <?= count($routes) ?> implementiert</summary><div class="card-body">
<div class="d-flex flex-wrap gap-3 justify-content-between align-items-start mb-4">
    <p class="text-muted mb-0">Native REST-Dienste und Fortschritt der Ablösung des bisherigen Adapters.</p>
    <a class="btn btn-outline-primary" href="adapter_services.php?download=analysis"><i class="bi bi-download me-2"></i>Analyse herunterladen</a>
</div>
<div class="alert alert-warning"><strong>REST-Implementierung vorhanden – vollständige Ablösung noch offen.</strong> Login, Passwort, Sitzungen, Mitgliedsdaten, Warenkorb und Sprechstunde sind nativ implementiert. Nicht portierte Schnittstellen und die produktive Abnahme stehen noch aus.</div>
<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted">Nativ implementiert</div><div class="fs-2 fw-bold"><?= $implementedCount ?> / <?= count($routes) ?></div><small>Quellcode-Abdeckung · keine Live-Freigabe</small></div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted">Zieladresse</div><code>http://app01-live/rest</code><p class="small mt-2 mb-0">Beispiel: POST /rest/users/login<br>REST_ENABLED: <strong><?= env('REST_ENABLED', '0') === '1' ? 'aktiviert' : 'deaktiviert' ?></strong></p></div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted">Port-Abgleich erforderlich</div><p class="mb-0 mt-2">Anforderung: <strong>8000</strong><br>Lokale Drupal-Einstellungen: <strong>8082</strong></p></div></div></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Zugang, Passwort und Sessions</h2>
    <p>Die Website verwendet ein JWT mit fünf Stunden Laufzeit und einen Drupal-TempStore. Shop-Sessions und die Admin-Anmeldung mit dem Cookie DHSADMIN sind getrennte Mechanismen.</p>
    <ul class="mb-0">
        <li>Native Passwörter liegen als Hash in zusätzlichen Tabellen. Der optionale Legacy-Login übernimmt beim erfolgreichen Anmelden einen Hash; das alte Passwortfeld bleibt unverändert.</li>
        <li>Native JWT-Sitzungen werden serverseitig geführt. Logout und Passwortänderung widerrufen die zugehörigen Sitzungen.</li>
        <li>Reset- und Freischaltungs-Tokens sind zweckgebunden, zeitlich begrenzt und einmal verwendbar. Alte Access-Tokens werden nicht als neue Einmaltokens akzeptiert.</li>
        <li>Drupal erwartet vielfach exakt HTTP 200. JSON-Felder, leere Antworten, Header OTT und Bearer-Token gehören zum zu übernehmenden Vertrag.</li>
    </ul>
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Zusätzliche Abhängigkeiten</h2>
    <p>Bei einer Basisadresse mit <code>/rest</code> verwendet Drupal den nativen OTT-Login. Im bisherigen Betrieb bleibt <code>/proxy/ott_login.php</code> zuständig. Newsletter laufen über <code>/newsletter_proxy/nlp.php</code> und <code>/newsletter_proxy/nlp_express.php</code>. Ihre Serverquellen fehlen weiterhin. Ebenso offen sind unter anderem FundraisingBox, Veranstaltungen, Produkt-Synchronisierung und weitere Beauftragtenfunktionen.</p>
    <p class="mb-0">Für <code>POST /users/orders/{orderId}/reorder</code> existiert ein Drupal-Aufrufer, aber kein Mapping im untersuchten Java-Code. Produktiven Quellstand und Implementierung vor der Umschaltung abgleichen.</p>
</div></div>
<div class="card"><div class="card-body">
    <div class="row g-3 mb-3">
        <div class="col-md-5"><label for="adapter-search" class="form-label">Schnittstellen durchsuchen</label><input id="adapter-search" class="form-control" type="search" placeholder="Pfad, Controller oder Drupal-Modul"></div>
        <div class="col-md-4"><label for="adapter-group" class="form-label">Bereich</label><select id="adapter-group" class="form-select"><option value="">Alle Bereiche</option><?php foreach ($groups as $group): ?><option><?= e($group) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label for="adapter-state" class="form-label">Umsetzung</label><select id="adapter-state" class="form-select"><option value="">Alle</option><option value="yes">Nativ implementiert</option><option value="no">Noch nicht portiert</option></select></div>
    </div>
    <p id="adapter-count" class="small text-muted" aria-live="polite"><?= count($routes) ?> Schnittstellen</p>
    <p class="small text-muted">Aufrufer sind statische Pfadtreffer, teilweise über gemeinsame Präfixe. Sie belegen keine produktive Nutzung; dynamische Aufrufe und Altdateien müssen geprüft werden.</p>
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th scope="col">Methode</th><th scope="col">Bisheriger Pfad → Zielpfad</th><th scope="col">Bereich / Status</th><th scope="col">Quellnachweise</th></tr></thead><tbody>
    <?php foreach ($routes as $route): ?>
        <tr data-adapter-route data-implemented="<?= $route['implemented'] ? 'yes' : 'no' ?>" data-group="<?= e($route['group']) ?>">
            <td><span class="badge text-bg-secondary"><?= e($route['method']) ?></span></td>
            <td style="overflow-wrap:anywhere"><code><?= e($route['path']) ?></code><br><span aria-hidden="true">→ </span><code><?= e($route['target']) ?></code></td>
            <td><?= e($route['group']) ?><br><small class="text-muted"><?= e($route['status']) ?></small></td>
            <td><details><summary><?= count($route['references']) ?> mögliche Aufrufer · Quelle</summary><div class="small mt-2" style="max-width:32rem;overflow-wrap:anywhere"><strong>Adapter:</strong><br><?= e($route['source']) ?><br><strong>Drupal:</strong><?php if (!$route['references']): ?><br>Kein literaler Pfadtreffer; Nutzung offen.<?php endif; ?><?php foreach ($route['references'] as $ref): ?><div class="mt-1"><?= e($ref) ?></div><?php endforeach; ?></div></details></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <p id="adapter-empty" class="text-muted" hidden>Keine Schnittstelle entspricht der Suche.</p>
</div></div>
</div></details>
<script src="assets/adapter-services/monitor.js" defer></script>
<?php
layoutEnd(<<<'JS'
(() => {
    const search = document.getElementById('adapter-search');
    const group = document.getElementById('adapter-group');
    const state = document.getElementById('adapter-state');
    const rows = [...document.querySelectorAll('[data-adapter-route]')];
    const update = () => {
        const term = search.value.trim().toLocaleLowerCase('de');
        let count = 0;
        rows.forEach(row => {
            const visible = (!state.value || row.dataset.implemented === state.value) && (!group.value || row.dataset.group === group.value) && row.textContent.toLocaleLowerCase('de').includes(term);
            row.hidden = !visible;
            if (visible) count++;
        });
        document.getElementById('adapter-count').textContent = `${count} von ${rows.length} Schnittstellen`;
        document.getElementById('adapter-empty').hidden = count > 0;
    };
    search.addEventListener('input', update);
    group.addEventListener('change', update);
    state.addEventListener('change', update);
})();
JS
);
