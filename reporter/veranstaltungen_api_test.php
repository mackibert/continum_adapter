<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
requireModule('veranstaltungen');

if (!isAdmin()) {
    http_response_code(403);
    exit('Nur Administratoren dürfen die API-Diagnose verwenden.');
}

function evtApiRequest(string $baseUrl, string $path, array $query = []): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'duration_ms' => 0, 'error' => 'PHP-cURL ist nicht verfügbar.', 'body' => '', 'data' => null];
    }

    $url = rtrim($baseUrl, '/') . $path;
    if ($query !== []) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'DHS-Admin-Backend Event API Diagnose',
    ]);
    $started = microtime(true);
    $body = curl_exec($curl);
    $duration = (int)round((microtime(true) - $started) * 1000);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = $body === false ? curl_error($curl) : '';
    curl_close($curl);

    $raw = is_string($body) ? $body : '';
    $data = json_decode($raw, true);
    return ['url' => $url, 'status' => $status, 'duration_ms' => $duration, 'error' => $error, 'body' => $raw,
        'data' => json_last_error() === JSON_ERROR_NONE ? $data : null];
}

  function evtApiRows(mixed $data): ?array
{
    if (!is_array($data) || !array_is_list($data)) return null;
    return array_values(array_filter($data, 'is_array'));
}

function evtApiIdentity(array $row): string
{
    $eventId = trim((string)($row['event_id'] ?? ''));
    if ($eventId !== '') return 'event:' . $eventId;
    return 'fallback:' . hash('sha256', implode("\0", [
        (string)($row['name'] ?? ''), (string)($row['date_intern'] ?? ''),
        (string)($row['zipcode'] ?? ''), (string)($row['city'] ?? ''),
    ]));
}

function evtApiDate(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!d.m.Y', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return null;
    return $date;
}

$baseUrl = trim(env('EVENT_API_BASE_URL', 'http://app01-live:8082'));
$baseParts = parse_url($baseUrl);
$baseError = '';
if (!is_array($baseParts) || strtolower((string)($baseParts['scheme'] ?? '')) !== 'http'
    || empty($baseParts['host']) || isset($baseParts['user']) || isset($baseParts['pass'])
    || isset($baseParts['query']) || isset($baseParts['fragment'])) {
    $baseError = 'EVENT_API_BASE_URL muss eine HTTPS-Basis-URL ohne Zugangsdaten, Query oder Fragment sein.';
}

$input = [
    'location' => trim((string)($_POST['location'] ?? '60311')),
    'von' => trim((string)($_POST['von'] ?? date('d.m.Y'))),
    'bis' => trim((string)($_POST['bis'] ?? date('d.m.Y', strtotime('+1 year')))),
    'umkreis' => trim((string)($_POST['umkreis'] ?? '45')),
    'ort' => trim((string)($_POST['ort'] ?? '')),
];
$results = null;
$filteredRows = null;
$missingRows = [];
$diagnostics = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(400);
        $baseError = 'Ungültiger CSRF-Token. Bitte Seite neu laden.';
    } elseif ($baseError === '') {
        $fromDate = evtApiDate($input['von']);
        $toDate = evtApiDate($input['bis']);
        if ($input['location'] === '' || !$fromDate || !$toDate || $fromDate > $toDate
            || !preg_match('/^\d{1,4}$/D', $input['umkreis'])) {
            $baseError = 'Bitte Ort/PLZ, gültige Datumswerte im Format TT.MM.JJJJ und einen numerischen Umkreis angeben.';
        } else {
            $results = [
                'all' => evtApiRequest($baseUrl, '/event/all'),
                'filtered' => evtApiRequest($baseUrl, '/event', [
                    'location' => $input['location'], 'von' => $input['von'],
                    'bis' => $input['bis'], 'umkreis' => $input['umkreis'],
                ]),
            ];
            if ($input['ort'] !== '') $results['plz'] = evtApiRequest($baseUrl, '/event/plz', ['ort' => $input['ort']]);

            $allRows = evtApiRows($results['all']['data']);
            $filteredRows = evtApiRows($results['filtered']['data']);
            if ($allRows !== null && $filteredRows !== null) {
              $returned = [];
              foreach ($filteredRows as $row) {
                $identity = evtApiIdentity($row);
                $returned[$identity] = ($returned[$identity] ?? 0) + 1;
              }
              foreach ($allRows as $row) {
                $identity = evtApiIdentity($row);
                if (($returned[$identity] ?? 0) > 0) {
                  $returned[$identity]--;
                } else {
                  $missingRows[] = $row;
                }
              }
                $diagnostics[] = count($allRows) . ' Veranstaltungen in /event/all, ' . count($filteredRows) . ' in /event.';
                $diagnostics[] = count($missingRows) . ' Referenzdatensätze fehlen in der gefilterten Antwort.';

                foreach ($missingRows as $row) {
                    $dateValue = trim((string)($row['date_intern'] ?? ''));
                    if ($dateValue === '' || $dateValue === '0000-00-00') {
                        $diagnostics[] = 'Mindestens ein fehlender Datensatz hat kein date_intern; der JPQL-Datumsvergleich schließt NULL-Werte aus.';
                        break;
                    }
                }
                foreach ($missingRows as $row) {
                    $eventDate = strtotime((string)($row['date_intern'] ?? ''));
                    if ($eventDate !== false && ($eventDate < $fromDate->getTimestamp() || $eventDate > $toDate->setTime(23, 59, 59)->getTimestamp())) {
                        $diagnostics[] = 'Mindestens ein fehlender Datensatz liegt außerhalb des abgefragten Datumsbereichs.';
                        break;
                    }
                }
                foreach ($missingRows as $row) {
                    if (strcasecmp(trim((string)($row['city'] ?? '')), $input['location']) === 0) {
                        $diagnostics[] = 'Ein fehlender Datensatz hat genau diesen Stadtnamen. Im Java-Controller werden die Treffer aus filterByCity() nicht in die finale Ergebnisliste übernommen.';
                        break;
                    }
                }
                if (strlen($input['location']) >= 5) {
                    $diagnostics[] = 'Bei Eingaben ab 5 Zeichen wird die exakte Suche verwendet; der Umkreis ist im Controller fest auf 45 km gesetzt und wird nicht aus dem Parameter umkreis gelesen.';
                }
            } else {
                $diagnostics[] = 'Mindestens eine Event-Antwort ist keine JSON-Liste; HTTP-Status und Rohantwort prüfen.';
            }
        }
    }
}

layoutStart('Event-API-Diagnose', 'veranstaltungen_api_test', 'mitglieder');
?>
<style>
  .evt-api-kpi { border-left: 3px solid var(--bs-primary); padding-left: .8rem; }
  .evt-api-raw { max-height: 28rem; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; }
  .evt-api-table td { vertical-align: top; }
  .evt-api-table td:nth-child(1) { white-space: nowrap; }
</style>

<nav aria-label="breadcrumb" class="mb-3">
  <ol class="breadcrumb">
    <li class="breadcrumb-item"><a href="veranstaltungen.php">Veranstaltungen</a></li>
    <li class="breadcrumb-item active">Event-API-Diagnose</li>
  </ol>
</nav>
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-bug me-2"></i>Spring-Boot-Event-API</h4>
  <span class="badge text-bg-light border">Admin-Diagnose</span>
</div>

<?php if ($baseError !== ''): ?>
  <div class="alert alert-danger" role="alert"><?= e($baseError) ?></div>
<?php endif; ?>

<form method="post" class="border rounded p-3 mb-4 bg-body">
  <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
  <div class="small text-muted mb-3">API-Basis: <code><?= e($baseUrl) ?></code> · konfigurierbar über <code>EVENT_API_BASE_URL</code></div>
  <div class="row g-3 align-items-end">
    <div class="col-sm-6 col-lg-3">
      <label class="form-label" for="evt-location">Ort oder PLZ für /event</label>
      <input class="form-control" id="evt-location" name="location" value="<?= e($input['location']) ?>" required>
    </div>
    <div class="col-sm-6 col-lg-2">
      <label class="form-label" for="evt-von">Von (TT.MM.JJJJ)</label>
      <input class="form-control" id="evt-von" name="von" value="<?= e($input['von']) ?>" required>
    </div>
    <div class="col-sm-6 col-lg-2">
      <label class="form-label" for="evt-bis">Bis (TT.MM.JJJJ)</label>
      <input class="form-control" id="evt-bis" name="bis" value="<?= e($input['bis']) ?>" required>
    </div>
    <div class="col-sm-6 col-lg-1">
      <label class="form-label" for="evt-umkreis">Umkreis</label>
      <input class="form-control" id="evt-umkreis" name="umkreis" inputmode="numeric" value="<?= e($input['umkreis']) ?>" required>
    </div>
    <div class="col-sm-6 col-lg-2">
      <label class="form-label" for="evt-ort">Ort für /event/plz</label>
      <input class="form-control" id="evt-ort" name="ort" value="<?= e($input['ort']) ?>" placeholder="Optional">
    </div>
    <div class="col-sm-6 col-lg-2">
      <button class="btn btn-primary w-100" type="submit"><i class="bi bi-play-fill me-1"></i>Abfragen</button>
    </div>
  </div>
</form>

<?php if (is_array($results)): ?>
  <?php $labels = ['all' => '/event/all', 'filtered' => '/event', 'plz' => '/event/plz']; ?>
  <?php if ($diagnostics !== []): ?>
    <div class="alert alert-info">
      <div class="fw-semibold mb-1">Vergleich und Hinweise</div>
      <ul class="mb-0"><?php foreach ($diagnostics as $message): ?><li><?= e($message) ?></li><?php endforeach; ?></ul>
      <div class="small mt-2">HTTP 208 bei /event ist laut Controller ein regulärer Umkreis-Treffer, kein Transportfehler.</div>
    </div>
  <?php endif; ?>

  <div class="row g-3 mb-4">
    <?php foreach ($results as $key => $result):
      $rows = evtApiRows($result['data']);
    ?>
      <div class="col-md-4">
        <div class="evt-api-kpi">
          <div class="small text-muted"><?= e($labels[$key]) ?></div>
          <div class="fs-5 fw-semibold">HTTP <?= (int)$result['status'] ?></div>
          <div class="small"><?= $rows !== null ? count($rows) . ' Datensätze' : ($result['data'] !== null ? 'JSON, keine Liste' : 'Antwort nicht als JSON erkannt') ?> · <?= (int)$result['duration_ms'] ?> ms</div>
          <?php if ($result['error'] !== ''): ?><div class="small text-danger"><?= e($result['error']) ?></div><?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <?php if ($filteredRows !== null && $filteredRows !== []): ?>
    <h5 class="mb-2">Veranstaltungen für die Suche</h5>
    <div class="table-responsive mb-4">
      <table class="table table-sm table-striped evt-api-table">
        <thead><tr><th>Event-ID</th><th>Datum</th><th>Ort</th><th>clean / Frame</th><th>Titel</th></tr></thead>
        <tbody><?php foreach ($filteredRows as $row): ?>
          <tr>
            <td><?= e((string)($row['event_id'] ?? '—')) ?></td>
            <td><?= e((string)($row['date_intern'] ?? '—')) ?><br><span class="text-muted small"><?= e((string)($row['date_extern'] ?? '')) ?></span></td>
            <td><?= e(trim((string)($row['zipcode'] ?? '') . ' ' . (string)($row['city'] ?? ''))) ?><br><span class="text-muted small"><?= e((string)($row['location'] ?? '')) ?></span></td>
            <td><?= e((string)($row['clean'] ?? '')) ?><br><span class="text-muted small"><?= e((string)($row['frame'] ?? '')) ?></span></td>
            <td><?= e((string)($row['name'] ?? ($row['thema'] ?? ''))) ?></td>
          </tr>
        <?php endforeach; ?></tbody>
      </table>
    </div>
  <?php endif; ?>

  <?php if ($missingRows !== []): ?>
    <details class="mb-4">
      <summary class="btn btn-outline-secondary btn-sm mb-2">In /event/all, aber nicht in /event · <?= count($missingRows) ?> Veranstaltungen (auf-/zuklappen)</summary>
      <div class="table-responsive">
        <table class="table table-sm table-striped evt-api-table">
          <thead><tr><th>Event-ID</th><th>Datum</th><th>Ort</th><th>clean / Frame</th><th>Titel</th></tr></thead>
          <tbody><?php foreach ($missingRows as $row): ?>
            <tr>
              <td><?= e((string)($row['event_id'] ?? '—')) ?></td>
              <td><?= e((string)($row['date_intern'] ?? '—')) ?><br><span class="text-muted small"><?= e((string)($row['date_extern'] ?? '')) ?></span></td>
              <td><?= e(trim((string)($row['zipcode'] ?? '') . ' ' . (string)($row['city'] ?? ''))) ?><br><span class="text-muted small"><?= e((string)($row['location'] ?? '')) ?></span></td>
              <td><?= e((string)($row['clean'] ?? '')) ?><br><span class="text-muted small"><?= e((string)($row['frame'] ?? '')) ?></span></td>
              <td><?= e((string)($row['name'] ?? ($row['thema'] ?? ''))) ?></td>
            </tr>
          <?php endforeach; ?></tbody>
        </table>
      </div>
    </details>
  <?php endif; ?>

  <?php foreach ($results as $key => $result): ?>
    <details class="mb-3">
      <summary class="fw-semibold"><?= e($labels[$key]) ?> · Anfrage / Rohantwort</summary>
      <div class="small text-muted mt-2"><code><?= e($result['url']) ?></code></div>
      <pre class="evt-api-raw border rounded p-3 mt-2 small"><?= e($result['body'] !== '' ? $result['body'] : ($result['error'] ?: '(leere Antwort)')) ?></pre>
    </details>
  <?php endforeach; ?>
<?php endif; ?>
<?php
layoutEnd();