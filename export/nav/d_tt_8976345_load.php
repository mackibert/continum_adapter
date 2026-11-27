<?php
//echo $_SERVER['HTTP_ORIGIN'];
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    header('Access-Control-Allow-Credentials: true');
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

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


$date = date_create();
date_timestamp_get($date);
$name = $_GET['name'];

if (is_numeric($name)) {
    $id = $name;

    $sql = ("select CAST(id AS CHAR) as id, count(email) as cnt, lastname, email FROM user where id like '" . $id . "%' order by lastname, email limit 25");
    //echo $sql;

} else {

    $keyword = str_replace("mailto:", "", $name);
    $sql = ("SELECT distinct(id),lastname, email FROM user where email like '%" . $keyword . "%' or lastname like '%" . $keyword . "%' order by lastname, email limit 25");

}
$present = 0;
$db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
//$db->set_charset('ISO-8859-1');
if (!$db) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$mailAddresses = [];

$result = array();
foreach ($db->query($sql) as $row) {

    if (isset($mailAddresses[$row['email']]) == true) {
        $mailAddresses[$row['email']] = $mailAddresses[$row['email']] + 1;
    } else {
        $mailAddresses[$row['email']] = 1;
    }

}

foreach ($db->query($sql) as $row) {

    $alt_email = "";
    $alt_id = "";
    $sqlInner = ("SELECT * FROM user where id ='" . $row['id'] . "' order by uid desc limit 1");
    foreach ($db->query($sqlInner) as $rowInner) {
        $alt_email .= $rowInner['email'] . " ";
        $alt_id = $rowInner['uid'];
    }

    $e = $row['email'];
    if ($alt_id>$row['uid']) {
        $e = $alt_email;
    }
    
    $data = ["email" => $e, "mitgliedsnummer" => $row['id'], "lastname" => $row['lastname'], "cnt" => $mailAddresses[$row['email']], "info"=>$sql];
    //if (getFRBObject($row['email'], $db)==false) {
        array_push($result, $data); //json_decode({"Zeile": "' . $row['email'] . '"}'));
    //}

}

http_response_code(200);
echo (json_encode($result));

mysqli_close($db);
exit;

function getFRBObject($email, $db) {

    $sql = ("SELECT * FROM frbobject where email = '" . $email . "'");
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
        if ($row['source_name']=="direkte_spende") {
            $veto=true;
        }
        if ($row['source_name']=="mitgliedsregistrierung") {
            $mitglied=true;
        }

        /*
        if (isset($mailAddresses[$row['email']]) == true) {
            $mailAddresses[$row['email']] = $mailAddresses[$row['email']] + 1;
        } else {
            $mailAddresses[$row['email']] = 1;
        }*/
    }
    if ($mitglied==true) {
        return false;

    } else {
        return $veto;

    }

}
