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

    $date = date_create();
    date_timestamp_get($date);
    $id = $_GET['id'];
     
    // DB-Connect
    $db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
    if(!$db) {
        exit("Verbindungsfehler: ".mysqli_connect_error());
    }

    $present = 0;
    
    $sql = ("SELECT * FROM user where id ='" . $id . "'");
    $result = array();

    $email;
    
    foreach ($db->query($sql) as $row) {
        $data = [ "firstname" => $row['firstname'], "lastname" => $row['lastname'],  "address" => $row['street'], "zipcode" => $row['zipcode'], "city" => $row['city'], "email" => $row['email'], "mitgliedsnummer" => $row['id']];
        $email = $row['email'];
        array_push($result, $data); 
    }

    $sql = ("select name, usagex, FROM_UNIXTIME(`timestamp`) as ts from countex where name like '%" . $email . "%' or mnr='" . $id . "' order by ts desc");
    //echo $sql;
    $lines = array();
    foreach ($db->query($sql) as $row) {
        $data = [ "timestamp" => $row['ts'], "usagex" => $row['ts'], "name" => $row['name']];
        array_push($lines, $data); 
    }
    array_push($result, $lines); 

    

    $sql = ("select medium, betrag, timestamp as ts from z2 where email like '%" . $email . "%' order by ts desc");
    //echo $sql;
    $orders = array();
    foreach ($db->query($sql) as $row) {
        $data = [ "timestamp" => $row['ts'], "item" => $row['medium'], "amount" => $row['betrag']];
        array_push($orders, $data); 
    }
    array_push($result, $orders); 

    $sql = ("select id, email, action, timestamp, content from log where email = '" . $email . "' or id='" . $id . "' order by timestamp desc");
    $logs = array();
    foreach ($db->query($sql) as $row) {
        $data = [ "id" => $row['timestamp'], "timestamp" => $row['timestamp'], "action" => $row['action'], "content" => urldecode($row['content'])];
        array_push($logs, $data); 
    }
    array_push($result, $logs); 

    echo (json_encode($result));
    
    mysqli_close($db);
    exit;
?>