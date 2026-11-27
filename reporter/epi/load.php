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


//echo "You have CORS!";

    $date = date_create();
    date_timestamp_get($date);
    $name = $_GET['name'];

    if (is_numeric($name)) {
        $id = $name;
        
        $sql = ("select CAST(id AS CHAR) as id, count(email) as cnt, lastname, email FROM user where id like '" . $id . "%' order by lastname, email limit 25");
        //echo $sql;

    } else {

        $keyword = str_replace("mailto:", "", $name);
        $sql = ("SELECT id,lastname, email FROM user where email like '%" . $keyword . "%' or lastname like '%" . $keyword . "%' order by lastname, email limit 25");

    }
    $present = 0;
    $db = mysqli_connect("localhost", "backend_user_13", "d22ba576fc93", "DHSADAPTER_TEST");
    $db->set_charset('ISO-8859-1');
    if(!$db) {
        exit("Verbindungsfehler: ".mysqli_connect_error());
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

        $data = [ "email" => $row['email'], "mitgliedsnummer" => $row['id'], "lastname" => $row['lastname'], "cnt" => $mailAddresses[$row['email']]];
        array_push($result, $data); //json_decode({"Zeile": "' . $row['email'] . '"}'));

    }

    echo (json_encode($result));
        

    mysqli_close($db);
    exit;
