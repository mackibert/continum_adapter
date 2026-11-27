<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
dhsLoadRootEnv();

function getDb(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $port = dhsEnvValue('DB_PORT', '3306');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            dhsRequiredEnv('DB_HOST'),
            $port,
            dhsRequiredEnv('DB_NAME')
        );
        $pdo = new PDO($dsn, dhsRequiredEnv('DB_USER'), dhsRequiredEnv('DB_PASS'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function getUsers(): array {
    $users = [];
    foreach (explode(',', dhsEnvValue('USERS', '')) as $entry) {
        $entry = trim($entry);
        if (!$entry || !str_contains($entry, ':')) continue;
        [$username, $hash] = explode(':', $entry, 2);
        $users[trim($username)] = trim($hash);
    }
    return $users;
}

function generateToken(string $username): string {
    $ts = time();
    $secret = dhsRequiredEnv('APP_SECRET');
    $sig = hash_hmac('sha256', $username . ':' . $ts, $secret);
    return base64_encode($username . ':' . $ts . ':' . $sig);
}

function validateToken(string $token): ?string {
    $decoded = base64_decode($token, true);
    if ($decoded === false) return null;
    $parts = explode(':', $decoded, 3);
    if (count($parts) !== 3) return null;
    [$username, $ts, $sig] = $parts;
    $ttl = (int)dhsEnvValue('TOKEN_TTL', '86400');
    if (time() - (int)$ts > $ttl) return null;
    $secret = dhsRequiredEnv('APP_SECRET');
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
