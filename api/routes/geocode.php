<?php
requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError(405, 'Method not allowed');
}

$plz     = trim($_GET['plz']     ?? '');
$city    = trim($_GET['city']    ?? '');
$country = trim($_GET['country'] ?? 'DE');

if (!$plz && !$city) {
    jsonError(400, 'plz oder city erforderlich');
}

$cacheKey = strtolower("{$plz}_{$city}_{$country}");

try {
    $db = getDb();

    // Tabelle anlegen falls nicht vorhanden (Fehler ignorieren falls keine CREATE-Rechte)
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS geocache (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            cache_key  VARCHAR(255) NOT NULL,
            plz        VARCHAR(20),
            city       VARCHAR(255),
            country    VARCHAR(10),
            lat        DECIMAL(10,7) NULL,
            lng        DECIMAL(10,7) NULL,
            source     ENUM('nominatim','manual') DEFAULT 'nominatim',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_cache_key (cache_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException) { /* keine CREATE-Rechte – ohne Cache weitermachen */ }

    // Cache prüfen (Fehler ignorieren falls Tabelle fehlt)
    $cached = false;
    try {
        $stmt = $db->prepare("SELECT lat, lng FROM geocache WHERE cache_key = :key");
        $stmt->execute([':key' => $cacheKey]);
        $cached = $stmt->fetch();
    } catch (PDOException) {}

    if ($cached !== false) {
        jsonResponse([
            'cached' => true,
            'lat'    => $cached['lat'] !== null ? (float)$cached['lat'] : null,
            'lng'    => $cached['lng'] !== null ? (float)$cached['lng'] : null,
        ]);
    }

    // Cache-Miss → Nominatim aufrufen
    $parts = array_filter([$plz, $city, $country === 'DE' ? 'Germany' : $country]);
    $query = implode(', ', $parts);
    $url   = 'https://nominatim.openstreetmap.org/search?q=' . urlencode($query) . '&format=json&limit=1';

    $ctx = stream_context_create(['http' => [
        'header'  => "User-Agent: DHS-Reporter/1.0\r\nAccept-Language: de\r\n",
        'timeout' => 8,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);

    $lat = null;
    $lng = null;

    if ($raw !== false) {
        $json = json_decode($raw, true);
        if (!empty($json)) {
            $lat = (float)$json[0]['lat'];
            $lng = (float)$json[0]['lon'];
        }
    }

    // In DB cachen (Fehler ignorieren falls Tabelle fehlt)
    try {
        $ins = $db->prepare(
            "INSERT IGNORE INTO geocache (cache_key, plz, city, country, lat, lng)
             VALUES (:key, :plz, :city, :country, :lat, :lng)"
        );
        $ins->execute([
            ':key'     => $cacheKey,
            ':plz'     => $plz ?: null,
            ':city'    => $city ?: null,
            ':country' => $country,
            ':lat'     => $lat,
            ':lng'     => $lng,
        ]);
    } catch (PDOException) {}

    jsonResponse(['cached' => false, 'lat' => $lat, 'lng' => $lng]);

} catch (PDOException $e) {
    // DB komplett nicht erreichbar → trotzdem Nominatim versuchen
    $parts = array_filter([$plz, $city, $country === 'DE' ? 'Germany' : $country]);
    $query = implode(', ', $parts);
    $url   = 'https://nominatim.openstreetmap.org/search?q=' . urlencode($query) . '&format=json&limit=1';
    $ctx   = stream_context_create(['http' => ['header' => "User-Agent: DHS-Reporter/1.0\r\n", 'timeout' => 8]]);
    $raw   = @file_get_contents($url, false, $ctx);
    $lat = $lng = null;
    if ($raw && !empty($json = json_decode($raw, true))) {
        $lat = (float)$json[0]['lat'];
        $lng = (float)$json[0]['lon'];
    }
    jsonResponse(['cached' => false, 'lat' => $lat, 'lng' => $lng]);
}
