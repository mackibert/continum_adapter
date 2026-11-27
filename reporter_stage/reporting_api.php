<?php
/**
 * Reporting API — routes to DHS-Reporter backend
 * Auth: PHP session (no HMAC), DB: DB_ORIGIN_REPORTING (default: continum)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ── Reporter DB ───────────────────────────────────────────────────────────────

function getReporterDb(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST_' . $origin, 'localhost'),
        env('DB_PORT_' . $origin, '3306'),
        env('DB_NAME_' . $origin)
    );
    try {
        $pdo = new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        jsonError(500, 'Reporter-DB nicht verfügbar: ' . $e->getMessage());
    }
    return $pdo;
}

// ── JSON helpers ──────────────────────────────────────────────────────────────

function jsonResponse(mixed $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function jsonError(int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Analysis helpers ──────────────────────────────────────────────────────────

function dowLabel(int $dow): string {
    return ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][$dow] ?? '?';
}

function monthLabel(int $m): string {
    return ['', 'Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'][$m] ?? '?';
}

function fillWeekdays(array $raw): array {
    $map = array_column($raw, null, 'dow');
    $out = [];
    for ($i = 0; $i < 7; $i++) {
        $out[] = [
            'dow'   => $i,
            'label' => dowLabel($i),
            'count' => (int)($map[$i]['count'] ?? 0),
            'total' => (float)($map[$i]['total'] ?? 0),
        ];
    }
    return $out;
}

function fillMonths(array $raw): array {
    $map = array_column($raw, null, 'month');
    $out = [];
    for ($m = 1; $m <= 12; $m++) {
        $out[] = [
            'month' => $m,
            'label' => monthLabel($m),
            'count' => (int)($map[$m]['count'] ?? 0),
            'total' => (float)($map[$m]['total'] ?? 0),
        ];
    }
    return $out;
}

function fillHours(array $raw): array {
    $map = array_column($raw, null, 'hour');
    $out = [];
    for ($h = 0; $h < 24; $h++) {
        $out[] = ['hour' => $h, 'label' => sprintf('%02d:00', $h), 'count' => (int)($map[$h]['count'] ?? 0)];
    }
    return $out;
}

function analysisInsights(array $weekdays, array $months, ?array $hours, bool $hasAmounts): array {
    $ins   = [];
    $total = array_sum(array_column($weekdays, 'count'));
    if ($total === 0) return ['Keine Daten für diesen Zeitraum.'];

    $sorted  = $weekdays;
    usort($sorted, fn($a, $b) => $b['count'] - $a['count']);
    $best    = $sorted[0];
    $worst   = end($sorted);
    $bestPct = round($best['count'] / $total * 100);
    $ins[]   = "Aktivster Wochentag: **{$best['label']}** ({$best['count']} Einträge, {$bestPct}%).";
    if ($worst['count'] < $best['count']) {
        $ins[] = "Ruhigster Wochentag: **{$worst['label']}** ({$worst['count']} Einträge).";
    }

    $weCount = array_sum(array_map(fn($d) => $d['dow'] >= 5 ? $d['count'] : 0, $weekdays));
    $wdCount = $total - $weCount;
    $wePct   = round($weCount / $total * 100);
    $wdPct   = 100 - $wePct;
    if ($weCount > 0 && $wdCount > 0) {
        $avgWeekend = $weCount / 2;
        $ratio      = $avgWeekend > 0 ? round(($wdCount / 5) / $avgWeekend, 1) : 0;
        $ins[]      = "Wochentage: **{$wdPct}%**, Wochenende: **{$wePct}%** (Ø {$ratio}× mehr Aktivität pro Werktag).";
    }

    if ($hasAmounts) {
        $sortedAmt = $weekdays;
        usort($sortedAmt, fn($a, $b) => $b['total'] <=> $a['total']);
        $bestAmt = $sortedAmt[0];
        if ($bestAmt['total'] > 0) {
            $ins[] = sprintf("Höchste Gesamtsumme am: **%s** (%.2f €).", $bestAmt['label'], $bestAmt['total']);
        }
    }

    $sortedM  = $months;
    usort($sortedM, fn($a, $b) => $b['count'] - $a['count']);
    $bestM    = $sortedM[0];
    $worstM   = end($sortedM);
    $totalM   = array_sum(array_column($months, 'count'));
    if ($totalM > 0 && $bestM['count'] > 0) {
        $bestMPct = round($bestM['count'] / $totalM * 100);
        $ins[]    = "Stärkster Monat: **{$bestM['label']}** ({$bestM['count']} Einträge, {$bestMPct}%).";
    }
    if ($worstM['count'] < $bestM['count']) {
        $ins[] = "Schwächster Monat: **{$worstM['label']}** ({$worstM['count']} Einträge).";
    }

    $q       = [0, 0, 0, 0];
    foreach ($months as $m) {
        $q[intdiv($m['month'] - 1, 3)] += $m['count'];
    }
    $qMax    = max($q);
    $qLabels = ['Q1 (Jan–Mär)', 'Q2 (Apr–Jun)', 'Q3 (Jul–Sep)', 'Q4 (Okt–Dez)'];
    $bestQ   = array_search($qMax, $q);
    if ($qMax > 0) {
        $qTotal = array_sum($q);
        $qPct   = round($qMax / $qTotal * 100);
        $ins[]  = "Stärkstes Quartal: **{$qLabels[$bestQ]}** ({$qPct}% des Jahresvolumens).";
    }

    if ($hours !== null) {
        $sortedH = $hours;
        usort($sortedH, fn($a, $b) => $b['count'] - $a['count']);
        $peakH = $sortedH[0];
        if ($peakH['count'] > 0) {
            $ins[] = "Aktivste Stunde: **{$peakH['label']} Uhr** ({$peakH['count']} Bestellungen).";
        }
        $totalH = array_sum(array_column($hours, 'count'));
        if ($totalH > 0) {
            $blocks = [
                'Nacht (0–6 Uhr)'        => array_sum(array_map(fn($h) => $h['hour'] < 6 ? $h['count'] : 0, $hours)),
                'Vormittag (6–12 Uhr)'   => array_sum(array_map(fn($h) => $h['hour'] >= 6  && $h['hour'] < 12 ? $h['count'] : 0, $hours)),
                'Nachmittag (12–18 Uhr)' => array_sum(array_map(fn($h) => $h['hour'] >= 12 && $h['hour'] < 18 ? $h['count'] : 0, $hours)),
                'Abend (18–24 Uhr)'      => array_sum(array_map(fn($h) => $h['hour'] >= 18 ? $h['count'] : 0, $hours)),
            ];
            arsort($blocks);
            $topBlock    = array_key_first($blocks);
            $topBlockPct = round($blocks[$topBlock] / $totalH * 100);
            $ins[]       = "Meiste Bestellungen: **{$topBlock}** ({$topBlockPct}% aller Bestellungen).";
        }
    }

    return $ins;
}

// ── KPI-Mail-Template ─────────────────────────────────────────────────────────

/** Baut die KPI-Mail: eine Kennzahlen-Tabelle für den gewählten Zeitraum. */
function reportingKpiMailHtml(
    string $dateFrom, string $dateTo,
    array $membersSummary, array $donationsSummary, array $ordersSummary, array $dshfSummary
): string {
    $fmt     = fn($n) => number_format((float)$n, 2, ',', '.') . ' €';
    $fmtDate = fn(string $ymd) => (DateTime::createFromFormat('Y-m-d', $ymd) ?: null)?->format('d.m.Y') ?? $ymd;

    $table = '<table style="border-collapse:collapse;font-size:14px;width:100%;margin-bottom:8px;">'
        . '<tr><th style="padding:6px 10px;text-align:left;background:#C8001A;color:#fff;">Kennzahl</th><th style="padding:6px 10px;text-align:left;background:#C8001A;color:#fff;">Anzahl</th><th style="padding:6px 10px;text-align:left;background:#C8001A;color:#fff;">Summe</th></tr>'
        . '<tr><td style="padding:6px 10px;border-bottom:1px solid #eee;">Neue Mitglieder</td><td style="padding:6px 10px;border-bottom:1px solid #eee;">' . (int)$membersSummary['count'] . '</td><td style="padding:6px 10px;border-bottom:1px solid #eee;">' . $fmt($membersSummary['total']) . '</td></tr>'
        . '<tr><td style="padding:6px 10px;border-bottom:1px solid #eee;">Spenden</td><td style="padding:6px 10px;border-bottom:1px solid #eee;">' . (int)$donationsSummary['count'] . '</td><td style="padding:6px 10px;border-bottom:1px solid #eee;">' . $fmt($donationsSummary['total']) . '</td></tr>'
        . '<tr><td style="padding:6px 10px;border-bottom:1px solid #eee;">DSHF</td><td style="padding:6px 10px;border-bottom:1px solid #eee;">' . (int)$dshfSummary['count'] . '</td><td style="padding:6px 10px;border-bottom:1px solid #eee;">' . $fmt($dshfSummary['total']) . '</td></tr>'
        . '<tr><td style="padding:6px 10px;">Bestellungen</td><td style="padding:6px 10px;">' . (int)$ordersSummary['count'] . '</td><td style="padding:6px 10px;">' . $fmt($ordersSummary['total']) . '</td></tr>'
        . '</table>';

    $body = '<p style="margin:0 0 12px;font-size:14px;">Zeitraum: <strong>' . e($fmtDate($dateFrom)) . '</strong> – <strong>' . e($fmtDate($dateTo)) . '</strong></p>'
          . $table;

    return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;background:#f5f5f5;margin:0;padding:20px;">'
         . '<div style="max-width:600px;margin:0 auto;">'
         . '<div style="background:#C8001A;padding:20px 24px;border-radius:8px 8px 0 0;"><h2 style="color:#fff;margin:0;font-size:20px;">Deutsche Herzstiftung e.V.</h2><p style="color:#fbb;margin:4px 0 0;font-size:13px;">Reporting — Kennzahlen</p></div>'
         . '<div style="background:#fff;padding:24px;">' . $body . '</div>'
         . '<div style="background:#f0f0f0;padding:14px 24px;border-radius:0 0 8px 8px;font-size:12px;color:#888;">Automatisch generierter Report aus dem Admin-Backend.</div>'
         . '</div></body></html>';
}

// ── Route dispatch ────────────────────────────────────────────────────────────

$route  = trim($_GET['route'] ?? '');
$method = $_SERVER['REQUEST_METHOD'];

// ── /kpis ─────────────────────────────────────────────────────────────────────
if ($route === 'kpis') {
    if ($method !== 'GET') jsonError(405, 'Method not allowed');

    $dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('yesterday'));
    $dateTo   = $_GET['to']   ?? date('Y-m-d', strtotime('yesterday'));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        jsonError(400, 'Ungültiges Datumsformat (YYYY-MM-DD erwartet)');
    }

    try {
        $db   = getReporterDb();
        $stmt = $db->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Mitglied%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $members = $stmt->fetch();

        $stmt = $db->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Spende%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $donations = $stmt->fetch();

        $stmt = $db->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%dshf%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $dshf = $stmt->fetch();

        $stmt = $db->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(betrag), 0) AS total FROM z2 WHERE timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $orders = $stmt->fetch();

        jsonResponse([
            'period'    => ['from' => $dateFrom, 'to' => $dateTo],
            'members'   => ['count' => (int)$members['count'], 'total' => (float)$members['total']],
            'donations' => ['count' => (int)$donations['count'], 'total' => (float)$donations['total']],
            'dshf'      => ['count' => (int)$dshf['count'], 'total' => (float)$dshf['total']],
            'orders'    => ['count' => (int)$orders['count'],    'total' => (float)$orders['total']],
        ]);
    } catch (PDOException $e) {
        jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
    }
}

// ── /kpi_mail ─────────────────────────────────────────────────────────────────
if ($route === 'kpi_mail') {
    if ($method !== 'POST') jsonError(405, 'Method not allowed');

    $body = json_decode(file_get_contents('php://input'), true) ?? [];

    if (!hash_equals($_SESSION['csrf_token'] ?? '', (string)($body['csrf_token'] ?? ''))) {
        jsonError(403, 'Ungültiges CSRF-Token — bitte Seite neu laden.');
    }

    $dateFrom = (string)($body['from'] ?? '');
    $dateTo   = (string)($body['to']   ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        jsonError(400, 'Ungültiges Datumsformat (YYYY-MM-DD erwartet)');
    }

    $recipients = array_values(array_intersect(
        array_map('strval', (array)($body['recipients'] ?? [])),
        array_keys(REPORTING_MAIL_RECIPIENTS)
    ));
    if (empty($recipients)) jsonError(400, 'Kein gültiger Empfänger ausgewählt.');

    try {
        $db = getReporterDb();

        $stmt = $db->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Mitglied%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $membersSummary = $stmt->fetch();

        $stmt = $db->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Spende%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $donationsSummary = $stmt->fetch();

        $stmt = $db->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%dshf%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $dshfSummary = $stmt->fetch();

        $stmt = $db->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(betrag), 0) AS total FROM z2 WHERE timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $ordersSummary = $stmt->fetch();
    } catch (PDOException $e) {
        jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
    }

    $subject  = 'Reporting Kennzahlen ' . (DateTime::createFromFormat('Y-m-d', $dateFrom) ?: null)?->format('d.m.Y') . ' – ' . (DateTime::createFromFormat('Y-m-d', $dateTo) ?: null)?->format('d.m.Y');
    $bodyHtml = reportingKpiMailHtml($dateFrom, $dateTo, $membersSummary, $donationsSummary, $ordersSummary, $dshfSummary);

    $mailer   = new SmtpMailer();
    $mainDb   = getDb();
    $adminUser = $_SESSION['admin_user'] ?? 'Admin';
    $results  = [];
    foreach ($recipients as $to) {
        $ok = $mailer->send($to, $subject, $bodyHtml);
        logMailerEntry($mainDb, $to, $subject, $bodyHtml, $mailer->getSmtpLogText(), 'reporting | ' . $adminUser);
        $results[] = ['to' => $to, 'ok' => $ok];
    }

    jsonResponse(['sent' => $results]);
}

// ── /chart ────────────────────────────────────────────────────────────────────
if ($route === 'chart') {
    if ($method !== 'GET') jsonError(405, 'Method not allowed');

    $dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
    $dateTo   = $_GET['to']   ?? date('Y-m-d');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        jsonError(400, 'Ungültiges Datumsformat (YYYY-MM-DD erwartet)');
    }

    try {
        $db = getReporterDb();

        $stmt = $db->prepare("SELECT DATE(timestamp) AS day, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Mitglied%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) GROUP BY DATE(timestamp) ORDER BY DATE(timestamp)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $membersRaw = $stmt->fetchAll();

        $stmt = $db->prepare("SELECT DATE(timestamp) AS day, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Spende%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) GROUP BY DATE(timestamp) ORDER BY DATE(timestamp)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $donationsRaw = $stmt->fetchAll();

        $stmt = $db->prepare("SELECT DATE(timestamp) AS day, COUNT(*) AS count, COALESCE(SUM(betrag), 0) AS total FROM z2 WHERE timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) GROUP BY DATE(timestamp) ORDER BY DATE(timestamp)");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $ordersRaw = $stmt->fetchAll();

        $dates   = [];
        $current = new DateTime($dateFrom);
        $end     = new DateTime($dateTo);
        while ($current <= $end) {
            $dates[] = $current->format('Y-m-d');
            $current->modify('+1 day');
        }

        $indexBy      = fn(array $rows) => array_column($rows, null, 'day');
        $membersIdx   = $indexBy($membersRaw);
        $donationsIdx = $indexBy($donationsRaw);
        $ordersIdx    = $indexBy($ordersRaw);

        $membersCounts   = [];
        $membersTotals   = [];
        $donationsCounts = [];
        $donationsTotals = [];
        $ordersCounts    = [];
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
}

// ── /detail ───────────────────────────────────────────────────────────────────
if ($route === 'detail') {
    if ($method !== 'GET') jsonError(405, 'Method not allowed');

    $type     = $_GET['type']  ?? '';
    $dateFrom = $_GET['from']  ?? date('Y-m-d', strtotime('yesterday'));
    $dateTo   = $_GET['to']    ?? date('Y-m-d', strtotime('yesterday'));

    if (!in_array($type, ['members', 'donations', 'dshf', 'orders'], true)) jsonError(400, 'Ungültiger Typ');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        jsonError(400, 'Ungültiges Datumsformat');
    }

    try {
        $db = getReporterDb();

        if ($type === 'members') {
            $stmt = $db->prepare("SELECT timestamp AS datum, salutation AS anrede, first_name AS vorname, last_name AS nachname, email, city AS ort, post_code AS plz, rhythm AS rhythmus, amount AS betrag, wants_newsletter AS newsletter FROM frbobject WHERE source_name LIKE '%live_Mitglied%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) ORDER BY timestamp DESC");
            $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
            $columns = ['Datum', 'Anrede', 'Vorname', 'Nachname', 'E-Mail', 'Ort', 'PLZ', 'Rhythmus', 'Betrag', 'Newsletter'];
        } elseif ($type === 'donations') {
            $stmt = $db->prepare("SELECT timestamp AS datum, salutation AS anrede, first_name AS vorname, last_name AS nachname, email, city AS ort, CAST(amount AS DECIMAL(10,2)) AS betrag, currency AS waehrung, rhythm AS rhythmus, transaction_id AS transaktion FROM frbobject WHERE source_name LIKE '%live_Spende%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) ORDER BY timestamp DESC, CAST(amount AS DECIMAL(10,2)) DESC");
            $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
            $columns = ['Datum', 'Anrede', 'Vorname', 'Nachname', 'E-Mail', 'Ort', 'Betrag', 'Währung', 'Rhythmus', 'Transaktion'];
        } elseif ($type === 'dshf') {
            $stmt = $db->prepare("SELECT timestamp AS datum, salutation AS anrede, first_name AS vorname, last_name AS nachname, email, city AS ort, CAST(amount AS DECIMAL(10,2)) AS betrag, currency AS waehrung, rhythm AS rhythmus, transaction_id AS transaktion FROM frbobject WHERE source_name LIKE '%dshf%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) ORDER BY timestamp DESC, CAST(amount AS DECIMAL(10,2)) DESC");
            $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
            $columns = ['Datum', 'Anrede', 'Vorname', 'Nachname', 'E-Mail', 'Ort', 'Betrag', 'Währung', 'Rhythmus', 'Transaktion'];
        } else {
            $stmt = $db->prepare("SELECT DATE(timestamp) AS datum, anrede, vorname, nachname, email, ort, plz, betrag, medium, zahlungsmethode, identifikation FROM z2 WHERE timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) ORDER BY timestamp DESC, betrag DESC");
            $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
            $columns = ['Datum', 'Anrede', 'Vorname', 'Nachname', 'E-Mail', 'Ort', 'PLZ', 'Betrag', 'Medium', 'Zahlungsmethode', 'Identifikation'];
        }

        jsonResponse(['type' => $type, 'period' => ['from' => $dateFrom, 'to' => $dateTo], 'columns' => $columns, 'rows' => $stmt->fetchAll()]);
    } catch (PDOException $e) {
        jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
    }
}

// ── /map ──────────────────────────────────────────────────────────────────────
if ($route === 'map') {
    if ($method !== 'GET') jsonError(405, 'Method not allowed');

    $dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('yesterday'));
    $dateTo   = $_GET['to']   ?? date('Y-m-d', strtotime('yesterday'));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        jsonError(400, 'Ungültiges Datumsformat');
    }

    try {
        $db = getReporterDb();

        $stmt = $db->prepare("SELECT post_code AS plz, city, country, COUNT(*) AS count FROM frbobject WHERE source_name LIKE '%live_Mitglied%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) AND (post_code IS NOT NULL OR city IS NOT NULL) GROUP BY post_code, city, country ORDER BY count DESC");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $members = $stmt->fetchAll();

        $stmt = $db->prepare("SELECT post_code AS plz, city, country, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Spende%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) AND (post_code IS NOT NULL OR city IS NOT NULL) GROUP BY post_code, city, country ORDER BY count DESC");
        $stmt->execute([':from' => $dateFrom, ':to' => $dateTo]);
        $donations = $stmt->fetchAll();

        jsonResponse([
            'period'    => ['from' => $dateFrom, 'to' => $dateTo],
            'members'   => array_map(fn($r) => ['plz' => $r['plz'], 'city' => $r['city'], 'country' => $r['country'] ?? 'DE', 'count' => (int)$r['count']], $members),
            'donations' => array_map(fn($r) => ['plz' => $r['plz'], 'city' => $r['city'], 'country' => $r['country'] ?? 'DE', 'count' => (int)$r['count'], 'total' => (float)$r['total']], $donations),
        ]);
    } catch (PDOException $e) {
        jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
    }
}

// ── /geocode ──────────────────────────────────────────────────────────────────
if ($route === 'geocode') {
    if ($method !== 'GET') jsonError(405, 'Method not allowed');

    $plz     = trim($_GET['plz']     ?? '');
    $city    = trim($_GET['city']    ?? '');
    $country = trim($_GET['country'] ?? 'DE');
    if (!$plz && !$city) jsonError(400, 'plz oder city erforderlich');

    $cacheKey = strtolower("{$plz}_{$city}_{$country}");

    try {
        $db = getReporterDb();
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS geocache (id INT AUTO_INCREMENT PRIMARY KEY, cache_key VARCHAR(255) NOT NULL, plz VARCHAR(20), city VARCHAR(255), country VARCHAR(10), lat DECIMAL(10,7) NULL, lng DECIMAL(10,7) NULL, source ENUM('nominatim','manual') DEFAULT 'nominatim', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_cache_key (cache_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (PDOException) {}

        $cached = false;
        try {
            $stmt   = $db->prepare("SELECT lat, lng FROM geocache WHERE cache_key = :key");
            $stmt->execute([':key' => $cacheKey]);
            $cached = $stmt->fetch();
        } catch (PDOException) {}

        if ($cached !== false) {
            jsonResponse(['cached' => true, 'lat' => $cached['lat'] !== null ? (float)$cached['lat'] : null, 'lng' => $cached['lng'] !== null ? (float)$cached['lng'] : null]);
        }

        $parts = array_filter([$plz, $city, $country === 'DE' ? 'Germany' : $country]);
        $url   = 'https://nominatim.openstreetmap.org/search?q=' . urlencode(implode(', ', $parts)) . '&format=json&limit=1';
        $ctx   = stream_context_create(['http' => ['header' => "User-Agent: DHS-Reporter/1.0\r\nAccept-Language: de\r\n", 'timeout' => 8]]);
        $raw   = @file_get_contents($url, false, $ctx);
        $lat   = null;
        $lng   = null;
        if ($raw !== false && !empty($json = json_decode($raw, true))) {
            $lat = (float)$json[0]['lat'];
            $lng = (float)$json[0]['lon'];
        }

        try {
            $ins = $db->prepare("INSERT IGNORE INTO geocache (cache_key, plz, city, country, lat, lng) VALUES (:key, :plz, :city, :country, :lat, :lng)");
            $ins->execute([':key' => $cacheKey, ':plz' => $plz ?: null, ':city' => $city ?: null, ':country' => $country, ':lat' => $lat, ':lng' => $lng]);
        } catch (PDOException) {}

        jsonResponse(['cached' => false, 'lat' => $lat, 'lng' => $lng]);
    } catch (PDOException $e) {
        $parts = array_filter([$plz, $city, $country === 'DE' ? 'Germany' : $country]);
        $url   = 'https://nominatim.openstreetmap.org/search?q=' . urlencode(implode(', ', $parts)) . '&format=json&limit=1';
        $ctx   = stream_context_create(['http' => ['header' => "User-Agent: DHS-Reporter/1.0\r\n", 'timeout' => 8]]);
        $raw   = @file_get_contents($url, false, $ctx);
        $lat   = $lng = null;
        if ($raw && !empty($json = json_decode($raw, true))) {
            $lat = (float)$json[0]['lat'];
            $lng = (float)$json[0]['lon'];
        }
        jsonResponse(['cached' => false, 'lat' => $lat, 'lng' => $lng]);
    }
}

// ── /newsletter ───────────────────────────────────────────────────────────────
if ($route === 'newsletter') {
    $db = getReporterDb();
    $db->exec("CREATE TABLE IF NOT EXISTS newsletter_sends (id INT AUTO_INCREMENT PRIMARY KEY, sent_at DATETIME NOT NULL, subject VARCHAR(255) NOT NULL DEFAULT '', INDEX idx_sent_at (sent_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if ($method === 'GET') {
        jsonResponse($db->query("SELECT id, sent_at, subject FROM newsletter_sends ORDER BY sent_at DESC")->fetchAll());
    }

    if ($method === 'POST') {
        $body    = json_decode(file_get_contents('php://input'), true) ?? [];
        $sentAt  = trim($body['sent_at'] ?? '');
        $subject = trim($body['subject'] ?? '');
        if (!$sentAt || !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $sentAt)) {
            jsonError(400, 'Ungültiges Datum (YYYY-MM-DD HH:MM erwartet)');
        }
        $sentAt = str_replace('T', ' ', substr($sentAt, 0, 16)) . ':00';
        $stmt   = $db->prepare("INSERT INTO newsletter_sends (sent_at, subject) VALUES (:sent_at, :subject)");
        $stmt->execute([':sent_at' => $sentAt, ':subject' => $subject]);
        jsonResponse(['id' => (int)$db->lastInsertId(), 'sent_at' => $sentAt, 'subject' => $subject], 201);
    }

    if ($method === 'DELETE') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id < 1) jsonError(400, 'Ungültige ID');
        $stmt = $db->prepare("DELETE FROM newsletter_sends WHERE id = :id");
        $stmt->execute([':id' => $id]);
        jsonResponse(['deleted' => $id]);
    }

    jsonError(405, 'Method not allowed');
}

// ── /order ────────────────────────────────────────────────────────────────────
if ($route === 'order') {
    if ($method !== 'GET') jsonError(405, 'Method not allowed');

    $identifikation = trim($_GET['identifikation'] ?? '');
    if ($identifikation === '') jsonError(400, 'Parameter identifikation fehlt');

    try {
        $db   = getReporterDb();
        $stmt = $db->prepare("SELECT * FROM z2 WHERE identifikation = :id ORDER BY timestamp DESC LIMIT 1");
        $stmt->execute([':id' => $identifikation]);
        $row  = $stmt->fetch();
        if (!$row) jsonError(404, 'Bestellung nicht gefunden');
        jsonResponse($row);
    } catch (PDOException $e) {
        jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
    }
}

// ── /stsgob ───────────────────────────────────────────────────────────────────
if ($route === 'stsgob') {
    if ($method !== 'GET') jsonError(405, 'Method not allowed');

    $action = $_GET['action'] ?? 'list';
    $db     = getReporterDb();

    if ($action === 'status') {
        $identifikation = trim($_GET['identifikation'] ?? '');
        if ($identifikation === '') jsonError(400, 'Parameter identifikation fehlt');
        $stmt = $db->prepare("SELECT id, order_id, identifikation, status, http_code, external_id, response_body, error_message, created_at, updated_at FROM orderstatus WHERE identifikation = :id ORDER BY created_at DESC");
        $stmt->execute([':id' => $identifikation]);
        jsonResponse($stmt->fetchAll());
    }

    $search = trim($_GET['q'] ?? '');
    $limit  = min((int)($_GET['limit'] ?? 100), 500);
    $days   = max(1, (int)($_GET['days'] ?? 7));
    $where  = "WHERE z.timestamp >= CURDATE() - INTERVAL $days DAY";
    $params = [];

    if ($search !== '') {
        $like   = '%' . $search . '%';
        $where .= " AND (z.identifikation LIKE :q1 OR z.email LIKE :q2 OR z.vorname LIKE :q3 OR z.nachname LIKE :q4)";
        $params = [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
    }

    $stmt = $db->prepare("SELECT z.identifikation, MAX(z.email) AS email, MAX(z.vorname) AS vorname, MAX(z.nachname) AS nachname, MAX(z.timestamp) AS zeitpunkt, SUM(z.betrag) AS betrag, COUNT(z.identifikation) AS artikel, CASE WHEN SUM(CASE WHEN (os.http_code < 300) THEN 1 ELSE 0 END) > 0 THEN 'success' WHEN COUNT(os.id) > 0 THEN 'error' ELSE 'pending' END AS export_status, MAX(os.http_code) AS last_http_code, MAX(os.updated_at) AS last_attempt FROM z2 z LEFT JOIN orderstatus os ON z.identifikation = os.identifikation $where GROUP BY z.identifikation ORDER BY MAX(z.timestamp) DESC LIMIT $limit");
    $stmt->execute($params);
    jsonResponse(['total' => count($rows = $stmt->fetchAll()), 'search' => $search, 'rows' => $rows]);
}

// ── /analysis ─────────────────────────────────────────────────────────────────
if ($route === 'analysis') {
    if ($method !== 'GET') jsonError(405, 'Method not allowed');

    $period = $_GET['period'] ?? 'all';
    if (!in_array($period, ['all', '3months'], true)) jsonError(400, 'Ungültiger Zeitraum (all | 3months)');

    try {
        $db    = getReporterDb();
        $cond  = $period === '3months' ? "AND timestamp >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)" : '';
        $condZ = $period === '3months' ? "AND timestamp >= DATE_SUB(NOW(), INTERVAL 3 MONTH)" : '';

        $stmtFrom  = $db->query("SELECT MIN(timestamp) FROM frbobject WHERE timestamp IS NOT NULL");
        $firstDate = $period === '3months' ? date('Y-m-d', strtotime('-3 months')) : ($stmtFrom->fetchColumn() ?? date('Y-m-d'));

        $stmt = $db->prepare("SELECT WEEKDAY(timestamp) AS dow, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Mitglied%' {$cond} GROUP BY WEEKDAY(timestamp)");
        $stmt->execute();
        $membersWeekday = fillWeekdays($stmt->fetchAll());

        $stmt = $db->prepare("SELECT MONTH(timestamp) AS month, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Mitglied%' {$cond} GROUP BY MONTH(timestamp)");
        $stmt->execute();
        $membersMonth = fillMonths($stmt->fetchAll());

        $stmt = $db->prepare("SELECT WEEKDAY(timestamp) AS dow, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Spende%' {$cond} GROUP BY WEEKDAY(timestamp)");
        $stmt->execute();
        $donationsWeekday = fillWeekdays($stmt->fetchAll());

        $stmt = $db->prepare("SELECT MONTH(timestamp) AS month, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Spende%' {$cond} GROUP BY MONTH(timestamp)");
        $stmt->execute();
        $donationsMonth = fillMonths($stmt->fetchAll());

        $stmt = $db->prepare("SELECT WEEKDAY(timestamp) AS dow, COUNT(*) AS count FROM z2 WHERE 1=1 {$condZ} GROUP BY WEEKDAY(timestamp)");
        $stmt->execute();
        $ordersWeekday = fillWeekdays($stmt->fetchAll());

        $stmt = $db->prepare("SELECT MONTH(timestamp) AS month, COUNT(*) AS count FROM z2 WHERE 1=1 {$condZ} GROUP BY MONTH(timestamp)");
        $stmt->execute();
        $ordersMonth = fillMonths($stmt->fetchAll());

        $stmt = $db->prepare("SELECT HOUR(timestamp) AS hour, COUNT(*) AS count FROM z2 WHERE 1=1 {$condZ} GROUP BY HOUR(timestamp) ORDER BY HOUR(timestamp)");
        $stmt->execute();
        $ordersHour = fillHours($stmt->fetchAll());

        ob_start();
        $newsletterInsights = [];
        $nlRows = [];
        $tableCheck = $db->query("SHOW TABLES LIKE 'newsletter_sends'")->fetchColumn();
        if ($tableCheck) {
            $nlRows = $db->query("SELECT id, sent_at, subject FROM newsletter_sends ORDER BY sent_at ASC")->fetchAll();
        }

        if (count($nlRows) >= 2) {
            $HALF = 2;
            $WIN  = 7;
            $lifts = [];
            foreach ($nlRows as $nl) {
                $dt         = new DateTime($nl['sent_at']);
                $baseStart  = (clone $dt)->modify('-' . ($HALF + $WIN) . ' days')->format('Y-m-d');
                $baseEnd    = (clone $dt)->modify('-' . ($HALF + 1)    . ' days')->format('Y-m-d');
                $effStart   = (clone $dt)->modify('+' . ($HALF + 1)    . ' days')->format('Y-m-d');
                $effEnd     = (clone $dt)->modify('+' . ($HALF + $WIN) . ' days')->format('Y-m-d');

                $s1 = $db->prepare("SELECT COALESCE(COUNT(*),0) AS cnt FROM frbobject WHERE (source_name LIKE '%live_Mitglied%' OR source_name LIKE '%live_Spende%') AND timestamp >= :a AND timestamp < DATE_ADD(:b, INTERVAL 1 DAY)");
                $s1->execute([':a' => $baseStart, ':b' => $baseEnd]);
                $before = (int)$s1->fetchColumn();

                $s2 = $db->prepare("SELECT COALESCE(COUNT(*),0) AS cnt FROM frbobject WHERE (source_name LIKE '%live_Mitglied%' OR source_name LIKE '%live_Spende%') AND timestamp >= :a AND timestamp < DATE_ADD(:b, INTERVAL 1 DAY)");
                $s2->execute([':a' => $effStart, ':b' => $effEnd]);
                $after = (int)$s2->fetchColumn();

                $lifts[] = [
                    'sent_at' => $nl['sent_at'], 'subject' => $nl['subject'],
                    'dow'     => (int)(new DateTime($nl['sent_at']))->format('N') - 1,
                    'hour'    => (int)(new DateTime($nl['sent_at']))->format('G'),
                    'before'  => $before, 'after' => $after,
                    'lift'    => $before > 0 ? round($after / $before, 2) : null,
                ];
            }

            $validLifts = array_values(array_filter($lifts, fn($l) => $l['lift'] !== null));
            $avgLift    = count($validLifts) ? array_sum(array_column($validLifts, 'lift')) / count($validLifts) : 0;
            $topLift    = array_reduce($validLifts, fn($c, $l) => $l['lift'] > ($c['lift'] ?? -INF) ? $l : $c, null);
            $worstLift  = array_reduce($validLifts, fn($c, $l) => $l['lift'] < ($c['lift'] ?? INF)  ? $l : $c, null);

            $dowLifts = [];
            foreach ($validLifts as $l) $dowLifts[$l['dow']][] = $l['lift'];
            $dowAvg = [];
            foreach ($dowLifts as $d => $vals) $dowAvg[$d] = array_sum($vals) / count($vals);
            arsort($dowAvg);
            $bestDow  = key($dowAvg);
            $dowNames = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

            $hourLifts = [];
            foreach ($validLifts as $l) $hourLifts[$l['hour']][] = $l['lift'];
            $hourAvg = [];
            foreach ($hourLifts as $h => $vals) $hourAvg[$h] = array_sum($vals) / count($vals);
            arsort($hourAvg);
            $bestHour = key($hourAvg);

            $newsletterInsights[] = sprintf('**%d Newsletter** ausgewertet. Durchschnittlicher Lift: **%.2f**x.', count($lifts), $avgLift);
            if ($topLift) {
                $subj = $topLift['subject'] ? ' ("' . $topLift['subject'] . '")' : '';
                $newsletterInsights[] = sprintf('Stärkste Wirkung: Versendung vom **%s**%s mit Lift **%.2f**x.', (new DateTime($topLift['sent_at']))->format('d.m.Y'), $subj, $topLift['lift']);
            }
            if ($worstLift && $worstLift['lift'] < 1.0) {
                $subj = $worstLift['subject'] ? ' ("' . $worstLift['subject'] . '")' : '';
                $newsletterInsights[] = sprintf('Geringste Wirkung: Versendung vom **%s**%s (Lift **%.2f**x).', (new DateTime($worstLift['sent_at']))->format('d.m.Y'), $subj, $worstLift['lift']);
            }
            if ($bestDow !== null && isset($dowAvg[$bestDow])) {
                $newsletterInsights[] = sprintf('**Empfehlung Versandtag:** %s (Ø Lift %.2fx).', $dowNames[$bestDow], $dowAvg[$bestDow]);
            }
            if ($bestHour !== null && isset($hourAvg[$bestHour])) {
                $newsletterInsights[] = sprintf('**Empfehlung Uhrzeit:** %02d:00 Uhr (Ø Lift %.2fx).', $bestHour, $hourAvg[$bestHour]);
            }
            if (empty($validLifts)) {
                $newsletterInsights[] = 'Keine auswertbaren Daten in den Messfenstern.';
            }
        } elseif (count($nlRows) === 1) {
            $newsletterInsights[] = 'Nur eine Versendung eingetragen – für Korrelationsanalyse werden mindestens 2 benötigt.';
        } else {
            $newsletterInsights[] = 'Noch keine Newsletter-Versendungen eingetragen.';
        }
        ob_end_clean();

        jsonResponse([
            'period'    => $period,
            'from'      => $firstDate,
            'to'        => date('Y-m-d'),
            'members'   => ['weekday' => $membersWeekday, 'month' => $membersMonth, 'insights' => analysisInsights($membersWeekday, $membersMonth, null, true)],
            'donations' => ['weekday' => $donationsWeekday, 'month' => $donationsMonth, 'insights' => analysisInsights($donationsWeekday, $donationsMonth, null, true)],
            'orders'    => ['weekday' => $ordersWeekday, 'month' => $ordersMonth, 'hour' => $ordersHour, 'insights' => analysisInsights($ordersWeekday, $ordersMonth, $ordersHour, false)],
            'newsletter' => ['sends' => $nlRows, 'insights' => $newsletterInsights],
        ]);
    } catch (PDOException $e) {
        jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
    }
}

jsonError(404, 'Unbekannte Route: ' . htmlspecialchars($route));
