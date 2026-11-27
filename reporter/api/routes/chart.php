<?php
requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError(405, 'Method not allowed');
}

$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$dateTo   = $_GET['to']   ?? date('Y-m-d');

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    jsonError(400, 'Ungültiges Datumsformat (YYYY-MM-DD erwartet)');
}

try {
    $db = getDb();

    // Daily members per day
    $stmt = $db->prepare(
        "SELECT DATE(timestamp) AS day, COUNT(*) AS count,
                COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total
         FROM frbobject
         WHERE source_name LIKE '%live_Mitglied%'
           AND DATE(timestamp) BETWEEN :from AND :to
         GROUP BY DATE(timestamp)
         ORDER BY DATE(timestamp)"
    );
    $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
    $membersRaw = $stmt->fetchAll();

    // Daily donations per day
    $stmt = $db->prepare(
        "SELECT DATE(timestamp) AS day, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total
         FROM frbobject
         WHERE source_name LIKE '%live_Spende%'
           AND DATE(timestamp) BETWEEN :from AND :to
         GROUP BY DATE(timestamp)
         ORDER BY DATE(timestamp)"
    );
    $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
    $donationsRaw = $stmt->fetchAll();

    // Daily orders per day
    $stmt = $db->prepare(
        "SELECT DATE(timestamp) AS day, COUNT(*) AS count, COALESCE(SUM(betrag), 0) AS total
         FROM z2
         WHERE DATE(timestamp) BETWEEN :from AND :to
         GROUP BY DATE(timestamp)
         ORDER BY DATE(timestamp)"
    );
    $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
    $ordersRaw = $stmt->fetchAll();

    // Build unified date axis
    $dates = [];
    $current = new DateTime($dateFrom);
    $end = new DateTime($dateTo);
    while ($current <= $end) {
        $dates[] = $current->format('Y-m-d');
        $current->modify('+1 day');
    }

    $indexBy = fn(array $rows, string $key = 'day') =>
        array_column($rows, null, $key);

    $membersIdx   = $indexBy($membersRaw);
    $donationsIdx = $indexBy($donationsRaw);
    $ordersIdx    = $indexBy($ordersRaw);

    $membersCounts    = [];
    $membersTotals    = [];
    $donationsCounts  = [];
    $donationsTotals  = [];
    $ordersCounts     = [];

    foreach ($dates as $d) {
        $membersCounts[]   = (int)($membersIdx[$d]['count']    ?? 0);
        $membersTotals[]   = (float)($membersIdx[$d]['total']  ?? 0);
        $donationsCounts[] = (int)($donationsIdx[$d]['count']  ?? 0);
        $donationsTotals[] = (float)($donationsIdx[$d]['total'] ?? 0);
        $ordersCounts[]    = (int)($ordersIdx[$d]['count']     ?? 0);
    }

    jsonResponse([
        'labels'    => $dates,
        'members'   => ['counts' => $membersCounts,   'totals' => $membersTotals],
        'donations' => ['counts' => $donationsCounts, 'totals' => $donationsTotals],
        'orders'    => ['counts' => $ordersCounts],
    ]);
} catch (PDOException $e) {
    jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
}
