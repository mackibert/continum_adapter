<?php
/**
 * Order-Metriken — Performance-Dashboard für den BC-Sync.
 *
 * Liest die von order.php geschriebenen Tabellen:
 *   - order_sync_metrics : eine Zeile je übertragener Order (BC-Timing-Aufschlüsselung)
 *   - order_sync_runs    : eine Zeile je Lauf (Aggregat)
 *
 * Beide liegen im selben Schema wie z2/orderstatus, daher via getDb() erreichbar.
 * Admin-only. Charts via Chart.js (CDN).
 */
require_once __DIR__ . '/config.php';
requireModule('bestellungen');
if (!isAdmin()) { http_response_code(403); die('Kein Zugriff.'); }

function omParseDate(string $s, string $fallback): string
{
    $s = trim($s);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : $fallback;
}

function omPercentile(array $sortedVals, float $p): ?float
{
    $n = count($sortedVals);
    if ($n === 0) return null;
    $rank = ($p / 100) * ($n - 1);
    $low  = (int)floor($rank);
    $high = (int)ceil($rank);
    if ($low === $high) return round((float)$sortedVals[$low], 1);
    return round((float)$sortedVals[$low] + ((float)$sortedVals[$high] - (float)$sortedVals[$low]) * ($rank - $low), 1);
}

function omMs(?float $v): string
{
    if ($v === null) return '—';
    if ($v >= 1000) return number_format($v / 1000, 2, ',', '.') . ' s';
    return number_format($v, 0, ',', '.') . ' ms';
}

// ── Eingaben ─────────────────────────────────────────────────────────────────
$from = omParseDate((string)($_GET['from'] ?? ''), date('Y-m-d', strtotime('-7 days')));
$to   = omParseDate((string)($_GET['to']   ?? ''), date('Y-m-d'));
if ($from > $to) { [$from, $to] = [$to, $from]; }
$fromTs = $from . ' 00:00:00';
$toTs   = $to   . ' 23:59:59';

$db        = getDb();
$tablesOk  = true;
$error     = null;
$agg       = null;
$daily     = [];
$runs      = [];
$slow      = [];
$p50 = $p95 = $p99 = null;

try {
    $has = $db->query("SHOW TABLES LIKE 'order_sync_metrics'")->fetchColumn();
    if ($has === false) {
        $tablesOk = false;
    } else {
        // Aggregat über den Zeitraum
        $st = $db->prepare(
            "SELECT
                COUNT(*) AS n,
                SUM(status = 'sent')  AS sent,
                SUM(status = 'error') AS err,
                ROUND(AVG(bc_total_ms), 1)  AS bc_avg,
                ROUND(AVG(bc_server_ms), 1) AS bc_srv,
                ROUND(AVG(backend_ms), 1)   AS backend_avg,
                ROUND(AVG(bc_dns_ms), 1)     AS dns_avg,
                ROUND(AVG(bc_connect_ms), 1) AS connect_avg,
                ROUND(AVG(bc_tls_ms), 1)     AS tls_avg,
                ROUND(AVG(item_ms), 1)       AS item_avg,
                MAX(bc_total_ms) AS bc_max
             FROM order_sync_metrics
             WHERE created_at BETWEEN :from AND :to"
        );
        $st->execute([':from' => $fromTs, ':to' => $toTs]);
        $agg = $st->fetch(PDO::FETCH_ASSOC);

        // Perzentile (in PHP, gekappt)
        $pst = $db->prepare(
            "SELECT bc_total_ms FROM order_sync_metrics
             WHERE created_at BETWEEN :from AND :to AND bc_total_ms IS NOT NULL
             ORDER BY bc_total_ms ASC LIMIT 100000"
        );
        $pst->execute([':from' => $fromTs, ':to' => $toTs]);
        $vals = array_map('floatval', $pst->fetchAll(PDO::FETCH_COLUMN));
        $p50 = omPercentile($vals, 50);
        $p95 = omPercentile($vals, 95);
        $p99 = omPercentile($vals, 99);

        // Tagesreihe
        $dst = $db->prepare(
            "SELECT DATE(created_at) AS d, COUNT(*) AS n,
                    ROUND(AVG(bc_total_ms), 1) AS bc_avg,
                    MAX(bc_total_ms) AS bc_max,
                    ROUND(AVG(backend_ms), 1) AS backend_avg,
                    SUM(status = 'error') AS err
             FROM order_sync_metrics
             WHERE created_at BETWEEN :from AND :to
             GROUP BY DATE(created_at) ORDER BY d ASC"
        );
        $dst->execute([':from' => $fromTs, ':to' => $toTs]);
        $daily = $dst->fetchAll(PDO::FETCH_ASSOC);

        // Langsamste Orders
        $sst = $db->prepare(
            "SELECT order_id, identifikation, http_code, status, bc_total_ms, bc_server_ms, backend_ms, created_at
             FROM order_sync_metrics
             WHERE created_at BETWEEN :from AND :to AND bc_total_ms IS NOT NULL
             ORDER BY bc_total_ms DESC LIMIT 20"
        );
        $sst->execute([':from' => $fromTs, ':to' => $toTs]);
        $slow = $sst->fetchAll(PDO::FETCH_ASSOC);

        // Letzte Läufe (sofern Tabelle existiert)
        if ($db->query("SHOW TABLES LIKE 'order_sync_runs'")->fetchColumn() !== false) {
            $runs = $db->query(
                "SELECT run_id, started_at, finished_at, mode, `force`, candidates, sent, errors,
                        run_ms, bc_avg_ms, bc_p50_ms, bc_p95_ms, bc_max_ms, throughput_per_s
                 FROM order_sync_runs
                 WHERE sent > 0
                 ORDER BY started_at DESC LIMIT 200"
            )->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

require_once __DIR__ . '/layout.php';
layoutStart('Order-Metriken', 'order_metrics', 'bestellungen');

$n        = (int)($agg['n'] ?? 0);
$errCnt   = (int)($agg['err'] ?? 0);
$errRate  = $n > 0 ? round($errCnt / $n * 100, 1) : 0.0;
$baseQ    = http_build_query(['from' => $from, 'to' => $to]);

// Chart-Daten
$chartLabels = array_map(static fn($r) => $r['d'], $daily);
$chartBcAvg  = array_map(static fn($r) => $r['bc_avg'] !== null ? (float)$r['bc_avg'] : null, $daily);
$chartBcMax  = array_map(static fn($r) => $r['bc_max'] !== null ? (float)$r['bc_max'] : null, $daily);
$chartBack   = array_map(static fn($r) => $r['backend_avg'] !== null ? (float)$r['backend_avg'] : null, $daily);
$chartN      = array_map(static fn($r) => (int)$r['n'], $daily);
$chartErr    = array_map(static fn($r) => (int)$r['err'], $daily);

// Latenz-Aufschlüsselung (Ø)
$dns = (float)($agg['dns_avg'] ?? 0);
$con = (float)($agg['connect_avg'] ?? 0);
$tls = (float)($agg['tls_avg'] ?? 0);
$srv = (float)($agg['bc_srv'] ?? 0);
$rest = max(0.0, (float)($agg['bc_avg'] ?? 0) - $dns - $con - $tls - $srv);
?>
<style>
.om-kpi { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:14px 16px; height:100%; }
.om-kpi .lbl { font-size:.72rem; text-transform:uppercase; letter-spacing:.04em; color:#64748b; font-weight:600; }
.om-kpi .val { font-size:1.5rem; font-weight:700; line-height:1.1; margin-top:4px; }
.om-kpi .sub { font-size:.72rem; color:#94a3b8; }
.om-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:14px 16px; margin-bottom:1rem; }
.om-card h6 { font-size:.8rem; text-transform:uppercase; letter-spacing:.03em; color:#64748b; font-weight:700; margin-bottom:.75rem; }
.om-table { font-size:.8rem; }
.om-table th { font-size:.68rem; text-transform:uppercase; letter-spacing:.03em; color:#64748b; white-space:nowrap; }
/* Vertikal scrollbarer Tabellen-Container mit fixiertem Kopf */
.om-scroll { max-height:460px; overflow-y:auto; }
.om-scroll thead th { position:sticky; top:0; z-index:1; background:#fff; box-shadow:inset 0 -1px 0 #e5e7eb; }
.om-filter { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:12px 14px; margin-bottom:1rem; }
.om-filter label { font-size:.72rem; color:#64748b; font-weight:600; }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h5 class="mb-0"><i class="bi bi-speedometer2 me-2"></i>Order-Metriken — BC-Performance</h5>
    <span class="text-muted small"><?= e($from) ?> – <?= e($to) ?></span>
</div>

<form method="get" action="order_metrics.php" class="om-filter">
    <div class="row g-3 align-items-end">
        <div class="col-auto">
            <label for="from" class="d-block">Von</label>
            <input type="date" id="from" name="from" value="<?= e($from) ?>" class="form-control form-control-sm">
        </div>
        <div class="col-auto">
            <label for="to" class="d-block">Bis</label>
            <input type="date" id="to" name="to" value="<?= e($to) ?>" class="form-control form-control-sm">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Filtern</button>
        </div>
    </div>
</form>

<?php if (!$tablesOk): ?>
    <div class="alert alert-info d-flex align-items-center gap-2">
        <i class="bi bi-info-circle-fill"></i>
        Noch keine Metriken vorhanden. Die Tabellen <code>order_sync_metrics</code>/<code>order_sync_runs</code>
        werden beim ersten <code>order.php</code>-Lauf mit aktivierten Metriken (<code>METRICS_DB=1</code>) automatisch angelegt.
    </div>
<?php elseif ($error !== null): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-triangle-fill"></i><?= e($error) ?>
    </div>
<?php else: ?>

<!-- KPIs -->
<div class="row g-3 mb-1">
    <div class="col-6 col-md-3 col-xl-2"><div class="om-kpi"><div class="lbl">Übertragungen</div><div class="val"><?= number_format($n, 0, ',', '.') ?></div><div class="sub"><?= number_format((int)($agg['sent'] ?? 0), 0, ',', '.') ?> sent</div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="om-kpi"><div class="lbl">Ø BC-Zeit</div><div class="val"><?= omMs($agg['bc_avg'] !== null ? (float)$agg['bc_avg'] : null) ?></div><div class="sub">Server Ø <?= omMs($srv ?: null) ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="om-kpi"><div class="lbl">BC p95</div><div class="val"><?= omMs($p95) ?></div><div class="sub">p50 <?= omMs($p50) ?> · p99 <?= omMs($p99) ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="om-kpi"><div class="lbl">BC max</div><div class="val"><?= omMs($agg['bc_max'] !== null ? (float)$agg['bc_max'] : null) ?></div><div class="sub">Spitze</div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="om-kpi"><div class="lbl">Ø Backend</div><div class="val"><?= omMs($agg['backend_avg'] !== null ? (float)$agg['backend_avg'] : null) ?></div><div class="sub">item Ø <?= omMs($agg['item_avg'] !== null ? (float)$agg['item_avg'] : null) ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="om-kpi"><div class="lbl">Fehlerrate</div><div class="val <?= $errRate > 0 ? 'text-danger' : '' ?>"><?= number_format($errRate, 1, ',', '.') ?> %</div><div class="sub"><?= number_format($errCnt, 0, ',', '.') ?> Fehler</div></div></div>
</div>

<div class="row g-3">
    <!-- BC-Latenz über Zeit -->
    <div class="col-12 col-xl-8">
        <div class="om-card">
            <h6>BC-Latenz pro Tag (ms)</h6>
            <canvas id="omLatency" height="110"></canvas>
        </div>
    </div>
    <!-- Latenz-Aufschlüsselung -->
    <div class="col-12 col-xl-4">
        <div class="om-card">
            <h6>Ø Latenz-Aufschlüsselung</h6>
            <canvas id="omBreakdown" height="110"></canvas>
            <div class="small text-muted mt-2">
                DNS <?= omMs($dns ?: null) ?> · Connect <?= omMs($con ?: null) ?> · TLS <?= omMs($tls ?: null) ?>
                · Server <?= omMs($srv ?: null) ?> · Übrige <?= omMs($rest ?: null) ?>
            </div>
        </div>
    </div>
    <!-- Volumen -->
    <div class="col-12 col-xl-8">
        <div class="om-card">
            <h6>Übertragungen pro Tag</h6>
            <canvas id="omVolume" height="90"></canvas>
        </div>
    </div>
</div>

<!-- Letzte Läufe -->
<div class="om-card">
    <h6>Letzte Läufe <span class="text-muted fw-normal text-lowercase" style="font-size:.7rem;">(nur Läufe mit Übertragungen)</span></h6>
    <div class="table-responsive om-scroll">
        <table class="table table-sm table-hover align-middle om-table mb-0">
            <thead>
                <tr>
                    <th>Start</th><th>Modus</th><th>Force</th>
                    <th class="text-end">Kand.</th><th class="text-end">Sent</th><th class="text-end">Fehler</th>
                    <th class="text-end">Ø BC</th><th class="text-end">p95</th><th class="text-end">max</th>
                    <th class="text-end">Durchsatz</th><th class="text-end">Laufdauer</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($runs)): ?>
                    <tr><td colspan="11" class="text-center text-muted py-3">Keine Läufe mit Übertragungen erfasst.</td></tr>
                <?php else: foreach ($runs as $r): ?>
                    <tr>
                        <td class="text-muted"><?= $r['started_at'] ? date('d.m.Y H:i', strtotime($r['started_at'])) : '—' ?></td>
                        <td><span class="badge bg-secondary" style="font-size:.66rem;"><?= e((string)$r['mode']) ?></span></td>
                        <td><?= (int)$r['force'] ? '<span class="badge bg-danger" style="font-size:.66rem;">force</span>' : '—' ?></td>
                        <td class="text-end"><?= number_format((int)$r['candidates'], 0, ',', '.') ?></td>
                        <td class="text-end"><?= number_format((int)$r['sent'], 0, ',', '.') ?></td>
                        <td class="text-end <?= (int)$r['errors'] > 0 ? 'text-danger fw-semibold' : '' ?>"><?= number_format((int)$r['errors'], 0, ',', '.') ?></td>
                        <td class="text-end"><?= omMs($r['bc_avg_ms'] !== null ? (float)$r['bc_avg_ms'] : null) ?></td>
                        <td class="text-end"><?= omMs($r['bc_p95_ms'] !== null ? (float)$r['bc_p95_ms'] : null) ?></td>
                        <td class="text-end"><?= omMs($r['bc_max_ms'] !== null ? (float)$r['bc_max_ms'] : null) ?></td>
                        <td class="text-end"><?= $r['throughput_per_s'] !== null ? number_format((float)$r['throughput_per_s'], 2, ',', '.') . '/s' : '—' ?></td>
                        <td class="text-end"><?= omMs($r['run_ms'] !== null ? (float)$r['run_ms'] : null) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Langsamste Orders -->
<div class="om-card">
    <h6>Langsamste Orders (Top 20)</h6>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle om-table mb-0">
            <thead>
                <tr>
                    <th>Zeitpunkt</th><th>Order</th><th>Identifikation</th><th>HTTP</th><th>Status</th>
                    <th class="text-end">BC total</th><th class="text-end">BC server</th><th class="text-end">Backend</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($slow)): ?>
                    <tr><td colspan="8" class="text-center text-muted py-3">Keine Daten im Zeitraum.</td></tr>
                <?php else: foreach ($slow as $r): ?>
                    <tr>
                        <td class="text-muted"><?= $r['created_at'] ? date('d.m.Y H:i', strtotime($r['created_at'])) : '—' ?></td>
                        <td><a href="bestellungen.php?action=view&id=<?= (int)$r['order_id'] ?>" class="text-decoration-none"><?= (int)$r['order_id'] ?></a></td>
                        <td class="font-monospace" style="font-size:.74rem;"><?= e((string)($r['identifikation'] ?? '')) ?></td>
                        <td><?php $hc=(int)$r['http_code']; ?><span class="badge <?= $hc>=200&&$hc<300?'bg-success':($hc?'bg-danger':'bg-secondary') ?>" style="font-size:.66rem;"><?= $hc ?: '—' ?></span></td>
                        <td><span class="badge <?= $r['status']==='sent'?'bg-success':'bg-danger' ?>" style="font-size:.66rem;"><?= e((string)$r['status']) ?></span></td>
                        <td class="text-end fw-semibold"><?= omMs($r['bc_total_ms'] !== null ? (float)$r['bc_total_ms'] : null) ?></td>
                        <td class="text-end"><?= omMs($r['bc_server_ms'] !== null ? (float)$r['bc_server_ms'] : null) ?></td>
                        <td class="text-end"><?= omMs($r['backend_ms'] !== null ? (float)$r['backend_ms'] : null) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    if (typeof Chart === 'undefined') return;
    const labels = <?= json_encode($chartLabels) ?>;
    const bcAvg  = <?= json_encode($chartBcAvg) ?>;
    const bcMax  = <?= json_encode($chartBcMax) ?>;
    const back   = <?= json_encode($chartBack) ?>;
    const vol    = <?= json_encode($chartN) ?>;
    const errs   = <?= json_encode($chartErr) ?>;

    const grid = { grid: { color: 'rgba(0,0,0,.05)' }, ticks: { font: { size: 10 } } };

    new Chart(document.getElementById('omLatency'), {
        type: 'line',
        data: { labels, datasets: [
            { label: 'Ø BC total', data: bcAvg, borderColor: '#2563eb', backgroundColor: 'rgba(37,99,235,.1)', tension: .3, fill: true },
            { label: 'BC max', data: bcMax, borderColor: '#f59e0b', tension: .3, fill: false, borderDash: [4,3] },
            { label: 'Ø Backend', data: back, borderColor: '#10b981', tension: .3, fill: false }
        ]},
        options: { responsive: true, interaction: { mode: 'index', intersect: false },
            plugins: { legend: { labels: { font: { size: 11 }, boxWidth: 12 } } },
            scales: { x: grid, y: { ...grid, beginAtZero: true, title: { display: true, text: 'ms' } } } }
    });

    new Chart(document.getElementById('omBreakdown'), {
        type: 'doughnut',
        data: { labels: ['DNS','Connect','TLS','Server','Übrige'],
            datasets: [{ data: [<?= $dns ?>, <?= $con ?>, <?= $tls ?>, <?= $srv ?>, <?= round($rest,1) ?>],
                backgroundColor: ['#94a3b8','#60a5fa','#a78bfa','#2563eb','#cbd5e1'] }] },
        options: { responsive: true, plugins: { legend: { position: 'bottom', labels: { font: { size: 10 }, boxWidth: 10 } } } }
    });

    new Chart(document.getElementById('omVolume'), {
        type: 'bar',
        data: { labels, datasets: [
            { label: 'Übertragungen', data: vol, backgroundColor: '#3b82f6' },
            { label: 'Fehler', data: errs, backgroundColor: '#ef4444' }
        ]},
        options: { responsive: true,
            plugins: { legend: { labels: { font: { size: 11 }, boxWidth: 12 } } },
            scales: { x: { ...grid, stacked: true }, y: { ...grid, stacked: true, beginAtZero: true } } }
    });
})();
</script>

<?php endif; ?>

<?php
layoutEnd();
