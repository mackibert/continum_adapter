<?php
/**
 * BC-Contacts lokal — lädt alle Business-Central-Contacts in eine lokale Tabelle
 * `bc_contacts` (eine echte Spalte je Attribut, dynamisches Schema) und erlaubt
 * pro Attribut die Ermittlung aller disjunkten Werte inkl. Anzahl.
 *
 *  - Button „Herunterladen/Aktualisieren": Voll-Abruf aller Contacts (seitenweise,
 *    speicherschonend) mit Upsert per BC-Nummer (`no`) und Fortschrittsbalken.
 *  - „Disjunkte Werte": Attribut aus Dropdown wählen → alle distinkten Werte + Anzahl.
 *
 * Neue Attribute erzeugen automatisch neue Spalten (ALTER TABLE). Die Zuordnung
 * Attribut → Spaltenname liegt in `bc_contacts_columns`.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/bc_member_lookup.php';

requireModule('bc');

const BCL_TABLE = 'bc_contacts_local';
const BCL_META  = 'bc_contacts_local_columns';

/** Legt Basistabelle + Attribut-Zuordnungstabelle an (idempotent). */
function bclEnsureTables(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS " . BCL_TABLE . " (
        bc_row_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        bc_no        VARCHAR(64) NOT NULL,
        bc_synced_at DATETIME    NOT NULL,
        UNIQUE KEY uq_bc_no (bc_no)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 ROW_FORMAT=DYNAMIC");
    $db->exec("CREATE TABLE IF NOT EXISTS " . BCL_META . " (
        attr VARCHAR(190) NOT NULL,
        col  VARCHAR(64)  NOT NULL,
        PRIMARY KEY (attr)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Bestand absichern: existierte die Tabelle schon (ohne unsere Basisspalten),
    // fehlende Spalten/Index nachrüsten (Add als NULL, um Altbestand nicht zu brechen).
    $cols = [];
    foreach ($db->query("SHOW COLUMNS FROM " . BCL_TABLE)->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cols[strtolower((string)$c['Field'])] = true;
    }
    if (!isset($cols['bc_no']))        $db->exec("ALTER TABLE " . BCL_TABLE . " ADD COLUMN bc_no VARCHAR(64) NULL");
    if (!isset($cols['bc_synced_at'])) $db->exec("ALTER TABLE " . BCL_TABLE . " ADD COLUMN bc_synced_at DATETIME NULL");

    $hasUq = false;
    foreach ($db->query("SHOW INDEX FROM " . BCL_TABLE)->fetchAll(PDO::FETCH_ASSOC) as $ix) {
        if (strcasecmp((string)$ix['Column_name'], 'bc_no') === 0 && (int)$ix['Non_unique'] === 0) { $hasUq = true; break; }
    }
    if (!$hasUq) { try { $db->exec("ALTER TABLE " . BCL_TABLE . " ADD UNIQUE KEY uq_bc_no (bc_no)"); } catch (Throwable $e) {} }
}

/** Attributname → sicherer Spaltenname (MySQL-Spalten sind case-insensitiv). */
function bclColName(string $attr): string
{
    $c = strtolower((string)preg_replace('/[^A-Za-z0-9_]/', '_', $attr));
    $c = trim($c, '_');
    if ($c === '') $c = 'attr';
    return 'a_' . substr($c, 0, 58);
}

/** Aktuelle Attribut→Spalte-Zuordnung laden. */
function bclLoadColMap(PDO $db): array
{
    $map = [];
    foreach ($db->query("SELECT attr, col FROM " . BCL_META)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(string)$r['attr']] = (string)$r['col'];
    }
    return $map;
}

/** Liefert (und erzeugt bei Bedarf) die Spalte zu einem Attribut. */
function bclColumnFor(PDO $db, string $attr, array &$map): ?string
{
    if (isset($map[$attr])) return $map[$attr];
    $col  = bclColName($attr);
    $used = array_flip($map);
    $base = $col;
    $i    = 2;
    while (isset($used[$col])) { $col = substr($base, 0, 55) . '_' . $i; $i++; }   // Kollision auflösen
    try { $db->exec("ALTER TABLE " . BCL_TABLE . " ADD COLUMN `$col` TEXT NULL"); }
    catch (Throwable $e) { /* Spalte existiert evtl. schon */ }
    try { $db->prepare("INSERT INTO " . BCL_META . " (attr, col) VALUES (?, ?)")->execute([$attr, $col]); }
    catch (Throwable $e) { /* Race/Duplikat */ }
    $map[$attr] = $col;
    return $col;
}

/** Skalare Aufbereitung eines Attributwerts für die Textspalte. */
function bclScalar($v): ?string
{
    if ($v === null)  return null;
    if (is_bool($v))  return $v ? 'true' : 'false';
    if (is_array($v)) return (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return (string)$v;
}

/** Upsert eines BC-Contacts (Spalten dynamisch). Rückgabe: insert|update|unchanged|skip. */
function bclUpsert(PDO $db, array $rec, array &$map): string
{
    $no = trim((string)($rec['no'] ?? ''));
    if ($no === '') return 'skip';

    $cols = ['bc_no', 'bc_synced_at'];
    $vals = [':bc_no' => $no, ':bc_synced_at' => date('Y-m-d H:i:s')];
    foreach ($rec as $attr => $v) {
        $attr = (string)$attr;
        if ($attr === '' || $attr[0] === '@') continue;   // OData-Metafelder überspringen
        $col = bclColumnFor($db, $attr, $map);
        if ($col === null || isset($vals[':' . $col])) continue;
        $cols[] = $col;
        $vals[':' . $col] = bclScalar($v);
    }
    $insCols = implode(',', array_map(static fn($c) => "`$c`", $cols));
    $insPh   = implode(',', array_map(static fn($c) => ':' . $c, $cols));
    $updSet  = implode(',', array_map(static fn($c) => "`$c`=VALUES(`$c`)",
        array_values(array_filter($cols, static fn($c) => $c !== 'bc_no'))));
    $st = $db->prepare("INSERT INTO " . BCL_TABLE . " ($insCols) VALUES ($insPh) ON DUPLICATE KEY UPDATE $updSet");
    $st->execute($vals);
    $rc = $st->rowCount();
    return $rc === 1 ? 'insert' : ($rc >= 2 ? 'update' : 'unchanged');
}

/** Alle disjunkten Werte einer (sanitisierten Meta-)Spalte inkl. Anzahl. */
function bclDistinct(PDO $db, string $col): array
{
    // $col stammt aus der Meta-Tabelle (selbst sanitisiert) → mit Backticks sicher.
    return $db->query(
        "SELECT `$col` AS val, COUNT(*) AS cnt FROM " . BCL_TABLE .
        " GROUP BY `$col` ORDER BY cnt DESC, val ASC LIMIT 5000"
    )->fetchAll(PDO::FETCH_ASSOC);
}

// ── Streaming-Endpunkt: Voll-Abruf mit Fortschritt (POST + CSRF, NDJSON) ──────
if (($_GET['action'] ?? '') === 'sync_stream') {
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    $emit = static function (array $d): void {
        echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        @flush();
    };
    if (!verifyCsrf()) { $emit(['phase' => 'error', 'error' => 'Ungültiges CSRF-Token — bitte Seite neu laden.']); exit; }
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    while (ob_get_level() > 0) @ob_end_flush();

    $db = getDb();
    try {
        bclEnsureTables($db);
        $map    = bclLoadColMap($db);
        $config = bcmlConfig(['timeout' => (int)env('BC_LIST_TIMEOUT', '25')]);
        $token  = bcmlToken($config);
        $base   = rtrim($config['read_base'], '/');
        $emit(['phase' => 'start']);

        $stats = ['insert' => 0, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'total' => 0];
        bcmlFetchAllPaged($base . '/contacts', '', $token, $config['timeouts'],
            ['max_records' => 500000, 'page_size' => 1000],
            function (array $rows) use ($db, &$map, &$stats, $emit) {
                foreach ($rows as $rec) {
                    if (!is_array($rec)) { $stats['skip']++; continue; }
                    try { $r = bclUpsert($db, $rec, $map); }
                    catch (Throwable $e) { $stats['skip']++; continue; }
                    $stats[$r] = ($stats[$r] ?? 0) + 1;
                    $stats['total']++;
                }
                $emit(['phase' => 'progress', 'done' => $stats['total'],
                       'insert' => $stats['insert'], 'update' => $stats['update']]);
            });

        $emit(['phase' => 'done', 'stats' => $stats, 'attributes' => count($map)]);
    } catch (Throwable $e) {
        $emit(['phase' => 'error', 'error' => $e->getMessage()]);
    }
    exit;
}

// ── Seitenkontext ────────────────────────────────────────────────────────────
$db = getDb();
bclEnsureTables($db);
$colMap   = bclLoadColMap($db);
$rowCount = (int)$db->query("SELECT COUNT(*) FROM " . BCL_TABLE)->fetchColumn();
$lastSync = $db->query("SELECT MAX(bc_synced_at) FROM " . BCL_TABLE)->fetchColumn();

$attrNames = array_keys($colMap);
sort($attrNames, SORT_NATURAL | SORT_FLAG_CASE);

$selAttr  = trim((string)($_GET['attr'] ?? ''));
$distinct = null;
if ($selAttr !== '' && isset($colMap[$selAttr])) {
    $distinct = bclDistinct($db, $colMap[$selAttr]);
}

require_once __DIR__ . '/layout.php';
layoutStart('BC-Contacts lokal', 'bc_local', 'bc');
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h5 class="mb-0 fw-bold"><i class="bi bi-database-down me-2" style="color:#0d6efd;"></i>BC-Contacts lokal</h5>
        <small class="text-muted">Alle Business-Central-Contacts lokal in <code><?= e(BCL_TABLE) ?></code> ablegen und pro Attribut auswerten.</small>
    </div>
</div>

<div class="card mb-3 border-primary-subtle">
    <div class="card-body py-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="text-muted" style="font-size:.82rem;"><i class="bi bi-cloud-arrow-down me-1"></i>Datenbestand:</span>
            <span class="badge bg-primary-subtle text-primary-emphasis border"><?= number_format($rowCount, 0, ',', '.') ?> Datensätze</span>
            <span class="badge bg-secondary-subtle text-secondary-emphasis border"><?= count($colMap) ?> Attribute</span>
            <?php if ($lastSync): ?>
            <span class="text-muted" style="font-size:.78rem;">Zuletzt aktualisiert: <strong><?= e(date('d.m.Y H:i', strtotime((string)$lastSync))) ?></strong></span>
            <?php endif; ?>
            <form method="post" id="syncForm" class="ms-auto mb-0">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <button type="submit" name="sync" value="1" data-sync class="btn btn-sm btn-primary">
                    <i class="bi bi-arrow-repeat me-1"></i><?= $rowCount > 0 ? 'Aktualisieren' : 'Herunterladen' ?>
                </button>
            </form>
        </div>
        <div id="syncProgress" class="mt-2" style="display:none;">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <small id="syncPhase" class="text-muted">Starte…</small>
                <small id="syncCounts" class="text-muted"></small>
            </div>
            <div class="progress" style="height:8px;">
                <div id="syncBar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width:0%"></div>
            </div>
        </div>
        <div id="syncResult"></div>
    </div>
</div>

<div class="card">
    <div class="card-header py-2">
        <span class="fw-semibold" style="font-size:.9rem;"><i class="bi bi-funnel me-1"></i>Disjunkte Werte je Attribut</span>
    </div>
    <div class="card-body">
        <?php if (empty($attrNames)): ?>
            <p class="text-muted mb-0">Noch keine Daten vorhanden. Zuerst oben „Herunterladen" klicken.</p>
        <?php else: ?>
        <form method="get" class="row g-2 align-items-end mb-3">
            <div class="col-auto">
                <label class="form-label mb-1" style="font-size:.82rem;">Attribut</label>
                <select name="attr" class="form-select form-select-sm" style="min-width:260px;" onchange="this.form.submit()">
                    <option value="">— wählen —</option>
                    <?php foreach ($attrNames as $a): ?>
                    <option value="<?= e($a) ?>" <?= $a === $selAttr ? 'selected' : '' ?>><?= e($a) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-search me-1"></i>Werte ermitteln</button>
            </div>
        </form>

        <?php if ($distinct !== null): ?>
            <div class="d-flex align-items-center gap-2 mb-2">
                <span class="badge bg-info-subtle text-info-emphasis border"><?= count($distinct) ?> disjunkte Werte</span>
                <span class="text-muted" style="font-size:.8rem;">für <code><?= e($selAttr) ?></code></span>
            </div>
            <div class="table-responsive" style="max-height:520px;overflow:auto;">
                <table class="table table-sm table-hover mb-0" style="font-size:.86rem;">
                    <thead>
                        <tr><th class="ps-3">Wert</th><th class="text-end pe-3" style="width:120px;">Anzahl</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($distinct as $row): ?>
                        <?php $val = $row['val']; ?>
                        <tr>
                            <td class="ps-3"<?= ($val === null || $val === '') ? ' style="color:#adb5bd;"' : '' ?>>
                                <?= ($val === null || $val === '') ? '— (leer)' : e((string)$val) ?>
                            </td>
                            <td class="text-end pe-3"><?= number_format((int)$row['cnt'], 0, ',', '.') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (count($distinct) >= 5000): ?>
            <div class="text-muted mt-1" style="font-size:.75rem;">Auf 5000 Werte begrenzt.</div>
            <?php endif; ?>
        <?php elseif ($selAttr !== ''): ?>
            <p class="text-muted mb-0">Unbekanntes Attribut.</p>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
(function(){
    var form = document.getElementById('syncForm');
    if (!form || !window.fetch || !window.ReadableStream) return;   // ohne Streaming: Server-POST-Fallback
    var prog = document.getElementById('syncProgress');
    var bar  = document.getElementById('syncBar');
    var phase = document.getElementById('syncPhase');
    var counts = document.getElementById('syncCounts');
    var out  = document.getElementById('syncResult');
    var csrf = form.querySelector('input[name=csrf_token]').value;
    var nf   = function(n){ return (n|0).toLocaleString('de-DE'); };

    function buttons(d){ form.querySelectorAll('button').forEach(function(b){ b.disabled = d; }); }
    function esc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML; }

    form.addEventListener('submit', function(ev){
        ev.preventDefault();
        out.innerHTML = '';
        prog.style.display = '';
        phase.textContent = 'BC-Contacts werden geladen…';
        counts.textContent = '';
        bar.style.width = '100%';
        bar.classList.add('progress-bar-animated');
        buttons(true);

        fetch('bc_contacts_local.php?action=sync_stream', {
            method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'},
            body: 'csrf_token=' + encodeURIComponent(csrf)
        }).then(function(resp){
            var reader = resp.body.getReader(), dec = new TextDecoder(), buf = '';
            function pump(){
                return reader.read().then(function(r){
                    if (r.done){ if(buf.trim()){ try{ handle(JSON.parse(buf)); }catch(e){} } buttons(false); return; }
                    buf += dec.decode(r.value, {stream:true});
                    var lines = buf.split('\n'); buf = lines.pop();
                    lines.forEach(function(l){ if(l.trim()){ try{ handle(JSON.parse(l)); }catch(e){} } });
                    return pump();
                });
            }
            return pump();
        }).catch(function(err){
            phase.textContent = 'Fehler: ' + err; buttons(false);
        });
    });

    function handle(m){
        if (m.phase === 'progress'){
            phase.textContent = nf(m.done) + ' Datensätze verarbeitet…';
            counts.textContent = '+ ' + nf(m.insert) + ' neu · ~ ' + nf(m.update) + ' aktualisiert';
        } else if (m.phase === 'error'){
            phase.textContent = 'Fehler: ' + (m.error||'unbekannt');
            bar.classList.remove('progress-bar-animated');
            buttons(false);
        } else if (m.phase === 'done'){
            bar.classList.remove('progress-bar-animated');
            var s = m.stats || {};
            phase.textContent = 'Abgeschlossen.';
            out.innerHTML = '<div class="alert alert-success py-2 mt-2 mb-0">'
                + '<i class="bi bi-check2-circle me-1"></i>'
                + nf(s.total) + ' Contacts verarbeitet · ' + nf(s.insert) + ' neu · ' + nf(s.update) + ' aktualisiert · '
                + nf(s.unchanged) + ' unverändert · ' + (m.attributes|0) + ' Attribute'
                + (s.skip ? ' · ' + nf(s.skip) + ' übersprungen' : '')
                + '<div class="mt-1" style="font-size:.8rem;"><a href="bc_contacts_local.php" class="alert-link">Seite neu laden</a>, um Auswertung zu aktualisieren.</div>'
                + '</div>';
        }
    }
})();
</script>

<?php layoutEnd(); ?>
