<style>
    body {
        font-family: "arial";
    }
</style>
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


function generateRandomString($length = 10) {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ123456789';


	return substr(str_shuffle(str_repeat($alphabet, $length)), 0, $length);
}

// DB-Connect
$db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
if(!$db) {
  exit("Verbindungsfehler: ".mysqli_connect_error());
}

echo "Verfügbare Token";

echo "<table border=1>";
for ($x=0; $x<100; $x++) {

    $token = generateRandomString(7);
    $sql = "SELECT * FROM user where onetimetoken='" . $token . "'";

    $result=mysqli_query($db,$sql);
    if (mysqli_num_rows($result)==0) {
        echo "<tr><td>" . $token . "</td><td width='100'></td></tr>";
    } 
}
echo "</table>";

mysqli_close($db);

?>