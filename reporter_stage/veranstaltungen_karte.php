<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
$embedMode = ($_GET['embed'] ?? '') === 'management';
if ($embedMode) {
    requireLogin();
    if (!hasModule('veranstaltungen') && !hasModule('management')) { http_response_code(403); exit('Zugriff verweigert.'); }
} else {
    requireModule('veranstaltungen');
}

// ── Server-side geocode cache (geocache.json) ──────────────────────────────────
define('GEOCACHE_FILE', __DIR__ . '/geocache.json');

function geoRead(): array {
    if (!file_exists(GEOCACHE_FILE)) return [];
    $raw = @file_get_contents(GEOCACHE_FILE);
    return $raw ? (json_decode($raw, true) ?? []) : [];
}

function geoWrite(array $cache): void {
    file_put_contents(
        GEOCACHE_FILE,
        json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
        LOCK_EX
    );
}

function geoEnsurePlacesTable(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS dhs_event_places (
        postcode VARCHAR(20) NOT NULL PRIMARY KEY,
        city VARCHAR(150) NOT NULL,
        latitude DECIMAL(10,7) NOT NULL,
        longitude DECIMAL(10,7) NOT NULL,
        INDEX city_name(city)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function geoPostalKey(string $postcode): string {
    $postcode = trim($postcode);
    return preg_match('/^\\d{5}$/D', $postcode) ? $postcode : '';
}

function geoPostalLookup(string $city, string $postcode): ?array {
    $ctx = stream_context_create(['http' => [
        'header' => "User-Agent: DHS-Admin-Backend/1.0\r\nAccept-Language: de,en\r\n",
        'timeout' => 8,
    ]]);
    $url = 'https://nominatim.openstreetmap.org/search?format=json&limit=1&postalcode='
        . urlencode($postcode) . ($city !== '' ? '&city=' . urlencode($city) : '') . '&country=Deutschland';
    $response = @file_get_contents($url, false, $ctx);
    $data = $response !== false ? json_decode($response, true) : null;
    if (is_array($data) && isset($data[0]['lat'], $data[0]['lon'])) {
        return ['lat' => (float)$data[0]['lat'], 'lng' => (float)$data[0]['lon']];
    }
    return null;
}

function geoResolve(PDO $db, string $query, string $street, string $city, string $postcode): ?array {
    $postalcode = geoPostalKey($postcode);
    if ($postalcode !== '') {
        $stmt = $db->prepare('SELECT latitude,longitude FROM dhs_event_places WHERE postcode=? LIMIT 1');
        $stmt->execute([$postalcode]);
        $stored = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($stored) return ['lat' => (float)$stored['latitude'], 'lng' => (float)$stored['longitude']];

        $coords = geoPostalLookup($city, $postalcode);
        if ($coords !== null) {
            $save = $db->prepare('INSERT INTO dhs_event_places (postcode,city,latitude,longitude) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE city=VALUES(city),latitude=VALUES(latitude),longitude=VALUES(longitude)');
            $save->execute([$postalcode, mb_substr($city, 0, 150), $coords['lat'], $coords['lng']]);
        }
        return $coords;
    }

    $cache = geoRead();
    if (array_key_exists($query, $cache)) return $cache[$query];
    $coords = nominatimLookup($query, $street, $city, $postcode);
    $cache[$query] = $coords;
    geoWrite($cache);
    return $coords;
}

/** Structured Nominatim search first, free-text fallback. Returns {lat,lng} or null. */
function nominatimLookup(string $q, string $street, string $city, string $zip): ?array {
    $ctx = stream_context_create(['http' => [
        'header'  => "User-Agent: DHS-Admin-Backend/1.0\r\nAccept-Language: de,en\r\n",
        'timeout' => 8,
    ]]);
    if ($street !== '' && ($city !== '' || $zip !== '')) {
        $url = 'https://nominatim.openstreetmap.org/search?format=json&addressdetails=1&limit=1'
             . '&street='  . urlencode($street)
             . ($zip  ? '&postalcode=' . urlencode($zip)  : '')
             . ($city ? '&city='       . urlencode($city) : '')
             . ($street ? '&street='       . urlencode($street) : '')
             . '&country=Deutschland';
        $resp = @file_get_contents($url, false, $ctx);
        $data = $resp !== false ? json_decode($resp, true) : null;
        if ($data && count($data) > 0) {
            $coarse = ['city','town','village','municipality','administrative','county','state','country'];
            if (!in_array($data[0]['type'] ?? '', $coarse, true)) {
                return ['lat' => (float)$data[0]['lat'], 'lng' => (float)$data[0]['lon']];
            }
        }
        sleep(1); // Nominatim rate limit before second call
    }
    if ($q !== '') {
        $url = 'https://nominatim.openstreetmap.org/search?format=json&limit=1&q=' . urlencode($q);
        $resp = @file_get_contents($url, false, $ctx);
        $data = $resp !== false ? json_decode($resp, true) : null;
        if ($data && count($data) > 0) {
            return ['lat' => (float)$data[0]['lat'], 'lng' => (float)$data[0]['lon']];
        }
    }
    return null;
}

// ── AJAX: clear geocache (admin only) ─────────────────────────────────────────
if (($_GET['action'] ?? '') === 'clear_cache') {
    requireLogin();
    if (file_exists(GEOCACHE_FILE)) unlink(GEOCACHE_FILE);
    echo json_encode(['ok' => true, 'postal_cache_preserved' => true]);
    exit;
}

// ── AJAX: geocode a single address ─────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'geocode') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    if ($q === '') { echo 'null'; exit; }
    $db = getDb();
    geoEnsurePlacesTable($db);
    $result = geoResolve($db, $q, trim($_GET['street'] ?? ''), trim($_GET['city'] ?? ''), trim($_GET['zip'] ?? ''));
    echo json_encode($result);
    exit;
}

// ── Fetch all events ───────────────────────────────────────────────────────────
$db   = getDb();
geoEnsurePlacesTable($db);
$stmt = $db->query("SELECT * FROM `event` ORDER BY date_intern DESC LIMIT 2000");
$rows = $stmt->fetchAll();

// Distinct values for filter dropdowns
$types  = $db->query("SELECT DISTINCT topic FROM `event` WHERE topic IS NOT NULL AND topic != '' ORDER BY topic")->fetchAll(PDO::FETCH_COLUMN);
$frames = $db->query("SELECT DISTINCT frame FROM `event` WHERE frame IS NOT NULL AND frame != '' ORDER BY frame")->fetchAll(PDO::FETCH_COLUMN);

// ── Build JS event dataset + collect unique geocode queries ────────────────────
$cache      = geoRead();
$postalCache = [];
foreach ($db->query('SELECT postcode,latitude,longitude FROM dhs_event_places')->fetchAll(PDO::FETCH_ASSOC) as $place) {
    $postalCache[(string)$place['postcode']] = ['lat' => (float)$place['latitude'], 'lng' => (float)$place['longitude']];
}
$eventsJs   = [];
$pendingMap = []; // q → {q, str, city, zip} — deduplicated by cache key

/** Returns [combinedQuery, street, city, zip] for Nominatim. */
function buildGeoEntry(string $addr, string $city, string $zipcode): array {
    $postalKey = geoPostalKey($zipcode);
    if ($postalKey !== '') return ['PLZ:' . $postalKey, '', $city, $postalKey];
    $q = $addr;
    if ($q !== '' && $city !== '' && stripos($q, $city) === false) {
        $q .= ', ' . ($zipcode !== '' ? "$zipcode " : '') . $city;
    } elseif ($q === '' && $city !== '') {
        $q = ($zipcode !== '' ? "$zipcode " : '') . $city;
    }
    if ($q !== '' && stripos($q, 'deutschland') === false) {
        $q .= ', Deutschland';
    }
    return [trim($q), $addr, $city, $zipcode];
}

foreach ($rows as $r) {
    $city    = trim($r['city']    ?? '');
    $zipcode = trim($r['zipcode'] ?? '');
    $address = trim($r['address'] ?? '');

    $locs = [];
    for ($i = 1; $i <= 10; $i++) {
        $addr    = trim($r["address_$i"] ?? '');
        $speaker = trim($r["speaker_$i"] ?? '');
        $topic   = trim($r["topic_$i"]   ?? '');
        if ($addr === '' && $speaker === '' && $topic === '') continue;

        [$geoQ, $gStr, $gCity, $gZip] = buildGeoEntry($addr, $city, $zipcode);
        $postalKey = geoPostalKey($gZip);
        if ($postalKey !== '' && isset($postalCache[$postalKey])) $cache[$geoQ] = $postalCache[$postalKey];
        if ($geoQ !== '' && !array_key_exists($geoQ, $cache)) {
            $pendingMap[$geoQ] = ['q' => $geoQ, 'str' => $gStr, 'city' => $gCity, 'zip' => $gZip];
        }
        $locs[] = ['n' => $i, 'addr' => $addr, 'speaker' => $speaker, 'topic' => $topic, 'q' => $geoQ];
    }

    if (empty($locs) && ($city !== '' || $address !== '')) {
        $rawAddr = $address !== '' ? $address : $city;
        [$geoQ, $gStr, $gCity, $gZip] = buildGeoEntry($rawAddr, $city, $zipcode);
        $postalKey = geoPostalKey($gZip);
        if ($postalKey !== '' && isset($postalCache[$postalKey])) $cache[$geoQ] = $postalCache[$postalKey];
        if ($geoQ !== '' && !array_key_exists($geoQ, $cache)) {
            $pendingMap[$geoQ] = ['q' => $geoQ, 'str' => $gStr, 'city' => $gCity, 'zip' => $gZip];
        }
        $locs[] = ['n' => 0, 'addr' => $rawAddr, 'speaker' => '', 'topic' => '', 'q' => $geoQ];
    }

    $d       = trim($r['date_intern'] ?? '');
    $dateStr = ($d !== '' && $d !== '0000-00-00')
        ? date('d.m.Y', strtotime($d))
        : trim($r['date_extern'] ?? '');

    $eventsJs[] = [
        'id'        => (int)$r['id'],
        'name'      => $r['name']        ?? ($r['thema'] ?? ($r['topic'] ?? '')),
        'thema'     => $r['thema']       ?? '',
        'topic'     => $r['topic']       ?? '',
        'desc'      => $r['description'] ?? '',
        'type'      => $r['type']        ?? ($r['topic'] ?? ''),
        'frame'     => $r['frame']       ?? '',
        'city'      => $city,
        'zipcode'   => $zipcode,
        'address'   => $address,
        'location'  => $r['location']   ?? '',
        'date'      => $dateStr,
        'dateRaw'   => $d,
        'lead'      => $r['lead']        ?? ($r['leadx'] ?? ''),
        'leadx'     => $r['leadx']       ?? '',
        'organizer' => $r['organizer']   ?? '',
        'eventId'   => $r['event_id']    ?? '',
        'locs'      => $locs,
    ];
}

// Pre-resolved coords from cache (only entries relevant to current events)
$coordsJs = new stdClass();
foreach ($eventsJs as $ev) {
    foreach ($ev['locs'] as $loc) {
        $q = $loc['q'];
        if ($q !== '' && array_key_exists($q, $cache)) {
            $coordsJs->$q = $cache[$q]; // {lat,lng} or null
        }
    }
}

// ── Focus: pre-geocode a specific event so the map can zoom to it immediately ──
$focusJson = 'null';
if (isset($_GET['focus'])) {
    $focusId = (int)$_GET['focus'];
    foreach ($eventsJs as $ev) {
        if ($ev['id'] !== $focusId) continue;
        $loc = $ev['locs'][0] ?? null;
        if (!$loc || $loc['q'] === '') break;
        $q = $loc['q'];
        if (array_key_exists($q, $cache)) {
            $fc = $cache[$q]; // may be null (confirmed not found)
        } else {
            [$geoQ, $gStr, $gCity, $gZip] = buildGeoEntry($loc['addr'], $ev['city'], $ev['zipcode']);
            $fc = geoResolve($db, $geoQ, $gStr, $gCity, $gZip);
            $cache[$q] = $fc;
            if ($fc !== null) $coordsJs->$q = $fc; // make available to JS immediately
            unset($pendingMap[$q]);                 // already resolved, skip JS queue
            if (geoPostalKey($gZip) === '') geoWrite($cache);
        }
        if ($fc !== null) {
            $focusJson = json_encode(['lat' => $fc['lat'], 'lng' => $fc['lng'], 'id' => $focusId]);
        }
        break;
    }
}

$eventsJson  = json_encode($eventsJs,   JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$coordsJson  = json_encode($coordsJs,   JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$pendingJson = json_encode(array_values($pendingMap), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$typesJson   = json_encode($types,      JSON_UNESCAPED_UNICODE);
$framesJson  = json_encode($frames,     JSON_UNESCAPED_UNICODE);
$total       = count($rows);
$cachedAddresses = count($cache);
$cachedPostcodes = count($postalCache);

if ($embedMode) {
    header('X-Frame-Options: SAMEORIGIN');
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Veranstaltungskarte</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"></head><body class="map-embed">';
} else {
    layoutStart('Veranstaltungskarte', 'veranstaltungen_karte', 'veranstaltungen');
}
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
  #map-wrap {
    display: flex;
        height: <?= $embedMode ? '620px' : 'calc(100vh - 175px)' ?>;
    gap: 0;
    border: 1px solid #dee2e6;
    border-radius: 10px;
    overflow: hidden;
    background: #fff;
  }
  #search-panel {
    width: 270px;
    min-width: 240px;
    max-width: 270px;
    overflow-y: auto;
    border-right: 1px solid #dee2e6;
    padding: 1rem;
    background: #f8f9fa;
    flex-shrink: 0;
    scrollbar-width: thin;
    scrollbar-color: #c4c8cc #f8f9fa;
  }
  #search-panel::-webkit-scrollbar { width: 5px; }
  #search-panel::-webkit-scrollbar-thumb { background: #c4c8cc; border-radius: 4px; }
  #map { flex: 1; min-width: 0; }
  .filter-label {
    font-size: .72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .05em;
    color: #6c757d;
    margin-bottom: .2rem;
  }
  #result-stats { font-size: .82rem; line-height: 1.5; }
  #geo-progress { font-size: .72rem; color: #6c757d; margin-top: .35rem; min-height: 1.2em; }
  .leaflet-popup-content { min-width: 210px; max-width: 290px; font-size: .84rem; }
  .pop-title { font-weight: 700; font-size: .9rem; margin-bottom: .2rem; }
  .pop-meta  { font-size: .75rem; color: #6c757d; margin-bottom: .35rem; }
  .pop-badge {
    display: inline-block; padding: .1rem .35rem; border-radius: .2rem;
    font-size: .68rem; background: #e9ecef; color: #495057;
    margin-right: .2rem; margin-bottom: .2rem;
  }
  .pop-loc { font-size: .78rem; border-top: 1px solid #eee; padding-top: .35rem; margin-top: .35rem; }
  .pop-loc b { color: #c8001a; }
  @keyframes spin { to { transform: rotate(360deg); } }
  .spin { display: inline-block; animation: spin 1s linear infinite; }
    .map-embed { padding: .65rem; background:#fff; }
    .map-embed #map-wrap { height:600px; }
    @media(max-width:700px) { #search-panel { width:210px; min-width:190px; max-width:210px; padding:.65rem; } .map-embed #map-wrap { height:620px; } }
</style>

<div class="d-flex align-items-center justify-content-between mb-3">
  <h4 class="mb-0"><i class="bi bi-map me-2"></i>Veranstaltungskarte
    <span class="badge bg-secondary ms-2" style="font-size:.7rem;"><?= $total ?> Events</span>
    <span class="badge bg-success ms-1" style="font-size:.7rem;" title="Persistente PLZ-Koordinaten in der Datenbank"><?= $cachedPostcodes ?> PLZ gespeichert</span>
  </h4>
  <div class="d-flex gap-2">
        <button id="btn-clear-cache" class="btn btn-outline-warning btn-sm"
            title="Nur den alten Adresscache löschen. Persistente PLZ-Positionen bleiben erhalten.">
        <i class="bi bi-arrow-counterclockwise me-1"></i>Adresscache leeren (<?= $cachedAddresses ?>)
    </button>
    <a href="veranstaltungen.php" class="btn btn-outline-secondary btn-sm">
      <i class="bi bi-list-ul me-1"></i>Verwaltung
    </a>
  </div>
</div>

<div id="map-wrap">

  <!-- ── Filter-Panel ─────────────────────────────────────────────────────── -->
  <aside id="search-panel">
    <div class="fw-semibold mb-2" style="font-size:.85rem; color:#c8001a;">
      <i class="bi bi-funnel-fill me-1"></i>Filter
    </div>

    <div class="mb-2">
      <div class="filter-label">Freitext</div>
      <input id="f-text" type="search" class="form-control form-control-sm"
             placeholder="Name, Thema, Beschreibung …" autocomplete="off">
    </div>

    <div class="mb-2">
            <div class="filter-label">Veranstaltungsart</div>
      <select id="f-type" class="form-select form-select-sm">
        <option value="">Alle</option>
      </select>
    </div>

    <div class="mb-2">
      <div class="filter-label">Frame</div>
      <select id="f-frame" class="form-select form-select-sm">
        <option value="">Alle</option>
      </select>
    </div>

    <div class="mb-2">
      <div class="filter-label">Stadt / PLZ</div>
      <input id="f-city" type="search" class="form-control form-control-sm"
             placeholder="Berlin, 10115 …" autocomplete="off">
    </div>

    <div class="mb-2">
      <div class="filter-label">Ort / Adresse</div>
      <input id="f-addr" type="search" class="form-control form-control-sm"
             placeholder="Stadthalle, Hauptstr. …" autocomplete="off">
    </div>

    <div class="mb-2">
      <div class="filter-label">Lead</div>
      <input id="f-lead" type="search" class="form-control form-control-sm"
             placeholder="Name …" autocomplete="off">
    </div>

    <div class="mb-2">
      <div class="filter-label">Organisator</div>
      <input id="f-org" type="search" class="form-control form-control-sm"
             placeholder="Org …" autocomplete="off">
    </div>

    <div class="mb-2">
      <div class="filter-label">Referent</div>
      <input id="f-speaker" type="search" class="form-control form-control-sm"
             placeholder="Referentenname …" autocomplete="off">
    </div>

    <div class="mb-2">
      <div class="filter-label">Datum von</div>
      <input id="f-from" type="date" class="form-control form-control-sm">
    </div>

    <div class="mb-3">
      <div class="filter-label">Datum bis</div>
      <input id="f-to" type="date" class="form-control form-control-sm">
    </div>

    <button id="btn-reset" class="btn btn-outline-secondary btn-sm w-100 mb-3">
      <i class="bi bi-x-circle me-1"></i>Filter zurücksetzen
    </button>

    <hr class="my-2">

    <div id="result-stats" class="text-muted">
      <span id="stat-events">—</span> Veranstaltungen<br>
      <span id="stat-locs">—</span> Orte auf Karte
    </div>
    <div id="geo-progress"></div>
  </aside>

  <!-- ── Karte ─────────────────────────────────────────────────────────────── -->
  <div id="map"></div>

</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
// ── Data injected by PHP ───────────────────────────────────────────────────────
const EVENTS  = <?= $eventsJson ?>;
const TYPES   = <?= $typesJson ?>;
const FRAMES  = <?= $framesJson ?>;

// coords: pre-resolved from server cache. Key = geocode query string, value = {lat,lng} or null.
const coords  = <?= $coordsJson ?>;

// Addresses not yet in the server cache — need to be geocoded via PHP endpoint.
const PENDING = <?= $pendingJson ?>;

// If arriving via a city-link from the list, zoom straight to this event.
const FOCUS = <?= $focusJson ?>;

// ── Populate dropdowns ─────────────────────────────────────────────────────────
const selType  = document.getElementById('f-type');
const selFrame = document.getElementById('f-frame');
TYPES.forEach(t  => selType.add(new Option(t, t)));
FRAMES.forEach(f => selFrame.add(new Option(f, f)));

// ── Leaflet map ────────────────────────────────────────────────────────────────
const map = L.map('map', { preferCanvas: true }).setView([51.2, 10.4], 6);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '© <a href="https://openstreetmap.org/copyright">OpenStreetMap</a>',
    maxZoom: 19,
}).addTo(map);
const markerLayer = L.layerGroup().addTo(map);

function makeIcon(color) {
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 36" width="24" height="36">
        <path d="M12 0C5.4 0 0 5.4 0 12c0 9 12 24 12 24s12-15 12-24C24 5.4 18.6 0 12 0z"
              fill="${color}" stroke="#fff" stroke-width="1.5"/>
        <circle cx="12" cy="12" r="5" fill="#fff"/></svg>`;
    return L.divIcon({ html: svg, className: '', iconSize: [24,36], iconAnchor: [12,36], popupAnchor: [0,-36] });
}
const iconRed  = makeIcon('#c8001a');
const iconBlue = makeIcon('#0d6efd');
const iconGray = makeIcon('#6c757d');

// ── Server-side geocoding via PHP endpoint (sequential, Nominatim-safe) ─────────
// PENDING is [{q, str, city, zip}, …] — PHP uses structured Nominatim params for precision
let geoTotal = PENDING.length;
let geoDone  = 0;
let geoIdx   = 0;

function updateGeoProgress() {
    const el = document.getElementById('geo-progress');
    if (geoTotal === 0) { el.textContent = ''; return; }
    if (geoIdx < geoTotal) {
        el.innerHTML = `<i class="bi bi-arrow-repeat spin"></i> Geocodierung ${geoDone}/${geoTotal} …`;
    } else {
        el.textContent = `✓ ${geoDone} neue Adressen gespeichert`;
        setTimeout(() => { el.textContent = ''; }, 4000);
    }
}

function geocodeNext() {
    if (geoIdx >= PENDING.length) { updateGeoProgress(); return; }
    const item = PENDING[geoIdx++];
    // Pass structured components so PHP can use Nominatim's precise structured search
    let url = 'veranstaltungen_karte.php?action=geocode&q=' + encodeURIComponent(item.q);
    if (item.str)  url += '&street=' + encodeURIComponent(item.str);
    if (item.city) url += '&city='   + encodeURIComponent(item.city);
    if (item.zip)  url += '&zip='    + encodeURIComponent(item.zip);
    fetch(url)
        .then(r => r.json())
        .then(data => { coords[item.q] = data; })
        .catch(() => { coords[item.q] = null; })
        .finally(() => {
            geoDone++;
            updateGeoProgress();
            scheduleRender();
            // Respect Nominatim's public-service rate limit.
            setTimeout(geocodeNext, 1100);
        });
}

// ── Filtering ──────────────────────────────────────────────────────────────────
let filtered = [];

function readFilters() {
    return {
        text:    document.getElementById('f-text').value.trim().toLowerCase(),
        type:    document.getElementById('f-type').value,
        frame:   document.getElementById('f-frame').value,
        city:    document.getElementById('f-city').value.trim().toLowerCase(),
        addr:    document.getElementById('f-addr').value.trim().toLowerCase(),
        lead:    document.getElementById('f-lead').value.trim().toLowerCase(),
        org:     document.getElementById('f-org').value.trim().toLowerCase(),
        speaker: document.getElementById('f-speaker').value.trim().toLowerCase(),
        from:    document.getElementById('f-from').value,
        to:      document.getElementById('f-to').value,
    };
}

function applyFilters(fitMap) {
    const f = readFilters();
    filtered = EVENTS.filter(ev => {
        if (f.text && !['name','thema','topic','desc','eventId','location']
            .some(k => (ev[k] || '').toLowerCase().includes(f.text))) return false;
        if (f.type    && ev.type  !== f.type)  return false;
        if (f.frame   && ev.frame !== f.frame) return false;
        if (f.city    && !(ev.city.toLowerCase().includes(f.city) ||
                           ev.zipcode.toLowerCase().includes(f.city))) return false;
        if (f.lead    && ![(ev.lead||''),(ev.leadx||'')]
            .some(v => v.toLowerCase().includes(f.lead))) return false;
        if (f.org     && !(ev.organizer||'').toLowerCase().includes(f.org)) return false;
        if (f.from    && ev.dateRaw && ev.dateRaw < f.from) return false;
        if (f.to      && ev.dateRaw && ev.dateRaw > f.to)   return false;
        if (f.addr    && !ev.locs.some(l => (l.addr||'').toLowerCase().includes(f.addr))) return false;
        if (f.speaker && !ev.locs.some(l => (l.speaker||'').toLowerCase().includes(f.speaker))) return false;
        return true;
    });
    renderMarkers(fitMap);
    document.getElementById('stat-events').textContent = filtered.length;
}

// ── Marker rendering ───────────────────────────────────────────────────────────
let renderScheduled = false;
function scheduleRender() {
    if (renderScheduled) return;
    renderScheduled = true;
    requestAnimationFrame(() => { renderScheduled = false; renderMarkers(false); });
}

function esc(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;')
                          .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function popupHtml(ev, loc) {
    const badge = v => v ? `<span class="pop-badge">${esc(v)}</span>` : '';

    let html = `<div class="pop-title">${esc(ev.thema || ev.name || '(kein Titel)')}</div>`;
    if (ev.thema && ev.name) html += `<div class="pop-meta">${esc(ev.name)}</div>`;

    // Badges: date / type / frame / lead
    html += '<div style="margin-bottom:.3rem;">'
          + badge(ev.date) + badge(ev.type) + badge(ev.frame)
          + badge(ev.lead) + (ev.organizer ? badge('Org: '+ev.organizer) : '')
          + '</div>';

    // Full address block
    const addrParts = [
        ev.location,
        ev.address,
        [ev.zipcode, ev.city].filter(Boolean).join(' '),
    ].filter(Boolean);
    if (addrParts.length > 0) {
        html += `<div style="font-size:.78rem;margin-bottom:.35rem;">
            <i class="bi bi-geo-alt-fill me-1 text-danger" style="font-size:.7rem;"></i>
            ${addrParts.map(esc).join(' · ')}
        </div>`;
    }

    // Description
    if (ev.desc) {
        const short = ev.desc.length > 220 ? ev.desc.slice(0, 220).trimEnd() + ' …' : ev.desc;
        html += `<div style="font-size:.78rem;color:#444;margin-bottom:.35rem;border-top:1px solid #eee;padding-top:.35rem;">
            ${esc(short)}
        </div>`;
    }

    // Specific location slot (speaker / topic)
    if (loc.n > 0 && (loc.addr || loc.speaker || loc.topic)) {
        html += '<div class="pop-loc">';
        if (loc.addr)    html += `<b>Ort ${loc.n}:</b> ${esc(loc.addr)}<br>`;
        if (loc.speaker) html += `<i class="bi bi-person-fill me-1"></i>${esc(loc.speaker)}<br>`;
        if (loc.topic)   html += `<i class="bi bi-chat-left-text me-1"></i>${esc(loc.topic)}`;
        html += '</div>';
    }

    html += `<div style="margin-top:.5rem;">
        <a href="veranstaltungen.php?action=edit&id=${ev.id}"
           class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:.75rem;">
          <i class="bi bi-pencil me-1"></i>Bearbeiten
        </a></div>`;
    return html;
}

function renderMarkers(fitMap) {
    markerLayer.clearLayers();
    const bounds = [];
    let locCount = 0;

    for (const ev of filtered) {
        for (const loc of ev.locs) {
            if (!loc.q) continue;
            const c = coords[loc.q]; // {lat,lng} | null | undefined
            if (!c) continue;

            const icon = ev.locs.length === 1 ? iconRed : (loc.n <= 1 ? iconBlue : iconGray);
            L.marker([c.lat, c.lng], { icon })
             .bindPopup(popupHtml(ev, loc), { maxWidth: 300 })
             .addTo(markerLayer);
            bounds.push([c.lat, c.lng]);
            locCount++;
        }
    }

    if (fitMap && bounds.length > 0) {
        try { map.fitBounds(bounds, { padding: [30, 30], maxZoom: 13 }); } catch (_) {}
    }
    document.getElementById('stat-locs').textContent = locCount;
}

// ── Init ────────────────────────────────────────────────────────────────────────
applyFilters(FOCUS === null); // fit bounds only if no focus target
updateGeoProgress();
if (PENDING.length > 0) geocodeNext();

// Focus: zoom to the requested event and open its popup
if (FOCUS) {
    map.setView([FOCUS.lat, FOCUS.lng], 17);
    // Brief delay so markers are rendered before we search for the popup
    setTimeout(() => {
        markerLayer.eachLayer(m => {
            const ll = m.getLatLng();
            if (Math.abs(ll.lat - FOCUS.lat) < 0.00005 && Math.abs(ll.lng - FOCUS.lng) < 0.00005) {
                m.openPopup();
            }
        });
    }, 200);
}

// ── Cache-clear button ─────────────────────────────────────────────────────────
document.getElementById('btn-clear-cache').addEventListener('click', () => {
    if (!confirm('Alten Adresscache löschen? Dauerhafte PLZ-Positionen in der Datenbank bleiben erhalten.')) return;
    fetch('veranstaltungen_karte.php?action=clear_cache')
        .then(() => location.reload());
});

// ── Filter listeners ───────────────────────────────────────────────────────────
let debTimer;
const onInput = () => { clearTimeout(debTimer); debTimer = setTimeout(() => applyFilters(true), 300); };
['f-text','f-city','f-addr','f-lead','f-org','f-speaker'].forEach(id =>
    document.getElementById(id).addEventListener('input', onInput));
['f-type','f-frame','f-from','f-to'].forEach(id =>
    document.getElementById(id).addEventListener('change', () => applyFilters(true)));

document.getElementById('btn-reset').addEventListener('click', () => {
    ['f-text','f-city','f-addr','f-lead','f-org','f-speaker','f-from','f-to']
        .forEach(id => { document.getElementById(id).value = ''; });
    selType.selectedIndex = selFrame.selectedIndex = 0;
    applyFilters(true);
});
</script>
<?php if ($embedMode): ?></body></html><?php else: layoutEnd(); endif; ?>
