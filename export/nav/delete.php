<?php

//echo $_SERVER['HTTP_ORIGIN'];
if (isset($_SERVER['HTTP_ORIGIN'])) {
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
    $id = htmlentities($_GET['id'], ENT_QUOTES, 'UTF-8');
    $id = filter_var($id, FILTER_SANITIZE_EMAIL);

    if($id== "" || strlen($id)<5 || strlen($id)>8 ) {
        echo "fehler";
        exit;
    } 
    // DB-Connect
    $db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
    if(!$db) {
        exit("Verbindungsfehler: ".mysqli_connect_error());
    }

    $present = 0;   
    if ($id!="") {
        $sql = ("update user set email='deleted' where id = '" . $id . "'");
        $db->query($sql); 
        echo "Mitglied " . $id . " gelöscht";
    } else {
        echo "Irgendwas " . $id . " lief schief";
    }


    mysqli_close($db);
    exit;
?>