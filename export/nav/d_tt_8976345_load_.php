<?php
//echo $_SERVER['HTTP_ORIGIN'];
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
}

// Access-Control headers are received during OPTIONS requests
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
        // may also be using PUT, PATCH, HEAD etc
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    }

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }
}

//echo "You have CORS!";

$date = date_create();
date_timestamp_get($date);
$name = $_GET['name'];

$sql = ("SELECT * FROM frbobject where email = '" . $name . "'");
//echo $sql;
$db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
//$db->set_charset('ISO-8859-1');
if (!$db) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$veto = false;
$mitglied = false;
$mailAddresses = [];
$result = array();

foreach ($db->query($sql) as $row) {
    echo var_dump($row);
   
    
}
