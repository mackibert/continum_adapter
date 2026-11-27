<?php
declare(strict_types=1);
/**
 * address_streets.php — Admin-UI für das deutsche PLZ/Orts/Straßen-Verzeichnis.
 *
 * Pflegt address_postal_codes / address_streets (siehe address_streets_data.php),
 * die Datenquelle für den öffentlichen Endpunkt address_streets_api.php, den
 * Drupal (oss_page2, Warenkorb-Adressfelder) künftig statt der alten externen
 * Tabellen PostCode/StreetCode nutzt.
 *
 * Primärquelle: Business Central, Entity-Set "Street Directories" — bereits
 * über bc_contacts.php nach bc_records synchronisiert. "Aus BC synchronisieren"
 * übernimmt diesen Bestand per Upsert in die normalisierten Tabellen (siehe
 * addrStreetsSyncFromBc()). Voraussetzung: mindestens ein BC-Vollabruf des
 * Entity-Sets unter bc_contacts.php?entity=streetdirectories.
 *
 * CSV-Import ist ein manueller Fallback, falls BC (noch) keine Daten liefert
 * (Header-Zeile erforderlich, „;" oder „,"):
 *   PLZ-Datei:     postal_code;city;district;federal_state   (district/federal_state optional)
 *   Straßen-Datei: postal_code;city;street
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/address_streets_data.php';

requireLogin();
requireModule('address_streets');

$db = getDb();
addrStreetsEnsureSchema($db);

$action = (string)($_GET['action'] ?? 'list');

function asrVerifyCsrf(): void
{
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiger Sicherheits-Token. Bitte Seite neu laden.');
        header('Location: address_streets.php');
        exit;
    }
}

/** Verschiebt eine hochgeladene CSV-Datei nach /tmp und liefert den Pfad (oder null bei Fehler). */
function asrStoreUpload(string $field): ?string
{
    if (!isset($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    $tmp = $_FILES[$field]['tmp_name'];
    return is_uploaded_file($tmp) ? $tmp : null;
}

// ── Sync aus Business Central (primäre Quelle) ─────────────────────────────
// Läuft als AJAX-Batch-Polling (siehe JS unten), NICHT als ein einzelner
// langer Request — ein voller Bestand kann sonst das Server-Timeout
// überschreiten und zu HTTP 503 führen, bevor PHP fertig ist.
if ($action === 'sync_from_bc_step') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']);
        exit;
    }
    @set_time_limit(60);
    try {
        $after = (string)($_POST['after'] ?? '');
        $res   = addrStreetsSyncFromBcBatch($db, $after, 2000);
        echo json_encode(['ok' => true] + $res, JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── Import: PLZ/Ort (manueller Fallback) ────────────────────────────────────
if ($action === 'import_postal_codes' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    asrVerifyCsrf();
    $file = asrStoreUpload('csv_postal_codes');
    if ($file === null) {
        setFlash('danger', 'Bitte eine CSV-Datei auswählen.');
    } else {
        try {
            if (!empty($_POST['replace_all'])) addrStreetsReplaceAll($db);
            $rows  = addrStreetsCsvRows($file, [
                'postal_code' => 'postal_code', 'plz' => 'postal_code',
                'city' => 'city', 'ort' => 'city',
                'district' => 'district', 'kreis' => 'district',
                'federal_state' => 'federal_state', 'bundesland' => 'federal_state',
            ]);
            $stats = addrStreetsImportPostalCodes($db, $rows);
            setFlash('success', sprintf(
                'PLZ-Import fertig: %d Zeilen, %d neu, %d aktualisiert, %d übersprungen.',
                $stats['total'], $stats['inserted'], $stats['updated'], $stats['skipped']
            ));
        } catch (\Throwable $e) {
            setFlash('danger', 'Import fehlgeschlagen: ' . $e->getMessage());
        }
    }
    header('Location: address_streets.php');
    exit;
}

// ── Import: Straßen ──────────────────────────────────────────────────────
if ($action === 'import_streets' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    asrVerifyCsrf();
    $file = asrStoreUpload('csv_streets');
    if ($file === null) {
        setFlash('danger', 'Bitte eine CSV-Datei auswählen.');
    } else {
        try {
            $rows  = addrStreetsCsvRows($file, [
                'postal_code' => 'postal_code', 'plz' => 'postal_code',
                'city' => 'city', 'ort' => 'city',
                'street' => 'street', 'strasse' => 'street', 'straße' => 'street',
            ]);
            $stats = addrStreetsImportStreets($db, $rows);
            setFlash('success', sprintf(
                'Straßen-Import fertig: %d Zeilen, %d neu, %d aktualisiert, %d übersprungen.',
                $stats['total'], $stats['inserted'], $stats['updated'], $stats['skipped']
            ));
        } catch (\Throwable $e) {
            setFlash('danger', 'Import fehlgeschlagen: ' . $e->getMessage());
        }
    }
    header('Location: address_streets.php');
    exit;
}

// ── AJAX: Testabfrage ────────────────────────────────────────────────────
if ($action === 'test_lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $plz  = addrStreetsNormalize((string)($_GET['plz'] ?? ''));
    $city = addrStreetsNormalize((string)($_GET['city'] ?? ''));
    if (!addrStreetsValidPlzDe($plz)) {
        echo json_encode(['ok' => false, 'message' => 'Ungültige PLZ']);
        exit;
    }
    echo json_encode([
        'ok'      => true,
        'cities'  => addrStreetsCitiesForPlz($db, $plz),
        'streets' => addrStreetsStreetsForPlz($db, $plz, $city),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Übersicht ────────────────────────────────────────────────────────────
$plzCount    = (int)$db->query("SELECT COUNT(*) FROM address_postal_codes WHERE country_code='DE'")->fetchColumn();
$streetCount = (int)$db->query("SELECT COUNT(*) FROM address_streets WHERE country_code='DE'")->fetchColumn();
$distinctPlz = (int)$db->query("SELECT COUNT(DISTINCT postal_code) FROM address_postal_codes WHERE country_code='DE'")->fetchColumn();

layoutStart('PLZ/Straßen-Verzeichnis', 'address_streets', 'address_streets');
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h5 class="mb-0"><i class="bi bi-signpost-2 me-2 text-danger"></i>PLZ/Orts/Straßen-Verzeichnis (DE)</h5>
        <small class="text-muted">Datenquelle für den Warenkorb der Herzstiftung-Seite (oss_page2)</small>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-md-4">
        <div class="card"><div class="card-body">
            <div class="text-muted small">Postleitzahlen (Zeilen)</div>
            <div class="fs-4 fw-bold"><?= number_format($plzCount, 0, ',', '.') ?></div>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card"><div class="card-body">
            <div class="text-muted small">Distinkte PLZ</div>
            <div class="fs-4 fw-bold"><?= number_format($distinctPlz, 0, ',', '.') ?></div>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card"><div class="card-body">
            <div class="text-muted small">Straßen</div>
            <div class="fs-4 fw-bold"><?= number_format($streetCount, 0, ',', '.') ?></div>
        </div></div>
    </div>
</div>

<?php if (isAdmin()): ?>
<div class="card mb-3">
    <div class="card-header"><i class="bi bi-cloud-arrow-down me-1"></i>Aus Business Central synchronisieren</div>
    <div class="card-body">
        <p class="small text-muted mb-2">
            Übernimmt den Bestand des BC-Entity-Sets „Street Directories" (<code>bc_records</code>,
            gepflegt über <a href="bc_contacts.php?entity=streetdirectories">bc_contacts.php?entity=streetdirectories</a>)
            per Upsert in die lokalen Tabellen. Voraussetzung: dort wurde mindestens einmal ein
            Vollabruf ausgeführt. Läuft in Batches im Hintergrund (kein einzelner langer Request).
        </p>
        <button type="button" id="asrSyncBtn" class="btn btn-primary btn-sm" onclick="asrSyncFromBc()">
            <i class="bi bi-arrow-repeat me-1"></i>Jetzt aus BC synchronisieren
        </button>
        <div id="asrSyncProgress" class="small text-muted mt-2"></div>
    </div>
</div>

<details class="mb-3">
    <summary class="text-muted small">Manueller CSV-Import (Fallback, falls BC keine Daten liefert)</summary>
<div class="row g-3 mt-1">
    <div class="col-md-6">
        <div class="card h-100"><div class="card-header">PLZ/Ort importieren</div>
            <div class="card-body">
                <form method="POST" action="address_streets.php?action=import_postal_codes" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <div class="mb-2">
                        <input type="file" name="csv_postal_codes" accept=".csv,text/csv" class="form-control form-control-sm" required>
                    </div>
                    <div class="form-check mb-2">
                        <input type="checkbox" class="form-check-input" name="replace_all" value="1" id="asrReplaceAll">
                        <label class="form-check-label small" for="asrReplaceAll">Bestand vorher komplett ersetzen (löscht PLZ + Straßen)</label>
                    </div>
                    <button class="btn btn-primary btn-sm"><i class="bi bi-upload me-1"></i>Importieren</button>
                    <div class="form-text">Spalten: <code>postal_code;city;district;federal_state</code> (district/federal_state optional)</div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100"><div class="card-header">Straßen importieren</div>
            <div class="card-body">
                <form method="POST" action="address_streets.php?action=import_streets" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <div class="mb-2">
                        <input type="file" name="csv_streets" accept=".csv,text/csv" class="form-control form-control-sm" required>
                    </div>
                    <button class="btn btn-primary btn-sm"><i class="bi bi-upload me-1"></i>Importieren</button>
                    <div class="form-text">Spalten: <code>postal_code;city;street</code></div>
                </form>
            </div>
        </div>
    </div>
</div>
</details>
<?php endif; ?>

<div class="card">
    <div class="card-header">Testabfrage</div>
    <div class="card-body">
        <div class="row g-2">
            <div class="col-md-3">
                <input type="text" id="asrTestPlz" class="form-control form-control-sm" placeholder="PLZ, z.B. 50667" maxlength="5">
            </div>
            <div class="col-md-3">
                <input type="text" id="asrTestCity" class="form-control form-control-sm" placeholder="Ort (optional, für Straßenfilter)">
            </div>
            <div class="col-md-3">
                <button class="btn btn-outline-primary btn-sm" onclick="asrTestLookup()"><i class="bi bi-search me-1"></i>Abfragen</button>
            </div>
        </div>
        <pre id="asrTestResult" class="mt-3 mb-0 small text-muted">Ergebnis erscheint hier…</pre>
    </div>
</div>

<script>
const ASR_CSRF = <?= json_encode(csrfToken()) ?>;

async function asrSyncFromBc() {
    const btn = document.getElementById('asrSyncBtn');
    const out = document.getElementById('asrSyncProgress');
    btn.disabled = true;
    let after = '';
    const totals = { processed: 0, postalTotal: 0, postalIns: 0, postalUpd: 0, streetTotal: 0, streetIns: 0, streetUpd: 0 };
    try {
        while (true) {
            const res = await fetch('address_streets.php?action=sync_from_bc_step', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'csrf_token=' + encodeURIComponent(ASR_CSRF) + '&after=' + encodeURIComponent(after),
            });
            const data = await res.json();
            if (!data.ok) { out.textContent = 'Fehler: ' + (data.error || 'unbekannt'); break; }

            totals.processed  += data.processed;
            totals.postalTotal += data.postal.total;
            totals.postalIns   += data.postal.inserted;
            totals.postalUpd   += data.postal.updated;
            totals.streetTotal += data.streets.total;
            totals.streetIns   += data.streets.inserted;
            totals.streetUpd   += data.streets.updated;
            out.textContent = `Verarbeitet: ${totals.processed} BC-Zeilen — PLZ/Ort ${totals.postalTotal} `
                + `(${totals.postalIns} neu, ${totals.postalUpd} aktualisiert), Straßen ${totals.streetTotal} `
                + `(${totals.streetIns} neu, ${totals.streetUpd} aktualisiert)`;

            if (data.done) {
                out.textContent += totals.processed === 0
                    ? ' — keine BC-Daten gefunden. Bitte zuerst bc_contacts.php?entity=streetdirectories synchronisieren.'
                    : ' — fertig.';
                break;
            }
            after = data.last_key;
        }
    } catch (e) {
        out.textContent = 'Fehler: ' + e;
    } finally {
        btn.disabled = false;
    }
}

function asrTestLookup() {
    const plz  = document.getElementById('asrTestPlz').value.trim();
    const city = document.getElementById('asrTestCity').value.trim();
    const out  = document.getElementById('asrTestResult');
    out.textContent = 'Lädt…';
    fetch('address_streets.php?action=test_lookup&plz=' + encodeURIComponent(plz) + '&city=' + encodeURIComponent(city))
        .then(r => r.json())
        .then(data => { out.textContent = JSON.stringify(data, null, 2); })
        .catch(e => { out.textContent = 'Fehler: ' + e; });
}
</script>

<?php layoutEnd(); ?>
