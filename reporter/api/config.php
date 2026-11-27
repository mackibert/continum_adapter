<?php

function loadEnv(string $path): void {
    if (!file_exists($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $_ENV[trim($key)] = trim($value);
    }
}

// Zentrale .env als Basis, lokale .env als Override (lokal gewinnt)
loadEnv('/data/app/vhosts/adapter/.env');
loadEnv(__DIR__ . '/.env');

function getDb(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $port = $_ENV['DB_PORT'] ?? '3306';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $_ENV['DB_HOST'] ?? 'localhost',
            $port,
            $_ENV['DB_NAME'] ?? ''
        );
        $pdo = new PDO($dsn, $_ENV['DB_USER'] ?? '', $_ENV['DB_PASS'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function getUsers(): array {
    $users = [];
    foreach (explode(',', $_ENV['USERS'] ?? '') as $entry) {
        $entry = trim($entry);
        if (!$entry || !str_contains($entry, ':')) continue;
        [$username, $hash] = explode(':', $entry, 2);
        $users[trim($username)] = trim($hash);
    }
    return $users;
}

function generateToken(string $username): string {
    $ts = time();
    $secret = $_ENV['APP_SECRET'] ?? 'fallback_secret';
    $sig = hash_hmac('sha256', $username . ':' . $ts, $secret);
    return base64_encode($username . ':' . $ts . ':' . $sig);
}

function validateToken(string $token): ?string {
    $decoded = base64_decode($token, true);
    if ($decoded === false) return null;
    $parts = explode(':', $decoded, 3);
    if (count($parts) !== 3) return null;
    [$username, $ts, $sig] = $parts;
    $ttl = (int)($_ENV['TOKEN_TTL'] ?? 86400);
    if (time() - (int)$ts > $ttl) return null;
    $secret = $_ENV['APP_SECRET'] ?? 'fallback_secret';
    $expected = hash_hmac('sha256', $username . ':' . $ts, $secret);
    if (!hash_equals($expected, $sig)) return null;
    return $username;
}

function requireAuth(): string {
    $headers = getallheaders();
    $auth = $headers['Authorization']
         ?? $headers['authorization']
         ?? $_SERVER['HTTP_AUTHORIZATION']
         ?? '';
    if (!str_starts_with($auth, 'Bearer ')) {
        jsonError(401, 'Nicht authentifiziert');
    }
    $token = substr($auth, 7);
    $user = validateToken($token);
    if ($user === null) {
        jsonError(401, 'Token ungültig oder abgelaufen');
    }
    return $user;
}

function cors(): void {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function jsonResponse(mixed $data, int $code = 200): void {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function jsonError(int $code, string $message): void {
    jsonResponse(['error' => $message], $code);
}
