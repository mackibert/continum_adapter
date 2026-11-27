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

    exit(1);
}
    $payload = json_decode(file_get_contents('php://input'),1);
    $id = $payload['id'];
    $key = $payload['key'];
    $value = $payload['value'];

    if (2==1) {
        $id = "3491361";
        $key = "id";
        $value = "130370";
    }

    if ($id == "" or $key == "" or $value == "") {
        echo("Missing parameters");
        exit(1);
    }

    $sql = ("update user set " . $key . " = '" . $value . "' where id = " . $id);

    echo $sql;

    $db = mysqli_connect("localhost", "backend_user_13", "d22ba576fc93", "DHSADAPTER_TEST");
    $db->set_charset('ISO-8859-1');
    if(!$db) {
        header("HTTP/1.1 400 ERROR");
        exit("Verbindungsfehler: ".mysqli_connect_error());
    }

    $result = $db->query($sql);
    if($result){
      header("HTTP/1.1 200 ok");
    } else {
       echo($db->error);
       header("HTTP/1.1 400 ERROR" . $result);
    } 

   mysqli_close($db);

   exit;
