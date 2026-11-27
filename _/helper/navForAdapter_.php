<?php

// CORS
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400');
}

// OPTIONS-Preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    }
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }
    exit(0);
}

// Antwort ist immer JSON
header('Content-Type: application/json; charset=utf-8');

$name = $_GET['name'] ?? '';

// DB-Verbindung
$db = mysqli_connect("localhost", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%", "DHSADAPTER_STAGE");
if (!$db) {
    error_log("navForAdapter.php: Verbindungsfehler: " . mysqli_connect_error());
    echo json_encode(null);
    exit;
}

// Bei leerem name brauchen wir die DB gar nicht zu bemuehen.
if ($name === '') {
    echo json_encode(null);
    mysqli_close($db);
    exit;
}

// FIX: Prepared Statement gegen SQL-Injection. Vorher wurde $_GET['name']
// direkt in die Query konkateniert - mit einem Payload wie  ' OR 1=1 --
// haette ein Angreifer beliebige Mitgliederdaten leaken koennen.
$stmt = $db->prepare(
    "SELECT City, EMail, Address, Postcode, Status, Firstname, No, Surname "
    . "FROM nav WHERE EMail = ? LIMIT 1"
);
if ($stmt === false) {
    error_log("navForAdapter.php: prepare() fehlgeschlagen: " . $db->error);
    echo json_encode(null);
    mysqli_close($db);
    exit;
}

$stmt->bind_param("s", $name);
$stmt->execute();
$result = $stmt->get_result();
$row    = $result ? $result->fetch_assoc() : null;
$stmt->close();

if ($row === null) {
    echo json_encode(null);
    mysqli_close($db);
    exit;
}

// Hinweis zum 'cnt'-Feld:
// Im Original wurde ueber zwei foreach-Schleifen versucht, doppelte
// Mailadressen zu zaehlen. Wegen LIMIT 1 in der Query lief jede Schleife
// aber nur einmal durch, sodass cnt faktisch immer 1 war (wenn ein Treffer
// vorlag). Verhalten wird hier beibehalten - falls echtes Duplikat-Zaehlen
// gewuenscht ist, koennen wir das mit einer separaten COUNT-Query
// nachruesten.
$data = [
    "city"            => $row['City'],
    "email"           => $row['EMail'],
    "address"         => $row['Address'],
    "zipcode"         => $row['Postcode'],
    "status"          => $row['Status'],
    "firstname"       => $row['Firstname'],
    "EMail"           => $row['EMail'],
    "mitgliedsnummer" => $row['No'],
    "lastname"        => $row['Surname'],
    "cnt"             => 1,
];

echo json_encode($data);
mysqli_close($db);
exit;
