<?php
/**
 * Newsletter – Status einer E-Mail-Adresse in Optimizely abfragen.
 */
require_once __DIR__ . '/config.php';
requireModule('newsletter');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'nl_status') {
    header('Content-Type: application/json; charset=utf-8');

    if (!verifyCsrf()) {
        echo json_encode(['ok' => false, 'error' => 'CSRF-Token ungültig.']);
        exit;
    }

    $email = trim($_POST['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['ok' => false, 'error' => 'Bitte eine gültige E-Mail-Adresse eingeben.']);
        exit;
    }

    $endpoint = trim(env('NL_STATUS_ENDPOINT_URL', env('NL_ENDPOINT_URL', '')));
    if ($endpoint === '') {
        echo json_encode(['ok' => false, 'error' => 'NL_STATUS_ENDPOINT_URL ist nicht konfiguriert.']);
        exit;
    }

    $separator = str_contains($endpoint, '?') ? '&' : '?';
    $url = $endpoint . $separator . http_build_query([
        'action' => 'status',
        'email'  => $email,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT      => 'DHS-Admin/1.0 (newsletter-status)',
    ]);
    $raw     = curl_exec($ch);
    $info    = curl_getinfo($ch);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($curlErr !== '') {
        echo json_encode(['ok' => false, 'error' => 'Adapter nicht erreichbar: ' . $curlErr]);
        exit;
    }

    $http = (int)($info['http_code'] ?? 0);
    $body = trim((string)$raw);
    $decoded = json_decode($body, true);

    if ($http < 200 || $http >= 300) {
        echo json_encode([
            'ok' => false,
            'error' => "Optimizely-Adapter antwortete mit HTTP {$http}.",
            'http_code' => $http,
            'raw' => mb_substr($body, 0, 500),
        ]);
        exit;
    }

    if (!is_array($decoded)) {
        echo json_encode([
            'ok' => false,
            'error' => 'Der Optimizely-Adapter lieferte keine gültige JSON-Statusantwort.',
            'raw' => mb_substr($body, 0, 500),
        ]);
        exit;
    }

    echo json_encode([
        'ok'      => $decoded['ok'] ?? true,
        'email'   => $email,
        'status'  => $decoded['status'] ?? ($decoded['subscription_status'] ?? null),
        'data'    => $decoded['data'] ?? $decoded,
        'message' => $decoded['message'] ?? null,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/layout.php';
layoutStart('Newsletter-Status', 'newsletter_status', 'newsletter');
?>

<div class="row justify-content-center">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm">
            <div class="card-header py-3 d-flex align-items-center gap-2">
                <i class="bi bi-search text-primary"></i>
                <span class="fw-bold">Optimizely-Status prüfen</span>
            </div>
            <div class="card-body">
                <p class="text-muted small">Prüft den Newsletter-Status einer einzelnen E-Mail-Adresse im Optimizely-Adapter.</p>
                <form id="nl-status-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <div class="input-group">
                        <input type="email" name="email" id="nl-status-email" class="form-control" placeholder="beispiel@herzstiftung.de" autocomplete="email" required>
                        <button type="submit" id="nl-status-submit" class="btn btn-primary"><i class="bi bi-search me-1"></i>Abfragen</button>
                    </div>
                </form>
                <div id="nl-status-result" class="mt-4 d-none"></div>
            </div>
        </div>
    </div>
</div>

<?php
layoutEnd(<<<'JS'
const form = document.getElementById('nl-status-form');
const submit = document.getElementById('nl-status-submit');
const result = document.getElementById('nl-status-result');

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    submit.disabled = true;
    result.className = 'mt-4 alert alert-info';
    result.textContent = 'Status wird abgefragt …';

    try {
        const data = new FormData(form);
        data.append('action', 'nl_status');
        const response = await fetch('newsletter_status.php', { method: 'POST', body: data });
        const payload = await response.json();

        result.className = 'mt-4 alert ' + (payload.ok ? 'alert-success' : 'alert-danger');
        if (!payload.ok) {
            result.textContent = payload.error || 'Status konnte nicht abgefragt werden.';
            return;
        }

        const status = payload.status || payload.data?.status || payload.data?.subscription_status || 'unbekannt';
        result.innerHTML = '<strong>' + escapeHtml(payload.email || '') + '</strong><br>Status: <strong>' + escapeHtml(String(status)) + '</strong>'
            + (payload.message ? '<br>' + escapeHtml(payload.message) : '');
    } catch (error) {
        result.className = 'mt-4 alert alert-danger';
        result.textContent = 'Netzwerk- oder Antwortfehler: ' + error.message;
    } finally {
        submit.disabled = false;
    }
});

function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = value;
    return div.innerHTML;
}
JS
);
