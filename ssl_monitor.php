<?php
/**
 * ssl_monitor.php — SSL-Zertifikats-Überwachung
 *
 * Prüft ~20 Domains auf Gültigkeit, Ablaufdatum und Aussteller.
 * Ergebnisse werden in data/ssl_cache.json gecacht (TTL 1 h).
 *
 * Actions:
 *   (kein)             → zeige gecachte Ergebnisse
 *   ?action=refresh    → alle Certs neu prüfen, speichern, redirect
 *   ?action=refresh_ajax → alle Certs neu prüfen, JSON-Antwort
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ssl_check.php';
require_once __DIR__ . '/layout.php';

// Zugang über Modul 'ssl' (Admins haben automatisch Zugriff).
requireModule('ssl');

// Konfiguration, Prüf-, Cache- und Bewertungsfunktionen liegen in ssl_check.php
// (gemeinsam genutzt von dieser Seite und CLI-Reports wie daily_status.php).

// ── Request-Handler ────────────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';

if ($action === 'refresh') {
    if (!verifyCsrf()) {
        http_response_code(400);
        echo 'Ungueltiges CSRF-Token';
        exit;
    }
    $results = checkAllCerts();
    saveSslCache($results);
    header('Location: ssl_monitor.php?refreshed=1');
    exit;
}

if ($action === 'refresh_ajax') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        http_response_code(403);
        echo json_encode(['error' => 'Nur AJAX']);
        exit;
    }
    $results = checkAllCerts();
    saveSslCache($results);
    echo json_encode(['ts' => time(), 'results' => $results]);
    exit;
}

// ── Daten laden (Cache oder Erstprüfung) ───────────────────────────────────────
$cacheData = loadSslCache();
$fromCache  = true;

if ($cacheData === null) {
    // Kein gültiger Cache → einmalig direkt prüfen (blockiert kurz, aber nur beim ersten Aufruf)
    $rawResults = checkAllCerts();
    saveSslCache($rawResults);
    $cacheTs    = time();
    $fromCache  = false;
} else {
    $rawResults = $cacheData['results'];
    $cacheTs    = $cacheData['ts'];
}

if (!is_array($rawResults)) {
    $rawResults = [];
}

// Fehlende Domains aus der Konfiguration mit Platzhalter auffüllen
foreach (SSL_DOMAINS as $domain) {
    if (!isset($rawResults[$domain]) || !is_array($rawResults[$domain])) {
        $rawResults[$domain] = [
            'host'       => $domain,
            'error'      => 'Kein Prüfergebnis vorhanden',
            'checked_at' => time(),
        ];
    }
}

$overall  = overallStatus($rawResults);
$csrfTok  = csrfToken();
$refreshed = !empty($_GET['refreshed']);
$buildStamp = @date('Y-m-d H:i:s', @filemtime(__FILE__)) ?: 'n/a';

// ── Zusammenfassung ───────────────────────────────────────────────────────────
$countOk       = 0;
$countWarning  = 0;
$countCritical = 0;
$countError    = 0;
foreach ($rawResults as $r) {
    if (!empty($r['error'])) { $countError++;    continue; }
    $d = $r['days_left'] ?? 0;
    if ($d <= 0 || $d <= SSL_CRITICAL_DAYS)     $countCritical++;
    elseif ($d <= SSL_WARNING_DAYS)             $countWarning++;
    else                                        $countOk++;
}

// ── HTML-Ausgabe ──────────────────────────────────────────────────────────────
layoutStart('SSL-Monitor', 'ssl_monitor');
?>

<style>
.ssl-status-bar {
    height: 6px;
    border-radius: 3px;
}
.cert-row td { vertical-align: middle; }
.cert-san { font-size: .72rem; color: #6c757d; max-width: 300px; }
.badge-ok       { background-color: #198754 !important; }
.badge-warning  { background-color: #fd7e14 !important; }
.badge-danger   { background-color: #dc3545 !important; }
.progress-bar-ok       { background: #198754; }
.progress-bar-warning  { background: #fd7e14; }
.progress-bar-danger   { background: #dc3545; }
.overall-banner {
    border-radius: 10px;
    padding: 1rem 1.5rem;
    margin-bottom: 1.5rem;
    display: flex;
    align-items: center;
    gap: 1rem;
}
.overall-ok      { background: #d1e7dd; border: 1px solid #a3cfbb; color: #0a3622; }
.overall-warning { background: #fff3cd; border: 1px solid #ffda6a; color: #664d03; }
.overall-danger  { background: #f8d7da; border: 1px solid #f1aeb5; color: #58151c; }
</style>

<div class="top-bar">
    <div>
        <h4 class="mb-0 fw-bold"><i class="bi bi-shield-lock-fill me-2" style="color:var(--dhs-red)"></i>SSL-Monitor</h4>
        <small class="text-muted">
            <?= count(SSL_DOMAINS) ?> Domains überwacht &bull;
            Letzte Prüfung: <?= date('d.m.Y H:i:s', $cacheTs) ?>
            &bull; Build: <?= e($buildStamp) ?>
            <?php if ($fromCache): ?>
                <span class="badge bg-secondary ms-1">Cache</span>
            <?php else: ?>
                <span class="badge bg-success ms-1">Frisch</span>
            <?php endif; ?>
        </small>
    </div>
    <div class="d-flex gap-2 align-items-center">
        <button class="btn btn-outline-secondary btn-sm" id="btnRefreshAjax">
            <i class="bi bi-arrow-clockwise me-1"></i>Jetzt prüfen
        </button>
        <form method="post" action="ssl_monitor.php?action=refresh" class="m-0"
              onsubmit="return confirm('Alle Zertifikate neu prüfen? Das kann ~30 Sekunden dauern.')">
            <input type="hidden" name="csrf_token" value="<?= e($csrfTok) ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger">
                <i class="bi bi-shield-check me-1"></i>Vollständige Prüfung
            </button>
        </form>
    </div>
</div>

<?php if ($refreshed): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-check-circle-fill me-2"></i>Alle Zertifikate wurden erfolgreich neu geprüft.
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php
try {
?>

<!-- Gesamtstatus-Banner -->
<div class="overall-banner overall-<?= $overall ?>">
    <?php
    $bannerIcon  = $overall === 'success' ? 'bi-check-circle-fill' : ($overall === 'warning' ? 'bi-exclamation-triangle-fill' : 'bi-x-circle-fill');
    $bannerText  = $overall === 'success' ? 'Alle Zertifikate sind gültig.' : ($overall === 'warning' ? 'Einige Zertifikate laufen bald ab.' : 'Kritische Zertifikatsprobleme erkannt!');
    ?>
    <i class="bi <?= $bannerIcon ?> fs-4"></i>
    <strong><?= $bannerText ?></strong>
</div>

<!-- Zusammenfassungs-Kacheln -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card text-center p-3">
            <div class="fs-2 fw-bold text-success"><?= $countOk ?></div>
            <div class="small text-muted"><i class="bi bi-check-circle-fill text-success me-1"></i>OK</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center p-3">
            <div class="fs-2 fw-bold" style="color:#fd7e14"><?= $countWarning ?></div>
            <div class="small text-muted"><i class="bi bi-exclamation-triangle-fill me-1" style="color:#fd7e14"></i>Warnung (≤<?= SSL_WARNING_DAYS ?> Tage)</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center p-3">
            <div class="fs-2 fw-bold text-danger"><?= $countCritical ?></div>
            <div class="small text-muted"><i class="bi bi-exclamation-octagon-fill text-danger me-1"></i>Kritisch (≤<?= SSL_CRITICAL_DAYS ?> Tage)</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center p-3">
            <div class="fs-2 fw-bold text-secondary"><?= $countError ?></div>
            <div class="small text-muted"><i class="bi bi-x-circle-fill text-danger me-1"></i>Fehler / Nicht erreichbar</div>
        </div>
    </div>
</div>

<!-- Geprüfte Domains + Ablaufdatum -->
<div class="card mb-4">
    <div class="card-header">
        <i class="bi bi-list-check me-2"></i>Geprüfte Domains und Zertifikatsablauf
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Domain</th>
                        <th style="width:220px">Ablaufdatum</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rawResults as $host => $r): ?>
                    <tr>
                        <td><strong><?= e($host) ?></strong></td>
                        <td>
                            <?php if (!empty($r['error'])): ?>
                                <span class="text-danger">Nicht lesbar (<?= e($r['error']) ?>)</span>
                            <?php else: ?>
                                <?= e($r['valid_to'] ?? '—') ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Zertifikats-Tabelle -->
<div class="card">
    <div class="card-header d-flex align-items-center justify-content-between">
        <span><i class="bi bi-table me-2"></i>Zertifikats-Details</span>
        <small class="text-muted fw-normal" id="tableStatusText">
            Stand: <?= date('H:i:s', $cacheTs) ?> Uhr
        </small>
    </div>
    <div class="card-body p-0">
        <div id="sslTableWrap">
        <?php renderSslTable($rawResults); ?>
        </div>
    </div>
</div>

<?php
} catch (\Throwable $e) {
?>
<div class="alert alert-danger" role="alert">
    <strong>Fehler im SSL-Monitor:</strong>
    <?= e($e->getMessage()) ?>
    <div class="small mt-1 text-muted">in <?= e($e->getFile()) ?>:<?= (int)$e->getLine() ?></div>
</div>
<?php
}
?>

<?php
// ── Tabellen-Renderfunktion (auch per AJAX wiederverwendet) ───────────────────
function renderSslTable(array $results, bool $echo = true): string {
    ob_start();
    ?>
    <div class="table-responsive">
    <table class="table table-hover mb-0 align-middle">
        <thead class="table-light">
            <tr>
                <th style="width:26px"></th>
                <th>Domain</th>
                <th>Status</th>
                <th>Läuft ab</th>
                <th>Verbleibend</th>
                <th>Aussteller</th>
                <th>Gültig ab</th>
                <th style="width:40px"></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($results as $host => $r):
            [$badgeClass, $badgeLabel, $badgeIcon] = sslStatusBadge($r);
            $hasError = !empty($r['error']);
            $rowClass = $hasError || ($r['days_left'] ?? 999) <= SSL_CRITICAL_DAYS ? 'table-danger' :
                        (($r['days_left'] ?? 999) <= SSL_WARNING_DAYS ? 'table-warning' : '');
        ?>
        <tr class="cert-row <?= $rowClass ?>">
            <td class="ps-3">
                <i class="bi <?= $badgeIcon ?> text-<?= $badgeClass ?>"></i>
            </td>
            <td>
                <strong><?= e($host) ?></strong>
                <?php if (!$hasError && !empty($r['san'])): ?>
                <div class="cert-san"><?= e(implode(', ', array_slice($r['san'], 0, 4))) ?>
                    <?php if (count($r['san']) > 4): ?><span class="text-muted">+<?= count($r['san']) - 4 ?></span><?php endif; ?>
                </div>
                <?php endif; ?>
            </td>
            <td>
                <span class="badge text-white badge-<?= $badgeClass ?>">
                    <?= e($badgeLabel) ?>
                </span>
            </td>
            <td>
                <?php if ($hasError): ?>
                    <span class="text-muted">—</span>
                <?php else: ?>
                    <?= e($r['valid_to']) ?>
                <?php endif; ?>
            </td>
            <td style="min-width:130px">
                <?php if (!$hasError): ?>
                <?php
                    $d     = max(0, $r['days_left']);
                    $pct   = min(100, (int)($d / 365 * 100));
                    $pBar  = $badgeClass === 'success' ? 'progress-bar-ok' : ($badgeClass === 'warning' ? 'progress-bar-warning' : 'progress-bar-danger');
                ?>
                <div class="progress ssl-status-bar mb-1" style="height:6px">
                    <div class="progress-bar <?= $pBar ?>" style="width:<?= $pct ?>%"></div>
                </div>
                <small class="text-<?= $badgeClass ?>">
                    <?= $r['days_left'] > 0 ? $r['days_left'] . ' Tage' : 'Abgelaufen' ?>
                </small>
                <?php else: ?>
                    <small class="text-danger"><?= e($r['error']) ?></small>
                <?php endif; ?>
            </td>
            <td class="text-muted small">
                <?= $hasError ? '—' : e($r['issuer_o'] ?? '?') ?>
            </td>
            <td class="text-muted small">
                <?= $hasError ? '—' : e($r['valid_from'] ?? '?') ?>
            </td>
            <td>
                <a href="https://<?= e($host) ?>" target="_blank" rel="noopener noreferrer"
                   class="btn btn-outline-secondary btn-sm btn-action" title="Website öffnen">
                    <i class="bi bi-box-arrow-up-right"></i>
                </a>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php
    $out = ob_get_clean();
    if ($echo) echo $out;
    return $out;
}
?>

<?php
layoutEnd(<<<'JS'
(function () {
    const btn = document.getElementById('btnRefreshAjax');
    if (!btn) return;

    btn.addEventListener('click', function () {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Prüfe…';

        fetch('ssl_monitor.php?action=refresh_ajax', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(r => r.json())
        .then(data => {
            if (data.error) {
                alert('Fehler: ' + data.error);
                return;
            }
            // Tabelle und Timestamp neu rendern via Reload (einfacher als DOM-Umbau)
            location.href = 'ssl_monitor.php?refreshed=1';
        })
        .catch(err => {
            alert('Netzwerkfehler: ' + err);
        })
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Jetzt prüfen';
        });
    });
})();
JS);
