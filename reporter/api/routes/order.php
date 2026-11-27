<?php
requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError(405, 'Method not allowed');
}

$identifikation = trim($_GET['identifikation'] ?? '');
if ($identifikation === '') {
    jsonError(400, 'Parameter identifikation fehlt');
}

try {
    $db   = getDb();
    $stmt = $db->prepare("SELECT * FROM z2 WHERE identifikation = :id ORDER BY timestamp DESC LIMIT 1");
    $stmt->execute([':id' => $identifikation]);
    $row  = $stmt->fetch();

    if (!$row) {
        jsonError(404, 'Bestellung nicht gefunden');
    }

    jsonResponse($row);
} catch (PDOException $e) {
    jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
}
