<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$mode = $argv[1] ?? 'auto';
if (!in_array($mode, ['auto', 'full', 'delta', 'migrate'], true) || count($argv) > 2) {
    fwrite(STDERR, "Aufruf: php scripts/address_database_sync.php [auto|full|delta|migrate]\n");
    exit(2);
}

define('DHS_API_REQUEST', true);
try {
    require_once dirname(__DIR__) . '/config.php';
    require_once dirname(__DIR__) . '/address_database_data.php';
    $db = getDb();
    if ($mode === 'migrate') {
        addrDbEnsureSchema($db);
        $start = microtime(true);
        do {
            $processed = addrDbBackfillDirectory($db, 1000);
        } while ($processed > 0 && microtime(true) - $start < 40);
        $remaining = (int)$db->query('SELECT COUNT(*) FROM address_database_records WHERE directory_version < 2')->fetchColumn()
            + (int)$db->query('SELECT COUNT(*) FROM address_database_staging WHERE directory_version < 2')->fetchColumn();
        echo addrJsonEncode(['ok' => true, 'remaining' => $remaining, 'done' => $remaining === 0]) . "\n";
        exit;
    }
    $config = bcBuildConfig();
    $fetch = addrDbFetcher($config);
    $start = microtime(true);
    $runId = null;
    do {
        $result = addrDbSyncStep($db, $mode, $config, $fetch, $runId);
        if (!empty($result['done']) || !empty($result['busy'])) break;
        $runId = $result['state']['run_id'];
    } while (microtime(true) - $start < 45);
    echo json_encode(['at' => gmdate('c'), 'database' => $db->query('SELECT DATABASE()')->fetchColumn()] + $result,
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, gmdate('c') . ' Adressdatenbank-Sync fehlgeschlagen: ' . $e->getMessage() . "\n");
    exit(1);
}
