<?php
//ini_set('display_errors', 1);
//ini_set('display_startup_errors', 1);
//error_reporting(E_ALL);

//echo $_SERVER['HTTP_ORIGIN'];
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Headers: *");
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

// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';

$date = date_create();
date_timestamp_get($date);
$result = [];
$name   = $_GET['name'] ?? '';
$what   = $_GET['what'] ?? '';

$db      = $dbAdapter;
if (! $db) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

////////////////////////////////////////////////////////
///////////// U S E R          /////////////////////////
////////////////////////////////////////////////////////

if ($what == "user") {

    if (is_numeric($name)) {
        $id = $name;

        $sql = ("select * FROM user where id like '" . $id . "%' order by lastname, email limit 25");
        //echo $sql;

    } else {

        $keyword = str_replace("mailto:", "", $name);
        $sql     = ("SELECT * FROM user where email like '%" . $keyword . "%' or lastname like '%" . $keyword . "%' order by lastname, email limit 25");

    }
    $present = 0;
    
//$db->set_charset('ISO-8859-1');
    

    $mailAddresses = [];

    $result = [];
    foreach ($db->query($sql) as $row) {

        if (isset($mailAddresses[$row['email']]) == true) {
            $mailAddresses[$row['email']] = $mailAddresses[$row['email']] + 1;
        } else {
            $mailAddresses[$row['email']] = 1;
        }

    }

    foreach ($db->query($sql) as $row) {

        $result = [];

        $sqlInner = ("SELECT * FROM user where id ='" . $row['id'] . "' order by uid desc limit 1");
        foreach ($db->query($sqlInner) as $rowInner) {
            array_push($result, $rowInner);
        }

    }

}

////////////////////////////////////////////////////////
///////////// M A I L S        /////////////////////////
////////////////////////////////////////////////////////

if ($what == "mails") {

    $sql     = ("SELECT * FROM mailer where address ='" . $name . "' order by timestamp desc limit 25");
    $present = 0;
    $result = [];

    foreach ($db->query($sql) as $row) {
        array_push($result, $row);

    }

}


////////////////////////////////////////////////////////
///////////// CONSULTATTION    /////////////////////////
////////////////////////////////////////////////////////

if ($what == "consultation") {

    $sql     = ("SELECT * FROM consultation where userid ='" . $name . "'");
    $present = 0;
    $result = array();

    foreach ($db->query($sql) as $row) {
        array_push($result, $row);

    }

}

if ($what == "donations") {

    // frbobject.email = :email'
    $sql     = ("SELECT * FROM frbobject where email ='" . $name . "'  and (source_name = 'direkte_spende' or source_name = 'mitgliedsregistrierung')");
    $present = 0;
    $result = array();

    foreach ($db->query($sql) as $row) {
        array_push($result, $row);

    }

}

if ($what == "memberships") {

    $sql     = ("SELECT * FROM frbobject where email ='" . $name . "'  and source_name = 'mitgliedsregistrierung'");
    $present = 0;
    $result = array();

    foreach ($db->query($sql) as $row) {
        array_push($result, $row);
    }

}

if ($what == "orders") {

    $sql     = ("SELECT * FROM z2 where email ='" . $name . "'");
    $present = 0;
    $result = array();

    foreach ($db->query($sql) as $row) {
        array_push($result, $row);

    }

}


if ($what == "consultation_list") {

    $sql     = ("SELECT * FROM consultation");
    $present = 0;
    $result = array();

    foreach ($db->query($sql) as $row) {
        array_push($result, $row);

    }

}


////////////////////////////////////////////////////////
///////////// NEWSLETTER        /////////////////////////
////////////////////////////////////////////////////////


if ($what == "newsletter") {

    $sql     = ("SELECT timestamp,email FROM newsletter where email ='" . $name . "' order by timestamp asc limit 25");
    $present = 0;
    $result = [];

    foreach ($db->query($sql) as $row) {
        array_push($result, $row);
    }
}

http_response_code(200);
echo(json_encode($result));

mysqli_close($db);
exit;
