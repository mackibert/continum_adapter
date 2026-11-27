<?php
declare(strict_types=1);

/**
 * Baut aus streets.updated.csv (OpenPLZ/OSM) einen reinen PHP-Datei-Index:
 *   data/streets.dat      – pro PLZ ein Block "key<TAB>Name" je Zeile
 *   data/streets.pos.php   – return [ 'PLZ' => [offset, length], ... ]
 *
 * Kein SQLite / keine PHP-Erweiterung noetig – laeuft in jeder PHP-Umgebung.
 *
 * Aufruf:  php tools/build_streets.php <pfad/zu/streets.csv> [data-verzeichnis]
 */

require_once __DIR__ . '/../src/StreetRepository.php';

$src    = $argv[1] ?? null;
$outDir = $argv[2] ?? __DIR__ . '/../data';

if ($src === null || !is_readable($src)) {
    fwrite(STDERR, "CSV nicht gefunden. Aufruf: php tools/build_streets.php <streets.csv> [data-verzeichnis]\n");
    exit(1);
}

$datPath = rtrim($outDir, '/') . '/streets.dat';
$posPath = rtrim($outDir, '/') . '/streets.pos.php';
$tmp     = rtrim($outDir, '/') . '/streets.tmp';

// --- 1) CSV -> temp "plz\tkey\tname" (nur gueltige Zeilen) -------------------
$fh = fopen($src, 'rb');
fgetcsv($fh, 0, ',', '"', ''); // Kopfzeile ueberspringen
$tw = fopen($tmp, 'wb');
$read = 0;
while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    $read++;
    $name = trim((string)($r[0] ?? ''));
    $plz  = trim((string)($r[1] ?? ''));
    if ($name === '' || !preg_match('/^\d{5}$/', $plz)) {
        continue;
    }
    $key = StreetRepository::normalizeKey($name);
    if ($key === '') {
        continue;
    }
    $name = str_replace(["\t", "\n", "\r"], ' ', $name);
    fwrite($tw, $plz . "\t" . $key . "\t" . $name . "\n");
}
fclose($fh);
fclose($tw);
fwrite(STDERR, "Gelesen: {$read} CSV-Zeilen\n");

// --- 2) sortieren nach PLZ, dann Key (speicherschonend via System-sort) -----
$sorted = $tmp . '.sorted';
exec('LC_ALL=C sort -t "\t" -k1,1 -k2,2 ' . escapeshellarg($tmp) . ' -o ' . escapeshellarg($sorted), $o, $rc);
if ($rc !== 0) {
    fwrite(STDERR, "sort fehlgeschlagen (rc={$rc}) – Fallback in PHP …\n");
    $lines = file($tmp, FILE_IGNORE_NEW_LINES);
    sort($lines, SORT_STRING);
    file_put_contents($sorted, implode("\n", $lines) . "\n");
    unset($lines);
}

// --- 3) Bloecke schreiben + Positionsindex ----------------------------------
$in  = fopen($sorted, 'rb');
$out = fopen($datPath, 'wb');
$pos = [];
$curPlz = null; $lastKey = null; $buf = ''; $offset = 0; $streets = 0;

$flush = function () use (&$pos, &$curPlz, &$buf, &$offset, $out) {
    if ($curPlz === null || $buf === '') { return; }
    $len = strlen($buf);
    fwrite($out, $buf);
    $pos[$curPlz] = [$offset, $len];
    $offset += $len;
    $buf = '';
};

while (($line = fgets($in)) !== false) {
    $line = rtrim($line, "\r\n");
    if ($line === '') { continue; }
    [$plz, $key, $name] = array_pad(explode("\t", $line, 3), 3, '');
    if ($plz !== $curPlz) {
        $flush();
        $curPlz = $plz; $lastKey = null;
    }
    if ($key === $lastKey) { continue; } // Duplikat (gleiche PLZ+Key)
    $lastKey = $key;
    $buf .= $key . "\t" . $name . "\n";
    $streets++;
}
$flush();
fclose($in);
fclose($out);

// Positionsindex als PHP-Datei (opcache-faehig)
$php = "<?php\n// Auto-generiert von tools/build_streets.php – nicht manuell editieren.\nreturn [\n";
foreach ($pos as $plz => [$off, $len]) {
    $php .= "'{$plz}'=>[{$off},{$len}],\n";
}
$php .= "];\n";
file_put_contents($posPath, $php);

@unlink($tmp);
@unlink($sorted);

fwrite(STDERR, sprintf(
    "Fertig: %d eindeutige Strassen in %d PLZ.\n  %s (%.1f MB)\n  %s\n",
    $streets, count($pos),
    $datPath, filesize($datPath) / 1e6,
    $posPath
));
