<?php
declare(strict_types=1);

/** CT — kontinuierliche technische Checks gegen produktive Integrationen. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ct_events.php';

const CT_STATE_FILE = __DIR__ . '/data/ct_status.json';
const CT_HISTORY_FILE = __DIR__ . '/data/ct_history.json';

function ctAddressApiBaseUrl(): string
{
    $configured = rtrim(env('CT_ADDRESS_API_BASE_URL'), '/');
    if ($configured !== '') return $configured;

    $basePath = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/ct.php'))), '/');
    return 'http://app01-live' . $basePath;
}

function ctSamplePostalCodes(PDO $db, int $limit = 5): array
{
    $stmt = $db->query(
        "SELECT postal_code
         FROM address_database_records
         WHERE country_code = 'DE' AND directory_version = 1 AND postal_code REGEXP '^[0-9]{5}$'
           AND city <> '' AND street <> ''
         GROUP BY postal_code
         ORDER BY RAND()
         LIMIT " . (int)$limit
    );
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function ctCheckAddressService(PDO $db): array
{
    $startedAt = microtime(true);
    $token = env('ADDRESS_API_TOKEN');
    if ($token === '') throw new RuntimeException('ADDRESS_API_TOKEN fehlt.');
    if (!function_exists('curl_init')) throw new RuntimeException('PHP-cURL ist nicht verfügbar.');

    $postalCodes = ctSamplePostalCodes($db);
    if ($postalCodes === []) throw new RuntimeException('Keine testbaren PLZ im Verzeichnis gefunden.');

    $baseUrl = ctAddressApiBaseUrl();
    $skipTlsVerification = parse_url($baseUrl, PHP_URL_HOST) === 'app01-live';
    $results = [];
    foreach ($postalCodes as $postalCode) {
        $url = $baseUrl . '/addresses/de/postal-codes/' . rawurlencode((string)$postalCode);
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
                'X-Address-Token: ' . $token,
            ],
        ]);
        if ($skipTlsVerification) {
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
        }
        $body = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $durationMs = (int)round(curl_getinfo($curl, CURLINFO_TOTAL_TIME) * 1000);
        curl_close($curl);

        $payload = is_string($body) ? json_decode($body, true) : null;
        $cities = is_array($payload['cities'] ?? null) ? $payload['cities'] : [];
        $streets = is_array($payload['streets'] ?? null) ? $payload['streets'] : [];
        $ok = $status === 200 && $error === '' && $cities !== [] && $streets !== [];
        $results[] = [
            'postal_code' => $postalCode,
            'status' => $status,
            'duration_ms' => $durationMs,
            'cities' => count($cities),
            'streets' => count($streets),
            'ok' => $ok,
            'detail' => $ok ? 'OK' : ($error !== '' ? $error : (string)($payload['message'] ?? 'Ungültige oder leere Antwort')),
        ];
    }

    return [
        'ok' => !in_array(false, array_column($results, 'ok'), true),
        'url' => $baseUrl,
        'duration_ms' => (int)round((microtime(true) - $startedAt) * 1000),
        'results' => $results,
    ];
}

function ctCheckGuestAddressForm(string $postalCode): array
{
    $startedAt = microtime(true);
    $binary = __DIR__ . '/node_modules/.bin/playwright';
    $browsersPath = __DIR__ . '/playwright-browsers';
    if (!is_executable($binary)) {
        throw new RuntimeException('Playwright ist nicht installiert.');
    }
    if (glob($browsersPath . '/chromium_headless_shell-*') === [] && glob($browsersPath . '/chromium-*') === []) {
        throw new RuntimeException('Chromium für CT fehlt. Einmalig ausführen: PLAYWRIGHT_BROWSERS_PATH=' . $browsersPath . ' node ' . $binary . ' install chromium');
    }

    $resultsFile = __DIR__ . '/test-results/ct-address-form.json';
    @unlink($resultsFile);
    $command = 'CT_POSTAL_CODE=' . escapeshellarg($postalCode)
        . ' RESULTS_FILE=' . escapeshellarg('test-results/ct-address-form.json')
        . ' PLAYWRIGHT_BROWSERS_PATH=' . escapeshellarg($browsersPath)
        . ' ' . escapeshellarg($binary) . ' test --config=' . escapeshellarg('playwright.ct.config.js');
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, __DIR__);
    if (!is_resource($process)) {
        throw new RuntimeException('Playwright-Prozess konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $result = is_readable($resultsFile) ? json_decode((string)file_get_contents($resultsFile), true) : null;
    $error = is_array($result) ? (string)($result['results'][0]['error'] ?? '') : '';
    $detail = $error !== '' ? $error : ($exitCode === 0 ? 'OK' : trim($stderr ?: $stdout));
    if (str_contains($detail, 'libnspr4.so')) {
        $detail = 'Chromium-Systembibliotheken fehlen (libnspr4.so). Serverweit als Root installieren: node ./node_modules/.bin/playwright install-deps chromium';
    }

    return [
        'ok' => $exitCode === 0 && is_array($result) && (int)($result['failed'] ?? 1) === 0,
        'postal_code' => $postalCode,
        'duration_ms' => (int)round((microtime(true) - $startedAt) * 1000),
        'detail' => $detail,
    ];
}

function ctSaveState(array $state): void
{
    $directory = dirname(CT_STATE_FILE);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('CT-Statusverzeichnis konnte nicht angelegt werden.');
    }
    $temporaryFile = CT_STATE_FILE . '.tmp';
    if (file_put_contents($temporaryFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false || !rename($temporaryFile, CT_STATE_FILE)) {
        @unlink($temporaryFile);
        throw new RuntimeException('CT-Status konnte nicht gespeichert werden.');
    }
}

function ctReadState(): array
{
    if (!is_readable(CT_STATE_FILE)) return [];
    $state = json_decode((string)file_get_contents(CT_STATE_FILE), true);
    return is_array($state) ? $state : [];
}

function ctReadHistory(): array
{
    if (!is_readable(CT_HISTORY_FILE)) return [];
    $history = json_decode((string)file_get_contents(CT_HISTORY_FILE), true);
    return is_array($history) ? $history : [];
}

function ctAppendHistory(array $browserCheck): void
{
    $directory = dirname(CT_HISTORY_FILE);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('CT-Historienverzeichnis konnte nicht angelegt werden.');
    }
    $history = ctReadHistory();
    $history[] = [
        'run_at' => (string)($browserCheck['run_at'] ?? date('c')),
        'received_at' => (string)($browserCheck['checked_at'] ?? date('c')),
        'ok' => (bool)($browserCheck['ok'] ?? false),
        'total_tests' => (int)($browserCheck['total_tests'] ?? count($browserCheck['results'] ?? [])),
        'passed' => (int)($browserCheck['passed'] ?? 0),
        'failed' => (int)($browserCheck['failed'] ?? 0),
        'duration_ms' => max(0, (int)($browserCheck['duration_ms'] ?? 0)),
        'results' => array_values(array_filter($browserCheck['results'] ?? [], 'is_array')),
    ];
    $history = array_slice($history, -500);
    $temporaryFile = CT_HISTORY_FILE . '.tmp';
    if (file_put_contents($temporaryFile, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false || !rename($temporaryFile, CT_HISTORY_FILE)) {
        @unlink($temporaryFile);
        throw new RuntimeException('CT-Historie konnte nicht gespeichert werden.');
    }
}

function ctStoreScreenshots(array $screenshots): array
{
    $directory = __DIR__ . '/data/ct-screenshots';
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('CT-Screenshotverzeichnis konnte nicht angelegt werden.');
    }
    $stored = [];
    foreach (array_slice($screenshots, 0, 20) as $index => $screenshot) {
        if (!is_array($screenshot)) continue;
        $contentType = (string)($screenshot['content_type'] ?? '');
        $extension = match ($contentType) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => null,
        };
        $body = base64_decode((string)($screenshot['body'] ?? ''), true);
        if ($extension === null || $body === false || $body === '' || strlen($body) > 8 * 1024 * 1024) continue;
        $imageInfo = @getimagesizefromstring($body);
        if ($imageInfo === false || $imageInfo['mime'] !== $contentType) continue;
        $filename = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '_' . $index . '.' . $extension;
        if (file_put_contents($directory . '/' . $filename, $body, LOCK_EX) === false) continue;
        $stored[] = [
            'file' => $filename,
            'name' => mb_substr((string)($screenshot['name'] ?? 'Screenshot'), 0, 200),
            'test' => mb_substr((string)($screenshot['test'] ?? ''), 0, 300),
            'content_type' => $contentType,
            'created_at' => date('c'),
        ];
    }
    return $stored;
}

function ctServeScreenshot(): never
{
    require_once __DIR__ . '/layout.php';
    requireLogin();
    if (!isAdmin()) {
        http_response_code(403);
        exit('Kein Zugriff.');
    }
    $filename = basename((string)($_GET['file'] ?? ''));
    if (!preg_match('/^[0-9A-Za-z_-]+\.(png|jpg)$/', $filename)) {
        http_response_code(404);
        exit;
    }
    $path = __DIR__ . '/data/ct-screenshots/' . $filename;
    if (!is_readable($path)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . (str_ends_with($filename, '.png') ? 'image/png' : 'image/jpeg'));
    header('Content-Length: ' . (string)filesize($path));
    header('Cache-Control: private, max-age=300');
    readfile($path);
    exit;
}

function ctRunAndStore(): array
{
    $state = ['checked_at' => date('c')];
    try {
        $apiCheck = ctCheckAddressService(getDb());
        if (env('CT_BROWSER_RUNNER', 'remote') === 'local') {
            $browserCheck = ctCheckGuestAddressForm((string)$apiCheck['results'][0]['postal_code']);
        } else {
            $browserCheck = ctReadState()['browser_check'] ?? [
                'ok' => false,
                'detail' => 'Warte auf das Ergebnis des GitHub-Actions-Browserchecks.',
            ];
        }
        $state += ['ok' => $apiCheck['ok'] && $browserCheck['ok'], 'check' => $apiCheck, 'browser_check' => $browserCheck];
    } catch (Throwable $exception) {
        $state += ['ok' => false, 'error' => $exception->getMessage()];
    }
    ctSaveState($state);
    return $state;
}

$action = (string)($_GET['action'] ?? '');
if ($action === 'screenshot') {
    ctServeScreenshot();
}
if ($action === 'event') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $token = (string)($_SERVER['HTTP_X_CT_TOKEN'] ?? '');
    $expected = env('CT_EVENT_TOKEN');
    if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'unauthorized']);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['ok' => false, 'error' => 'method not allowed']);
        exit;
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    $event = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true) : null;
    if (!is_array($event)
        || !is_string($event['source'] ?? null) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $event['source'])
        || !is_string($event['key'] ?? null) || !preg_match('/^[a-zA-Z0-9._:-]{1,128}$/', $event['key'])
        || !in_array($event['status'] ?? null, ['error', 'resolved'], true)
        || !is_string($event['message'] ?? null) || mb_strlen($event['message']) > 1000
        || ($event['status'] === 'error' && trim($event['message']) === '')
        || (isset($event['http_code']) && (!is_int($event['http_code']) || $event['http_code'] < 100 || $event['http_code'] > 599))) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'invalid event']);
        exit;
    }
    try {
        ctEventsRecord($event);
        echo json_encode(['ok' => true]);
    } catch (Throwable $exception) {
        error_log('CT event: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'event could not be stored']);
    }
    exit;
}
if (in_array($action, ['check', 'browser_result'], true)) {
    $providedToken = (string)($_GET['token'] ?? $_SERVER['HTTP_X_CT_TOKEN'] ?? '');
    $expectedToken = env('CT_CRON_TOKEN');
    if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'unauthorized']);
        exit;
    }
    if ($action === 'browser_result') {
        $payload = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($payload)) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'invalid payload']);
            exit;
        }
        $previous = ctReadState();
        if (is_array($payload['results'] ?? null) && array_key_exists('total_tests', $payload)) {
            $results = [];
            foreach (array_slice($payload['results'], 0, 100) as $result) {
                if (!is_array($result)) continue;
                $results[] = [
                    'name' => mb_substr((string)($result['name'] ?? ''), 0, 300),
                    'status' => ($result['status'] ?? '') === 'pass' ? 'pass' : 'fail',
                    'duration_ms' => max(0, (int)($result['duration_ms'] ?? 0)),
                    'error' => ($result['error'] ?? null) === null ? null : mb_substr((string)($result['error'] ?? ''), 0, 1000),
                ];
            }
            $failed = count(array_filter($results, static fn(array $result): bool => $result['status'] !== 'pass'));
            $storedScreenshots = ctStoreScreenshots(is_array($payload['screenshots'] ?? null) ? $payload['screenshots'] : []);
            $browserCheck = [
                'ok' => $failed === 0 && $results !== [],
                'run_at' => mb_substr((string)($payload['run_at'] ?? ''), 0, 64),
                'total_tests' => count($results),
                'passed' => count($results) - $failed,
                'failed' => $failed,
                'duration_ms' => max(0, (int)($payload['duration_ms'] ?? 0)),
                'results' => $results,
                'screenshots' => $storedScreenshots,
                'checked_at' => date('c'),
            ];
            ctAppendHistory($browserCheck);
        } elseif (isset($payload['ok'])) {
            $browserCheck = [
                'ok' => (bool)$payload['ok'],
                'postal_code' => (string)($payload['postal_code'] ?? ''),
                'duration_ms' => (int)($payload['duration_ms'] ?? 0),
                'detail' => mb_substr((string)($payload['detail'] ?? ''), 0, 1000),
                'checked_at' => date('c'),
            ];
        } else {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'invalid payload']);
            exit;
        }
        $state = $previous + ['checked_at' => date('c')];
        $state['checked_at'] = date('c');
        $state['browser_check'] = $browserCheck;
        $state['ok'] = (bool)(($state['check']['ok'] ?? true) && $browserCheck['ok']);
        ctSaveState($state);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true]);
        exit;
    }
    $state = ctRunAndStore();
    http_response_code($state['ok'] ? 200 : 503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

require_once __DIR__ . '/layout.php';
requireModule('ct');

if ($action === 'events') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $events = ctEventsRead();
    echo json_encode(['active' => array_values($events['active'] ?? [])], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($action === 'resolve_event') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['ok' => false, 'error' => 'method not allowed']);
        exit;
    }
    if (!verifyCsrf()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']);
        exit;
    }
    $source = (string)($_POST['source'] ?? '');
    $key = (string)($_POST['key'] ?? '');
    if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $source)
        || !preg_match('/^[a-zA-Z0-9._:-]{1,128}$/', $key)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Ungültige Meldungskennung.']);
        exit;
    }
    $eventId = $source . ':' . $key;
    $active = ctEventsRead()['active'] ?? [];
    if (!isset($active[$eventId]) || !is_array($active[$eventId])) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Die Meldung ist nicht mehr aktiv.']);
        exit;
    }
    try {
        ctEventsRecord([
            'source' => $source,
            'key' => $key,
            'status' => 'resolved',
            'message' => 'Manuell als erledigt markiert.',
            'http_code' => null,
        ]);
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $exception) {
        error_log('CT event resolve: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Meldung konnte nicht erledigt werden.']);
    }
    exit;
}

if ($action === 'history') {
    $history = array_reverse(ctReadHistory());
    layoutStart('CT-Historie', 'ct', 'ct');
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h1 class="h3 mb-1">CT-Historie</h1>
            <p class="text-muted mb-0">Chronologische Testergebnisse ohne Screenshots.</p>
        </div>
        <a class="btn btn-outline-primary" href="ct.php"><i class="bi bi-arrow-left me-1"></i>Zurück zu CT</a>
    </div>
    <div class="form-section">
        <?php if ($history === []): ?>
            <div class="alert alert-secondary mb-0">Noch keine historischen Testergebnisse vorhanden.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Lauf</th><th>Status</th><th>Tests</th><th>Dauer</th><th>Testfälle</th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $entry): ?>
                        <tr>
                            <td class="text-nowrap">
                                <?= e((string)($entry['run_at'] ?? '')) ?><br>
                                <span class="small text-muted">Empfangen: <?= e((string)($entry['received_at'] ?? '')) ?></span>
                            </td>
                            <td>
                                <?php if (!empty($entry['ok'])): ?>
                                    <span class="text-success"><i class="bi bi-check-circle-fill me-1"></i>OK</span>
                                <?php else: ?>
                                    <span class="text-danger"><i class="bi bi-x-circle-fill me-1"></i>Fehler</span>
                                <?php endif; ?>
                            </td>
                            <td><?= (int)($entry['passed'] ?? 0) ?>/<?= (int)($entry['total_tests'] ?? 0) ?> bestanden<br><span class="small text-muted"><?= (int)($entry['failed'] ?? 0) ?> fehlgeschlagen</span></td>
                            <td><?= (int)($entry['duration_ms'] ?? 0) ?> ms</td>
                            <td>
                                <?php foreach (($entry['results'] ?? []) as $result): ?>
                                    <div><span class="<?= ($result['status'] ?? '') === 'pass' ? 'text-success' : 'text-danger' ?>"><?= e((string)($result['name'] ?? '')) ?></span></div>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php
    layoutEnd();
    exit;
}

$state = ctRunAndStore();
$check = $state['check'] ?? null;
$browserCheck = $state['browser_check'] ?? null;
$error = $state['error'] ?? null;
$events = ctEventsRead();
$activeEvents = array_values($events['active'] ?? []);
usort($activeEvents, static fn(array $a, array $b): int => strcmp((string)($b['last_seen'] ?? ''), (string)($a['last_seen'] ?? '')));
$recentEvents = array_reverse(array_slice($events['history'] ?? [], -20));
$screenshotGroups = [];
foreach (($browserCheck['screenshots'] ?? []) as $screenshot) {
    if (!is_array($screenshot)) continue;
    $testName = (string)($screenshot['test'] ?? 'Unbekannter Testfall');
    $screenshotGroups[$testName][] = $screenshot;
}
function ctScreenshotDate(array $screenshot): string
{
    $createdAt = (string)($screenshot['created_at'] ?? '');
    if ($createdAt !== '') {
        $date = date_create($createdAt);
        if ($date !== false) return $date->format('d.m.Y H:i');
    }
    $filename = basename((string)($screenshot['file'] ?? ''));
    $date = DateTimeImmutable::createFromFormat('Ymd_His', substr($filename, 0, 15));
    return $date === false ? 'Datum unbekannt' : $date->format('d.m.Y H:i');
}

layoutStart('CT - Kontinuierliche Tests', 'ct', 'ct');
?>
<style>
    .ct-screenshot-thumb {
        height: 180px;
        object-fit: cover;
        object-position: top;
        cursor: pointer;
    }
    .ct-screenshot-modal-image {
        max-height: calc(100vh - 150px);
        object-fit: contain;
    }
    .ct-screenshot-group-header {
        background: #f1f3f5;
        font-size: 1.1rem;
        font-weight: 700;
        padding: .65rem .85rem;
        border-radius: .25rem;
    }
</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">CT</h1>
        <p class="text-muted mb-0">Proaktive Integrationstests für Backend und Drupal.</p>
    </div>
    <div class="d-flex align-items-center gap-3">
        <img src="assets/tester.png" width="180" height="120" class="object-fit-contain" alt="CT-Testbild">
        <a class="btn btn-outline-secondary" href="ct.php?action=history"><i class="bi bi-clock-history me-1"></i>Historie</a>
        <a class="btn btn-outline-primary" href="ct.php"><i class="bi bi-arrow-clockwise me-1"></i>Jetzt testen</a>
    </div>
</div>

<div class="alert alert-secondary small mb-4">
    <strong>Cron:</strong> <code>*/5 * * * * curl -fsS "<?= e(ctAddressApiBaseUrl()) ?>/ct.php?action=check&amp;token=&lt;CT_CRON_TOKEN&gt;"</code>
</div>

<section class="form-section mb-4">
    <div class="d-flex align-items-center justify-content-between mb-2">
        <h2 class="h5 mb-0">Externe Systemmeldungen</h2>
        <span id="ctEventsCount" class="badge <?= $activeEvents ? 'text-bg-danger' : 'text-bg-success' ?>"><?= count($activeEvents) ?> aktive Fehler</span>
    </div>
    <p id="ctEventsEmpty" class="text-muted small mb-2" <?= $activeEvents ? 'hidden' : '' ?>>Keine aktiven Fehler gemeldet.</p>
        <div id="ctEventsTable" class="table-responsive mb-3" <?= $activeEvents ? '' : 'hidden' ?>><table class="table table-sm align-middle mb-0">
            <thead><tr><th>Quelle</th><th>Schlüssel</th><th>Fehler</th><th>HTTP</th><th>Zuletzt</th><th>Anzahl</th><th class="text-end">Aktion</th></tr></thead>
            <tbody id="ctEventsBody"><?php foreach ($activeEvents as $event): ?><tr>
                <td><?= e((string)$event['source']) ?></td>
                <td><code><?= e((string)$event['key']) ?></code></td>
                <td class="text-danger text-break"><?= e((string)$event['message']) ?></td>
                <td><?= $event['http_code'] === null ? '–' : (int)$event['http_code'] ?></td>
                <td class="text-nowrap small"><?= e((string)$event['last_seen']) ?></td>
                <td><?= (int)$event['count'] ?></td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-outline-success text-nowrap" data-ct-resolve data-source="<?= e((string)$event['source']) ?>" data-key="<?= e((string)$event['key']) ?>"><i class="bi bi-check2 me-1"></i>erledigt</button></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    <?php if ($recentEvents): ?>
        <details class="small"><summary>Letzte Meldungen</summary>
            <div class="table-responsive mt-2"><table class="table table-sm align-middle mb-0">
                <thead><tr><th>Zeit</th><th>Quelle</th><th>Schlüssel</th><th>Status</th><th>Meldung</th></tr></thead>
                <tbody><?php foreach ($recentEvents as $event): ?><tr>
                    <td class="text-nowrap"><?= e((string)$event['at']) ?></td>
                    <td><?= e((string)$event['source']) ?></td>
                    <td><code><?= e((string)$event['key']) ?></code></td>
                    <td class="<?= $event['status'] === 'error' ? 'text-danger' : 'text-success' ?>"><?= $event['status'] === 'error' ? 'Fehler' : 'Behoben' ?></td>
                    <td class="text-break"><?= e((string)$event['message']) ?></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
        </details>
    <?php endif; ?>
</section>

<div class="form-section mb-4">
    <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
        <div>
            <h2 class="h5 mb-1">Postleitzahlenservice</h2>
            <p class="text-muted small mb-0">Prüft denselben authentifizierten Endpunkt wie Drupal Page 2 mit zufällig gewählten PLZ aus dem Verzeichnis.</p>
        </div>
        <?php if ($check !== null && $check['ok']): ?>
            <span class="badge text-bg-success fs-6"><i class="bi bi-circle-fill me-1"></i>Grün</span>
        <?php else: ?>
            <span class="badge text-bg-danger fs-6"><i class="bi bi-circle-fill me-1"></i>Rot</span>
        <?php endif; ?>
    </div>

    <?php if ($error !== null): ?>
        <div class="alert alert-danger mb-0"><strong>Test konnte nicht ausgeführt werden:</strong> <?= e($error) ?></div>
    <?php else: ?>
        <div class="row g-3 mb-3">
            <div class="col-md-4"><div class="border rounded p-3"><div class="small text-muted">Getestete PLZ</div><strong class="fs-4"><?= count($check['results']) ?></strong></div></div>
            <div class="col-md-4"><div class="border rounded p-3"><div class="small text-muted">Gesamtdauer</div><strong class="fs-4"><?= $check['duration_ms'] ?> ms</strong></div></div>
            <div class="col-md-4"><div class="border rounded p-3"><div class="small text-muted">API-Basis</div><strong class="small text-break"><?= e($check['url']) ?></strong></div></div>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>PLZ</th><th>Status</th><th>Orte</th><th>Straßen</th><th>Antwortzeit</th><th>Ergebnis</th></tr></thead>
                <tbody>
                <?php foreach ($check['results'] as $result): ?>
                    <tr>
                        <td><code><?= e((string)$result['postal_code']) ?></code></td>
                        <td><?= $result['status'] ?: '—' ?></td>
                        <td><?= $result['cities'] ?></td>
                        <td><?= $result['streets'] ?></td>
                        <td><?= $result['duration_ms'] ?> ms</td>
                        <td><?php if ($result['ok']): ?><span class="text-success"><i class="bi bi-check-circle-fill me-1"></i>OK</span><?php else: ?><span class="text-danger"><i class="bi bi-x-circle-fill me-1"></i><?= e($result['detail']) ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="form-section">
    <div class="row align-items-center g-4">
        <div class="col-lg-7">
            <h2 class="h5 mb-1">Externer Playwright-Runner</h2>
            <p class="text-muted small">Der eigenständige ct-runner prüft Gastadressformular und Mitglieder-Login und meldet den letzten Gesamtreport an diesen Endpunkt.</p>
            <?php if ($browserCheck !== null && isset($browserCheck['results']) && is_array($browserCheck['results'])): ?>
                <div class="alert <?= $browserCheck['ok'] ? 'alert-success' : 'alert-danger' ?> mb-3">
                    <i class="bi <?= $browserCheck['ok'] ? 'bi-check-circle-fill' : 'bi-x-circle-fill' ?> me-2"></i>
                    <?= $browserCheck['ok'] ? 'Alle externen Tests erfolgreich.' : 'Mindestens ein externer Test ist fehlgeschlagen.' ?>
                    <span class="text-nowrap">(<?= (int)$browserCheck['passed'] ?>/<?= (int)$browserCheck['total_tests'] ?> bestanden, <?= (int)$browserCheck['duration_ms'] ?> ms)</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Test</th><th>Status</th><th>Dauer</th><th>Fehler</th></tr></thead>
                        <tbody>
                        <?php foreach ($browserCheck['results'] as $result): ?>
                            <tr>
                                <td><?= e((string)($result['name'] ?? '')) ?></td>
                                <td><?php if (($result['status'] ?? '') === 'pass'): ?><span class="text-success"><i class="bi bi-check-circle-fill me-1"></i>OK</span><?php else: ?><span class="text-danger"><i class="bi bi-x-circle-fill me-1"></i>Fehler</span><?php endif; ?></td>
                                <td><?= (int)($result['duration_ms'] ?? 0) ?> ms</td>
                                <td class="small text-danger"><?= e((string)($result['error'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($screenshotGroups !== []): ?>
                    <h3 class="h6 mt-4 mb-3">Screenshots nach Testfall</h3>
                    <?php foreach ($screenshotGroups as $testName => $screenshots): ?>
                        <section class="border-top pt-3 mt-3">
                            <h4 class="ct-screenshot-group-header mb-3"><?= e($testName) ?></h4>
                            <div class="row g-3">
                                <?php foreach ($screenshots as $screenshot): ?>
                                    <?php $screenshotUrl = 'ct.php?action=screenshot&amp;file=' . rawurlencode((string)($screenshot['file'] ?? '')); ?>
                                    <div class="col-sm-6 col-lg-4">
                                        <button type="button" class="btn p-0 border-0 w-100 text-start" data-bs-toggle="modal" data-bs-target="#ctScreenshotModal" data-ct-image="<?= $screenshotUrl ?>" data-ct-title="<?= e((string)($screenshot['name'] ?? 'Screenshot')) ?>">
                                            <img class="ct-screenshot-thumb img-fluid border rounded w-100" src="<?= $screenshotUrl ?>" alt="<?= e((string)($screenshot['name'] ?? 'Screenshot')) ?>">
                                        </button>
                                        <div class="small text-muted mt-1"><?= e((string)($screenshot['name'] ?? 'Screenshot')) ?></div>
                                        <div class="small text-muted">Datei: <?= e(ctScreenshotDate($screenshot)) ?></div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php elseif ($browserCheck !== null && $browserCheck['ok']): ?>
                <div class="alert alert-success mb-0"><i class="bi bi-check-circle-fill me-2"></i>Formularcheck erfolgreich: PLZ <code><?= e((string)$browserCheck['postal_code']) ?></code>, Dauer <?= (int)$browserCheck['duration_ms'] ?> ms.</div>
            <?php elseif ($browserCheck !== null): ?>
                <div class="alert alert-danger mb-0"><i class="bi bi-x-circle-fill me-2"></i>Formularcheck fehlgeschlagen: <?= e((string)$browserCheck['detail']) ?></div>
            <?php else: ?>
                <div class="alert alert-secondary mb-0">Noch kein Report vom externen Runner empfangen.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
<div class="modal fade" id="ctScreenshotModal" tabindex="-1" aria-labelledby="ctScreenshotModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-6" id="ctScreenshotModalLabel">Screenshot</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
            </div>
            <div class="modal-body text-center bg-light">
                <img id="ctScreenshotModalImage" class="ct-screenshot-modal-image img-fluid" src="" alt="">
            </div>
        </div>
    </div>
</div>
<script>
const CT_CSRF = <?= json_encode(csrfToken()) ?>;

async function ctRefreshEvents() {
    try {
        const response = await fetch('ct.php?action=events', {cache: 'no-store'});
        if (!response.ok) return;
        const data = await response.json();
        if (!Array.isArray(data.active)) return;
        const events = data.active.sort((first, second) => second.last_seen.localeCompare(first.last_seen));
        const body = document.getElementById('ctEventsBody');
        body.replaceChildren();
        for (const event of events) {
            const row = document.createElement('tr');
            for (const [index, value] of [event.source, event.key, event.message, event.http_code ?? '–', event.last_seen, event.count].entries()) {
                const cell = document.createElement('td');
                cell.textContent = String(value ?? '');
                if (index === 2) cell.className = 'text-danger text-break';
                row.append(cell);
            }
            const actionCell = document.createElement('td');
            actionCell.className = 'text-end';
            const resolveButton = document.createElement('button');
            resolveButton.type = 'button';
            resolveButton.className = 'btn btn-sm btn-outline-success text-nowrap';
            resolveButton.dataset.ctResolve = '';
            resolveButton.dataset.source = String(event.source ?? '');
            resolveButton.dataset.key = String(event.key ?? '');
            resolveButton.innerHTML = '<i class="bi bi-check2 me-1"></i>erledigt';
            actionCell.append(resolveButton);
            row.append(actionCell);
            body.append(row);
        }
        const count = document.getElementById('ctEventsCount');
        count.textContent = `${events.length} aktive Fehler`;
        count.classList.toggle('text-bg-danger', events.length > 0);
        count.classList.toggle('text-bg-success', events.length === 0);
        document.getElementById('ctEventsEmpty').hidden = events.length > 0;
        document.getElementById('ctEventsTable').hidden = events.length === 0;
        const warning = document.getElementById('ct-critical-banner');
        if (warning) warning.hidden = events.length === 0;
    } catch (_) {
        // Keep the last visible state if the poll fails.
    }
}
document.getElementById('ctEventsBody')?.addEventListener('click', async event => {
    const button = event.target.closest('[data-ct-resolve]');
    if (!button || button.disabled) return;
    button.disabled = true;
    try {
        const body = new URLSearchParams({
            csrf_token: CT_CSRF,
            source: button.dataset.source || '',
            key: button.dataset.key || ''
        });
        const response = await fetch('ct.php?action=resolve_event', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
            body
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Meldung konnte nicht erledigt werden.');
        await ctRefreshEvents();
    } catch (error) {
        button.disabled = false;
        window.alert(error instanceof Error ? error.message : 'Meldung konnte nicht erledigt werden.');
    }
});
setInterval(ctRefreshEvents, 5000);
document.getElementById('ctScreenshotModal')?.addEventListener('show.bs.modal', event => {
    const trigger = event.relatedTarget;
    const image = document.getElementById('ctScreenshotModalImage');
    const title = document.getElementById('ctScreenshotModalLabel');
    if (!trigger || !image || !title) return;
    image.src = trigger.dataset.ctImage || '';
    image.alt = trigger.dataset.ctTitle || 'Screenshot';
    title.textContent = image.alt;
});
</script>
<?php layoutEnd(); ?>
