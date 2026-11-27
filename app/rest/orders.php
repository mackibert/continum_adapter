<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
dhsLoadRootEnv();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST', 'PATCH'], true)) {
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

    $auth = authenticateUser($pdo);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $id = trim((string)($_GET['id'] ?? ''));
    $action = strtolower(trim((string)($_GET['action'] ?? '')));

    if ($method === 'GET' && $id === '') {
        respond(200, listOrders($pdo, $auth));
    }

    if ($method === 'GET' && $id !== '') {
        $order = getOrderById($pdo, $auth, $id);
        if ($order === null) {
            respond(404, ['message' => 'Order not found']);
        }
        respond(200, $order);
    }

    if ($method === 'POST') {
        $created = createOrder($pdo, $auth);
        respond(201, $created);
    }

    if ($method === 'PATCH' && $action === 'cancel' && $id !== '') {
        cancelOrder($pdo, $auth, $id);
        respond(204, []);
    }

    respond(400, ['message' => 'Invalid request']);
} catch (Throwable $e) {
    error_log('orders.php error: ' . $e->getMessage());
    respond(500, ['message' => 'Internal server error']);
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

function listOrders(PDO $pdo, array $auth): array
{
    $sql =
        'SELECT *
         FROM z2
         WHERE email = :email OR (mnr IS NOT NULL AND mnr <> "" AND mnr = :mnr)
         ORDER BY timestamp DESC, id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'email' => (string)($auth['email'] ?? ''),
        'mnr' => (string)($auth['userid'] ?? ''),
    ]);

    $rows = $stmt->fetchAll();
    if (!$rows) {
        return [];
    }

    return array_map(static fn(array $row): array => mapOrder($row), $rows);
}

function getOrderById(PDO $pdo, array $auth, string $id): ?array
{
    $sql =
        'SELECT *
         FROM z2
         WHERE id = :id
           AND (email = :email OR (mnr IS NOT NULL AND mnr <> "" AND mnr = :mnr))
         LIMIT 1';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'id' => $id,
        'email' => (string)($auth['email'] ?? ''),
        'mnr' => (string)($auth['userid'] ?? ''),
    ]);

    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    return mapOrder($row);
}

function createOrder(PDO $pdo, array $auth): array
{
    $raw = file_get_contents('php://input');
    $body = json_decode($raw ?: '', true);

    if (!is_array($body)) {
        respond(400, ['message' => 'Invalid JSON body']);
    }

    $items = $body['items'] ?? null;
    if (!is_array($items) || count($items) === 0) {
        respond(400, ['message' => 'items are required']);
    }

    $normalizedItems = [];
    $totalQty = 0;

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        $articleId = trim((string)($item['articleId'] ?? ''));
        $qty = (int)($item['qty'] ?? 0);

        if ($articleId === '' || $qty <= 0) {
            continue;
        }

        $normalizedItems[] = [
            'articleId' => $articleId,
            'qty' => $qty,
        ];
        $totalQty += $qty;
    }

    if (count($normalizedItems) === 0) {
        respond(400, ['message' => 'items are invalid']);
    }

    $ident = 'APP-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    $payload = json_encode($normalizedItems, JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        $payload = '[]';
    }

    $insert = $pdo->prepare(
        'INSERT INTO z2 (
            email,
            mnr,
            identifikation,
            anzahlprivate,
            betrag,
            medium,
            firmaprivat,
            vorname,
            nachname,
            strasse,
            plz,
            ort,
            land,
            weitere_bestellungen,
            bearbeitet,
            timestamp
         ) VALUES (
            :email,
            :mnr,
            :identifikation,
            :anzahlprivate,
            :betrag,
            :medium,
            :firmaprivat,
            :vorname,
            :nachname,
            :strasse,
            :plz,
            :ort,
            :land,
            :weitere_bestellungen,
            :bearbeitet,
            NOW()
         )'
    );

    $insert->execute([
        'email' => (string)($auth['email'] ?? ''),
        'mnr' => (string)($auth['userid'] ?? ''),
        'identifikation' => $ident,
        'anzahlprivate' => $totalQty,
        'betrag' => 0,
        'medium' => 'app',
        'firmaprivat' => 'privat',
        'vorname' => (string)($auth['firstname'] ?? ''),
        'nachname' => (string)($auth['lastname'] ?? ''),
        'strasse' => '',
        'plz' => '',
        'ort' => '',
        'land' => '',
        'weitere_bestellungen' => substr($payload, 0, 255),
        'bearbeitet' => 'offen',
    ]);

    $newId = (string)$pdo->lastInsertId();
    $created = getOrderById($pdo, $auth, $newId);

    if ($created === null) {
        respond(500, ['message' => 'Could not load created order']);
    }

    return $created;
}

function cancelOrder(PDO $pdo, array $auth, string $id): void
{
    $exists = getOrderById($pdo, $auth, $id);
    if ($exists === null) {
        respond(404, ['message' => 'Order not found']);
    }

    $stmt = $pdo->prepare(
        'UPDATE z2
         SET bearbeitet = :bearbeitet
         WHERE id = :id
           AND (email = :email OR (mnr IS NOT NULL AND mnr <> "" AND mnr = :mnr))'
    );

    $stmt->execute([
        'bearbeitet' => 'storniert',
        'id' => $id,
        'email' => (string)($auth['email'] ?? ''),
        'mnr' => (string)($auth['userid'] ?? ''),
    ]);
}

function mapOrder(array $row): array
{
    $status = mapOrderStatus((string)($row['bearbeitet'] ?? ''), (string)($row['transferred'] ?? ''));
    $total = (float)($row['betrag'] ?? 0);

    $timestamp = (string)($row['timestamp'] ?? '');
    $date = $timestamp !== '' ? date(DATE_ATOM, strtotime($timestamp)) : date(DATE_ATOM);

    $items = mapOrderItems($row, $total);

    return [
        'id' => (string)($row['id'] ?? ''),
        'orderNumber' => (string)($row['identifikation'] ?? ('Z2-' . (string)($row['id'] ?? ''))),
        'date' => $date,
        'status' => $status,
        'total' => $total,
        'items' => $items,
        'shippingAddress' => [
            'street' => trim(((string)($row['strasse'] ?? '')) . ' ' . ((string)($row['hausnummer_alt'] ?? ''))),
            'zip' => (string)($row['plz'] ?? ''),
            'city' => (string)($row['ort'] ?? ''),
            'country' => (string)($row['land'] ?? ''),
        ],
    ];
}

function mapOrderItems(array $row, float $total): array
{
    $raw = (string)($row['weitere_bestellungen'] ?? '');
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && count($decoded) > 0) {
            $items = [];
            foreach ($decoded as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $articleId = (string)($item['articleId'] ?? '');
                $qty = max((int)($item['qty'] ?? 1), 1);
                $unitPrice = (float)($item['unitPrice'] ?? 0);
                $title = (string)($item['title'] ?? ($articleId !== '' ? 'Artikel ' . $articleId : 'Artikel'));

                $items[] = [
                    'articleId' => $articleId !== '' ? $articleId : 'n/a',
                    'title' => $title,
                    'qty' => $qty,
                    'unitPrice' => $unitPrice,
                ];
            }

            if (count($items) > 0) {
                return $items;
            }
        }
    }

    $qty = max((int)($row['anzahlprivate'] ?? 1), 1);
    $unitPrice = $total > 0 ? round($total / $qty, 2) : 0.0;

    return [[
        'articleId' => (string)($row['mediumcodierung'] ?? 'n/a'),
        'title' => (string)($row['medium'] ?? 'Bestellung'),
        'qty' => $qty,
        'unitPrice' => $unitPrice,
    ]];
}

function mapOrderStatus(string $bearbeitet, string $transferred): string
{
    $state = strtolower(trim($bearbeitet));
    $transfer = strtolower(trim($transferred));

    if (str_contains($state, 'storno')) {
        return 'storniert';
    }

    if (str_contains($state, 'geliefert') || str_contains($state, 'zugestellt')) {
        return 'geliefert';
    }

    if (str_contains($state, 'versand') || str_contains($state, 'versendet') || $transfer === '1' || $transfer === 'yes' || $transfer === 'true') {
        return 'versendet';
    }

    if (str_contains($state, 'bestaetigt') || str_contains($state, 'bestatigt') || str_contains($state, 'bearbeitet')) {
        return 'bestaetigt';
    }

    return 'offen';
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

function respond(int $status, array $payload): void
{
    http_response_code($status);
    if ($status !== 204) {
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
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
