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
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';

// Konfiguration, Prüf-, Cache- und Bewertungsfunktionen liegen in ssl_check.php
// (gemeinsam genutzt von dieser Seite und CLI-Reports wie daily_status.php).

// ── Request-Handler ────────────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';

// Cron-Zugang: ?action=alert&token=… darf OHNE Login laufen (täglicher Warnmail-Lauf).
$sslTokenOk = false;
if ($action === 'alert') {
    $providedTok = (string)($_GET['token'] ?? '');
    if ($providedTok !== '') {
        $cfg = sslAlertConfig();
        if (hash_equals((string)$cfg['token'], $providedTok)) $sslTokenOk = true;
    }
}
// Zugang über Modul 'ssl' (Admins haben automatisch Zugriff) — außer beim Cron-Token.
if (!$sslTokenOk) {
    requireModule('ssl');
}

if ($action === 'alert') {
    // Täglicher Warnmail-Lauf (Cron oder Admin). Antwort als Text für curl/Log.
    header('Content-Type: text/plain; charset=utf-8');
    $sum = sslRunAlerts(true);
    echo "SSL-Warnmail-Lauf {$sum['date']}\n";
    echo "Faellige Domains: {$sum['count']}" . ($sum['hosts'] ? ' (' . implode(', ', $sum['hosts']) . ')' : '') . "\n";
    if ($sum['count'] > 0) {
        echo 'Versand: ' . ($sum['sent'] ? 'OK' : 'FEHLGESCHLAGEN') . ' an ' . implode(', ', $sum['recipients']) . "\n";
        if (!empty($sum['failed'])) echo 'Fehlerhafte Empfaenger: ' . implode(', ', $sum['failed']) . "\n";
    }
    exit;
}

if ($action === 'save_notes') {
    if (!verifyCsrf()) { http_response_code(400); echo 'Ungueltiges CSRF-Token'; exit; }
    // Empfänger speichern
    $cfg = sslAlertConfig();
    $cfg['recipients'] = trim((string)($_POST['recipients'] ?? ''));
    sslSaveAlertConfig($cfg);
    // Verlängerungshinweise speichern (nur bekannte Domains übernehmen)
    $notesIn = $_POST['note'] ?? [];
    $notes   = [];
    if (is_array($notesIn)) {
        foreach (SSL_DOMAINS as $d) {
            if (isset($notesIn[$d])) $notes[$d] = (string)$notesIn[$d];
        }
    }
    sslSaveNotes($notes);
    header('Location: ssl_monitor.php?saved=1');
    exit;
}

if ($action === 'alert_test') {
    if (!verifyCsrf()) { http_response_code(400); echo 'Ungueltiges CSRF-Token'; exit; }
    $res = sslSendAlertTest(trim((string)($_POST['test_to'] ?? '')));
    $q = $res['ok']
        ? 'test=1&n=' . (int)$res['count']
        : 'test=0&msg=' . rawurlencode((string)($res['error'] ?? ('Versand fehlgeschlagen an ' . implode(', ', $res['to']))));
    header('Location: ssl_monitor.php?' . $q);
    exit;
}

if ($action === 'send_list') {
    if (!verifyCsrf()) { http_response_code(400); echo 'Ungueltiges CSRF-Token'; exit; }
    $res = sslSendDomainList(trim((string)($_POST['test_to'] ?? '')));
    $q = $res['ok']
        ? 'listsent=1&n=' . (int)$res['count']
        : 'listsent=0&msg=' . rawurlencode('Versand fehlgeschlagen an ' . implode(', ', $res['to']));
    header('Location: ssl_monitor.php?' . $q);
    exit;
}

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

// Verlängerungshinweise + Warnmail-Konfiguration
$sslNotes  = sslLoadNotes();
$alertCfg  = sslAlertConfig();
$alertTo   = trim((string)$alertCfg['recipients']) !== '' ? (string)$alertCfg['recipients'] : SSL_ALERT_DEFAULT_TO;
$cronUrl   = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'app01-live') . '/ssl_monitor.php?action=alert&token=' . rawurlencode((string)$alertCfg['token']);
$savedOk   = !empty($_GET['saved']);
$testOk    = isset($_GET['test']) && $_GET['test'] === '1';
$testFail  = isset($_GET['test']) && $_GET['test'] === '0';
$listOk    = isset($_GET['listsent']) && $_GET['listsent'] === '1';
$listFail  = isset($_GET['listsent']) && $_GET['listsent'] === '0';
$testMsg   = (string)($_GET['msg'] ?? '');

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

<?php if ($savedOk): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-check-circle-fill me-2"></i>Empfänger und Verlängerungshinweise gespeichert.
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if ($testOk): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-envelope-check me-2"></i>Testmail mit <?= (int)($_GET['n'] ?? 0) ?> betroffenen Zertifikat(en) versendet.
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if ($testFail): ?>
<div class="alert alert-warning alert-dismissible fade show" role="alert">
    <i class="bi bi-exclamation-triangle-fill me-2"></i>Testmail nicht versendet<?= $testMsg !== '' ? ': ' . e($testMsg) : '.' ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if ($listOk): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-envelope-check me-2"></i>Testmail mit den nächsten <?= (int)($_GET['n'] ?? 0) ?> ablaufenden Domain(s) versendet.
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if ($listFail): ?>
<div class="alert alert-warning alert-dismissible fade show" role="alert">
    <i class="bi bi-exclamation-triangle-fill me-2"></i>Übersichtsmail nicht versendet<?= $testMsg !== '' ? ': ' . e($testMsg) : '.' ?>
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
        <?php renderSslTable($rawResults, true, $sslNotes); ?>
        </div>
    </div>
</div>

<!-- Warnmail & Verlängerungshinweise -->
<div class="card mb-4">
    <div class="card-header d-flex align-items-center justify-content-between" role="button"
         data-bs-toggle="collapse" data-bs-target="#sslAlertCfg">
        <span><i class="bi bi-envelope-exclamation me-2"></i>Ablaufwarnungen per E-Mail &amp; Verlängerungshinweise</span>
        <i class="bi bi-chevron-down"></i>
    </div>
    <div class="collapse <?= ($savedOk || $testFail) ? 'show' : '' ?>" id="sslAlertCfg">
        <div class="card-body">
            <div class="alert alert-light border small mb-3">
                <strong>Versandstufen (täglicher Lauf):</strong>
                <ul class="mb-0 mt-1">
                    <li><strong>&lt; 30 Tage</strong> gültig: einmalige Info, dann Ruhe bis zur nächsten Stufe.</li>
                    <li><strong>&lt; 10 Tage</strong> gültig: einmalige Warnung (Ablauf steht bevor).</li>
                    <li><strong>&lt; 1 Tag</strong> gültig: dringende Warnung — danach <strong>täglich</strong>.</li>
                </ul>
            </div>

            <form method="post" action="ssl_monitor.php?action=save_notes">
                <input type="hidden" name="csrf_token" value="<?= e($csrfTok) ?>">

                <div class="mb-3">
                    <label class="form-label fw-semibold">Empfänger der Warnmails</label>
                    <input type="text" name="recipients" class="form-control" value="<?= e($alertTo) ?>"
                           placeholder="adresse@example.de, weitere@example.de">
                    <div class="form-text">Mehrere Adressen mit Komma trennen.</div>
                </div>

                <label class="form-label fw-semibold">Verlängerungshinweise je Domain</label>
                <div class="form-text mb-2">Dieser Text erscheint im SSL-Monitor und in der Warnmail des jeweiligen Zertifikats (z. B. „Verlängerung über Provider XY, Ticket an …").</div>
                <div class="table-responsive" style="max-height:420px;overflow:auto">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light"><tr><th style="width:280px">Domain</th><th>Hinweis zur Verlängerung</th></tr></thead>
                        <tbody>
                        <?php foreach (SSL_DOMAINS as $d): ?>
                            <tr>
                                <td class="text-nowrap"><code><?= e($d) ?></code></td>
                                <td>
                                    <textarea name="note[<?= e($d) ?>]" rows="1" class="form-control form-control-sm"
                                              placeholder="—"><?= e(sslNoteFor($sslNotes, $d)) ?></textarea>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="btn btn-primary mt-3"><i class="bi bi-save me-1"></i>Speichern</button>
            </form>

            <hr class="my-4">

            <div class="row g-3 align-items-end">
                <div class="col-md-7">
                    <form method="post" action="ssl_monitor.php?action=alert_test" class="d-flex gap-2 align-items-end flex-wrap">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfTok) ?>">
                        <div class="flex-grow-1" style="min-width:220px">
                            <label class="form-label fw-semibold mb-1">Testmail senden an</label>
                            <input type="text" name="test_to" class="form-control" value="<?= e($alertTo) ?>"
                                   placeholder="Empfänger der Testmail">
                            <div class="form-text">
                                <strong>Test Mail</strong>: die drei als nächstes ablaufenden Domains mit Ablaufdaten.<br>
                                <strong>Warnstufen</strong>: nur Zertifikate &lt; 30 Tage (Format der echten Warnmail).
                                Beide ändern den Versandstatus nicht.
                            </div>
                        </div>
                        <button type="submit" class="btn btn-danger"
                                formaction="ssl_monitor.php?action=send_list">
                            <i class="bi bi-envelope-arrow-up me-1"></i>Test Mail
                        </button>
                        <button type="submit" class="btn btn-outline-danger">
                            <i class="bi bi-send me-1"></i>Warnstufen
                        </button>
                    </form>
                </div>
                <div class="col-md-5">
                    <label class="form-label fw-semibold mb-1">Täglicher Aufruf (Cron, morgens)</label>
                    <input type="text" class="form-control form-control-sm" readonly onclick="this.select()" value="<?= e($cronUrl) ?>">
                    <div class="form-text">z. B. <code>0 6 * * *</code> per <code>curl -s "URL"</code>. Token geheim halten.</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Fehlermeldungs-Modal -->
<div class="modal fade" id="sslErrModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="bi bi-exclamation-octagon-fill text-danger me-2"></i>SSL-Fehler
                    <span class="text-muted fw-normal" id="sslErrHost"></span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
            </div>
            <div class="modal-body">
                <div class="small text-muted mb-2" id="sslErrChecked"></div>
                <pre id="sslErrText" class="mb-0 p-3 rounded" style="background:#f8d7da;color:#58151c;border:1px solid #f1aeb5;white-space:pre-wrap;word-break:break-word;font-size:.82rem;"></pre>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="sslErrCopy">
                    <i class="bi bi-clipboard me-1"></i>Kopieren
                </button>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Schließen</button>
            </div>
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
function renderSslTable(array $results, bool $echo = true, array $notes = []): string {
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
            $hasError  = !empty($r['error']);
            $verifyErr = trim((string)($r['verify_error'] ?? ''));
            $hasCert   = array_key_exists('days_left', $r) && $r['days_left'] !== null;
            $showErr   = $hasError || $verifyErr !== '';          // Button anzeigen?
            $errText   = $hasError ? (string)$r['error'] : $verifyErr;
            $rowClass  = $hasError || ($r['days_left'] ?? 999) <= SSL_CRITICAL_DAYS ? 'table-danger' :
                        (($r['days_left'] ?? 999) <= SSL_WARNING_DAYS ? 'table-warning' : '');
        ?>
        <tr class="cert-row <?= $rowClass ?>">
            <td class="ps-3">
                <i class="bi <?= $badgeIcon ?> text-<?= $badgeClass ?>"></i>
            </td>
            <td>
                <strong><?= e($host) ?></strong>
                <?php if ($hasCert && !empty($r['san'])): ?>
                <div class="cert-san"><?= e(implode(', ', array_slice($r['san'], 0, 4))) ?>
                    <?php if (count($r['san']) > 4): ?><span class="text-muted">+<?= count($r['san']) - 4 ?></span><?php endif; ?>
                </div>
                <?php endif; ?>
                <?php $note = sslNoteFor($notes, $host); if ($note !== ''): ?>
                <div class="small mt-1" style="color:#4f46e5"><i class="bi bi-arrow-repeat me-1"></i><?= e($note) ?></div>
                <?php endif; ?>
            </td>
            <td>
                <span class="badge text-white badge-<?= $badgeClass ?>">
                    <?= e($badgeLabel) ?>
                </span>
            </td>
            <td>
                <?php if ($hasCert): ?>
                    <?= e($r['valid_to']) ?>
                <?php else: ?>
                    <span class="text-muted">—</span>
                <?php endif; ?>
            </td>
            <td style="min-width:130px">
                <?php if ($hasCert): ?>
                <?php
                    $d     = max(0, (int)$r['days_left']);
                    $pct   = min(100, (int)($d / 365 * 100));
                    $pBar  = $badgeClass === 'success' ? 'progress-bar-ok' : ($badgeClass === 'warning' ? 'progress-bar-warning' : 'progress-bar-danger');
                ?>
                <div class="progress ssl-status-bar mb-1" style="height:6px">
                    <div class="progress-bar <?= $pBar ?>" style="width:<?= $pct ?>%"></div>
                </div>
                <small class="text-<?= $badgeClass ?>">
                    <?= (int)$r['days_left'] > 0 ? (int)$r['days_left'] . ' Tage' : 'Abgelaufen' ?>
                </small>
                <?php else: ?>
                    <small class="text-danger"><?= e((string)$r['error']) ?></small>
                <?php endif; ?>
            </td>
            <td class="text-muted small">
                <?= $hasCert ? e($r['issuer_o'] ?? '?') : '—' ?>
            </td>
            <td class="text-muted small">
                <?= $hasCert ? e($r['valid_from'] ?? '?') : '—' ?>
            </td>
            <td class="text-nowrap">
                <?php if ($showErr): ?>
                <button type="button"
                        class="btn btn-outline-danger btn-sm btn-action ssl-err-btn"
                        data-host="<?= e($host) ?>"
                        data-error="<?= e($errText) ?>"
                        data-checked="<?= e(!empty($r['checked_at']) ? date('d.m.Y H:i:s', (int)$r['checked_at']) : '') ?>"
                        title="Fehlermeldung anzeigen">
                    <i class="bi bi-exclamation-circle"></i>
                </button>
                <?php endif; ?>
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
// ── Fehlermeldungs-Modal ──────────────────────────────────────────────
(function () {
    const modalEl = document.getElementById('sslErrModal');
    if (!modalEl || !window.bootstrap) return;
    const modal   = new bootstrap.Modal(modalEl);
    const elHost  = document.getElementById('sslErrHost');
    const elText  = document.getElementById('sslErrText');
    const elChk   = document.getElementById('sslErrChecked');
    const elCopy  = document.getElementById('sslErrCopy');

    // Event-Delegation: Buttons werden nach Reload neu erzeugt
    document.addEventListener('click', function (ev) {
        const b = ev.target.closest('.ssl-err-btn');
        if (!b) return;
        elHost.textContent = b.dataset.host || '';
        elText.textContent = b.dataset.error || '(keine Meldung)';
        const chk = b.dataset.checked || '';
        elChk.textContent = chk ? ('Zuletzt geprüft: ' + chk) : '';
        modal.show();
    });

    elCopy && elCopy.addEventListener('click', function () {
        const txt = (elHost.textContent ? elHost.textContent + ': ' : '') + elText.textContent;
        if (navigator.clipboard) {
            navigator.clipboard.writeText(txt).then(() => {
                elCopy.innerHTML = '<i class="bi bi-check2 me-1"></i>Kopiert';
                setTimeout(() => { elCopy.innerHTML = '<i class="bi bi-clipboard me-1"></i>Kopieren'; }, 1500);
            });
        }
    });
})();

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
