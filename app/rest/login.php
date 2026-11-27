<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
dhsLoadRootEnv();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'message' => 'Method not allowed',
    ]);
}

$raw = file_get_contents('php://input');
$body = json_decode($raw ?: '', true);

if (!is_array($body)) {
    respond(400, [
        'message' => 'Invalid JSON body',
    ]);
}

$email = trim((string)($body['email'] ?? ''));
$password = (string)($body['password'] ?? '');

if ($email === '' || $password === '') {
    respond(400, [
        'message' => 'email and password are required',
    ]);
}

$dbHost = getenv('DHS_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('DHS_DB_PORT') ?: '3306';
$dbName = getenv('DHS_DB_NAME') ?: '';
$dbUser = getenv('DHS_DB_USER') ?: '';
$dbPass = getenv('DHS_DB_PASS') ?: '';

if ($dbName === '' || $dbUser === '' || $dbPass === '') {
    respond(500, [
        'message' => 'Database credentials are not configured',
    ]);
}

$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $stmt = $pdo->prepare(
        'SELECT uid, id, userid, email, firstname, lastname, password, role, street, streetno, zipcode, city, country, timestamp
         FROM user
         WHERE email = :email
         LIMIT 1'
    );
    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch();

    if (!$user || !passwordMatches((string)$user['password'], $password)) {
        respond(401, [
            'message' => 'Invalid credentials',
        ]);
    }

    if (passwordNeedsMigration((string)$user['password'], $password)) {
        $rehash = $pdo->prepare(
            'UPDATE user
             SET password = :password
             WHERE uid = :uid'
        );
        $rehash->execute([
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'uid' => $user['uid'],
        ]);
    }

    $token = bin2hex(random_bytes(32));

    $update = $pdo->prepare(
        'UPDATE user
         SET access_token = :token, token_type = :token_type
         WHERE uid = :uid'
    );
    $update->execute([
        'token' => $token,
        'token_type' => 'Bearer',
        'uid' => $user['uid'],
    ]);

    $street = trim(((string)($user['street'] ?? '')) . ' ' . ((string)($user['streetno'] ?? '')));
    $memberSinceSource = (string)($user['timestamp'] ?? '');
    $memberSince = $memberSinceSource !== '' ? date(DATE_ATOM, strtotime($memberSinceSource)) : date(DATE_ATOM);

    respond(200, [
        'token' => $token,
        'member' => [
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
        ],
    ]);
} catch (Throwable $e) {
    error_log('login.php error: ' . $e->getMessage());
    respond(500, [
        'message' => 'Internal server error',
    ]);
}

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function passwordMatches(string $storedHash, string $plainPassword): bool
{
    if ($storedHash === '') {
        return false;
    }

    if (str_starts_with($storedHash, '$2y$') || str_starts_with($storedHash, '$2a$') || str_starts_with($storedHash, '$argon2')) {
        return password_verify($plainPassword, $storedHash);
    }

    return hash_equals($storedHash, $plainPassword);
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

function passwordNeedsMigration(string $storedHash, string $plainPassword): bool
{
    if ($storedHash === '') {
        return false;
    }

    if (!isPasswordHash($storedHash)) {
        return hash_equals($storedHash, $plainPassword);
    }

    return password_needs_rehash($storedHash, PASSWORD_DEFAULT);
}

function isPasswordHash(string $value): bool
{
    return str_starts_with($value, '$2y$')
        || str_starts_with($value, '$2a$')
        || str_starts_with($value, '$argon2');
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
