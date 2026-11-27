<?php
/**
 * Newsletter – Manuelle Abmeldung aus Optimizely
 * Führt alle Schritte von nl.php sicher aus und zeigt vollständiges Server-Feedback.
 */
require_once __DIR__ . '/config.php';
requireModule('newsletter');

// ── AJAX-Handler ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'nl_unsubscribe') {
    header('Content-Type: application/json; charset=utf-8');

    if (!verifyCsrf()) {
        echo json_encode(['ok' => false, 'error' => 'CSRF-Token ungültig.']);
        exit;
    }

    $email  = trim($_POST['email'] ?? '');
    $steps  = [];
    $t0     = microtime(true);

    // ── Schritt 1: E-Mail validieren ─────────────────────────────────────────
    $ms1 = round((microtime(true) - $t0) * 1000);
    if ($email === '') {
        $steps[] = ['label' => 'E-Mail Validierung', 'status' => 'error',
                    'detail' => 'Kein Wert übergeben.', 'ms' => $ms1];
        echo json_encode(['ok' => false, 'steps' => $steps]);
        exit;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $steps[] = ['label' => 'E-Mail Validierung', 'status' => 'error',
                    'detail' => '"' . $email . '" ist keine gültige E-Mail-Adresse.', 'ms' => $ms1];
        echo json_encode(['ok' => false, 'steps' => $steps]);
        exit;
    }
    $steps[] = ['label' => 'E-Mail Validierung', 'status' => 'ok',
                'detail' => $email . ' · filter_var(FILTER_VALIDATE_EMAIL) ✓', 'ms' => $ms1];

    // ── Schritt 2: DB-Prüfung ────────────────────────────────────────────────
    try {
        $db  = getDb();
        $ms2 = round((microtime(true) - $t0) * 1000);
        $chk = $db->prepare("SELECT id, remove, timestamp FROM newsletter WHERE email = :e ORDER BY timestamp DESC LIMIT 5");
        $chk->execute([':e' => $email]);
        $existing = $chk->fetchAll();
        $ms2 = round((microtime(true) - $t0) * 1000);

        if ($existing) {
            $rows = array_map(fn($r) => 'ID ' . $r['id'] . ' · remove="' . $r['remove'] . '" · ' . $r['timestamp'], $existing);
            $alreadyCancelled = count(array_filter($existing, fn($r) => $r['remove'] === 'cancel')) > 0;
            $statusVal = $alreadyCancelled ? 'warn' : 'info';
            $steps[] = ['label' => 'Datenbankprüfung (newsletter)', 'status' => $statusVal,
                        'detail' => count($existing) . ' vorhandene Einträge:'
                            . "\n" . implode("\n", $rows)
                            . ($alreadyCancelled ? "\n⚠ Bereits als cancel markiert." : ''),
                        'ms' => $ms2];
        } else {
            $steps[] = ['label' => 'Datenbankprüfung (newsletter)', 'status' => 'info',
                        'detail' => 'Keine bisherigen Einträge für diese Adresse.', 'ms' => $ms2];
        }
    } catch (Throwable $e) {
        $steps[] = ['label' => 'Datenbankprüfung (newsletter)', 'status' => 'error',
                    'detail' => $e->getMessage(), 'ms' => round((microtime(true) - $t0) * 1000)];
        echo json_encode(['ok' => false, 'steps' => $steps]);
        exit;
    }

    // ── Schritt 3: DB-Eintrag erstellen ──────────────────────────────────────
    try {
        $ins = $db->prepare(
            "INSERT INTO newsletter (firstname, lastname, email, remove, company, message, timestamp)
             VALUES ('-', '-', :email, 'cancel', '-', 'Manuelle Admin-Abmeldung', NOW())"
        );
        $ins->execute([':email' => $email]);
        $newId = $db->lastInsertId();
        $ms3   = round((microtime(true) - $t0) * 1000);
        $steps[] = ['label' => 'DB-Eintrag erstellt (newsletter)', 'status' => 'ok',
                    'detail' => "INSERT INTO newsletter (email, remove='cancel') ✓\nNeue ID: {$newId} · Timestamp: " . date('Y-m-d H:i:s'),
                    'ms' => $ms3];
    } catch (Throwable $e) {
        $ms3 = round((microtime(true) - $t0) * 1000);
        $steps[] = ['label' => 'DB-Eintrag erstellen', 'status' => 'error',
                    'detail' => $e->getMessage(), 'ms' => $ms3];
        echo json_encode(['ok' => false, 'steps' => $steps]);
        exit;
    }

    // ── Schritt 4: Adapter nl.php Endpoint (cURL) ────────────────────────────
    $nlUrl = env('NL_ENDPOINT_URL', '');
    if ($nlUrl !== '') {
        $separator = str_contains($nlUrl, '?') ? '&' : '?';
        $callUrl = $nlUrl . $separator . http_build_query([
            'action' => 'unsubscribe',
            'email' => $email,
            'company' => 'DHS',
        ], '', '&', PHP_QUERY_RFC3986);
        $ch = curl_init($callUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HEADER         => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'DHS-Admin/1.0 (nl-unsubscribe)',
        ]);
        $raw      = curl_exec($ch);
        $info     = curl_getinfo($ch);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        $ms4     = round((microtime(true) - $t0) * 1000);
        $http    = (int)$info['http_code'];
        $connMs  = round($info['connect_time'] * 1000);
        $totalMs = round($info['total_time']  * 1000);

        if ($curlErr) {
            $steps[] = ['label' => 'Adapter nl.php Endpoint', 'status' => 'error',
                        'detail' => "URL: {$callUrl}\ncURL-Fehler: {$curlErr}", 'ms' => $ms4];
        } else {
            $hdrSize  = $info['header_size'];
            $rawHdrs  = substr($raw, 0, $hdrSize);
            $body     = trim(substr($raw, $hdrSize));

            // Interessante Response-Header extrahieren
            $hdrLines = array_filter(explode("\r\n", $rawHdrs));
            $location = '';
            $relevantHdrs = [];
            foreach ($hdrLines as $hl) {
                if (stripos($hl, 'Location:') === 0)    { $location = trim(substr($hl, 9)); }
                if (stripos($hl, 'Content-Type:') === 0) $relevantHdrs[] = $hl;
                if (stripos($hl, 'X-') === 0)            $relevantHdrs[] = $hl;
            }

            $statusLine = $hdrLines[0] ?? "HTTP/{$http}";
            $detail = "URL: {$callUrl}"
                . "\nAntwort: {$statusLine}"
                . "\nConnect: {$connMs}ms · Total: {$totalMs}ms"
                . ($location ? "\nLocation: {$location}" : '')
                . ($relevantHdrs ? "\n" . implode("\n", $relevantHdrs) : '');
            if ($body !== '') {
                $bodyPreview = mb_substr(htmlspecialchars_decode($body), 0, 400);
                $detail .= "\n\nBody:\n" . $bodyPreview . (mb_strlen($body) > 400 ? '…' : '');
            }

            $statusVal = ($http === 200 || $http === 302 || $http === 303) ? 'ok' : 'warn';
            $steps[] = ['label' => 'Adapter nl.php Endpoint', 'status' => $statusVal,
                        'detail' => $detail, 'ms' => $ms4];
        }
    } else {
        $steps[] = ['label' => 'Adapter nl.php Endpoint', 'status' => 'warn',
                    'detail' => 'NL_ENDPOINT_URL nicht konfiguriert (in .env setzen).', 'ms' => 0];
    }

    // ── Schritt 5: Zusammenfassung ────────────────────────────────────────────
    $totalMs5 = round((microtime(true) - $t0) * 1000);
    $ok = !in_array('error', array_column($steps, 'status'), true);
    $steps[] = ['label' => 'Abschluss', 'status' => $ok ? 'ok' : 'error',
                'detail' => $ok
                    ? "{$email} wurde erfolgreich aus der newsletter-Tabelle als cancel markiert und der Adapter-Endpunkt wurde informiert."
                    : 'Mindestens ein Schritt schlug fehl. Bitte Log prüfen.',
                'ms' => $totalMs5];

    echo json_encode(['ok' => $ok, 'email' => $email, 'steps' => $steps], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Page ──────────────────────────────────────────────────────────────────────
require_once __DIR__ . '/layout.php';
layoutStart('Manuell abmelden', 'newsletter_abmeldung', 'newsletter');

// Letzte 15 manuelle Abmeldungen (via diesem Tool)
$recentRows = [];
try {
    $db = getDb();
    $recentRows = $db->query(
        "SELECT id, email, timestamp FROM newsletter
         WHERE remove = 'cancel' AND message LIKE '%Manuelle Admin%'
         ORDER BY timestamp DESC LIMIT 15"
    )->fetchAll();
} catch (Throwable) {}
?>

<style>
.nl-u-step {
    display: flex; align-items: flex-start; gap: .85rem;
    padding: .75rem 1rem; border-radius: 10px; margin-bottom: .5rem;
    border: 1px solid #e9ecef; background: #fff;
    opacity: 0; transform: translateY(6px);
    transition: opacity .25s ease, transform .25s ease;
}
.nl-u-step.visible { opacity: 1; transform: none; }
.nl-u-step-icon {
    width: 32px; height: 32px; border-radius: 50%; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center; font-size: 1rem;
}
.nl-u-step-icon.ok      { background: #d1fae5; color: #065f46; }
.nl-u-step-icon.error   { background: #fee2e2; color: #991b1b; }
.nl-u-step-icon.warn    { background: #fef3c7; color: #92400e; }
.nl-u-step-icon.info    { background: #dbeafe; color: #1e40af; }
.nl-u-step-icon.running { background: #f3f4f6; color: #6b7280; }
.nl-u-step-body { flex: 1; min-width: 0; }
.nl-u-step-label { font-weight: 600; font-size: .83rem; color: #1a1d23; line-height: 1.3; }
.nl-u-step-detail {
    font-family: 'SF Mono', 'Fira Mono', monospace; font-size: .72rem;
    color: #4b5563; margin-top: .3rem; white-space: pre-wrap; word-break: break-word;
    background: #f9fafb; border-radius: 6px; padding: .4rem .6rem;
    border: 1px solid #e5e7eb;
}
.nl-u-step-ms { font-size: .68rem; color: #9ca3af; margin-top: .15rem; }
.nl-u-step-badge {
    font-size: .65rem; font-weight: 700; border-radius: 50px;
    padding: .15rem .5rem; flex-shrink: 0; margin-top: 3px;
}
.nl-u-step-badge.ok    { background: #d1fae5; color: #065f46; }
.nl-u-step-badge.error { background: #fee2e2; color: #991b1b; }
.nl-u-step-badge.warn  { background: #fef3c7; color: #92400e; }
.nl-u-step-badge.info  { background: #dbeafe; color: #1e40af; }
#nlLogWrap { min-height: 120px; }
.nl-log-empty { color: #9ca3af; font-size: .82rem; text-align: center; padding: 2rem 0; }
</style>

<div class="row g-4">

    <!-- ── Linke Spalte: Formular ── -->
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm">
            <div class="card-header py-3 d-flex align-items-center gap-2">
                <i class="bi bi-person-dash-fill text-danger"></i>
                <span class="fw-bold">E-Mail aus Optimizely abmelden</span>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Trägt eine E-Mail-Adresse manuell aus dem Newsletter aus:
                    schreibt einen <code>cancel</code>-Eintrag in die <code>newsletter</code>-Tabelle
                    und ruft den Adapter-Endpunkt (<code>nl.php</code>) auf.
                </p>

                <div class="mb-3">
                    <label class="form-label fw-semibold small">E-Mail-Adresse</label>
                    <input type="email" id="nlEmailInput" class="form-control"
                           placeholder="beispiel@herzstiftung.de" autocomplete="email">
                    <div id="nlEmailFeedback" class="invalid-feedback"></div>
                </div>

                <button id="nlSubmitBtn" class="btn btn-danger w-100" type="button">
                    <i class="bi bi-person-dash me-1"></i>Jetzt abmelden
                </button>

                <div id="nlSpinner" class="text-center text-muted small mt-3 d-none">
                    <div class="spinner-border spinner-border-sm me-2 text-danger"></div>
                    Verarbeitung läuft…
                </div>
            </div>
        </div>

        <!-- Letzte manuelle Abmeldungen -->
        <?php if (!empty($recentRows)): ?>
        <div class="card border-0 shadow-sm mt-4">
            <div class="card-header py-2 d-flex align-items-center gap-2">
                <i class="bi bi-clock-history text-secondary"></i>
                <span class="small fw-semibold">Letzte manuelle Abmeldungen</span>
                <span class="badge bg-secondary ms-auto"><?= count($recentRows) ?></span>
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0" style="font-size:.78rem">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">E-Mail</th>
                            <th class="pe-3 text-end">Zeitpunkt</th>
                        </tr>
                    </thead>
                    <tbody id="nlRecentTbody">
                    <?php foreach ($recentRows as $r): ?>
                    <tr>
                        <td class="ps-3 font-monospace"><?= e($r['email']) ?></td>
                        <td class="pe-3 text-end text-muted"><?= e(date('d.m.Y H:i', strtotime($r['timestamp']))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- ── Rechte Spalte: Step-Log ── -->
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header py-3 d-flex align-items-center gap-2">
                <i class="bi bi-terminal text-secondary"></i>
                <span class="fw-bold">Server-Protokoll</span>
                <span id="nlLogStatus" class="ms-auto badge bg-secondary-subtle text-secondary" style="font-size:.7rem">Bereit</span>
            </div>
            <div class="card-body" id="nlLogWrap">
                <div class="nl-log-empty" id="nlLogEmpty">
                    <i class="bi bi-arrow-left me-1"></i>E-Mail eingeben und Abmeldung starten
                </div>
            </div>
        </div>
    </div>

</div>

<script>
(function () {
    const emailInput = document.getElementById('nlEmailInput');
    const submitBtn  = document.getElementById('nlSubmitBtn');
    const spinner    = document.getElementById('nlSpinner');
    const logWrap    = document.getElementById('nlLogWrap');
    const logEmpty   = document.getElementById('nlLogEmpty');
    const logStatus  = document.getElementById('nlLogStatus');

    const icons = {
        ok:      '<i class="bi bi-check-lg"></i>',
        error:   '<i class="bi bi-x-lg"></i>',
        warn:    '<i class="bi bi-exclamation-lg"></i>',
        info:    '<i class="bi bi-info-lg"></i>',
        running: '<div class="spinner-border spinner-border-sm" style="width:14px;height:14px"></div>',
    };
    const labels = { ok: 'OK', error: 'FEHLER', warn: 'WARNUNG', info: 'INFO', running: '…' };

    function clearLog() {
        logWrap.innerHTML = '';
        logEmpty.style.display = '';
        logWrap.appendChild(logEmpty);
        logStatus.textContent = 'Bereit';
        logStatus.className = 'ms-auto badge bg-secondary-subtle text-secondary';
        logStatus.style.fontSize = '.7rem';
    }

    function addStep(step, index) {
        logEmpty.style.display = 'none';
        const div = document.createElement('div');
        div.className = 'nl-u-step';
        div.innerHTML = `
            <div class="nl-u-step-icon ${step.status}">${icons[step.status] || icons.info}</div>
            <div class="nl-u-step-body">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="nl-u-step-label">${escHtml(step.label)}</span>
                    <span class="nl-u-step-badge ${step.status}">${labels[step.status] || step.status}</span>
                </div>
                ${step.detail ? `<div class="nl-u-step-detail">${escHtml(step.detail)}</div>` : ''}
                ${step.ms > 0 ? `<div class="nl-u-step-ms">⏱ ${step.ms} ms seit Start</div>` : ''}
            </div>`;
        logWrap.appendChild(div);
        // Animate in with stagger
        setTimeout(() => div.classList.add('visible'), index * 120 + 30);
    }

    function escHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    submitBtn.addEventListener('click', async () => {
        const email = emailInput.value.trim();
        emailInput.classList.remove('is-invalid');

        if (!email) {
            emailInput.classList.add('is-invalid');
            document.getElementById('nlEmailFeedback').textContent = 'Bitte E-Mail eingeben.';
            emailInput.focus();
            return;
        }

        clearLog();
        submitBtn.disabled = true;
        spinner.classList.remove('d-none');
        logStatus.textContent = 'Läuft…';
        logStatus.className = 'ms-auto badge bg-warning text-dark';
        logStatus.style.fontSize = '.7rem';

        // Show running placeholder
        addStep({ label: 'Anfrage wird verarbeitet…', status: 'running', detail: '', ms: 0 }, 0);

        try {
            const fd = new FormData();
            fd.append('action', 'nl_unsubscribe');
            fd.append('csrf_token', '<?= e(csrfToken()) ?>');
            fd.append('email', email);

            const res = await fetch('newsletter_abmeldung.php', { method: 'POST', body: fd });
            const data = await res.json();

            // Clear placeholder
            logWrap.innerHTML = '';
            logWrap.appendChild(logEmpty);
            logEmpty.style.display = 'none';

            (data.steps || []).forEach((step, i) => addStep(step, i));

            const allOk = data.ok !== false;
            logStatus.textContent  = allOk ? 'Erfolgreich' : 'Fehler';
            logStatus.className    = 'ms-auto badge ' + (allOk ? 'bg-success' : 'bg-danger');
            logStatus.style.fontSize = '.7rem';

            if (allOk) {
                emailInput.value = '';
                prependRecentRow(data.email);
            }
        } catch (err) {
            logWrap.innerHTML = '';
            logWrap.appendChild(logEmpty);
            logEmpty.style.display = 'none';
            addStep({ label: 'Netzwerkfehler', status: 'error', detail: err.message, ms: 0 }, 0);
            logStatus.textContent = 'Fehler';
            logStatus.className   = 'ms-auto badge bg-danger';
            logStatus.style.fontSize = '.7rem';
        } finally {
            submitBtn.disabled = false;
            spinner.classList.add('d-none');
        }
    });

    function prependRecentRow(email) {
        const tbody = document.getElementById('nlRecentTbody');
        if (!tbody) return;
        const now = new Date();
        const pad = n => String(n).padStart(2, '0');
        const ts = `${pad(now.getDate())}.${pad(now.getMonth()+1)}.${now.getFullYear()} ${pad(now.getHours())}:${pad(now.getMinutes())}`;
        const tr = document.createElement('tr');
        tr.innerHTML = `<td class="ps-3 font-monospace">${escHtml(email)}</td><td class="pe-3 text-end text-muted">${ts}</td>`;
        tr.style.background = '#f0fdf4';
        tbody.prepend(tr);
        setTimeout(() => { tr.style.transition = 'background 1.5s'; tr.style.background = ''; }, 100);
    }

    // Enter key
    emailInput.addEventListener('keydown', e => {
        if (e.key === 'Enter') submitBtn.click();
    });
})();
</script>

<?php layoutEnd(); ?>
