<?php
requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError(405, 'Method not allowed');
}

$action = $_GET['action'] ?? 'list';
$db     = getDb();

// ── Orderstatus-Detail für eine Bestellung ────────────────────────────────────
if ($action === 'status') {
    $identifikation = trim($_GET['identifikation'] ?? '');
    if ($identifikation === '') jsonError(400, 'Parameter identifikation fehlt');

    $stmt = $db->prepare(
        "SELECT id, order_id, identifikation, status, http_code, external_id,
                response_body, error_message, created_at, updated_at
         FROM orderstatus
         WHERE identifikation = :id
         ORDER BY created_at DESC"
    );
    $stmt->execute([':id' => $identifikation]);
    jsonResponse($stmt->fetchAll());
}

// ── Liste der Bestellungen mit Export-Status ──────────────────────────────────
$search = trim($_GET['q'] ?? '');
$limit  = min((int)($_GET['limit'] ?? 100), 500);
$days   = max(1, (int)($_GET['days'] ?? 7));

$where  = "WHERE DATE(z.timestamp) >= CURDATE() - INTERVAL $days DAY";
$params = [];

if ($search !== '') {
    $like    = '%' . $search . '%';
    $where  .= " AND (z.identifikation LIKE :q1 OR z.email LIKE :q2
                 OR z.vorname LIKE :q3 OR z.nachname LIKE :q4)";
    $params += [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
}

$stmt = $db->prepare("
    SELECT
        z.identifikation,
        MAX(z.email)      AS email,
        MAX(z.vorname)    AS vorname,
        MAX(z.nachname)   AS nachname,
        MAX(z.timestamp)  AS zeitpunkt,
        SUM(z.betrag)     AS betrag,
        COUNT(z.identifikation) AS artikel,
        CASE
            WHEN SUM(CASE WHEN (os.http_code < 300) THEN 1 ELSE 0 END) > 0 THEN 'success'
            WHEN COUNT(os.id) > 0                                         THEN 'error'
            ELSE 'pending'
        END AS export_status,
        MAX(os.http_code)    AS last_http_code,
        MAX(os.updated_at)   AS last_attempt
    FROM z2 z
    LEFT JOIN orderstatus os ON z.identifikation = os.identifikation
    $where
    GROUP BY z.identifikation
    ORDER BY MAX(z.timestamp) DESC
    LIMIT $limit
");

$stmt->execute($params);
$rows = $stmt->fetchAll();

jsonResponse([
    'total'  => count($rows),
    'search' => $search,
    'rows'   => $rows,
]);
