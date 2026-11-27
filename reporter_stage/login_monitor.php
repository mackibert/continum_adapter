<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
requireLogin();
if (!isAdmin()) { http_response_code(403); exit('Zugriff verweigert.'); }

// ── Befehl ausführen ──────────────────────────────────────────────────────────
$perlExpr = 'print "$1\t$2\t$3\n" if /(\w{3}\s+\d+\s+\d+:\d+:\d+).*email (\S+?)password (.+?)(?:>>|user )/';
$cmd      = "zgrep -h 'dhs_adapter' /var/log/syslog* 2>/dev/null | perl -ne " . escapeshellarg($perlExpr);
$raw      = (string)@shell_exec($cmd);

// ── Daten parsen ──────────────────────────────────────────────────────────────
$entries = [];
$year    = (int)date('Y');
$nowTs   = time();

foreach (explode("\n", trim($raw)) as $line) {
    if ($line === '') continue;
    $parts = explode("\t", $line, 3);
    if (count($parts) < 3) continue;
    [$tsRaw, $email, $password] = $parts;

    $email    = strtolower(trim($email));
    $password = trim($password);
    $tsRaw    = trim($tsRaw);

    $ts = @strtotime($tsRaw . ' ' . $year);
    if ($ts === false || $ts < 0) {
        $ts = null;
    } elseif ($ts > $nowTs + 86400) {
        $ts = @strtotime($tsRaw . ' ' . ($year - 1)) ?: null;
    }

    $entries[] = ['ts' => $ts, 'ts_raw' => $tsRaw, 'email' => $email, 'password' => $password];
}

// ── Statistiken ───────────────────────────────────────────────────────────────
$total   = count($entries);
$byEmail = [];
$byHour  = array_fill(0, 24, 0);
$byDay   = [];
$tsAll   = [];

foreach ($entries as $e) {
    $em = $e['email'];
    if (!isset($byEmail[$em])) {
        $byEmail[$em] = ['count' => 0, 'first' => null, 'last' => null,
                         'passwords' => [], 'tsList' => []];
    }
    $byEmail[$em]['count']++;
    $byEmail[$em]['passwords'][$e['password']] = true;

    if ($e['ts'] !== null) {
        if ($byEmail[$em]['first'] === null || $e['ts'] < $byEmail[$em]['first']) $byEmail[$em]['first'] = $e['ts'];
        if ($byEmail[$em]['last']  === null || $e['ts'] > $byEmail[$em]['last'])  $byEmail[$em]['last']  = $e['ts'];
        $byEmail[$em]['tsList'][] = $e['ts'];
        $byHour[(int)date('G', $e['ts'])]++;
        $byDay[date('Y-m-d', $e['ts'])] = ($byDay[date('Y-m-d', $e['ts'])] ?? 0) + 1;
        $tsAll[] = $e['ts'];
    }
}

// Durchschnittliches Intervall pro E-Mail berechnen
foreach ($byEmail as &$d) {
    $tl = $d['tsList'];
    sort($tl);
    if (count($tl) >= 2) {
        $diffs = [];
        for ($i = 1; $i < count($tl); $i++) $diffs[] = $tl[$i] - $tl[$i - 1];
        $d['avg_interval'] = array_sum($diffs) / count($diffs);
        $d['min_interval'] = min($diffs);
    } else {
        $d['avg_interval'] = null;
        $d['min_interval'] = null;
    }
    $d['unique_pw'] = count($d['passwords']);
}
unset($d);

uasort($byEmail, fn($a, $b) => $b['count'] - $a['count']);

$uniqueEmails = count($byEmail);
$avgAttempts  = $uniqueEmails > 0 ? round($total / $uniqueEmails, 1) : 0;
$firstTs      = $tsAll ? min($tsAll) : null;
$lastTs       = $tsAll ? max($tsAll) : null;

// Wiederholrate-Buckets
$buckets = ['1x' => 0, '2–5x' => 0, '6–10x' => 0, '11+' => 0];
foreach ($byEmail as $d) {
    $c = $d['count'];
    if ($c === 1)     $buckets['1x']++;
    elseif ($c <= 5)  $buckets['2–5x']++;
    elseif ($c <= 10) $buckets['6–10x']++;
    else              $buckets['11+']++;
}

// Top 5 Wiederholer
$top5 = array_slice($byEmail, 0, 5, true);

ksort($byDay);
$recentDays = array_slice($byDay, -30, 30, true);
$maxDay     = $recentDays ? max($recentDays) : 1;
$maxHour    = $byHour     ? max($byHour)     : 1;

// Hilfsfunktionen
function fmtInterval(?float $sec): string {
    if ($sec === null) return '–';
    if ($sec < 60)     return round($sec) . ' s';
    if ($sec < 3600)   return round($sec / 60) . ' min';
    return round($sec / 3600, 1) . ' h';
}

function heatBg(int $val, int $max): string {
    if ($max === 0 || $val === 0) return '#f0f0f0';
    $r = min(1.0, $val / $max);
    if ($r < 0.33) return sprintf('rgb(%d,210,120)', (int)(80 + $r * 3 * 120));
    if ($r < 0.66) return sprintf('rgb(%d,180,60)',  (int)(200 + $r * 55));
    return sprintf('rgb(220,%d,40)', (int)(max(0, 160 - ($r - 0.66) * 3 * 160)));
}

function badgeClass(int $count): string {
    if ($count === 1) return 'bg-success';
    if ($count <= 5)  return 'bg-warning text-dark';
    if ($count <= 10) return 'bg-orange text-white';
    return 'bg-danger';
}

function rowClass(int $count): string {
    if ($count === 1) return '';
    if ($count <= 5)  return 'table-warning';
    if ($count <= 10) return 'table-orange';
    return 'table-danger';
}

require_once __DIR__ . '/layout.php';
layoutStart('Login-Monitor', 'login_monitor', 'mitglieder');
?>
<style>
  .table-orange   { --bs-table-bg: #ffe4cc; }
  .bg-orange      { background:#fd7e14 !important; }
  .heat-grid      { display:grid; grid-template-columns:repeat(24,1fr); gap:3px; }
  .heat-cell      { border-radius:4px; padding:4px 2px; text-align:center; font-size:.7rem; font-weight:600; }
  .day-bar        { height:28px; border-radius:3px; background:#0d6efd; min-width:2px; transition:width .3s; }
  .stat-card      { border-radius:10px; border:1px solid #dee2e6; background:#fff; padding:1.25rem; }
  .pw-list        { max-height:120px; overflow-y:auto; font-size:.72rem; background:#f8f9fa;
                    border-radius:4px; padding:.4rem .6rem; margin-top:.3rem; }
  .sortable th[data-sort] { cursor:pointer; user-select:none; }
  .sortable th[data-sort]:hover { background:#e9ecef; }
  .sortable th[data-sort]::after { content:' ⇅'; opacity:.35; font-size:.7em; }
  .sortable th[data-sort].asc::after  { content:' ▲'; opacity:1; }
  .sortable th[data-sort].desc::after { content:' ▼'; opacity:1; }

  @media print {
    .sidebar, .navbar, .btn, #emailSearch,
    th[data-sort]::after { display:none !important; }
    .main-content { margin-left:0 !important; }
    body { background:#fff !important; font-size:10pt; }
    .stat-card { border:1px solid #ccc !important; box-shadow:none !important;
                 page-break-inside:avoid; margin-bottom:.6rem !important; }
    .heat-cell  { border:1px solid #ddd !important; }
    .pw-list    { display:none !important; }
    #loginTable td:last-child,
    #loginTable th:last-child { display:none !important; }
    .table      { font-size:8pt; }
    .badge      { border:1px solid #999; color:#000 !important;
                  background:#eee !important; -webkit-print-color-adjust:exact; }
    .progress   { border:1px solid #ccc; }
    .progress-bar { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    .heat-grid div { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    .table-warning, .table-orange, .table-danger {
      -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    .day-bar { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    h4 .bi-shield-lock::before { content:''; }
    #print-header { display:block !important; }
    a[href]:after { content:none !important; }
    @page { margin:1.5cm; size:A4; }
  }
</style>
<div id="print-header" style="display:none;" class="mb-3 pb-2 border-bottom">
  <div class="fw-bold fs-5">Login-Monitor — Admin-Report</div>
  <div class="text-muted small">Erstellt: <?= date('d.m.Y H:i:s') ?></div>
</div>

<div class="container-fluid px-4 py-3">

  <div class="d-flex align-items-center justify-content-between mb-3">
    <h4 class="mb-0"><i class="bi bi-shield-lock me-2 text-danger"></i>Login-Monitor</h4>
    <div class="d-flex gap-2">
      <a href="login_monitor.php" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-arrow-clockwise me-1"></i>Aktualisieren
      </a>
      <button onclick="window.print()" class="btn btn-sm btn-outline-danger">
        <i class="bi bi-file-earmark-pdf me-1"></i>Als PDF
      </button>
    </div>
  </div>

<?php if ($total === 0): ?>
  <div class="alert alert-info">
    <i class="bi bi-info-circle me-2"></i>
    Keine Einträge gefunden. Prüfe ob <code>dhs_adapter</code> in <code>/var/log/syslog*</code> vorkommt.
  </div>
<?php else: ?>

  <!-- ── KPI-Karten ──────────────────────────────────────────────────────── -->
  <div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
      <div class="stat-card text-center">
        <div class="fs-2 fw-bold text-danger"><?= number_format($total) ?></div>
        <div class="text-muted small">Gesamt-Versuche</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card text-center">
        <div class="fs-2 fw-bold text-primary"><?= $uniqueEmails ?></div>
        <div class="text-muted small">Eindeutige E-Mails</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card text-center">
        <div class="fs-2 fw-bold text-warning"><?= $avgAttempts ?></div>
        <div class="text-muted small">Ø Versuche / E-Mail</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card text-center">
        <div class="fs-5 fw-bold text-secondary">
          <?= $firstTs ? date('d.m.Y', $firstTs) : '–' ?>
        </div>
        <div class="text-muted small" style="font-size:.7rem">
          bis <?= $lastTs ? date('d.m.Y H:i', $lastTs) : '–' ?>
        </div>
        <div class="text-muted small">Zeitraum</div>
      </div>
    </div>
  </div>

  <!-- ── Wiederholrate + Top-Wiederholer ────────────────────────────────── -->
  <div class="row g-3 mb-4">
    <div class="col-md-5">
      <div class="stat-card h-100">
        <h6 class="fw-semibold mb-3"><i class="bi bi-arrow-repeat me-2"></i>Wiederholrate</h6>
        <?php
        $bucketColors = ['1x' => 'success', '2–5x' => 'warning', '6–10x' => 'orange', '11+' => 'danger'];
        foreach ($buckets as $label => $cnt):
            $pct = $uniqueEmails > 0 ? round($cnt / $uniqueEmails * 100) : 0;
            $col = $bucketColors[$label];
        ?>
        <div class="d-flex align-items-center mb-2">
          <div style="width:52px" class="text-muted small fw-semibold"><?= $label ?></div>
          <div class="flex-grow-1 me-2">
            <div class="progress" style="height:18px;border-radius:4px;">
              <div class="progress-bar bg-<?= $col ?>" style="width:<?= $pct ?>%"></div>
            </div>
          </div>
          <div class="text-end" style="width:70px;font-size:.78rem;">
            <?= $cnt ?> <span class="text-muted">(<?= $pct ?>%)</span>
          </div>
        </div>
        <?php endforeach; ?>
        <div class="mt-3 pt-2 border-top small text-muted">
          <?= $buckets['11+'] ?> E-Mails mit &gt;10 Versuchen —
          <?= $buckets['1x'] === $uniqueEmails ? 'keine Wiederholer' : ($total - $buckets['1x']) . ' Mehrfach-Versuche' ?>
        </div>
      </div>
    </div>

    <div class="col-md-7">
      <div class="stat-card h-100">
        <h6 class="fw-semibold mb-3"><i class="bi bi-trophy me-2 text-danger"></i>Top Wiederholer</h6>
        <?php $maxTop = $top5 ? reset($top5)['count'] : 1; ?>
        <?php foreach ($top5 as $em => $d): ?>
        <div class="mb-2">
          <div class="d-flex justify-content-between align-items-center mb-1">
            <span class="small text-truncate me-2" style="max-width:220px;" title="<?= e($em) ?>"><?= e($em) ?></span>
            <span class="badge <?= badgeClass($d['count']) ?>"><?= $d['count'] ?>×</span>
          </div>
          <div class="progress" style="height:8px;border-radius:3px;">
            <div class="progress-bar bg-danger" style="width:<?= round($d['count'] / $maxTop * 100) ?>%"></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <!-- ── Stunden-Heatmap ────────────────────────────────────────────────── -->
  <div class="stat-card mb-4">
    <h6 class="fw-semibold mb-3"><i class="bi bi-clock me-2"></i>Stunden-Verteilung</h6>
    <div class="heat-grid">
      <?php for ($h = 0; $h < 24; $h++): ?>
      <div class="heat-cell" style="background:<?= heatBg($byHour[$h], $maxHour) ?>;"
           title="<?= $h ?>:00 Uhr – <?= $byHour[$h] ?> Versuche">
        <div style="font-size:.6rem;color:#555"><?= $h ?>h</div>
        <div><?= $byHour[$h] ?: '' ?></div>
      </div>
      <?php endfor; ?>
    </div>
    <?php
    $peakHour = array_search(max($byHour), $byHour);
    $nightSum = array_sum(array_slice($byHour, 0, 6)) + array_sum(array_slice($byHour, 22, 2));
    ?>
    <div class="mt-2 small text-muted">
      Peak: <strong><?= $peakHour ?>:00 Uhr</strong> (<?= $byHour[$peakHour] ?> Versuche) &nbsp;·&nbsp;
      Nacht (22–06 Uhr): <strong><?= $nightSum ?></strong> Versuche
      (<?= $total > 0 ? round($nightSum / $total * 100) : 0 ?>%)
    </div>
  </div>

  <!-- ── Tages-Trend ────────────────────────────────────────────────────── -->
  <?php if ($recentDays): ?>
  <div class="stat-card mb-4">
    <h6 class="fw-semibold mb-3"><i class="bi bi-bar-chart me-2"></i>Tages-Trend (letzte 30 Tage)</h6>
    <div class="d-flex align-items-end gap-1" style="height:80px; overflow-x:auto;">
      <?php foreach ($recentDays as $day => $cnt): ?>
      <div class="d-flex flex-column align-items-center flex-shrink-0" style="min-width:20px;"
           title="<?= $day ?>: <?= $cnt ?> Versuche">
        <div class="day-bar" style="height:<?= max(4, round($cnt / $maxDay * 72)) ?>px;
             background:<?= $cnt >= 20 ? '#dc3545' : ($cnt >= 10 ? '#fd7e14' : '#0d6efd') ?>;"></div>
        <div style="font-size:.5rem;color:#999;transform:rotate(-60deg);transform-origin:top left;margin-top:4px;">
          <?= date('d.m', strtotime($day)) ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- ── Detailtabelle ──────────────────────────────────────────────────── -->
  <div class="stat-card">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h6 class="fw-semibold mb-0"><i class="bi bi-table me-2"></i>Alle E-Mails</h6>
      <input type="text" id="emailSearch" class="form-control form-control-sm"
             placeholder="Suchen…" style="width:200px;"
             oninput="filterTable(this.value)">
    </div>
    <div class="table-responsive">
      <table class="table table-sm table-hover sortable" id="loginTable">
        <thead class="table-light">
          <tr>
            <th data-sort="email">E-Mail</th>
            <th data-sort="count" class="text-end desc">Versuche</th>
            <th data-sort="first">Erster Versuch</th>
            <th data-sort="last">Letzter Versuch</th>
            <th data-sort="span" class="text-end">Zeitspanne</th>
            <th data-sort="interval" class="text-end">Ø Intervall</th>
            <th data-sort="minint" class="text-end">Min. Intervall</th>
            <th data-sort="pw" class="text-end">Unique PW</th>
            <th></th>
          </tr>
        </thead>
        <tbody id="loginBody">
          <?php foreach ($byEmail as $em => $d):
            $span = ($d['first'] !== null && $d['last'] !== null)
                  ? ($d['last'] - $d['first'])
                  : null;
            $spanStr = $span !== null ? fmtInterval((float)$span) : '–';
            $pwList  = implode(', ', array_keys($d['passwords']));
            $rowId   = 'pw-' . md5($em);
          ?>
          <tr class="<?= rowClass($d['count']) ?>"
              data-email="<?= e(strtolower($em)) ?>"
              data-count="<?= $d['count'] ?>"
              data-first="<?= $d['first'] ?? 0 ?>"
              data-last="<?= $d['last'] ?? 0 ?>"
              data-span="<?= $span ?? 0 ?>"
              data-interval="<?= $d['avg_interval'] ?? 999999 ?>"
              data-minint="<?= $d['min_interval'] ?? 999999 ?>"
              data-pw="<?= $d['unique_pw'] ?>">
            <td class="text-truncate" style="max-width:220px;" title="<?= e($em) ?>">
              <?= e($em) ?>
            </td>
            <td class="text-end">
              <span class="badge <?= badgeClass($d['count']) ?>"><?= $d['count'] ?></span>
            </td>
            <td class="text-nowrap small"><?= $d['first'] ? date('d.m.Y H:i', $d['first']) : '–' ?></td>
            <td class="text-nowrap small"><?= $d['last']  ? date('d.m.Y H:i', $d['last'])  : '–' ?></td>
            <td class="text-end small"><?= $spanStr ?></td>
            <td class="text-end small"><?= fmtInterval($d['avg_interval']) ?></td>
            <td class="text-end small"><?= fmtInterval($d['min_interval'] !== null ? (float)$d['min_interval'] : null) ?></td>
            <td class="text-end">
              <?php if ($d['unique_pw'] > 1): ?>
                <button class="btn btn-link btn-sm p-0 text-decoration-none"
                        onclick="togglePw('<?= $rowId ?>')">
                  <?= $d['unique_pw'] ?>
                </button>
                <span class="d-none d-print-inline"><?= $d['unique_pw'] ?></span>
              <?php else: ?>
                1
              <?php endif; ?>
            </td>
            <td>
              <?php if ($d['unique_pw'] > 1): ?>
              <div class="pw-list d-none" id="<?= $rowId ?>">
                <?= e($pwList) ?>
              </div>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="text-muted small mt-1">
      <?= $uniqueEmails ?> E-Mails &middot; <?= $total ?> Versuche gesamt
    </div>
  </div>

<?php endif; ?>
</div>

<?php layoutEnd(<<<'JS'
// Tabellen-Sortierung
document.querySelectorAll('.sortable th[data-sort]').forEach(th => {
  th.addEventListener('click', () => {
    const key   = th.dataset.sort;
    const asc   = !th.classList.contains('asc');
    document.querySelectorAll('.sortable th[data-sort]').forEach(h => h.classList.remove('asc','desc'));
    th.classList.add(asc ? 'asc' : 'desc');

    const tbody = document.getElementById('loginBody');
    const rows  = Array.from(tbody.querySelectorAll('tr'));
    rows.sort((a, b) => {
      let av = a.dataset[key] ?? '';
      let bv = b.dataset[key] ?? '';
      const an = parseFloat(av), bn = parseFloat(bv);
      if (!isNaN(an) && !isNaN(bn)) return asc ? an - bn : bn - an;
      return asc ? av.localeCompare(bv) : bv.localeCompare(av);
    });
    rows.forEach(r => tbody.appendChild(r));
  });
});

// Tabellen-Suche
function filterTable(q) {
  q = q.toLowerCase();
  document.querySelectorAll('#loginBody tr').forEach(r => {
    r.style.display = r.dataset.email.includes(q) ? '' : 'none';
  });
}

// Passwort-Liste ein-/ausblenden
function togglePw(id) {
  const el = document.getElementById(id);
  if (el) el.classList.toggle('d-none');
}
JS); ?>
