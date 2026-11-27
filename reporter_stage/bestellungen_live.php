<?php
require_once __DIR__ . '/config.php';
requireModule('bestellungen');
require_once __DIR__ . '/lib/orders_live.php';

header('Cache-Control: no-store');
$periods = ['day' => 'Heute', 'week' => 'Diese Woche', 'month' => 'Dieser Monat', 'year' => 'Dieses Jahr'];
if (isset($_GET['feed'])) {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $feed = $_GET['feed'];
    $period = $_GET['period'] ?? 'day';
    if (!in_array($feed, ['ranking', 'orders', 'transmits'], true)
        || !is_string($period) || !isset($periods[$period])) {
        http_response_code(400);
        echo '{"error":"Ungültige Abfrage."}';
        exit;
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    try {
        $data = match ($feed) {
            'ranking' => ordersLiveRanking(getDb(), $period, $now),
            'orders' => ['items' => ordersLiveRecent(getDb())],
            'transmits' => ['items' => ordersLiveTransmits(trim(env('ORDER_LIVE_TRANSMIT_LOG'))
                ?: '/data/app/vhosts/adapter/_/topics/transmit.log')],
        };
        echo json_encode($data + ['updated' => $now->format('H:i:s')],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (RuntimeException $error) {
        error_log('Bestellungen Live (' . $feed . '): ' . $error->getMessage());
        http_response_code(503);
        $message = $feed === 'transmits'
            ? $error->getMessage() : 'Bestelldaten sind vorübergehend nicht verfügbar.';
        echo json_encode(['error' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

require_once __DIR__ . '/layout.php';
layoutStart('Bestellungen · Live-Übersicht', 'bestellungen_live', 'bestellungen');
?>
<style>
    .orders-live-scroll { max-height: 60vh; overflow: auto; overflow-wrap: anywhere; }
    .orders-live-scroll thead { position: sticky; top: 0; z-index: 1; }
</style>
<div class="row g-3">
    <section class="col-lg-6" aria-labelledby="live-ranking-title">
        <div class="card">
            <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
                <h2 class="h6 mb-0" id="live-ranking-title">Bestellte Artikel</h2>
                <select id="live-period" class="form-select form-select-sm w-auto" aria-label="Zeitraum">
                    <?php foreach ($periods as $value => $label): ?>
                    <option value="<?= e($value) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div id="live-ranking-status" class="small text-muted px-3 py-2" role="status">Lade Rangliste …</div>
            <div class="orders-live-scroll">
                <table class="table table-sm table-striped align-middle mb-0">
                    <thead class="table-light"><tr><th scope="col">Artikel</th><th scope="col">ID</th><th scope="col" class="text-end">Stück</th></tr></thead>
                    <tbody id="live-ranking"></tbody>
                </table>
            </div>
        </div>
    </section>
    <section class="col-lg-6" aria-labelledby="live-stream-title">
        <div class="card">
            <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
                <h2 class="h6 mb-0" id="live-stream-title">Live-Stream</h2>
                <select id="live-source" class="form-select form-select-sm w-auto" aria-label="Stream-Datenquelle">
                    <option value="orders">Neue Bestellungen</option>
                    <option value="transmits">BC-Sendeversuche</option>
                </select>
            </div>
            <div id="live-stream-status" class="small text-muted px-3 py-2" role="status">Lade Stream …</div>
            <ul id="live-stream" class="orders-live-scroll list-group list-group-flush"></ul>
        </div>
    </section>
</div>
<noscript><p class="text-muted mt-3">Für die automatische Aktualisierung muss JavaScript aktiviert sein.</p></noscript>
<script src="assets/orders_live.js" defer></script>
<?php layoutEnd();
