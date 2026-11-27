<?php

if (isset($_SERVER['HTTP_ORIGIN'])) {
    // Decide if the origin in $_SERVER['HTTP_ORIGIN'] is one
    // you want to allow, and if so:
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400');    // cache for 1 day
}

// Access-Control headers are received during OPTIONS requests
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']))
        // may also be using PUT, PATCH, HEAD etc
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");         
    
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']))
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");

    exit(0);
}

    $name = $_GET['name'];
    if (!isset($_GET['name'])) {
        return;
    }

    if(is_numeric(intval($name))) {
        $sql = ("SELECT * FROM nav where No='" . $name . "'");
    } else {
        $sql = ("SELECT * FROM nav where EMail like '%" . $name . "%' or No='" . $name . "' or Surname like '%" . $name . "%' order by Surname, EMail limit 25");
    }
    $sql = ("SELECT * FROM nav where EMail like '%" . $name . "%' or No='" . $name . "' or Surname like '%" . $name . "%' order by Surname, EMail limit 25");
    
    $present = 0;
    $db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
    //$db->set_charset('ISO-8859-1');
    if(!$db) {
        exit("Verbindungsfehler: ".mysqli_connect_error());
    }

    $mailAddresses = [];
    $result = array();
    foreach ($db->query($sql) as $row) {

        if (isset($mailAddresses[$row['EMail']]) == true) {
            $mailAddresses[$row['EMail']] = $mailAddresses[$row['EMail']] + 1;        
        } else {
            $mailAddresses[$row['EMail']] = 1;        
        }

    }

    foreach ($db->query($sql) as $row) {

        $data = [ "city" => $row['City'], "email" => $row['EMail'], "address" => $row['Address'], "zipcode" => $row['Postcode'], "status" => $row['Status'], "firstname" => $row['Firstname'], "EMail" => $row['EMail'], "mitgliedsnummer" => $row['No'], "lastname" => $row['Surname'], "cnt" => $mailAddresses[$row['EMail']]];
        array_push($result, $data); //json_decode({"Zeile": "' . $row['EMail'] . '"}'));

    }

    echo (json_encode([])); //(json_encode($result));
        

    mysqli_close($db);
    exit;

?>