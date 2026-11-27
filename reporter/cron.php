<?php
/**
 * CRON-Status — Jobs-Übersicht und aggregiertes Log-Viewer
 * Nur für Administratoren zugänglich.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';

requireLogin();
if (!isAdmin()) {
    setFlash('danger', 'Zugang verweigert.');
    header('Location: index.php?action=home');
    exit;
}

$cronLogDir = rtrim(env('CRON_LOG_DIR', ''), '/\\') . DIRECTORY_SEPARATOR;
$sub        = $_GET['sub'] ?? 'jobs';

switch ($sub) {
    case 'aggregated': handleCronAggregated($cronLogDir); break;
    default:           handleCronJobs($cronLogDir);       break;
}

// ============================================================
// HANDLERS
// ============================================================

function handleCronJobs(string $dir): void {
    $jobsFile   = $dir . 'jobs.log';
    $runlogFile = $dir . 'cron_report.runlog';
    $aggFile    = $dir . 'aggregated.log';

    $data      = parseCronJobsLog($jobsFile);
    $mtime     = is_readable($jobsFile) ? filemtime($jobsFile) : null;
    $runlogMsg = '';
    if (is_readable($runlogFile)) {
        $content = trim(file_get_contents($runlogFile));
        if ($content !== '') $runlogMsg = $content;
    }

    // Pre-load colorized log snippets for every non-OK job (grep ist auch auf 15 MB < 100 ms)
    $jobDetails = [];
    if ($data && is_readable($aggFile)) {
        foreach ($data['jobs'] as $job) {
            if ($job['status'] === 'OK') continue;
            $raw   = (string)shell_exec(
                'grep -F ' . escapeshellarg('[' . $job['name']) . ' '
                . escapeshellarg($aggFile) . ' 2>/dev/null | tail -n 100'
            );
            $lines = array_values(array_filter(explode("\n", $raw), fn($l) => trim($l) !== ''));
            $html  = '';
            foreach ($lines as $l) {
                $html .= colorizeLogLine($l) . "\n";
            }
            $jobDetails[$job['name']] = ['html' => $html, 'status' => $job['status']];
        }
    }

    renderCronJobs($data, $mtime, $runlogMsg, $jobDetails);
}

function handleCronAggregated(string $dir): void {
    $file  = $dir . 'aggregated.log';
    $q     = trim($_GET['q']   ?? '');
    $job   = trim($_GET['job'] ?? '');
    $page  = max(1, (int)($_GET['page'] ?? 1));

    if (!is_readable($file)) {
        renderCronAggregated([], $q, $job, $page, 0, false, 0, $dir);
        return;
    }

    $fileSize    = filesize($file);
    $perPage     = 500;
    $lines       = [];
    $hasMore     = false;
    $matchCount  = 0;
    $isSearch    = ($q !== '' || $job !== '');

    if ($isSearch) {
        // grep-basierte Suche (sehr schnell auf 15 MB)
        if ($job !== '') {
            $cmd = 'grep -F ' . escapeshellarg('[' . $job) . ' ' . escapeshellarg($file);
            if ($q !== '') {
                $cmd .= ' | grep -iF ' . escapeshellarg($q);
            }
        } else {
            $cmd = 'grep -iF ' . escapeshellarg($q) . ' ' . escapeshellarg($file);
        }
        $raw  = (string)shell_exec($cmd . ' 2>/dev/null | head -n ' . ($perPage + 1));
        $all  = array_values(array_filter(explode("\n", $raw), fn($l) => trim($l) !== ''));
        $hasMore    = count($all) > $perPage;
        $lines      = array_slice($all, 0, $perPage);
        $matchCount = count($lines);
    } else {
        // Seitenweise tail (chronologisch, neueste Seite = 1)
        $totalLines = (int)trim((string)shell_exec('wc -l < ' . escapeshellarg($file)));
        $tailN      = $page * $perPage;
        $raw        = (string)shell_exec('tail -n ' . $tailN . ' ' . escapeshellarg($file) . ' | head -n ' . $perPage);
        $all        = array_values(array_filter(explode("\n", $raw), fn($l) => trim($l) !== ''));
        $lines      = $all;
        $matchCount = count($lines);
        $hasMore    = $totalLines > $page * $perPage;
    }

    renderCronAggregated($lines, $q, $job, $page, $fileSize, $hasMore, $matchCount, $dir);
}

// ============================================================
// PARSING & HELPERS
// ============================================================

function parseCronJobsLog(string $file): ?array {
    if (!is_readable($file)) return null;

    $result = [
        'generated_at' => null,
        'job_count'    => 0,
        'jobs'         => [],
        'silent'       => [],
    ];

    $section = 'header';
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^=== Cron Job Report.*?(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $line, $m)) {
            $result['generated_at'] = $m[1];
            continue;
        }
        if (preg_match('/(\d+) Jobs aus crontab/', $line, $m)) {
            $result['job_count'] = (int)$m[1];
            continue;
        }
        if (preg_match('/^-{10,}$/', $line)) { $section = 'jobs'; continue; }
        if (preg_match('/^Job\s+Schedule\s+Last Run/', $line)) continue;
        if (str_starts_with($line, 'Silent jobs')) { $section = 'silent'; continue; }
        if (str_starts_with($line, 'Stale jobs'))  { $section = 'none';   continue; }

        if ($section === 'jobs' && trim($line) !== '') {
            if (preg_match(
                '/^(\S+)\s{2,}([\S ]+?)\s{2,}(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}|—)\s{2,}(OK|WARN|ERROR|STALE|MISSING)\s*(.*?)$/u',
                $line, $m
            )) {
                $result['jobs'][] = [
                    'name'     => $m[1],
                    'schedule' => trim($m[2]),
                    'last_run' => $m[3],
                    'status'   => $m[4],
                    'note'     => trim($m[5]),
                ];
            }
        }
        if ($section === 'silent' && preg_match('/^\s+- (\S+)\s+\(([^)]+)\)/', $line, $m)) {
            $result['silent'][] = ['name' => $m[1], 'schedule' => $m[2]];
        }
    }
    return $result;
}

function cronTimeAgo(string $ts): string {
    if ($ts === '—') return '—';
    $diff = time() - strtotime($ts);
    if ($diff < 60)    return 'vor ' . $diff . 's';
    if ($diff < 3600)  return 'vor ' . floor($diff / 60) . ' min';
    if ($diff < 86400) return 'vor ' . floor($diff / 3600) . 'h';
    return 'vor ' . floor($diff / 86400) . 'd';
}

function cronStatusBadge(string $status): string {
    $map = [
        'OK'      => ['success',             'bi-check-circle-fill',         'OK'],
        'WARN'    => ['warning text-dark',   'bi-exclamation-triangle-fill', 'WARN'],
        'ERROR'   => ['danger',              'bi-x-circle-fill',             'ERROR'],
        'STALE'   => ['secondary',           'bi-clock',                     'STALE'],
        'MISSING' => ['dark',                'bi-question-circle-fill',      'MISSING'],
    ];
    [$cls, $icon, $label] = $map[$status] ?? ['secondary', 'bi-dash', $status];
    return "<span class=\"badge bg-{$cls}\"><i class=\"bi {$icon} me-1\"></i>{$label}</span>";
}

function cronJobColor(string $name): string {
    $palette = ['#79c0ff','#a5d6ff','#ffa657','#ff7b72','#7ee787','#d2a8ff','#e3b341','#56d364','#58a6ff','#f0883e'];
    return $palette[abs(crc32($name)) % count($palette)];
}

function colorizeLogLine(string $raw): string {
    $line = rtrim($raw);
    if ($line === '') return '';

    // Header line
    if (str_starts_with($line, '===')) {
        return '<span style="color:#8b949e;">' . e($line) . '</span>';
    }

    // Standard format: ~[ts] [job] message
    if (preg_match('/^(~?)\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \[([^\]]+)\] (.*)$/u', $line, $m)) {
        $approx = $m[1] ? '<span style="color:#484f58;">~</span>' : ' ';
        $ts     = '<span style="color:#8b949e;">' . e($m[2]) . '</span>';
        $job    = trim($m[3]);
        $color  = cronJobColor($job);
        $jobHtml = '<span style="color:' . $color . ';font-weight:500;">[' . e($job) . ']</span>';
        $msg    = colorizeLogMsg($m[4]);
        return $approx . $ts . ' ' . $jobHtml . ' ' . $msg;
    }

    return '<span style="color:#8b949e;">' . e($line) . '</span>';
}

function colorizeLogMsg(string $msg): string {
    $e = e($msg);
    // ERROR / Fehler
    $e = preg_replace('/\b(error|ERROR|Error|fehler|Fehler|FEHLER|exception|Exception)\b/', '<span style="color:#ff7b72;font-weight:600;">$1</span>', $e);
    // WARN
    $e = preg_replace('/\b(warn|WARN|warning|WARNING|Warning)\b/i', '<span style="color:#e3b341;font-weight:600;">$1</span>', $e);
    // OK / success
    $e = preg_replace('/\b(OK|success|SUCCESS|Success|erfolgreich|Erfolgreich)\b/', '<span style="color:#56d364;">$1</span>', $e);
    // Numbers / counts
    $e = preg_replace('/\b(\d+)\b/', '<span style="color:#79c0ff;">$1</span>', $e);
    return $e;
}

// ============================================================
// VIEWS
// ============================================================

function renderCronJobs(?array $data, ?int $mtime, string $runlogMsg, array $jobDetails = []): void {
    layoutStart('CRON-Status', 'cron', 'cron');

    $okCount      = 0; $warnCount = 0; $errorCount = 0;
    $staleCount   = 0; $missingCount = 0;
    if ($data) {
        foreach ($data['jobs'] as $j) {
            match($j['status']) {
                'OK'      => $okCount++,
                'WARN'    => $warnCount++,
                'ERROR'   => $errorCount++,
                'STALE'   => $staleCount++,
                'MISSING' => $missingCount++,
                default   => null,
            };
        }
    }
    ?>
    <!-- Sub-Navigation -->
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <ul class="nav nav-pills">
            <li class="nav-item">
                <a class="nav-link active" href="cron.php?sub=jobs">
                    <i class="bi bi-list-check me-1"></i>Job-Übersicht
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="cron.php?sub=aggregated">
                    <i class="bi bi-file-text me-1"></i>Aggregiertes Log
                    <span class="badge bg-secondary ms-1">15 MB+</span>
                </a>
            </li>
        </ul>
        <?php if ($mtime): ?>
        <small class="text-muted">
            <i class="bi bi-arrow-clockwise me-1"></i>Aktualisiert:
            <strong><?= date('d.m.Y H:i:s', $mtime) ?></strong>
            <span class="ms-1 text-secondary">(<?= cronTimeAgo(date('Y-m-d H:i:s', $mtime)) ?>)</span>
        </small>
        <?php endif; ?>
    </div>

    <?php if ($runlogMsg): ?>
    <div class="alert alert-warning d-flex gap-2 py-2 mb-3" role="alert">
        <i class="bi bi-exclamation-triangle-fill flex-shrink-0 mt-1"></i>
        <div><strong>cron_report.runlog:</strong><br><code style="font-size:12px;"><?= e($runlogMsg) ?></code></div>
    </div>
    <?php endif; ?>

    <?php if (!$data): ?>
    <div class="alert alert-secondary">
        <i class="bi bi-folder-x me-2"></i>
        jobs.log nicht gefunden in <code><?= e(env('CRON_LOG_DIR', '(nicht gesetzt)')) ?></code>
    </div>
    <?php layoutEnd(); return; endif; ?>

    <!-- Summary Cards -->
    <div class="row g-3 mb-4">
        <?php
        $tiles = [
            ['OK',      $okCount,      'success',   'bi-check-circle-fill'],
            ['WARN',    $warnCount,    'warning',   'bi-exclamation-triangle-fill'],
            ['ERROR',   $errorCount,   'danger',    'bi-x-circle-fill'],
            ['STALE',   $staleCount,   'secondary', 'bi-clock'],
            ['MISSING', $missingCount, 'dark',      'bi-question-circle-fill'],
        ];
        foreach ($tiles as [$label, $count, $color, $icon]):
            $opacity = $count === 0 ? ' opacity-40' : '';
        ?>
        <div class="col">
            <div class="card border-0 shadow-sm h-100<?= $opacity ?>">
                <div class="card-body d-flex align-items-center gap-3 py-3">
                    <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0"
                         style="width:42px;height:42px;background:var(--bs-<?= $color ?>-bg-subtle,rgba(0,0,0,.05));">
                        <i class="bi <?= $icon ?> fs-5 text-<?= $color ?>"></i>
                    </div>
                    <div>
                        <div class="fw-bold fs-4 lh-1"><?= $count ?></div>
                        <div class="text-muted small"><?= $label ?></div>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Report Timestamp -->
    <?php if ($data['generated_at']): ?>
    <p class="text-muted small mb-3">
        <i class="bi bi-terminal me-1"></i>
        Report generiert: <strong><?= e($data['generated_at']) ?></strong>
        &mdash; <?= (int)$data['job_count'] ?> Jobs aus crontab
    </p>
    <?php endif; ?>

    <!-- Jobs Table -->
    <div class="card shadow-sm">
        <div class="card-body p-0">
            <table class="table table-hover table-sm mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3" style="width:25%;">Job</th>
                        <th style="width:19%;">Schedule</th>
                        <th style="width:20%;">Letzter Lauf</th>
                        <th style="width:11%;">Status</th>
                        <th class="pe-3">Hinweis</th>
                        <th style="width:32px;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($data['jobs'] as $job):
                    $isOk      = $job['status'] === 'OK';
                    $hasDetail = isset($jobDetails[$job['name']]);
                    $rowCls    = match($job['status']) {
                        'ERROR', 'MISSING' => 'table-danger',
                        'WARN'             => 'table-warning',
                        'STALE'            => 'table-secondary',
                        default            => '',
                    };
                ?>
                <tr class="<?= $rowCls ?>"
                    <?php if (!$isOk): ?>
                    data-job="<?= e($job['name']) ?>"
                    data-status="<?= e($job['status']) ?>"
                    role="button"
                    title="Log-Details anzeigen"
                    style="cursor:pointer;"
                    <?php endif; ?>>
                    <td class="ps-3 fw-semibold" style="font-family:monospace;font-size:13px;">
                        <?= e($job['name']) ?>
                    </td>
                    <td>
                        <code class="text-muted" style="font-size:12px;"><?= e($job['schedule']) ?></code>
                    </td>
                    <td>
                        <?php if ($job['last_run'] !== '—'): ?>
                        <span class="d-block" style="font-size:13px;"><?= e($job['last_run']) ?></span>
                        <small class="text-muted"><?= cronTimeAgo($job['last_run']) ?></small>
                        <?php else: ?>
                        <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td><?= cronStatusBadge($job['status']) ?></td>
                    <td class="pe-3">
                        <?php if ($job['note'] !== ''): ?>
                        <small class="text-muted"><?= e($job['note']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td class="text-center pe-2">
                        <?php if (!$isOk): ?>
                        <i class="bi bi-terminal text-muted" style="font-size:13px;opacity:.6;"
                           title="Log-Details anzeigen"></i>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Silent Jobs -->
    <?php if (!empty($data['silent'])): ?>
    <div class="mt-4">
        <h6 class="text-muted fw-semibold mb-2">
            <i class="bi bi-volume-mute me-1"></i>Silent Jobs (kein Log)
        </h6>
        <div class="d-flex flex-wrap gap-2">
        <?php foreach ($data['silent'] as $sj): ?>
            <span class="badge bg-light text-secondary border" style="font-weight:400;">
                <code style="font-size:11px;"><?= e($sj['name']) ?></code>
                <span class="text-muted ms-1"><?= e($sj['schedule']) ?></span>
            </span>
        <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Log-Detail Modal -->
    <div class="modal fade" id="cronDetailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0" style="background:#161b22;">
                <div class="modal-header border-0 py-2 px-3" style="background:#1c2128;">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-terminal" style="color:#8b949e;"></i>
                        <span id="cronDetailTitle"
                              style="color:#c9d1d9;font-family:'SF Mono','Fira Code',monospace;font-size:14px;"></span>
                        <span id="cronDetailBadge" class="badge ms-1"></span>
                    </div>
                    <div class="d-flex align-items-center gap-2 ms-auto">
                        <a id="cronDetailLink" href="#" class="btn btn-sm btn-outline-secondary"
                           style="font-size:12px;border-color:#30363d;color:#8b949e;">
                            <i class="bi bi-box-arrow-up-right me-1"></i>Im Log öffnen
                        </a>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                </div>
                <div class="modal-body p-0" style="background:#0d1117;">
                    <div id="cronDetailEmpty" class="p-4 text-center d-none">
                        <i class="bi bi-inbox text-muted fs-2 d-block mb-2"></i>
                        <span class="text-muted" id="cronDetailEmptyMsg"></span>
                    </div>
                    <pre id="cronDetailPre"
                         style="color:#c9d1d9;font-family:'SF Mono','Fira Code',monospace;font-size:12px;
                                line-height:1.6;margin:0;padding:1rem;overflow-x:auto;"></pre>
                </div>
                <div class="modal-footer border-0 py-2 px-3" style="background:#1c2128;">
                    <small id="cronDetailCount" style="color:#484f58;font-size:11px;"></small>
                    <button type="button" class="btn btn-sm btn-outline-secondary ms-auto"
                            style="border-color:#30363d;color:#8b949e;" data-bs-dismiss="modal">Schließen</button>
                </div>
            </div>
        </div>
    </div>

    <script>
    (function () {
        const details = <?= json_encode($jobDetails, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;

        const statusLabels = {
            WARN:    { cls: 'bg-warning text-dark', text: 'WARN'    },
            ERROR:   { cls: 'bg-danger',             text: 'ERROR'   },
            STALE:   { cls: 'bg-secondary',          text: 'STALE'  },
            MISSING: { cls: 'bg-dark',               text: 'MISSING' },
        };
        const emptyMsgs = {
            MISSING: 'Kein Logfile vorhanden — keine Einträge in aggregated.log.',
            STALE:   'Job ist STALE (kein Lauf in den letzten 24h) — keine aktuellen Einträge.',
            default: 'Keine passenden Einträge in aggregated.log gefunden.',
        };

        document.querySelectorAll('tr[data-job]').forEach(function (row) {
            row.addEventListener('click', function () {
                const job    = this.dataset.job;
                const status = this.dataset.status;
                const d      = details[job] || {};

                // Titel & Badge
                document.getElementById('cronDetailTitle').textContent = job;
                const badge = document.getElementById('cronDetailBadge');
                const sl    = statusLabels[status] || { cls: 'bg-secondary', text: status };
                badge.className = 'badge ms-1 ' + sl.cls;
                badge.textContent = sl.text;

                // "Im Log öffnen"-Link
                document.getElementById('cronDetailLink').href =
                    'cron.php?sub=aggregated&job=' + encodeURIComponent(job);

                const pre    = document.getElementById('cronDetailPre');
                const empty  = document.getElementById('cronDetailEmpty');
                const count  = document.getElementById('cronDetailCount');
                const emptyM = document.getElementById('cronDetailEmptyMsg');

                if (d.html && d.html.trim() !== '') {
                    pre.innerHTML = d.html;
                    pre.classList.remove('d-none');
                    empty.classList.add('d-none');
                    // Zeilen zählen
                    const n = (d.html.match(/\n/g) || []).length;
                    count.textContent = n + ' Einträge (letzte 100)';
                } else {
                    pre.innerHTML = '';
                    pre.classList.add('d-none');
                    empty.classList.remove('d-none');
                    emptyM.textContent = emptyMsgs[status] || emptyMsgs.default;
                    count.textContent = '';
                }

                new bootstrap.Modal(document.getElementById('cronDetailModal')).show();
            });
        });
    })();
    </script>

    <?php
    layoutEnd();
}

function renderCronAggregated(
    array  $lines,
    string $q,
    string $job,
    int    $page,
    int    $fileSize,
    bool   $hasMore,
    int    $matchCount,
    string $dir
): void {
    layoutStart('CRON-Status — Aggregiertes Log', 'cron', 'cron');

    // Collect job names from jobs.log for filter dropdown
    $jobNames = [];
    $jobsFile = $dir . 'jobs.log';
    if (is_readable($jobsFile)) {
        $parsed = parseCronJobsLog($jobsFile);
        $jobNames = array_column($parsed['jobs'] ?? [], 'name');
        sort($jobNames);
    }

    $isSearch = ($q !== '' || $job !== '');
    $fileSizeMb = $fileSize > 0 ? round($fileSize / 1048576, 1) : '?';
    ?>
    <!-- Sub-Navigation -->
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <ul class="nav nav-pills">
            <li class="nav-item">
                <a class="nav-link" href="cron.php?sub=jobs">
                    <i class="bi bi-list-check me-1"></i>Job-Übersicht
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link active" href="cron.php?sub=aggregated">
                    <i class="bi bi-file-text me-1"></i>Aggregiertes Log
                    <span class="badge bg-secondary ms-1"><?= $fileSizeMb ?> MB</span>
                </a>
            </li>
        </ul>
    </div>

    <!-- Search / Filter Form -->
    <form method="GET" action="cron.php" class="card shadow-sm mb-3">
        <input type="hidden" name="sub" value="aggregated">
        <div class="card-body py-2 px-3">
            <div class="row g-2 align-items-center">
                <div class="col-sm-5">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-transparent border-end-0">
                            <i class="bi bi-search text-muted"></i>
                        </span>
                        <input type="text" name="q" class="form-control border-start-0 ps-0"
                               placeholder="Suchbegriff…" value="<?= e($q) ?>" id="logSearch" autocomplete="off">
                        <?php if ($q !== ''): ?>
                        <a href="cron.php?sub=aggregated<?= $job ? '&job=' . urlencode($job) : '' ?>"
                           class="btn btn-outline-secondary" title="Suche leeren">
                            <i class="bi bi-x"></i>
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-sm-3">
                    <select name="job" class="form-select form-select-sm">
                        <option value="">Alle Jobs</option>
                        <?php foreach ($jobNames as $jn): ?>
                        <option value="<?= e($jn) ?>" <?= $job === $jn ? 'selected' : '' ?>><?= e($jn) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-auto">
                    <button type="submit" class="btn btn-primary btn-sm px-3">
                        <i class="bi bi-funnel me-1"></i>Filtern
                    </button>
                    <?php if ($isSearch): ?>
                    <a href="cron.php?sub=aggregated" class="btn btn-outline-secondary btn-sm ms-1">
                        <i class="bi bi-x-circle me-1"></i>Zurücksetzen
                    </a>
                    <?php endif; ?>
                </div>
                <div class="col-sm ms-auto text-end">
                    <small class="text-muted">
                        <?php if ($isSearch): ?>
                        <i class="bi bi-funnel-fill me-1"></i><?= $matchCount ?> Treffer
                        <?php elseif ($matchCount > 0): ?>
                        <i class="bi bi-eye me-1"></i><?= $matchCount ?> Zeilen
                        <?php endif; ?>
                    </small>
                </div>
            </div>
        </div>
    </form>

    <?php if (empty($lines)): ?>
    <div class="alert alert-secondary">
        <?php if ($fileSize === 0): ?>
        <i class="bi bi-folder-x me-2"></i>aggregated.log nicht gefunden.
        <?php else: ?>
        <i class="bi bi-search me-2"></i>Keine Treffer für diese Suche.
        <?php endif; ?>
    </div>
    <?php layoutEnd(); return; endif; ?>

    <!-- Pagination: älter (höhere Page) -->
    <?php if (!$isSearch): ?>
    <div class="d-flex justify-content-between align-items-center mb-2">
        <div class="d-flex gap-2">
            <?php if ($hasMore): ?>
            <a href="cron.php?sub=aggregated&page=<?= $page + 1 ?>" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>Ältere Einträge
            </a>
            <?php endif; ?>
            <?php if ($page > 1): ?>
            <a href="cron.php?sub=aggregated&page=<?= $page - 1 ?>" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-right me-1"></i>Neuere Einträge
            </a>
            <?php endif; ?>
        </div>
        <small class="text-muted">
            Seite <?= $page ?> — <?= $matchCount ?> Zeilen
            <?= $page > 1 ? '(älter)' : '(neueste)' ?>
        </small>
    </div>
    <?php endif; ?>

    <!-- Log Viewer -->
    <div class="card shadow-sm" style="background:#0d1117;border:1px solid #30363d;">
        <div class="card-header d-flex justify-content-between align-items-center py-2"
             style="background:#161b22;border-bottom:1px solid #30363d;">
            <span style="color:#8b949e;font-size:13px;">
                <i class="bi bi-terminal me-2"></i>aggregated.log
                <?php if ($isSearch && ($q !== '' || $job !== '')): ?>
                — Filter:
                <?php if ($job !== ''): ?>
                <span style="color:<?= cronJobColor($job) ?>;">[<?= e($job) ?>]</span>
                <?php endif; ?>
                <?php if ($q !== ''): ?>
                <span style="color:#e3b341;">"<?= e($q) ?>"</span>
                <?php endif; ?>
                <?php endif; ?>
            </span>
            <span style="color:#484f58;font-size:12px;"><?= $fileSizeMb ?> MB</span>
        </div>
        <div style="overflow:auto;max-height:72vh;">
            <pre id="logOutput" class="m-0 p-3"
                 style="color:#c9d1d9;font-family:'SF Mono','Fira Code','Cascadia Code',monospace;font-size:12px;line-height:1.6;white-space:pre;"><?php
            foreach ($lines as $raw) {
                echo colorizeLogLine($raw) . "\n";
            }
            ?></pre>
        </div>
    </div>

    <!-- Pagination unten -->
    <?php if (!$isSearch && ($hasMore || $page > 1)): ?>
    <div class="d-flex gap-2 mt-2">
        <?php if ($hasMore): ?>
        <a href="cron.php?sub=aggregated&page=<?= $page + 1 ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Ältere Einträge
        </a>
        <?php endif; ?>
        <?php if ($page > 1): ?>
        <a href="cron.php?sub=aggregated&page=<?= $page - 1 ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-right me-1"></i>Neuere Einträge
        </a>
        <a href="cron.php?sub=aggregated" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-skip-end me-1"></i>Neueste
        </a>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($hasMore && $isSearch): ?>
    <p class="text-muted small mt-2">
        <i class="bi bi-info-circle me-1"></i>
        Mehr als 500 Treffer — Suche verfeinern um alle Ergebnisse zu sehen.
    </p>
    <?php endif; ?>

    <script>
    // Client-seitige Highlight-Suche im bereits gerenderten Log
    (function () {
        const q = <?= json_encode($q) ?>;
        if (!q) return;
        const pre = document.getElementById('logOutput');
        if (!pre) return;
        const re = new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi');
        pre.innerHTML = pre.innerHTML.replace(re, '<mark style="background:#e3b341;color:#0d1117;border-radius:2px;padding:0 2px;">$1</mark>');
    })();
    </script>

    <?php
    layoutEnd();
}
