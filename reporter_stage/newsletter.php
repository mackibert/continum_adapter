<?php
/**
 * Newsletter-Analyse: Anmeldungen & Abmeldungen
 */
require_once __DIR__ . '/config.php';
requireModule('newsletter');
require_once __DIR__ . '/layout.php';

$db = getDb();

// --- Abmeldungen (remove = 'cancel') ---
try {
    $cancelRows = $db->query("
        SELECT YEAR(timestamp) AS yr, MONTH(timestamp) AS mo, email
        FROM newsletter WHERE remove = 'cancel' AND timestamp >= '2026-01-01'
        ORDER BY yr, mo, email
    ")->fetchAll();
} catch (Throwable $e) { $cancelRows = []; }

$monthlyCancels = [];
$cancelEmailMap = [];
foreach ($cancelRows as $row) {
    $key = sprintf('%04d-%02d', $row['yr'], $row['mo']);
    $monthlyCancels[$key] = ($monthlyCancels[$key] ?? 0) + 1;
    $cancelEmailMap[$key][] = $row['email'];
}

// --- Anmeldungen (remove = '1') ---
try {
    $signupRows = $db->query("
        SELECT YEAR(timestamp) AS yr, MONTH(timestamp) AS mo, email
        FROM newsletter WHERE remove = '1' AND timestamp >= '2026-01-01'
        ORDER BY yr, mo, email
    ")->fetchAll();
} catch (Throwable $e) { $signupRows = []; }

$monthlySignups = [];
$signupEmailMap = [];
foreach ($signupRows as $row) {
    $key = sprintf('%04d-%02d', $row['yr'], $row['mo']);
    $monthlySignups[$key] = ($monthlySignups[$key] ?? 0) + 1;
    $signupEmailMap[$key][] = $row['email'];
}

// --- Aussendungen ---
try {
    $sendsRaw = $db->query("
        SELECT DATE_FORMAT(sent_at, '%Y-%m')    AS ym,
               DATE_FORMAT(sent_at, '%d.%m.%Y') AS sent_fmt,
               subject
        FROM newsletter_sends ORDER BY sent_at
    ")->fetchAll();
} catch (Throwable $e) { $sendsRaw = []; }

$sendsByMonth = [];
foreach ($sendsRaw as $s) {
    $sendsByMonth[$s['ym']][] = ['date' => $s['sent_fmt'], 'subject' => $s['subject']];
}
$sendMonths = array_keys($sendsByMonth);

// --- Lückenlose Zeitreihe (Union aus beiden Datensätzen) ---
$allKeys = array_unique(array_merge(array_keys($monthlyCancels), array_keys($monthlySignups)));
if (!empty($allKeys)) {
    sort($allKeys);
    [$fy, $fm] = array_map('intval', explode('-', $allKeys[0]));
    [$ly, $lm] = array_map('intval', explode('-', end($allKeys)));

    $chartLabels  = [];
    $chartCancels = [];
    $chartSignups = [];
    $y = $fy; $m = $fm;
    while ($y < $ly || ($y === $ly && $m <= $lm)) {
        $key           = sprintf('%04d-%02d', $y, $m);
        $chartLabels[]  = $key;
        $chartCancels[] = $monthlyCancels[$key] ?? 0;
        $chartSignups[] = $monthlySignups[$key] ?? 0;
        if (++$m > 12) { $m = 1; $y++; }
    }
} else {
    $chartLabels = $chartCancels = $chartSignups = [];
}

// --- Tabellendaten ---
$monthNames = ['','Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
$tableKeys  = array_unique(array_merge(array_keys($monthlyCancels), array_keys($monthlySignups)));
rsort($tableKeys);
$tableRows = [];
foreach ($tableKeys as $key) {
    [$yr, $mo] = array_map('intval', explode('-', $key));
    $tableRows[] = [
        'key'     => $key,
        'yr'      => $yr,
        'mo'      => $mo,
        'cancels' => $monthlyCancels[$key] ?? 0,
        'signups' => $monthlySignups[$key] ?? 0,
    ];
}

$totalCancels = array_sum($monthlyCancels);
$totalSignups = array_sum($monthlySignups);
$totalSends   = count($sendsRaw);
$netBalance   = $totalSignups - $totalCancels;

// JSON für JavaScript
$jsChartLabels   = json_encode($chartLabels);
$jsChartCancels  = json_encode($chartCancels);
$jsChartSignups  = json_encode($chartSignups);
$jsSendsByMonth  = json_encode($sendsByMonth,  JSON_UNESCAPED_UNICODE);
$jsSendMonths    = json_encode($sendMonths);
$jsCancelEmailMap = json_encode($cancelEmailMap, JSON_UNESCAPED_UNICODE);
$jsSignupEmailMap = json_encode($signupEmailMap, JSON_UNESCAPED_UNICODE);

layoutStart('Newsletter-Analyse', 'newsletter', 'newsletter');
?>

<style>
.nl-stat-card { border-radius: 12px; border: 1px solid #e9ecef; background: #fff; padding: 1.25rem 1.5rem; display: flex; align-items: center; gap: 1rem; }
.nl-stat-icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; flex-shrink: 0; }
.nl-stat-label { font-size: .78rem; color: #6b7280; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; }
.nl-stat-value { font-size: 1.7rem; font-weight: 700; line-height: 1.2; }
.nl-chart-wrap { position: relative; height: 320px; }
.nl-send-badge { display: inline-flex; align-items: center; gap: .3rem; font-size: .75rem; font-weight: 600; background: rgba(200,0,26,.08); color: #C8001A; border-radius: 20px; padding: .2rem .6rem; white-space: nowrap; }
.nl-count-btn { cursor: pointer; border-bottom: 1px dashed currentColor; transition: opacity .12s; }
.nl-count-btn:hover { opacity: .7; }
.nl-sends-item { display: flex; align-items: flex-start; gap: .75rem; padding: .65rem 0; border-bottom: 1px solid #f3f4f6; }
.nl-sends-item:last-child { border-bottom: none; }
.nl-sends-dot { width: 32px; height: 32px; border-radius: 50%; background: rgba(200,0,26,.09); color: #C8001A; display: flex; align-items: center; justify-content: center; font-size: .9rem; flex-shrink: 0; margin-top: 2px; }
.nl-sends-date { font-size: .78rem; color: #6b7280; font-weight: 600; }
.nl-sends-subject { font-size: .9rem; color: #1a1d23; font-weight: 500; }
.nl-sends-meta { font-size: .8rem; font-weight: 600; display: flex; gap: .75rem; margin-top: .2rem; flex-wrap: wrap; }
.nl-email-item { padding: .4rem 0; border-bottom: 1px solid #f3f4f6; font-family: monospace; font-size: .875rem; color: #1a1d23; }
.nl-email-item:last-child { border-bottom: none; }
.nl-modal-cancel .modal-header { background: #C8001A; color: #fff; }
.nl-modal-signup .modal-header { background: #16a34a; color: #fff; }
.modal-header .btn-close { filter: invert(1); }
#copyBtn { font-size: .8rem; }
</style>

<!-- ── Statistik-Karten ── -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-lg-3">
        <div class="nl-stat-card">
            <div class="nl-stat-icon" style="background:rgba(22,163,74,.1);color:#16a34a;">
                <i class="bi bi-person-plus-fill"></i>
            </div>
            <div>
                <div class="nl-stat-label">Anmeldungen gesamt</div>
                <div class="nl-stat-value" style="color:#16a34a;"><?= number_format($totalSignups, 0, ',', '.') ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="nl-stat-card">
            <div class="nl-stat-icon" style="background:rgba(200,0,26,.09);color:#C8001A;">
                <i class="bi bi-person-dash-fill"></i>
            </div>
            <div>
                <div class="nl-stat-label">Abmeldungen gesamt</div>
                <div class="nl-stat-value" style="color:#C8001A;"><?= number_format($totalCancels, 0, ',', '.') ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="nl-stat-card">
            <?php
                $netColor = $netBalance >= 0 ? '#16a34a' : '#C8001A';
                $netBg    = $netBalance >= 0 ? 'rgba(22,163,74,.1)' : 'rgba(200,0,26,.09)';
                $netIcon  = $netBalance >= 0 ? 'bi-graph-up-arrow' : 'bi-graph-down-arrow';
            ?>
            <div class="nl-stat-icon" style="background:<?= $netBg ?>;color:<?= $netColor ?>;">
                <i class="bi <?= $netIcon ?>"></i>
            </div>
            <div>
                <div class="nl-stat-label">Netto-Wachstum</div>
                <div class="nl-stat-value" style="color:<?= $netColor ?>;">
                    <?= ($netBalance >= 0 ? '+' : '') . number_format($netBalance, 0, ',', '.') ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="nl-stat-card">
            <div class="nl-stat-icon" style="background:rgba(200,0,26,.09);color:#C8001A;">
                <i class="bi bi-send-fill"></i>
            </div>
            <div>
                <div class="nl-stat-label">Aussendungen gesamt</div>
                <div class="nl-stat-value"><?= $totalSends ?></div>
            </div>
        </div>
    </div>
</div>

<!-- ── Zeitverlauf-Diagramm ── -->
<div class="card mb-4">
    <div class="card-header py-3 d-flex align-items-center gap-3 flex-wrap">
        <span><i class="bi bi-bar-chart-line-fill me-1"></i>An- und Abmeldungen pro Monat</span>
        <div class="d-flex align-items-center gap-3 ms-auto" style="font-size:.8rem;color:#6b7280;font-weight:500;">
            <span class="d-flex align-items-center gap-1">
                <span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:rgba(22,163,74,.7);"></span>Anmeldungen
            </span>
            <span class="d-flex align-items-center gap-1">
                <span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:rgba(200,0,26,.6);"></span>Abmeldungen
            </span>
            <span class="d-flex align-items-center gap-1">
                <span style="display:inline-block;width:18px;height:2px;border-top:2px dashed #C8001A;vertical-align:middle;"></span>Aussendung
            </span>
        </div>
    </div>
    <div class="card-body">
        <?php if (empty($chartLabels)): ?>
            <div class="text-muted text-center py-5">Keine Daten vorhanden.</div>
        <?php else: ?>
            <div class="nl-chart-wrap">
                <canvas id="nlChart"></canvas>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- ── Tabelle + Aussendungsliste ── -->
<div class="row g-4">

    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header py-3 d-flex align-items-center">
                <i class="bi bi-table me-2"></i>Monatliche Übersicht
                <span class="ms-auto text-muted" style="font-size:.8rem;font-weight:400;">
                    Zahlen anklicken → E-Mail-Liste
                </span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($tableRows)): ?>
                    <div class="text-muted text-center py-5">Keine Daten vorhanden.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Jahr</th>
                                <th>Monat</th>
                                <th class="text-end" style="color:#16a34a;">Anm.</th>
                                <th class="text-end" style="color:#C8001A;">Abm.</th>
                                <th class="text-end">Netto</th>
                                <th class="pe-3">Aussendung</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($tableRows as $row):
                            $moName       = $monthNames[$row['mo']];
                            $label        = $moName . ' ' . $row['yr'];
                            $sendsInMonth = $sendsByMonth[$row['key']] ?? [];
                            $net          = $row['signups'] - $row['cancels'];
                            $netStyle     = $net > 0 ? 'color:#16a34a;' : ($net < 0 ? 'color:#C8001A;' : 'color:#6b7280;');
                            $netStr       = ($net > 0 ? '+' : '') . $net;
                        ?>
                        <tr>
                            <td class="ps-3 fw-semibold"><?= $row['yr'] ?></td>
                            <td><?= e($moName) ?></td>
                            <td class="text-end">
                                <?php if ($row['signups'] > 0): ?>
                                <span class="nl-count-btn fw-bold"
                                      style="color:#16a34a;"
                                      data-key="<?= e($row['key']) ?>"
                                      data-label="<?= e($label) ?>"
                                      data-mode="signup"><?= $row['signups'] ?></span>
                                <?php else: ?>
                                <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?php if ($row['cancels'] > 0): ?>
                                <span class="nl-count-btn fw-bold"
                                      style="color:#C8001A;"
                                      data-key="<?= e($row['key']) ?>"
                                      data-label="<?= e($label) ?>"
                                      data-mode="cancel"><?= $row['cancels'] ?></span>
                                <?php else: ?>
                                <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end fw-semibold" style="<?= $netStyle ?>"><?= $netStr ?></td>
                            <td class="pe-3">
                                <?php if ($sendsInMonth): ?>
                                    <span class="nl-send-badge">
                                        <i class="bi bi-send-fill" style="font-size:.65rem;"></i>
                                        <?= count($sendsInMonth) === 1
                                            ? $sendsInMonth[0]['date']
                                            : count($sendsInMonth) . '×' ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Aussendungs-Timeline -->
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header py-3">
                <i class="bi bi-send-fill me-1"></i>Newsletteraussendungen
            </div>
            <div class="card-body" style="max-height:520px;overflow-y:auto;">
                <?php if (empty($sendsRaw)): ?>
                    <div class="text-muted text-center py-5">Keine Aussendungen vorhanden.</div>
                <?php else: ?>
                    <?php foreach (array_reverse($sendsRaw) as $s):
                        $cancelsInMonth = $monthlyCancels[$s['ym']] ?? 0;
                        $signupsInMonth = $monthlySignups[$s['ym']] ?? 0;
                    ?>
                    <div class="nl-sends-item">
                        <div class="nl-sends-dot"><i class="bi bi-send"></i></div>
                        <div class="flex-grow-1">
                            <div class="nl-sends-date"><?= e($s['sent_fmt']) ?></div>
                            <div class="nl-sends-subject"><?= e($s['subject']) ?></div>
                            <?php if ($signupsInMonth > 0 || $cancelsInMonth > 0): ?>
                            <div class="nl-sends-meta">
                                <?php if ($signupsInMonth > 0): ?>
                                <span style="color:#16a34a;">
                                    <i class="bi bi-person-plus"></i>
                                    <?= $signupsInMonth ?> Anmeldung<?= $signupsInMonth > 1 ? 'en' : '' ?>
                                </span>
                                <?php endif; ?>
                                <?php if ($cancelsInMonth > 0): ?>
                                <span style="color:#C8001A;">
                                    <i class="bi bi-person-dash"></i>
                                    <?= $cancelsInMonth ?> Abmeldung<?= $cancelsInMonth > 1 ? 'en' : '' ?>
                                </span>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>

<!-- ── Modal: E-Mail-Liste ── -->
<div class="modal fade" id="emailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" id="emailModalHeader">
                <h5 class="modal-title" id="modalTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="emailModalCount" class="text-muted small mb-2"></div>
                <div id="emailList"></div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" id="copyBtn" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-clipboard"></i> Alle kopieren
                </button>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Schließen</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    const chartLabels   = <?= $jsChartLabels ?>;
    const chartCancels  = <?= $jsChartCancels ?>;
    const chartSignups  = <?= $jsChartSignups ?>;
    const sendsByMonth  = <?= $jsSendsByMonth ?>;
    const sendMonths    = <?= $jsSendMonths ?>;
    const cancelEmailMap = <?= $jsCancelEmailMap ?>;
    const signupEmailMap = <?= $jsSignupEmailMap ?>;

    const monthShort = ['Jan','Feb','Mär','Apr','Mai','Jun','Jul','Aug','Sep','Okt','Nov','Dez'];
    const displayLabels = chartLabels.map(l => {
        const [y, m] = l.split('-');
        return monthShort[parseInt(m, 10) - 1] + ' \'' + y.slice(2);
    });

    // ── Vertikale Linien für Aussendungen ──
    const verticalLinesPlugin = {
        id: 'verticalLines',
        afterDraw(chart) {
            const { ctx, chartArea, scales } = chart;
            if (!chartArea) return;
            sendMonths.forEach(sm => {
                const idx = chartLabels.indexOf(sm);
                if (idx < 0) return;
                const x = scales.x.getPixelForValue(idx);
                ctx.save();
                ctx.strokeStyle = 'rgba(100,100,100,0.4)';
                ctx.lineWidth   = 1.5;
                ctx.setLineDash([4, 3]);
                ctx.beginPath();
                ctx.moveTo(x, chartArea.top + 10);
                ctx.lineTo(x, chartArea.bottom);
                ctx.stroke();
                ctx.setLineDash([]);
                ctx.fillStyle = 'rgba(80,80,80,0.6)';
                ctx.beginPath();
                ctx.moveTo(x - 4, chartArea.top);
                ctx.lineTo(x + 4, chartArea.top);
                ctx.lineTo(x, chartArea.top + 8);
                ctx.closePath();
                ctx.fill();
                ctx.restore();
            });
        }
    };

    const canvas = document.getElementById('nlChart');
    if (canvas) new Chart(canvas, {
        type: 'bar',
        plugins: [verticalLinesPlugin],
        data: {
            labels: displayLabels,
            datasets: [
                {
                    label: 'Anmeldungen',
                    data: chartSignups,
                    backgroundColor: 'rgba(22,163,74,0.65)',
                    borderColor:     'rgba(22,163,74,0.9)',
                    borderWidth: 1,
                    borderRadius: 3,
                    borderSkipped: false,
                },
                {
                    label: 'Abmeldungen',
                    data: chartCancels,
                    backgroundColor: 'rgba(200,0,26,0.55)',
                    borderColor:     'rgba(200,0,26,0.85)',
                    borderWidth: 1,
                    borderRadius: 3,
                    borderSkipped: false,
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title(ctx) {
                            const key = chartLabels[ctx[0].dataIndex];
                            const [y, m] = key.split('-');
                            const names = ['','Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
                            return names[parseInt(m, 10)] + ' ' + y;
                        },
                        afterBody(ctx) {
                            const key   = chartLabels[ctx[0].dataIndex];
                            const sends = sendsByMonth[key];
                            if (!sends || !sends.length) return [];
                            const lines = ['', '📧 Aussendung(en):'];
                            sends.forEach(s => lines.push('  ' + s.date + '  ' + s.subject));
                            return lines;
                        }
                    }
                }
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: { maxRotation: 45, minRotation: 30, font: { size: 11 } }
                },
                y: {
                    beginAtZero: true,
                    ticks: { precision: 0 },
                    grid: { color: 'rgba(0,0,0,0.05)' }
                }
            }
        }
    });

    // ── Modal ──
    const titleEl  = document.getElementById('modalTitle');
    const countEl  = document.getElementById('emailModalCount');
    const listEl   = document.getElementById('emailList');
    const headerEl = document.getElementById('emailModalHeader');
    const copyBtn  = document.getElementById('copyBtn');
    let currentEmails = [];

    function openModal(key, label, mode) {
        const isCancel = mode === 'cancel';
        currentEmails  = (isCancel ? cancelEmailMap[key] : signupEmailMap[key]) || [];

        headerEl.style.background = isCancel ? '#C8001A' : '#16a34a';
        titleEl.textContent  = (isCancel ? 'Abmeldungen' : 'Anmeldungen') + ' ' + label;
        countEl.textContent  = currentEmails.length + (isCancel ? ' Abmeldung' : ' Anmeldung') +
                               (currentEmails.length !== 1 ? 'en' : '');
        listEl.innerHTML = currentEmails.length
            ? currentEmails.map(e => '<div class="nl-email-item">' + e + '</div>').join('')
            : '<div class="text-muted py-2">Keine E-Mails gefunden.</div>';

        bootstrap.Modal.getOrCreateInstance(document.getElementById('emailModal')).show();
    }

    document.querySelectorAll('.nl-count-btn').forEach(el => {
        el.addEventListener('click', e => {
            e.stopPropagation();
            openModal(el.dataset.key, el.dataset.label, el.dataset.mode);
        });
    });

    copyBtn.addEventListener('click', () => {
        if (!currentEmails.length) return;
        navigator.clipboard.writeText(currentEmails.join('\n')).then(() => {
            copyBtn.innerHTML = '<i class="bi bi-check2"></i> Kopiert!';
            setTimeout(() => { copyBtn.innerHTML = '<i class="bi bi-clipboard"></i> Alle kopieren'; }, 2000);
        });
    });
})();
</script>

<?php layoutEnd(); ?>
