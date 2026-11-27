<?php
requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError(405, 'Method not allowed');
}

$type     = $_GET['type']  ?? '';
$dateFrom = $_GET['from']  ?? date('Y-m-d', strtotime('yesterday'));
$dateTo   = $_GET['to']    ?? date('Y-m-d', strtotime('yesterday'));

if (!in_array($type, ['members', 'donations', 'orders'], true)) {
    jsonError(400, 'Ungültiger Typ (members | donations | orders)');
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    jsonError(400, 'Ungültiges Datumsformat (YYYY-MM-DD erwartet)');
}

try {
    $db = getDb();

    if ($type === 'members') {
        $stmt = $db->prepare(
            "SELECT
                timestamp        AS datum,
                salutation       AS anrede,
                first_name       AS vorname,
                last_name        AS nachname,
                email,
                city             AS ort,
                post_code        AS plz,
                rhythm           AS rhythmus,
                amount           AS betrag,
                wants_newsletter AS newsletter
             FROM frbobject
             WHERE source_name LIKE '%live_Mitglied%'
               AND DATE(timestamp) BETWEEN :from AND :to
             ORDER BY timestamp DESC"
        );
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $rows = $stmt->fetchAll();
        $columns = ['Datum', 'Anrede', 'Vorname', 'Nachname', 'E-Mail', 'Ort', 'PLZ', 'Rhythmus', 'Betrag', 'Newsletter'];

    } elseif ($type === 'donations') {
        $stmt = $db->prepare(
            "SELECT
                timestamp        AS datum,
                salutation       AS anrede,
                first_name       AS vorname,
                last_name        AS nachname,
                email,
                city             AS ort,
                CAST(amount AS DECIMAL(10,2)) AS betrag,
                currency         AS waehrung,
                rhythm           AS rhythmus,
                transaction_id   AS transaktion
             FROM frbobject
             WHERE source_name LIKE '%live_Spende%'
               AND DATE(timestamp) BETWEEN :from AND :to
             ORDER BY timestamp DESC, CAST(amount AS DECIMAL(10,2)) DESC"
        );
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $rows = $stmt->fetchAll();
        $columns = ['Datum', 'Anrede', 'Vorname', 'Nachname', 'E-Mail', 'Ort', 'Betrag', 'Währung', 'Rhythmus', 'Transaktion'];

    } else {
        $stmt = $db->prepare(
            "SELECT
                DATE(timestamp)  AS datum,
                anrede,
                vorname,
                nachname,
                email,
                ort,
                plz,
                betrag,
                medium,
                zahlungsmethode,
                identifikation
             FROM z2
             WHERE DATE(timestamp) BETWEEN :from AND :to
             ORDER BY timestamp DESC, betrag DESC"
        );
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $rows = $stmt->fetchAll();
        $columns = ['Datum', 'Anrede', 'Vorname', 'Nachname', 'E-Mail', 'Ort', 'PLZ', 'Betrag', 'Medium', 'Zahlungsmethode', 'Identifikation'];
    }

    jsonResponse([
        'type'    => $type,
        'period'  => ['from' => $dateFrom, 'to' => $dateTo],
        'columns' => $columns,
        'rows'    => $rows,
    ]);

} catch (PDOException $e) {
    jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
}
