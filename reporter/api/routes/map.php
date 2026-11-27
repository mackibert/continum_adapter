<?php
requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError(405, 'Method not allowed');
}

$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('yesterday'));
$dateTo   = $_GET['to']   ?? date('Y-m-d', strtotime('yesterday'));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    jsonError(400, 'Ungültiges Datumsformat');
}

try {
    $db = getDb();

    // Members grouped by PLZ + city
    $stmt = $db->prepare(
        "SELECT
            post_code AS plz,
            city,
            country,
            COUNT(*) AS count
         FROM frbobject
         WHERE source_name LIKE '%live_Mitglied%'
           AND DATE(timestamp) BETWEEN :from AND :to
           AND (post_code IS NOT NULL OR city IS NOT NULL)
         GROUP BY post_code, city, country
         ORDER BY count DESC"
    );
    $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
    $members = $stmt->fetchAll();

    // Donors grouped by PLZ + city
    $stmt = $db->prepare(
        "SELECT
            post_code AS plz,
            city,
            country,
            COUNT(*) AS count,
            COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total
         FROM frbobject
         WHERE source_name LIKE '%live_Spende%'
           AND DATE(timestamp) BETWEEN :from AND :to
           AND (post_code IS NOT NULL OR city IS NOT NULL)
         GROUP BY post_code, city, country
         ORDER BY count DESC"
    );
    $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
    $donations = $stmt->fetchAll();

    jsonResponse([
        'period'    => ['from' => $dateFrom, 'to' => $dateTo],
        'members'   => array_map(fn($r) => [
            'plz'     => $r['plz'],
            'city'    => $r['city'],
            'country' => $r['country'] ?? 'DE',
            'count'   => (int)$r['count'],
        ], $members),
        'donations' => array_map(fn($r) => [
            'plz'     => $r['plz'],
            'city'    => $r['city'],
            'country' => $r['country'] ?? 'DE',
            'count'   => (int)$r['count'],
            'total'   => (float)$r['total'],
        ], $donations),
    ]);

} catch (PDOException $e) {
    jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
}
