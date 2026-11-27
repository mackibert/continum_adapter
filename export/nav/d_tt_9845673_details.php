<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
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

    $time_pre = microtime(true);

    $date = date_create();
    date_timestamp_get($date);
    $id = $_GET['id'];
     
    // DB-Connect
    $db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
    if(!$db) {
        exit("Verbindungsfehler: ".mysqli_connect_error());
    }

    $present = 0;
    
    $sql = ("SELECT * FROM user where id ='" . $id . "' order by uid desc limit 1");
    $result = array();

    $email;
    
    foreach ($db->query($sql) as $row) {
        $password = $row['password'];
        if (strlen($password) < 8 || $password=="") {
            $password=dhsRequiredEnv('DHS_MIGRATED_EXPORT_NAV_D_TT_9845673_DETAILS_PHP_C8705F08_PASSWORD_1');
        } else {
            $password=dhsRequiredEnv('DHS_MIGRATED_EXPORT_NAV_D_TT_9845673_DETAILS_PHP_C8705F08_PASSWORD_2');
        }
        $data = [ "firstname" => $row['firstname'], "lastname" => $row['lastname'],  "address" => $row['street'], "zipcode" => $row['zipcode'], "city" => $row['city'], "email" => $row['email'], "mitgliedsnummer" => $row['id'], "uid" => $row['uid'], "access_token" => $row['access_token'], "token" => $row['onetimetoken'], "salutation" => $row['salutation'], "title" => $row['title'], "password" => $password];
        $email = $row['email'];
        array_push($result, $data); 
    }

    $time_post = microtime(true);
    $exec_time = $time_post - $time_pre;
    //echo "timer 1 " . $exec_time . "\n";
    $time_pre = microtime(true);

    /*
    
    if ($email!="") {
        $sql = ("select name, usagex, FROM_UNIXTIME(`timestamp`) as ts from countex where name like '%" . $email . "%' or mnr='" . $id . "' order by ts desc");
    } else {
        $sql = ("select name, usagex, FROM_UNIXTIME(`timestamp`) as ts from countex where mnr='" . $id . "' order by ts desc");
    }
    $lines = array();
    foreach ($db->query($sql) as $row) {
        $data = [ "timestamp" => $row['ts'], "usagex" => $row['ts'], "name" => $row['name']];
        array_push($lines, $data); 
    }
     
     / ALTER TABLE user MODIFY COLUMN uid INT AUTO_INCREMENT PRIMARY KEY;
    array_push($result, $lines);
    */

    array_push($result, []); 
    
    $orders = array();
    if ($email!="") {
        $sql = ("select medium, betrag, timestamp as ts from z2 where email = '" . $email . "' order by ts desc");
        
        foreach ($db->query($sql) as $row) {
            $data = [ "timestamp" => $row['ts'], "item" => $row['medium'], "amount" => $row['betrag']];
            array_push($orders, $data); 
        }
 
    }
    array_push($result, $orders);

    $time_post = microtime(true);
    $exec_time = $time_post - $time_pre;
    //echo "timer 2 " . $exec_time . "\n";
    $time_pre = microtime(true);
    

    $sql = ("select subject as action, timestamp as ts, content from mailer where address = '" . $email . "' order by ts desc");
    $logs = array();
    foreach ($db->query($sql) as $row) {
        //$data = [ "id" => $row['timestamp'], "timestamp" => $row['timestamp'], "action" => $row['action'], "content" => urldecode($row['content'])];
        $data = [ "timestamp" => $row['ts'], "direct" => $row['content'], "action" => $row['action'], "content" => $row['content']];
        array_push($logs, $data); 
    }

    $time_post = microtime(true);
    $exec_time = $time_post - $time_pre;
    //echo "timer 3 " . $exec_time . "\n";
    $time_pre = microtime(true);
    

    $sql = ("select action, ts from useraction where email = '" . $email . "' or memberid='" . $id . "' order by ts desc");
    //$logs = array();
    foreach ($db->query($sql) as $row) {
        //$data = [ "id" => $row['timestamp'], "timestamp" => $row['timestamp'], "action" => $row['action'], "content" => urldecode($row['content'])];
        $data = [ "timestamp" => $row['ts'], "direct" => '', "action" => $row['action'], "content" => $row['action']];
        array_push($logs, $data); 
    }

    $time_post = microtime(true);
    $exec_time = $time_post - $time_pre;
    //echo "timer 4 " . $exec_time . "\n";
    $time_pre = microtime(true);
    

    if ($email!="") {
        $sql = ("select id, email, action, timestamp, content from log where email = '" . $email . "' or id='" . $id . "' order by timestamp desc");
    } else {
        $sql = ("select id, email, action, timestamp, content from log where id='" . $id . "' order by timestamp desc");
    }
    foreach ($db->query($sql) as $row) {
        //$data = [ "id" => $row['timestamp'], "timestamp" => $row['timestamp'], "action" => $row['action'], "content" => urldecode($row['content'])];
        $data = [ "timestamp" => $row['timestamp'], "usagex" => $row['timestamp'], "action" => $row['action'], "content" => urldecode($row['content'])];
        array_push($logs, $data); 
    }
    array_push($result, $logs); 

    $time_post = microtime(true);
    $exec_time = $time_post - $time_pre;
    //echo "timer 5 " . $exec_time . "\n";
    

    echo (json_encode($result));
    
    mysqli_close($db);
    exit;
?>
