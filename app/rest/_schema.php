<?php
/**
 * Einmal-Diagnose: Tabellenstruktur ausgeben.
 * NACH Nutzung sofort löschen!
 * Aufruf:  http://localhost:8100/app/rest/_schema.php
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
dhsLoadRootEnv();

$host = getenv('DHS_DB_HOST') ?: '127.0.0.1';
$port = getenv('DHS_DB_PORT') ?: '3306';
$name = getenv('DHS_DB_NAME') ?: '';
$user = getenv('DHS_DB_USER') ?: '';
$pass = getenv('DHS_DB_PASS') ?: '';

$pdo = new PDO(
    "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",
    $user, $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$result = [];
foreach ($tables as $table) {
    $cols = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll();
    $result[$table] = array_column($cols, 'Field');
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

function loadEnvFile(string $path): void {
    if (!is_file($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
        $k = trim($k); $v = trim($v);
        if (($v[0] ?? '') === '"' || ($v[0] ?? '') === "'") $v = substr($v, 1, -1);
        putenv("$k=$v"); $_ENV[$k] = $_SERVER[$k] = $v;
    }
}
