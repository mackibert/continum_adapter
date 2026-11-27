<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/wallet/wallet_helpers.php';

// Tabelle beim ersten Aufruf anlegen
try {
    $db = getDb();
    $db->exec("CREATE TABLE IF NOT EXISTS wallet_devices (
        id                        INT AUTO_INCREMENT PRIMARY KEY,
        device_library_identifier VARCHAR(255) NOT NULL,
        push_token                VARCHAR(255) NOT NULL,
        serial_number             VARCHAR(255) NOT NULL,
        pass_type_identifier      VARCHAR(255) NOT NULL,
        pass_version              INT NOT NULL DEFAULT 0,
        registered_at             TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_device_serial (device_library_identifier, serial_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {
    http_response_code(500);
    exit;
}

// ── Router ────────────────────────────────────────────────────────────────────

$method   = $_SERVER['REQUEST_METHOD'];
$rawPath  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path     = preg_replace('#^.*/v1#', '', rawurldecode($rawPath));
$segments = array_values(array_filter(explode('/', $path)));

function walletAuthHeader(): string {
    $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/^ApplePass\s+(\S+)$/i', $hdr, $m) ? $m[1] : '';
}

function verifyWalletAuth(string $serial): bool {
    return hash_equals(walletAuthToken($serial), walletAuthHeader());
}

function walletRespond(int $code, mixed $data = null): never {
    http_response_code($code);
    if ($data !== null) {
        header('Content-Type: application/json');
        echo json_encode($data);
    }
    exit;
}

// POST /v1/log
if ($method === 'POST' && $segments === ['log']) {
    walletRespond(200);
}

$db = getDb();

// GET /v1/devices/{deviceId}/registrations/{passTypeId}[?passesUpdatedSince=tag]
if ($method === 'GET' && count($segments) === 4
    && $segments[0] === 'devices' && $segments[2] === 'registrations') {

    [$deviceId, $passTypeId] = [$segments[1], $segments[3]];
    $since = (int)($_GET['passesUpdatedSince'] ?? 0);

    $row = $db->prepare("SELECT serial_number FROM wallet_devices WHERE device_library_identifier = ? LIMIT 1");
    $row->execute([$deviceId]);
    $reg = $row->fetch(PDO::FETCH_ASSOC);
    if (!$reg || !verifyWalletAuth($reg['serial_number'])) walletRespond(401);

    $stmt = $db->prepare(
        "SELECT serial_number FROM wallet_devices
          WHERE device_library_identifier = ? AND pass_type_identifier = ? AND pass_version > ?"
    );
    $stmt->execute([$deviceId, $passTypeId, $since]);
    $serials = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($serials)) walletRespond(204);
    walletRespond(200, ['serialNumbers' => $serials, 'lastUpdated' => (string)time()]);
}

// POST /v1/devices/{deviceId}/registrations/{passTypeId}/{serial}
if ($method === 'POST' && count($segments) === 5
    && $segments[0] === 'devices' && $segments[2] === 'registrations') {

    [$deviceId, $passTypeId, $serial] = [$segments[1], $segments[3], $segments[4]];
    if (!verifyWalletAuth($serial)) walletRespond(401);

    $body      = json_decode(file_get_contents('php://input'), true) ?? [];
    $pushToken = trim($body['pushToken'] ?? '');
    if ($pushToken === '') walletRespond(400, ['error' => 'pushToken fehlt']);

    $stmt = $db->prepare(
        "INSERT INTO wallet_devices
             (device_library_identifier, push_token, serial_number, pass_type_identifier)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE push_token = VALUES(push_token)"
    );
    $stmt->execute([$deviceId, $pushToken, $serial, $passTypeId]);

    walletRespond($stmt->rowCount() > 0 ? 201 : 200);
}

// DELETE /v1/devices/{deviceId}/registrations/{passTypeId}/{serial}
if ($method === 'DELETE' && count($segments) === 5
    && $segments[0] === 'devices' && $segments[2] === 'registrations') {

    [$deviceId, $serial] = [$segments[1], $segments[4]];
    if (!verifyWalletAuth($serial)) walletRespond(401);

    $db->prepare("DELETE FROM wallet_devices WHERE device_library_identifier = ? AND serial_number = ?")
       ->execute([$deviceId, $serial]);

    walletRespond(200);
}

// GET /v1/passes/{passTypeId}/{serial}
if ($method === 'GET' && count($segments) === 3 && $segments[0] === 'passes') {
    $serial = $segments[2];
    if (!verifyWalletAuth($serial)) walletRespond(401);

    if (!preg_match('/^DHS-(\d+)$/', $serial, $m)) walletRespond(400);
    $uid = (int)$m[1];

    $stmt = $db->prepare(
        "SELECT uid, id, firstname, lastname, email, status, timestamp FROM user WHERE uid = ? LIMIT 1"
    );
    $stmt->execute([$uid]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || strtolower(trim($user['status'] ?? '')) !== 'ok') walletRespond(404);

    $pkpass = generatePkpass($user);
    header('Content-Type: application/vnd.apple.pkpass');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s T'));
    echo $pkpass;
    exit;
}

walletRespond(404);
