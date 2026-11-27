<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/wallet/wallet_helpers.php';
requireLogin();

$uid = trim($_GET['uid'] ?? '');
$id  = trim($_GET['id']  ?? '');

if (!$uid && !$id) {
    http_response_code(400);
    die('Parameter uid oder id erforderlich.');
}

try {
    $db = getDb();
    if ($uid) {
        $stmt = $db->prepare(
            "SELECT uid, id, firstname, lastname, email, status, timestamp
             FROM user WHERE uid = ? LIMIT 1"
        );
        $stmt->execute([(int)$uid]);
    } else {
        $stmt = $db->prepare(
            "SELECT uid, id, firstname, lastname, email, status, timestamp
             FROM user WHERE id = ? ORDER BY timestamp DESC LIMIT 1"
        );
        $stmt->execute([$id]);
    }
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        http_response_code(404);
        die('Mitglied nicht gefunden.');
    }
    if (strtolower(trim($user['status'] ?? '')) !== 'ok') {
        http_response_code(403);
        die('Pass nur für Mitglieder mit Status OK verfügbar.');
    }

    $pkpass   = generatePkpass($user);
    $filename = 'DHS-Mitglied-' . preg_replace('/[^a-z0-9]/i', '-', $user['id'] ?: $user['uid']) . '.pkpass';

    header('Content-Type: application/vnd.apple.pkpass');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pkpass));
    header('Cache-Control: no-cache, no-store, must-revalidate');
    echo $pkpass;

} catch (Throwable $e) {
    http_response_code(500);
    $msg = isAdmin() ? $e->getMessage() : 'Interner Fehler beim Generieren des Passes.';
    die(htmlspecialchars($msg));
}
