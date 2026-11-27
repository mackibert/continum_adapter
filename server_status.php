<?php
header('Content-Type: application/json');

// Hilfsfunktion: Formatierung von Bytes
function formatBytes($bytes, $precision = 2) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= (1 << (10 * $pow));
    return round($bytes, $precision) . ' ' . $units[$pow];
}

// CPU Load
$load = sys_getloadavg(); // [1min, 5min, 15min]

// Memory
$meminfo = @file_get_contents('/proc/meminfo');
$memTotal = $memFree = $memAvailable = null;
if ($meminfo) {
    foreach (explode("\n", $meminfo) as $line) {
        if (strpos($line, 'MemTotal:') === 0) {
            $memTotal = (int) filter_var($line, FILTER_SANITIZE_NUMBER_INT) * 1024;
        }
        if (strpos($line, 'MemAvailable:') === 0) {
            $memAvailable = (int) filter_var($line, FILTER_SANITIZE_NUMBER_INT) * 1024;
        }
    }
    $memUsed = $memTotal - $memAvailable;
}

// Disk
$diskTotal = @disk_total_space('/');
$diskFree  = @disk_free_space('/');
$diskUsed  = $diskTotal - $diskFree;

// Uptime
$uptime = @file_get_contents('/proc/uptime');
$uptimeSeconds = $uptime ? (int) explode(' ', $uptime)[0] : null;

// Response-Daten
$data = [
    'timestamp' => date(DATE_ATOM),
    'hostname'  => gethostname(),
    'cpu_load'  => [
        '1min'  => $load[0],
        '5min'  => $load[1],
        '15min' => $load[2],
    ],
    'memory' => [
        'total' => $memTotal ? formatBytes($memTotal) : null,
        'used'  => $memTotal ? formatBytes($memUsed) : null,
        'free'  => $memTotal ? formatBytes($memAvailable) : null,
        'usage_percent' => $memTotal ? round(($memUsed / $memTotal) * 100, 1) : null,
    ],
    'disk' => [
        'total' => $diskTotal ? formatBytes($diskTotal) : null,
        'used'  => $diskUsed ? formatBytes($diskUsed) : null,
        'free'  => $diskFree ? formatBytes($diskFree) : null,
        'usage_percent' => $diskTotal ? round(($diskUsed / $diskTotal) * 100, 1) : null,
    ],
    'uptime_seconds' => $uptimeSeconds,
    'php_version'    => PHP_VERSION,
];

echo json_encode($data, JSON_PRETTY_PRINT);
exit;                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           