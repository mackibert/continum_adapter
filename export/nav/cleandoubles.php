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
    
    $user_id = htmlentities($_GET['id'], ENT_QUOTES, 'UTF-8');
    $user_id = filter_var($user_id, FILTER_SANITIZE_EMAIL);

    $email = htmlentities($_GET['email'], ENT_QUOTES, 'UTF-8');
    $email = filter_var($email, FILTER_SANITIZE_EMAIL);

   
    // DB-Connect
    $db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
    if(!$db) {
        exit("Verbindungsfehler: ".mysqli_connect_error());
    }

    $sql = "select id, uid, email, count(id) as cnt from user group by id order by cnt, uid";
    foreach ($db->query($sql) as $row) {
        if ($row->cnt>1) {
            echo var_dump($row);
        }
    }



    /*
    if (isset($user_id) && isset($email) && $user_id>0 && $email!="") {
        $sql_token = ("update user set email = '" . $email . "' where id=" . $user_id);
       
        if (mysqli_query($db, $sql_token)) {
            echo "<li>E-Mail changed</li>";
            $sql_email = ("insert into log (id, email, action) values ('" . $user_id . "', '" . $email . "', 'E-Mail-address changed');");
            if (mysqli_query($db, $sql_email)) {
                echo "<li>logged</li>";
            } else {
                echo "Error logging: " . mysqli_error($db) . "\n";
            }
        } else {
            echo "Error changing: " . mysqli_error($db) . "\n";
            $sql_email = ("insert into log (id, email, action) values ('" . $user_id . "', '" . $email . "', 'ERROR E-Mail-address NOT changed) :: " . $email . "')");
            if (mysqli_query($db, $sql_email)) {
                echo "<li>logged</li>";
            } else {
                echo "Error logging: " . mysqli_error($db) . "\n";
            }
        }
        
        $sql_email = ("insert into log (id, email, action) values ('" . $user_id . "', '" . $email . "', 'E-Mail-address changed: " . $email . "' );");
            if (mysqli_query($db, $sql_email)) {
                echo "<li>logged</li>";
            } else {
                echo "Error logging: " . mysqli_error($db) . "\n";
            }
    }
*/
    mysqli_close($db);
    exit;
?>