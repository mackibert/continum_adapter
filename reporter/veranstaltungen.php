<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
requireModule('veranstaltungen');

define('EVT_TABLE', '`event`'); // backticks nötig: event und lead sind reservierte MySQL-Wörter

$db     = getDb();
$action = $_GET['action'] ?? 'list';

// ── Helpers ───────────────────────────────────────────────────────────────────

/** Sammelt die bis zu 10 Ort-Tripel (address_N / speaker_N / topic_N). */
function evtLocations(array $row): array {
    $locs = [];
    for ($i = 1; $i <= 10; $i++) {
        $addr    = trim($row["address_$i"] ?? '');
        $speaker = trim($row["speaker_$i"] ?? '');
        $topic   = trim($row["topic_$i"]   ?? '');
        if ($addr !== '' || $speaker !== '' || $topic !== '') {
            $locs[] = ['n' => $i, 'addr' => $addr, 'speaker' => $speaker, 'topic' => $topic];
        }
    }
    return $locs;
}

/** Formattiertes Datum (date_intern bevorzugt, Fallback date_extern). */
function evtDate(array $row): string {
    $d = $row['date_intern'] ?? '';
    if ($d && $d !== '0000-00-00') return date('d.m.Y', strtotime($d));
    return trim($row['date_extern'] ?? '') ?: '—';
}

/** Alle POST-Felder der Tabelle auslesen. */
function evtPost(): array {
    $scalar = [
        'event_id','name','thema','topic','description','type','frame','clean','actions',
        'date_intern','date_extern','time','location','address','city','zipcode',
        'lead','leadx','organizer','memberid',
    ];
    $d = [];
    foreach ($scalar as $f) { $d[$f] = trim($_POST[$f] ?? ''); }
    for ($i = 1; $i <= 10; $i++) {
        $d["address_$i"] = trim($_POST["address_$i"] ?? '');
        $d["speaker_$i"] = trim($_POST["speaker_$i"] ?? '');
        $d["topic_$i"]   = trim($_POST["topic_$i"]   ?? '');
    }
    return $d;
}

// ── POST-Aktionen ─────────────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiger Token.');
        header('Location: veranstaltungen.php');
        exit;
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id) $db->prepare("DELETE FROM " . EVT_TABLE . " WHERE id = :id")->execute([':id' => $id]);
        setFlash('success', 'Veranstaltung gelöscht.');
        header('Location: veranstaltungen.php');
        exit;
    }

    if ($action === 'save') {
        $d  = evtPost();
        $id = (int)($_POST['id'] ?? 0);

        // Dynamische Spalten für address_N / speaker_N / topic_N
        $locCols = [];
        for ($i = 1; $i <= 10; $i++) {
            $locCols[] = "address_$i = :address_$i";
            $locCols[] = "speaker_$i = :speaker_$i";
            $locCols[] = "topic_$i   = :topic_$i";
        }
        $locSet = implode(', ', $locCols);

        $params = [
            ':event_id'    => $d['event_id'],
            ':name'        => $d['name'],
            ':thema'       => $d['thema'],
            ':topic'       => $d['topic'],
            ':description' => $d['description'],
            ':type'        => $d['type'],
            ':frame'       => $d['frame'],
            ':clean'       => $d['clean'],
            ':actions'     => $d['actions'],
            ':date_intern' => $d['date_intern'] ?: null,
            ':date_extern' => $d['date_extern'],
            ':time'        => $d['time'],
            ':location'    => $d['location'],
            ':address'     => $d['address'],
            ':city'        => $d['city'],
            ':zipcode'     => $d['zipcode'],
            ':lead'        => $d['lead'],
            ':leadx'       => $d['leadx'],
            ':organizer'   => $d['organizer'],
            ':memberid'    => $d['memberid'],
        ];
        for ($i = 1; $i <= 10; $i++) {
            $params[":address_$i"] = $d["address_$i"] ?: null;
            $params[":speaker_$i"] = $d["speaker_$i"] ?: null;
            $params[":topic_$i"]   = $d["topic_$i"]   ?: null;
        }

        if ($id) {
            $db->prepare(
                "UPDATE " . EVT_TABLE . " SET
                    event_id=:event_id, name=:name, thema=:thema, topic=:topic,
                    description=:description, type=:type, frame=:frame, clean=:clean, actions=:actions,
                    date_intern=:date_intern, date_extern=:date_extern, time=:time,
                    location=:location, address=:address, city=:city, zipcode=:zipcode,
                    `lead`=:lead, leadx=:leadx, organizer=:organizer, memberid=:memberid,
                    $locSet
                 WHERE id = :id"
            )->execute(array_merge($params, [':id' => $id]));
            setFlash('success', 'Veranstaltung gespeichert.');
        } else {
            $db->prepare(
                "INSERT INTO " . EVT_TABLE . "
                    (event_id, name, thema, topic, description, type, frame, clean, actions,
                     date_intern, date_extern, time,
                     location, address, city, zipcode,
                     `lead`, leadx, organizer, memberid,
                     address_1,speaker_1,topic_1, address_2,speaker_2,topic_2,
                     address_3,speaker_3,topic_3, address_4,speaker_4,topic_4,
                     address_5,speaker_5,topic_5, address_6,speaker_6,topic_6,
                     address_7,speaker_7,topic_7, address_8,speaker_8,topic_8,
                     address_9,speaker_9,topic_9, address_10,speaker_10,topic_10)
                 VALUES
                    (:event_id,:name,:thema,:topic,:description,:type,:frame,:clean,:actions,
                     :date_intern,:date_extern,:time,
                     :location,:address,:city,:zipcode,
                     :lead,:leadx,:organizer,:memberid,
                     :address_1,:speaker_1,:topic_1, :address_2,:speaker_2,:topic_2,
                     :address_3,:speaker_3,:topic_3, :address_4,:speaker_4,:topic_4,
                     :address_5,:speaker_5,:topic_5, :address_6,:speaker_6,:topic_6,
                     :address_7,:speaker_7,:topic_7, :address_8,:speaker_8,:topic_8,
                     :address_9,:speaker_9,:topic_9, :address_10,:speaker_10,:topic_10)"
            )->execute($params);
            setFlash('success', 'Veranstaltung angelegt.');
        }
        header('Location: veranstaltungen.php');
        exit;
    }
}

// ── GET-Aktionen ──────────────────────────────────────────────────────────────

if ($action === 'edit' || $action === 'create') {
    $row = [];
    if ($action === 'edit') {
        $id  = (int)($_GET['id'] ?? 0);
        $row = $db->prepare("SELECT * FROM " . EVT_TABLE . " WHERE id = :id")->execute([':id' => $id])
               ? $db->prepare("SELECT * FROM " . EVT_TABLE . " WHERE id = :id") : [];
        $stmt = $db->prepare("SELECT * FROM " . EVT_TABLE . " WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch() ?: [];
        if (!$row) { setFlash('danger', 'Nicht gefunden.'); header('Location: veranstaltungen.php'); exit; }
    }

    $isNew = ($action === 'create');
    $title = $isNew ? 'Neue Veranstaltung' : ('Veranstaltung bearbeiten #' . ($row['id'] ?? ''));
    layoutStart($title, 'veranstaltungen', 'mitglieder');

    // helper: field value
    $v = fn(string $f) => e($row[$f] ?? '');
    ?>
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="veranstaltungen.php">Veranstaltungen</a></li>
            <li class="breadcrumb-item active"><?= e($title) ?></li>
        </ol>
    </nav>

    <form method="post" action="veranstaltungen.php?action=save">
    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
    <input type="hidden" name="id" value="<?= (int)($row['id'] ?? 0) ?>">

    <div class="row g-4">

      <!-- Grunddaten -->
      <div class="col-12">
        <div class="card shadow-sm border-0">
          <div class="card-header bg-transparent pt-3 pb-0 border-0">
            <h6 class="fw-bold mb-0"><i class="bi bi-info-circle me-2 text-primary"></i>Grunddaten</h6>
          </div>
          <div class="card-body">
            <div class="row g-3">
              <div class="col-md-8">
                <label class="form-label fw-semibold small">Name / Titel</label>
                <input type="text" name="name" class="form-control" value="<?= $v('name') ?>">
              </div>
              <div class="col-md-4">
                <label class="form-label fw-semibold small">Event-ID</label>
                <input type="text" name="event_id" class="form-control" value="<?= $v('event_id') ?>">
              </div>
              <div class="col-md-4">
                <label class="form-label fw-semibold small">Typ</label>
                <input type="text" name="type" class="form-control" value="<?= $v('type') ?>">
              </div>
              <div class="col-md-4">
                <label class="form-label fw-semibold small">Frame / Rahmen</label>
                <input type="text" name="frame" class="form-control" value="<?= $v('frame') ?>">
              </div>
              <div class="col-md-4">
                <label class="form-label fw-semibold small">Clean</label>
                <input type="text" name="clean" class="form-control" value="<?= $v('clean') ?>">
              </div>
              <div class="col-12">
                <label class="form-label fw-semibold small">Thema</label>
                <input type="text" name="thema" class="form-control" value="<?= $v('thema') ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Topic</label>
                <input type="text" name="topic" class="form-control" value="<?= $v('topic') ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Actions</label>
                <input type="text" name="actions" class="form-control" value="<?= $v('actions') ?>">
              </div>
              <div class="col-12">
                <label class="form-label fw-semibold small">Beschreibung</label>
                <textarea name="description" class="form-control" rows="3"><?= $v('description') ?></textarea>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Datum & Personen -->
      <div class="col-md-6">
        <div class="card shadow-sm border-0 h-100">
          <div class="card-header bg-transparent pt-3 pb-0 border-0">
            <h6 class="fw-bold mb-0"><i class="bi bi-calendar me-2 text-primary"></i>Datum &amp; Zeit</h6>
          </div>
          <div class="card-body">
            <div class="row g-3">
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Datum intern</label>
                <input type="date" name="date_intern" class="form-control"
                       value="<?= e($row['date_intern'] ?? '') ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Uhrzeit</label>
                <input type="text" name="time" class="form-control" placeholder="z. B. 14:00 Uhr"
                       value="<?= $v('time') ?>">
              </div>
              <div class="col-12">
                <label class="form-label fw-semibold small">Datum extern (Text)</label>
                <input type="text" name="date_extern" class="form-control"
                       value="<?= $v('date_extern') ?>">
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="col-md-6">
        <div class="card shadow-sm border-0 h-100">
          <div class="card-header bg-transparent pt-3 pb-0 border-0">
            <h6 class="fw-bold mb-0"><i class="bi bi-people me-2 text-primary"></i>Personen</h6>
          </div>
          <div class="card-body">
            <div class="row g-3">
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Lead</label>
                <input type="text" name="lead" class="form-control" value="<?= $v('lead') ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Lead X</label>
                <input type="text" name="leadx" class="form-control" value="<?= $v('leadx') ?>">
              </div>
              <div class="col-md-8">
                <label class="form-label fw-semibold small">Organizer</label>
                <input type="text" name="organizer" class="form-control" value="<?= $v('organizer') ?>">
              </div>
              <div class="col-md-4">
                <label class="form-label fw-semibold small">Member-ID</label>
                <input type="text" name="memberid" class="form-control" value="<?= $v('memberid') ?>">
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Hauptstandort -->
      <div class="col-12">
        <div class="card shadow-sm border-0">
          <div class="card-header bg-transparent pt-3 pb-0 border-0">
            <h6 class="fw-bold mb-0"><i class="bi bi-geo-alt me-2 text-primary"></i>Hauptstandort</h6>
          </div>
          <div class="card-body">
            <div class="row g-3">
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Location / Venue</label>
                <input type="text" name="location" class="form-control" value="<?= $v('location') ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Adresse</label>
                <input type="text" name="address" class="form-control" value="<?= $v('address') ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold small">Stadt</label>
                <input type="text" name="city" class="form-control" value="<?= $v('city') ?>">
              </div>
              <div class="col-md-3">
                <label class="form-label fw-semibold small">PLZ</label>
                <input type="text" name="zipcode" class="form-control" value="<?= $v('zipcode') ?>">
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Orte 1–10 -->
      <div class="col-12">
        <div class="card shadow-sm border-0">
          <div class="card-header bg-transparent pt-3 pb-2 border-0 d-flex align-items-center justify-content-between">
            <h6 class="fw-bold mb-0"><i class="bi bi-pin-map me-2 text-primary"></i>Orte (1–10)</h6>
            <span class="text-muted small">Jeder Ort: Adresse · Referent · Thema</span>
          </div>
          <div class="card-body pt-0">
          <?php for ($i = 1; $i <= 10; $i++):
            $hasData = ($row["address_$i"] ?? '') !== '' || ($row["speaker_$i"] ?? '') !== '' || ($row["topic_$i"] ?? '') !== '';
          ?>
            <div class="border rounded-3 p-3 mb-2 <?= $hasData ? '' : 'opacity-50' ?>" id="ort-slot-<?= $i ?>">
              <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="badge bg-secondary">Ort <?= $i ?></span>
                <button type="button" class="btn btn-link btn-sm p-0 text-muted"
                        onclick="clearOrt(<?= $i ?>)" title="Leeren">
                  <i class="bi bi-x-lg"></i>
                </button>
              </div>
              <div class="row g-2">
                <div class="col-md-5">
                  <input type="text" name="address_<?= $i ?>" class="form-control form-control-sm"
                         placeholder="Adresse" value="<?= e($row["address_$i"] ?? '') ?>">
                </div>
                <div class="col-md-4">
                  <input type="text" name="speaker_<?= $i ?>" class="form-control form-control-sm"
                         placeholder="Referent" value="<?= e($row["speaker_$i"] ?? '') ?>">
                </div>
                <div class="col-md-3">
                  <input type="text" name="topic_<?= $i ?>" class="form-control form-control-sm"
                         placeholder="Thema" value="<?= e($row["topic_$i"] ?? '') ?>">
                </div>
              </div>
            </div>
          <?php endfor; ?>
          </div>
        </div>
      </div>

    </div><!-- /row -->

    <div class="d-flex gap-2 mt-4 mb-5">
      <button type="submit" class="btn btn-primary px-4">
        <i class="bi bi-check-lg me-1"></i><?= $isNew ? 'Anlegen' : 'Speichern' ?>
      </button>
      <a href="veranstaltungen.php" class="btn btn-outline-secondary">Abbrechen</a>
    </div>
    </form>
    <?php
    layoutEnd(<<<'JS'
function clearOrt(n) {
    ['address_','speaker_','topic_'].forEach(p => {
        const el = document.querySelector('[name="' + p + n + '"]');
        if (el) { el.value = ''; }
    });
    document.getElementById('ort-slot-' + n)?.classList.add('opacity-50');
}
document.querySelectorAll('.ort-input').forEach(el => {
    el.addEventListener('input', () => {
        el.closest('.border')?.classList.remove('opacity-50');
    });
});
JS);
    exit;
}

// ── LIST ──────────────────────────────────────────────────────────────────────
$search  = trim($_GET['q']    ?? '');
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 25;
$offset  = ($page - 1) * $perPage;

$where  = '1=1';
$params = [];
if ($search !== '') {
  $where .= " AND (name LIKE :q_name OR thema LIKE :q_thema OR city LIKE :q_city OR frame LIKE :q_frame
           OR type LIKE :q_type OR `lead` LIKE :q_lead OR event_id LIKE :q_event_id)";
  foreach (['name', 'thema', 'city', 'frame', 'type', 'lead', 'event_id'] as $field) {
    $params[':q_' . $field] = "%$search%";
  }
}

if ($action === 'export_csv') {
  $export = $db->prepare(
    "SELECT thema, name, location FROM " . EVT_TABLE . " WHERE $where
     ORDER BY date_intern DESC, id DESC"
  );
  $export->execute($params);

  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="veranstaltungen.csv"');
  header('Cache-Control: private, no-store, max-age=0');
  echo "\xEF\xBB\xBF";
  $output = fopen('php://output', 'wb');
  fputcsv($output, ['Thema', 'Location'], ';', '"', '\\', "\r\n");
  while ($row = $export->fetch(PDO::FETCH_ASSOC)) {
    $values = [$row['thema'] ?: $row['name'], $row['location']];
    foreach ($values as &$value) {
      $value = (string)$value;
      if (preg_match('/^[\t\r ]*[=+@-]/', $value)) {
        $value = "'" . $value;
      }
    }
    unset($value);
    fputcsv($output, $values, ';', '"', '\\', "\r\n");
  }
  fclose($output);
  exit;
}

$total = (int)$db->prepare("SELECT COUNT(*) FROM " . EVT_TABLE . " WHERE $where")
              ->execute($params) ? $db->prepare("SELECT COUNT(*) FROM " . EVT_TABLE . " WHERE $where") : 0;
$stTotal = $db->prepare("SELECT COUNT(*) FROM " . EVT_TABLE . " WHERE $where");
$stTotal->execute($params);
$total = (int)$stTotal->fetchColumn();

$stmt = $db->prepare(
    "SELECT * FROM " . EVT_TABLE . " WHERE $where
     ORDER BY date_intern DESC, id DESC LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) $stmt->bindValue($k, $v);
$stmt->bindValue(':lim',  $perPage, PDO::PARAM_INT);
$stmt->bindValue(':off',  $offset,  PDO::PARAM_INT);
$stmt->execute();
$rows   = $stmt->fetchAll();
$pages  = max(1, (int)ceil($total / $perPage));

layoutStart('Veranstaltungen', 'veranstaltungen', 'mitglieder');
foreach (getFlash() as $f) {
    echo '<div class="alert alert-' . e($f['type']) . ' alert-dismissible fade show mb-3" role="alert">'
       . e($f['message'])
       . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
}
?>
<style>
  .evt-row td { vertical-align:middle; }
  .ort-list   { font-size:.8rem; }
  .ort-badge  { min-width:24px; font-size:.65rem; }
  .sortable-th { cursor:pointer; user-select:none; white-space:nowrap; }
  .collapse-btn { transition:transform .2s; }
  .collapse-btn.collapsed { transform:rotate(-90deg); }
  /* Raw-Daten Modal */
  .raw-table td:first-child { font-family:monospace; font-size:.75rem; color:#6c757d;
                               white-space:nowrap; width:1%; padding-right:.75rem; }
  .raw-table td:last-child  { font-size:.82rem; word-break:break-word; }
</style>

<div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
  <h4 class="mb-0"><i class="bi bi-calendar-event me-2"></i>Veranstaltungen</h4>
  <a href="veranstaltungen.php?<?= e(http_build_query(['action' => 'export_csv', 'q' => $search])) ?>" class="btn btn-outline-success btn-sm">
    <i class="bi bi-filetype-csv me-1"></i>CSV exportieren
  </a>
  <a href="veranstaltungen.php?action=create" class="btn btn-primary btn-sm">
    <i class="bi bi-plus-lg me-1"></i>Neu
  </a>
</div>

<!-- Suche -->
<form method="get" action="veranstaltungen.php" class="mb-3 d-flex gap-2">
  <input type="text" name="q" class="form-control form-control-sm" style="max-width:320px;"
         placeholder="Suche: Name, Thema, Stadt, Frame …" value="<?= e($search) ?>">
  <button class="btn btn-outline-secondary btn-sm" type="submit">
    <i class="bi bi-search me-1"></i>Suchen
  </button>
  <?php if ($search): ?>
  <a href="veranstaltungen.php" class="btn btn-outline-danger btn-sm">
    <i class="bi bi-x"></i>
  </a>
  <?php endif; ?>
</form>

<div class="card shadow-sm border-0">
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-sm table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th style="width:30px;"></th>
            <th>Thema</th>
            <th>Datum</th>
            <th>Stadt</th>
            <th>Typ</th>
            <th>Frame</th>
            <th>Lead</th>
            <th class="text-center">Ref.</th>
            <th class="text-end pe-3">Aktion</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($rows)): ?>
          <tr><td colspan="9" class="text-center text-muted py-5">Keine Veranstaltungen gefunden.</td></tr>
        <?php else: ?>
        <?php foreach ($rows as $r):
          $locs   = evtLocations($r);
          $nLocs  = count($locs);
          $evtId  = (int)$r['id'];
          $colId  = 'locs-' . $evtId;
          // Extract first URL from description for the link button
          $descLink = '';
          if ($r['description'] ?? '') {
              preg_match('/https?:\/\/[^\s\'"<>]+/', $r['description'], $lm);
              $descLink = $lm[0] ?? '';
          }
        ?>
          <!-- Hauptzeile: Klick auf Zeile klappt Details auf -->
          <tr class="evt-row" style="cursor:pointer;"
              data-bs-toggle="collapse" data-bs-target="#<?= $colId ?>">
            <td class="ps-2" onclick="event.stopPropagation()">
              <button class="btn btn-link btn-sm p-0 text-muted collapse-btn collapsed"
                      type="button" data-bs-toggle="collapse"
                      data-bs-target="#<?= $colId ?>" aria-expanded="false">
                <i class="bi bi-caret-right-fill" style="font-size:.7rem;"></i>
              </button>
            </td>
            <td>
              <span class="fw-semibold"><?= e(mb_strimwidth($r['thema'] ?? ($r['name'] ?? '—'), 0, 80, '…') ?: '—') ?></span>
              <?php if ($r['description'] ?? ''): ?>
              <br><span class="text-muted small"><?= e(mb_strimwidth($r['description'], 0, 300, '…')) ?></span>
              <?php endif; ?>
            </td>
            <td class="text-nowrap small"><?= evtDate($r) ?><?= ($r['time'] ?? '') ? '<br><span class="text-muted">' . e($r['time']) . '</span>' : '' ?></td>
            <td class="small">
              <?php if ($r['city'] ?? ''): ?>
              <a href="veranstaltungen_karte.php?focus=<?= $evtId ?>"
                 title="In Karte anzeigen" onclick="event.stopPropagation()"
                 class="text-decoration-none text-dark">
                <?= e($r['city']) ?>
                <i class="bi bi-map-fill ms-1 text-primary" style="font-size:.65rem;"></i>
              </a>
              <?php else: ?>
              <span class="text-muted">—</span>
              <?php endif; ?>
            </td>
            <td><?php if ($r['type'] ?? ''): ?><span class="badge bg-secondary bg-opacity-75"><?= e($r['type']) ?></span><?php endif; ?></td>
            <td class="small text-muted"><?= e(mb_strimwidth($r['frame'] ?? '', 0, 30, '…')) ?></td>
            <td class="small text-muted"><?= e($r['lead'] ?? '') ?></td>
            <td class="text-center">
              <?php if ($nLocs > 0): ?>
              <span class="badge bg-primary"><?= $nLocs ?></span>
              <?php else: ?>
              <span class="text-muted small">—</span>
              <?php endif; ?>
            </td>
            <td class="pe-3 text-end text-nowrap" onclick="event.stopPropagation()">
              <?php if ($descLink): ?>
              <a href="<?= e($descLink) ?>" target="_blank" rel="noopener noreferrer"
                 class="btn btn-sm btn-outline-info btn-action" title="Link öffnen">
                <i class="bi bi-box-arrow-up-right"></i>
              </a>
              <?php endif; ?>
              <button type="button" class="btn btn-sm btn-outline-secondary btn-action"
                      title="Rohdaten" onclick="showRaw(<?= $evtId ?>)">
                <i class="bi bi-table"></i>
              </button>
              <a href="veranstaltungen.php?action=edit&id=<?= $evtId ?>"
                 class="btn btn-sm btn-outline-primary btn-action" title="Bearbeiten">
                <i class="bi bi-pencil"></i>
              </a>
              <button type="button" class="btn btn-sm btn-outline-danger btn-action"
                      title="Löschen"
                      onclick="evtDelete(<?= $evtId ?>, <?= e(json_encode($r['name'] ?? '')) ?>)">
                <i class="bi bi-trash"></i>
              </button>
            </td>
          </tr>

          <!-- Aufklappbare Detailzeile -->
          <tr class="collapse" id="<?= $colId ?>">
            <td colspan="9" class="px-4 py-3 bg-light">

              <?php
              // Hauptadresse zusammensetzen
              $addrParts = array_filter([
                  trim($r['location'] ?? ''),
                  trim($r['address']  ?? ''),
                  trim(($r['zipcode'] ?? '') . ' ' . ($r['city'] ?? '')),
              ]);
              ?>
              <?php if ($addrParts): ?>
              <div class="mb-2 small">
                <i class="bi bi-geo-alt-fill text-danger me-1"></i>
                <?= e(implode(' · ', $addrParts)) ?>
              </div>
              <?php endif; ?>

              <?php if ($r['description'] ?? ''): ?>
              <div class="mb-2 small text-muted" style="max-width:860px; white-space:pre-line;">
                <?= e($r['description']) ?>
              </div>
              <?php endif; ?>

              <?php if ($nLocs > 0): ?>
              <div class="ort-list mt-2">
                <div class="fw-semibold small text-muted mb-2">
                  <i class="bi bi-person-lines-fill me-1"></i><?= $nLocs ?> Referent<?= $nLocs !== 1 ? 'en' : '' ?>
                </div>
                <div class="row g-1">
                <?php foreach ($locs as $loc): ?>
                  <div class="col-md-6 col-lg-4">
                    <div class="d-flex gap-2 align-items-start border rounded-2 p-2 bg-white h-100">
                      <span class="badge bg-secondary ort-badge mt-1 flex-shrink-0"><?= $loc['n'] ?></span>
                      <div>
                        <?php if ($loc['addr']): ?>
                        <div class="fw-semibold"><i class="bi bi-geo-alt-fill text-primary me-1" style="font-size:.7rem;"></i><?= e($loc['addr']) ?></div>
                        <?php endif; ?>
                        <?php if ($loc['speaker']): ?>
                        <div class="text-muted"><i class="bi bi-person me-1" style="font-size:.7rem;"></i><?= e($loc['speaker']) ?></div>
                        <?php endif; ?>
                        <?php if ($loc['topic']): ?>
                        <div class="text-muted fst-italic"><?= e($loc['topic']) ?></div>
                        <?php endif; ?>
                      </div>
                    </div>
                  </div>
                <?php endforeach; ?>
                </div>
              </div>
              <?php endif; ?>

            </td>
          </tr>
        <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php if ($pages > 1): ?>
  <div class="card-footer d-flex justify-content-between align-items-center py-2">
    <span class="text-muted small"><?= number_format($total) ?> Einträge · Seite <?= $page ?> / <?= $pages ?></span>
    <nav>
      <ul class="pagination pagination-sm mb-0">
        <?php if ($page > 1): ?>
        <li class="page-item"><a class="page-link" href="?<?= http_build_query(['q'=>$search,'p'=>$page-1]) ?>">‹</a></li>
        <?php endif; ?>
        <?php for ($pg = max(1,$page-2); $pg <= min($pages,$page+2); $pg++): ?>
        <li class="page-item <?= $pg===$page?'active':'' ?>">
          <a class="page-link" href="?<?= http_build_query(['q'=>$search,'p'=>$pg]) ?>"><?= $pg ?></a>
        </li>
        <?php endfor; ?>
        <?php if ($page < $pages): ?>
        <li class="page-item"><a class="page-link" href="?<?= http_build_query(['q'=>$search,'p'=>$page+1]) ?>">›</a></li>
        <?php endif; ?>
      </ul>
    </nav>
  </div>
  <?php endif; ?>
</div>

<!-- Löschen-Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <div class="modal-header"><h6 class="modal-title">Löschen?</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body small" id="deleteModalBody"></div>
      <div class="modal-footer">
        <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Abbrechen</button>
        <form method="post" action="veranstaltungen.php?action=delete" class="d-inline">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <input type="hidden" name="id" id="deleteModalId">
          <button class="btn btn-danger btn-sm" type="submit">Löschen</button>
        </form>
      </div>
    </div>
  </div>
</div>

<!-- Rohdaten-Modal -->
<div class="modal fade" id="rawModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h6 class="modal-title mb-0">
          <i class="bi bi-table me-2 text-secondary"></i>Rohdaten &mdash;
          <span id="rawModalTitle" class="text-muted fw-normal"></span>
        </h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-0">
        <table class="table table-sm table-striped table-bordered mb-0 raw-table">
          <thead class="table-light" style="position:sticky;top:0;">
            <tr><th style="width:1%;">Feld</th><th>Wert</th></tr>
          </thead>
          <tbody id="rawModalBody"></tbody>
        </table>
      </div>
      <div class="modal-footer py-2">
        <small class="text-muted me-auto" id="rawModalMeta"></small>
        <button class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Schließen</button>
      </div>
    </div>
  </div>
</div>

<?php
// Build per-row raw data for the JS object (current page only, paginated)
$rowsJson = '{';
foreach ($rows as $r) {
    $rowsJson .= (int)$r['id'] . ':' . json_encode($r, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ',';
}
$rowsJson = rtrim($rowsJson, ',') . '}';
?>
<?php layoutEnd(<<<JS
const EVT_ROWS = $rowsJson;
const rawModal = new bootstrap.Modal(document.getElementById('rawModal'));

function esc(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

function showRaw(id) {
    const row = EVT_ROWS[id];
    if (!row) return;
    document.getElementById('rawModalTitle').textContent = row.thema || row.name || '#' + id;
    document.getElementById('rawModalMeta').textContent  = 'ID ' + id;
    const tbody = document.getElementById('rawModalBody');
    tbody.innerHTML = '';

    // Build set of location-slot column names to group separately
    const locKeys = new Set();
    for (let i = 1; i <= 10; i++) ['address_','speaker_','topic_'].forEach(p => locKeys.add(p + i));

    const addRow = (k, v, badge) => {
        if (v === null || v === '' || v === '0000-00-00') return;
        const tr = document.createElement('tr');
        const b  = badge ? ` <span class="badge bg-secondary" style="font-size:.6rem;">\${esc(badge)}</span>` : '';
        tr.innerHTML = `<td>\${esc(k)}\${b}</td><td>\${esc(String(v))}</td>`;
        tbody.appendChild(tr);
    };

    // Main scalar fields
    for (const [k, v] of Object.entries(row)) {
        if (!locKeys.has(k)) addRow(k, v);
    }

    // Location slots (only those with at least one value)
    let firstLoc = true;
    for (let i = 1; i <= 10; i++) {
        const addr = row['address_' + i], spk = row['speaker_' + i], top = row['topic_' + i];
        if (!addr && !spk && !top) continue;
        if (firstLoc) {
            const sep = tbody.insertRow();
            sep.innerHTML = '<td colspan="2" class="table-primary fw-semibold small py-1 ps-2">'
                          + '<i class="bi bi-person-lines-fill me-1"></i>Orte / Referenten</td>';
            firstLoc = false;
        }
        addRow('address_' + i, addr, 'Ort ' + i);
        addRow('speaker_' + i, spk,  'Ref. ' + i);
        addRow('topic_'   + i, top,  'Thema ' + i);
    }

    rawModal.show();
}

function evtDelete(id, name) {
    document.getElementById('deleteModalId').value  = id;
    document.getElementById('deleteModalBody').textContent = 'Veranstaltung "' + name + '" (#' + id + ') wirklich löschen?';
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}
// Pfeil dreht sich beim Aufklappen
document.querySelectorAll('[data-bs-toggle="collapse"]').forEach(btn => {
    const target = document.querySelector(btn.dataset.bsTarget);
    if (!target) return;
    target.addEventListener('show.bs.collapse',  () => btn.classList.remove('collapsed'));
    target.addEventListener('hide.bs.collapse',  () => btn.classList.add('collapsed'));
});
JS); ?>
