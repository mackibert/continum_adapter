<?php
require_once __DIR__ . '/config.php';
requireModule('bc');
require_once __DIR__ . '/bc_availability.php';
require_once __DIR__ . '/layout.php';

$results = null;
$resultsByName = [];
$runError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check') {
    if (!verifyCsrf()) {
        http_response_code(403);
        $runError = 'Sitzung abgelaufen; Seite neu laden und erneut versuchen.';
    } else {
        @set_time_limit(90);
        try {
            $probe = bcAvailRun(['connect_timeout' => 5, 'timeout' => 12]);
            $results = $probe['checks'];
        } catch (Throwable $exception) {
            error_log('Check-BC-Avail: ' . $exception->getMessage());
            $runError = $exception->getMessage();
        }
    }
}
if (is_array($results)) {
    foreach ($results as $result) $resultsByName[$result['name']] = $result;
}

$csrf = csrfToken();
layoutStart('Check-BC-Avail', 'check_bc_avail', 'bc');
?>
<div class="container-fluid py-3" style="max-width:1180px;">
    <div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-3">
        <div>
            <h1 class="h4 mb-1">Check-BC-Avail</h1>
            <p class="text-muted small mb-0">Read-only-Erreichbarkeitstest der konfigurierten Business-Central-Schnittstellen. Es werden keine Datensätze gelesen oder verändert.</p>
        </div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="check">
            <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-heart-pulse me-1"></i>Jetzt read-only prüfen</button>
        </form>
    </div>

    <?php if ($runError !== null): ?>
        <div class="alert alert-danger py-2" role="alert"><?= e($runError) ?></div>
    <?php endif; ?>

    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>Schnittstelle</th><th>Methode</th><th>Pfad</th><th>Status</th><th>Laufzeit</th><th>Ergebnis</th></tr></thead>
            <tbody>
                <?php
                $interfaces = [
                    ['OAuth Client Credentials', 'POST', '/{tenant}/oauth2/v2.0/token', 'OAuth-Token anfordern; Tokenwert wird nicht angezeigt.'],
                    ['API-Service-Dokument', 'GET', '/api/gob/dhs/v1.0', 'Listet die im BC-API-Service verfügbaren Entity-Sets.'],
                ];
                $selectFields = [
                    'orders' => 'id',
                    'companies' => 'id',
                    'streetdirectories' => 'systemId',
                    'subscriptions' => 'subscriptionId',
                ];
                foreach (BC_AVAIL_ENTITIES as $entity => $name) {
                    $select = $selectFields[$entity] ?? 'no';
                    $rootEntity = in_array($entity, ['companies', 'subscriptions'], true);
                    $path = ($rootEntity ? '' : '/companies({id})') . '/' . $entity . '?$top=0&$select=' . $select;
                    $interfaces[] = [$name, 'GET', $path, 'Read-only-Probe mit null Datensätzen.'];
                }
                foreach ($interfaces as [$name, $method, $path, $description]):
                    $result = $resultsByName[$name] ?? null;
                ?>
                    <tr>
                        <td><?= e($name) ?></td>
                        <td><code><?= e($method) ?></code></td>
                        <td><code><?= e($path) ?></code></td>
                        <td><?php if ($result): ?><span class="badge bg-<?= $result['ok'] ? 'success' : 'danger' ?>"><?= $result['http'] !== null ? 'HTTP ' . (int)$result['http'] : 'Fehler' ?></span><?php else: ?><span class="text-muted">Noch nicht geprüft</span><?php endif; ?></td>
                        <td><?= $result ? (int)$result['ms'] . ' ms' : '—' ?></td>
                        <td><?= $result ? e($result['detail']) : '<span class="text-muted">' . e($description) . '</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr><td>Orders (Anlage)</td><td><code>POST</code></td><td><code>/companies({id})/orders</code></td><td><span class="badge bg-secondary">Nicht getestet</span></td><td>—</td><td class="text-muted small">Schreibender Request; würde ggf. eine Bestellung in BC anlegen.</td></tr>
            </tbody>
        </table>
    </div>
    <?php if ($results !== null): ?><p class="small text-muted mt-2 mb-0">Geprüft am <?= e(date('d.m.Y H:i:s')) ?>.</p><?php endif; ?>
    <p class="small text-muted mt-2 mb-0">Die Entity-Proben verwenden <code>$top=0</code>. Orders und Companies verwenden <code>$select=id</code>; Street Directories <code>$select=systemId</code>; Subscriptions <code>$select=subscriptionId</code>; Contacts und Members <code>$select=no</code>. Companies und Subscriptions liegen am API-Root. HTTP-Antwortkörper werden nicht gespeichert oder angezeigt. Bestellübertragungen per <code>POST /orders</code> werden absichtlich nie durch diese Seite ausgelöst.</p>
</div>
<?php layoutEnd(); ?>
