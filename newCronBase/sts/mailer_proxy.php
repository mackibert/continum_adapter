<?php
declare(strict_types=1);

/**
 * api_user_create.php
 *
 * Erwartet POST:
 * - address   (optional, max 128)
 * - subject   (optional, max 256)
 * - content   (optional, longtext)
 * - checksum  (optional, max 64)  -> falls nicht gesetzt, wird SHA-256 aus address|subject|content erzeugt
 *
 * Response: JSON
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

ini_set('display_errors', '0');         // in Produktion: 0
error_reporting(E_ALL);

if (isset($_SERVER['HTTP_ORIGIN'])) {
    // Decide if the origin in $_SERVER['HTTP_ORIGIN'] is one
    // you want to allow, and if so:
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    header('Access-Control-Allow-Credentials: true');
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
}

// Access-Control headers are received during OPTIONS requests
if ((isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] == 'OPTIONS')) {

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']))
    // may also be using PUT, PATCH, HEAD etc
    {
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    }

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }

    exit(1);
}

/*
// Nur POST erlauben
if ( ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
  http_response_code(405);
  echo json_encode(['ok' => false, 'error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);
  exit;
} else {
  // Test mit statischen Daten (kann später entfernt werden), fülle das POST-Array mit Dummydaten
  //echo "send a POST request with address, subject and content to create a new record.";
  $_POST['address'] = 'test@example.com';
  $_POST['subject'] = 'Test Subject';
  $_POST['content'] = 'This is a test content.';
  $_POST['checksum'] = hash('sha256', ($_POST['address'] ?? '') . '|' . ($_POST['subject'] ?? '') . '|' . ($_POST['content'] ?? ''));
}
*/
// ---- DB KONFIG (bitte anpassen) ----
require_once '/data/app/credentials/cred.php';

/**
 * Hilfsfunktionen
 */
function postString(string $key, ?int $maxLen = null): ?string {
  if (!isset($_POST[$key])) return null;
  $v = trim((string)$_POST[$key]);
  if ($v === '') return null;
  if ($maxLen !== null && mb_strlen($v) > $maxLen) {
    $v = mb_substr($v, 0, $maxLen);
  }
  return $v;
}

$address  = postString('address', 128);
$subject  = postString('subject', 256);
$content  = isset($_POST['content']) ? (string)$_POST['content'] : null; // longtext, keine harte Längenbegrenzung
$content  = ($content !== null && trim($content) !== '') ? $content : null;

$checksum = postString('checksum', 64);
if ($checksum === null) {
  // Stabiler Checksum-Default (64 hex chars)
  $checksum = hash('sha256', ($address ?? '') . '|' . ($subject ?? '') . '|' . ($content ?? ''));
}

// Optional: mindestens 1 Feld muss befüllt sein (sonst "leere" Datensätze)
if ($address === null && $subject === null && $content === null) {
  $address = 'test@example.com';
  $subject = 'Test Subject';
  $content = 'This is a test content.';
  $checksum = hash('sha256', ($address ?? '') . '|' . ($subject ?? '') . '|' . ($content ?? ''));
  //http_response_code(400);
  //echo json_encode(['ok' => false, 'error' => 'no_data_provided'], JSON_UNESCAPED_UNICODE);
  //exit;
} else {
  
}

try {
  $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $dbhost_stage, $dbname_stage);
  $pdo = new PDO($dsn, $dbuser_stage, $dbpassword_stage, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
  ]);

  // Insert (timestamp wird automatisch gesetzt)
  $sql = "INSERT INTO `mailer` (`address`, `subject`, `content`, `checksum`)
          VALUES (:address, :subject, :content, :checksum)";

  $stmt = $pdo->prepare($sql);
  $stmt->execute([
    ':address'  => $address,
    ':subject'  => $subject,
    ':content'  => $content,
    ':checksum' => $checksum,
  ]);

  $newId = (int)$pdo->lastInsertId();

  // Optional: frisch eingefügten Datensatz zurückgeben (inkl. timestamp)
  $row = null;
  $sel = $pdo->prepare("SELECT `id`, `timestamp`, `address`, `subject`, `checksum`
                        FROM `mailer` WHERE `id` = :id");
  $sel->execute([':id' => $newId]);
  $row = $sel->fetch();

  echo json_encode([
    'ok' => true,
    'id' => $newId,
    'record' => $row,
  ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode([
    'ok' => false,
    'error' => 'db_error',
    // in Produktion besser nicht ausgeben:
    'detail' => $e->getMessage(),
  ], JSON_UNESCAPED_UNICODE);
}
