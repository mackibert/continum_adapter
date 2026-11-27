<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
dhsLoadRootEnv();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    respond(405, ['message' => 'Method not allowed']);
}

$dbHost = getenv('DHS_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('DHS_DB_PORT') ?: '3306';
$dbName = getenv('DHS_DB_NAME') ?: '';
$dbUser = getenv('DHS_DB_USER') ?: '';
$dbPass = getenv('DHS_DB_PASS') ?: '';

if ($dbName === '' || $dbUser === '' || $dbPass === '') {
    respond(500, ['message' => 'Database credentials are not configured']);
}

$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    authenticateUser($pdo);

    $id = trim((string)($_GET['id'] ?? ''));

    if ($id !== '') {
        $stmt = $pdo->prepare('SELECT * FROM newsletter WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            respond(404, ['message' => 'Newsletter not found']);
        }
        respond(200, mapNewsletter($row));
    }

    $stmt = $pdo->query(
        'SELECT * FROM newsletter ORDER BY published_at DESC, id DESC'
    );
    $rows = $stmt->fetchAll();

    respond(200, array_map(static fn(array $r): array => mapNewsletter($r), $rows));

} catch (Throwable $e) {
    error_log('newsletters.php error: ' . $e->getMessage());
    // Return empty list rather than 500 so the app stays functional
    // TODO: map to real newsletter table once schema is defined
    respond(200, []);
}

// ── helpers ──────────────────────────────────────────────────────────────────

function mapNewsletter(array $row): array
{
    $publishedAt = (string)($row['published_at'] ?? $row['publishedAt'] ?? '');
    $date = $publishedAt !== '' ? date(DATE_ATOM, strtotime($publishedAt)) : date(DATE_ATOM);

    return [
        'id'          => (string)($row['id'] ?? ''),
        'title'       => (string)($row['title'] ?? ''),
        'publishedAt' => $date,
        'pdfUrl'      => (string)($row['pdf_url'] ?? $row['pdfUrl'] ?? ''),
        'issueNumber' => (string)($row['issue_number'] ?? $row['issueNumber'] ?? ''),
    ];
}

function authenticateUser(PDO $pdo): array
{
    $token = bearerToken();
    if ($token === '') {
        respond(401, ['message' => 'Unauthorized']);
    }

    $stmt = $pdo->prepare(
        'SELECT uid, id, userid, email
         FROM user
         WHERE access_token = :token
            OR access_token = CONCAT("Bearer ", :token)
         LIMIT 1'
    );
    $stmt->execute(['token' => $token]);
    $user = $stmt->fetch();

    if (!$user) {
        respond(401, ['message' => 'Unauthorized']);
    }

    return $user;
}

function bearerToken(): string
{
    $headers = [
        $_SERVER['HTTP_AUTHORIZATION'] ?? '',
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '',
        $_SERVER['Authorization'] ?? '',
    ];

    if (function_exists('getallheaders')) {
        $all = getallheaders();
        $headers[] = (string)($all['Authorization'] ?? $all['authorization'] ?? '');
    }

    if (function_exists('apache_request_headers')) {
        $h = apache_request_headers();
        $headers[] = (string)($h['Authorization'] ?? $h['authorization'] ?? '');
    }

    foreach ($headers as $header) {
        if ($header !== '' && preg_match('/Bearer\s+(.*)$/i', $header, $m) === 1) {
            return trim((string)$m[1]);
        }
    }

    return '';
}

function respond(int $status, array $payload): void
{
    http_response_code($status);
    if ($status !== 204) {
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    exit;
}

function loadEnvFile(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        $parts = explode('=', $trimmed, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $key   = trim($parts[0]);
        $value = trim($parts[1]);
        if ($key === '') {
            continue;
        }

        if ((str_starts_with($value, '"') && str_ends_with($value, '"'))
            || (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            $value = substr($value, 1, -1);
        }

        putenv($key . '=' . $value);
        $_ENV[$key]    = $value;
        $_SERVER[$key] = $value;
    }
}
