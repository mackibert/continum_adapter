<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Nur CLI.'); }
define('DHS_API_REQUEST', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/shopping_z2x_compare.php';
try {
    $db = getDb();
    echo 'z2X-Abgleich in ' . $db->query('SELECT DATABASE()')->fetchColumn() . "\n";
    echo "Vorhandener Snapshot; keine Bestelländerungen, kein BC-/Mail-Aufruf.\n";
    ShoppingZ2XCompare::build($db, static function (int $processed, array $counts): void {
        echo $processed . ' Sessions: ' . json_encode($counts, JSON_THROW_ON_ERROR) . "\n";
    });
    echo "FERTIG: Abgleich veröffentlicht.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FEHLER: Abgleich nicht veröffentlicht: ' . $error->getMessage() . "\n");
    exit(1);
}
