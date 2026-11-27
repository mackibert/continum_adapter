<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Nur CLI.'); }
define('DHS_API_REQUEST', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/shopping_z2x.php';

try {
    $db = getDb();
    echo 'z2X: Datenbank ' . $db->query('SELECT DATABASE()')->fetchColumn() . ', ab ' . ShoppingZ2X::FROM . "\n";
    echo "Alle Sessions, auch offene/abgebrochene. z2 bleibt unverändert. Keine BC- oder Mail-Aufrufe.\n";
    $stats = (new ShoppingZ2X($db))->rebuild(static function (array $stats): void {
        echo sprintf("Sessions: %d | Positionen: %d | Ohne Artikel: %d | Prüffälle: %d\n",
            $stats['sessions'], $stats['positions'], $stats['empty_sessions'], $stats['review_sessions']);
    });
    echo 'FERTIG: z2X atomar veröffentlicht. ' . json_encode($stats, JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FEHLER: z2X nicht veröffentlicht: ' . $error->getMessage() . "\n");
    exit(1);
}
