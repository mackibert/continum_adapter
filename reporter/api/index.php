<?php
require_once __DIR__ . '/config.php';

cors();

// Robustes Routing: extrahiert das Segment nach dem letzten 'api/' –
// funktioniert unabhängig vom Deploy-Prefix (/api/login, /reporter/api/login, /login …)
$uri  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (preg_match('#/api/([^/]+)#', $uri, $m)) {
    $path = $m[1];
} else {
    $path = basename($uri);
}

match ($path) {
    'login'  => require __DIR__ . '/routes/login.php',
    'kpis'   => require __DIR__ . '/routes/kpis.php',
    'chart'  => require __DIR__ . '/routes/chart.php',
    'detail'   => require __DIR__ . '/routes/detail.php',
    'analysis' => require __DIR__ . '/routes/analysis.php',
    'map'        => require __DIR__ . '/routes/map.php',
    'geocode'    => require __DIR__ . '/routes/geocode.php',
    'newsletter' => require __DIR__ . '/routes/newsletter.php',
    'order'      => require __DIR__ . '/routes/order.php',
    'stsgob'     => require __DIR__ . '/routes/stsgob.php',
    default  => jsonError(404, 'Endpoint nicht gefunden'),
};
