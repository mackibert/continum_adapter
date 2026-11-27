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

$email = str_replace("mailto:", "", $_GET['email']);
$email = trim($email, " ");
$email = trim($email, "&");

echo strpos($email, "@");

if (!isset($_GET['email']) || $_GET['email'] == "" || $email == "") {
    echo "---------------------\n";
    echo "=====================\n";
    echo "FATAL: NO EMAI1L GIVEN\n";
    echo "=====================\n";
    echo "---------------------\n";
    exit;
    return;
}


if (strpos($email, "@") < 1 && !is_numeric($email)) {
    echo "---------------------\n";
    echo "=====================\n";
    echo "FATAL\n";
    echo "=====================\n";
    echo "---------------------\n";
    exit;
    return;
}



$output = "\n\n<br/>";
$output .= "------------------------------------------\n<br/>";
$output .= "USER MERGER\n<br/>";
$output .= "\n<br/>";


$db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
if (!$db) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

/////////////////////////////
// User present in NAVISION
// 
$nav = 0;
$rawData = "";
if (is_numeric($email)) {
    $sql = ("SELECT * FROM nav where No=" . $email);
} else {
    $sql = ("SELECT * FROM nav where email = '" . $email . "'");
}
$output .=  $sql . "\n<br/>";
foreach ($db->query($sql) as $row) {
    $nav++;
    $output .= "NAV: " . $row['No'] . " " . $row['EMail'] . "\n<br/>";
    $rawData = $row;
}

$output .= "------------------------------------------\n<br/>";

if ($nav == 1) {
    $output .= "NAV! Going on" . "\n<br/>";
} else {
    echo $output;
    exit("No data in navision-db");
}

$output .= "------------------------------------------\n<br/>";

/////////////////////////////
// User present in OnlineDB?
// 
$present = 0;
$sql = ("SELECT * FROM user where email = '" . $email . "'");
foreach ($db->query($sql) as $row) {
    $output .= "delete " . $row['id'] . " " . $row['email'] . "\n<br/>";
    if ($row['email'] != "" && $row['email'] == $email && $row['id'] != "") {
        $output .= "must delete " . $email . " " . $row['id'] . "\n<br/>";
    }
    $present += 1;
}

if ($present == 0) {
    $output .= "NO MATCH" . "\n<br/>";
}



$output .= "------------------------------------------\n<br/>";

$sql_delete = ("delete from user where email = '" . $email . "'");
$output .= $sql_delete . "\n<br/>";
if (mysqli_query($db, $sql_delete)) {
    $output .= $present . " user-entries deleted \n<br/>";
} else {
    $output .=  "Error deleting user-entries: " . mysqli_error($db) . "\n<br/>";
}



$output .= "------------------------------------------\n<br/>";

/////////////////////////////
// Create new user
$output .= var_dump($rawData) . "\n<br/>";

$id = $rawData["No"];
$salutation = $rawData["Salutation"];
$firstname = $rawData["Firstname"];
$lastname = $rawData["Surname"];
$street = $rawData["Address"];
$zipcode = $rawData["Postcode"];
$city = $rawData["City"];
$userid = $rawData["userid"];

$new_token = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$new_token = str_replace("-", "", trim($new_token)) . "NN";

$password = trim(file_get_contents('/proc/sys/kernel/random/uuid'));
$password = str_replace("-", "", trim($password)) . "p";

$sql_admin = ("insert into user (onetimetoken, access_token, firstname, lastname, id, userid, email, username, password, salutation, street, zipcode, city, status) values ('" . $new_token . "','" . $new_token . "','" . $firstname . "','" . $lastname . "','" . $id . "','" . $id . "','" . $email . "','" . $email . "','" . $password . "','" . $salutation . "','" . $street . "','" . $zipcode . "','" . $city . "','user_merger')");
$output .= $sql_admin . "\n<br/>";
if (mysqli_query($db, $sql_admin)) {
    $output .=  "User created successfully\n<br/>";
} else {
    $output .=  "Error creating user: " . mysqli_error($db) . "\n<br/>";
}

/*
$sql_admin = ("insert into stats (timestamp, access_problem) values ('" . date_timestamp_get($date) . "','new_user " . $email . "')");
if (mysqli_query($db, $sql_admin)) {
    echo "<li>Stat-reason set to " . $_POST["access_problem"] . "</li>";
} else {
    echo "Error creating stats_reason: " . mysqli_error($db);
}
*/
$output .= "------------------------------------------\n<br/>";

echo $output;


$absender   = "info@herzstiftung.de";
$betreff    = "USER MERGER " . $email;
$antwortan  = "info@herzstiftung.de";

$header = "Content-type: text/html; charset=utf-8\r\n";
$header .= "From: info@herzstiftung.de";
@mail("online@dhs-frankfurt.de", $betreff, $output, $header);

mysqli_close($db);
