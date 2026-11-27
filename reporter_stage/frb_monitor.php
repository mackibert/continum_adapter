<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
requireModule('fundraisingbox');

// ── Event-Typ-Labels ──────────────────────────────────────────────────────────
function frmLabel(string $type): string {
    return match($type) {
        'request_received'      => 'Anfrage eingegangen',
        'frb_validation_ok'     => 'FRB-Validierung OK',
        'frb_validation_failed' => 'FRB-Validierung fehlgeschlagen',
        'user_created'          => 'Benutzer angelegt',
        'user_multi_email'      => 'Doppelte E-Mail erkannt',
        'db_write_failed'       => 'DB-Fehler',
        'transaction_processed' => 'Transaktion gespeichert',
        'jwt_generated'         => 'JWT ausgestellt',
        'gob_xml_built'         => 'GOB-XML erstellt',
        'mail_sent'             => 'E-Mail gesendet',
        'mail_skipped'          => 'E-Mail übersprungen',
        'mail_failed'           => 'E-Mail fehlgeschlagen',
        'redirect_sent'         => 'Erfolg-Weiterleitung',
        'redirect_fallback'     => 'Fehler-Weiterleitung',
        'request_completed'     => 'Anfrage abgeschlossen',
        'internal_error'        => 'Interner Fehler',
        default                 => $type,
    };
}

function frmContextSummary(string $json): string {
    $ctx = json_decode($json, true);
    if (!is_array($ctx) || empty($ctx)) return '—';
    // Wichtigste Felder zuerst anzeigen
    $prio = ['reason', 'error', 'where', 'op', 'source_name', 'transaction_id',
             'amount', 'count', 'http_code', 'duration', 'email_pii'];
    $out = [];
    foreach ($prio as $k) {
        if (isset($ctx[$k]) && $ctx[$k] !== '') {
            $v = is_string($ctx[$k]) ? $ctx[$k] : json_encode($ctx[$k]);
            $out[] = '<span class="text-muted small">' . htmlspecialchars($k) . ':</span> ' . htmlspecialchars((string)$v);
        }
    }
    if (empty($out)) {
        foreach (array_slice($ctx, 0, 3) as $k => $v) {
            $v = is_string($v) ? $v : json_encode($v);
            $out[] = '<span class="text-muted small">' . htmlspecialchars($k) . ':</span> ' . htmlspecialchars((string)$v);
        }
    }
    return implode(' &bull; ', array_slice($out, 0, 4));
}

// ── DB-Abfragen ───────────────────────────────────────────────────────────────
$db      = getDb();
$dbError = null;

// Tabelle anlegen falls noch nicht vorhanden
try {
    $db->exec("CREATE TABLE IF NOT EXISTS frb_monitor_events (
        id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        request_id  VARCHAR(64)                NOT NULL DEFAULT '',
        ts          DATETIME(3)                NULL,
        source      VARCHAR(50)                NOT NULL DEFAULT '',
        event_type  VARCHAR(50)                NOT NULL DEFAULT '',
        severity    ENUM('INFO','WARN','ERROR') NOT NULL DEFAULT 'INFO',
        context     JSON                       NULL,
        received_at TIMESTAMP                  NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_fme_ts   (ts),
        INDEX idx_fme_type (event_type),
        INDEX idx_fme_sev  (severity),
        INDEX idx_fme_req  (request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    $dbError = $e->getMessage();
}

$since24h = date('Y-m-d H:i:s', strtotime('-24 hours'));
$since15m = date('Y-m-d H:i:s', strtotime('-15 minutes'));

$kpi       = ['requests' => 0, 'transactions' => 0, 'warnings' => 0, 'errors' => 0];
$typeBreak = [];
$recent    = [];
$lastTs    = null;
$status    = 'unknown'; // green | yellow | red | unknown

if (!$dbError) {
    try {
        // KPIs
        $r = $db->prepare("SELECT
            SUM(event_type = 'request_completed')     AS requests,
            SUM(event_type = 'transaction_processed') AS transactions,
            SUM(severity = 'WARN')                    AS warnings,
            SUM(severity = 'ERROR')                   AS errors
          FROM frb_monitor_events WHERE ts >= ?");
        $r->execute([$since24h]);
        $row = $r->fetch();
        $kpi = [
            'requests'     => (int)($row['requests']     ?? 0),
            'transactions' => (int)($row['transactions'] ?? 0),
            'warnings'     => (int)($row['warnings']     ?? 0),
            'errors'       => (int)($row['errors']       ?? 0),
        ];

        // Letztes Event
        $lastTs = $db->query("SELECT ts FROM frb_monitor_events ORDER BY ts DESC LIMIT 1")->fetchColumn() ?: null;

        // Status: Ampel basierend auf Events der letzten 15 min
        $s = $db->prepare("SELECT
            SUM(severity = 'ERROR') AS e,
            SUM(severity = 'WARN')  AS w,
            COUNT(*)                AS total
          FROM frb_monitor_events WHERE ts >= ?");
        $s->execute([$since15m]);
        $sr = $s->fetch();
        if ((int)($sr['total'] ?? 0) === 0 && $lastTs === null) {
            $status = 'unknown';
        } elseif ((int)($sr['e'] ?? 0) > 0) {
            $status = 'red';
        } elseif ((int)($sr['w'] ?? 0) > 0) {
            $status = 'yellow';
        } else {
            $status = 'green';
        }

        // Event-Typ-Breakdown
        $t = $db->prepare(
            "SELECT event_type, severity, COUNT(*) AS cnt
             FROM frb_monitor_events WHERE ts >= ?
             GROUP BY event_type, severity
             ORDER BY cnt DESC, event_type"
        );
        $t->execute([$since24h]);
        foreach ($t->fetchAll() as $row) {
            $et = $row['event_type'];
            if (!isset($typeBreak[$et])) {
                $typeBreak[$et] = ['INFO' => 0, 'WARN' => 0, 'ERROR' => 0, 'total' => 0];
            }
            $typeBreak[$et][$row['severity']] += (int)$row['cnt'];
            $typeBreak[$et]['total']           += (int)$row['cnt'];
        }
        arsort($typeBreak);

        // Letzte WARN/ERROR-Ereignisse
        $q = $db->prepare(
            "SELECT ts, event_type, severity, context, request_id
             FROM frb_monitor_events
             WHERE severity IN ('WARN','ERROR')
             ORDER BY ts DESC LIMIT 30"
        );
        $q->execute();
        $recent = $q->fetchAll();

    } catch (PDOException $e) {
        $dbError = $e->getMessage();
    }
}

// ── Hilfsfunktionen für die View ─────────────────────────────────────────────
$statusConfig = match($status) {
    'green'   => ['color' => 'success', 'icon' => 'bi-check-circle-fill',      'label' => 'Alles OK'],
    'yellow'  => ['color' => 'warning', 'icon' => 'bi-exclamation-triangle-fill','label' => 'Warnungen'],
    'red'     => ['color' => 'danger',  'icon' => 'bi-x-circle-fill',           'label' => 'Fehler aktiv'],
    default   => ['color' => 'secondary','icon' => 'bi-dash-circle',            'label' => 'Keine Daten'],
};

function frmSevBadge(string $sev): string {
    return match($sev) {
        'ERROR' => '<span class="badge bg-danger">ERROR</span>',
        'WARN'  => '<span class="badge bg-warning text-dark">WARN</span>',
        default => '<span class="badge bg-secondary">INFO</span>',
    };
}

function frmRelTime(?string $ts): string {
    if (!$ts) return '—';
    $diff = time() - strtotime($ts);
    if ($diff < 60)   return 'gerade eben';
    if ($diff < 3600) return 'vor ' . floor($diff / 60) . ' Min.';
    if ($diff < 86400) return 'vor ' . floor($diff / 3600) . ' Std.';
    return date('d.m. H:i', strtotime($ts));
}

layoutStart('FRB-Monitoring', 'frb_monitor', 'fundraisingbox');
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0 fw-bold">
        <i class="bi bi-activity me-2 text-<?= $statusConfig['color'] ?>"></i>FRB-Proxy Monitoring
    </h5>
    <span class="text-muted small">
        <span id="refresh-countdown">30</span>s bis Aktualisierung &nbsp;
        <button class="btn btn-outline-secondary btn-sm py-0" onclick="location.reload()">
            <i class="bi bi-arrow-clockwise"></i>
        </button>
    </span>
</div>

<?php if ($dbError): ?>
<div class="alert alert-danger">
    <i class="bi bi-exclamation-triangle me-2"></i><?= e($dbError) ?>
</div>
<?php else: ?>

<!-- ── Ampel-Status ───────────────────────────────────────────────────────── -->
<div class="card mb-4 border-<?= $statusConfig['color'] ?>">
    <div class="card-body py-2 d-flex align-items-center justify-content-between">
        <div class="d-flex align-items-center gap-3">
            <i class="bi <?= $statusConfig['icon'] ?> text-<?= $statusConfig['color'] ?> fs-4"></i>
            <div>
                <div class="fw-semibold"><?= $statusConfig['label'] ?></div>
                <div class="text-muted small">Letzte 15 Minuten &bull;
                    <?php if ($lastTs): ?>
                        Letztes Event: <?= frmRelTime($lastTs) ?>
                        <span class="text-muted">(<?= e(substr($lastTs, 0, 16)) ?>)</span>
                    <?php else: ?>
                        Noch keine Events empfangen
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <span class="text-muted small">Quelle: frb-proxy &bull; letzten 24h</span>
    </div>
</div>

<!-- ── KPI-Kacheln ───────────────────────────────────────────────────────── -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-primary"><?= number_format($kpi['requests']) ?></div>
                <div class="text-muted small mt-1"><i class="bi bi-arrow-right-circle me-1"></i>Anfragen</div>
                <div class="text-muted" style="font-size:11px">request_completed</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-success"><?= number_format($kpi['transactions']) ?></div>
                <div class="text-muted small mt-1"><i class="bi bi-check2-circle me-1"></i>Transaktionen</div>
                <div class="text-muted" style="font-size:11px">transaction_processed</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold <?= $kpi['warnings'] > 0 ? 'text-warning' : 'text-muted' ?>">
                    <?= number_format($kpi['warnings']) ?>
                </div>
                <div class="text-muted small mt-1"><i class="bi bi-exclamation-triangle me-1"></i>Warnungen</div>
                <div class="text-muted" style="font-size:11px">severity WARN</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold <?= $kpi['errors'] > 0 ? 'text-danger' : 'text-muted' ?>">
                    <?= number_format($kpi['errors']) ?>
                </div>
                <div class="text-muted small mt-1"><i class="bi bi-x-circle me-1"></i>Fehler</div>
                <div class="text-muted" style="font-size:11px">severity ERROR</div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">

<!-- ── Event-Typ-Breakdown ───────────────────────────────────────────────── -->
<div class="col-lg-5">
    <div class="card h-100">
        <div class="card-header py-2">
            <span class="fw-semibold small">Event-Typen — letzte 24h</span>
        </div>
        <?php if (empty($typeBreak)): ?>
        <div class="card-body text-muted small">Noch keine Events.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0" style="font-size:13px">
                <thead class="table-light">
                    <tr>
                        <th>Event</th>
                        <th class="text-center text-success" title="INFO">OK</th>
                        <th class="text-center text-warning" title="WARN">W</th>
                        <th class="text-center text-danger" title="ERROR">E</th>
                        <th class="text-end">Σ</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($typeBreak as $type => $counts): ?>
                    <tr class="<?= $counts['ERROR'] > 0 ? 'table-danger' : ($counts['WARN'] > 0 ? 'table-warning' : '') ?>">
                        <td><?= e(frmLabel($type)) ?></td>
                        <td class="text-center text-muted"><?= $counts['INFO'] ?: '—' ?></td>
                        <td class="text-center <?= $counts['WARN'] > 0 ? 'fw-semibold text-warning' : 'text-muted' ?>">
                            <?= $counts['WARN'] ?: '—' ?>
                        </td>
                        <td class="text-center <?= $counts['ERROR'] > 0 ? 'fw-semibold text-danger' : 'text-muted' ?>">
                            <?= $counts['ERROR'] ?: '—' ?>
                        </td>
                        <td class="text-end fw-semibold"><?= $counts['total'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ── Letzte Warnungen / Fehler ─────────────────────────────────────────── -->
<div class="col-lg-7">
    <div class="card h-100">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small">Letzte Warnungen &amp; Fehler</span>
            <?php if (!empty($recent)): ?>
            <span class="badge bg-secondary"><?= count($recent) ?></span>
            <?php endif; ?>
        </div>
        <?php if (empty($recent)): ?>
        <div class="card-body text-muted small">
            <i class="bi bi-check-circle text-success me-1"></i>Keine Warnungen oder Fehler in der Datenbank.
        </div>
        <?php else: ?>
        <div class="table-responsive" style="max-height:460px;overflow-y:auto;">
            <table class="table table-sm table-hover mb-0" style="font-size:12px">
                <thead class="table-light sticky-top">
                    <tr>
                        <th style="width:115px">Zeit</th>
                        <th>Event</th>
                        <th></th>
                        <th>Kontext</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($recent as $ev): ?>
                    <tr>
                        <td class="text-muted text-nowrap" title="<?= e($ev['ts'] ?? '') ?>">
                            <?= frmRelTime($ev['ts'] ?? null) ?>
                        </td>
                        <td class="text-nowrap"><?= e(frmLabel($ev['event_type'])) ?></td>
                        <td><?= frmSevBadge($ev['severity']) ?></td>
                        <td style="max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                            <?= frmContextSummary($ev['context'] ?? '{}') ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

</div><!-- row -->

<?php endif; ?>

<script>
// Auto-Refresh-Countdown
let secs = 30;
const cd = document.getElementById('refresh-countdown');
setInterval(() => {
    secs--;
    if (cd) cd.textContent = secs;
    if (secs <= 0) location.reload();
}, 1000);
</script>

<?php layoutEnd(); ?>
