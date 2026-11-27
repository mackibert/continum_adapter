<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';
requireModule('mailer');

if (($_GET['action'] ?? '') === 'resend' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungueltiges CSRF-Token.');
        header('Location: mailer_monitor.php');
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        setFlash('danger', 'Keine gueltige Mail-ID uebergeben.');
        header('Location: mailer_monitor.php');
        exit;
    }

    try {
        $db = getDb();
        $st = $db->prepare("SELECT id, address, subject, content FROM mailer WHERE id = :id LIMIT 1");
        $st->execute([':id' => $id]);
        $mail = $st->fetch(PDO::FETCH_ASSOC);

        if (!$mail) {
            setFlash('danger', 'Die ausgewaehlte Mail wurde nicht gefunden.');
            header('Location: mailer_monitor.php');
            exit;
        }

        $to      = trim((string)($mail['address'] ?? ''));
        $subject = (string)($mail['subject'] ?? '');
        $content = (string)($mail['content'] ?? '');

        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            setFlash('danger', 'Empfaengeradresse ist ungueltig.');
            header('Location: mailer_monitor.php');
            exit;
        }

        if ($subject === '' || $content === '') {
            setFlash('danger', 'Die Mail kann nicht erneut versendet werden (Betreff oder Inhalt fehlt).');
            header('Location: mailer_monitor.php');
            exit;
        }

        $mailer = new SmtpMailer();
        $source = 'mailer_monitor/resend | ' . ($_SESSION['admin_user'] ?? 'admin') . ' | origin:' . (int)$mail['id'];
        $ok     = $mailer->sendAndLog($db, $to, $subject, $content, $source);

        if ($ok) {
            setFlash('success', 'Mail wurde erneut an ' . $to . ' gesendet.');
        } else {
            $errs = $mailer->getErrors();
            $msg  = !empty($errs) ? implode('; ', $errs) : 'SMTP-Versand fehlgeschlagen.';
            setFlash('danger', 'Mail konnte nicht erneut gesendet werden: ' . $msg);
        }
    } catch (Throwable $e) {
        setFlash('danger', 'Erneuter Versand fehlgeschlagen: ' . $e->getMessage());
    }

    header('Location: mailer_monitor.php');
    exit;
}

// ── Hilfsfunktionen ───────────────────────────────────────────────────────────

function mailerCategory(string $subject): string {
    if (str_contains($subject, 'Spende'))           return 'spende';
    if (str_contains($subject, 'Mitgliedschaft'))   return 'mitglied';
    if (str_contains($subject, 'Admin-Backend'))    return 'admin';
    if (str_contains($subject, 'SMTP-Test'))        return 'test';
    return 'sonstige';
}

function mailerCategoryLabel(string $cat): string {
    return match($cat) {
        'spende'   => 'Spende',
        'mitglied' => 'Mitglied',
        'admin'    => 'Admin-Notif.',
        'test'     => 'Test',
        default    => 'Sonstige',
    };
}

function mailerCategoryBadge(string $subject): string {
    $cat = mailerCategory($subject);
    $label = mailerCategoryLabel($cat);
    $cls   = match($cat) {
        'spende'   => 'bg-success bg-opacity-10 text-success',
        'mitglied' => 'bg-primary bg-opacity-10 text-primary',
        'admin'    => 'bg-secondary bg-opacity-10 text-secondary',
        'test'     => 'bg-warning bg-opacity-10 text-warning',
        default    => 'bg-light text-muted',
    };
    return "<span class=\"badge $cls\" style=\"font-size:.72rem;\">$label</span>";
}

function mailerRelTime(string $ts): string {
    $diff = time() - strtotime($ts);
    if ($diff < 60)    return 'gerade eben';
    if ($diff < 3600)  return 'vor ' . floor($diff / 60) . ' Min.';
    if ($diff < 86400) return 'vor ' . floor($diff / 3600) . ' Std.';
    return date('d.m. H:i', strtotime($ts));
}

function maskEmail(string $email): string {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) return $email;
    $local  = $parts[0];
    $domain = $parts[1];
    $len    = mb_strlen($local);
    if ($len <= 2) return $local . '@' . $domain;
    return mb_substr($local, 0, 2) . str_repeat('•', max(1, $len - 3)) . mb_substr($local, -1) . '@' . $domain;
}

function smtpStatusBadge(?string $resp): string {
    if (!$resp) return '<span class="text-muted small">–</span>';
    // Format: "email@addr: 250 ..." or error "email@addr: FEHLER: ... erhalten: 550 ..."
    // Error case: code after "erhalten:" takes priority
    if (preg_match('/erhalten[:\s]+(\d{3})/i', $resp, $m)) {
        $code = (int)$m[1];
    } elseif (preg_match('/\b([2-5]\d{2})\b/', $resp, $m)) {
        $code = (int)$m[1];
    } else {
        return '<span class="text-muted small">–</span>';
    }
    [$cls, $title] = match(true) {
        $code >= 200 && $code < 300 => ['bg-success bg-opacity-10 text-success', 'Zugestellt'],
        $code >= 400 && $code < 500 => ['bg-warning bg-opacity-10 text-warning', 'Temp. Fehler'],
        $code >= 500                => ['bg-danger  bg-opacity-10 text-danger',  'Fehler'],
        default                     => ['bg-secondary bg-opacity-10 text-secondary', ''],
    };
    return "<span class=\"badge {$cls}\" style=\"font-size:.72rem;\" title=\"{$title}\">{$code}</span>";
}

// ── AJAX: Live-Feed (neue Einträge seit letzter ID) ───────────────────────────

if (($_GET['action'] ?? '') === 'feed') {
    header('Content-Type: application/json');
    $sinceId  = (int)($_GET['since_id'] ?? 0);
    $beforeId = (int)($_GET['before_id'] ?? 0);
    $limit    = min(100, max(1, (int)($_GET['limit'] ?? 20)));
    try {
        $db = getDb();

        if ($beforeId > 0) {
            $stmt = $db->prepare(
                "SELECT id, timestamp, address, subject, smtp_response
                 FROM mailer WHERE id < :before
                 ORDER BY timestamp DESC, id DESC LIMIT :lim"
            );
            $stmt->bindValue(':before', $beforeId, PDO::PARAM_INT);
            $stmt->bindValue(':lim',    $limit + 1, PDO::PARAM_INT);
        } else {
            $stmt = $db->prepare(
                "SELECT id, timestamp, address, subject, smtp_response
                 FROM mailer WHERE id > :since
                 ORDER BY timestamp DESC, id DESC LIMIT :lim"
            );
            $stmt->bindValue(':since', $sinceId, PDO::PARAM_INT);
            $stmt->bindValue(':lim',   $limit, PDO::PARAM_INT);
        }

        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $hasMore = false;
        if ($beforeId > 0 && count($rows) > $limit) {
            $hasMore = true;
            $rows = array_slice($rows, 0, $limit);
        }

        $maxId = $sinceId;
        $minId = 0;
        foreach ($rows as &$r) {
            $maxId        = max($maxId, (int)$r['id']);
            $minId        = $minId ? min($minId, (int)$r['id']) : (int)$r['id'];
            $r['subject'] = fixMojibake($r['subject'] ?? '');
        }
        unset($r);
        echo json_encode([
            'ok' => true,
            'rows' => $rows,
            'max_id' => $maxId,
            'min_id' => $minId,
            'has_more' => $hasMore,
        ]);
    } catch (PDOException $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Mail-Vorschau ───────────────────────────────────────────────────────

if (($_GET['action'] ?? '') === 'preview') {
    header('Content-Type: application/json');
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) { echo json_encode(['ok' => false]); exit; }
    try {
        $stmt = getDb()->prepare(
            "SELECT id, timestamp, address, subject, content, smtp_response FROM mailer WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $row['subject'] = fixMojibake($row['subject'] ?? '');
            $row['content'] = fixMojibake($row['content'] ?? '');
        }
        echo json_encode(['ok' => (bool)$row, 'mail' => $row ?: null]);
    } catch (PDOException $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── Seiten-Daten laden ────────────────────────────────────────────────────────

$db      = getDb();
$dbError = null;

$kpi       = ['today' => 0, 'week' => 0, 'month' => 0, 'total' => 0];
$catBreak  = [];
$feed      = [];
$maxId     = 0;
$lastTs    = null;

try {
    // KPIs
    $row = $db->query("
        SELECT
          SUM(DATE(timestamp) = CURDATE())                        AS today,
          SUM(timestamp >= DATE_SUB(NOW(), INTERVAL 7  DAY))     AS week,
          SUM(timestamp >= DATE_SUB(NOW(), INTERVAL 30 DAY))     AS month,
          COUNT(*)                                                AS total
        FROM mailer
    ")->fetch(PDO::FETCH_ASSOC);
    $kpi = [
        'today' => (int)($row['today'] ?? 0),
        'week'  => (int)($row['week']  ?? 0),
        'month' => (int)($row['month'] ?? 0),
        'total' => (int)($row['total'] ?? 0),
    ];

    // Kategorie-Aufschlüsselung (letzte 30 Tage)
    $cats = $db->query("
        SELECT subject, COUNT(*) AS cnt
        FROM mailer
        WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY subject
        ORDER BY cnt DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($cats as $c) {
        $cat = mailerCategory($c['subject']);
        $catBreak[$cat] = ($catBreak[$cat] ?? 0) + (int)$c['cnt'];
    }
    arsort($catBreak);

    // Letztes Timestamp
    $lastTs = $db->query("SELECT MAX(timestamp) FROM mailer")->fetchColumn() ?: null;

    // Initialer Feed (letzte 60 Einträge)
    $feedStmt = $db->query(
        "SELECT id, timestamp, address, subject, smtp_response FROM mailer ORDER BY timestamp DESC, id DESC LIMIT 60"
    );
    $feed  = $feedStmt->fetchAll(PDO::FETCH_ASSOC);
    // Sanitize für json_encode (smtp_response kann binary/non-UTF8 enthalten)
    // fixMojibake korrigiert doppelt kodierte Umlaute aus alten Adapter-Einträgen
    foreach ($feed as &$row) {
        $row['subject'] = fixMojibake($row['subject'] ?? '');
        foreach ($row as $k => $v) {
            if ($v !== null && !mb_check_encoding($v, 'UTF-8')) {
                $row[$k] = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
            }
        }
    }
    unset($row);
    $maxId = !empty($feed) ? max(array_column($feed, 'id')) : 0;

} catch (PDOException $e) {
    $dbError = $e->getMessage();
}

// ── Tages-Verlauf (letzte 14 Tage, für Sparkline) ────────────────────────────
$dailyTrend = [];
try {
    $trend = $db->query("
        SELECT DATE(timestamp) AS day, COUNT(*) AS cnt
        FROM mailer
        WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 14 DAY)
        GROUP BY DATE(timestamp)
        ORDER BY day ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($trend as $t) {
        $dailyTrend[$t['day']] = (int)$t['cnt'];
    }
} catch (PDOException $e) {}

// Sparkline-Daten: 14 Tage lückenlos
$sparkData = [];
for ($i = 13; $i >= 0; $i--) {
    $day          = date('Y-m-d', strtotime("-$i days"));
    $sparkData[]  = $dailyTrend[$day] ?? 0;
}

$csrf = csrfToken();

// ── View ──────────────────────────────────────────────────────────────────────

layoutStart('Mailer', 'mailer_monitor', 'mitglieder');
?>

<!-- ── Header-Zeile ──────────────────────────────────────────────────────────── -->
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0 fw-bold">
        <i class="bi bi-envelope-fill me-2 text-primary"></i>Mailer — Live-Monitor
        <span id="live-dot" class="ms-2" title="Live-Polling aktiv"
              style="display:inline-block;width:8px;height:8px;border-radius:50%;
                     background:#22c55e;vertical-align:middle;
                     animation:pulse 1.4s ease-in-out infinite;"></span>
    </h5>
    <div class="d-flex align-items-center gap-2">
        <span class="text-muted small" id="poll-status">
            <i class="bi bi-arrow-repeat me-1"></i>Pollt alle 5s
        </span>
        <button class="btn btn-outline-secondary btn-sm py-0" onclick="location.reload()">
            <i class="bi bi-arrow-clockwise"></i>
        </button>
    </div>
</div>

<style>
@keyframes pulse {
    0%,100% { opacity:1; transform:scale(1); }
    50%      { opacity:.4; transform:scale(1.5); }
}
@keyframes slide-in {
    from { opacity:0; background:#e0f2fe; }
    to   { opacity:1; background:transparent; }
}
.mail-row-new { animation: slide-in .8s ease-out forwards; }
</style>

<?php if ($dbError): ?>
<div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i><?= e($dbError) ?></div>
<?php else: ?>

<!-- ── KPI-Tiles ─────────────────────────────────────────────────────────────── -->
<div class="row g-3 mb-4">

    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-primary" id="kpi-today"><?= $kpi['today'] ?></div>
                <div class="text-muted small mt-1">
                    <i class="bi bi-calendar-day me-1"></i>Heute
                </div>
                <?php
                // Sparkline letzte 5 Tage als Mini-Balken
                $last5 = array_slice($sparkData, -5);
                $max5  = max(1, max($last5));
                echo '<div class="d-flex align-items-end justify-content-center gap-1 mt-2" style="height:20px;">';
                foreach ($last5 as $i => $v) {
                    $h = max(2, (int)round(($v / $max5) * 18));
                    $op = 0.3 + ($i / 5) * 0.7;
                    echo "<div style=\"width:8px;height:{$h}px;background:rgba(37,99,235,{$op});border-radius:2px;\" title=\"$v Mails\"></div>";
                }
                echo '</div>';
                ?>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-info"><?= number_format($kpi['week'], 0, ',', '.') ?></div>
                <div class="text-muted small mt-1">
                    <i class="bi bi-calendar-week me-1"></i>7 Tage
                </div>
                <div class="text-muted" style="font-size:11px;margin-top:4px;">
                    Ø <?= $kpi['week'] > 0 ? number_format($kpi['week'] / 7, 1, ',', '.') : '0' ?>/Tag
                </div>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-success"><?= number_format($kpi['month'], 0, ',', '.') ?></div>
                <div class="text-muted small mt-1">
                    <i class="bi bi-calendar-month me-1"></i>30 Tage
                </div>
                <div class="text-muted" style="font-size:11px;margin-top:4px;">
                    Ø <?= $kpi['month'] > 0 ? number_format($kpi['month'] / 30, 1, ',', '.') : '0' ?>/Tag
                </div>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-secondary"><?= number_format($kpi['total'], 0, ',', '.') ?></div>
                <div class="text-muted small mt-1">
                    <i class="bi bi-envelope-fill me-1"></i>Gesamt
                </div>
                <?php if ($lastTs): ?>
                <div class="text-muted" style="font-size:11px;margin-top:4px;">
                    Letzte: <?= mailerRelTime($lastTs) ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ── Hauptbereich ───────────────────────────────────────────────────────────── -->
<div class="row g-4">

<!-- ── Kategorie-Breakdown ───────────────────────────────────────────────────── -->
<div class="col-lg-4">
    <div class="card h-100">
        <div class="card-header py-2">
            <span class="fw-semibold small">
                <i class="bi bi-pie-chart me-1"></i>Kategorien — 30 Tage
            </span>
        </div>
        <?php
        $catTotal30 = array_sum($catBreak);
        $catColors  = [
            'spende'   => ['bg' => '#22c55e', 'cls' => 'text-success',   'icon' => 'bi-heart-fill'],
            'mitglied' => ['bg' => '#3b82f6', 'cls' => 'text-primary',   'icon' => 'bi-patch-check-fill'],
            'admin'    => ['bg' => '#6b7280', 'cls' => 'text-secondary', 'icon' => 'bi-bell-fill'],
            'test'     => ['bg' => '#f59e0b', 'cls' => 'text-warning',   'icon' => 'bi-wrench-adjustable'],
            'sonstige' => ['bg' => '#e5e7eb', 'cls' => 'text-muted',     'icon' => 'bi-three-dots'],
        ];
        ?>
        <div class="card-body p-0">
            <?php if (empty($catBreak)): ?>
            <div class="p-3 text-muted small">Noch keine Daten.</div>
            <?php else: ?>

            <!-- Balken-Visualisierung -->
            <div class="px-3 pt-3 pb-2">
                <div class="d-flex w-100 rounded overflow-hidden" style="height:10px;">
                <?php foreach ($catBreak as $cat => $cnt):
                    $pct = $catTotal30 > 0 ? round($cnt / $catTotal30 * 100) : 0;
                    $col = $catColors[$cat] ?? $catColors['sonstige'];
                ?>
                    <div style="width:<?= $pct ?>%;background:<?= $col['bg'] ?>;"
                         title="<?= mailerCategoryLabel($cat) ?>: <?= $cnt ?>"></div>
                <?php endforeach; ?>
                </div>
            </div>

            <table class="table table-sm table-hover mb-0" style="font-size:13px;">
                <tbody>
                <?php foreach ($catBreak as $cat => $cnt):
                    $col = $catColors[$cat] ?? $catColors['sonstige'];
                    $pct = $catTotal30 > 0 ? round($cnt / $catTotal30 * 100) : 0;
                ?>
                <tr>
                    <td class="ps-3" style="width:26px;">
                        <i class="bi <?= $col['icon'] ?> <?= $col['cls'] ?>" style="font-size:.85rem;"></i>
                    </td>
                    <td><?= mailerCategoryLabel($cat) ?></td>
                    <td class="text-end fw-semibold"><?= number_format($cnt, 0, ',', '.') ?></td>
                    <td class="text-end pe-3 text-muted" style="width:44px;"><?= $pct ?>%</td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot class="table-light">
                    <tr>
                        <td colspan="2" class="ps-3 fw-semibold small">Gesamt</td>
                        <td class="text-end fw-bold"><?= number_format($catTotal30, 0, ',', '.') ?></td>
                        <td class="pe-3 text-end text-muted small">100%</td>
                    </tr>
                </tfoot>
            </table>

            <?php endif; ?>
        </div>

        <!-- Tages-Verlauf (14-Tage-Sparkline) -->
        <div class="card-footer py-2 px-3">
            <div class="text-muted small mb-1">Verlauf (14 Tage)</div>
            <div class="d-flex align-items-end gap-1" style="height:32px;">
            <?php
            $sparkMax = max(1, max($sparkData));
            foreach ($sparkData as $i => $v):
                $h   = max(2, (int)round(($v / $sparkMax) * 30));
                $age = 13 - $i;
                $op  = 0.25 + ($i / 13) * 0.75;
                $lbl = date('d.m.', strtotime("-{$age} days")) . ": $v";
            ?>
            <div style="flex:1;height:<?= $h ?>px;background:rgba(37,99,235,<?= $op ?>);
                        border-radius:2px 2px 0 0;" title="<?= $lbl ?>"></div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<!-- ── Live-Feed ─────────────────────────────────────────────────────────────── -->
<div class="col-lg-8">
    <div class="card">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small">
                <i class="bi bi-rss me-1"></i>Live-Feed
            </span>
            <div class="d-flex align-items-center gap-2">
                <!-- Filter -->
                <select id="cat-filter" class="form-select form-select-sm py-0"
                        style="width:auto;font-size:12px;" onchange="applyFilter()">
                    <option value="">Alle Kategorien</option>
                    <option value="spende">Spende</option>
                    <option value="mitglied">Mitglied</option>
                    <option value="admin">Admin-Notif.</option>
                    <option value="test">Test</option>
                    <option value="sonstige">Sonstige</option>
                </select>
                <span id="feed-count" class="badge bg-secondary" style="font-size:11px;">
                    <?= count($feed) ?>
                </span>
            </div>
        </div>

        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
            <thead class="table-light">
                <tr>
                    <th style="width:110px;">Zeit</th>
                    <th style="width:80px;">Typ</th>
                    <th>Empfänger</th>
                    <th>Betreff</th>
                    <th style="width:54px;">SMTP</th>
                    <th style="width:36px;"></th>
                </tr>
            </thead>
            <tbody id="feed-body"></tbody>
        </table>

        <div class="card-footer py-2 px-3 d-flex justify-content-between align-items-center"
             style="font-size:11px;">
            <div class="d-flex align-items-center gap-1">
                <button class="btn btn-outline-secondary btn-sm py-0 px-2" id="btn-feed-newer"
                        style="font-size:11px;" onclick="feedNav(-1)" disabled>
                    <i class="bi bi-chevron-up"></i> Neuer
                </button>
                <span id="feed-page-info" class="text-muted px-1">–</span>
                <button class="btn btn-outline-secondary btn-sm py-0 px-2" id="btn-feed-older"
                        style="font-size:11px;" onclick="feedNav(1)" disabled>
                    Älter <i class="bi bi-chevron-down"></i>
                </button>
            </div>
            <span class="text-muted" id="last-poll">Gestartet <?= date('H:i:s') ?></span>
            <span id="new-count" class="badge bg-primary" style="display:none;"></span>
        </div>
    </div>
</div>

</div><!-- /row -->

<!-- ── Mail-Vorschau Modal ────────────────────────────────────────────────────── -->
<div class="modal fade" id="mailModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <div>
                    <div class="fw-semibold" id="modal-subject" style="font-size:.95rem;"></div>
                    <div class="text-muted small">
                        <span id="modal-address"></span>
                        &bull;
                        <span id="modal-timestamp"></span>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="px-3 pt-2 pb-1 border-bottom bg-light">
                <form method="POST" action="mailer_monitor.php?action=resend" class="d-flex align-items-center gap-2" onsubmit="return confirm('Diese Mail erneut versenden?');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="id" id="resend-mail-id" value="">
                    <button type="submit" class="btn btn-sm btn-primary" id="btn-resend-mail" disabled>
                        <i class="bi bi-send-check me-1"></i>Erneut senden
                    </button>
                    <span class="text-muted small">Versendet den aktuell angezeigten Mail-Inhalt erneut an denselben Empfaenger.</span>
                </form>
            </div>
            <div class="modal-body p-0 d-flex flex-column" style="height:70vh;">
                <div style="flex:1;position:relative;overflow:hidden;">
                    <div id="modal-loading"
                         style="position:absolute;inset:0;display:flex;align-items:center;
                                justify-content:center;background:#fff;z-index:2;">
                        <span class="spinner-border spinner-border-sm me-2 text-muted"></span>
                        <span class="text-muted">Lade Inhalt…</span>
                    </div>
                    <iframe id="mail-iframe"
                            sandbox="allow-same-origin"
                            style="width:100%;height:100%;border:none;"
                            srcdoc=""></iframe>
                </div>
                <div id="smtp-detail-bar" style="display:none;flex:0 0 auto;
                     border-top:1px solid #e5e7eb;background:#f8f9fa;padding:.55rem .75rem;">
                    <div id="smtp-detail-inner" style="font-size:12px;"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>

<script>
// ── Feed-State ────────────────────────────────────────────────────────────────
const FEED_PAGE  = 20;
let feedEntries  = <?= json_encode(array_values($feed), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?: '[]' ?>;
let feedPage     = 0;
let maxId        = feedEntries.length ? Math.max(...feedEntries.map(f => +f.id)) : 0;
let hasMoreOlder = feedEntries.length >= 60;
let newSinceLoad = 0;
let pollTimer;

// ── Kategorie-Label + Badge (JS-Spiegel der PHP-Funktionen) ──────────────────
function catOf(subject) {
    const s = subject ?? '';
    if (s.includes('Spende'))          return 'spende';
    if (s.includes('Mitgliedschaft'))  return 'mitglied';
    if (s.includes('Admin-Backend'))   return 'admin';
    if (s.includes('SMTP-Test'))       return 'test';
    return 'sonstige';
}
function catLabel(cat) {
    return {spende:'Spende', mitglied:'Mitglied', admin:'Admin-Notif.', test:'Test'}[cat] ?? 'Sonstige';
}
function catBadge(subject) {
    const cat = catOf(subject);
    const cls = {
        spende:   'bg-success bg-opacity-10 text-success',
        mitglied: 'bg-primary bg-opacity-10 text-primary',
        admin:    'bg-secondary bg-opacity-10 text-secondary',
        test:     'bg-warning bg-opacity-10 text-warning',
    }[cat] ?? 'bg-light text-muted';
    return `<span class="badge ${cls}" style="font-size:.72rem;">${catLabel(cat)}</span>`;
}
function maskEmail(email) {
    if (!email) return '–';
    const [local, domain] = email.split('@');
    if (!domain) return email;
    if (local.length <= 2) return email;
    return local.slice(0,2) + '•'.repeat(Math.max(1, local.length-3)) + local.slice(-1) + '@' + domain;
}
function relTime(ts) {
    const diff = (Date.now() - new Date(ts).getTime()) / 1000;
    if (diff < 60)    return 'gerade eben';
    if (diff < 3600)  return `vor ${Math.floor(diff/60)} Min.`;
    if (diff < 86400) return `vor ${Math.floor(diff/3600)} Std.`;
    const d = new Date(ts);
    return d.toLocaleString('de-DE', {day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'});
}

// ── Feed-Rendering ────────────────────────────────────────────────────────────
function buildFeedRow(m) {
    return `<td class="text-muted text-nowrap" title="${e(m.timestamp)}">${relTime(m.timestamp)}</td>
            <td>${catBadge(m.subject)}</td>
            <td class="text-truncate" style="max-width:180px;" title="${e(m.address)}">${maskEmail(m.address)}</td>
            <td class="text-truncate" style="max-width:260px;" title="${e(m.subject)}">${e(m.subject)}</td>
            <td>${smtpBadge(m.smtp_response)}</td>
            <td><button class="btn btn-outline-secondary btn-sm py-0 px-1" style="font-size:11px;"
                        title="Mail-Inhalt anzeigen" onclick="showPreview(${+m.id})">
                    <i class="bi bi-eye"></i></button></td>`;
}

function renderFeedPage(page) {
    feedPage       = page;
    const filter   = document.getElementById('cat-filter').value;
    const body     = document.getElementById('feed-body');
    const start    = page * FEED_PAGE;
    const slice    = feedEntries.slice(start, start + FEED_PAGE);
    const total    = feedEntries.length;

    body.innerHTML = '';
    if (slice.length === 0) {
        body.innerHTML = `<tr><td colspan="6" class="text-center text-muted py-4">
            <i class="bi bi-inbox me-2"></i>Noch keine Mails vorhanden.</td></tr>`;
    } else {
        slice.forEach(m => {
            const cat = catOf(m.subject);
            const tr  = document.createElement('tr');
            tr.dataset.id      = m.id;
            tr.dataset.cat     = cat;
            tr.dataset.address = m.address;
            tr.dataset.subject = m.subject;
            if (filter && cat !== filter) tr.style.display = 'none';
            tr.innerHTML = buildFeedRow(m);
            body.appendChild(tr);
        });
    }

    const from = total ? start + 1 : 0;
    const to   = Math.min(start + FEED_PAGE, total);
    document.getElementById('feed-page-info').textContent = total ? `${from}–${to} / ${total}` : '–';
    document.getElementById('btn-feed-newer').disabled = page === 0;
    document.getElementById('btn-feed-older').disabled = (to >= total && !hasMoreOlder);
    applyFilter();
}

async function loadOlderFeed(limit = 60) {
    if (!feedEntries.length || !hasMoreOlder) return false;

    const oldestId = Math.min(...feedEntries.map(f => +f.id));
    const btnOlder = document.getElementById('btn-feed-older');
    const oldHtml  = btnOlder ? btnOlder.innerHTML : '';
    if (btnOlder) {
        btnOlder.disabled = true;
        btnOlder.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
    }

    try {
        const res = await fetch(`mailer_monitor.php?action=feed&before_id=${oldestId}&limit=${limit}`);
        const data = await res.json();
        if (!data?.ok) return false;

        const existingIds = new Set(feedEntries.map(f => String(f.id)));
        const older = (data.rows || []).filter(r => !existingIds.has(String(r.id)));
        if (older.length) {
            feedEntries = [...feedEntries, ...older];
        }

        hasMoreOlder = !!data.has_more;
        return older.length > 0;
    } catch (err) {
        return false;
    } finally {
        if (btnOlder) {
            btnOlder.innerHTML = oldHtml;
        }
    }
}

async function feedNav(dir) {
    const next = feedPage + dir;
    if (next < 0) return;

    if (next * FEED_PAGE >= feedEntries.length) {
        const loaded = await loadOlderFeed();
        if (!loaded && next * FEED_PAGE >= feedEntries.length) {
            renderFeedPage(feedPage);
            return;
        }
    }

    renderFeedPage(next);
}

// ── Aktiver Filter ────────────────────────────────────────────────────────────
function applyFilter() {
    const filter = document.getElementById('cat-filter').value;
    const rows   = document.querySelectorAll('#feed-body tr[data-cat]');
    let visible  = 0;
    rows.forEach(r => {
        const show = !filter || r.dataset.cat === filter;
        r.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    document.getElementById('feed-count').textContent = visible;
}

// ── Polling ───────────────────────────────────────────────────────────────────
async function poll() {
    const dot = document.getElementById('live-dot');
    try {
        const res  = await fetch(`mailer_monitor.php?action=feed&since_id=${maxId}&limit=20`);
        const data = await res.json();
        if (!data.ok) return;

        if (data.rows.length > 0) {
            // Neueste zuerst, dann vor bestehende feedEntries stellen
            const sorted = [...data.rows].sort((a, b) => +b.id - +a.id);
            feedEntries  = [...sorted, ...feedEntries];
            maxId        = data.max_id;
            newSinceLoad += data.rows.length;

            // KPI today hochzählen
            const kpiEl = document.getElementById('kpi-today');
            if (kpiEl) kpiEl.textContent = +kpiEl.textContent + data.rows.length;

            if (feedPage === 0) {
                // Benutzer sieht erste Seite → sofort aktualisieren
                renderFeedPage(0);
            } else {
                // Benutzer blättert → nur Zähler + Button aktualisieren
                const total = feedEntries.length;
                const start = feedPage * FEED_PAGE;
                document.getElementById('feed-page-info').textContent =
                    `${start + 1}–${Math.min(start + FEED_PAGE, total)} / ${total}`;
                document.getElementById('btn-feed-newer').disabled = false;
            }

            const nb = document.getElementById('new-count');
            nb.textContent   = `+${newSinceLoad} neu`;
            nb.style.display = '';

            dot.style.background = '#22c55e';
        }

        document.getElementById('last-poll').textContent =
            'Letzter Poll: ' + new Date().toLocaleTimeString('de-DE');

    } catch (err) {
        dot.style.background = '#ef4444';
        document.getElementById('poll-status').innerHTML =
            '<i class="bi bi-exclamation-triangle me-1 text-danger"></i>Poll-Fehler';
    }
}

function e(str) {
    return String(str ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

// ── SMTP-Response: Code aus "email@addr: NNN ..." extrahieren ─────────────────
// Gespeichertes Format (getSmtpLogText): "user@example.com: 250 2.0.0 OK ..."
// Fehlerformat:                          "user@example.com: FEHLER: ... erhalten: 550 ..."
function extractSmtpCode(resp) {
    if (!resp) return null;
    // Bei Fehler: tatsächlich erhaltener Code nach "erhalten:"
    const errM = resp.match(/erhalten[:\s]+(\d{3})/i);
    if (errM) return parseInt(errM[1]);
    // Normaler Fall: erste 3-stellige Zahl im 2xx–5xx-Bereich
    const m = resp.match(/\b([2-5]\d{2})\b/);
    return m ? parseInt(m[1]) : null;
}

function smtpBadge(resp) {
    const code = extractSmtpCode(resp);
    if (!code) return '<span class="text-muted small">–</span>';
    const [cls, title] = code >= 500 ? ['bg-danger bg-opacity-10 text-danger', 'Fehler']
                       : code >= 400 ? ['bg-warning bg-opacity-10 text-warning', 'Temp. Fehler']
                       : code >= 200 ? ['bg-success bg-opacity-10 text-success', 'Zugestellt']
                       :               ['bg-secondary bg-opacity-10 text-secondary', ''];
    return `<span class="badge ${cls}" style="font-size:.72rem;" title="${title}">${code}</span>`;
}

// ── SMTP-Response parsen ──────────────────────────────────────────────────────
const ENHANCED_LABELS = {
    '2.0.0':'Zugestellt', '2.1.5':'Empfänger-Adresse gültig',
    '2.6.0':'Nachricht zur Zustellung akzeptiert',
    '4.2.1':'Postfach voll (temporär)', '4.2.2':'Speicherlimit überschritten',
    '4.4.1':'Verbindungsproblem', '4.4.2':'Verbindung unterbrochen',
    '4.7.0':'Sicherheitsfehler (temporär)', '4.7.28':'SPF/DMARC-Fehler',
    '5.1.1':'Ungültige Empfänger-Adresse', '5.1.2':'Unbekannte Mailbox',
    '5.2.1':'Postfach nicht aktiv', '5.2.2':'Speicherlimit überschritten',
    '5.4.0':'Routing-Fehler', '5.5.2':'Syntaxfehler (HELO/EHLO)',
    '5.7.1':'Nachricht zurückgewiesen', '5.7.26':'DMARC-Richtlinie verletzt',
};

// Parst eine einzelne SMTP-Antwortzeile (ohne "email: "-Präfix)
function parseSmtpPart(smtpPart) {
    const r = { raw: smtpPart, code: null, codeClass: 'unknown', isError: false,
                enhanced: null, enhancedLabel: null, message: '',
                queueId: null, msgId: null, server: null };

    // Fehlerformat: "FEHLER: SMTP-Fehler: Erwartet 250, erhalten: 550 5.1.1 ..."
    if (/^FEHLER:/i.test(smtpPart) || /erhalten:/i.test(smtpPart)) {
        r.isError = true;
        const errM = smtpPart.match(/erhalten[:\s]+(\d{3})(.*)/i);
        if (errM) {
            r.code  = parseInt(errM[1]);
            let rest = errM[2].trim();
            const em = rest.match(/^([245]\.\d+\.\d+)\s*/);
            if (em) { r.enhanced = em[1]; r.enhancedLabel = ENHANCED_LABELS[em[1]] ?? null; rest = rest.slice(em[0].length).trim(); }
            r.message = rest;
        } else {
            r.message = smtpPart.replace(/^FEHLER:\s*/i, '');
        }
    } else {
        // Normales Format: "250 2.0.0 OK ..."
        const cm = smtpPart.match(/^(\d{3})/);
        if (cm) {
            r.code    = parseInt(cm[1]);
            let rest  = smtpPart.slice(3).replace(/^[-\s]+/, '').trim();
            const em  = rest.match(/^([245]\.\d+\.\d+)\s*/);
            if (em) { r.enhanced = em[1]; r.enhancedLabel = ENHANCED_LABELS[em[1]] ?? null; rest = rest.slice(em[0].length).trim(); }
            const midM = rest.match(/<([^>\s]+@[^>\s]+)>/);
            if (midM) r.msgId = midM[1];
            const qm  = rest.match(/\bOK\s+([A-Za-z0-9_\-.]{8,})\b/i);
            if (qm && !/[<>@]/.test(qm[1])) r.queueId = qm[1];
            const sm  = rest.match(/\s-\s+(\S+)\s*$/);
            if (sm) r.server = sm[1];
            r.message = rest.replace(/<[^>]+>/g, '').replace(/\s-\s+\S+\s*$/, '').trim();
        } else {
            r.message = smtpPart;
        }
    }

    r.codeClass = !r.code ? 'unknown'
                : r.code >= 500 ? 'permfail'
                : r.code >= 400 ? 'tempfail'
                : r.code >= 200 ? 'ok'
                : 'unknown';
    return r;
}

// Zerlegt den gespeicherten smtp_response-String in Empfänger-Einträge
function parseSmtpResponse(resp) {
    if (!resp || !resp.trim()) return null;
    const fullRaw = resp.trim();
    const recipients = fullRaw.split('\n').map(line => {
        line = line.trim();
        if (!line) return null;
        // Format "email@addr: SMTP-Teil" erkennen
        let email = null, smtpPart = line;
        const colonIdx = line.indexOf(': ');
        if (colonIdx > 0 && line.slice(0, colonIdx).includes('@')) {
            email    = line.slice(0, colonIdx);
            smtpPart = line.slice(colonIdx + 2).trim();
        }
        return { email, ...parseSmtpPart(smtpPart) };
    }).filter(Boolean);

    return recipients.length ? { recipients, raw: fullRaw } : null;
}

function renderSmtpDetail(resp) {
    const bar   = document.getElementById('smtp-detail-bar');
    const inner = document.getElementById('smtp-detail-inner');
    if (!resp) { bar.style.display = 'none'; return; }
    const parsed = parseSmtpResponse(resp);
    if (!parsed) { bar.style.display = 'none'; return; }

    const cfgFor = cc => ({
        ok:       { icon: 'bi-check-circle-fill text-success',        label: 'Zugestellt',         codeCls: 'bg-success' },
        tempfail: { icon: 'bi-exclamation-triangle-fill text-warning', label: 'Temp. Fehler',       codeCls: 'bg-warning text-dark' },
        permfail: { icon: 'bi-x-circle-fill text-danger',             label: 'Dauerhafter Fehler', codeCls: 'bg-danger' },
        unknown:  { icon: 'bi-question-circle text-muted',            label: 'Unbekannt',          codeCls: 'bg-secondary' },
    }[cc] ?? { icon: 'bi-question-circle text-muted', label: '—', codeCls: 'bg-secondary' });

    const row = (lbl, val) =>
        `<div class="d-flex gap-2 align-items-baseline">
           <span class="text-muted" style="min-width:110px;font-size:11px;flex-shrink:0;">${lbl}</span>
           <span class="font-monospace" style="font-size:11.5px;word-break:break-all;">${val}</span>
         </div>`;

    let html = '';
    parsed.recipients.forEach((r, i) => {
        const cfg = cfgFor(r.codeClass);
        if (i > 0) html += '<hr class="my-2">';
        html += `<div class="d-flex align-items-center gap-2 mb-1 flex-wrap">`;
        if (r.email) html += `<span class="text-muted" style="font-size:11px;">${e(r.email)}</span><span class="text-muted mx-1">·</span>`;
        html += `<i class="bi ${cfg.icon}"></i><strong>${cfg.label}</strong>`;
        if (r.code) html += ` <span class="badge ${cfg.codeCls}">${r.code}</span>`;
        if (r.enhanced) html += ` <span class="badge bg-light text-secondary border" title="${e(r.enhancedLabel ?? '')}">${e(r.enhanced)}</span>`;
        if (r.enhancedLabel) html += ` <span class="text-muted" style="font-size:11px;">${e(r.enhancedLabel)}</span>`;
        html += `</div><div class="d-flex flex-column gap-1">`;
        if (r.isError && r.message) html += row('Fehler',     e(r.message));
        else if (r.message)         html += row('Meldung',    e(r.message));
        if (r.queueId)              html += row('Queue-ID',   e(r.queueId));
        if (r.msgId)                html += row('Message-ID', `&lt;${e(r.msgId)}&gt;`);
        if (r.server)               html += row('Server',     e(r.server));
        html += row('Raw', e(r.raw));
        html += `</div>`;
    });

    inner.innerHTML   = html;
    bar.style.display = '';
}

// Initiales Rendering + Polling starten
try { renderFeedPage(0); } catch(err) {
    document.getElementById('feed-body').innerHTML =
        `<tr><td colspan="6" class="text-center text-danger py-4"><i class="bi bi-exclamation-triangle me-2"></i>Fehler beim Laden: ${err.message}</td></tr>`;
}
pollTimer = setInterval(poll, 5000);

// Beim Seitenverlassen stoppen
document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
        clearInterval(pollTimer);
        document.getElementById('live-dot').style.animation = 'none';
        document.getElementById('live-dot').style.background = '#9ca3af';
    } else {
        document.getElementById('live-dot').style.animation = 'pulse 1.4s ease-in-out infinite';
        document.getElementById('live-dot').style.background = '#22c55e';
        pollTimer = setInterval(poll, 5000);
    }
});

// ── Mail-Vorschau ─────────────────────────────────────────────────────────────
let _previewToken = 0;

function showPreview(id) {
    const token   = ++_previewToken;           // jeder Aufruf bekommt ein eigenes Token
    const modal   = bootstrap.Modal.getOrCreateInstance(document.getElementById('mailModal'));
    const iframe  = document.getElementById('mail-iframe');
    const loading = document.getElementById('modal-loading');

    // Overlay einblenden, alten onload-Handler sicher entfernen
    iframe.onload         = null;
    iframe.srcdoc         = '';
    loading.style.display = 'flex';
    loading.innerHTML     = '<span class="spinner-border spinner-border-sm me-2 text-muted"></span><span class="text-muted">Lade Inhalt…</span>';
    document.getElementById('smtp-detail-bar').style.display = 'none';
    document.getElementById('modal-subject').textContent   = '…';
    document.getElementById('modal-address').textContent   = '…';
    document.getElementById('modal-timestamp').textContent = '…';
    document.getElementById('resend-mail-id').value = '';
    document.getElementById('btn-resend-mail').disabled = true;
    modal.show();

    fetch(`mailer_monitor.php?action=preview&id=${id}`)
        .then(r => r.json())
        .then(data => {
            if (token !== _previewToken) return;   // veralteter Request
            if (!data.ok || !data.mail) {
                loading.innerHTML = '<i class="bi bi-exclamation-triangle me-2 text-danger"></i>Inhalt nicht gefunden.';
                return;
            }
            const m = data.mail;
            document.getElementById('modal-subject').textContent   = m.subject;
            document.getElementById('modal-address').textContent   = m.address;
            document.getElementById('modal-timestamp').textContent = m.timestamp;
            document.getElementById('resend-mail-id').value        = String(m.id || id);
            document.getElementById('btn-resend-mail').disabled    = false;

            renderSmtpDetail(m.smtp_response || null);

            // Overlay erst ausblenden wenn iframe den Inhalt vollständig gerendert hat
            iframe.onload = () => {
                if (token !== _previewToken) return;
                loading.style.display = 'none';
                iframe.onload         = null;
            };
            iframe.srcdoc = m.content || '<p style="font-family:sans-serif;padding:2rem;color:#888;">Kein HTML-Inhalt.</p>';
        })
        .catch(() => {
            if (token !== _previewToken) return;
            loading.innerHTML = '<i class="bi bi-exclamation-triangle me-2 text-danger"></i>Ladefehler.';
        });
}

// ── Relative Zeiten alle 60s aktualisieren ────────────────────────────────────
setInterval(() => {
    document.querySelectorAll('#feed-body td[title]').forEach(td => {
        const ts = td.getAttribute('title');
        if (ts && ts.match(/^\d{4}-/)) td.textContent = relTime(ts);
    });
}, 60000);
</script>

<?php layoutEnd(); ?>
