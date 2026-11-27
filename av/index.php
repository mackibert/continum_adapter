<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Validator.php';

mb_internal_encoding('UTF-8');

$plz = new PlzRepository(__DIR__ . '/data/plz_ort.csv');

$streetDat = __DIR__ . '/data/streets.dat';
$streets = null;
$streetNotice = null;
if (is_readable($streetDat)) {
    try {
        $streets = new StreetRepository($streetDat);
    } catch (Throwable $e) {
        $streetNotice = 'Strassenpruefung inaktiv: ' . $e->getMessage();
    }
} else {
    $streetNotice = 'Strassenpruefung inaktiv: data/streets.dat nicht gefunden.';
}

$validator = new Validator($plz, $streets);

/**
 * Baut aus hochgeladenem CSV-Inhalt Zeilen-Bloecke (wie beim Texteinfuegen).
 * @return string[][]
 */
function recordsFromCsv(string $content): array
{
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content); // BOM entfernen
    $lines = preg_split('/\r\n|\r|\n/', trim($content)) ?: [];
    if ($lines === []) {
        return [];
    }
    // Trennzeichen bestimmen
    $first = $lines[0];
    $delim = ';';
    foreach ([';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")] as $d => $n) {
        if ($n > substr_count($first, $delim)) { $delim = $d; }
    }

    $rows = array_map(fn($l) => str_getcsv($l, $delim, '"', ''), $lines);

    // Spalten-Zuordnung ueber Kopfzeile
    $map = [];
    $hasHeader = false;
    $head = array_map(fn($c) => mb_strtolower(trim((string)$c)), $rows[0]);
    foreach ($head as $idx => $h) {
        if (preg_match('/^(name|firma|empf(ae|ä)nger|kunde)/', $h)) { $map['name'] = $idx; $hasHeader = true; }
        elseif (preg_match('/(stra(ss|ß)e|street)/', $h))          { $map['street'] = $idx; $hasHeader = true; }
        elseif (preg_match('/^(haus)?(nr|nummer|no)\.?$/', $h))     { $map['houseno'] = $idx; $hasHeader = true; }
        elseif (preg_match('/(plz|postleitzahl)/', $h))            { $map['plz'] = $idx; $hasHeader = true; }
        elseif (preg_match('/(ort|stadt|city)/', $h))              { $map['ort'] = $idx; $hasHeader = true; }
        elseif (preg_match('/(land|country)/', $h))                { $map['land'] = $idx; $hasHeader = true; }
    }

    $dataRows = $hasHeader ? array_slice($rows, 1) : $rows;
    $records = [];
    foreach ($dataRows as $r) {
        if (implode('', array_map('trim', $r)) === '') { continue; }
        $lines = [];
        if ($hasHeader) {
            if (isset($map['name']))   { $lines[] = trim((string)($r[$map['name']] ?? '')); }
            $street = trim((string)($r[$map['street']] ?? ''));
            $houseno = isset($map['houseno']) ? trim((string)($r[$map['houseno']] ?? '')) : null;
            // Strasse + separates Hausnummernfeld ohne Doppelung zusammenfuehren.
            $street = Validator::combineStreetAndHouseNumber($street, $houseno)['line'];
            if ($street !== '') { $lines[] = $street; }
            $plzOrt = trim(trim((string)($r[$map['plz']] ?? '')) . ' ' . trim((string)($r[$map['ort']] ?? '')));
            if ($plzOrt !== '') { $lines[] = $plzOrt; }
            if (isset($map['land'])) { $land = trim((string)($r[$map['land']] ?? '')); if ($land !== '') { $lines[] = $land; } }
        } else {
            // Positionsannahme: Name, Strasse, PLZ, Ort  (oder Name, Strasse, "PLZ Ort")
            $cells = array_map(fn($c) => trim((string)$c), $r);
            if (count($cells) >= 4) {
                $lines[] = $cells[0];
                $lines[] = $cells[1];
                $lines[] = trim($cells[2] . ' ' . $cells[3]);
            } else {
                foreach ($cells as $c) { if ($c !== '') { $lines[] = $c; } }
            }
        }
        $lines = array_values(array_filter($lines, fn($l) => $l !== ''));
        if ($lines !== []) { $records[] = $lines; }
    }
    return $records;
}

$results = [];
$rawInput = '';
$submitted = false;

$inputKind = 'text';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted = true;
    $records = [];

    if (!empty($_FILES['csv']['tmp_name']) && is_uploaded_file($_FILES['csv']['tmp_name'])) {
        $inputKind = 'csv';
        $rawInput  = (string) file_get_contents($_FILES['csv']['tmp_name']);
    } else {
        $inputKind = ($_POST['input_kind'] ?? 'text') === 'csv' ? 'csv' : 'text';
        $rawInput  = (string)($_POST['addresses'] ?? '');
    }
    $records = $inputKind === 'csv'
        ? recordsFromCsv($rawInput)
        : Validator::splitRecords($rawInput);

    foreach ($records as $rec) {
        $results[] = $validator->validateRecord($rec);
    }

    // CSV-Export
    if (($_POST['action'] ?? '') === 'export') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="pruefbericht.csv"');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF"); // BOM fuer Excel
        fputcsv($out, ['Nr', 'Status', 'Eingabe', 'Korrekturvorschlag', 'Befunde'], ';', '"', '');
        foreach ($results as $i => $r) {
            $befunde = implode(' | ', array_map(fn($m) => strtoupper($m['level']) . ': ' . $m['msg'], $r['messages']));
            fputcsv($out, [
                $i + 1,
                $r['status'],
                str_replace("\n", ' / ', $r['input']),
                str_replace("\n", ' / ', $r['corrected']),
                $befunde,
            ], ';', '"', '');
        }
        fclose($out);
        exit;
    }
}

$counts = ['ok' => 0, 'warning' => 0, 'error' => 0];
foreach ($results as $r) { $counts[$r['status']]++; }

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

/**
 * Ordnet einen Befund-Code einer Kategorie zu (Label + CSS-Slug) zur
 * optischen Gruppierung; leeres Label = keine Markierung.
 * @return array{0:string,1:string}
 */
function msgCategory(string $code): array {
    return match (true) {
        str_starts_with($code, 'name_')                                   => ['Name', 'name'],
        str_starts_with($code, 'street')                                  => ['Strasse', 'street'],
        str_starts_with($code, 'plz'), str_starts_with($code, 'houseno'),
            $code === 'order', $code === 'country_foreign',
            $code === 'country_domestic'                                  => ['Adresse', 'addr'],
        $code === 'charset', $code === 'charset_odd'                       => ['Zeichen', 'charset'],
        default                                                           => ['', ''],
    };
}

$example = "Firma Mustermann GmbH\nz. Hd. Herrn Meier\nMusterstrasse 12a\nD-80331 Muenchen\n\nAnna Schmidt\nHauptstr 5\n10115 Berlin\n\nPeter Klein\nBahnhofstraße\n99999 Irgendwo";

$exampleSets = [
  [
    'title' => 'DIN-Format + D-PLZ',
    'hint' => 'Korrigiert D-PLZ und Strassenkuerzel',
    'value' => "Mia Sommer\nBahnhofstr 7a\nD-10115 Berlin",
  ],
  [
    'title' => 'Strassenfehler',
    'hint' => 'Findet ungueltige/verstuemmelte Strassenform',
    'value' => "Techno Handel AG\nHauptstra. 12\n80331 Muenchen",
  ],
  [
    'title' => 'Mannheimer Quadrat',
    'hint' => 'Erkennt Sonderformat Q 4 2',
    'value' => "Lena Koch\nQ 4 2\n68161 Mannheim\nDeutschland",
  ],
  [
    'title' => 'PLZ/Ort Korrektur',
    'hint' => 'Ortsname ist absichtlich fehlerhaft',
    'value' => "Paul Neumann\nAckerstrasse 10\n20095 Hambug",
  ],
  [
    'title' => 'Mehrere Datensaetze',
    'hint' => 'Zwei Bloecke in einem Klick laden',
    'value' => $example,
  ],
];
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Adress-Validierung · DIN 5008 / Deutsche Post</title>
<link rel="stylesheet" href="assets/style.css?v=20260813-2">
</head>
<body>
<header class="topbar">
  <div class="topbar-nav">
    <div>
      <h1>Adress-Validierung</h1>
      <p class="sub">Prueft deutsche Anschriften gegen DIN 5008 (ab 2020) und die Vorgaben der Deutschen Post – inkl. offline PLZ↔Ort-Abgleich.</p>
    </div>
    <nav class="quicknav" aria-label="Seiten-Navigation">
      <a class="nav-pill" href="index.php" aria-current="page">Pruefung</a>
      <a class="nav-pill" href="regelwerk.php">Regelwerk</a>
    </nav>
  </div>
</header>

<main>
  <?php if ($streetNotice !== null): ?>
    <div class="notice"><?= h($streetNotice) ?></div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data" class="input-card" id="validateForm">
    <input type="hidden" name="action" id="mainAction" value="validate">
    <label for="addresses"><strong>Adressen einfuegen</strong> <span class="hint">(je Datensatz ein Block, Bloecke durch Leerzeile trennen)</span></label>
    <textarea id="addresses" name="addresses" rows="10" placeholder="Max Mustermann&#10;Musterstraße 1&#10;10115 Berlin&#10;&#10;Firma XY GmbH&#10;..."><?= h($submitted && empty($_FILES['csv']['name']) ? $rawInput : '') ?></textarea>

    <section class="examples" aria-label="Klickbare Beispieladressen">
      <div class="examples-head">
        <strong>Beispiele direkt pruefen</strong>
        <span class="hint">Ein Klick laedt die Adresse und startet sofort die Pruefung.</span>
      </div>
      <div class="example-list">
        <?php foreach ($exampleSets as $ex): ?>
          <button
            type="button"
            class="example-btn"
            data-example="<?= h($ex['value']) ?>"
            data-autovalidate="1"
            title="<?= h($ex['hint']) ?>"
          ><?= h($ex['title']) ?></button>
        <?php endforeach; ?>
      </div>
    </section>

    <div class="row">
      <div>
        <label for="csv" class="hint">…oder CSV hochladen (Spalten: Name; Strasse; PLZ; Ort – mit oder ohne Kopfzeile)</label>
        <input type="file" id="csv" name="csv" accept=".csv,text/csv" class="sr-only">
        <div id="csvDropzone" class="dropzone" role="button" tabindex="0" aria-controls="csv" aria-label="CSV-Datei fuer Validierung auswaehlen oder hineinziehen">
          <strong>address.csv hier hineinziehen</strong>
          <span>oder klicken, um eine CSV-Datei auszuwaehlen. Nach Auswahl startet die Validierung automatisch.</span>
        </div>
      </div>
      <div class="actions">
        <button type="button" class="ghost" data-example="<?= h($example) ?>">Beispiel nur laden</button>
        <button type="submit">Pruefen</button>
      </div>
    </div>
  </form>

  <?php if ($submitted): ?>
    <?php if ($results === []): ?>
      <p class="empty">Keine Datensaetze erkannt.</p>
    <?php else: ?>
      <section class="summary">
        <span class="pill total"><?= count($results) ?> geprueft</span>
        <span class="pill ok"><?= $counts['ok'] ?> konform</span>
        <span class="pill warning"><?= $counts['warning'] ?> mit Hinweis</span>
        <span class="pill error"><?= $counts['error'] ?> fehlerhaft</span>
        <form method="post" class="export">
          <input type="hidden" name="input_kind" value="<?= h($inputKind) ?>">
          <textarea name="addresses" hidden><?= h($rawInput) ?></textarea>
          <button type="submit" name="action" value="export" class="ghost">Pruefbericht als CSV</button>
        </form>
      </section>

      <table class="results">
        <thead>
          <tr><th>#</th><th>Status</th><th>Eingabe</th><th>Befund</th><th>Korrekturvorschlag</th></tr>
        </thead>
        <tbody>
        <?php foreach ($results as $i => $r): ?>
          <tr class="st-<?= h($r['status']) ?>">
            <td class="num"><?= $i + 1 ?></td>
            <td><span class="badge b-<?= h($r['status']) ?>"><?= ['ok'=>'OK','warning'=>'Hinweis','error'=>'Fehler'][$r['status']] ?></span></td>
            <td class="mono"><?= nl2br(h($r['input'])) ?></td>
            <td>
              <?php if ($r['messages'] === []): ?>
                <span class="ok-msg">Normgerecht.</span>
              <?php else: ?>
                <ul class="msgs">
                  <?php foreach ($r['messages'] as $m): ?>
                    <?php [$catLabel, $catSlug] = msgCategory($m['code']); ?>
                    <li class="lvl-<?= h($m['level']) ?>"><?php if ($catLabel !== ''): ?><span class="tag tag-<?= h($catSlug) ?>"><?= h($catLabel) ?></span> <?php endif; ?><?= h($m['msg']) ?></li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
            </td>
            <td class="mono corrected"><?= nl2br(h($r['corrected'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  <?php endif; ?>
</main>

<footer>
  <p>Regelwerk abgeleitet aus DIN 5008 (Fassung ab 2020) und den Vorgaben der Deutschen Post fuer automationsfaehige Briefsendungen. PLZ-Daten: GeoNames (gemeinfrei), offline eingebettet.</p>
</footer>
<script>
(() => {
  const form = document.getElementById('validateForm');
  const actionInput = document.getElementById('mainAction');
  const addressInput = document.getElementById('addresses');
  const csvInput = document.getElementById('csv');
  const dropzone = document.getElementById('csvDropzone');
  if (!form || !addressInput || !csvInput || !dropzone || !actionInput) {
    return;
  }

  const setValidateAction = () => {
    actionInput.value = 'validate';
  };

  const fillExample = (value, autoSubmit) => {
    if (!value) {
      return;
    }
    addressInput.value = value;
    setValidateAction();
    if (autoSubmit) {
      form.requestSubmit();
    }
  };

  document.querySelectorAll('[data-example]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const value = btn.getAttribute('data-example') || '';
      const autoValidate = btn.getAttribute('data-autovalidate') === '1';
      fillExample(value, autoValidate);
    });
  });

  const isCsv = (file) => file && /\.csv$/i.test(file.name);

  const assignCsvAndSubmit = (file) => {
    if (!isCsv(file)) {
      window.alert('Bitte eine .csv Datei auswaehlen.');
      return;
    }
    const dt = new DataTransfer();
    dt.items.add(file);
    csvInput.files = dt.files;
    setValidateAction();
    form.requestSubmit();
  };

  dropzone.addEventListener('click', () => csvInput.click());
  dropzone.addEventListener('keydown', (ev) => {
    if (ev.key === 'Enter' || ev.key === ' ') {
      ev.preventDefault();
      csvInput.click();
    }
  });

  csvInput.addEventListener('change', () => {
    const file = csvInput.files && csvInput.files[0];
    if (file) {
      assignCsvAndSubmit(file);
    }
  });

  ['dragenter', 'dragover'].forEach((name) => {
    dropzone.addEventListener(name, (ev) => {
      ev.preventDefault();
      dropzone.classList.add('is-dragover');
    });
  });

  ['dragleave', 'drop'].forEach((name) => {
    dropzone.addEventListener(name, (ev) => {
      ev.preventDefault();
      dropzone.classList.remove('is-dragover');
    });
  });

  dropzone.addEventListener('drop', (ev) => {
    const files = ev.dataTransfer && ev.dataTransfer.files;
    const file = files && files[0];
    if (file) {
      assignCsvAndSubmit(file);
    }
  });
})();
</script>
</body>
</html>
