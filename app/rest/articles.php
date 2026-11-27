<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

loadEnvFile('/data/app/vhosts/adapter/.env');
loadEnvFile(__DIR__ . '/.env');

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

    $category = trim((string)($_GET['category'] ?? ''));
    $search   = trim((string)($_GET['q'] ?? ''));
    $id       = trim((string)($_GET['id'] ?? ''));

    // Single article by ID
    if ($id !== '') {
        $stmt = $pdo->prepare(
            'SELECT * FROM artikel WHERE item_id = :id AND isSichtbar = "x" LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            respond(404, ['message' => 'Article not found']);
        }
        respond(200, mapArticle($row));
    }

    // Categories endpoint
    $path = trim((string)($_SERVER['PATH_INFO'] ?? $_SERVER['REQUEST_URI'] ?? ''));
    if (str_ends_with($path, '/categories') || isset($_GET['categories'])) {
        $stmt = $pdo->query(
            'SELECT DISTINCT category FROM artikel WHERE isSichtbar = "x" AND category <> "" ORDER BY category'
        );
        $cats = $stmt->fetchAll(PDO::FETCH_COLUMN);
        respond(200, array_values((array)$cats));
    }

    // Article list
    $where  = ['isSichtbar = "x"'];
    $params = [];

    if ($category !== '') {
        $where[]              = 'category = :category';
        $params['category']   = $category;
    }

    if ($search !== '') {
        $where[]           = '(name LIKE :q OR description LIKE :q)';
        $params['q']       = '%' . $search . '%';
    }

    $sql  = 'SELECT * FROM artikel';
    $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY category, name';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    respond(200, array_map(static fn(array $r): array => mapArticle($r), $rows));

} catch (Throwable $e) {
    error_log('articles.php error: ' . $e->getMessage());
    // Return empty list rather than 500 so the app stays functional
    respond(200, []);
}

// ── helpers ──────────────────────────────────────────────────────────────────

function mapArticle(array $row): array
{
    $price     = (float)($row['price'] ?? 0);
    $isFree    = ($row['isFreeForMembers'] ?? $row['free_for_members'] ?? '0') === '1'
                 || strtolower((string)($row['freedownload'] ?? '')) === 'x';
    $imageUrl  = (string)($row['imagename'] ?? $row['image_url'] ?? '');
    $pdfFile   = trim((string)($row['downloadfile'] ?? ''));
    $isPdf     = strtolower((string)($row['isPDF'] ?? '')) === 'x' && $pdfFile !== '';
    $pdfUrl    = $isPdf
        ? 'https://www.herzstiftung.de/sites/default/files/pdfs/' . $pdfFile . '.pdf'
        : null;

    return [
        'id'              => (string)($row['item_id'] ?? $row['id'] ?? ''),
        'title'           => (string)($row['name'] ?? ''),
        'description'     => (string)($row['description'] ?? ''),
        'imageUrl'        => $imageUrl,
        'price'           => $price,
        'category'        => (string)($row['category'] ?? ''),
        'isFreeForMembers'=> $isFree,
        'stock'           => (int)($row['stock'] ?? 99),
        'unit'            => (string)($row['unit'] ?? 'Exemplar'),
        'pdfUrl'          => $pdfUrl,
    ];
}

function authenticateUser(PDO $pdo): array
{
    $token = bearerToken();
    if ($token === '') {
        respond(401, ['message' => 'Unauthorized']);
    }

    $stmt = $pdo->prepare(
        'SELECT uid, id, userid, email, firstname, lastname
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

