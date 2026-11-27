<?php
require_once __DIR__ . '/config.php';
requireModule('management');
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/management_beauftragte.php';
require_once __DIR__ . '/management_events.php';
require_once __DIR__ . '/management_orders.php';

function managementDate(string $value, string $fallback): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : $fallback;
}

function managementTrend(float $current, float $previous): array
{
    if ($previous == 0.0) {
        return $current == 0.0
            ? ['text' => '0,0 %', 'direction' => 'flat']
            : ['text' => 'Neu', 'direction' => 'up'];
    }
    $change = (($current - $previous) / abs($previous)) * 100;
    return [
        'text' => ($change > 0 ? '+' : '') . number_format($change, 1, ',', '.') . ' %',
        'direction' => $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat'),
    ];
}

function managementYearAgoDate(string $value): ?string
{
    $date = new DateTimeImmutable($value);
    $yearAgo = (int)$date->format('Y') - 1;
    $month = (int)$date->format('n');
    $day = (int)$date->format('j');
    if (!checkdate($month, $day, $yearAgo)) return null;
    return sprintf('%04d-%02d-%02d', $yearAgo, $month, $day);
}

if (($_GET['action'] ?? '') === 'refresh_events') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!isAdmin()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Nur Admins dürfen die Veranstaltungsdaten aktualisieren.']);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !verifyCsrf()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Ungültige Anfrage oder CSRF-Token. Bitte Seite neu laden.']);
        exit;
    }
    if (!function_exists('curl_init')) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => 'PHP-cURL ist auf dem Adapter nicht verfügbar.']);
        exit;
    }

    @set_time_limit(180);
    $url = 'http://wp1015006.server-he.de/event_dump.php';
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 150,
        CURLOPT_USERAGENT => 'DHS-Admin-Backend-Event-Refresh/1.0',
    ]);
    $body = curl_exec($curl);
    $curlError = curl_error($curl);
    $remoteStatus = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($body === false) {
        error_log('Management Event-Aktualisierung: cURL ' . $curlError);
        http_response_code(502);
        echo json_encode(['ok' => false, 'error' => 'HostEurope-Dump nicht erreichbar: ' . $curlError]);
        exit;
    }

    $plain = trim(preg_replace('/\s+/', ' ', strip_tags((string)$body)) ?? '');
    $failed = $remoteStatus < 200 || $remoteStatus >= 300
        || str_contains($plain, 'FEHLER IM EVENT-SYNC')
        || !str_contains($plain, 'Events erfolgreich an den Adapter übertragen');
    if ($failed) {
        error_log('Management Event-Aktualisierung: HTTP ' . $remoteStatus . ' — ' . mb_substr($plain, 0, 1000));
        http_response_code(502);
        echo json_encode([
            'ok' => false,
            'error' => 'HostEurope-Dump fehlgeschlagen (HTTP ' . $remoteStatus . ').',
            'detail' => mb_substr($plain, 0, 2500),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'message' => mb_substr($plain, 0, 2500),
        'http' => $remoteStatus,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$today = date('Y-m-d');
$defaultFrom = date('Y-m-d', strtotime('-13 days'));
$from = managementDate((string)($_GET['from'] ?? ''), $defaultFrom);
$to = managementDate((string)($_GET['to'] ?? ''), $today);
if ($from > $to) [$from, $to] = [$to, $from];

$summary = [
    'donations' => ['count' => 0, 'total' => 0.0],
    'members' => ['count' => 0, 'total' => 0.0],
    'orders' => ['count' => 0],
];
$daily = [];
$yearAgoDaily = [];
$consultationDaily = [];
$consultationYearAgoDaily = [];
$consultationError = false;
$todayOrders = 0;
$todayOrdersError = false;
$orderHistory = [];
$previousSummary = [
    'donations' => ['count' => 0, 'total' => 0.0],
    'members' => ['count' => 0, 'total' => 0.0],
    'orders' => ['count' => 0],
];
$rangeDays = (int)((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days ?? 0) + 1;
$previousFrom = (new DateTimeImmutable($from))->modify('-' . $rangeDays . ' days')->format('Y-m-d');
$previousTo = (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
$yearAgoFrom = (new DateTimeImmutable($from))->modify('-1 year')->format('Y-m-d');
$yearAgoTo = (new DateTimeImmutable($to))->modify('-1 year')->format('Y-m-d');
$error = null;

try {
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST_' . $origin, 'localhost'),
        env('DB_PORT_' . $origin, '3306'),
        env('DB_NAME_' . $origin)
    );
    $db = new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $queries = [
        'members' => "SELECT DATE(timestamp) AS day, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Mitglied%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) GROUP BY DATE(timestamp)",
        'donations' => "SELECT DATE(timestamp) AS day, COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Spende%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) GROUP BY DATE(timestamp)",
        'orders' => "SELECT DATE(timestamp) AS day, COUNT(DISTINCT NULLIF(identifikation, '')) AS count, COALESCE(SUM(betrag), 0) AS total FROM z2 WHERE timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY) GROUP BY DATE(timestamp)",
    ];
    foreach ($queries as $kind => $sql) {
        $stmt = $db->prepare($sql);
        $stmt->execute([':from' => $from, ':to' => $to]);
        foreach ($stmt->fetchAll() as $row) {
            $day = (string)$row['day'];
            $daily[$day] ??= [
                'members' => 0,
                'member_total' => 0.0,
                'donations' => 0,
                'donation_total' => 0.0,
                'orders' => 0,
            ];
            if ($kind === 'members') {
                $daily[$day]['members'] = (int)$row['count'];
                $daily[$day]['member_total'] = (float)$row['total'];
            }
            if ($kind === 'donations') {
                $daily[$day]['donations'] = (int)$row['count'];
                $daily[$day]['donation_total'] = (float)$row['total'];
            }
            if ($kind === 'orders') {
                $daily[$day]['orders'] = (int)$row['count'];
            }
            $summary[$kind]['count'] += (int)$row['count'];
            if (isset($summary[$kind]['total'])) $summary[$kind]['total'] += (float)($row['total'] ?? 0);
        }
    }
    foreach ($queries as $kind => $sql) {
        $stmt = $db->prepare($sql);
        $stmt->execute([':from' => $yearAgoFrom, ':to' => $yearAgoTo]);
        foreach ($stmt->fetchAll() as $row) {
            $day = (string)$row['day'];
            $yearAgoDaily[$day] ??= [
                'members' => 0,
                'member_total' => 0.0,
                'donations' => 0,
                'donation_total' => 0.0,
                'orders' => 0,
            ];
            if ($kind === 'members') {
                $yearAgoDaily[$day]['members'] = (int)$row['count'];
                $yearAgoDaily[$day]['member_total'] = (float)$row['total'];
            }
            if ($kind === 'donations') {
                $yearAgoDaily[$day]['donations'] = (int)$row['count'];
                $yearAgoDaily[$day]['donation_total'] = (float)$row['total'];
            }
            if ($kind === 'orders') $yearAgoDaily[$day]['orders'] = (int)$row['count'];
        }
    }
    $previousQueries = [
        'members' => "SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Mitglied%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)",
        'donations' => "SELECT COUNT(*) AS count, COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total FROM frbobject WHERE source_name LIKE '%live_Spende%' AND timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)",
        'orders' => "SELECT COUNT(DISTINCT NULLIF(identifikation, '')) AS count FROM z2 WHERE timestamp >= :from AND timestamp < DATE_ADD(:to, INTERVAL 1 DAY)",
    ];
    foreach ($previousQueries as $kind => $sql) {
        $stmt = $db->prepare($sql);
        $stmt->execute([':from' => $previousFrom, ':to' => $previousTo]);
        $previousSummary[$kind] = $stmt->fetch() ?: $previousSummary[$kind];
        $previousSummary[$kind]['count'] = (int)$previousSummary[$kind]['count'];
        if (isset($previousSummary[$kind]['total'])) $previousSummary[$kind]['total'] = (float)$previousSummary[$kind]['total'];
    }
    $completeDaily = [];
    $periodStart = new DateTimeImmutable($from);
    $periodEnd = new DateTimeImmutable($to);
    for ($day = $periodStart; $day <= $periodEnd; $day = $day->modify('+1 day')) {
        $key = $day->format('Y-m-d');
        $completeDaily[$key] = $daily[$key] ?? [
            'members' => 0,
            'member_total' => 0.0,
            'donations' => 0,
            'donation_total' => 0.0,
            'orders' => 0,
        ];
    }
    $daily = array_reverse($completeDaily, true);
} catch (Throwable $exception) {
    error_log('Management-Board: ' . $exception->getMessage());
    $error = 'Die Kennzahlen sind derzeit nicht verfügbar. Bitte später erneut versuchen.';
}

try {
    $origin = env('DB_ORIGIN_REPORTING', 'ionos');
    $todayDsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST_' . $origin, 'localhost'),
        env('DB_PORT_' . $origin, '3306'),
        env('DB_NAME_' . $origin)
    );
    $todayDb = new PDO($todayDsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $todayOrderQuery = $todayDb->query("SELECT COUNT(DISTINCT NULLIF(identifikation, '')) FROM z2 WHERE timestamp >= CURDATE() AND timestamp < DATE_ADD(CURDATE(), INTERVAL 1 DAY)");
    $todayOrders = (int)$todayOrderQuery->fetchColumn();
    try {
        $orderHistory = managementOrderHistory($todayDb, $today);
    } catch (Throwable $historyError) {
        error_log('Management order history: ' . get_class($historyError));
    }
} catch (Throwable $exception) {
    error_log('Management-Board Bestellungen heute: ' . get_class($exception));
    $todayOrdersError = true;
}

$adapterEventCount = null;
$nextAdapterEvent = null;
$adapterEventsError = false;
$nextAdapterEventError = false;
try {
    $adapterDb = getDb();
    $eventData = managementEventData($adapterDb, $today);
    $adapterEventCount = $eventData['count'];
    $nextAdapterEvent = $eventData['next'];
    $adapterEventsError = $eventData['count_error'];
    $nextAdapterEventError = $eventData['next_error'];
} catch (Throwable $exception) {
    error_log('Management-Board Adapter-Veranstaltungen: ' . get_class($exception));
    $adapterEventsError = true;
}

$baManagement = ['count' => null, 'updated_at' => null, 'update_source' => 'Nicht ermittelbar', 'interfaces' => []];
try {
    $baManagement = managementBaData(getDb());
} catch (Throwable $exception) {
    error_log('Management BA: ' . get_class($exception));
}

$loginByHour = array_fill(0, 24, 0);
$loginTotal = 0;
$loginHourError = false;
$loginYear = (int)date('Y');
$loginNow = time();
$loginPattern = 'print "$1\\n" if /(\\w{3}\\s+\\d+\\s+\\d+:\\d+:\\d+).*email \\S+?password .+?(?:>>|user )/';
$loginCommand = "zgrep -h 'dhs_adapter' /var/log/syslog* 2>/dev/null | perl -ne " . escapeshellarg($loginPattern);
$loginRaw = @shell_exec($loginCommand);
if (!is_string($loginRaw)) {
    $loginHourError = true;
} else {
    foreach (explode("\n", trim($loginRaw)) as $loginTimestamp) {
        $loginTimestamp = trim($loginTimestamp);
        if ($loginTimestamp === '') continue;
        $loginTotal++;
        $timestamp = strtotime($loginTimestamp . ' ' . $loginYear);
        if ($timestamp === false || $timestamp < 0) continue;
        if ($timestamp > $loginNow + 86400) $timestamp = strtotime($loginTimestamp . ' ' . ($loginYear - 1)) ?: false;
        if ($timestamp === false) continue;
        $loginByHour[(int)date('G', $timestamp)]++;
    }
}
$loginMaxHour = max(1, ...$loginByHour);
$loginPeakHour = array_search(max($loginByHour), $loginByHour, true);
$loginNightTotal = array_sum(array_slice($loginByHour, 0, 6)) + array_sum(array_slice($loginByHour, 22, 2));

function managementHeatBg(int $value, int $maximum): string
{
    if ($maximum === 0 || $value === 0) return '#f0f0f0';
    $ratio = min(1.0, $value / $maximum);
    if ($ratio < 0.33) return sprintf('rgb(%d,210,120)', (int)(80 + $ratio * 3 * 120));
    if ($ratio < 0.66) return sprintf('rgb(%d,180,60)', (int)(200 + $ratio * 55));
    return sprintf('rgb(220,%d,40)', (int)max(0, 160 - ($ratio - 0.66) * 3 * 160));
}

try {
    $mainDb = getDb();
    $consultationSql = "SELECT DATE(created_at) AS day, COUNT(*) AS count FROM consultation WHERE created_at >= :from AND created_at < DATE_ADD(:to, INTERVAL 1 DAY) GROUP BY DATE(created_at)";
    foreach ([
        'current' => [$from, $to, &$consultationDaily],
        'year_ago' => [$yearAgoFrom, $yearAgoTo, &$consultationYearAgoDaily],
    ] as [$rangeFrom, $rangeTo, &$destination]) {
        $stmt = $mainDb->prepare($consultationSql);
        $stmt->execute([':from' => $rangeFrom, ':to' => $rangeTo]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $destination[(string)$row['day']] = (int)$row['count'];
        }
    }
} catch (Throwable $exception) {
    error_log('Management-Board Sprechstunden: ' . $exception->getMessage());
    $consultationError = true;
}

$fmtMoney = static fn(float $amount): string => number_format($amount, 2, ',', '.') . ' €';
$fmtInt = static fn(int $number): string => number_format($number, 0, ',', '.');
$periodLabel = date('d.m.Y', strtotime($from)) . ' bis ' . date('d.m.Y', strtotime($to));
$previousPeriodLabel = date('d.m.Y', strtotime($previousFrom)) . ' bis ' . date('d.m.Y', strtotime($previousTo));
$metricTrends = [
    'donation_count' => managementTrend((float)$summary['donations']['count'], (float)$previousSummary['donations']['count']),
    'donation_total' => managementTrend($summary['donations']['total'], $previousSummary['donations']['total']),
    'member_count' => managementTrend((float)$summary['members']['count'], (float)$previousSummary['members']['count']),
    'member_total' => managementTrend($summary['members']['total'], $previousSummary['members']['total']),
    'order_count' => managementTrend((float)$summary['orders']['count'], (float)$previousSummary['orders']['count']),
];
$chartDaily = array_reverse($daily, true);
$chartYearAgo = array_map(static function (string $day) use ($yearAgoDaily): array {
    $yearAgoDay = managementYearAgoDate($day);
    return $yearAgoDay === null ? [
        'members' => null,
        'member_total' => null,
        'donations' => null,
        'donation_total' => null,
        'orders' => null,
    ] : ($yearAgoDaily[$yearAgoDay] ?? [
        'members' => 0,
        'member_total' => 0.0,
        'donations' => 0,
        'donation_total' => 0.0,
        'orders' => 0,
    ]);
}, array_keys($chartDaily));
$chartData = [
    'labels' => array_map(static fn(string $day): string => date('d.m', strtotime($day)), array_keys($chartDaily)),
    'members' => array_column($chartDaily, 'members'),
    'donations' => array_column($chartDaily, 'donations'),
    'orders' => array_column($chartDaily, 'orders'),
    'donationTotal' => array_column($chartDaily, 'donation_total'),
    'memberTotal' => array_column($chartDaily, 'member_total'),
    'membersYearAgo' => array_column($chartYearAgo, 'members'),
    'donationsYearAgo' => array_column($chartYearAgo, 'donations'),
    'ordersYearAgo' => array_column($chartYearAgo, 'orders'),
    'donationTotalYearAgo' => array_column($chartYearAgo, 'donation_total'),
    'memberTotalYearAgo' => array_column($chartYearAgo, 'member_total'),
    'consultations' => array_map(static fn(string $day): int => $consultationDaily[$day] ?? 0, array_keys($chartDaily)),
    'consultationsYearAgo' => array_map(static function (string $day) use ($consultationYearAgoDaily): ?int {
        $yearAgoDay = managementYearAgoDate($day);
        return $yearAgoDay === null ? null : ($consultationYearAgoDaily[$yearAgoDay] ?? 0);
    }, array_keys($chartDaily)),
];
layoutStart('Management-Board', 'management', 'management');
?>
<style>
.mgmt-board { --mgmt-ink:#202923; --mgmt-muted:#69746d; --mgmt-rule:#dce3dc; --mgmt-green:#27614b; --mgmt-red:#c8001a; max-width:1200px; }
.mgmt-head { display:flex; align-items:flex-end; justify-content:space-between; gap:1rem; flex-wrap:wrap; padding:0 0 1rem; border-bottom:1px solid var(--mgmt-rule); }
.mgmt-head h1 { font-size:1.45rem; line-height:1.2; margin:0; color:var(--mgmt-ink); font-weight:700; }
.mgmt-period { color:var(--mgmt-muted); margin:.25rem 0 0; font-size:.85rem; }
.mgmt-filter { display:flex; align-items:center; gap:.4rem; flex-wrap:wrap; }
.mgmt-filter .btn { --bs-btn-font-size:.8rem; --bs-btn-padding-y:.35rem; --bs-btn-padding-x:.65rem; }
.mgmt-filter input { width:145px; min-height:34px; border:1px solid var(--mgmt-rule); border-radius:4px; padding:.3rem .45rem; color:var(--mgmt-ink); font-size:.8rem; }
.mgmt-kpis { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); margin:1.1rem 0 1.35rem; border-top:3px solid var(--mgmt-green); border-bottom:1px solid var(--mgmt-rule); }
.mgmt-kpi { padding:.85rem 1rem .9rem; border-right:1px solid var(--mgmt-rule); min-width:0; }
.mgmt-kpi:first-child { padding-left:0; }
.mgmt-kpi:last-child { border-right:0; }
.mgmt-kpi-label { color:var(--mgmt-muted); font-size:.75rem; font-weight:700; text-transform:uppercase; }
.mgmt-kpi-value { color:var(--mgmt-ink); font-size:1.55rem; line-height:1.2; font-weight:700; margin-top:.3rem; overflow-wrap:anywhere; }
.mgmt-kpi-note { color:var(--mgmt-muted); font-size:.78rem; margin-top:.25rem; }
.mgmt-trend { display:inline-flex; align-items:center; gap:.2rem; margin-top:.25rem; font-size:.72rem; font-weight:700; font-variant-numeric:tabular-nums; }
.mgmt-trend-up { color:#27614b; }
.mgmt-trend-down { color:#b42332; }
.mgmt-trend-flat { color:var(--mgmt-muted); }
.mgmt-section { margin-top:1.2rem; }
.mgmt-section-head { display:flex; align-items:baseline; justify-content:space-between; gap:1rem; margin-bottom:.5rem; }
.mgmt-section h2 { font-size:1rem; margin:0; color:var(--mgmt-ink); font-weight:700; }
.mgmt-section-head small { color:var(--mgmt-muted); }
.mgmt-charts { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); border-top:1px solid var(--mgmt-rule); border-bottom:1px solid var(--mgmt-rule); }
.mgmt-chart { min-width:0; padding:.8rem 1rem 1rem; }
.mgmt-chart:first-child { padding-left:0; border-right:1px solid var(--mgmt-rule); }
.mgmt-chart:last-child { padding-right:0; }
.mgmt-chart-wide { grid-column:1 / -1; padding-left:0; padding-right:0; border-top:1px solid var(--mgmt-rule); }
.mgmt-chart h2 { margin:0 0 .65rem; color:var(--mgmt-muted); font-size:.75rem; font-weight:700; text-transform:uppercase; }
.mgmt-chart canvas { width:100% !important; height:210px !important; }
.mgmt-table { font-size:.83rem; margin-bottom:0; }
.mgmt-table th { color:var(--mgmt-muted); font-size:.7rem; text-transform:uppercase; white-space:nowrap; }
.mgmt-table td,.mgmt-table th { padding:.52rem .65rem; vertical-align:middle; }
.mgmt-table .numeric { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
.mgmt-empty { color:var(--mgmt-muted); padding:1.1rem 0; }
.mgmt-live-strip { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); border-top:3px solid var(--mgmt-green); border-bottom:1px solid var(--mgmt-rule); margin:1rem 0 1.25rem; }
.mgmt-live-item { min-width:0; padding:.8rem 1rem; border-right:1px solid var(--mgmt-rule); }
.mgmt-live-item:first-child { padding-left:0; }
.mgmt-live-item:last-child { border-right:0; }
.mgmt-live-heat { grid-column:1 / -1; padding-left:0; border-right:0; border-top:1px solid var(--mgmt-rule); }
.mgmt-live-label { color:var(--mgmt-muted); font-size:.72rem; font-weight:700; text-transform:uppercase; }
.mgmt-live-value { margin-top:.25rem; color:var(--mgmt-ink); font-size:1.35rem; line-height:1.2; font-weight:700; }
.mgmt-live-note { margin-top:.25rem; color:var(--mgmt-muted); font-size:.76rem; overflow-wrap:anywhere; }
.mgmt-heat-grid { display:grid; grid-template-columns:repeat(24,minmax(0,1fr)); gap:3px; }
.mgmt-heat-cell { min-width:0; border-radius:4px; padding:4px 2px; text-align:center; font-size:.7rem; font-weight:600; }
.mgmt-map-frame { display:block; width:100%; height:660px; border:1px solid var(--mgmt-rule); border-radius:6px; background:#fff; }
@media(max-width:760px) { .mgmt-live-strip { grid-template-columns:1fr; } .mgmt-live-item,.mgmt-live-item:first-child { padding:.65rem 0; border-right:0; border-bottom:1px solid var(--mgmt-rule); } .mgmt-live-item:last-child { border-bottom:0; } }
@media(max-width:520px) { .mgmt-heat-grid { grid-template-columns:repeat(12,minmax(0,1fr)); } }
@media(max-width:760px) { .mgmt-kpis { grid-template-columns:repeat(2,minmax(0,1fr)); } .mgmt-kpi:nth-child(2) { border-right:0; } .mgmt-kpi:nth-child(-n+2) { border-bottom:1px solid var(--mgmt-rule); } .mgmt-kpi:nth-child(3) { padding-left:0; } }
@media(max-width:760px) { .mgmt-charts { grid-template-columns:1fr; } .mgmt-chart:first-child { padding-left:0; border-right:0; border-bottom:1px solid var(--mgmt-rule); } .mgmt-chart:last-child { padding-right:0; } }
@media(max-width:480px) { .mgmt-filter { width:100%; } .mgmt-filter input { flex:1; min-width:115px; } .mgmt-kpi { padding:.7rem .6rem; } .mgmt-kpi-value { font-size:1.25rem; } .mgmt-chart canvas { height:190px !important; } }
</style>
<div class="container-fluid mgmt-board py-3">
    <header class="mgmt-head">
        <div>
            <h1>Management-Board</h1>
            <p class="mgmt-period"><?= e($periodLabel) ?> · Kennzahlen nach Erfassungsdatum</p>
        </div>
        <form class="mgmt-filter" method="get">
            <a class="btn btn-sm <?= $rangeDays === 14 ? 'btn-success' : 'btn-outline-secondary' ?>" href="?from=<?= e(date('Y-m-d', strtotime('-13 days'))) ?>&to=<?= e($today) ?>">14 Tage</a>
            <a class="btn btn-sm <?= $rangeDays === 30 ? 'btn-success' : 'btn-outline-secondary' ?>" href="?from=<?= e(date('Y-m-d', strtotime('-29 days'))) ?>&to=<?= e($today) ?>">30 Tage</a>
            <a class="btn btn-sm <?= $rangeDays === 90 ? 'btn-success' : 'btn-outline-secondary' ?>" href="?from=<?= e(date('Y-m-d', strtotime('-89 days'))) ?>&to=<?= e($today) ?>">90 Tage</a>
            <label class="visually-hidden" for="mgmt-from">Von</label><input id="mgmt-from" type="date" name="from" value="<?= e($from) ?>">
            <label class="visually-hidden" for="mgmt-to">Bis</label><input type="date" name="to" value="<?= e($to) ?>">
            <button class="btn btn-sm btn-dark" type="submit" aria-label="Zeitraum anwenden"><i class="bi bi-arrow-right"></i></button>
        </form>
    </header>

    <section class="mgmt-live-strip" aria-label="Aktuelle Betriebskennzahlen">
        <div class="mgmt-live-item">
            <div class="mgmt-live-label">Beauftragte auf dem Adapter</div>
            <div class="mgmt-live-value"><?= $baManagement['count'] === null ? '—' : e($fmtInt($baManagement['count'])) ?></div>
            <div class="mgmt-live-note">Letzter Datenstand: <?= $baManagement['updated_at'] ? e(date('d.m.Y H:i', strtotime($baManagement['updated_at']))) : 'Unbekannt' ?></div>
            <div class="mgmt-live-note"><?= e($baManagement['update_source']) ?></div>
            <?php foreach ($baManagement['interfaces'] as $interface): ?>
            <div class="mgmt-live-note mt-2"><strong><?= e($interface['label']) ?></strong> <span class="badge text-bg-<?= e($interface['status']['style']) ?>"><?= e($interface['status']['label']) ?></span><br>Letztes Update: <?= $interface['last_success'] ? e(date('d.m.Y H:i', strtotime($interface['last_success']))) : 'Unbekannt' ?></div>
            <?php endforeach; ?>
            <div class="mgmt-live-note mt-2">Status aus Importprotokollen; nach 90 Minuten ohne neuen Import veraltet. Kein aktiver Verbindungstest und kein BA-Stammdaten-Push nachgewiesen.</div>
            <div class="d-flex gap-2 flex-wrap mt-2"><a class="btn btn-sm btn-outline-secondary" href="beauftragte.php"><i class="bi bi-person-badge me-1"></i>Beauftragte</a><a class="btn btn-sm btn-outline-secondary" href="restful_services.php"><i class="bi bi-activity me-1"></i>Importprotokolle</a></div>
        </div>
        <div class="mgmt-live-item">
            <div class="mgmt-live-label">Veranstaltungen auf dem Adapter</div>
            <?php if ($adapterEventsError): ?><div class="mgmt-live-value">—</div><div class="mgmt-live-note">Adapter-Bestand derzeit nicht verfügbar</div>
            <?php else: ?><div class="mgmt-live-value"><?= e($fmtInt((int)$adapterEventCount)) ?></div>
                <?php if ($nextAdapterEventError): ?><div class="mgmt-live-note">Nächste Veranstaltung derzeit nicht ermittelbar</div>
                <?php elseif ($nextAdapterEvent): ?><div class="mgmt-live-note">Nächste: <?= e(date('d.m.Y', strtotime((string)$nextAdapterEvent['date_intern']))) ?><?= !empty($nextAdapterEvent['time']) ? ' · ' . e($nextAdapterEvent['time']) : '' ?> · <?= e($nextAdapterEvent['thema'] ?: $nextAdapterEvent['topic']) ?> · <?= e($nextAdapterEvent['city']) ?><?= !empty($nextAdapterEvent['location']) ? ' · ' . e($nextAdapterEvent['location']) : '' ?></div>
                <?php else: ?><div class="mgmt-live-note">Keine zukünftige Veranstaltung gefunden</div><?php endif; ?>
            <?php endif; ?>
            <div class="d-flex flex-wrap gap-2 mt-2">
                <a class="btn btn-sm btn-outline-secondary" href="veranstaltungen.php"><i class="bi bi-calendar-event me-1"></i>Verwaltung öffnen</a>
                <button class="btn btn-sm btn-outline-primary" type="button" id="mgmt-refresh-events" <?= $adapterEventsError ? 'disabled' : '' ?>
                        title="Veranstaltungen vom HostEurope-Server abrufen und auf den Adapter übertragen">
                    <i class="bi bi-arrow-repeat me-1"></i>Veranstaltungen aktualisieren
                </button>
            </div>
            <div id="mgmt-event-refresh-result" class="mgmt-live-note" role="status" aria-live="polite"></div>
        </div>
        <div class="mgmt-live-item">
            <div class="mgmt-live-label">Bestellungen</div>
            <?php if ($todayOrdersError): ?><div class="mgmt-live-value">—</div><div class="mgmt-live-note">Bestellzahlen derzeit nicht verfügbar</div>
            <?php else: ?><div class="mgmt-live-value"><?= e($fmtInt($todayOrders)) ?></div><div class="mgmt-live-note">Heute · eindeutige Aufträge seit Mitternacht</div><?php endif; ?>
            <?php foreach ($orderHistory as $days => $period): $trend = managementTrend($period['count'], $period['previous_count']); ?>
            <div class="border-top pt-2 mt-2">
                <div class="d-flex justify-content-between gap-2"><strong class="small">Letzte <?= (int)$days ?> Tage</strong><strong><?= e($fmtInt($period['count'])) ?></strong></div>
                <div class="mgmt-live-note"><?= e(date('d.m.Y', strtotime($period['from']))) ?> – <?= e(date('d.m.Y', strtotime($period['to']))) ?></div>
                <div class="mgmt-live-note">Vorjahr: <?= e($fmtInt($period['previous_count'])) ?> · <?= e($trend['text']) ?><br><?= e(date('d.m.Y', strtotime($period['previous_from']))) ?> – <?= e(date('d.m.Y', strtotime($period['previous_to']))) ?></div>
            </div>
            <?php endforeach; ?>
            <?php if (!$orderHistory): ?><div class="mgmt-live-note">7-/30-Tage-Vergleich derzeit nicht verfügbar</div><?php endif; ?>
        </div>
        <div class="mgmt-live-item mgmt-live-heat">
            <div class="mgmt-live-label">Stunden-Verteilung</div>
            <?php if ($loginHourError): ?><div class="mgmt-live-note">Login-Log derzeit nicht verfügbar</div>
            <?php else: ?>
                <div class="mgmt-heat-grid" aria-label="Login-Versuche nach Stunde">
                    <?php for ($hour = 0; $hour < 24; $hour++): ?><div class="mgmt-heat-cell" style="background:<?= managementHeatBg($loginByHour[$hour], $loginMaxHour) ?>" title="<?= $hour ?>:00 Uhr · <?= $loginByHour[$hour] ?> Versuche"><div style="font-size:.58rem;color:#555"><?= $hour ?>h</div><div><?= $loginByHour[$hour] ?: '' ?></div></div><?php endfor; ?>
                </div>
                <div class="mgmt-live-note">Peak <?= (int)$loginPeakHour ?>:00 · <?= e($fmtInt($loginTotal)) ?> Versuche gesamt · Nacht (22–06 Uhr): <?= e($fmtInt($loginNightTotal)) ?> (<?= $loginTotal > 0 ? (int)round($loginNightTotal / $loginTotal * 100) : 0 ?>%)</div>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($error !== null): ?>
        <div class="alert alert-warning mt-3" role="alert"><?= e($error) ?></div>
    <?php else: ?>
        <section class="mgmt-kpis" aria-label="Kennzahlen für den ausgewählten Zeitraum">
            <div class="mgmt-kpi">
                <div class="mgmt-kpi-label">Spenden</div>
                <div class="mgmt-kpi-value"><?= e($fmtMoney($summary['donations']['total'])) ?></div>
                <div class="mgmt-kpi-note"><?= e($fmtInt($summary['donations']['count'])) ?> Vorgänge</div>
                <span class="mgmt-trend mgmt-trend-<?= e($metricTrends['donation_total']['direction']) ?>"><i class="bi bi-arrow-<?= e($metricTrends['donation_total']['direction'] === 'up' ? 'up' : ($metricTrends['donation_total']['direction'] === 'down' ? 'down' : 'right')) ?>"></i><?= e($metricTrends['donation_total']['text']) ?> Betrag</span><br>
                <span class="mgmt-trend mgmt-trend-<?= e($metricTrends['donation_count']['direction']) ?>"><i class="bi bi-arrow-<?= e($metricTrends['donation_count']['direction'] === 'up' ? 'up' : ($metricTrends['donation_count']['direction'] === 'down' ? 'down' : 'right')) ?>"></i><?= e($metricTrends['donation_count']['text']) ?> Anzahl</span>
            </div>
            <div class="mgmt-kpi">
                <div class="mgmt-kpi-label">Mitgliedsanträge</div>
                <div class="mgmt-kpi-value"><?= e($fmtInt($summary['members']['count'])) ?></div>
                <div class="mgmt-kpi-note">erfasste Formularvorgänge</div>
                <span class="mgmt-trend mgmt-trend-<?= e($metricTrends['member_count']['direction']) ?>"><i class="bi bi-arrow-<?= e($metricTrends['member_count']['direction'] === 'up' ? 'up' : ($metricTrends['member_count']['direction'] === 'down' ? 'down' : 'right')) ?>"></i><?= e($metricTrends['member_count']['text']) ?> Anzahl</span><br>
                <span class="mgmt-trend mgmt-trend-<?= e($metricTrends['member_total']['direction']) ?>"><i class="bi bi-arrow-<?= e($metricTrends['member_total']['direction'] === 'up' ? 'up' : ($metricTrends['member_total']['direction'] === 'down' ? 'down' : 'right')) ?>"></i><?= e($metricTrends['member_total']['text']) ?> Betrag</span>
            </div>
            <div class="mgmt-kpi">
                <div class="mgmt-kpi-label">Bestellungen</div>
                <div class="mgmt-kpi-value"><?= e($fmtInt($summary['orders']['count'])) ?></div>
                <div class="mgmt-kpi-note">eindeutige Aufträge</div>
                <span class="mgmt-trend mgmt-trend-<?= e($metricTrends['order_count']['direction']) ?>"><i class="bi bi-arrow-<?= e($metricTrends['order_count']['direction'] === 'up' ? 'up' : ($metricTrends['order_count']['direction'] === 'down' ? 'down' : 'right')) ?>"></i><?= e($metricTrends['order_count']['text']) ?> Anzahl</span>
            </div>
        </section>
        <p class="text-muted small mt-n3 mb-3">Trends gegenüber <?= e($previousPeriodLabel) ?></p>

        <section class="mgmt-charts" aria-label="Grafische Kennzahlenentwicklung">
            <div class="mgmt-chart"><h2>Vorgänge pro Tag</h2><canvas id="managementCounts" role="img" aria-label="Tägliche Mitgliedsanträge, Spenden und Bestellungen"></canvas></div>
            <div class="mgmt-chart"><h2>Beträge pro Tag</h2><canvas id="managementAmounts" role="img" aria-label="Tägliche Beträge aus Spenden und Mitgliedsanträgen in Euro"></canvas></div>
            <div class="mgmt-chart mgmt-chart-wide">
                <h2>Sprechstundenanfragen</h2>
                <?php if ($consultationError): ?>
                    <p class="mgmt-empty">Die Sprechstundenkennzahl ist derzeit nicht verfügbar.</p>
                <?php else: ?>
                    <canvas id="managementConsultations" role="img" aria-label="Tägliche Anzahl der Sprechstundenanfragen mit Vorjahresvergleich"></canvas>
                <?php endif; ?>
            </div>
        </section>

        <section class="mgmt-section">
            <div class="mgmt-section-head"><h2>Tagesübersicht</h2><small><?= count($daily) ?> Tage mit erfassten Vorgängen</small></div>
            <?php if ($daily === []): ?>
                <p class="mgmt-empty">Im gewählten Zeitraum liegen keine Vorgänge vor.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mgmt-table">
                        <thead><tr><th>Datum</th><th class="numeric">Mitgliedsanträge</th><th class="numeric">Mitgliedsbetrag</th><th class="numeric">Spenden</th><th class="numeric">Spendenbetrag</th><th class="numeric">Bestellungen</th></tr></thead>
                        <tbody>
                        <?php foreach ($daily as $day => $values): ?>
                            <tr>
                                <td><?= e(date('d.m.Y', strtotime($day))) ?></td>
                                <td class="numeric"><?= e($fmtInt($values['members'])) ?></td>
                                <td class="numeric"><?= e($fmtMoney($values['member_total'])) ?></td>
                                <td class="numeric"><?= e($fmtInt($values['donations'])) ?></td>
                                <td class="numeric"><?= e($fmtMoney($values['donation_total'])) ?></td>
                                <td class="numeric"><?= e($fmtInt($values['orders'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <p class="text-muted small mt-3 mb-0">Quelle: FundraisingBox-Formulare und Bestelldatenbank. Mitgliedsanträge sind Formularvorgänge; wiederkehrende Mitgliedschaften können mehrfach enthalten sein.</p>
    <?php endif; ?>
    <section class="mgmt-section" aria-labelledby="management-map-heading">
        <div class="mgmt-section-head"><h2 id="management-map-heading">Veranstaltungskarte</h2><small>Adapter-Bestand · alle Kartenfilter verfügbar</small></div>
        <iframe class="mgmt-map-frame" src="veranstaltungen_karte.php?embed=management" title="Interaktive Veranstaltungskarte" loading="lazy" allowfullscreen></iframe>
    </section>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"></script>
<script>
const managementCsrf = <?= json_encode(csrfToken()) ?>;
const refreshEventsButton = document.getElementById('mgmt-refresh-events');
if (refreshEventsButton) {
    refreshEventsButton.addEventListener('click', async () => {
        const result = document.getElementById('mgmt-event-refresh-result');
        const original = refreshEventsButton.innerHTML;
        refreshEventsButton.disabled = true;
        refreshEventsButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Aktualisierung läuft …';
        result.textContent = 'HostEurope-Dump wird ausgeführt; das kann bis zu zwei Minuten dauern.';
        result.classList.remove('text-danger', 'text-success');
        try {
            const body = new URLSearchParams({csrf_token: managementCsrf});
            const response = await fetch('management.php?action=refresh_events', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json'},
                body,
                cache: 'no-store'
            });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error([data.error, data.detail].filter(Boolean).join(' '));
            result.textContent = data.message || 'Veranstaltungen erfolgreich aktualisiert.';
            result.classList.add('text-success');
            window.setTimeout(() => window.location.reload(), 1200);
        } catch (error) {
            result.textContent = error.message || String(error);
            result.classList.add('text-danger');
            refreshEventsButton.disabled = false;
            refreshEventsButton.innerHTML = original;
        }
    });
}

const managementChartData = <?= json_encode($chartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
if (managementChartData.labels.length > 0) {
const managementCountMax = Math.max(
    1,
    Math.max(...managementChartData.members, ...managementChartData.donations) / 0.8
);
const managementChartOptions = {
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, usePointStyle: true, font: { size: 11 } } } },
    scales: {
        x: { grid: { display: false }, ticks: { maxTicksLimit: 7, maxRotation: 0 } },
        y: { beginAtZero: true, max: managementCountMax, ticks: { precision: 0 }, grid: { color: '#e8ece8' } }
    }
};
new Chart(document.getElementById('managementCounts'), {
    type: 'bar',
    data: { labels: managementChartData.labels, datasets: [
        { label: 'Mitgliedsanträge', data: managementChartData.members, backgroundColor: '#27614b', borderRadius: 2 },
        { label: 'Spenden', data: managementChartData.donations, backgroundColor: '#c8001a', borderRadius: 2 },
        { label: 'Bestellungen', data: managementChartData.orders, backgroundColor: '#2878a8', borderRadius: 2, yAxisID: 'yOrders' },
        { type: 'line', label: 'Mitgliedsanträge Vorjahr', data: managementChartData.membersYearAgo, borderColor: '#27614b', backgroundColor: 'transparent', borderDash: [5, 4], borderWidth: 2, pointRadius: 0, pointHoverRadius: 3, fill: false },
        { type: 'line', label: 'Spenden Vorjahr', data: managementChartData.donationsYearAgo, borderColor: '#c8001a', backgroundColor: 'transparent', borderDash: [5, 4], borderWidth: 2, pointRadius: 0, pointHoverRadius: 3, fill: false },
        { type: 'line', label: 'Bestellungen Vorjahr', data: managementChartData.ordersYearAgo, borderColor: '#2878a8', backgroundColor: 'transparent', borderDash: [5, 4], borderWidth: 2, pointRadius: 0, pointHoverRadius: 3, fill: false, yAxisID: 'yOrders' }
    ] },
    options: {
        ...managementChartOptions,
        scales: {
            ...managementChartOptions.scales,
            yOrders: {
                type: 'linear',
                position: 'right',
                beginAtZero: true,
                ticks: { precision: 0 },
                grid: { drawOnChartArea: false }
            }
        }
    }
});
new Chart(document.getElementById('managementAmounts'), {
    type: 'bar',
    data: { labels: managementChartData.labels, datasets: [
        { label: 'Spenden', data: managementChartData.donationTotal, backgroundColor: '#c8001a', borderRadius: 2 },
        { label: 'Mitgliedsanträge', data: managementChartData.memberTotal, backgroundColor: '#27614b', borderRadius: 2 },
        { type: 'line', label: 'Spenden Vorjahr', data: managementChartData.donationTotalYearAgo, borderColor: '#c8001a', backgroundColor: 'transparent', borderDash: [5, 4], borderWidth: 2, pointRadius: 0, pointHoverRadius: 3, fill: false },
        { type: 'line', label: 'Mitgliedsanträge Vorjahr', data: managementChartData.memberTotalYearAgo, borderColor: '#27614b', backgroundColor: 'transparent', borderDash: [5, 4], borderWidth: 2, pointRadius: 0, pointHoverRadius: 3, fill: false }
    ] },
    options: {
        ...managementChartOptions,
        scales: {
            ...managementChartOptions.scales,
            y: { beginAtZero: true, grid: { color: '#e8ece8' }, ticks: { callback: value => new Intl.NumberFormat('de-DE', { maximumFractionDigits: 0 }).format(value) + ' €' } }
        },
        plugins: {
            ...managementChartOptions.plugins,
            tooltip: { callbacks: { label: context => context.dataset.label + ': ' + new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' }).format(context.parsed.y) } }
        }
    }
});
if (!<?= json_encode($consultationError) ?>) {
    const managementConsultationMax = Math.max(
        1,
        Math.max(...managementChartData.consultations, ...managementChartData.consultationsYearAgo.filter(value => value !== null)) / 0.8
    );
    new Chart(document.getElementById('managementConsultations'), {
        type: 'bar',
        data: { labels: managementChartData.labels, datasets: [
            { label: 'Sprechstundenanfragen', data: managementChartData.consultations, backgroundColor: '#117c79', borderRadius: 2 },
            { type: 'line', label: 'Sprechstundenanfragen Vorjahr', data: managementChartData.consultationsYearAgo, borderColor: '#117c79', backgroundColor: 'transparent', borderDash: [5, 4], borderWidth: 2, pointRadius: 0, pointHoverRadius: 3, fill: false }
        ] },
        options: {
            ...managementChartOptions,
            scales: {
                ...managementChartOptions.scales,
                y: { beginAtZero: true, max: managementConsultationMax, ticks: { precision: 0 }, grid: { color: '#e8ece8' } }
            }
        }
    });
}
}
</script>
<?php layoutEnd(); ?>
