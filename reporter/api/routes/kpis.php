<?php
requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError(405, 'Method not allowed');
}

$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('yesterday'));
$dateTo   = $_GET['to']   ?? date('Y-m-d', strtotime('yesterday'));

// Validate date format
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    jsonError(400, 'Ungültiges Datumsformat (YYYY-MM-DD erwartet)');
}

try {
    $db = getDb();

    // New members
    $stmt = $db->prepare(
        "SELECT COUNT(*) AS count
         FROM frbobject
         WHERE source_name LIKE '%live_Mitglied%'
           AND DATE(timestamp) BETWEEN :from AND :to"
    );
    $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
    $members = (int)$stmt->fetchColumn();

    // Donors + donation sum
    $stmt = $db->prepare(
        "SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total
         FROM frbobject
         WHERE source_name LIKE '%live_Spende%'
           AND DATE(timestamp) BETWEEN :from AND :to"
    );
    $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
    $donations = $stmt->fetch();

    // Orders sum
    $stmt = $db->prepare(
        "SELECT COUNT(*) AS count, COALESCE(SUM(betrag), 0) AS total
         FROM z2
         WHERE DATE(timestamp) BETWEEN :from AND :to"
    );
    $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
    $orders = $stmt->fetch();

    jsonResponse([
        'period' => ['from' => $dateFrom, 'to' => $dateTo],
        'members' => [
            'count' => $members,
        ],
        'donations' => [
            'count' => (int)$donations['count'],
            'total' => (float)$donations['total'],
        ],
        'orders' => [
            'count' => (int)$orders['count'],
            'total' => (float)$orders['total'],
        ],
    ]);
} catch (PDOException $e) {
    jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
}
