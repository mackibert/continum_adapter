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

    $token = bearerToken();
    if ($token === '') {
        respond(401, ['message' => 'Unauthorized']);
    }

    $stmt = $pdo->prepare(
        'SELECT uid, id, userid, email, firstname, lastname, role, street, streetno, zipcode, city, country, timestamp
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

    $street = trim(((string)($user['street'] ?? '')) . ' ' . ((string)($user['streetno'] ?? '')));
    $memberSinceSource = (string)($user['timestamp'] ?? '');
    $memberSince = $memberSinceSource !== '' ? date(DATE_ATOM, strtotime($memberSinceSource)) : date(DATE_ATOM);

    respond(200, [
        'id' => (string)($user['id'] ?? $user['uid']),
        'memberNumber' => (string)($user['userid'] ?? $user['uid']),
        'firstName' => (string)($user['firstname'] ?? ''),
        'lastName' => (string)($user['lastname'] ?? ''),
        'email' => (string)($user['email'] ?? ''),
        'address' => [
            'street' => $street,
            'zip' => (string)($user['zipcode'] ?? ''),
            'city' => (string)($user['city'] ?? ''),
            'country' => (string)($user['country'] ?? ''),
        ],
        'memberSince' => $memberSince,
        'membershipType' => mapMembershipType((string)($user['role'] ?? '')),
    ]);
} catch (Throwable $e) {
    error_log('members-me.php error: ' . $e->getMessage());
    respond(500, ['message' => 'Internal server error']);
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
        $apacheHeaders = apache_request_headers();
        $headers[] = (string)($apacheHeaders['Authorization'] ?? $apacheHeaders['authorization'] ?? '');
    }

    foreach ($headers as $header) {
        if ($header !== '' && preg_match('/Bearer\s+(.*)$/i', $header, $matches) === 1) {
            return trim((string)$matches[1]);
        }
    }

    return '';
}

function mapMembershipType(string $role): string
{
    $normalized = strtolower(trim($role));

    if (str_contains($normalized, 'ehren')) {
        return 'ehrenmitglied';
    }

    if (str_contains($normalized, 'foerder') || str_contains($normalized, 'förder')) {
        return 'foerder';
    }

    return 'standard';
}

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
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

        $key = trim($parts[0]);
        $value = trim($parts[1]);
        if ($key === '') {
            continue;
        }

        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) || (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            $value = substr($value, 1, -1);
        }

        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
