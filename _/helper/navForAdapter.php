<?php
declare(strict_types=1);

define('DHS_API_REQUEST', true);

require_once dirname(__DIR__, 2) . '/reporter_stage/config.php';
require_once dirname(__DIR__, 2) . '/reporter_stage/adapter_access.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    echo json_encode(['error' => 'HTTP-Methode nicht erlaubt.']);
    exit;
}

// Der Java-Adapter übergibt name auch bei POST als URL-Parameter.
$name = trim((string) ($_GET['name'] ?? ''));

if ($name === '') {
    echo 'null';
    exit;
}

try {
    $db = getDb();

    // Manuelle Freischaltung ohne NAV-Eintrag.
    if (adapterAccessAllowed($db, $name)) {
        $email = adapterAccessEmail($name);

        // Java erwartet exakt "OK".
        // null verhindert das Überschreiben vorhandener Profildaten.
        echo json_encode([
            'city'            => null,
            'email'           => $email,
            'address'         => null,
            'zipcode'         => null,
            'status'          => 'OK',
            'firstname'       => null,
            'EMail'           => $email,
            'mitgliedsnummer' => null,
            'lastname'        => null,
            'cnt'             => 1,
        ]);
        exit;
    }

    // Reguläre Mitgliedschaft über NAV prüfen.
    $query = $db->prepare(
        'SELECT City, EMail, Address, Postcode, Status, Firstname, No, Surname
         FROM nav
         WHERE EMail = ?
         LIMIT 1'
    );
    $query->execute([$name]);

    $row = $query->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        echo 'null';
        exit;
    }

    echo json_encode([
        'city'            => $row['City'],
        'email'           => $row['EMail'],
        'address'         => $row['Address'],
        'zipcode'         => $row['Postcode'],
        'status'          => $row['Status'],
        'firstname'       => $row['Firstname'],
        'EMail'           => $row['EMail'],
        'mitgliedsnummer' => $row['No'],
        'lastname'        => $row['Surname'],
        'cnt'             => 1,
    ]);
} catch (Throwable $error) {
    error_log('navForAdapter lookup failed: ' . get_class($error));

    http_response_code(503);
    echo json_encode([
        'error' => 'Mitgliedsprüfung derzeit nicht verfügbar.',
    ]);
}