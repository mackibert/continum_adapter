<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

$id = (int)($_GET['id'] ?? 15387202);
if ($id <= 0) {
    http_response_code(400);
    exit('Invalid ID');
}

/* Consultation */
$stmt = db()->prepare("SELECT * FROM consultation WHERE id = ?");
$stmt->execute([$id]);
$consultation = $stmt->fetch();
if (!$consultation) {
    http_response_code(404);
    exit('Not found');
}

$cid   = (string)$consultation['id'];
$uuid  = (string)($consultation['consultationuuid'] ?? '');

/* Files */
$stmt = db()->prepare("
    SELECT * FROM consultation_file
    WHERE consultationid = ? OR (? <> '' AND consultationid = ?)
");
$stmt->execute([$cid, $uuid, $uuid]);
$files = $stmt->fetchAll();

/* Diagnoses */
$stmt = db()->prepare("
    SELECT
        id,
        consultationid,
        CONVERT(consultation_diagnosetext USING utf8mb4) AS consultation_diagnosetext,
        consultation_timestamp,
        determination,
        diagnose
    FROM consultation_diagnose
    WHERE consultationid = ? OR (? <> '' AND consultationid = ?)
");
$stmt->execute([$cid, $uuid, $uuid]);
$diagnoses = $stmt->fetchAll();

/* Medications */
$stmt = db()->prepare("
    SELECT
        id,
        consultationid,
        CONVERT(consultation_medication USING utf8mb4) AS consultation_medication,
        consultation_dose,
        dose,
        medicine
    FROM consultation_medication
    WHERE consultationid = ? OR (? <> '' AND consultationid = ?)
");
$stmt->execute([$cid, $uuid, $uuid]);
$medications = $stmt->fetchAll();
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<title>Consultation #<?= $id ?></title>
<style>
body { font-family: system-ui; margin: 24px; }
pre { background: #111; color: #eee; padding: 14px; border-radius: 10px; }
a.btn { padding: 6px 10px; border: 1px solid #aaa; border-radius: 6px; text-decoration: none; }
</style>
</head>
<body>

<a class="btn" href="consultations.php">← Zurück</a>

<h1>Consultation #<?= $id ?></h1>

<h2>Consultation</h2>
<pre><?= json_encode($consultation, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?></pre>

<h2>Dateien (<?= count($files) ?>)</h2>
<pre><?= json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?></pre>

<h2>Diagnosen (<?= count($diagnoses) ?>)</h2>
<pre><?= json_encode($diagnoses, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?></pre>

<h2>Medikation (<?= count($medications) ?>)</h2>
<pre><?= json_encode($medications, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?></pre>

</body>
</html>
