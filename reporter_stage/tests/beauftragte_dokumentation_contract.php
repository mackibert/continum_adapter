<?php
declare(strict_types=1);
require_once __DIR__ . '/../beauftragte_dokumentation_data.php';
require_once __DIR__ . '/../beauftragte_dokumentation_graph.php';
function docCheck(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = ['ba' => ['memberid', 'baid', 'email', 'password'], 'landkreise' => ['BLKR', 'B_NR'],
    'ap' => ['ID', 'memberid', 'blkr', 'kennzeichen'], 'baorder' => ['ID', 'kdnr', 'plakate_zahl']];
foreach ($schema as $table => $columns) {
    $db->exec('CREATE TABLE `' . $table . '` (' . implode(',', array_map(static fn(string $column): string => '`' . $column . '` TEXT', $columns)) . ')');
}
$db->exec("INSERT INTO ba VALUES ('00123','70001','test@example.org','never-export');
    INSERT INTO landkreise VALUES ('77','70001');
    INSERT INTO ap VALUES ('1','900','77','A');
    INSERT INTO ap VALUES ('2','901','177','A');
    INSERT INTO baorder VALUES ('1','00123','0');
    INSERT INTO baorder VALUES ('2','900','3');
    INSERT INTO baorder VALUES ('3','901','2')");
$report = baDocCollect($db, '00123', $schema);
docCheck($report['member_number'] === '00123', 'leading zeros preserved');
docCheck(!str_contains(json_encode($report), 'never-export'), 'secrets not queried/exported');
docCheck($report['sections']['baorder']['total'] === 1, 'own zero-quantity orders retained');
docCheck($report['sections']['regional_ap']['total'] === 1, 'exact district match no substring');
docCheck($report['sections']['regional_baorder']['rows'][0]['kdnr'] === '900', 'regional orders follow AP memberid');
docCheck($report['sections']['babaskets']['status'] === 'unavailable', 'missing tables visible');
docCheck($report['sections']['email_orders']['status'] === 'unavailable', 'missing legacy table visible');
try { baDocCollect($db, "1' OR 1=1", $schema); throw new RuntimeException('Invalid member accepted'); }
catch (InvalidArgumentException) {}
$db->exec("INSERT INTO ba VALUES ('00123','70002','other@example.org','hidden')");
docCheck(baDocCollect($db, '00123', $schema)['sections']['ba']['total'] === 2, 'duplicate member matches retained');
foreach (['password', 'passwort', 'access_token', 'salt', 'optincode'] as $field) docCheck(baDocSecret($field), 'secret field hidden');
$insert = $db->prepare('INSERT INTO baorder VALUES (?, ?, ?)');
for ($index = 4; $index <= 504; $index++) $insert->execute([(string)$index, '00123', '0']);
$large = baDocCollect($db, '00123', $schema);
docCheck($large['sections']['baorder']['total'] === 502, 'exact count retained above display cap');
docCheck(count($large['sections']['baorder']['rows']) === 500 && $large['sections']['baorder']['truncated'], 'large report clearly truncated');
docCheck(baDocRead($db, 'ap', ['blkr' => []], 'test', $schema)['status'] === 'not_linked', 'empty keys never load all rows');
docCheck(!str_contains($large['sections']['ba']['sql'], '`password`'), 'secret columns excluded in SQL');
function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function layoutStart(...$arguments): void {}
function layoutEnd(): void {}
$report = $large;
$report['database'] = 'isolated-test';
$report['sections']['ba']['rows'][0]['email'] = '<img src=x onerror=alert(1)>';
foreach ($report['sections']['ba']['rows'] as &$testRow) {
    $testRow['empty_test'] = null;
    $testRow['zero_test'] = '0';
}
unset($testRow);
$member = '00123';
$year = null;
$error = '';
$labels = [];
$pageSource = file_get_contents(__DIR__ . '/../beauftragte_dokumentation.php');
$renderStart = strpos($pageSource, "layoutStart('Beauftragten-Dokumentation'");
docCheck($renderStart !== false, 'render boundary found');
ob_start();
eval(substr($pageSource, $renderStart));
$html = ob_get_clean();
docCheck(str_contains($html, '&lt;img src=x onerror=alert(1)&gt;'), 'dataset HTML escaped');
docCheck(!str_contains($html, '<img src=x'), 'dataset cannot inject HTML');
docCheck(str_contains($html, 'download=json') && str_contains($html, 'isolated-test'), 'download and database context rendered');
docCheck(!str_contains($html, 'never-export'), 'render excludes credential values');
docCheck(str_contains($html, '<th class="ba-doc-empty">empty_test</th>'), 'empty column hidden initially');
docCheck(str_contains($html, '<th class="">zero_test</th>'), 'zero is populated data');
docCheck(str_contains($html, 'id="ba-doc-empty-toggle"'), 'full data toggle available');
docCheck(str_contains($html, '<svg class="ba-doc-graph"'), 'relationship graph rendered');
docCheck(str_contains($html, 'href="#ba-doc-regional_ap"'), 'graph links to regional data');
docCheck(str_contains($html, 'Kein Suchschluessel') || str_contains($html, 'Nicht verfuegbar'), 'graph distinguishes missing data');
preg_match('/id="ba-doc-ba"[\s\S]*?<details class="ba-doc-records" ([^>]*)>/', $html, $smallDetails);
docCheck(isset($smallDetails[1]) && trim($smallDetails[1]) === 'open', 'small dataset displayed directly');
preg_match('/id="ba-doc-baorder"[\s\S]*?<details class="ba-doc-records" ([^>]*)>/', $html, $largeDetails);
docCheck(isset($largeDetails[1]) && trim($largeDetails[1]) === '', 'large dataset collapsed');
foreach ([10 => true, 11 => false] as $total => $openExpected) {
    $report['sections']['ba']['total'] = $total;
    ob_start();
    eval(substr($pageSource, $renderStart));
    $boundaryHtml = ob_get_clean();
    preg_match('/id="ba-doc-ba"[\s\S]*?<details class="ba-doc-records" ([^>]*)>/', $boundaryHtml, $boundaryDetails);
    docCheck(isset($boundaryDetails[1]) && (trim($boundaryDetails[1]) === 'open') === $openExpected, 'ten-entry boundary');
}
if (in_array('--pdf-preview', $argv ?? [], true)) {
    $preview = __DIR__ . '/ba-documentation-pdf-preview.html';
    file_put_contents($preview, '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><base href="../"><title>PDF-Test</title></head><body>' . $html . '</body></html>');
    echo 'PDF preview: ' . $preview . "\n";
}
if (in_array('--preview', $argv ?? [], true)) {
    $preview = __DIR__ . '/ba-documentation-preview.html';
    file_put_contents($preview, '<!DOCTYPE html><html lang="de"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:Helvetica,sans-serif;margin:24px"><h1>Beziehungsuebersicht</h1><style>.ba-doc-graph-wrap{overflow-x:auto}.ba-doc-graph{width:100%;min-width:920px;height:auto}</style><div class="ba-doc-graph-wrap">' . baDocGraph($report) . '</div></body></html>');
    echo 'Preview: ' . $preview . "\n";
}
echo "BA documentation contract checks passed.\n";